<?php

declare(strict_types=1);

namespace Lockstep\Setup;

use Lockstep\Upgrade\UpgradeFailed;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A copy of the project's database for the working copy (MySQL/MariaDB: mysqldump into a new database; SQLite: the
 * file). The project's database is only read. Passwords go through the environment (MYSQL_PWD), never in a command
 * line another user could list.
 */
final class DatabaseCopy
{
    /** @param array<string, string> $env the project's database settings (DB_CONNECTION, DB_HOST…) */
    public function __construct(private readonly array $env)
    {
    }

    public function driver(): string
    {
        return $this->env['DB_CONNECTION'] ?? 'mysql';
    }

    /** @return string the copy's database: a new name for MySQL/MariaDB, a file path for SQLite */
    public function copyTo(string $targetPath, string $name): string
    {
        return match ($this->driver()) {
            'mysql', 'mariadb' => $this->mysql($name),
            'sqlite' => $this->sqlite($targetPath),
            default => throw new UpgradeFailed("Copying a {$this->driver()} database is not supported yet: make a copy by hand and pass --db-database."),
        };
    }

    private function mysql(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new UpgradeFailed("{$name} is not a database name init can create (letters, digits and _ only).");
        }
        $finder = new ExecutableFinder();
        $dump = $finder->find('mysqldump') ?? $finder->find('mariadb-dump') ?? throw new UpgradeFailed('mysqldump not found in PATH: it is needed to copy the database.');
        $client = $finder->find('mysql') ?? $finder->find('mariadb') ?? throw new UpgradeFailed('mysql not found in PATH: it is needed to copy the database.');
        $source = $this->env['DB_DATABASE'] ?? throw new UpgradeFailed('The project\'s .env has no DB_DATABASE.');
        if ($source === $name) {
            throw new UpgradeFailed('The copy\'s database must not be the project\'s own.');
        }
        $connection = ['--host=' . ($this->env['DB_HOST'] ?? '127.0.0.1'), '--port=' . ($this->env['DB_PORT'] ?? '3306'), '--user=' . ($this->env['DB_USERNAME'] ?? 'root')];
        $secret = ['MYSQL_PWD' => $this->env['DB_PASSWORD'] ?? ''];

        $exists = new Process([$client, ...$connection, '--batch', '--skip-column-names', '-e', "SHOW DATABASES LIKE '{$name}'"], null, $secret, null, 60);
        $exists->run();
        if (trim($exists->getOutput()) !== '') {
            throw new UpgradeFailed("The database {$name} already exists: choose another name with --db-database (init never overwrites a database).");
        }
        $create = new Process([$client, ...$connection, '-e', "CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"], null, $secret, null, 60);
        $create->run();
        if (!$create->isSuccessful()) {
            throw new UpgradeFailed("The database {$name} could not be created: " . trim($create->getErrorOutput()));
        }
        // mysqldump | mysql, through a temporary file (no shell): the dump never leaves this machine.
        $file = tempnam(sys_get_temp_dir(), 'lu-dump-');
        try {
            $export = new Process([$dump, ...$connection, '--single-transaction', '--routines', '--triggers', '--no-tablespaces', "--result-file={$file}", $source], null, $secret, null, 3600);
            \Lockstep\Console\Activity::run($export, "Exporting the database {$source}");
            if (!$export->isSuccessful()) {
                throw new UpgradeFailed("The project's database could not be read: " . trim($export->getErrorOutput()));
            }
            $import = new Process([$client, ...$connection, $name], null, $secret, fopen($file, 'r'), 3600);
            \Lockstep\Console\Activity::run($import, "Loading it into {$name}");
            if (!$import->isSuccessful()) {
                throw new UpgradeFailed("The copy could not be written to {$name}: " . trim($import->getErrorOutput()));
            }
        } finally {
            @unlink($file);
        }

        return $name;
    }

    private function sqlite(string $targetPath): string
    {
        $file = $this->env['DB_DATABASE'] ?? '';
        if ($file === '' || $file === ':memory:' || !is_file($file)) {
            throw new UpgradeFailed('The project\'s SQLite database file was not found: pass --db-database.');
        }
        $copy = "{$targetPath}/database/upgrade-copy.sqlite";
        @mkdir(dirname($copy), 0755, true);
        copy($file, $copy);

        return $copy;
    }
}
