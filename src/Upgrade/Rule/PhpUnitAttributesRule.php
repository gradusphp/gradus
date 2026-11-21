<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node\Stmt;

/**
 * PHPUnit 12 ignores metadata in doc comments without a warning: @dataProvider tests then run
 * without data and fail, data sets disappear, @test methods stop running at all. The annotations
 * become attributes (supported since PHPUnit 10, so the result also runs on the old version).
 */
final class PhpUnitAttributesRule implements CodeRule
{
    private const ATTRIBUTES = [
        'test' => 'Test',
        'dataProvider' => 'DataProvider',
        'depends' => 'Depends',
        'group' => 'Group',
        'testWith' => null, // needs JSON parsing: reported, not converted
    ];

    public function id(): string
    {
        return 'phpunit12-attributes';
    }

    public function title(): string
    {
        return 'PHPUnit 12: doc-comment annotations → attributes (PHPUnit 12 silently ignores annotations)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('phpunit/phpunit', 12);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/@(test|dataProvider|depends|group|testWith)\b/', $code)) {
                continue;
            }
            $stmts = SourceEdits::parse($code);
            if ($stmts === null) {
                $notes[] = "{$relative}: does not parse; annotations not converted.";
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof Stmt\ClassMethod || ($doc = $node->getDocComment()) === null) {
                    continue;
                }
                [$attributes, $keptLines, $unsupported] = self::convert($doc->getText());
                foreach ($unsupported as $tag) {
                    $notes[] = "{$relative}: @{$tag} on {$node->name} is not converted automatically.";
                }
                if ($attributes === []) {
                    continue;
                }
                $indent = self::indentBefore($code, $doc->getStartFilePos());
                $replacement = $keptLines === null ? '' : $keptLines . "\n" . $indent;
                $replacement .= implode("\n" . $indent, $attributes);
                $edits->replace($doc->getStartFilePos(), $doc->getEndFilePos() + 1, $replacement);
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /**
     * @return array{list<string>, ?string, list<string>} attributes, the doc comment without the converted tags
     *         (null when nothing is left), unsupported tags found
     */
    private static function convert(string $doc): array
    {
        $attributes = [];
        $unsupported = [];
        $kept = [];
        if (!str_contains($doc, "\n")) {
            // /** @test */ on one line
            $doc = "/**\n * " . trim(substr($doc, 3, -2)) . "\n */";
        }
        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            if (preg_match('/^\s*\*?\s*@(\w+)(?:\s+(.+?))?\s*$/', $line, $m) && array_key_exists($m[1], self::ATTRIBUTES)) {
                $class = self::ATTRIBUTES[$m[1]];
                $value = trim($m[2] ?? '');
                if ($class === null || ($class !== 'Test' && $value === '')) {
                    $unsupported[] = $m[1];
                    $kept[] = $line;
                    continue;
                }
                $attributes[] = self::attribute($class, $value);
                continue;
            }
            $kept[] = $line;
        }

        $text = implode("\n", $kept);
        $empty = trim((string) preg_replace('#^/\*\*|\*/$|^\s*\*#m', '', $text)) === '';

        return [$attributes, $empty ? null : $text, $unsupported];
    }

    private static function attribute(string $class, string $value): string
    {
        $fqcn = '\\PHPUnit\\Framework\\Attributes\\';
        if ($class === 'Test') {
            return "#[{$fqcn}Test]";
        }
        // @dataProvider Other\Class::method → DataProviderExternal; @depends Other::method → DependsExternal
        if (str_contains($value, '::') && in_array($class, ['DataProvider', 'Depends'], true)) {
            [$owner, $method] = explode('::', $value, 2);

            return "#[{$fqcn}{$class}External(\\" . ltrim($owner, '\\') . "::class, '" . addslashes(rtrim($method, '()')) . "')]";
        }

        return "#[{$fqcn}{$class}('" . addslashes(rtrim($value, '()')) . "')]";
    }

    private static function indentBefore(string $code, int $offset): string
    {
        $lineStart = strrpos(substr($code, 0, $offset), "\n");
        $prefix = substr($code, $lineStart === false ? 0 : $lineStart + 1, $offset - ($lineStart === false ? 0 : $lineStart + 1));

        return preg_match('/^\s*$/', $prefix) ? $prefix : '    ';
    }
}
