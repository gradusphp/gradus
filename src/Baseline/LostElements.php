<?php

declare(strict_types=1);

namespace Gradus\Baseline;

/**
 * What most pages of the app showed before the upgrade and none shows now: a logo, a link in the menu, a label. Each page
 * still answers, and says it changed like a hundred others; only all of them together tell that something went (a
 * package's view the app had customized, which the new version no longer uses). Something to look at, never a break.
 */
final class LostElements
{
    /** Share of the pages (of a part of the app) an element must have been on, and the fewest pages that say anything. */
    private const SHARE = 0.6;
    private const FEWEST = 3;

    /** Filament 2's own labels, which Filament 3 words another way: the buttons are still there. */
    private const REWORDED = ['toggle light mode', 'toggle dark mode', 'open actions', 'reset filters', 'no notifications here', 'please check again later'];

    /**
     * @param array<string, Snapshot> $before
     * @param array<string, string> $bodiesBefore
     * @param array<string, Snapshot> $after
     * @param array<string, string> $bodiesAfter
     * @return list<string> 'the image "logo.svg"', 'the link to https://…', 'the text "Example Company"'
     */
    public static function between(array $before, array $bodiesBefore, array $after, array $bodiesAfter): array
    {
        $groups = [];
        $now = '';
        foreach ($before as $path => $snapshot) {
            if (!self::shown($snapshot) || !isset($after[$path]) || !self::shown($after[$path])) {
                continue;
            }
            $elements = self::elements($bodiesBefore[$path] ?? '');
            $groups[''][] = $elements;
            // The site and its admin panel have a layout each.
            $groups[explode('/', trim((string) strtok($path, '?'), '/'))[0] . '/'][] = $elements;
        }
        foreach ($after as $path => $snapshot) {
            $now .= self::shown($snapshot) ? self::flat($bodiesAfter[$path] ?? '') . "\n" : '';
        }
        $lost = [];
        foreach ($groups as $pages) {
            if (count($pages) < self::FEWEST) {
                continue;
            }
            $seen = [];
            foreach ($pages as $elements) {
                foreach ($elements as $name => $needle) {
                    $seen[$name] = [($seen[$name][0] ?? 0) + 1, $needle];
                }
            }
            foreach ($seen as $name => [$times, $needle]) {
                if ($times >= max(self::FEWEST, self::SHARE * count($pages)) && !str_contains($now, $needle)) {
                    $lost[$name] = true;
                }
            }
        }

        return array_map('strval', array_keys($lost));
    }

    private static function shown(Snapshot $snapshot): bool
    {
        return $snapshot->status === 200 && str_starts_with((string) $snapshot->contentType, 'text/html');
    }

    /** @return array<string, string> how it is told => what to look for in the pages of today */
    private static function elements(string $body): array
    {
        $body = (string) preg_replace('#<(script|style|template|noscript|head)\b.*?</\1>|<!--.*?-->#si', ' ', $body);
        $found = [];
        preg_match_all('#<img\b[^>]*?\ssrc=["\']([^"\']+)["\']#i', $body, $images);
        foreach ($images[1] as $src) {
            $file = basename((string) parse_url(html_entity_decode($src), PHP_URL_PATH));
            // Without the hash a build adds: logo-BvX3a9Qz.svg, logo.4f2a91c0.svg.
            if (!str_starts_with($src, 'data:') && preg_match('/^(.+?)(?:[-.][A-Za-z0-9_]{8,})?\.(?:svg|png|jpe?g|gif|webp|avif|ico)$/i', $file, $m)) {
                $found["the image \"{$file}\""] = self::flat($m[1]);
            }
        }
        preg_match_all('#<a\b[^>]*?\shref=["\']([^"\']+)["\']#i', $body, $links);
        foreach ($links[1] as $href) {
            $href = html_entity_decode($href);
            if (preg_match('#^(?:https?:)?//[^/]+|^/\w#', $href)) {
                $found["the link to {$href}"] = self::flat(rtrim((string) preg_replace('/[?\#].*$/', '', $href), '/'));
            }
        }
        foreach (preg_split('/<[^>]*>/', $body) ?: [] as $text) {
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
            if (mb_strlen($text) <= 40 && preg_match('/\p{L}{3}/u', $text) && !preg_match('/\d|[{}<>]/', $text) && !in_array(mb_strtolower($text), self::REWORDED, true)) {
                $found["the text \"{$text}\""] = self::flat($text);
            }
        }

        return $found;
    }

    private static function flat(string $body): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', html_entity_decode($body, ENT_QUOTES | ENT_HTML5)));
    }
}
