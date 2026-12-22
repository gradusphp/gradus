<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Laravel 11 limits eager-loaded relations by itself (limit() in a with() closure counts per parent), which is all that
 * staudenmeir/eloquent-eager-limit did up to Laravel 10. Its trait replaces the query grammar with one that Laravel 12
 * builds in another way ("Too few arguments to function Grammar::__construct()"): the models drop it.
 */
final class EagerLimitRule implements CodeRule
{
    private const TRAIT = 'staudenmeir\eloquenteagerlimit\haseagerlimit';

    public function id(): string
    {
        return 'laravel11-eager-limit';
    }

    public function title(): string
    {
        return 'Laravel 11: limits on eager-loaded relations are built in (the HasEagerLimit trait goes)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11) && isset($step->lockedBefore['staudenmeir/eloquent-eager-limit']);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'HasEagerLimit') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if ($node instanceof Stmt\Use_ && count($node->uses) === 1 && self::is($node->uses[0]->name->toString())) {
                    self::cut($edits, $code, $node);
                } elseif ($node instanceof Stmt\TraitUse && $node->adaptations === []) {
                    $kept = array_filter($node->traits, static fn (Node\Name $t) => !self::is(ClassIndex::resolved($t)));
                    if (count($kept) === count($node->traits)) {
                        continue;
                    }
                    if ($kept === []) {
                        self::cut($edits, $code, $node);
                    } else {
                        $edits->replace($node->traits[0]->getStartFilePos(), $node->traits[array_key_last($node->traits)]->getEndFilePos() + 1,
                            implode(', ', array_map(static fn (Node\Name $t) => SourceEdits::text($code, $t), $kept)));
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    private static function is(string $class): bool
    {
        return strtolower(ltrim($class, '\\')) === self::TRAIT;
    }

    /** The statement, with its line when nothing else is on it. */
    private static function cut(SourceEdits $edits, string $code, Node $node): void
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos() + 1;
        $line = strrpos(substr($code, 0, $start), "\n");
        if ($line !== false && trim(substr($code, $line, $start - $line)) === '' && preg_match('/\G[ \t]*(?>\r\n|\n|\r)/', $code, $m, 0, $end)) {
            $start = $line + 1;
            $end += strlen($m[0]);
        }
        $edits->replace($start, $end, '');
    }
}
