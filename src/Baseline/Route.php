<?php

declare(strict_types=1);

namespace Gradus\Baseline;

final class Route
{
    /**
     * @param list<string> $methods
     * @param list<string> $middleware
     * @param string|null $problem why Laravel cannot use the route (its controller does not exist), when it cannot
     * @param string|null $domain the only domain it answers on (Route::domain()), null for any
     * @param string|null $package the installed package its class is in; null for the app's own, a closure or an older baseline
     * @param bool|null $application whether the app defines it; null when unknown (a baseline recorded before this was kept)
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $uri,
        public readonly ?string $name,
        public readonly string $action,
        public readonly array $middleware,
        public readonly ?string $problem = null,
        public readonly ?bool $application = null,
        public readonly ?string $domain = null,
        public readonly ?string $package = null,
    ) {
    }

    /** Laravel 13 lists the binding field too, "posts/{post:slug}", where earlier versions list "posts/{post}": the same route. */
    public static function plainUri(string $uri): string
    {
        return (string) preg_replace('/\{(\w+):\w+(\??)\}/', '{$1$2}', $uri);
    }

    public function key(): string
    {
        return implode('|', $this->methods) . ' /' . ltrim($this->uri, '/');
    }

    /** Routes defined by the application itself, as opposed to ones registered by packages. */
    public function isApplicationRoute(): bool
    {
        return $this->application ?? $this->action === 'Closure' || str_starts_with($this->action, 'App\\');
    }

    /**
     * The GET route a recorded address belongs to ("//domain/path" for a domain of its own): the one written that way
     * before one with parameters.
     *
     * @param list<self> $routes
     */
    public static function of(string $address, array $routes): ?self
    {
        $address = (string) strtok($address, '?');
        if (preg_match('#^//([^/]+)(/.*)?$#', $address, $m)) {
            $address = $m[2] ?? '';
            $routes = array_values(array_filter($routes, static fn (self $r) => $r->domain === null || $r->domain === $m[1]));
            usort($routes, static fn (self $a, self $b) => ($a->domain === null) <=> ($b->domain === null));
        }
        $address = trim($address, '/');
        $match = null;
        foreach ($routes as $route) {
            if (!in_array('GET', $route->methods, true)) {
                continue;
            }
            $uri = trim($route->uri, '/');
            if ($uri === $address) {
                return $route;
            }
            $pattern = '';
            foreach ($uri === '' ? [] : explode('/', $uri) as $i => $segment) {
                $slash = $i > 0 ? '/' : '';
                $part = implode('[^/]+', array_map(static fn (string $s) => preg_quote($s, '#'), preg_split('/\{\w+(?::\w+)?\??\}/', $segment) ?: []));
                $pattern .= str_contains($segment, '?}') ? "(?:{$slash}{$part})?" : $slash . $part;
            }
            if ($match === null && preg_match("#^{$pattern}$#", $address)) {
                $match = $route;
            }
        }

        return $match;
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
        return ['methods' => $this->methods, 'uri' => $this->uri, 'name' => $this->name, 'action' => $this->action, 'middleware' => $this->middleware]
            + ($this->problem !== null ? ['problem' => $this->problem] : [])
            + ($this->application !== null ? ['application' => $this->application] : [])
            + ($this->domain !== null ? ['domain' => $this->domain] : [])
            + ($this->package !== null ? ['package' => $this->package] : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data['methods'], self::plainUri((string) $data['uri']), $data['name'] ?? null, $data['action'], $data['middleware'], $data['problem'] ?? null, $data['application'] ?? null, $data['domain'] ?? null, $data['package'] ?? null);
    }
}
