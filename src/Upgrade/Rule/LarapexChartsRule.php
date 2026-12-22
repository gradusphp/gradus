<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;

/** Larapex Charts 9 turned addData('Sales', $values) around: the values come first, then the name. */
final class LarapexChartsRule implements CodeRule
{
    public function id(): string
    {
        return 'larapex-charts9-add-data';
    }

    public function title(): string
    {
        return 'Larapex Charts 9: addData() takes the values first, then their name';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('arielmejiadev/larapex-charts', 9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'routes', 'database', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = self::convert($code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    public static function convert(string $code): string
    {
        if (!str_contains($code, 'LarapexChart') || !str_contains($code, 'addData')) {
            return $code;
        }
        $edits = new SourceEdits();
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
            if (!($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) || !$node->name instanceof Identifier || $node->name->toLowerString() !== 'adddata' || count($node->args) !== 2) {
                continue;
            }
            [$name, $values] = $node->args;
            if (!$name instanceof Arg || !$values instanceof Arg || $name->unpack || $values->unpack || $name->name !== null || $values->name !== null || $name->value instanceof Expr\Array_) {
                continue;
            }
            $edits->replace($name->getStartFilePos(), $name->getEndFilePos() + 1, SourceEdits::text($code, $values));
            $edits->replace($values->getStartFilePos(), $values->getEndFilePos() + 1, SourceEdits::text($code, $name));
        }

        return $edits->applyTo($code);
    }
}
