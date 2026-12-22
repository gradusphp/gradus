<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Laravel 9 ships trusted proxies and CORS itself; fideloper/proxy and fruitcake/laravel-cors are removed
 * (data/replacements.json). The app's middleware must point to the framework's classes, as in the Laravel 9 skeleton:
 * - TrustProxies extends Illuminate\Http\Middleware\TrustProxies, and Request::HEADER_X_FORWARDED_ALL (gone with
 *   Symfony 6) becomes the skeleton's list of the same headers;
 * - the same constant in config/trustedproxy.php, and a note when the proxies are set there (Laravel does not read it);
 * - \Fruitcake\Cors\HandleCors in the HTTP kernel becomes \Illuminate\Http\Middleware\HandleCors (same config/cors.php).
 */
final class LaravelNineBuiltinMiddlewareRule implements CodeRule
{
    /** What HEADER_X_FORWARDED_ALL meant, written as the Laravel 9 skeleton writes it. */
    private const ALL_FORWARDED = "Request::HEADER_X_FORWARDED_FOR |\n        Request::HEADER_X_FORWARDED_HOST |\n        Request::HEADER_X_FORWARDED_PORT |\n        Request::HEADER_X_FORWARDED_PROTO |\n        Request::HEADER_X_FORWARDED_AWS_ELB";

    public function id(): string
    {
        return 'laravel9-builtin-middleware';
    }

    public function title(): string
    {
        return 'Laravel 9: trusted proxies and CORS middleware from the framework (fideloper/proxy, fruitcake/laravel-cors removed)';
    }

    public function appliesTo(StepContext $step): bool
    {
        // Also an app already past Laravel 9 that kept the old packages until now: they leave in this step.
        return $step->reachesLaravel(9) || $step->packageLeaves('fideloper/proxy') || $step->packageLeaves('fruitcake/laravel-cors');
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];

        // Wherever the app keeps its code (OpenDominion: src/Http/Middleware).
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'Fideloper\\Proxy') && !($relative === 'app/Http/Middleware/TrustProxies.php' && str_contains($code, 'HEADER_X_FORWARDED_ALL'))) {
                continue;
            }
            $new = str_replace('use Fideloper\Proxy\TrustProxies as Middleware;', 'use Illuminate\Http\Middleware\TrustProxies as Middleware;', $code);
            $new = preg_replace('/^(\s*protected\s+\$headers\s*=\s*)Request::HEADER_X_FORWARDED_ALL\s*;/m', '$1' . self::ALL_FORWARDED . ';', $new) ?? $new;
            // The package's constructor only kept the config repository; the framework's class has none to call.
            if ($new !== $code && preg_match('/\bextends\b/', $new) && !str_contains($new, '$this->config')) {
                $new = preg_replace('/^[ \t]*parent::__construct\(\s*\$\w+\s*\);[ \t]*(?>\r\n|\n|\r)(?:[ \t]*(?>\r\n|\n|\r))?/m', '', $new) ?? $new;
            }
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
            if (str_contains($new, 'Fideloper\\Proxy')) {
                $notes[] = "{$relative} still refers to Fideloper\\Proxy: point it to Illuminate\\Http\\Middleware\\TrustProxies by hand.";
            }
        }

        // fideloper/proxy's own config file: every request reads it, so the constant gone with Symfony 6 stops the app.
        $config = "{$projectPath}/config/trustedproxy.php";
        if (is_file($config)) {
            $code = (string) file_get_contents($config);
            $new = preg_replace_callback('/^(\s*[\'"]headers[\'"]\s*=>\s*)(\\\\?[\w\\\\]*Request::)HEADER_X_FORWARDED_ALL\b/m', static fn (array $m) => $m[1] . implode(' | ', array_map(
                static fn (string $h) => "{$m[2]}HEADER_X_FORWARDED_{$h}", ['FOR', 'HOST', 'PORT', 'PROTO', 'AWS_ELB'])), $code) ?? $code;
            if ($new !== $code) {
                file_put_contents($config, $new);
                $changed[] = 'config/trustedproxy.php';
            }
            if (preg_match('/^\s*[\'"]proxies[\'"]\s*=>\s*(?!null\b)/m', $new)) {
                $notes[] = 'config/trustedproxy.php sets the trusted proxies, and Laravel 9 does not read that file: copy its value to $proxies in app/Http/Middleware/TrustProxies.php, or the app behind a proxy sees the proxy\'s address and http instead of https.';
            }
        }

        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $extends = str_contains($code, 'Fruitcake\Cors\HandleCors') && preg_match('/\bclass\s+\w+\s+extends\b/', $code) && basename($relative) !== 'Kernel.php';
            if (!$extends && basename($relative) !== 'Kernel.php') {
                continue;
            }
            if ($extends) {
                // The app's own version of the middleware: the framework's takes the container first, and fruitcake/php-cors' service.
                $code = (string) preg_replace('/parent::__construct\(\s*(\$\w+)\s*,\s*(\$\w+)\s*\)/', 'parent::__construct($2, $1)', $code);
                $code = str_replace('Asm89\Stack\CorsService', 'Fruitcake\Cors\CorsService', $code);
            }
            // Named in full or imported: the short name is the same.
            $new = str_replace('Fruitcake\Cors\HandleCors', 'Illuminate\Http\Middleware\HandleCors', $code);
            if ($new !== $code || $extends) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        foreach (PhpFiles::in($projectPath, ['app', 'config', 'routes', 'bootstrap']) as $relative => $absolute) {
            if (in_array($relative, $changed, true)) {
                continue;
            }
            $code = (string) file_get_contents($absolute);
            if (preg_match('/Fideloper\\\\Proxy|Fruitcake\\\\Cors/', $code)) {
                $notes[] = "{$relative} uses fideloper/proxy or fruitcake/laravel-cors, removed for Laravel 9: switch it to the framework's TrustProxies / HandleCors.";
            }
        }

        return new RuleOutcome($changed, $notes);
    }
}
