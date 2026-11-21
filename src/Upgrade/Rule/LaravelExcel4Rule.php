<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Laravel Excel 4 declares native return types on its concerns: implementations without them are a
 * fatal error. Adds the declared types to the app's exports and imports. styles() may style the sheet
 * directly and return nothing, so it also gets an explicit `return null;`.
 */
final class LaravelExcel4Rule implements CodeRule
{
    /** concern => [method => return type] */
    private const RETURN_TYPES = [
        'Maatwebsite\\Excel\\Concerns\\FromCollection' => ['collection' => '\\Illuminate\\Support\\Enumerable'],
        'Maatwebsite\\Excel\\Concerns\\FromArray' => ['array' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithHeadings' => ['headings' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithMapping' => ['map' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithStyles' => ['styles' => '?array'],
        'Maatwebsite\\Excel\\Concerns\\WithEvents' => ['registerEvents' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithColumnWidths' => ['columnWidths' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithColumnFormatting' => ['columnFormats' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithTitle' => ['title' => 'string'],
        'Maatwebsite\\Excel\\Concerns\\WithMultipleSheets' => ['sheets' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithValidation' => ['rules' => 'array'],
        'Maatwebsite\\Excel\\Concerns\\WithBatchInserts' => ['batchSize' => 'int'],
        'Maatwebsite\\Excel\\Concerns\\WithChunkReading' => ['chunkSize' => 'int'],
    ];

    /** Methods whose type depends on the app: listed for review instead. */
    private const REVIEW = ['Maatwebsite\\Excel\\Concerns\\FromQuery' => 'query', 'Maatwebsite\\Excel\\Concerns\\ToModel' => 'model', 'Maatwebsite\\Excel\\Concerns\\FromView' => 'view'];

    public function id(): string
    {
        return 'laravel-excel4-return-types';
    }

    public function title(): string
    {
        return 'Laravel Excel 4: native return types on exports and imports';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('maatwebsite/excel', 4);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'Maatwebsite\\Excel') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $parser = SourceEdits::parser();
            $parser->parse($code);
            $tokens = $parser->getTokens();

            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_) {
                    continue;
                }
                $concerns = array_map(static fn (Name $n) => ltrim((string) ($n->getAttribute('resolvedName') ?? $n)->toString(), '\\'), $class->implements);
                foreach ($class->getMethods() as $method) {
                    $name = $method->name->toString();
                    foreach ($concerns as $concern) {
                        if ((self::REVIEW[$concern] ?? null) === $name && $method->returnType === null) {
                            $notes[] = "{$relative}: {$name}() needs the return type declared by {$concern} in Laravel Excel 4; add it by hand.";
                        }
                        $type = self::RETURN_TYPES[$concern][$name] ?? null;
                        if ($type === null || $method->returnType !== null) {
                            continue;
                        }
                        $close = self::closingParenOfParams($tokens, $method);
                        if ($close === null) {
                            continue;
                        }
                        $edits->insert($close + 1, ": {$type}");
                        if ($name === 'styles' && $method->stmts !== null && !self::returnsSomething($method)) {
                            $last = end($method->stmts);
                            $last !== false
                                ? $edits->insert($last->getEndFilePos() + 1, "\n\n" . self::bodyIndent($code, $method) . 'return null;')
                                : $edits->insert($method->getEndFilePos(), self::closingIndent($code, $method) . "    return null;\n" . self::closingIndent($code, $method));
                        }
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @param list<\PhpParser\Token> $tokens */
    private static function closingParenOfParams(array $tokens, Stmt\ClassMethod $method): ?int
    {
        $nameEnd = $method->name->getEndFilePos();
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token->pos <= $nameEnd) {
                continue;
            }
            if ($token->text === '(') {
                $depth++;
            } elseif ($token->text === ')' && --$depth === 0) {
                return $token->pos;
            }
        }

        return null;
    }

    private static function returnsSomething(Stmt\ClassMethod $method): bool
    {
        foreach (SourceEdits::walk($method->stmts ?? []) as $node) {
            if (!$node instanceof Stmt\Return_) {
                continue;
            }
            // Only a return of the method itself counts, not one inside a closure in its body.
            for ($owner = $node->getAttribute('parent'); $owner !== null && $owner !== $method; $owner = $owner->getAttribute('parent')) {
                if ($owner instanceof \PhpParser\Node\FunctionLike) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    private static function bodyIndent(string $code, Stmt\ClassMethod $method): string
    {
        $last = end($method->stmts);
        if ($last !== false) {
            $lineStart = strrpos(substr($code, 0, $last->getStartFilePos()), "\n");

            return (string) preg_replace('/\S.*$/s', '', substr($code, $lineStart + 1, $last->getStartFilePos() - $lineStart - 1));
        }

        return self::closingIndent($code, $method) . '    ';
    }

    private static function closingIndent(string $code, Stmt\ClassMethod $method): string
    {
        $end = $method->getEndFilePos();
        $lineStart = strrpos(substr($code, 0, $end), "\n");
        $prefix = substr($code, $lineStart + 1, $end - $lineStart - 1);

        return preg_match('/^\s*$/', $prefix) ? $prefix : '    ';
    }
}
