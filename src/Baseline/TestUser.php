<?php

declare(strict_types=1);

namespace LaravelUpgrader\Baseline;

/**
 * The tool's own test user: a standard, recognizable identity with a random password, created on a working copy
 * so that every page behind login can be recorded and compared, and removed when the upgrade is complete.
 *
 * Stored in <path>/.laravel-upgrader/test-user.json (mode 0600, never committed). The password is random on purpose:
 * a fixed password published with an open-source tool would be an open admin login wherever a test user survived.
 */
final class TestUser
{
    public const EMAIL = 'laravel-upgrader@sandbox.invalid';
    public const USERNAME = 'laravel-upgrader';

    public function __construct(
        public readonly string $email,
        public readonly string $username,
        #[\SensitiveParameter] public readonly string $password,
        public readonly string $id,
        public readonly string $templateId,
        public readonly string $createdAt,
    ) {
    }

    public static function file(string $projectPath): string
    {
        return rtrim($projectPath, '/') . '/.laravel-upgrader/test-user.json';
    }

    public static function load(string $projectPath): ?self
    {
        $data = json_decode((string) @file_get_contents(self::file($projectPath)), true);
        if (!is_array($data) || !isset($data['email'], $data['password'])) {
            return null;
        }

        return new self($data['email'], $data['username'], $data['password'], (string) $data['id'], (string) $data['template_id'], $data['created_at']);
    }

    public function save(string $projectPath): void
    {
        self::keepOutOfGit($projectPath);
        $file = self::file($projectPath);
        @mkdir(dirname($file), 0700, true);
        $old = umask(0077);
        try {
            file_put_contents($file, json_encode([
                'email' => $this->email,
                'username' => $this->username,
                'password' => $this->password,
                'id' => $this->id,
                'template_id' => $this->templateId,
                'created_at' => $this->createdAt,
                'note' => 'Created by laravel-upgrader on this working copy. Removed when the upgrade completes, or with: laravel-upgrader test-user:remove',
            ], JSON_PRETTY_PRINT) . "\n");
            chmod($file, 0600);
            // The id the baseline was recorded with, kept after the user is removed so that a new test user can
            // take the same id (see test-user-helper.php). Only baseline:record replaces it (rememberIdForBaseline).
            if (self::lastId($projectPath) === null) {
                file_put_contents(self::lastIdFile($projectPath), $this->id . "\n");
            }
        } finally {
            umask($old);
        }
    }

    /**
     * .laravel-upgrader/ holds the test user's password and the baseline: never committed. Added to the repository's
     * local exclude file (.git/info/exclude), which is itself never committed, so .gitignore stays untouched.
     */
    public static function keepOutOfGit(string $projectPath): void
    {
        $git = rtrim($projectPath, '/') . '/.git';
        if (!is_dir($git)) {
            return;
        }
        $exclude = "{$git}/info/exclude";
        $current = (string) @file_get_contents($exclude);
        // The tool's folder, and the reference files it writes for the coding agent.
        foreach (['.laravel-upgrader', '.laravel-upgrader-brief'] as $dir) {
            if (!preg_match('#^/?' . preg_quote($dir, '#') . '/?$#m', $current)) {
                @mkdir("{$git}/info", 0755, true);
                $current = rtrim($current, "\n") . ($current === '' ? '' : "\n") . "/{$dir}/\n";
                file_put_contents($exclude, $current);
            }
        }
    }

    public static function lastIdFile(string $projectPath): string
    {
        return rtrim($projectPath, '/') . '/.laravel-upgrader/last-test-user-id';
    }

    /** A new baseline was recorded with this user: later test users should take its id. */
    public function rememberIdForBaseline(string $projectPath): void
    {
        file_put_contents(self::lastIdFile($projectPath), $this->id . "\n");
    }

    public static function lastId(string $projectPath): ?string
    {
        $id = trim((string) @file_get_contents(self::lastIdFile($projectPath)));

        return $id !== '' ? $id : null;
    }

    public static function forget(string $projectPath): void
    {
        @unlink(self::file($projectPath));
    }
}
