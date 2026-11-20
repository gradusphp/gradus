<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

/**
 * Removes what legitimately changes between two identical requests (CSRF
 * tokens, nonces, asset hashes) so that what remains is the application's
 * actual behavior.
 */
final class ResponseNormalizer
{
    private const PATTERNS = [
        // <meta name="csrf-token" content="…">
        '/(<meta\s+name=["\']csrf-token["\']\s+content=["\'])[^"\']*/i' => '$1{csrf}',
        // <input type="hidden" name="_token" value="…"> in either attribute order
        '/(name=["\']_token["\'][^>]*?value=["\'])[^"\']*/i' => '$1{csrf}',
        '/(value=["\'])[^"\']*(["\'][^>]*?name=["\']_token["\'])/i' => '$1{csrf}$2',
        // window.Laravel = {csrfToken: "…"} and similar inline config
        '/(["\']?csrf_?token["\']?\s*[:=]\s*["\'])[^"\']*/i' => '$1{csrf}',
        '/(\snonce=["\'])[^"\']*/i' => '$1{nonce}',
        // Laravel Mix cache busting: app.js?id=3f2a…
        '/(\.(?:js|css|png|jpe?g|svg|webp|woff2?))\?(?:id|v|ver|version)=[\w.-]+/i' => '$1',
        // Vite build hashes: /build/assets/app-BxY12abc.js
        '#(/build/assets/[\w.-]+?)-[A-Za-z0-9_-]{8,}\.(js|css)#' => '$1.$2',
    ];

    public function normalize(string $body, ?string $contentType, string $baseUrl): string
    {
        if ($contentType !== null && str_contains($contentType, 'json')) {
            $data = json_decode($body, true);
            if ($data !== null || trim($body) === 'null') {
                return json_encode(self::sortKeys($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            }
        }

        // Absolute URLs to the instance itself become relative, so a baseline can be compared across hosts.
        $body = str_replace([rtrim($baseUrl, '/'), str_replace('/', '\/', rtrim($baseUrl, '/'))], '', $body);
        $body = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $body) ?? $body;

        $lines = array_map('rtrim', preg_split('/\R/', $body) ?: []);

        return trim(implode("\n", array_filter($lines, static fn (string $l) => $l !== ''))) . "\n";
    }

    public function normalizeLocation(?string $location, string $baseUrl): ?string
    {
        if ($location === null) {
            return null;
        }

        return str_replace(rtrim($baseUrl, '/'), '', $location) ?: '/';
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
