<?php

declare(strict_types=1);

namespace Lockstep\Baseline;

use Symfony\Component\Process\Process;

/**
 * Lists routes by running `artisan route:list --json` in the project.
 * This boots the application, so it is only used on the working copy being
 * upgraded, never by the read-only audit.
 */
final class RouteDiscovery
{
    public function __construct(private readonly string $phpBinary = 'php')
    {
    }

    /** @return list<Route> */
    public function discover(string $projectPath): array
    {
        // PHP's own warnings (an old package's deprecations on a newer PHP) go to stderr, not into the JSON.
        $process = new Process([$this->phpBinary, '-d', 'display_errors=stderr', 'artisan', 'route:list', '--json', '--no-interaction'], $projectPath, timeout: 120);
        \Lockstep\Console\Activity::run($process, 'Listing the routes');

        $output = $process->getOutput();
        $routes = json_decode($output, true);
        // Whatever the app itself printed before the list (a stray echo in a service provider).
        if (!is_array($routes) && ($start = strpos($output, '[{')) !== false) {
            $routes = json_decode(substr($output, $start), true);
        }
        if (!is_array($routes)) {
            // The cause, not the deprecation warnings an old package prints first (hundreds of lines on a new PHP).
            $text = trim($process->getErrorOutput() . "\n" . $process->getOutput());
            $lines = array_filter(preg_split('/\R/', $text) ?: [], static fn (string $l) => trim($l) !== '' && !preg_match('/^\s*(PHP )?Deprecated:/', $l));
            $deprecations = substr_count($text, 'Deprecated:');
            throw new \RuntimeException("Could not list routes with {$this->phpBinary} artisan route:list (exit code {$process->getExitCode()}):\n"
                . mb_strimwidth(trim(implode("\n", $lines)), 0, 3000, '…') . ($deprecations > 0 ? "\n({$deprecations} deprecation warning(s) left out)" : ''));
        }

        return array_map(static fn (array $r) => new Route(
            methods: explode('|', (string) $r['method']),
            uri: (string) $r['uri'],
            name: $r['name'] ?: null,
            action: (string) $r['action'],
            middleware: array_values((array) ($r['middleware'] ?? [])),
        ), $routes);
    }
}
