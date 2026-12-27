<?php

declare(strict_types=1);

namespace Gradus\Baseline;

final class BaselineComparer
{
    private ?\DateTimeImmutable $recordedAt = null;

    /**
     * @param \DateTimeImmutable|null $now today, for pages that print the date (see DateShift)
     * @param array<string, list<string>>|null $installed the packages the app has now, with their namespaces (see PackageUsages::installedNamespaces()); null: not known
     */
    public function __construct(private readonly ?\DateTimeImmutable $now = null, private readonly ?array $installed = null)
    {
    }

    /**
     * @param list<Route> $currentRoutes
     * @param array<string, Snapshot> $currentSnapshots keyed by path, for the same paths as the baseline
     * @param array<string, string> $currentBodies
     * @return list<Difference> most severe first
     */
    public function compare(Baseline $baseline, array $currentRoutes, array $currentSnapshots, array $currentBodies): array
    {
        try {
            $this->recordedAt = new \DateTimeImmutable($baseline->createdAt);
        } catch (\Exception) {
            $this->recordedAt = null;
        }
        $differences = [...$this->compareRoutes($baseline->routes, $currentRoutes)];

        // Pages of package routes that the new package major no longer registers (Livewire 2's livewire.js.map):
        // the route removal is already reported; the page itself is the package's, not the app's.
        $current = array_map(static fn (Route $r) => '/' . ltrim($r->uri, '/'), $currentRoutes);
        $gone = [];
        foreach ($baseline->routes as $route) {
            $uri = '/' . ltrim($route->uri, '/');
            if (!$route->isApplicationRoute() && $route->requiredParameters() === [] && !in_array($uri, $current, true)) {
                $gone[$uri] = true;
            }
        }

        // A package's own pages (its JavaScript, its source maps) change with the package: worth knowing, not a regression.
        $packagePaths = [];
        foreach ($baseline->routes as $route) {
            if (!$route->isApplicationRoute() && $route->requiredParameters() === []) {
                $packagePaths['/' . ltrim($route->uri, '/')] = true;
            }
        }

        foreach ($baseline->snapshots as $path => $before) {
            $route = Route::of($path, $baseline->routes);
            $opened = $before->status === 200 && str_starts_with((string) $before->contentType, 'text/html');
            if ($opened && $route !== null && !$route->isApplicationRoute() && isset($currentSnapshots[$path]) && self::isGone($route, $path, $baseline->routes, $currentRoutes)) {
                // A page people opened (an admin panel's plugin that must now be registered) is lost all the same.
                $differences[] = $this->lostPage($route, $before, $currentSnapshots[$path], $baseline->routes, $currentRoutes);
                continue;
            }
            if (!$opened && isset($gone[(string) strtok($path, '?')])) {
                continue;
            }
            if (isset($packagePaths[(string) strtok($path, '?')]) && ($after = $currentSnapshots[$path] ?? null) !== null
                && !$after->failed() && $after->status === $before->status && $after->bodyHash !== $before->bodyHash) {
                $differences[] = new Difference(Difference::INFO, 'package_page_changed', $path, 'Page served by a package changed (new package version).');
                continue;
            }
            $after = $currentSnapshots[$path] ?? null;
            if ($after === null) {
                continue;
            }
            foreach ($this->compareSnapshot($before, $after, $baseline->bodies[$path] ?? '', $currentBodies[$path] ?? '') as $difference) {
                $differences[] = !BaselineRecorder::isGuest($path) ? $difference
                    : new Difference($difference->severity, $difference->kind, $difference->subject, 'Opened without signing in: ' . $difference->message, $difference->diff, $difference->newBodyHash);
            }
        }

        $rank = [Difference::ERROR => 0, Difference::WARNING => 1, Difference::INFO => 2];
        usort($differences, static fn (Difference $a, Difference $b) => [$rank[$a->severity], $a->subject] <=> [$rank[$b->severity], $b->subject]);

        return $differences;
    }

    /**
     * Whether nothing took the place of the page's route: another route that matches the address and was already there
     * takes every address (a single-page app, a CMS), and shows something else.
     *
     * @param list<Route> $before
     * @param list<Route> $after
     */
    private static function isGone(Route $route, string $path, array $before, array $after): bool
    {
        $now = Route::of($path, $after);

        return $now === null || ($now->uri !== $route->uri && self::has($before, $now->uri));
    }

    /** @param list<Route> $routes */
    private static function has(array $routes, string $uri): bool
    {
        return array_filter($routes, static fn (Route $r) => $r->uri === $uri) !== [];
    }

    /**
     * The package is still installed and its page is not there: something to fix. When the package itself went, or
     * the page only moved, it is for the owner to know.
     *
     * @param list<Route> $before
     * @param list<Route> $after
     */
    private function lostPage(Route $route, Snapshot $was, Snapshot $is, array $before, array $after): Difference
    {
        $what = $is->failed() ? "HTTP {$was->status} → no answer" : "HTTP {$was->status} → {$is->status}" . ($is->status < 400 ? ', from something else' : '');
        $named = $route->action !== 'Closure' && !str_starts_with($route->action, 'Illuminate\\');
        foreach ($after as $now) {
            if (in_array('GET', $now->methods, true) && !self::has($before, $now->uri) && (($named && $now->action === $route->action) || ((string) $route->name !== '' && $now->name === $route->name))) {
                return new Difference(Difference::WARNING, 'page_lost', $was->path, "{$what}: this page of a package is now at /" . ltrim($now->uri, '/') . '.');
            }
        }
        if (!$named) {
            return new Difference(Difference::WARNING, 'page_lost', $was->path, "{$what}: a package added this page, and none does now.");
        }

        return $this->isInstalled($route)
            ? new Difference(Difference::ERROR, 'page_lost', $was->path, "{$what}: the page is a package's ({$route->action}), whose new version no longer adds it by itself. See its upgrade guide: it may have to be registered now.")
            : new Difference(Difference::WARNING, 'page_lost', $was->path, "{$what}: the page was of a package the app no longer has ({$route->action}).");
    }

    /** By the package's name, which stays when a new version changes its namespace; an older baseline has only the namespace. */
    private function isInstalled(Route $route): bool
    {
        if ($this->installed === null) {
            return true;
        }

        return $route->package !== null ? isset($this->installed[$route->package])
            : array_filter(array_merge([], ...array_values($this->installed)), static fn (string $namespace) => stripos($route->action, rtrim($namespace, '\\') . '\\') === 0) !== [];
    }

    /**
     * @param list<Route> $before
     * @param list<Route> $after
     * @return iterable<Difference>
     */
    private function compareRoutes(array $before, array $after): iterable
    {
        $old = [];
        foreach ($before as $route) {
            $old[$route->key()] = $route;
        }
        $new = [];
        foreach ($after as $route) {
            $new[$route->key()] = $route;
        }

        // Same URI, different method list: usually the framework changed what Route::any() covers
        // (Laravel 13 added QUERY). Pair them so that it is reported as a method change, not a removed route.
        $matched = [];
        foreach ($old as $key => $route) {
            if (isset($new[$key])) {
                $matched[$key] = $key;
                continue;
            }
            foreach ($new as $newKey => $candidate) {
                if (!isset($old[$newKey]) && !in_array($newKey, $matched, true) && ltrim($candidate->uri, '/') === ltrim($route->uri, '/')
                    && array_intersect($candidate->methods, $route->methods) !== []) {
                    $matched[$key] = $newKey;
                    break;
                }
            }
        }

        foreach ($old as $key => $route) {
            $now = isset($matched[$key]) ? $new[$matched[$key]] : null;
            if ($now?->problem !== null && $route->problem === null) {
                yield new Difference(Difference::ERROR, 'route_broken', $key, "Laravel can no longer use this route: {$now->problem}");
            }
            if (!isset($matched[$key])) {
                yield $route->isApplicationRoute()
                    ? new Difference(Difference::ERROR, 'route_removed', $key, 'Application route no longer exists.')
                    : new Difference(Difference::INFO, 'route_removed', $key, "Package route removed ({$route->action}).");
                continue;
            }
            if (!$route->isApplicationRoute()) {
                continue;
            }
            $current = $new[$matched[$key]];
            if ($lostMethods = array_values(array_diff($route->methods, $current->methods))) {
                yield new Difference(Difference::ERROR, 'route_methods', $key, 'Methods no longer accepted: ' . implode(', ', $lostMethods) . '.');
            }
            if ($addedMethods = array_values(array_diff($current->methods, $route->methods))) {
                yield new Difference(Difference::INFO, 'route_methods', $key, 'Methods now also accepted: ' . implode(', ', $addedMethods) . '.');
            }
            if ($current->action !== $route->action) {
                yield new Difference(Difference::WARNING, 'route_changed', $key, "Handler changed: {$route->action} → {$current->action}.");
            }
            // Laravel 11+ lists middleware by alias or class depending on the app structure; compare as sets.
            $lost = array_diff($route->middleware, $current->middleware);
            $gained = array_diff($current->middleware, $route->middleware);
            if ($lost !== [] || $gained !== []) {
                yield new Difference(
                    Difference::WARNING,
                    'route_middleware',
                    $key,
                    'Middleware changed: ' . trim(($lost ? '-' . implode(', -', $lost) : '') . ' ' . ($gained ? '+' . implode(', +', $gained) : '')),
                );
            }
        }

        foreach ($new as $key => $route) {
            if (!isset($old[$key]) && !in_array($key, $matched, true)) {
                yield new Difference(Difference::INFO, 'route_added', $key, "New route ({$route->action}).");
            }
        }
    }

    /** @return iterable<Difference> */
    private function compareSnapshot(Snapshot $before, Snapshot $after, string $oldBody, string $newBody): iterable
    {
        $path = $before->path;

        if (($before->status === 429 || $after->status === 429) && $before->status < 500 && $after->status < 500 && !$before->failed() && !$after->failed()) {
            if ($before->status !== $after->status) {
                yield new Difference(Difference::INFO, 'rate_limited', $path, 'Not compared: the app limits how often it may be asked (HTTP 429).');
            }

            return;
        }

        if ($after->failed()) {
            yield new Difference($before->failed() ? Difference::INFO : Difference::ERROR, 'request_failed', $path, "Request failed: {$after->error}");

            return;
        }
        if ($before->failed()) {
            yield new Difference(Difference::INFO, 'request_recovered', $path, "Responds now (HTTP {$after->status}); it failed when the baseline was recorded.");

            return;
        }

        if ($after->status >= 500) {
            yield $before->status >= 500
                ? new Difference(Difference::INFO, 'server_error', $path, "HTTP {$after->status}: was already failing in the baseline.")
                : new Difference(Difference::ERROR, 'server_error', $path, "HTTP {$before->status} → {$after->status}: server error after the upgrade.", self::errorHint($newBody));

            return;
        }

        if ($after->status !== $before->status) {
            $broke = $before->status < 400 && $after->status >= 400;
            yield new Difference($broke ? Difference::ERROR : Difference::WARNING, 'status_changed', $path, "HTTP {$before->status} → {$after->status}.");

            return;
        }

        if ($after->location !== $before->location) {
            yield new Difference(Difference::WARNING, 'redirect_changed', $path, "Redirect target changed: {$before->location} → {$after->location}.");
        }
        if ($after->contentType !== $before->contentType) {
            yield new Difference(Difference::WARNING, 'content_type_changed', $path, "Content type changed: {$before->contentType} → {$after->contentType}.");
        }
        if ($after->bodyHash !== $before->bodyHash && str_starts_with($oldBody, '{binary ') && !str_starts_with($newBody, '{binary ') && $after->contentType === $before->contentType) {
            // Recorded before file contents were compared (only the file type was kept).
            yield new Difference(Difference::INFO, 'body_not_recorded', $path, 'File contents are compared since a newer version of Gradus: re-record the baseline to check them.');

            return;
        }
        if ($after->bodyHash !== $before->bodyHash && $this->recordedAt !== null
            && DateShift::equivalent($oldBody, $newBody, $this->recordedAt, $this->now ?? new \DateTimeImmutable())) {
            return; // only today's date and day counters moved since the baseline was recorded
        }
        if ($after->bodyHash !== $before->bodyHash) {
            // The same lines in another order: a list the query does not sort (the database picks the order), not
            // content that changed. Worth a look, never breakage.
            $sorted = static function (string $body): array {
                $lines = explode("\n", trim($body));
                sort($lines);

                return $lines;
            };
            if ($sorted($oldBody) === $sorted($newBody)) {
                yield new Difference(Difference::WARNING, 'body_reordered', $path, 'Same content in another order (a list without a fixed sort?).', LineDiff::diff($oldBody, $newBody, 2, 12), sha1($newBody));

                return;
            }
            yield new Difference(Difference::WARNING, 'body_changed', $path, 'Response body changed.', LineDiff::diff($oldBody, $newBody), sha1($newBody));
        }
    }

    /** First lines of an error page usually name the exception: enough to start investigating. @return list<string> */
    private static function errorHint(string $body): array
    {
        if (preg_match('#<title>(.*?)</title>#is', $body, $m)) {
            return ['  ' . html_entity_decode(trim($m[1]))];
        }

        return array_map(static fn (string $l) => '  ' . mb_strimwidth($l, 0, 200, '…'), array_slice(explode("\n", $body), 0, 5));
    }
}
