<?php

declare(strict_types=1);

namespace Gradus\Baseline;

/**
 * Gradus's own test user: a standard, recognizable identity with a random password, created on a working copy
 * so that every page behind login can be recorded and compared, and removed when the upgrade is complete.
 *
 * Stored in <path>/.gradus/test-user.json (mode 0600, never committed). The password is random on purpose:
 * a fixed password published with an open-source tool would be an open admin login wherever a test user survived.
 */
final class TestUser
{
    public const EMAIL = 'gradus@sandbox.invalid';
    public const USERNAME = 'gradus';
    /** Its name at the domain an app lets into its panel. */
    private const AT_THE_APPS_DOMAIN = 'gradus-test-user@';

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
        return rtrim($projectPath, '/') . '/.gradus/test-user.json';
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
                'note' => 'Created by Gradus on this working copy. Removed when the upgrade completes, or with: gradus test-user:remove',
            ], JSON_PRETTY_PRINT) . "\n");
            chmod($file, 0600);
            self::rememberEmail($projectPath, $this->email);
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
     * .gradus/ holds the test user's password and the baseline: never committed. Added to the repository's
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
        // Gradus's folder, and the reference files it writes for the coding agent.
        foreach (['.gradus', '.gradus-brief'] as $dir) {
            if (!preg_match('#^/?' . preg_quote($dir, '#') . '/?$#m', $current)) {
                @mkdir("{$git}/info", 0755, true);
                $current = rtrim($current, "\n") . ($current === '' ? '' : "\n") . "/{$dir}/\n";
                file_put_contents($exclude, $current);
            }
        }
    }

    public static function lastIdFile(string $projectPath): string
    {
        return rtrim($projectPath, '/') . '/.gradus/last-test-user-id';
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

    /** The id of the existing user the baseline signs in as (--sign-in-as), kept for the next test user; null: a user of Gradus's own. */
    public static function signsInAs(string $projectPath): ?string
    {
        $id = trim((string) @file_get_contents(rtrim($projectPath, '/') . '/.gradus/sign-in-as'));

        return $id !== '' ? $id : null;
    }

    public static function signInAs(string $projectPath, ?string $id): void
    {
        $file = rtrim($projectPath, '/') . '/.gradus/sign-in-as';
        $id === null ? @unlink($file) : file_put_contents($file, $id . "\n");
    }

    /** The login page the test user was made for: with several kinds of users, removing it must look in the same table. */
    public static function loginPath(string $projectPath): ?string
    {
        $path = trim((string) @file_get_contents(rtrim($projectPath, '/') . '/.gradus/login-path'));

        return $path !== '' ? $path : null;
    }

    public static function rememberLoginPath(string $projectPath, ?string $loginPath): void
    {
        if ($loginPath !== null) {
            self::keepOutOfGit($projectPath);
            @mkdir(rtrim($projectPath, '/') . '/.gradus', 0700, true);
            file_put_contents(rtrim($projectPath, '/') . '/.gradus/login-path', $loginPath . "\n");
        }
    }

    /**
     * The test user's email in this app. Filament's own guide lets into the panel who has an email of the company
     * (str_ends_with($this->email, '@example.com')), and many apps kept it: any other gets a 403 on every page. There
     * the test user has one too. It exists in the copy's database only, and the copy sends no mail.
     */
    public static function emailFor(string $projectPath): string
    {
        $path = rtrim($projectPath, '/');
        $known = self::load($path)->email ?? trim((string) @file_get_contents("{$path}/.gradus/test-user-email"));
        if ($known !== '') {
            return $known;
        }
        foreach (is_dir("{$path}/app") ? \Gradus\Project\AppFolders::files("{$path}/app") : [] as $file) {
            if ($file->getExtension() !== 'php' || !str_contains($code = (string) file_get_contents($file->getPathname()), 'function canAccess')) {
                continue;
            }
            if (preg_match('/function\s+canAccess(?:Filament|Panel)\s*\([^{]*\{(?:(?!\bfunction\b).)*?(?:str_ends_with|Str::endsWith)\(\s*\$this->email\s*,\s*[\'"]@([a-z0-9][a-z0-9.-]*)[\'"]\s*\)/is', $code, $m)) {
                return self::AT_THE_APPS_DOMAIN . strtolower($m[1]);
            }
        }

        return self::EMAIL;
    }

    /** Kept once a user has it: the app's code changes with the upgrade, the user to find again does not. */
    public static function rememberEmail(string $projectPath, string $email): void
    {
        file_put_contents(rtrim($projectPath, '/') . '/.gradus/test-user-email', $email . "\n");
    }

    /** True for the email of a test user of Gradus's, in any app. */
    public static function isOurs(?string $email): bool
    {
        return $email !== null && ($email === self::EMAIL || str_starts_with($email, self::AT_THE_APPS_DOMAIN));
    }

    public static function forget(string $projectPath): void
    {
        @unlink(self::file($projectPath));
    }
}
