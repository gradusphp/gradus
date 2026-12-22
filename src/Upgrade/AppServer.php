<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Serves a working copy locally with PHP's built-in server, the way `artisan serve` does, but as one process Gradus
 * owns: `artisan serve` starts `php -S` as a child that survives when the parent is stopped (and forks more with
 * PHP_CLI_SERVER_WORKERS), leaving servers on the baseline's port that then answer for the wrong version.
 */
final class AppServer
{
    private ?Process $process = null;

    public function __construct(private readonly string $path, private readonly string $php, private readonly int $port)
    {
    }

    /** Starts the server and waits until it answers. @return string its base URL */
    public function start(?HttpClientInterface $http = null): string
    {
        // The router Laravel's serve command uses: the framework's (Laravel 9+) or the app's own server.php (older apps).
        $router = "{$this->path}/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php";
        if (!is_file($router)) {
            $router = "{$this->path}/server.php";
        }
        // Apps made for shared hosting keep index.php in the project root (Akaunting): serve that folder then.
        $docroot = rtrim("{$this->path}/" . \Gradus\Project\PublicFolder::of($this->path), '/');
        // PHP's built-in server exits altogether when a request exceeds max_execution_time (a slow PDF was enough):
        // give requests time, so one slow page does not take every later page down with it.
        $command = [$this->php, '-d', 'max_execution_time=300', '-S', "127.0.0.1:{$this->port}", '-t', $docroot];
        // The server.php of an app that moved index.php out of public/ still asks for the one there: without a router,
        // PHP's server sends every address to the index.php of the folder it serves.
        $lost = $router === "{$this->path}/server.php" && is_file($router) && !is_file("{$this->path}/public/index.php")
            && str_contains((string) file_get_contents($router), 'public/index.php');
        if (is_file($router) && !$lost) {
            $command[] = $router;
        }
        // One process: no forked workers to leave behind.
        $this->process = new Process($command, $docroot, ['PHP_CLI_SERVER_WORKERS' => false], null, null);
        // Its output goes nowhere: in a pipe nobody reads it fills up (64 KB), and the server stops for good in the middle of
        // a page. An app that logs to stdout or stderr (Firefly III, most Docker setups) gets there within a few pages.
        $this->process->disableOutput();
        $this->process->start();

        $url = "http://127.0.0.1:{$this->port}";
        $http ??= HttpClient::create(['timeout' => 5]);
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            \Gradus\Console\Activity::status('Starting the app');
            if (!$this->process->isRunning()) {
                \Gradus\Console\Activity::done();
                throw new UpgradeFailed("The app could not be served on port {$this->port}:\n" . self::whyNot($command, $docroot));
            }
            try {
                $http->request('GET', $url . '/', ['max_redirects' => 0, 'timeout' => 5])->getStatusCode();
                \Gradus\Console\Activity::done();

                return $url;
            } catch (\Throwable) {
                usleep(300_000);
            }
        }
        $this->stop();
        \Gradus\Console\Activity::done();
        throw new UpgradeFailed("The app did not answer on {$url} within 30 seconds.");
    }

    /** What the server says when it does not start. @param list<string> $command */
    private static function whyNot(array $command, string $docroot): string
    {
        $again = new Process($command, $docroot, ['PHP_CLI_SERVER_WORKERS' => false], null, 3);
        try {
            $again->run();
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            return 'it stopped before answering; started again, it stays up. Try once more.';
        }

        return trim($again->getErrorOutput() . $again->getOutput());
    }

    public function stop(): void
    {
        $this->process?->stop(3);
        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }

    /** The port the baseline was recorded on when it is free (pages that print APP_URL then match), otherwise any free port. */
    public static function portFor(string $baseUrl): int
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

    public static function isFree(int $port): bool
    {
        $socket = @stream_socket_server("tcp://127.0.0.1:{$port}");
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
