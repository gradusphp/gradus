<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Carbon 3 (Laravel 12) makes diffIn*() return signed floats; Carbon 2 returned absolute integers.
 * Every call keeps its old result with (int) abs(...). Calls that pass $absolute explicitly already
 * chose their sign, so they only get the (int).
 */
final class CarbonDiffInRule implements CodeRule
{
    private int $inStrings = 0;

    private const DIRECTORIES = ['app', 'routes', 'config', 'database', 'resources/views'];

    public function id(): string
    {
        return 'carbon3-diff-in';
    }

    public function title(): string
    {
        return 'Carbon 3: keep Carbon 2 diffIn*() results with (int) abs()';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12) || $step->packageReachesMajor('nesbot/carbon', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, self::DIRECTORIES) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'diffIn')) {
                continue;
            }
            $edits = new SourceEdits();
            $this->inStrings = 0;
            if (str_ends_with($relative, '.blade.php')) {
                $handled = 0;
                foreach (BladeSegments::of($code) as [$offset, $php, $prefixLength]) {
                    $handled += $this->collect($php, $offset - $prefixLength, $edits);
                }
                if ($handled < preg_match_all('/->diffIn[A-Z]\w*\s*\(/', $code)) {
                    $notes[] = "{$relative}: some diffIn*() calls are in Blade syntax this rule does not read; check them by hand.";
                }
            } else {
                $this->collect($code, 0, $edits);
            }
            if ($this->inStrings > 0) {
                $notes[] = "{$relative}: {$this->inStrings} diffIn*() call(s) inside a string (\"{\$a->diffInDays(\$b)}\"): Carbon 3 prints a signed float there; check by hand.";
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @return int number of diffIn*() calls found (changed or already safe) */
    private function collect(string $php, int $shift, SourceEdits $edits): int
    {
        $stmts = SourceEdits::parse($php);
        if ($stmts === null) {
            return 0;
        }
        $found = 0;
        foreach (SourceEdits::walk($stmts) as $node) {
            if (!($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall)
                || !$node->name instanceof Node\Identifier || !preg_match('/^diffIn[A-Z]\w*$/', $node->name->toString())) {
                continue;
            }
            $found++;
            if (self::insideString($node)) {
                // "{$a->diffInDays($b)}" cannot take a cast: rewriting it needs a variable, left to a person.
                $this->inStrings++;
                continue;
            }
            $start = $node->getStartFilePos() + $shift;
            $end = $node->getEndFilePos() + 1 + $shift;
            $parent = $node->getAttribute('parent');
            $explicitSign = count($node->args) >= 2;
            $insideAbs = $parent instanceof Node\Arg && self::isAbsCall($parent->getAttribute('parent'));
            $absCall = $insideAbs ? $parent->getAttribute('parent') : null;
            $castTarget = $absCall ?? $node;
            $alreadyInt = $castTarget->getAttribute('parent') instanceof Expr\Cast\Int_;

            if ($explicitSign || $insideAbs) {
                if (!$alreadyInt) {
                    $edits->insert($castTarget->getStartFilePos() + $shift, '(int) ');
                }
                continue;
            }
            $edits->insert($start, $alreadyInt ? 'abs(' : '(int) abs(');
            $edits->insert($end, ')');
        }

        return $found;
    }

    private static function insideString(Node $node): bool
    {
        for ($parent = $node->getAttribute('parent'); $parent !== null; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Node\Scalar\InterpolatedString) {
                return true;
            }
        }

        return false;
    }

    private static function isAbsCall(mixed $node): bool
    {
        return $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && strtolower(ltrim($node->name->toString(), '\\')) === 'abs';
    }
}
