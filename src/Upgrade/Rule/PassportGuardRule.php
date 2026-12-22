<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Passport's own pages (authorize, clients, tokens) asked for whoever the app's default guard had signed in. Since 11.4
 * the setting passport.guard decides, and it is 'web' unless the app says otherwise: an app whose default guard is
 * another ('admin') would send its signed-in users away from them. 'guard' => null is the default guard, as before.
 */
final class PassportGuardRule implements CodeRule
{
    private const FILE = 'config/passport.php';

    public function id(): string
    {
        return 'passport-guard';
    }

    public function title(): string
    {
        return 'Passport 12: its pages keep using the app\'s default guard (the new setting says web)';
    }

    public function appliesTo(StepContext $step): bool
    {
        $before = $step->lockedBefore['laravel/passport'] ?? null;
        $after = $step->lockedAfter['laravel/passport'] ?? null;

        return $before !== null && $after !== null && version_compare(ltrim($before, 'v'), '11.4', '<') && version_compare(ltrim($after, 'v'), '11.4', '>=');
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $auth = (string) @file_get_contents("{$projectPath}/config/auth.php");
        if (!preg_match('/[\'"]defaults[\'"]\s*=>\s*(?:\[|array\s*\()[^\])]*?[\'"]guard[\'"]\s*=>\s*(?:env\([^,]+,\s*)?[\'"]([\w-]+)[\'"]/', $auth, $m) || $m[1] === 'web') {
            return new RuleOutcome();
        }
        $file = "{$projectPath}/" . self::FILE;
        $line = "    // The app's default guard (config/auth.php), as before this setting existed: Passport would use 'web'.\n    'guard' => null,\n";
        $note = "Passport now has its own setting for the guard of its pages, 'web' unless told otherwise, and this app's default guard is '{$m[1]}': 'guard' => null in config/passport.php keeps the default one.";
        if (!is_file($file)) {
            file_put_contents($file, "<?php\n\nreturn [\n{$line}];\n"); // Passport fills in the other options itself

            return new RuleOutcome([self::FILE], [$note]);
        }
        $code = (string) file_get_contents($file);
        if (preg_match('/^\s*[\'"]guard[\'"]\s*=>/m', $code)) {
            return new RuleOutcome();
        }
        foreach (SourceEdits::parse($code) ?? [] as $statement) {
            if ($statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\Array_) {
                $start = $statement->expr->getStartFilePos();
                $edits = new SourceEdits();
                $edits->insert($start + (int) strpos(substr($code, $start), $code[$start] === '[' ? '[' : '(') + 1, "\n" . rtrim($line, "\n"));
                file_put_contents($file, $edits->applyTo($code));

                return new RuleOutcome([self::FILE], [$note]);
            }
        }

        return new RuleOutcome([], ["This app's default guard is '{$m[1]}', and config/passport.php is not a plain array: set 'guard' to null there, or Passport's pages only accept who signed in through 'web'."]);
    }
}
