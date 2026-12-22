<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * Carbon 2 started the week on Monday in every language, or on the day given to Carbon::setWeekStartsAt(). Carbon 3
 * removed that method and asks the language: Sunday for pt_BR, es_MX, ja, he, Saturday for ar, fa. No error tells:
 * weekly figures and calendars just cover other days. The calls without an argument get the day they used so far:
 *
 *     now()->startOfWeek()  →  now()->startOfWeek(\Carbon\Carbon::MONDAY)
 *
 * Only when the app set the day itself, or has a language where it changes.
 */
final class CarbonWeekRule implements CodeRule
{
    private const DIRECTORIES = ['app', 'bootstrap', 'config', 'database', 'resources/views', 'routes', 'src', 'tests'];
    private const DAYS = ['SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY'];

    public function id(): string
    {
        return 'carbon3-week';
    }

    public function title(): string
    {
        return 'Carbon 3: weeks start on the day they started on (it now depends on the language; setWeekStartsAt() is gone)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('nesbot/carbon', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $files = [];
        $own = false;
        foreach (PhpFiles::in($projectPath, self::DIRECTORIES) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (preg_match('/week/i', $code)) {
                $files[$relative] = $code;
                $own = $own || preg_match('/function\s+(?:startOfWeek|endOfWeek)\s*\(/i', $code) === 1;
            }
        }

        $days = ['starts' => [], 'ends' => []];
        $unread = [];
        $edited = [];
        foreach ($files as $relative => $code) {
            if (!preg_match('/::setWeek(?:Starts|Ends)At\s*\(/', $code) || str_ends_with($relative, '.blade.php')) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
                if (!$node instanceof Expr\StaticCall || !$node->name instanceof Identifier || !preg_match('/^setWeek(Starts|Ends)At$/i', $node->name->toString(), $m)) {
                    continue;
                }
                $day = ($node->args[0] ?? null) instanceof Arg ? self::day($node->args[0]->value) : null;
                $statement = $node->getAttribute('parent');
                if ($day === null || !$statement instanceof Stmt\Expression) {
                    $unread[] = "{$relative}:{$node->getStartLine()}";
                    continue;
                }
                $days[strtolower($m[1])][$day] = true;
                $from = (int) strrpos(substr($code, 0, $statement->getStartFilePos()), "\n") + 1;
                $to = strpos($code, "\n", $statement->getEndFilePos());
                $alone = $to !== false && trim(substr($code, $from, $statement->getStartFilePos() - $from)) === '' && trim(substr($code, $statement->getEndFilePos() + 1, $to - $statement->getEndFilePos() - 1)) === '';
                $alone ? $edits->replace($from, $to + 1, '') : $edits->replace($statement->getStartFilePos(), $statement->getEndFilePos() + 1, '');
            }
            if (!$edits->isEmpty()) {
                $edited[$relative] = $edits->applyTo($code);
            }
        }
        if ($unread !== [] || count($days['starts']) > 1 || count($days['ends']) > 1) {
            return new RuleOutcome([], ['Carbon 3 removed setWeekStartsAt() and setWeekEndsAt(), and the app does not always give them the same fixed day' . ($unread !== [] ? ' (' . implode(', ', $unread) . ')' : '')
                . ': remove those calls and pass the day where it is used, startOfWeek($day) and endOfWeek($day).']);
        }

        $set = $edited !== [];
        $languages = $set ? [] : self::languagesThatChange($projectPath);
        if ((!$set && $languages === []) || ($own && !$set)) {
            return new RuleOutcome();
        }
        $start = array_key_first($days['starts']) ?? 1;
        $end = array_key_first($days['ends']) ?? 0;
        $changed = [];
        $pinned = 0;
        foreach ($files as $relative => $code) {
            $new = $edited[$relative] ?? $code;
            if (!$own) {
                $new = (string) preg_replace_callback('/(?<!\$this)(\??->)(?:(startOfWeek|endOfWeek|floorWeek|ceilWeek|roundWeek)\(\s*\)|(startOf|endOf)\(\s*([\'"]weeks?[\'"])\s*\))/', static function (array $m) use ($start, $end): string {
                    $method = $m[2] !== '' ? $m[2] : $m[3];
                    $day = '\\Carbon\\Carbon::' . self::DAYS[str_starts_with($method, 'endOf') ? $end : $start];

                    return "{$m[1]}{$method}(" . (isset($m[4]) ? "{$m[4]}, " : '') . "{$day})";
                }, $new, -1, $count);
                $pinned += $count;
            }
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$relative}", $new);
                $changed[] = $relative;
            }
        }
        if ($changed === []) {
            return new RuleOutcome();
        }
        $notes = [];
        if ($set) {
            $notes[] = 'Carbon 3 has no setWeekStartsAt(): ' . ($pinned > 0 ? "the {$pinned} call(s) that relied on it now name the day." : 'nothing in the app\'s code relied on it.') . ' A package that asks Carbon for the week gets the day of the current language.';
            if (($start + 6) % 7 !== $end) {
                $notes[] = 'The app\'s weeks start on ' . ucfirst(strtolower(self::DAYS[$start])) . ' and end on ' . ucfirst(strtolower(self::DAYS[$end])) . ', because setWeekEndsAt() was never called to match. That was so before the upgrade and is kept; it is probably not what was meant.';
            }
        } else {
            $notes[] = 'Carbon 3 starts the week on the day of the language, and for ' . implode(', ', $languages) . " that is not Monday, as it was so far: {$pinned} call(s) now say Monday, so weekly figures cover the same days. Remove the argument where the language should decide.";
        }

        return new RuleOutcome($changed, $notes);
    }

    /** 0 for Sunday … 6 for Saturday, when it is written there: a number or a constant such as Carbon::SUNDAY. */
    private static function day(Expr $value): ?int
    {
        if ($value instanceof Scalar\Int_) {
            return $value->value % 7;
        }
        $day = $value instanceof Expr\ClassConstFetch && $value->class instanceof Name && $value->name instanceof Identifier ? array_search(strtoupper($value->name->toString()), self::DAYS, true) : false;

        return $day === false ? null : $day;
    }

    /** @return list<string> the app's languages whose week does not start on Monday for the Carbon installed */
    private static function languagesThatChange(string $projectPath): array
    {
        $found = [];
        foreach (['lang', 'resources/lang'] as $folder) {
            foreach (glob("{$projectPath}/{$folder}/*") ?: [] as $entry) {
                $found[] = basename($entry, '.json');
            }
        }
        $config = (string) @file_get_contents("{$projectPath}/config/app.php");
        if (preg_match('/^\s*[\'"]locale[\'"]\s*=>\s*(?:env\([^,]+,\s*)?[\'"]([\w-]+)[\'"]/m', $config, $m)) {
            $found[] = $m[1];
        }
        if (preg_match('/^APP_LOCALE=["\']?([\w-]+)/m', (string) @file_get_contents("{$projectPath}/.env"), $m)) {
            $found[] = $m[1];
        }
        $folder = "{$projectPath}/vendor/nesbot/carbon/src/Carbon/Lang";
        $changes = [];
        foreach (array_unique($found) as $language) {
            if (!preg_match('/^[a-z]{2,3}(?:[-_]\w+)?$/i', $language)) {
                continue; // vendor/, a stray file
            }
            $name = str_replace('-', '_', $language);
            $file = is_file("{$folder}/{$name}.php") ? $name : explode('_', $name)[0];
            if (is_file("{$folder}/{$file}.php") && self::firstDay($folder, $file) !== 1) {
                $changes[] = $language;
            }
        }
        sort($changes);

        return $changes;
    }

    /** Read, not run: a regional file includes its language's and may say another day. */
    private static function firstDay(string $folder, string $language, int $depth = 0): int
    {
        $code = (string) @file_get_contents("{$folder}/{$language}.php");
        if (preg_match('/[\'"]first_day_of_week[\'"]\s*=>\s*(\d)/', $code, $m)) {
            return (int) $m[1];
        }

        return $depth < 4 && preg_match('#require\s+__DIR__\s*\.\s*[\'"]/(\w+)\.php#', $code, $m) ? self::firstDay($folder, $m[1], $depth + 1) : 0;
    }
}
