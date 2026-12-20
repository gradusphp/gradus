<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;

/**
 * Monolog 3 (Laravel 10) hands a log record over as an object, \Monolog\LogRecord, where it was an array. The app's own
 * formatters, handlers and processors that still say `array $record` no longer load, and with them nothing is logged.
 * Their types follow the library's; the object is read like the array was ($record['message']), so the code stays.
 */
final class MonologRecordRule implements CodeRule
{
    private const RECORD = 'Monolog\\LogRecord';

    public function id(): string
    {
        return 'monolog3-record';
    }

    public function title(): string
    {
        return 'Monolog 3: the app\'s formatters, handlers and processors take a LogRecord instead of an array';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('monolog/monolog', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/\b(?:extends|implements)\b/', $code) || !str_contains($code, 'array') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                foreach ($class instanceof Stmt\Class_ ? $class->getMethods() : [] as $method) {
                    $library = $index->libraryMethod($class, $method->name->toString());
                    if ($library === null || !str_starts_with($library['owner'], 'Monolog\\')) {
                        continue;
                    }
                    foreach ($method->params as $i => $param) {
                        if (self::isArray($param->type) && self::isRecord($library['method']->params[$i]->type ?? null)) {
                            $edits->replace($param->type->getStartFilePos(), $param->type->getEndFilePos() + 1, '\\' . self::RECORD);
                            $name = preg_quote((string) $param->var->name, '/');
                            if (preg_match('/\b(?:array_\w+|is_array)\([^;]*\$' . $name . '\s*[,)]|\$' . $name . '\[\'(?!extra\'|formatted\')\w+\'\]\s*=[^=>]/', SourceEdits::text($code, $method))) {
                                $notes[] = "{$relative}:{$method->getStartLine()}: {$method->name->toString()}() treats the log record as an array (array functions, or a write to one of its fields): Monolog 3's LogRecord is read like one, and changed with \$record->with(…).";
                            }
                        }
                    }
                    if (self::isArray($method->returnType) && self::isRecord($library['method']->returnType)) {
                        $edits->replace($method->returnType->getStartFilePos(), $method->returnType->getEndFilePos() + 1, '\\' . self::RECORD);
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

    private static function isArray(?Node $type): bool
    {
        return $type instanceof Identifier && strtolower($type->toString()) === 'array';
    }

    private static function isRecord(?Node $type): bool
    {
        return $type instanceof Node\Name && ClassIndex::resolved($type) === self::RECORD;
    }
}
