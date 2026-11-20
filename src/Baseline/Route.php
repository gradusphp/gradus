<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

final class Route
{
    /**
     * @param list<string> $methods
     * @param list<string> $middleware
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $uri,
        public readonly ?string $name,
        public readonly string $action,
        public readonly array $middleware,
    ) {
    }

    public function key(): string
    {
        return implode('|', $this->methods) . ' /' . ltrim($this->uri, '/');
    }

    /** Routes defined by the application itself, as opposed to ones registered by packages. */
    public function isApplicationRoute(): bool
    {
        return $this->action === 'Closure' || str_starts_with($this->action, 'App\\');
    }

    /** @return list<string> Names of required parameters, e.g. ["id"] for "users/{id}/{tab?}". */
    public function requiredParameters(): array
    {
        preg_match_all('/\{(\w+)\}/', $this->uri, $m);

        return $m[1];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['methods' => $this->methods, 'uri' => $this->uri, 'name' => $this->name, 'action' => $this->action, 'middleware' => $this->middleware];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data['methods'], $data['uri'], $data['name'] ?? null, $data['action'], $data['middleware']);
    }
}
