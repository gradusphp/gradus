<?php

declare(strict_types=1);

namespace Gradus\Baseline;

/**
 * Removes what legitimately changes between two identical requests (CSRF
 * tokens, nonces, asset hashes) so that what remains is the application's
 * actual behavior.
 */
final class ResponseNormalizer
{
    private const PATTERNS = [
        // Relative times (Carbon's diffForHumans) move with the clock: "10 minutes ago", "3 giorni fa", "in 2 hours".
        '/\b(\d+|an?|one|un[ao]?)\s+(seconds?|minutes?|hours?|days?|weeks?|months?|years?)\s+(ago|from now)\b/i' => '{time} $3',
        '/\b(?:\d+|un[ao]?)\s+(second[oi]|minut[oi]|or[ae]|giorn[oi]|settiman[ae]|mes[ei]|ann[oi])\s+fa\b/i' => '{time} fa',
        '/\bin\s+(?:\d+|an?)\s+(?:seconds?|minutes?|hours?|days?|weeks?|months?|years?)\b/i' => 'in {time}',
        // Laravel 11+ health route (/up): "Response rendered in 10ms."
        '/(Response rendered in )\d+(ms)/' => '$1{n}$2',
        // <meta name="csrf-token" content="…">
        '/(<meta\s+name=["\']csrf-token["\']\s+content=["\'])[^"\']*/i' => '$1{csrf}',
        // <input type="hidden" name="_token" value="…"> in either attribute order
        '/(name=["\']_token["\'][^>]*?value=["\'])[^"\']*/i' => '$1{csrf}',
        // The same form inside JSON (modals rendered server-side): quotes are escaped, name=\"_token\" value=\"…\"
        '/(name=\\\\["\']_token\\\\["\'][^>]*?value=\\\\["\'])[^"\'\\\\]*/i' => '$1{csrf}',
        '/(value=["\'])[^"\']*(["\'][^>]*?name=["\']_token["\'])/i' => '$1{csrf}$2',
        // window.Laravel = {csrfToken: "…"} and similar inline config
        '/(["\']?csrf_?token["\']?\s*[:=]\s*["\'])[^"\']*/i' => '$1{csrf}',
        // $.ajax({data: {_token: '…'}}) on pages that have no csrf meta tag to learn the token from
        '/(["\']?_token["\']?\s*[:=]\s*["\'])[A-Za-z0-9]{40}(?=["\'])/' => '$1{csrf}',
        '/(\snonce=["\'])[^"\']*/i' => '$1{nonce}',
        // Cache busting on static files: app.js?id=3f2a… (Mix), style.css?time=1795249260 (filemtime), ?v=2…
        // A static file's query string only ever changes its URL, never its content.
        '/(\.(?:js|css|map|png|jpe?g|gif|svg|webp|ico|woff2?|ttf|eot))\?[\w.=&;%-]+(?=["\'\s)>])/i' => '$1',
        // Livewire: random component ids, uniqid() keys, and per-render checksums in wire:initial-data / wire:snapshot
        '/(wire:id=["\'])[A-Za-z0-9]{20}(?=["\'])/' => '$1{wire-id}',
        '/((?:&quot;|")(?:checksum|htmlHash)(?:&quot;|")\s*:\s*(?:&quot;|"))[^&"]+/' => '$1{hash}',
        '/((?:&quot;|")id(?:&quot;|")\s*:\s*(?:&quot;|"))[A-Za-z0-9]{20}(?=&quot;|")/' => '$1{wire-id}',
        // barryvdh/laravel-debugbar, left on in local .env files: each page carries its request's id, time, memory and
        // queries on one line. That is the debug tool's view of the request, not the app's output.
        '/^([ \t]*phpdebugbar\.addDataSet\().*$/m' => '$1{debugbar});',
        // Vite build hashes: /build/assets/app-BxY12abc.js
        '#(/build/assets/[\w.-]+?)-[A-Za-z0-9_-]{8,}\.(js|css)#' => '$1.$2',
    ];

    /** Illuminate's errors::minimal layout: a short title, normalize.css inlined, and nothing from the app. */
    private const FRAMEWORK_ERROR_PAGE = '#\A\s*<!DOCTYPE html>.{0,600}?<title>([^<]{1,60})</title>(?=.*normalize\.css v8)(?=.*class="antialiased")#si';


    /**
     * An error page as its message only: in debug mode the page is the stack trace, megabytes of framework code
     * that differ with every version and say nothing about the app.
     */
    public static function errorPage(string $body, int $status): string
    {
        return $status >= 500 && preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m) ? '<title>' . trim($m[1]) . "</title>\n" : $body;
    }

    public function normalize(string $body, ?string $contentType, string $baseUrl): string
    {
        // Absolute URLs to the instance itself become relative (HTML and JSON alike), so a baseline compares across hosts.
        if (!self::isBinary($body, $contentType)) {
            $body = str_replace([rtrim($baseUrl, '/'), str_replace('/', '\/', rtrim($baseUrl, '/'))], '', $body);
        }

        if ($contentType !== null && str_contains($contentType, 'json')) {
            $data = json_decode($body, true);
            if ($data !== null || trim($body) === 'null') {
                $json = json_encode(self::sortKeys(self::withoutTestUserDates(self::withoutTimings($data))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

                // HTML inside JSON (modals rendered on the server) carries the same tokens and noise as a page.
                return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $json) ?? $json;
            }
        }

        // Spreadsheet exports: what matters is the cells, not the bytes (the file embeds its creation time).
        if (($cells = self::spreadsheetCells($body)) !== null) {
            return $cells;
        }

        // Other files (PDFs, images) embed creation timestamps: byte comparison is meaningless.
        // Checking that the route still answers with the same kind of file is what matters.
        if (self::isBinary($body, $contentType)) {
            return '{binary ' . ($contentType !== null ? strtolower(trim(explode(';', $contentType)[0])) : 'content') . "}\n";
        }

        // Laravel's own error pages (404, 403, 500 …) are restyled by most majors: same page, new markup.
        if (preg_match(self::FRAMEWORK_ERROR_PAGE, $body, $m)) {
            return '{framework error page: ' . trim($m[1]) . "}\n";
        }

        // The session's CSRF token, wherever it appears (inline JS, data attributes, …).
        if (preg_match('/<meta\s+name=["\']csrf-token["\']\s+content=["\']([^"\']{20,})/i', $body, $m)
            || preg_match('/name=["\']_token["\'][^>]*?value=["\']([^"\']{20,})/i', $body, $m)) {
            $body = str_replace($m[1], '{csrf}', $body);
        }

        // Livewire's own markup, which every Livewire major renders differently (state attributes, the inline
        // styles and scripts of @livewireStyles/@livewireScripts, v3's Blade block markers): the framework's, not the app's.
        $body = preg_replace([
            '#(<!-- Livewire Styles -->)\s*<style\b.*?</style>#s',
            '#(<!-- Livewire Scripts -->)\s*(?:<script\b.*?</script>\s*)+#s',
            '#\s+wire:(?:initial-data|snapshot|effects)=(?:"[^"]*"|\'[^\']*\')#',
            '#<!--\[if (?:END)?BLOCK\]><!\[endif\]-->#',
            '#<!-- Livewire Component wire-end:[^>]* -->#',
            // Laravel 11+ renders @csrf with autocomplete="off".
            '#(value=["\']\{csrf\}["\'])\s+autocomplete=["\']off["\']#',
        ], ['$1{livewire}', "\$1{livewire}\n", '', '', '', '$1'], $body) ?? $body;

        // Livewire component ids, wherever they reappear: Livewire.find('…'), <!-- wire-end:… -->, @this.
        if (preg_match_all('/wire:id=["\']([A-Za-z0-9]{20})["\']/', $body, $ids)) {
            $body = str_replace(array_unique($ids[1]), '{wire-id}', $body);
        }

        $body = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $body) ?? $body;

        // Laravel 13 encodes JSON in pages (@js, Js::from) without escaping Unicode: "—" instead of "\u2014". Same value
        // for JavaScript; decode the escapes of non-ASCII characters on both sides so only real changes remain.
        // Inside JSON.parse('…') the escapes are doubled (\\u00e0): decoded too, the parsed value is the same.
        $body = preg_replace_callback('/(?<!\\\\)(?:\\\\){1,2}u([0-9a-fA-F]{4})/', static function (array $m): string {
            $code = hexdec($m[1]);

            return $code < 0x80 || ($code >= 0xD800 && $code <= 0xDFFF) ? $m[0] : mb_chr($code, 'UTF-8');
        }, $body) ?? $body;
        $body = self::withoutUniqids($body);

        // Indentation is the template engine's (Livewire 3's block markers shift it), not the page's content.
        $lines = array_map('trim', preg_split('/(?>\r\n|\n|\r)/', $body) ?: []);

        return trim(implode("\n", array_filter($lines, static fn (string $l) => $l !== ''))) . "\n";
    }

    public function normalizeLocation(?string $location, string $baseUrl): ?string
    {
        if ($location === null) {
            return null;
        }

        return str_replace(rtrim($baseUrl, '/'), '', $location) ?: '/';
    }

    /**
     * Query logs added in debug mode (e.g. DataTables' "queries": [{query, bindings, time}])
     * carry timings that differ on every request, and each Laravel major adds fields to them
     * (readWriteType in 11+). Only the SQL and its bindings describe the app's behavior.
     */
    private static function withoutTimings(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        if (array_key_exists('query', $data) && array_key_exists('time', $data)) {
            // Identifier quoting is the query builder's business (yajra 13 quotes `aggregate`), not the app's.
            return ['query' => is_string($data['query']) ? str_replace('`', '', $data['query']) : $data['query'], 'bindings' => $data['bindings'] ?? null];
        }

        return array_map(self::withoutTimings(...), $data);
    }

    /**
     * Gradus's test user in a JSON answer (the users list, /users/me): its dates are when Gradus created it and last
     * signed in, new at every check. The other users' dates, and the rest of this one, are compared.
     */
    private static function withoutTestUserDates(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        if (TestUser::isOurs(is_string($data['email'] ?? null) ? $data['email'] : null) || ($data['username'] ?? null) === TestUser::USERNAME) {
            foreach ($data as $key => $value) {
                if ($value !== null && preg_match('/^last_?(login|seen|active|activity)|_at$|At$/', (string) $key)) {
                    $data[$key] = '{date}';
                }
            }
        }

        return array_map(self::withoutTestUserDates(...), $data);
    }

    /**
     * uniqid() values (13 hex digits, the first 8 being the Unix time) change on every request: wire:key="{{ uniqid() }}",
     * x-on:show-modal6b018a74e0d8c. Only values whose time is within ten years of now are replaced, so ordinary hex
     * data is left alone.
     */
    private static function withoutUniqids(string $body): string
    {
        $now = time();

        return preg_replace_callback('/(?<![0-9a-f])[0-9a-f]{13}(?![0-9a-f])/', static function (array $m) use ($now) {
            return abs(hexdec(substr($m[0], 0, 8)) - $now) < 315_360_000 ? '{uniqid}' : $m[0];
        }, $body) ?? $body;
    }

    /**
     * An .xlsx file as text: each sheet by name, one line per row, cell values separated by tabs (shared and inline
     * strings resolved, numbers as stored). Styles, widths and document properties are left out: an export that
     * keeps its data but changes formatting is not a regression worth stopping for.
     */
    public static function spreadsheetCells(string $body): ?string
    {
        if (!str_starts_with($body, "PK\x03\x04") || !class_exists(\ZipArchive::class)) {
            return null;
        }
        $file = tempnam(sys_get_temp_dir(), 'lu-xlsx-');
        file_put_contents($file, $body);
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            @unlink($file);

            return null;
        }
        try {
            if ($zip->locateName('xl/workbook.xml') === false) {
                return null;
            }
            $strings = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false && ($doc = @simplexml_load_string($xml)) !== false) {
                foreach ($doc->si as $si) {
                    $strings[] = self::xlsxText($si);
                }
            }
            $targets = [];
            if (($xml = $zip->getFromName('xl/_rels/workbook.xml.rels')) !== false && ($rels = @simplexml_load_string($xml)) !== false) {
                foreach ($rels->Relationship as $rel) {
                    $targets[(string) $rel['Id']] = ltrim(preg_replace('#^/?xl/#', '', (string) $rel['Target']) ?? '', '/');
                }
            }
            $workbook = @simplexml_load_string((string) $zip->getFromName('xl/workbook.xml'));
            if ($workbook === false) {
                return null;
            }
            $out = "{spreadsheet}\n";
            foreach ($workbook->sheets->sheet as $sheet) {
                $id = (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
                $out .= '# Sheet: ' . $sheet['name'] . "\n";
                $data = @simplexml_load_string((string) $zip->getFromName('xl/' . ($targets[$id] ?? '')));
                if ($data === false) {
                    continue;
                }
                foreach ($data->sheetData->row ?? [] as $row) {
                    $cells = [];
                    foreach ($row->c as $c) {
                        $type = (string) $c['t'];
                        $value = match ($type) {
                            's' => $strings[(int) $c->v] ?? '',
                            'inlineStr' => self::xlsxText($c->is),
                            default => (string) $c->v,
                        };
                        $column = preg_replace('/\d+/', '', (string) $c['r']) ?? '';
                        $cells[] = ($column !== '' ? "{$column}=" : '') . str_replace(["\t", "\r", "\n"], ['\\t', '', '\\n'], $value);
                    }
                    $out .= implode("\t", $cells) . "\n";
                }
            }

            return $out;
        } finally {
            $zip->close();
            @unlink($file);
        }
    }

    private static function xlsxText(?\SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $text = '';
        foreach ($node->r as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    private static function isBinary(string $body, ?string $contentType): bool
    {
        $type = strtolower(trim(explode(';', (string) $contentType)[0]));
        if ($type !== '') {
            // Text is text/*, JSON/XML (incl. +json, +xml suffixes) and JavaScript. Not "xml" anywhere:
            // application/vnd.openxmlformats-… is an Excel file.
            $textual = str_starts_with($type, 'text/')
                || preg_match('#[/+](json|xml)$#', $type)
                || str_contains($type, 'javascript');

            return !$textual;
        }

        return $body !== '' && (str_contains($body, "\0") || !mb_check_encoding($body, 'UTF-8'));
    }

    private static function sortKeys(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        if (!array_is_list($data)) {
            ksort($data);
        }

        return array_map(self::sortKeys(...), $data);
    }
}
