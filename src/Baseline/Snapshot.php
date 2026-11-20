<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

/** One recorded response. The normalized body is stored next to the baseline file. */
final class Snapshot
{
    public function __construct(
        public readonly string $path,
        public readonly int $status,
        public readonly ?string $location,
        public readonly ?string $contentType,
        public readonly string $bodyHash,
        public readonly ?string $error = null,
    ) {
    }

    /** Request failed before any HTTP response (connection refused, timeout). */
    public function failed(): bool
    {
        return $this->error !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['path' => $this->path, 'status' => $this->status, 'location' => $this->location, 'content_type' => $this->contentType, 'body_hash' => $this->bodyHash, 'error' => $this->error];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data['path'], $data['status'], $data['location'], $data['content_type'], $data['body_hash'], $data['error'] ?? null);
    }

    public static function bodyFileName(string $path): string
    {
        return sha1($path) . '.txt';
    }
}
