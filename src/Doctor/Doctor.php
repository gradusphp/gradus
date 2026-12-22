<?php

declare(strict_types=1);

namespace Gradus\Doctor;

use Gradus\Agent\AgentAdapter;
use Gradus\Audit\UpgradePlanner;
use Gradus\Audit\UpgradeStep;
use Gradus\Baseline\Baseline;
use Gradus\Baseline\Coverage;
use Gradus\Baseline\TestUser;
use Gradus\Console\BaselineCommand;
use Gradus\Data\VersionCatalog;
use Gradus\Project\ProjectInspector;
use Gradus\Upgrade\AppServer;
use Gradus\Upgrade\PhpBinaries;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\TestSuite;
use Gradus\Upgrade\UpgradeFailed;

/**
 * Is this copy ready for an upgrade? Checks the things that, in practice, make a run fail late or reach real people:
 * git state, the lock, PHP binaries, the copy's .env (mail, database host, live service keys), the database itself,
 * the test suite and the baseline. Values from .env are never printed, only variable names.
 */
final class Doctor
{
    public const GIT = 'Working copy';
    public const COMPOSER = 'Dependencies';
    public const PHP = 'PHP';
    public const ENV = 'Environment (.env)';
    public const DATABASE = 'Database';
    public const TESTS = 'Tests';
    public const BASELINE = 'Baseline';
    public const AGENT = 'Agent';

    /** Hosts that point at this machine or a local container: a database there is presumably a copy. */
    private const LOCAL_HOSTS = '/^(localhost|127\.\d+\.\d+\.\d+|::1|0\.0\.0\.0|host\.docker\.internal|mysql|mariadb|db|database|pgsql|postgres|postgresql|sqlsrv)$|\.(test|local|localhost|invalid)$/i';

    /** Variables that look like credentials for an outside service (a copy with them set can charge, message or notify for real). */
    private const SERVICE_KEY = '/(SECRET|TOKEN|API_?KEY|ACCESS_KEY|WEBHOOK|_DSN$|_SID$)/i';
    private const NOT_A_SERVICE = '/^(APP_|DB_|REDIS_|MAIL_|SESSION_|CACHE_|QUEUE_|VITE_|MIX_|LOG_|BROADCAST_|FILESYSTEM_|GRADUS_|JWT_|PASSPORT_|SANCTUM_|HASH_|ENCRYPTION_)/';

    /** @var list<string> PHP versions of the plan not found on this machine, after check() (for php:install) */
    public array $missingPhp = [];

    /** @var array<string, list<string>> minor => extensions the app needs that this PHP lacks, after check() */
    public array $missingExtensions = [];

    /** @var list<string> extensions the app needs on every PHP of the plan, after check() (a PHP not installed yet needs them too) */
    public array $neededExtensions = [];

    /** Pending migrations found by the last check(). */
    public int $pendingMigrations = 0;

    /** The app's PHP binary used by the last check(), or null. */
    public ?string $appBinary = null;

    /** @param array<string, string> $phpBinaries explicit binaries, by minor version */
    public function __construct(
        private readonly VersionCatalog $catalog,
        private readonly Shell $shell = new Shell(),
        private readonly array $phpBinaries = [],
        private readonly ?\Gradus\Audit\SecureReleaseChecker $secureReleases = null,
    ) {
    }

    /**
     * What php:install should add, after check(): the extensions each installed PHP lacks, and for a PHP not installed
     * yet every extension the app needs (apt and dnf split them into packages; the planner skips those a platform
     * builds in).
     * @return array<string, list<string>>
     */
    public function extensionsToInstall(): array
    {
        $extensions = $this->missingExtensions;
        foreach ($this->missingPhp as $v) {
            $extensions[$v] = array_values(array_unique([...($extensions[$v] ?? []), ...$this->neededExtensions]));
        }

        return $extensions;
    }

    /** @return list<Check> */
    public function check(string $path, ?string $currentPhp = null, ?int $target = null, ?string $targetPhp = null, bool $runApp = true, ?AgentAdapter $agent = null, ?string $baselineDir = null): array
    {
        $this->missingPhp = [];
        $this->pendingMigrations = 0;
        $this->appBinary = null;
        $this->missingExtensions = [];
        $this->neededExtensions = [];
        $checks = [...$this->git($path)];
        $project = (new ProjectInspector())->inspect($path);
        $checks = [...$checks, ...$this->composer($path)];

        $planner = new UpgradePlanner($this->catalog);
        // The PHP given to init, recorded in the copy, before the lowest composer.json allows.
        $recorded = (string) (\Gradus\Setup\WorkingCopies::entry($path)['php'] ?? '');
        $currentPhp ??= preg_match('/^\d+\.\d+$/', $recorded) ? $recorded : $planner->assumedPhp($project->phpConstraint);
        $binary = null;
        $found = [];
        if ($currentPhp === null) {
            $checks[] = Check::fail(self::PHP, "Cannot tell which PHP the app runs on from '{$project->phpConstraint}'", 'Pass --php=8.x.');
        } else {
            $target ??= $this->catalog->latestLaravelMajor();
            $target = max($target, $project->laravelMajor);
            // The same plan upgrade will follow: majors without a secure release are crossed together, which changes
            // the PHP versions on the way (Laravel 8 to 12 at once needs 8.2, not the 8.0 and 8.1 of each major).
            $insecure = [];
            if ($this->secureReleases !== null && $target > $project->laravelMajor + 1) {
                try {
                    $insecure = $this->secureReleases->majorsWithoutSecureRelease(range($project->laravelMajor + 1, $target - 1));
                } catch (\Throwable) {
                    $insecure = [];
                }
            }
            $steps = $planner->plan($project->laravelMajor, $currentPhp, $target, $insecure, targetPhp: $targetPhp);
            [$phpChecks, $binary, $found] = $this->php($currentPhp, $steps);
            $checks = [...$checks, ...$phpChecks];
        }

        $env = self::readEnv("{$path}/.env");
        $checks = [...$checks, ...$this->extensions($path, $found, $env)];
        $checks = [...$checks, ...$this->environment($env)];
        $production = strtolower($env['APP_ENV'] ?? '') === 'production';

        if (!$runApp) {
            $checks[] = Check::warn(self::DATABASE, 'Not checked (--no-app)', 'The app was not booted, so the database connection and pending migrations are unknown.');
        } elseif ($production) {
            $checks[] = Check::warn(self::DATABASE, 'Not checked: APP_ENV is production', 'The app is never booted with a production environment.');
        } elseif ($binary !== null && $env !== null && is_file("{$path}/vendor/autoload.php")) {
            $this->appBinary = $binary;
            $checks = [...$checks, ...$this->database($path, $binary)];
        } else {
            $checks[] = Check::warn(self::DATABASE, 'Not checked', 'Needs .env, vendor/ and the app\'s PHP binary first.');
        }

        $checks = [...$checks, ...$this->tests($path)];
        $checks = [...$checks, ...$this->baseline($path, $baselineDir ?? "{$path}/.gradus/baseline")];
        if ($agent !== null) {
            $checks[] = $agent->isInstalled()
                ? Check::ok(self::AGENT, "{$agent->label()} " . ($agent->version() ?? '') . ' found')
                : Check::fail(self::AGENT, "{$agent->label()} is not installed", $agent->authHint());
        }

        return $checks;
    }

    /** @return list<Check> */
    private function git(string $path): array
    {
        $git = fn (array $args) => $this->shell->run(['git', ...$args], $path, 30);
        if (!$git(['rev-parse', '--is-inside-work-tree'])->ok()) {
            return [Check::fail(self::GIT, 'Not a git repository', 'Every upgrade step becomes a commit: run `git init` and commit the project first.')];
        }
        $checks = [];
        $dirty = trim($git(['status', '--porcelain', '--untracked-files=no'])->output);
        $checks[] = $dirty === ''
            ? Check::ok(self::GIT, 'No uncommitted changes')
            : Check::fail(self::GIT, 'Uncommitted changes', count(preg_split('/(?>\r\n|\n|\r)/', $dirty) ?: []) . ' file(s): commit or stash them; the upgrade starts from a clean tree.');

        // Names only: remote URLs can embed access tokens.
        $remotes = array_values(array_filter(preg_split('/(?>\r\n|\n|\r)/', trim($git(['remote'])->output)) ?: []));
        // A copy made by init keeps its remotes for fetching, with pushing disabled.
        $pushable = array_values(array_filter($remotes, static fn (string $r) => !str_contains($git(['remote', 'get-url', '--push', $r])->output, 'DISABLED-by-')));
        $checks[] = $remotes === []
            ? Check::ok(self::GIT, 'No git remote (a sandbox copy)')
            : ($pushable === []
                ? Check::ok(self::GIT, 'Pushing to ' . implode(', ', $remotes) . ' is disabled (a copy made by init)')
                : Check::warn(self::GIT, 'Has remote ' . implode(', ', $pushable), 'Gradus never pushes, but work on a copy, not on the working copy you develop in: a stopped upgrade leaves its branch checked out. gradus init makes such a copy.'));

        $behind = $git(['rev-list', '--count', 'HEAD..@{upstream}']);
        if ($behind->ok() && (int) trim($behind->output) > 0) {
            $checks[] = Check::warn(self::GIT, trim($behind->output) . ' commit(s) behind its upstream', 'As of the last fetch. Upgrading an old copy wastes the work: pull first.');
        }

        return $checks;
    }

    /** @return list<Check> */
    private function composer(string $path): array
    {
        $checks = [];
        if (!is_file("{$path}/composer.lock")) {
            $checks[] = Check::fail(self::COMPOSER, 'No composer.lock', 'Run `composer install` on the current version: the lock is the reproducible starting point.');
        } else {
            $tracked = $this->shell->run(['git', 'ls-files', '--error-unmatch', 'composer.lock'], $path, 30)->ok();
            $checks[] = $tracked
                ? Check::ok(self::COMPOSER, 'composer.lock is committed')
                : Check::warn(self::COMPOSER, 'composer.lock is not committed', 'Every clone resolves different versions than the ones you run. The upgrade commits it first.');
        }
        $checks[] = is_file("{$path}/vendor/autoload.php")
            ? Check::ok(self::COMPOSER, 'vendor/ is installed')
            : Check::fail(self::COMPOSER, 'vendor/ is missing', 'Run `composer install` with the PHP the app runs on today.');

        // Gradus runs its own Composer, at the version it was tested with: checked (and downloaded) here, so a
        // network without access to getcomposer.org shows up now, not in the middle of a step.
        try {
            $composer = \Gradus\Upgrade\ComposerBinary::resolve();
            $pinned = (new \Gradus\Upgrade\ComposerBinary())->version();
            if (\Gradus\Upgrade\ComposerBinary::isOwn($composer)) {
                $checks[] = Check::ok(self::COMPOSER, "Composer {$pinned}, Gradus's own (the version it was tested with)");
            } else {
                $version = $this->shell->run([PHP_BINARY, $composer, '--version', '--no-ansi'], $path, 30);
                $found = preg_match('/Composer (?:version )?(\d+\.\d+\.\d+)/', $version->output, $m) ? $m[1] : 'of unknown version';
                $checks[] = $found === $pinned
                    ? Check::ok(self::COMPOSER, "Composer {$found} ({$composer})")
                    : Check::warn(self::COMPOSER, "Composer {$found} instead of {$pinned} ({$composer})", "Gradus was tested with Composer {$pinned}: another version can resolve dependencies differently. Unset GRADUS_COMPOSER to use Gradus's own.");
            }
        } catch (\Gradus\Upgrade\UpgradeFailed $e) {
            $checks[] = Check::fail(self::COMPOSER, 'Composer could not be prepared', $e->getMessage());
        }

        return $checks;
    }

    /**
     * @param list<UpgradeStep> $steps
     * @return array{list<Check>, ?string, array<string, string>} checks, the binary for the current PHP, every binary found by minor
     */
    private function php(string $currentPhp, array $steps): array
    {
        $binaries = new PhpBinaries($this->shell, $this->phpBinaries);
        $versions = [$currentPhp];
        foreach ($steps as $step) {
            if ($step->kind === UpgradeStep::PHP) {
                $versions[] = $step->to;
            }
        }
        $checks = [];
        $current = null;
        $missing = [];
        $found = [];
        foreach (array_unique($versions) as $minor) {
            try {
                $binary = $binaries->for($minor);
                $found[$minor] = $binary;
                $checks[] = Check::ok(self::PHP, "PHP {$minor}: {$binary}");
                $current ??= $minor === $currentPhp ? $binary : null;
            } catch (UpgradeFailed) {
                $missing[] = $minor;
                $checks[] = Check::fail(self::PHP, "PHP {$minor} not found", $minor === $currentPhp
                    ? 'The app runs on it today: tests and the baseline run with it first.'
                    : 'The plan moves the app to it.');
            }
        }
        $this->missingPhp = $missing;
        if ($missing !== []) {
            $checks[] = Check::fail(self::PHP, 'Install the missing PHP versions', 'Run `gradus php:install ' . implode(' ', $missing) . '` (it shows the commands for this system and asks first), or pass --php-binary=' . $missing[0] . '=/path/to/php.');
        }

        return [$checks, $current, $found];
    }

    /**
     * The PHP extensions the app needs, on every PHP the plan uses: those its packages require (ext-* in the lock and
     * composer.json), the database driver, and phpredis when Redis serves the cache, sessions or queues. A step on a
     * PHP without one fails to boot the app, half way through the upgrade.
     *
     * @param array<string, string> $binaries minor => binary
     * @param array<string, string>|null $env
     * @return list<Check>
     */
    private function extensions(string $path, array $binaries, ?array $env): array
    {
        $needed = [];
        $composer = json_decode((string) @file_get_contents("{$path}/composer.json"), true) ?: [];
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        foreach ([$composer, ...($lock['packages'] ?? [])] as $package) {
            foreach (array_keys($package['require'] ?? []) as $name) {
                if (str_starts_with((string) $name, 'ext-')) {
                    $needed[(string) preg_replace('/^zend-opcache$/', 'opcache', strtolower(substr((string) $name, 4)))] = $package['name'] ?? 'composer.json';
                }
            }
        }
        $driver = $env['DB_CONNECTION'] ?? null;
        if (in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'], true)) {
            $needed['pdo_' . ($driver === 'mariadb' ? 'mysql' : $driver)] = "DB_CONNECTION={$driver}";
        }
        $redisUsed = false;
        foreach (['CACHE_DRIVER', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION'] as $var) {
            $redisUsed = $redisUsed || strtolower($env[$var] ?? '') === 'redis';
        }
        if ($redisUsed && strtolower($env['REDIS_CLIENT'] ?? 'phpredis') === 'phpredis') {
            $needed['redis'] = 'Redis with REDIS_CLIENT=phpredis';
        }
        $this->neededExtensions = array_keys($needed);
        if ($needed === [] || $binaries === []) {
            return [];
        }
        $checks = [];
        foreach ($binaries as $minor => $binary) {
            $loaded = array_map('strtolower', array_filter(array_map('trim', explode("\n", $this->shell->run([$binary, '-m'], $path, 30)->output)), static fn ($l) => $l !== '' && $l[0] !== '['));
            $loaded = [...$loaded, ...(in_array('zend opcache', $loaded, true) ? ['opcache'] : [])];
            $missing = array_diff_key($needed, array_flip($loaded));
            if ($missing !== []) {
                $this->missingExtensions[$minor] = array_keys($missing);
            }
            $checks[] = $missing === []
                ? Check::ok(self::PHP, "PHP {$minor} has the extensions the app needs (" . count($needed) . ')')
                : Check::fail(self::PHP, "PHP {$minor} lacks " . implode(', ', array_keys($missing)),
                    'Needed by ' . implode('; ', array_map(static fn ($e, $by) => "{$e}: {$by}", array_keys($missing), $missing))
                    . '. Without them the steps on this PHP cannot boot the app. `gradus php:install --for=<copy>` installs them (it shows the commands and asks first).');
        }

        return $checks;
    }

    /**
     * @param array<string, string>|null $env
     * @return list<Check>
     */
    private function environment(?array $env): array
    {
        if ($env === null) {
            return [Check::fail(self::ENV, 'No .env', 'Create one for the copy (never copy production\'s): its own database, mail sent nowhere.')];
        }
        $checks = [];
        $appEnv = $env['APP_ENV'] ?? '';
        $checks[] = strtolower($appEnv) === 'production'
            ? Check::fail(self::ENV, 'APP_ENV is production', 'Never upgrade or crawl a production environment: use a copy with APP_ENV=local.')
            : Check::ok(self::ENV, 'APP_ENV is ' . ($appEnv !== '' ? $appEnv : '(not set)'));

        $mailer = strtolower($env['MAIL_MAILER'] ?? $env['MAIL_DRIVER'] ?? '');
        $mailHost = strtolower($env['MAIL_HOST'] ?? '');
        $safeHost = $mailHost === '' || preg_match(self::LOCAL_HOSTS, $mailHost) || preg_match('/mailpit|mailhog|mailtrap|sandbox/', $mailHost);
        if (in_array($mailer, ['log', 'array'], true) && $safeHost) {
            $checks[] = Check::ok(self::ENV, "Mail goes nowhere (MAIL_MAILER={$mailer})");
        } elseif (in_array($mailer, ['log', 'array'], true)) {
            $checks[] = Check::warn(self::ENV, "MAIL_MAILER={$mailer}, but MAIL_HOST is a real server", 'Apps that use PHPMailer or SMTP directly ignore MAIL_MAILER: set MAIL_HOST=sandbox.invalid too.');
        } elseif ($safeHost && $mailHost !== '') {
            $checks[] = Check::ok(self::ENV, 'Mail goes to a local catcher (' . $mailHost . ')');
        } else {
            $checks[] = Check::warn(self::ENV, 'Mail can reach real people (MAIL_MAILER=' . ($mailer !== '' ? $mailer : 'not set') . ')',
                'Recording the baseline visits every safe page, and old apps send mail from GET routes: set MAIL_MAILER=log and MAIL_HOST=sandbox.invalid.');
        }

        $connection = strtolower($env['DB_CONNECTION'] ?? '');
        $dbHost = $env['DB_HOST'] ?? '';
        if ($connection === 'sqlite') {
            $checks[] = Check::ok(self::ENV, 'Database is SQLite (a file of this copy)');
        } elseif ($dbHost !== '' && !preg_match(self::LOCAL_HOSTS, $dbHost)) {
            $checks[] = Check::warn(self::ENV, 'DB_HOST is not local', 'Make sure it is a copy of the data: tests and the test user write to it.');
        } else {
            $checks[] = Check::ok(self::ENV, 'Database on this machine' . (($env['DB_DATABASE'] ?? '') !== '' ? ' (' . $env['DB_DATABASE'] . ')' : ''));
        }

        $live = [];
        foreach ($env as $name => $value) {
            if ($value !== '' && preg_match(self::SERVICE_KEY, $name) && !preg_match(self::NOT_A_SERVICE, $name) && !\Gradus\Setup\CopyEnvironment::isSetting($name, $value)) {
                $live[] = $name;
            }
        }
        $checks[] = $live === []
            ? Check::ok(self::ENV, 'No outside service keys set')
            : Check::warn(self::ENV, 'Keys set that may belong to outside services: ' . implode(', ', array_slice($live, 0, 8)) . (count($live) > 8 ? '…' : ''),
                'For any that calls a service (payments, SMS, push, webhooks, error tracking), blank it or use the service\'s test key: a copy with live keys can charge, message or notify for real while pages are crawled.');

        return $checks;
    }

    /** @return list<Check> */
    private function database(string $path, string $php): array
    {
        $status = $this->shell->run([$php, 'artisan', 'migrate:status', '--no-interaction', '--no-ansi'], $path, 120);
        $output = $status->output;
        if (!$status->ok()) {
            if (stripos($output, 'migration table not found') !== false || stripos($output, 'Migration table not found') !== false) {
                return [Check::warn(self::DATABASE, 'The database has no migrations table', 'Is it the app\'s database? Run `php artisan migrate` on the copy if it is a new, empty one.')];
            }
            $reason = '';
            foreach (preg_split('/(?>\r\n|\n|\r)/', $output) ?: [] as $line) {
                if (preg_match('/SQLSTATE|could not|refused|denied|unknown database|no such file/i', $line)) {
                    $reason = trim(preg_replace('/\(Connection:.*$/', '', $line) ?? $line);
                    break;
                }
            }

            return [Check::fail(self::DATABASE, 'The app cannot use its database', mb_strimwidth($reason !== '' ? $reason : trim(substr($output, 0, 300)), 0, 240, '…'))];
        }
        $pending = \Gradus\Setup\Migrations::count($output, 'Pending', 'No');
        $ran = \Gradus\Setup\Migrations::count($output, 'Ran', 'Yes');
        $this->pendingMigrations = $pending;
        $checks = [Check::ok(self::DATABASE, "The app reaches its database ({$ran} migration(s) ran)")];
        if ($pending > 0) {
            $checks[] = Check::warn(self::DATABASE, "{$pending} pending migration(s)", 'Pages that need the new tables fail in the baseline. Run `php artisan migrate` on the copy (doctor offers it); upgrade records the baseline again before any change.');
        }

        return $checks;
    }

    /** @return list<Check> */
    private function tests(string $path): array
    {
        $suite = new TestSuite($path, $this->shell);
        if (!$suite->exists()) {
            return [Check::warn(self::TESTS, 'No test suite', 'The baseline is the only safety net: record it with every page that matters (--param for routes with parameters).')];
        }
        $checks = [Check::ok(self::TESTS, 'PHPUnit is installed')];
        if (($reason = $suite->unsafeReason(false)) !== null) {
            $checks[] = Check::warn(self::TESTS, 'Tests wipe the database in .env', $reason);
        }

        return $checks;
    }

    /** @return list<Check> */
    private function baseline(string $path, string $dir): array
    {
        if (!is_file("{$dir}/baseline.json")) {
            return [Check::warn(self::BASELINE, 'No baseline recorded', 'Serve the copy, then: gradus baseline:record . --url=http://127.0.0.1:8765 --login-url=/login --create-test-user')];
        }
        $baseline = Baseline::load($dir);
        $ok = count(array_filter($baseline->snapshots, static fn ($s) => !$s->failed() && $s->status < 400));
        $checks = [Check::ok(self::BASELINE, sprintf('Recorded %s: %d response(s), %d answering 2xx/3xx%s', substr($baseline->createdAt, 0, 10), count($baseline->snapshots), $ok,
            $baseline->laravelVersion !== null ? ", Laravel {$baseline->laravelVersion}" : ''))];
        $coverage = Coverage::of($baseline);
        if ($coverage->isWeak()) {
            $checks[] = Check::warn(self::BASELINE, ucfirst($coverage->describe()) . ': the baseline proves little', $coverage->advice() . ' Then record it again with baseline:record.');
        }
        $port = (int) (parse_url($baseline->baseUrl, PHP_URL_PORT) ?: 0);
        if ($port > 0 && !AppServer::isFree($port)) {
            $checks[] = Check::warn(self::BASELINE, "Port {$port}, where the baseline was recorded, is in use", 'Stop the server running there (a leftover `artisan serve`?): Gradus serves the app on that port, so that pages printing APP_URL match the baseline.');
        }
        if ($baseline->login !== null) {
            if (TestUser::load($path) !== null) {
                $checks[] = Check::ok(self::BASELINE, 'Signs in as Gradus\'s test user, which exists');
            } elseif ($baseline->login->username === TestUser::EMAIL) {
                $checks[] = Check::ok(self::BASELINE, 'Signs in as Gradus\'s test user: upgrade creates it again (it was removed after the last run)');
            } elseif ((string) getenv(BaselineCommand::PASSWORD_ENV) === '') {
                $checks[] = Check::warn(self::BASELINE, "Signs in as {$baseline->login->username}", 'Set $' . BaselineCommand::PASSWORD_ENV . ' before upgrading.');
            }
        }

        return $checks;
    }

    /** KEY=value lines of a .env file, without running anything. Null when there is no file. @return array<string, string>|null */
    public static function readEnv(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $env = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                $value = trim($m[2]);
                if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $value, $q) || preg_match("/^'([^']*)'/", $value, $q)) {
                    $value = $q[1];
                } else {
                    $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
                }
                $env[$m[1]] = $value;
            }
        }

        return $env;
    }
}
