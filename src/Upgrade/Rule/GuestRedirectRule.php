<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Stmt;

/**
 * Up to Laravel 12 a guest that nothing sent elsewhere went to the route named "login"; Laravel 13 answers an empty 401.
 * Apps with the bootstrap/app.php of Laravel 11 get that redirect from the framework, the older ones do not: it is
 * written in AppServiceProvider::boot(). Left alone: an app whose own Authenticate middleware or exception handler
 * already says where guests go, and one without a login route (there it was an error 500).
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
        $thrown = $middleware = false;
        foreach (PhpFiles::in($projectPath, ['app', 'routes', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_contains($code, 'AuthenticationException::redirectUsing') || preg_match('/function\s+unauthenticated\s*\(/', $code)) {
                return new RuleOutcome();
            }
            $login = $login || preg_match('/(?:name\(|[\'"]as[\'"]\s*=>)\s*[\'"]login[\'"]|Auth::routes\(/', $code) === 1;
            $thrown = $thrown || preg_match('/new\s+\\\\?(?:[\w\\\\]+\\\\)?AuthenticationException\b/', $code) === 1;
            $middleware = $middleware || (preg_match('/extends\s+\\\\?(?:Middleware|[\w\\\\]*Authenticate)\b/', $code) && preg_match('/function\s+redirectTo\s*\(/', $code));
        }
        if (!$login || ($middleware && !$thrown)) {
            return new RuleOutcome();
        }
        $provider = 'app/Providers/AppServiceProvider.php';
        $code = (string) @file_get_contents("{$projectPath}/{$provider}");
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
            if (!$node instanceof Stmt\ClassMethod || $node->name->toLowerString() !== 'boot' || $node->stmts === null) {
                continue;
            }
            $after = $node->returnType ?? ($node->params !== [] ? $node->params[array_key_last($node->params)] : $node->name);
            $brace = strpos($code, '{', $after->getEndFilePos() + 1);
            if ($brace === false) {
                break;
            }
            $edits = new SourceEdits();
            $edits->insert($brace + 1, "\n        // Guests go to the login page, as before Laravel 13.\n        " . self::LINE . ($node->stmts === [] ? '' : "\n"));
            file_put_contents("{$projectPath}/{$provider}", $edits->applyTo($code));

            return new RuleOutcome([$provider]);
        }

        return new RuleOutcome([], ['Laravel 13 answers an empty 401 to guests instead of sending them to the login page. Put this in the boot() of a service provider: ' . self::LINE]);
    }
}
