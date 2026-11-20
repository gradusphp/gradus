<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

/**
 * The recorded behavior of an application: its route table and the
 * normalized response of every safely requestable route.
 *
 * On disk: <dir>/baseline.json plus <dir>/bodies/<sha1(path)>.txt
 */
final class Baseline
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param list<Route> $routes
     * @param array<string, Snapshot> $snapshots keyed by request path
     * @param array<string, string> $bodies request path → normalized body (in memory only)
     * @param list<string> $skipped "path: reason"
     */
    public function __construct(
        public readonly string $createdAt,
        public readonly string $baseUrl,
        public readonly ?string $laravelVersion,
        public readonly array $routes,
        public readonly array $snapshots,
        public readonly array $bodies,
        public readonly array $skipped,
        public readonly ?LoginConfig $login = null,
    ) {
    }

    public function save(string $dir): void
    {
        if (!is_dir("{$dir}/bodies") && !mkdir("{$dir}/bodies", 0777, true) && !is_dir("{$dir}/bodies")) {
            throw new \RuntimeException("Cannot create {$dir}/bodies");
        }

        foreach ($this->bodies as $path => $body) {
            file_put_contents("{$dir}/bodies/" . Snapshot::bodyFileName($path), $body);
        }

        file_put_contents("{$dir}/baseline.json", json_encode([
            'schema' => self::SCHEMA_VERSION,
            'created_at' => $this->createdAt,
            'base_url' => $this->baseUrl,
            'laravel_version' => $this->laravelVersion,
            'routes' => array_map(static fn (Route $r) => $r->toArray(), $this->routes),
            'snapshots' => array_values(array_map(static fn (Snapshot $s) => $s->toArray(), $this->snapshots)),
            'skipped' => $this->skipped,
            'login' => $this->login?->toArray(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    public static function load(string $dir): self
    {
        $file = "{$dir}/baseline.json";
        if (!is_file($file)) {
            throw new \InvalidArgumentException("No baseline found in {$dir}. Record one first with baseline:record.");
        }

        $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $snapshots = [];
        $bodies = [];
        foreach ($data['snapshots'] as $row) {
            $snapshot = Snapshot::fromArray($row);
            $snapshots[$snapshot->path] = $snapshot;
            $bodyFile = "{$dir}/bodies/" . Snapshot::bodyFileName($snapshot->path);
            if (is_file($bodyFile)) {
                $bodies[$snapshot->path] = (string) file_get_contents($bodyFile);
            }
        }

        return new self(
            $data['created_at'],
            $data['base_url'],
            $data['laravel_version'] ?? null,
            array_map(Route::fromArray(...), $data['routes']),
            $snapshots,
            $bodies,
            $data['skipped'] ?? [],
            isset($data['login']) ? LoginConfig::fromArray($data['login']) : null,
        );
    }
}
