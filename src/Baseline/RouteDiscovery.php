<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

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
        $process = new Process([$this->phpBinary, 'artisan', 'route:list', '--json', '--no-interaction'], $projectPath, timeout: 120);
        $process->run();

        $routes = json_decode($process->getOutput(), true);
        if (!is_array($routes)) {
            throw new \RuntimeException("Could not list routes with {$this->phpBinary} artisan route:list:\n" . trim($process->getErrorOutput() ?: $process->getOutput()));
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
