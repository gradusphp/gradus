<?php

declare(strict_types=1);

namespace Gradus\Baseline;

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

    /**
     * The stored bodies passed through the current normalizer, so that a baseline recorded with an
     * older version of Gradus benefits from noise rules added since. Normalizing is idempotent.
     */
    public function renormalized(ResponseNormalizer $normalizer): self
    {
        $snapshots = $this->snapshots;
        $bodies = $this->bodies;
        foreach ($bodies as $path => $body) {
            $snapshot = $snapshots[$path] ?? null;
            if ($snapshot === null) {
                continue;
            }
            $bodies[$path] = $normalizer->normalize(ResponseNormalizer::errorPage($body, $snapshot->status), $snapshot->contentType, $this->baseUrl);
            $snapshots[$path] = new Snapshot($snapshot->path, $snapshot->status, $snapshot->location, $snapshot->contentType, sha1($bodies[$path]), $snapshot->error);
        }

        return new self($this->createdAt, $this->baseUrl, $this->laravelVersion, $this->routes, $snapshots, $bodies, $this->skipped, $this->login);
    }

    /** Pages not recorded because Gradus could not ask for them on their domain. @return list<string> */
    public function onOtherDomains(): array
    {
        return array_values(array_filter($this->skipped, static fn (string $s) => str_contains($s, ': ' . BaselineRecorder::OTHER_DOMAIN)));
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
