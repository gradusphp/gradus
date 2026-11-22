<?php

declare(strict_types=1);

namespace LaravelUpgrader\Doctor;

/** One thing `doctor` looked at. */
final class Check
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    public function __construct(
        public readonly string $group,
        public readonly string $status,
        public readonly string $title,
        public readonly string $detail = '',
    ) {
    }

    public static function ok(string $group, string $title, string $detail = ''): self
    {
        return new self($group, self::OK, $title, $detail);
    }

    public static function warn(string $group, string $title, string $detail = ''): self
    {
        return new self($group, self::WARN, $title, $detail);
    }

    public static function fail(string $group, string $title, string $detail = ''): self
    {
        return new self($group, self::FAIL, $title, $detail);
    }

    /** @return array{group: string, status: string, title: string, detail: string} */
    public function toArray(): array
    {
        return ['group' => $this->group, 'status' => $this->status, 'title' => $this->title, 'detail' => $this->detail];
    }
}
