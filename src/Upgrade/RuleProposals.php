<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * Rules proposed for Gradus itself: a fix the agent made that every app on the same versions would need (a contract
 * method Laravel added, an API a package renamed). The agent writes it in its reply ("## Rule proposal: …"), without
 * the app's code; Gradus keeps it in the copy (.gradus/rule-proposals/), and the owner reads it, edits it and sends
 * it, or not, with `gradus propose-rule`. Nothing is ever sent on its own.
 */
final class RuleProposals
{
    public const DIR = '.gradus/rule-proposals';
    public const HEADING = 'Rule proposal';
    private const SENT = 'sent.json';

    /** Hosts a proposal can name without a warning: documentation and code everyone reads. */
    private const PUBLIC_HOSTS = ['github.com', 'laravel.com', 'php.net', 'www.php.net', 'packagist.org', 'getgradus.dev', 'symfony.com', 'carbon.nesbot.com', 'docs.phpunit.de', 'getrector.com'];

    /**
     * The proposals in an agent's reply: each "## Rule proposal: <title>" section, up to the next heading.
     *
     * @return list<array{title: string, body: string}>
     */
    public static function in(string $reply): array
    {
        $found = [];
        $parts = preg_split('/^#{2,3}\s*' . self::HEADING . ':?\s*(.*)$/miu', $reply, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $title = trim($parts[$i]);
            $body = trim((string) preg_split('/^#{1,3}\s/mu', $parts[$i + 1])[0]);
            if ($title !== '' && $body !== '') {
                $found[] = ['title' => mb_strimwidth($title, 0, 120, '…'), 'body' => $body];
            }
        }

        return $found;
    }

    /**
     * Keeps each new proposal as a Markdown file in the copy, with where it was found. A title already kept is not
     * written twice (the agent may propose the same rule in every attempt).
     *
     * @param list<array{title: string, body: string}> $proposals
     * @return list<string> files written, relative to the copy
     */
    public static function save(string $copy, array $proposals, string $stepLabel, string $agent, string $version): array
    {
        $dir = "{$copy}/" . self::DIR;
        $known = array_map(static fn (array $p) => strtolower($p['title']), self::all($copy));
        $written = [];
        foreach ($proposals as $p) {
            if (in_array(strtolower($p['title']), $known, true)) {
                continue;
            }
            @mkdir($dir, 0700, true);
            $n = count(glob("{$dir}/*.md") ?: []) + 1;
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($p['title'])), '-');
            $file = sprintf('%s/%02d-%s.md', self::DIR, $n, substr($slug, 0, 60));
            file_put_contents("{$copy}/{$file}", "# " . self::HEADING . ": {$p['title']}\n\n" . self::redact($p['body'], $copy) . "\n\n---\n"
                . "Found during {$stepLabel}, by {$agent}, with Gradus {$version}.\n");
            $known[] = strtolower($p['title']);
            $written[] = $file;
        }

        return $written;
    }

    /** A new, empty proposal for the owner to fill in (a fix the agent made without proposing it, or one of their own). */
    public static function blank(string $copy, string $version): string
    {
        @mkdir("{$copy}/" . self::DIR, 0700, true);
        $n = count(glob("{$copy}/" . self::DIR . '/*.md') ?: []) + 1;
        $file = sprintf('%s/%02d-new.md', self::DIR, $n);
        file_put_contents("{$copy}/{$file}", "# " . self::HEADING . ": <one line: the change every app on these versions needs>\n\n"
            . "Versions: <Laravel, PHP or package versions where it is needed>\n"
            . "Error: <what an app without the fix gets, with the framework's or the package's class and method names>\n"
            . "Fix: <the general change, in a few lines; a small made-up example is welcome, never your app's code>\n"
            . "Same behavior because: <why the app behaves as before>\n\n---\nWritten by hand, with Gradus {$version}.\n");

        return $file;
    }

    /** @return list<array{file: string, title: string, text: string, sent: ?string}> the copy's proposals, oldest first */
    public static function all(string $copy): array
    {
        $sent = self::sent($copy);
        $all = [];
        foreach (glob("{$copy}/" . self::DIR . '/*.md') ?: [] as $path) {
            $text = (string) file_get_contents($path);
            $title = preg_match('/^#\s*' . self::HEADING . ':?\s*(.+)$/miu', $text, $m) ? trim($m[1]) : basename($path, '.md');
            $file = self::DIR . '/' . basename($path);
            $all[] = ['file' => $file, 'title' => $title, 'text' => $text, 'sent' => $sent[$file] ?? null];
        }

        return $all;
    }

    public static function markSent(string $copy, string $file, string $where): void
    {
        $sent = self::sent($copy);
        $sent[$file] = $where;
        file_put_contents("{$copy}/" . self::DIR . '/' . self::SENT, json_encode($sent, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** @return array<string, string> file => issue URL (or how it was sent) */
    private static function sent(string $copy): array
    {
        $data = json_decode((string) @file_get_contents("{$copy}/" . self::DIR . '/' . self::SENT), true);

        return is_array($data) ? array_map('strval', $data) : [];
    }

    /** Paths of this machine become placeholders: the copy, the project it came from, the home folder. */
    public static function redact(string $text, string $copy, string $source = ''): string
    {
        $home = rtrim((string) (getenv('HOME') ?: getenv('USERPROFILE') ?: ''), '/\\');
        foreach (array_filter([[$copy, '<app>'], [$source, '<project>'], [$home, '~']], static fn (array $p) => strlen($p[0]) > 1) as [$path, $placeholder]) {
            $text = str_replace([$path, str_replace('/', '\\', $path)], $placeholder, $text);
        }

        return $text;
    }

    /**
     * What looks private in a proposal, for the owner to check before sending: e-mail addresses, hosts and IP
     * addresses, long tokens, passwords, and the app's own namespaces (from its composer.json).
     *
     * @return list<string>
     */
    public static function privateHints(string $text, string $copy): array
    {
        $hints = [];
        if (preg_match_all('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', $text, $m)) {
            $emails = array_filter($m[0], static fn (string $e) => !preg_match('/@(example\.(com|org|net)|sandbox\.invalid|localhost)$/i', $e));
            if ($emails !== []) {
                $hints[] = 'e-mail addresses: ' . implode(', ', array_unique($emails));
            }
        }
        if (preg_match_all('#https?://([^/\s)>\]]+)#i', $text, $m)) {
            $hosts = array_filter(array_unique(array_map('strtolower', $m[1])), static fn (string $h) => !in_array($h, self::PUBLIC_HOSTS, true) && !str_ends_with($h, '.laravel.com') && !in_array($h, ['localhost', '127.0.0.1'], true));
            if ($hosts !== []) {
                $hints[] = 'web addresses: ' . implode(', ', $hosts);
            }
        }
        if (preg_match_all('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $text, $m)) {
            $ips = array_filter(array_unique($m[0]), static fn (string $ip) => !in_array($ip, ['127.0.0.1', '0.0.0.0'], true) && !self::looksLikeVersion($ip));
            if ($ips !== []) {
                $hints[] = 'IP addresses: ' . implode(', ', $ips);
            }
        }
        if (preg_match('/\b[A-Za-z0-9+\/_-]{32,}={0,2}/', $text)) {
            $hints[] = 'a long token (a key or a password?)';
        }
        if (preg_match('/(?<![a-z])(password|passwd|secret|api[_-]?key|token)\s*[=:]\s*\S+/i', $text)) {
            $hints[] = 'something set as a password, secret, key or token';
        }
        $composer = json_decode((string) @file_get_contents("{$copy}/composer.json"), true);
        $namespaces = array_keys(is_array($composer) ? (array) ($composer['autoload']['psr-4'] ?? []) : []);
        foreach ($namespaces as $ns) {
            $ns = rtrim((string) $ns, '\\');
            if ($ns !== '' && !in_array($ns, ['App', 'Database', 'Database\Factories', 'Database\Seeders', 'Tests'], true) && preg_match('/\b' . preg_quote($ns, '/') . '\\\\/', $text)) {
                $hints[] = "the app's own namespace {$ns}\\";
            }
        }
        if (str_contains($text, '<app>') || str_contains($text, '<project>')) {
            $hints[] = 'paths of the app (shown as <app> or <project>): a file name can tell what the app is';
        }

        return $hints;
    }

    private static function looksLikeVersion(string $dotted): bool
    {
        // 8.3.0.1 is a version; addresses start at 10 or more far more often than not (10.x, 172.x, 192.168.x, public ones).
        return (int) explode('.', $dotted)[0] < 10;
    }
}
