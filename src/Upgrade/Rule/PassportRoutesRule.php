<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Passport 11 registers its routes itself and removes Passport::routes() ("Call to undefined method"), so the call
 * goes. A call with arguments chose which routes to register, or their prefix: that is the app's choice, listed.
 */
final class PassportRoutesRule implements CodeRule
{
    public function id(): string
    {
        return 'passport11-routes';
    }

    public function title(): string
    {
        return 'Passport 11: Passport registers its own routes (Passport::routes() removed)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/passport', 11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'bootstrap', 'routes', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'Passport::routes')) {
                continue;
            }
            $new = (string) preg_replace('/^[ \t]*\\\\?(?:Laravel\\\\Passport\\\\)?Passport::routes\(\s*\);[ \t]*(?>\r\n|\n|\r)/m', '', $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
            if (preg_match('/^[^\n\/*#]*Passport::routes\s*\(/m', $new)) {
                $notes[] = "{$relative} calls Passport::routes() with arguments, removed in Passport 11: Passport now registers all its routes under the path in config/passport.php. To keep your own set, call Passport::ignoreRoutes() and define them in routes/web.php.";
            }
        }

        return new RuleOutcome($changed, $notes);
    }
}
