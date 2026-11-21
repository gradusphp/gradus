<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

use LaravelUpgrader\Baseline\Baseline;
use LaravelUpgrader\Baseline\BaselineComparer;
use LaravelUpgrader\Baseline\BaselineRecorder;
use LaravelUpgrader\Baseline\Difference;
use LaravelUpgrader\Baseline\FormLogin;
use LaravelUpgrader\Baseline\ResponseNormalizer;
use LaravelUpgrader\Baseline\RouteDiscovery;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Serves the working copy with the step's PHP binary (`artisan serve`, local only) and compares
 * its behavior with the baseline recorded before the upgrade.
 */
final class BaselineVerifier
{
    public function __construct(
        private readonly string $path,
        private readonly string $baselineDir,
        private readonly ?string $loginPassword,
    ) {
    }

    public function available(): bool
    {
        return is_file("{$this->baselineDir}/baseline.json");
    }

    /** @return list<Difference> most severe first */
    public function verify(string $php): array
    {
        $baseline = Baseline::load($this->baselineDir);
        $port = self::portFor($baseline->baseUrl);
        $url = "http://127.0.0.1:{$port}";

        $server = new Process([$php, 'artisan', 'serve', '--host=127.0.0.1', "--port={$port}", '--no-reload'], $this->path, null, null, null);
        $server->start();
        try {
            $http = HttpClient::create(['timeout' => 30, 'headers' => ['User-Agent' => 'laravel-upgrader']]);
            self::waitUntilUp($http, $url, $server);

            $session = [];
            if ($baseline->login !== null) {
                if ($this->loginPassword === null || $this->loginPassword === '') {
                    throw new UpgradeFailed('The baseline signs in as ' . $baseline->login->username . ': set $LARAVEL_UPGRADER_LOGIN_PASSWORD so the upgrade can sign in too.');
                }
                $session = ['Cookie' => (new FormLogin($http))->login($url, $baseline->login, $this->loginPassword)];
            }

            $recorder = new BaselineRecorder($http, new ResponseNormalizer(), [], [], $session);
            $snapshots = [];
            $bodies = [];
            foreach (array_keys($baseline->snapshots) as $requestPath) {
                [$snapshots[$requestPath], $bodies[$requestPath]] = $recorder->capture($url, $requestPath);
            }
            $routes = (new RouteDiscovery($php))->discover($this->path);

            return (new BaselineComparer())->compare($baseline->renormalized(new ResponseNormalizer()), $routes, $snapshots, $bodies);
        } finally {
            $server->stop(3);
        }
    }

    /**
     * The port the baseline was recorded on when it is free: pages that print APP_URL then match.
     * Otherwise any free port.
     */
    private static function portFor(string $baseUrl): int
    {
        $port = (int) (parse_url($baseUrl, PHP_URL_PORT) ?: 0);
        if ($port > 0 && self::isFree($port)) {
            return $port;
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new UpgradeFailed('No free local port to serve the app on.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private static function isFree(int $port): bool
    {
        $socket = @stream_socket_server("tcp://127.0.0.1:{$port}");
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private static function waitUntilUp(HttpClientInterface $http, string $url, Process $server): void
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            if (!$server->isRunning()) {
                throw new UpgradeFailed("artisan serve stopped:\n" . trim($server->getErrorOutput() . $server->getOutput()));
            }
            try {
                $http->request('GET', $url . '/', ['max_redirects' => 0, 'timeout' => 5])->getStatusCode();

                return;
            } catch (\Throwable) {
                usleep(300_000);
            }
        }
        throw new UpgradeFailed("The app did not answer on {$url} within 30 seconds.");
    }
}
