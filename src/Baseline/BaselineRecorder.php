<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Requests every GET route that is safe to call and records the normalized
 * responses. Meant for a local or staging instance with representative data,
 * never for production: even GET routes can have side effects in old apps.
 */
final class BaselineRecorder
{
    /** Routes skipped unless the user removes them from the exclusions. */
    public const DEFAULT_EXCLUDES = [
        '#(^|/)(logout|log-out|signout|sign-out)(/|$)#i',
        '#(^|/)(delete|destroy|remove|trash|purge|reset)(/|$|-)#i',
        // State-changing actions that old apps sometimes expose as GET links.
        '#(^|/)(toggle|activate|deactivate|approve|reject|send|resend|import|sync)(/|$|-)#i',
        '#(^|/|-)mark-?as#i', // mark-as-read, report-markassent
        // Copies a record on every visit (seen: modelli/{modello}/duplicate as a GET link).
        '#(^|/)(duplicate|clone|replicate|copy|archive|unarchive|restore|publish|unpublish|cancel|close|reopen)(/|$|-)#i',
        // Install, update or switch modules and apps from a GET link (seen: Akaunting's apps/{alias}/uninstall and
        // install/updates/run/{alias}/{version}, which stopped the server).
        '#(^|/)(enable|disable|install|uninstall|upgrade|run|execute|deploy|migrate|seed)(/|$|-)#i',
        '#(^|/)updates?/(run|install|download|unzip|copy|finish|post)#i',
        // Status changes as GET links that redirect back to the same page (seen: Akaunting's bills/{id}/paid, /cancelled).
        '#(^|/)(paid|unpaid|cancelled|canceled|received|voided|refunded|mark-?paid|mark-?sent)(/|$)#i',
        // Email confirmation links consume a token, and some sign the user out (seen: confirmEmail → Auth::logout()).
        '#(^|/)(confirm|verify)-?e?mail#i',
        '#(^|/)email/verify(/|$)#i',
        // Sign-up and invitation pages consume invite tokens; some sign the current user out (seen: completeSignup).
        '#(^|/)(complete-?)?(register|sign-?up)(/|$)#i',
        // Makes an invitation, and mails it, on every visit (seen: Akaunting's auth/users/{user}/invite).
        '#\}/(re-?)?invite(/|$)#i',
        '#reset-?password|password-?reset|password/reset#i', // completeResetPassword, password-reset/{token}
        '#(^|/)(teams?|workspaces?)/\{\w+\??\}/leave(/|$)#i',
        // Locks the session until the password is typed (Filament's lock screen plugins).
        '#(^|/)(lock-?screen|screen/lock)(/|$)#i',
        // Makes the session forget the company or team chosen: every page after it would ask for one (seen: Payvel's change-company).
        '#(^|/)(change|switch)[-_/]?(company|companies|team|tenant|organi[sz]ation|workspace|branch|store)(/|$)#i',
        '#(^|/)(company|companies|teams?|tenants?|organi[sz]ations?|workspaces?|branch(es)?|stores?)/(\{\w+\??\}/)?(change|switch)(/|$)#i',
        // Switches the session to another user (lab404/laravel-impersonate and similar).
        '#(^|/)impersonat#i',
        '#(^|/)(log-?in-?as|sign-?in-?as|act-?as|masquerade|(switch|change)-?user)(/|$|-)#i',

        '#^_ignition/#',
        '#^(telescope|horizon|_debugbar|pulse)(/|$)#',
    ];

    /**
     * @param list<string> $excludes Regexes matched against the route URI.
     * @param array<string, string> $parameters Values for required route parameters, by name (e.g. id=1), or by the address
     *                                          up to them when each address has its own (admin/posts/{record}=12).
     * @param array<string, string> $headers Extra headers, e.g. a session Cookie to reach pages behind login.
     */
    /** @var callable(int): void */
    private $sleep;

    /** Added to the address of a page opened without the session, as someone not signed in sees it. */
    public const GUEST = 'gradus-guest';

    /** How the reason of a page left out for its domain starts. */
    public const OTHER_DOMAIN = 'answers only on ';

    /** Seconds a whole recording may spend waiting for rate limits: an API that allows 2 requests a minute took hours. */
    private const MAX_WAIT = 300;
    private int $waited = 0;

    /**
     * Starts the app's server again, when the caller runs it: PHP's built-in server is one process, so a page that
     * hangs or kills it would fail every page after it.
     *
     * @var (\Closure(): void)|null
     */
    public ?\Closure $restartServer = null;

    /** @var array<string, string> URIs never opened, whatever the exclusions: their code empties the database (DatabaseResets) => the command */
    public array $databaseResets = [];

    /** @var array<string, string> pages left out, whatever their route => why */
    public array $leftOut = [];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ResponseNormalizer $normalizer,
        private readonly array $excludes = self::DEFAULT_EXCLUDES,
        private readonly array $parameters = [],
        private readonly array $headers = [],
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** @param list<Route> $routes */
    public function record(array $routes, string $baseUrl, ?string $laravelVersion, ?callable $progress = null, ?LoginConfig $login = null): Baseline
    {
        $baseUrl = rtrim($baseUrl, '/');
        $domains = AppDomains::reachableOn($baseUrl);
        $paths = [];
        $skipped = [];
        $own = [];

        foreach ($routes as $route) {
            if (!in_array('GET', $route->methods, true)) {
                continue;
            }
            $path = $this->pathFor($route, $reason, $itsOwn);
            if ($path !== null && $domains && AppDomains::unknown($route)) {
                [$reason, $path] = [self::OTHER_DOMAIN . $route->domain, null];
            } elseif ($path !== null && $domains && ($domain = AppDomains::fixed($route)) !== null && AppDomains::domainFor($path, $routes) !== $domain) {
                // The same address is another page without the domain, or on another one ("/" of the site and of its panel).
                $path = "//{$domain}{$path}";
            }
            if ($path !== null && isset($this->leftOut[$path])) {
                [$reason, $path] = [$this->leftOut[$path], null];
            }
            if ($path === null) {
                $skipped[] = "/{$route->uri}: {$reason}";
                continue;
            }
            $paths[$path] = true;
            if ($itsOwn) {
                $own[$path] = $route->uri;
            }
        }
        // Signed in, the login page only sends to the home: what a guest sees there would never be looked at.
        if (isset($this->headers['Cookie'])) {
            $form = $login === null ? null : (str_starts_with($login->loginPath, '//') ? $login->loginPath : '/' . ltrim($login->loginPath, '/'));
            foreach (array_keys($paths + ($form !== null ? [$form => true] : [])) as $path) {
                if ($path === $form || preg_match('#/(log|sign)-?in$#i', $path)) {
                    $paths["{$path}?" . self::GUEST] = true;
                }
            }
        }

        $snapshots = [];
        $bodies = [];
        $queue = array_keys($paths);
        while (($path = array_shift($queue)) !== null) {
            [$snapshots[$path], $bodies[$path]] = $this->capture($baseUrl, $path);
            if ($this->restartServer !== null && self::serverLost($snapshots[$path])) {
                ($this->restartServer)();
            }
            // The record Gradus picked is one this user may not see (another company's): the page says nothing.
            if (isset($own[$path]) && in_array($snapshots[$path]->status, [403, 404], true)) {
                unset($snapshots[$path], $bodies[$path], $paths[$path]);
                $skipped[] = "/{$own[$path]}: the test user cannot open the record tried (pass another with --param)";
                continue;
            }
            // A GET that redirects somewhere new on every visit creates something each time (seen: create-page making
            // a draft and redirecting to /draft/{id}). Visiting it again during each step would change the data the
            // other pages show: it is left out, like a delete link.
            $location = $snapshots[$path]->location;
            if ($location !== null && $snapshots[$path]->status >= 300 && $snapshots[$path]->status < 400) {
                [$again] = $this->capture($baseUrl, $path);
                if ($again->location !== null && $again->location !== $location) {
                    unset($snapshots[$path], $bodies[$path]);
                    $skipped[] = "{$path}: creates a record on every visit (redirects to {$location}, then to {$again->location}); exclude it or remove what it created";
                    continue;
                }
                // Every address sent to the one with the language ("/admin" → "/ar/admin", laravel-localization): the page
                // is there, and Laravel's list of routes does not know it.
                $local = (string) preg_replace('/[?#].*$/', '', $location);
                if (preg_match('#^/[a-z]{2}(?:[-_][A-Za-z]{2,4})?(?=/|$)(.*)$#', $local, $m) && rtrim($m[1], '/') === rtrim($path, '/') && !isset($paths[$local])) {
                    $paths[$local] = true;
                    $queue[] = $local;
                }
            }
            if ($progress !== null) {
                $progress($snapshots[$path]);
            }
        }

        // What those routes created shows up in the pages recorded after them, not in the ones before: with them left
        // out, the data no longer moves, so every page is recorded again from the same data.
        if (count($snapshots) < count($paths)) {
            foreach (array_keys($snapshots) as $path) {
                [$snapshots[$path], $bodies[$path]] = $this->capture($baseUrl, $path);
            }
        }

        return new Baseline(gmdate('Y-m-d\TH:i:s\Z'), $baseUrl, $laravelVersion, $routes, $snapshots, $bodies, $skipped, $login);
    }

    /** No answer at all: the page hung, or the server is gone. */
    public static function serverLost(Snapshot $snapshot): bool
    {
        return preg_match('/timeout|timed out|Failed to connect|Connection refused|Empty reply/i', (string) $snapshot->error) === 1;
    }

    /** @return array{Snapshot, string} */
    public function capture(string $baseUrl, string $path): array
    {
        $headers = self::isGuest($path) ? array_diff_key($this->headers, ['Cookie' => 1, 'X-CSRF-TOKEN' => 1, 'X-XSRF-TOKEN' => 1]) : $this->headers;
        try {
            // Rate-limited routes (an API's throttle:60) answer 429 once the walk through every page goes faster than
            // the limit: wait as told and ask again, so the page is recorded rather than "Too Many Requests".
            for ($attempt = 0; ; $attempt++) {
                $response = $this->http->request('GET', $baseUrl . $path, [
                    'max_redirects' => 0,
                    'headers' => ['Accept' => 'text/html,application/json;q=0.9,*/*;q=0.8'] + $headers,
                ]);
                $status = $response->getStatusCode();
                $responseHeaders = $response->getHeaders(false);
                $body = $response->getContent(false);
                if ($status !== 429 || $attempt >= 3) {
                    break;
                }
                $wait = (int) ($responseHeaders['retry-after'][0] ?? 0);
                $wait = max(1, $wait > 0 ? $wait : 10);
                // A limit this low (2 requests a minute) never lets a walk through every page by.
                $limit = (int) ($responseHeaders['x-ratelimit-limit'][0] ?? 60);
                if ($wait > 70 || ($limit < 20 && $wait > 10) || $this->waited + $wait > self::MAX_WAIT) {
                    break; // recorded as it is: the comparison leaves it out
                }
                $this->waited += $wait;
                ($this->sleep)($wait);
            }
        } catch (\Throwable $e) {
            return [new Snapshot($path, 0, null, null, '', $e->getMessage()), ''];
        }

        // PHP answers 200 when it prints a fatal error itself (display_errors on): the page is broken all the same.
        if ($status < 300 && preg_match('#<b>(?:Fatal|Parse) error</b>:  .+ on line <b>\d+</b><br />#s', $body)) {
            $status = 500;
        }

        $contentType = $responseHeaders['content-type'][0] ?? null;
        $normalized = $this->normalizer->normalize(ResponseNormalizer::errorPage($body, $status), $contentType, $baseUrl);

        return [
            new Snapshot(
                $path,
                $status,
                $this->normalizer->normalizeLocation($responseHeaders['location'][0] ?? null, $baseUrl),
                $contentType !== null ? strtolower(trim(explode(';', $contentType)[0])) : null,
                sha1($normalized),
            ),
            $normalized,
        ];
    }

    /** An address opened as someone not signed in. */
    public static function isGuest(string $path): bool
    {
        return str_ends_with($path, '?' . self::GUEST);
    }

    private function pathFor(Route $route, ?string &$reason, ?bool &$itsOwn = null): ?string
    {
        $itsOwn = false;
        if (isset($this->databaseResets[$route->uri])) {
            $reason = "empties or refills the database ({$this->databaseResets[$route->uri]})";

            return null;
        }
        foreach ($this->excludes as $pattern) {
            if (preg_match($pattern, $route->uri)) {
                $reason = 'excluded (possible side effects)';

                return null;
            }
        }

        $path = '/' . ltrim($route->uri, '/');
        foreach ($route->requiredParameters() as $name) {
            $address = substr($route->uri, 0, (int) strpos($route->uri, '{' . $name . '}')) . '{' . $name . '}';
            $itsOwn = $itsOwn || isset($this->parameters[$address]);
            $value = $this->parameters[$address] ?? $this->parameters[$name] ?? null;
            if ($value === null) {
                $reason = "needs a value for {{$name}} (pass --param={$name}=…)";

                return null;
            }
            $path = str_replace('{' . $name . '}', rawurlencode($value), $path);
        }

        // Optional parameters are left out: the route's default case.
        $path = preg_replace('#/\{\w+\?\}#', '', $path) ?? $path;

        return $path === '' ? '/' : $path;
    }
}
