<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Laravel 11 removed unsignedDecimal(), unsignedDouble() and unsignedFloat() from migrations ("Method … does not
 * exist": a fresh database, the tests' one, can no longer be built). The upgrade guide's replacement is the column
 * type with ->unsigned():
 *
 *     $table->unsignedDecimal('price', 8, 2)   →   $table->decimal('price', 8, 2)->unsigned()
 *
 * double() and float() no longer take total digits and places in Laravel 11 (floating-point types were made the same
 * on every database), so those arguments go; the existing columns are not changed, only a database built anew.
 */
final class UnsignedFloatColumnsRule implements CodeRule
{
    private const TYPES = ['unsigneddecimal' => 'decimal', 'unsigneddouble' => 'double', 'unsignedfloat' => 'float'];

    public function id(): string
    {
        return 'laravel11-unsigned-float-columns';
    }

    public function title(): string
    {
        return 'Laravel 11: unsignedDecimal/Double/Float() in migrations → decimal/double/float()->unsigned()';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $dropped = [];
        foreach (PhpFiles::in($projectPath, ['database']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/unsigned(Decimal|Double|Float)\s*\(/i', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $call) {
                if (!$call instanceof Expr\MethodCall || !$call->name instanceof Node\Identifier || !isset(self::TYPES[strtolower($call->name->toString())]) || $call->getArgs() === []) {
                    continue;
                }
                $type = self::TYPES[strtolower($call->name->toString())];
                $args = $call->getArgs();
                $kept = $type === 'decimal' ? $args : [$args[0]];
                if (count($kept) < count($args)) {
                    $dropped[] = "{$relative}:{$call->getStartLine()}";
                }
                $edits->replace($call->getStartFilePos(), $call->getEndFilePos() + 1, SourceEdits::text($code, $call->var) . "->{$type}("
                    . implode(', ', array_map(static fn (Node\Arg $a) => SourceEdits::text($code, $a), $kept)) . ')->unsigned()');
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $dropped === [] ? [] : [
            'Laravel 11 double() and float() take no total digits and places: they were dropped at ' . implode(', ', $dropped) . '. Existing columns do not change; a database built from the migrations gets standard DOUBLE/FLOAT columns.',
        ]);
    }
}
