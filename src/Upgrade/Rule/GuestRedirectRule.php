<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Up to Laravel 12 a guest that nothing sent elsewhere went to the route named "login"; Laravel 13 answers an empty 401.
 * Apps with the bootstrap/app.php of Laravel 11 get that redirect from the framework, the older ones do not: it is
 * written in AppServiceProvider::boot(). Also where the app's Authenticate middleware names the page, because packages
 * have their own (a Filament panel without a login page). Left alone: an app whose exception handler decides, and one
 * without a login route (there it was an error 500).
 */
final class GuestRedirectRule implements CodeRule
{
    private const LINE = "\\Illuminate\\Auth\\AuthenticationException::redirectUsing(static fn () => route('login'));";

    public function id(): string
    {
        return 'laravel13-guest-redirect';
    }

    public function title(): string
    {
        return 'Laravel 13: guests still go to the login page (the framework no longer does it by itself)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        if (str_contains((string) @file_get_contents("{$projectPath}/bootstrap/app.php"), 'Application::configure')) {
            return new RuleOutcome();
        }
        $login = is_dir("{$projectPath}/vendor/laravel/fortify");
        foreach (PhpFiles::in($projectPath, ['app', 'routes', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_contains($code, 'AuthenticationException::redirectUsing') || preg_match('/function\s+unauthenticated\s*\(/', $code)) {
                return new RuleOutcome();
            }
            $login = $login || preg_match('/(?:name\(|[\'"]as[\'"]\s*=>)\s*[\'"]login[\'"]|Auth::routes\(/', $code) === 1;
        }
        if (!$login) {
            return new RuleOutcome();
        }
        if (ProviderBoot::prepend($projectPath, 'Guests go to the login page, as before Laravel 13.', self::LINE)) {
            return new RuleOutcome([ProviderBoot::file($projectPath)]);
        }

        return new RuleOutcome([], ['Laravel 13 answers an empty 401 to guests instead of sending them to the login page. Put this in the boot() of a service provider: ' . self::LINE]);
    }
}
