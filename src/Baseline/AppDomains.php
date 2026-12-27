<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Pages that answer on one domain only (Route::domain(), Filament's panel with FILAMENT_DOMAIN): on the address Gradus
 * serves the copy on, 127.0.0.1, they are all 404. They are asked for by that name, still from the local server: the Host
 * header says the domain, and the connection never leaves this machine. The app then writes its addresses with the
 * domain; they are turned back into the copy's, so signing in and comparing work as on any other page. Where the same
 * address is another page without the domain, the one with it is written "//admin.example.com/address".
 */
final class AppDomains implements HttpClientInterface
{
    /** @param list<array{string, int, ?string}> $patterns regex of the path, its parameters, the domain */
    private function __construct(private HttpClientInterface $http, private readonly array $patterns)
    {
    }

    /** @param list<Route> $routes */
    public static function over(HttpClientInterface $http, array $routes): HttpClientInterface
    {
        if (array_filter($routes, static fn (Route $r) => self::fixed($r) !== null) === []) {
            return $http;
        }

        return new self($http, self::patterns($routes));
    }

    /** True where the domain can be given by hand: the copy's own server. Another one may answer for other sites too. */
    public static function reachableOn(string $baseUrl): bool
    {
        return parse_url($baseUrl, PHP_URL_SCHEME) === 'http' && parse_url($baseUrl, PHP_URL_HOST) === '127.0.0.1' && parse_url($baseUrl, PHP_URL_PORT) !== null;
    }

    /** The domain a route answers on, when it is a name and not a pattern; null for a route that answers anywhere. */
    public static function fixed(Route $route): ?string
    {
        return $route->domain !== null && !self::unknown($route) && preg_match('/^[a-z0-9_]([a-z0-9_.-]*[a-z0-9_])?$/i', $route->domain) && $route->domain !== '127.0.0.1' ? strtolower($route->domain) : null;
    }

    /** The part of an address that changes ("{tenant}.example.com") makes the domain unknown. */
    public static function unknown(Route $route): bool
    {
        // "{domain}" alone can be any host, 127.0.0.1 included: opened as before. "admin.127.0.0.1" (a subdomain of an
        // APP_URL that is an address) is no name at all: Symfony now refuses it.
        return $route->domain !== null && ((str_contains($route->domain, '{') && !preg_match('/^\{\w+\??\}$/', $route->domain))
            || preg_match('/[^.]\.\d+\.\d+\.\d+\.\d+$/', $route->domain) === 1);
    }

    /** @param list<Route> $routes the domain a path is asked for on: a route that answers anywhere comes first, as it does on 127.0.0.1 */
    public static function domainFor(string $path, array $routes): ?string
    {
        return self::match($path, self::patterns($routes));
    }

    /** @param list<Route> $routes @return list<array{string, int, ?string}> */
    private static function patterns(array $routes): array
    {
        $patterns = [];
        foreach ($routes as $route) {
            if (self::unknown($route)) {
                continue;
            }
            $uri = trim($route->uri, '/');
            $regex = preg_replace(['#/\\\\\{\w+\\\\\?\\\\\}#', '#\\\\\{\w+\\\\\?\\\\\}#', '#\\\\\{\w+\\\\\}#'], ['(?:/[^/]+)?', '[^/]*', '[^/]+'], preg_quote($uri, '#'));
            $patterns[] = ["#^{$regex}$#", substr_count($uri, '{'), self::fixed($route)];
        }
        usort($patterns, static fn (array $a, array $b) => [$a[1], $a[2] !== null] <=> [$b[1], $b[2] !== null]);

        return $patterns;
    }

    /** @param list<array{string, int, ?string}> $patterns */
    private static function match(string $path, array $patterns): ?string
    {
        $path = trim(rawurldecode((string) preg_replace('/[?#].*$/', '', $path)), '/');
        foreach ($patterns as [$regex, , $domain]) {
            if (preg_match($regex, $path)) {
                return $domain;
            }
        }

        return null;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (!self::reachableOn($url)) {
            return $this->http->request($method, $url, $options);
        }
        $port = (int) parse_url($url, PHP_URL_PORT);
        $domains = array_values(array_unique(array_filter(array_column($this->patterns, 2))));
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#^//([^/]+)(/.*)$#', $path, $m) && in_array(strtolower($m[1]), $domains, true)) {
            $domain = strtolower($m[1]);
            $url = str_replace(":{$port}//{$m[1]}/", ":{$port}/", $url);
        } else {
            $domain = self::match($path, $this->patterns);
        }
        if ($domain !== null) {
            // A browser (HttpBrowser) writes the Host of the address itself: only one may go.
            $headers = array_filter((array) ($options['headers'] ?? []), static fn ($name) => strcasecmp((string) $name, 'host') !== 0, ARRAY_FILTER_USE_KEY);
            $options['headers'] = ['Host' => "{$domain}:{$port}"] + $headers;
        }

        return new AppDomainsResponse($this->http->request($method, $url, $options), $domains, $port);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        throw new \LogicException('Pages are read whole here.');
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->http = $this->http->withOptions($options);

        return $clone;
    }
}
