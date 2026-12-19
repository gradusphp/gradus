<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/**
 * The app's own PHPUnit suite, compared by test name: only new failures, and tests that stopped
 * running, are blamed on the upgrade (PHPUnit 12 silently drops tests whose metadata is in doc comments).
 */
final class TestSuite
{
    private const RESETTING_TRAITS = ['RefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation'];

    public function __construct(private readonly string $path, private readonly Shell $shell)
    {
    }

    public function exists(): bool
    {
        return is_file("{$this->path}/vendor/bin/phpunit") && (is_file("{$this->path}/phpunit.xml") || is_file("{$this->path}/phpunit.xml.dist")) && $this->folders() !== [];
    }

    /** @return list<string> tests/ and the folders phpunit.xml names, those that exist: a CMS may keep its tests in its modules, or ship none */
    private function folders(): array
    {
        $config = (string) @file_get_contents(is_file("{$this->path}/phpunit.xml") ? "{$this->path}/phpunit.xml" : "{$this->path}/phpunit.xml.dist");
        $suites = preg_match('/<testsuites>.*?<\/testsuites>/s', (string) preg_replace('/<!--.*?-->/s', '', $config), $m) ? $m[0] : '';
        preg_match_all('/<directory[^>]*>\s*([^<]+?)\s*<\/directory>/', $suites, $named);
        $folders = [];
        foreach (['tests', ...$named[1]] as $folder) {
            foreach (glob("{$this->path}/" . preg_replace('/^\.\//', '', $folder), GLOB_ONLYDIR) ?: [] as $found) {
                $folders[(string) realpath($found)] = $found;
            }
        }

        return array_values($folders);
    }

    /**
     * Tests that wipe the database must run on a throwaway one: an in-memory SQLite database
     * configured in phpunit.xml, or a database the user vouches for.
     *
     * @return string|null why the suite must not run, or null when it may
     */
    public function unsafeReason(bool $databaseIsDisposable): ?string
    {
        $resetting = [];
        $files = new \AppendIterator();
        foreach ($this->folders() as $folder) {
            $files->append(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)));
        }
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            foreach (self::RESETTING_TRAITS as $trait) {
                if (preg_match('/\buse\s+' . $trait . '\s*[;,]/', $code)) {
                    $resetting[$trait] = true;
                }
            }
        }
        if ($resetting === [] || $databaseIsDisposable) {
            return null;
        }

        $config = (string) @file_get_contents(is_file("{$this->path}/phpunit.xml") ? "{$this->path}/phpunit.xml" : "{$this->path}/phpunit.xml.dist");
        $config = preg_replace('/<!--.*?-->/s', '', $config) ?? $config;
        if (preg_match('/name="DB_DATABASE"\s+value=":memory:"/', $config)) {
            return null;
        }

        return 'The tests use ' . implode(', ', array_keys($resetting)) . ', which wipes the database, and phpunit.xml does not point them to an in-memory one: '
            . 'they would run against the database in .env. Configure a test database, or pass --test-db-is-disposable if that database is a copy you can lose.';
    }

    /**
     * Only the given tests ("Class::method", data sets included): a quick look after a fix, before the whole suite.
     *
     * @param list<string> $names
     */
    public function runOnly(string $php, array $names): TestRun
    {
        $methods = array_values(array_unique(array_map(static fn (string $n) => (string) preg_replace('/ with data set .*$/', '', $n), $names)));
        $filter = '/^(' . implode('|', array_map(static fn (string $m) => preg_quote($m, '/'), $methods)) . ')( with data set .*)?$/';

        return $this->run($php, ['--filter', $filter]);
    }

    /** @param list<string> $extra */
    public function run(string $php, array $extra = []): TestRun
    {
        $junit = tempnam(sys_get_temp_dir(), 'lu-junit-') . '.xml';
        $result = $this->shell->run([$php, 'vendor/bin/phpunit', '--log-junit', $junit, '--do-not-cache-result', ...$extra], $this->path, 3600);
        try {
            if (!is_file($junit) || filesize($junit) === 0) {
                throw new UpgradeFailed("The test suite did not run:\n" . $result->tail());
            }

            return TestRun::fromJunit((string) file_get_contents($junit));
        } finally {
            @unlink($junit);
        }
    }
}
