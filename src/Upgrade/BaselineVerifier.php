<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Baseline\AppDomains;
use Gradus\Baseline\Baseline;
use Gradus\Baseline\Coverage;
use Gradus\Baseline\BaselineComparer;
use Gradus\Baseline\BaselineRecorder;
use Gradus\Baseline\Difference;
use Gradus\Baseline\DirectLogin;
use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LostElements;
use Gradus\Baseline\LoginFailed;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\RouteDiscovery;
use Gradus\Baseline\TestUser;
use Gradus\Baseline\TestUserManager;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Serves the working copy with the step's PHP binary (`artisan serve`, local only) and compares
 * its behavior with the baseline recorded before the upgrade.
 */
final class BaselineVerifier
{
    /** @var list<string> what most pages showed in the baseline and none did at the last check (LostElements) */
    public array $lostElements = [];

    public function __construct(
        private readonly string $path,
        private readonly string $baselineDir,
        private ?string $loginPassword,
    ) {
    }

    public function available(): bool
    {
        return is_file("{$this->baselineDir}/baseline.json");
    }

    /** How much of the app the baseline watches; null without a baseline. */
    public function coverage(): ?Coverage
    {
        return $this->available() ? Coverage::of(Baseline::load($this->baselineDir)) : null;
    }

    /** Pages the baseline leaves out for the domain they answer on. @return list<string> */
    public function onOtherDomains(): array
    {
        return $this->available() ? Baseline::load($this->baselineDir)->onOtherDomains() : [];
    }

    /**
     * The baseline signs in as Gradus's test user, removed after the last upgrade: create it again (it takes the id
     * the baseline was recorded with), so that the upgrade can sign in. Returns the new user's email, or null.
     */
    public function ensureTestUser(string $php): ?string
    {
        if (!$this->available() || TestUser::load($this->path) !== null) {
            return null;
        }
        $baseline = Baseline::load($this->baselineDir);
        if ($baseline->login === null || !TestUser::isOurs($baseline->login->username)) {
            return null;
        }
        $server = new AppServer($this->path, $php, AppServer::portFor($baseline->baseUrl));
        try {
            $http = AppDomains::over(HttpClient::create(['timeout' => 30, 'headers' => ['User-Agent' => 'gradus']]), $baseline->routes);
            $url = $server->start($http);
            // The one the baseline signs in with, whatever this Gradus would choose for the app today.
            TestUser::rememberEmail($this->path, $baseline->login->username);
            try {
                $user = (new TestUserManager($this->path, $php, $baseline->login->loginPath))->create(null, TestUserManager::signInCheck($http, $url, $baseline->login->loginPath, $baseline->login->direct ? new DirectLogin($this->path, $php) : null));
            } catch (LoginFailed $e) {
                throw new UpgradeFailed('The baseline signs in as Gradus\'s test user, which was removed, and it could not be created again: ' . $e->getMessage());
            }
            $this->loginPassword = $user->password;

            return $user->email;
        } finally {
            $server->stop();
        }
    }

    /**
     * One page, signed in as the baseline's user: what it answers now, next to what was recorded before the upgrade.
     * For the coding agent, which can see a page's error this way without the password or a browser.
     *
     * @return array{status: int, location: ?string, recordedStatus: ?int, text: string, logged: list<string>}
     */
    public function page(string $php, string $requestPath): array
    {
        $baseline = Baseline::load($this->baselineDir);
        $requestPath = str_starts_with($requestPath, '//') ? $requestPath : '/' . ltrim($requestPath, '/'); // "//domain/page": AppDomains
        $server = new AppServer($this->path, $php, AppServer::portFor($baseline->baseUrl));
        $log = new AppLog($this->path);
        try {
            $http = AppDomains::over(HttpClient::create(['timeout' => 60, 'headers' => ['User-Agent' => 'gradus']]), $baseline->routes);
            $url = $server->start($http);
            $session = [];
            if (!BaselineRecorder::isGuest($requestPath) && $baseline->login !== null && $this->loginPassword !== null && $this->loginPassword !== '') {
                $session = (new FormLogin($http, new DirectLogin($this->path, $php)))->session($url, $baseline->login, $this->loginPassword);
            }
            $log->mark();
            $response = $http->request('GET', $url . $requestPath, ['max_redirects' => 0, 'headers' => ['Accept' => 'text/html,application/json;q=0.9,*/*;q=0.8'] + $session]);
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $body = $response->getContent(false);
            $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#si', ' ', $body)))));

            return [
                'status' => $status,
                'location' => $headers['location'][0] ?? null,
                'recordedStatus' => $baseline->snapshots[$requestPath]->status ?? null,
                'text' => mb_strimwidth($text, 0, 1500, '…'),
                'logged' => $log->errorsSinceMark(6),
            ];
        } finally {
            $server->stop();
        }
    }

    /**
     * Records the baseline again, now, on the version about to be upgraded: the same pages, the same test user. A
     * baseline recorded days ago differs today wherever the data or the date moved (this week's agenda, a list in
     * another order) without any change to the code; one recorded a minute before the first step does not. The
     * recorded one is kept beside it ("<dir>-recorded"), the first time only.
     *
     * @return int pages recorded
     */
    public function refresh(string $php): int
    {
        $baseline = Baseline::load($this->baselineDir);
        $kept = rtrim($this->baselineDir, '/') . '-recorded';
        if (!is_dir($kept)) {
            @mkdir("{$kept}/bodies", 0777, true);
            foreach ([...(glob("{$this->baselineDir}/*") ?: []), ...(glob("{$this->baselineDir}/bodies/*") ?: [])] as $file) {
                if (is_file($file)) {
                    copy($file, $kept . substr($file, strlen(rtrim($this->baselineDir, '/'))));
                }
            }
        }
        // The routes first: they say which pages answer on a domain of their own, which an older baseline does not.
        $routes = (new RouteDiscovery($php))->discover($this->path);
        $server = new AppServer($this->path, $php, AppServer::portFor($baseline->baseUrl));
        try {
            $http = AppDomains::over(HttpClient::create(['timeout' => 30, 'headers' => ['User-Agent' => 'gradus']]), $routes);
            $url = $server->start($http);
            $session = [];
            if ($baseline->login !== null) {
                if ($this->loginPassword === null || $this->loginPassword === '') {
                    throw new UpgradeFailed('The baseline signs in as ' . $baseline->login->username . ': set $GRADUS_LOGIN_PASSWORD so it can be recorded again.');
                }
                $session = (new FormLogin($http, new DirectLogin($this->path, $php)))->session($url, $baseline->login, $this->loginPassword);
            }
            [$snapshots, $bodies] = $this->capturePages($server, $http, $url, $session, $baseline, $php);
        } finally {
            $server->stop();
        }
        // Same pages, same login, same skipped routes: only what they answer is new.
        (new Baseline(gmdate('Y-m-d\TH:i:s\Z'), $baseline->baseUrl, $baseline->laravelVersion, $routes, $snapshots, $bodies, $baseline->skipped, $baseline->login))->save($this->baselineDir);

        return count($snapshots);
    }

    /**
     * Every page of the baseline, as the app answers now. PHP's built-in server is one process: a page that hangs
     * (or kills it) would fail every page after it, so the server starts again for the others.
     *
     * @param array<string, string> $session
     * @return array{array<string, \Gradus\Baseline\Snapshot>, array<string, string>}
     */
    private function capturePages(AppServer $server, \Symfony\Contracts\HttpClient\HttpClientInterface $http, string &$url, array $session, Baseline $baseline, string $php): array
    {
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), [], [], $session);
        $snapshots = [];
        $bodies = [];
        $done = 0;
        foreach (array_keys($baseline->snapshots) as $requestPath) {
            \Gradus\Console\Activity::progress('Opening the baseline\'s pages', ++$done, count($baseline->snapshots));
            [$snapshots[$requestPath], $bodies[$requestPath]] = $recorder->capture($url, $requestPath);
            if (BaselineRecorder::serverLost($snapshots[$requestPath])) {
                $server->stop();
                $url = $server->start($http);
                if ($baseline->login !== null && $this->loginPassword !== null && $this->loginPassword !== '') {
                    try {
                        $session = (new FormLogin($http, new DirectLogin($this->path, $php)))->session($url, $baseline->login, $this->loginPassword);
                    } catch (LoginFailed) {
                        $session = [];
                    }
                }
                $recorder = new BaselineRecorder($http, new ResponseNormalizer(), [], [], $session);
            }
        }

        \Gradus\Console\Activity::done();

        return [$snapshots, $bodies];
    }

    /** @return list<Difference> most severe first */
    public function verify(string $php): array
    {
        $baseline = Baseline::load($this->baselineDir);
        $server = new AppServer($this->path, $php, AppServer::portFor($baseline->baseUrl));
        try {
            $http = AppDomains::over(HttpClient::create(['timeout' => 30, 'headers' => ['User-Agent' => 'gradus']]), $baseline->routes);
            $url = $server->start($http);

            $session = [];
            if ($baseline->login !== null) {
                if ($this->loginPassword === null || $this->loginPassword === '') {
                    throw new UpgradeFailed('The baseline signs in as ' . $baseline->login->username . ': set $GRADUS_LOGIN_PASSWORD so the upgrade can sign in too.');
                }
                try {
                    $session = (new FormLogin($http, new DirectLogin($this->path, $php)))->session($url, $baseline->login, $this->loginPassword);
                } catch (LoginFailed $e) {
                    // Say what the page shows instead: a fatal error is printed there, not logged by the app.
                    $page = '';
                    try {
                        $page = $http->request('GET', $url . $baseline->login->loginPath)->getContent(false);
                    } catch (\Throwable) {
                    }
                    $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $page)))));
                    throw new LoginFailed($e->getMessage() . ($text !== '' ? ' The page shows: ' . mb_strimwidth($text, 0, 300, '…') : ''));
                }
            }

            [$snapshots, $bodies] = $this->capturePages($server, $http, $url, $session, $baseline, $php);
            $this->lostElements = LostElements::between($baseline->snapshots, $baseline->bodies, $snapshots, $bodies);
            // An app that no longer boots for route:list (a class the new major moved) is breakage to fix, not a stop.
            try {
                $routes = (new RouteDiscovery($php))->discover($this->path);
            } catch (\RuntimeException $e) {
                return [new Difference(Difference::ERROR, 'routes_failed', 'php artisan route:list', 'The app no longer lists its routes: ' . $e->getMessage()),
                    ...(new BaselineComparer(installed: \Gradus\Project\PackageUsages::installedNamespaces($this->path)))->compare($baseline->renormalized(new ResponseNormalizer()), $baseline->routes, $snapshots, $bodies)];
            }

            return (new BaselineComparer(installed: \Gradus\Project\PackageUsages::installedNamespaces($this->path)))->compare($baseline->renormalized(new ResponseNormalizer()), $routes, $snapshots, $bodies);
        } finally {
            $server->stop();
        }
    }
}
