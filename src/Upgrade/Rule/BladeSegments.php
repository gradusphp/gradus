<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

/**
 * The PHP inside a Blade template, as parseable fragments: @php … @endphp blocks, {{ }} and {!! !!}
 * echoes, and the arguments of directives such as @if(…). Each fragment comes with the offset of its
 * code in the template and the length of the prefix added to make it parse, so AST offsets map back.
 */
final class BladeSegments
{
    /** @return list<array{int, string, int}> [offset of the code in the template, parseable PHP, prefix length] */
    public static function of(string $template): array
    {
        $segments = [];

        preg_match_all('/@php\b(?!\s*\()(.*?)@endphp/s', $template, $blocks, PREG_OFFSET_CAPTURE);
        foreach ($blocks[1] as [$code, $offset]) {
            $segments[] = self::fragment($code, $offset, false);
        }

        preg_match_all('/\{\{(?!--)(.*?)\}\}|\{!!(.*?)!!\}/s', $template, $echoes, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($echoes[0] as $i => $_) {
            [$code, $offset] = $echoes[1][$i][0] !== null ? $echoes[1][$i] : $echoes[2][$i];
            if (!self::insideAny($offset, $blocks[0])) {
                $segments[] = self::fragment((string) $code, (int) $offset, true);
            }
        }

        preg_match_all('/@(?!php\b|endphp\b)[a-zA-Z]\w*\s*\(/', $template, $directives, PREG_OFFSET_CAPTURE);
        foreach ($directives[0] as [$match, $offset]) {
            $open = $offset + strlen($match) - 1;
            $close = self::matchingParen($template, $open);
            if ($close !== null && !self::insideAny($offset, $blocks[0])) {
                $segments[] = self::fragment(substr($template, $open + 1, $close - $open - 1), $open + 1, true);
            }
        }

        return $segments;
    }

    /** @return array{int, string, int} */
    private static function fragment(string $code, int $offset, bool $expression): array
    {
        $prefix = $expression ? '<?php return ' : "<?php\n";

        return [$offset, $prefix . $code . ($expression ? ';' : ''), strlen($prefix)];
    }

    /** @param list<array{string, int}> $ranges */
    private static function insideAny(int $offset, array $ranges): bool
    {
        foreach ($ranges as [$text, $start]) {
            if ($offset >= $start && $offset < $start + strlen($text)) {
                return true;
            }
        }

        return false;
    }

    private static function matchingParen(string $text, int $open): ?int
    {
        $depth = 0;
        $quote = null;
        for ($i = $open, $n = strlen($text); $i < $n; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')' && --$depth === 0) {
                return $i;
            } elseif ($c === "\n" && $depth === 1 && $i - $open > 2000) {
                return null;
            }
        }

        return null;
    }
}
