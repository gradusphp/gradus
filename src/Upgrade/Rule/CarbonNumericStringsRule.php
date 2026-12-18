<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Carbon 3 declares int|float for the amounts of addMinutes(), subDays()…, in files with strict types: a numeric
 * string, which Carbon 2 accepted, throws a TypeError. Values read from .env are strings: now()->addMinutes(config('x'))
 * gets an (int). Amounts that come from elsewhere are the app's to know.
 */
final class CarbonNumericStringsRule implements CodeRule
{
    private const UNITS = '/^(?:add|sub)(?:Real|UTC)?(?:Microsecond|Millisecond|Second|Minute|Hour|Day|Weekday|Week|Month|Quarter|Year)s?(?:NoOverflow|WithNoOverflow|WithoutOverflow)?$/i';

    public function id(): string
    {
        return 'carbon3-numeric-strings';
    }

    public function title(): string
    {
        return 'Carbon 3: amounts read from config() or env() are cast to int (addMinutes() no longer takes strings)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12) || $step->packageReachesMajor('nesbot/carbon', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'config', 'database', 'routes', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_ends_with($relative, '.blade.php') || !preg_match('/(?:add|sub)\w+\s*\(\s*\\\\?(?:config|env|Config|Illuminate)\b/i', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) || !$node->name instanceof Node\Identifier
                    || !preg_match(self::UNITS, $node->name->toString()) || !($node->args[0] ?? null) instanceof Node\Arg || !self::isSetting($node->args[0]->value)) {
                    continue;
                }
                $edits->insert($node->args[0]->value->getStartFilePos(), '(int) ');
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    private static function isSetting(Expr $value): bool
    {
        if ($value instanceof Expr\FuncCall && $value->name instanceof Node\Name) {
            return in_array(strtolower($value->name->toString()), ['config', 'env'], true) && $value->args !== [];
        }

        return $value instanceof Expr\StaticCall && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'get'
            && in_array(strtolower(ClassIndex::resolved($value->class)), ['config', 'illuminate\support\facades\config'], true);
    }
}
