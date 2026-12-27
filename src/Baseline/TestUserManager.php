<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates and removes Gradus's test user through the app itself (see test-user-helper.php): the user is a copy of
 * an existing, privileged and active user, so it inherits whatever columns, flags and roles the app relies on,
 * with its own identity, a random password and no personal data. Candidates are tried until signing in works.
 */
final class TestUserManager
{
    /** After create() or borrow(): the login form did not work, the app signed the user in itself. */
    public bool $direct = false;

    /** @param string|null $loginPath the login page, which can say which kind of user signs in there ("/admin/login") */
    public function __construct(private readonly string $projectPath, private readonly string $phpBinary, private readonly ?string $loginPath = null)
    {
    }

    /**
     * @param string|null $template id of the user to copy; default: the most privileged active users, in order
     * @param callable(TestUser): bool $canSignIn checks the login on the running app
     * @param (callable(TestUser): bool)|null $canSignInDirectly the same through the app itself, when no user passes the form
     */
    public function create(?string $template, callable $canSignIn, ?callable $progress = null, ?callable $canSignInDirectly = null): TestUser
    {
        $this->giveBack();
        TestUser::rememberLoginPath($this->projectPath, $this->loginPath);
        if ($template === null && ($as = TestUser::signsInAs($this->projectPath)) !== null) {
            return $this->borrow($as, $canSignIn, $progress, $canSignInDirectly);
        }
        $found = $template !== null ? ['candidates' => [$template]] : $this->call(['action' => 'candidates']);
        if (isset($found['no_table'])) {
            throw new NoUsersTable("The app has no table of users ({$found['no_table']}): only the pages open without signing in are recorded.");
        }
        $candidates = $found['candidates'] ?? [];
        if ($candidates === []) {
            throw new LoginFailed('No active user to copy as a test user: create one by hand and pass --login-user, or record only the pages open to everybody with --no-login.');
        }

        $tried = [];
        $candidatesAndWays = array_map(static fn ($c) => [$c, $canSignIn, false], $candidates);
        if ($canSignInDirectly !== null) {
            $candidatesAndWays = [...$candidatesAndWays, ...array_map(static fn ($c) => [$c, $canSignInDirectly, true], $candidates)];
        }
        foreach ($candidatesAndWays as [$candidate, $check, $direct]) {
            $password = bin2hex(random_bytes(16));
            $preferId = TestUser::lastId($this->projectPath);
            $result = $this->call(['action' => 'create', 'template' => $candidate, 'password' => $password, 'prefer_id' => $preferId]);
            $user = new TestUser(TestUser::emailFor($this->projectPath), TestUser::USERNAME, $password, (string) $result['id'], (string) $candidate, date(DATE_ATOM));
            $user->save($this->projectPath);
            if ($progress !== null && $preferId !== null && $preferId !== $user->id) {
                $progress("User #{$preferId}, the id the baseline was recorded with, is taken: the test user is #{$user->id}, so pages listing users will differ from the baseline");
            }
            if ($progress !== null) {
                $progress("Test user created as a copy of user #{$candidate}" . (($result['copied'] ?? []) !== [] ? ' (with its ' . implode(', ', array_keys($result['copied'])) . ')' : ''));
            }
            try {
                if ($check($user)) {
                    $this->direct = $direct;
                    if ($direct && $progress !== null) {
                        $progress('The login form does not let a program in (' . ($tried[0] ?? '') . '): the app signs the test user in itself, on this copy only');
                    }

                    return $user;
                }
            } catch (LoginFailed $e) {
                $tried[] = "#{$candidate}: " . $e->getMessage();
            }
            $this->remove();
        }

        throw new LoginFailed("No copied user could sign in:\n- " . implode("\n- ", $tried) . "\nPick the user to copy with --test-user-like=<id>.");
    }

    /**
     * Signs in as a user who exists on the copy, whose records only they can see: the user gets Gradus's email and a
     * random password, and what it had is kept in .gradus/borrowed-user.json (written first) until it is given back.
     *
     * @param string $as the user's id, email or username
     * @param callable(TestUser): bool $canSignIn
     */
    public function borrow(string $as, callable $canSignIn, ?callable $progress = null, ?callable $canSignInDirectly = null): TestUser
    {
        $this->giveBack();
        TestUser::rememberLoginPath($this->projectPath, $this->loginPath);
        $this->call(['action' => 'remove']);
        $found = $this->call(['action' => 'borrow-look', 'as' => $as]);
        $id = (string) $found['id'];
        $password = bin2hex(random_bytes(16));
        TestUser::keepOutOfGit($this->projectPath);
        @mkdir("{$this->projectPath}/.gradus", 0700, true);
        $old = umask(0077);
        $written = file_put_contents($this->borrowedFile(), json_encode(['id' => $id, 'original' => $found['original']], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        umask($old);
        if ($written === false) {
            throw new LoginFailed("Could not write {$this->borrowedFile()}: user #{$id} was not touched.");
        }
        $this->call(['action' => 'borrow', 'as' => $id, 'password' => $password]);
        $user = new TestUser(TestUser::emailFor($this->projectPath), (string) ($found['username'] ?? '') ?: TestUser::USERNAME, $password, $id, $id, date(DATE_ATOM));
        $user->save($this->projectPath);
        TestUser::signInAs($this->projectPath, $id);
        if ($progress !== null) {
            $progress("Signing in as user #{$id}, on this copy only: its email and password are given back at the end");
        }
        try {
            if ($canSignIn($user)) {
                return $user;
            }
        } catch (LoginFailed $e) {
            try {
                if ($canSignInDirectly !== null && $canSignInDirectly($user)) {
                    $this->direct = true;
                    if ($progress !== null) {
                        $progress('The login form does not let a program in (' . $e->getMessage() . '): the app signs the user in itself, on this copy only');
                    }

                    return $user;
                }
            } catch (LoginFailed) {
                // Why the form failed is what helps.
            }
            $this->remove();
            TestUser::signInAs($this->projectPath, null);
            throw new LoginFailed("User #{$id} could not sign in: " . $e->getMessage());
        }
        $this->remove();

        throw new LoginFailed("User #{$id} could not sign in.");
    }

    private function borrowedFile(): string
    {
        return rtrim($this->projectPath, '/') . '/.gradus/borrowed-user.json';
    }

    /** @return string|null the id of the user given back its own email and password, null when none was borrowed */
    private function giveBack(): ?string
    {
        if (!is_file($this->borrowedFile())) {
            return null;
        }
        $borrowed = json_decode((string) file_get_contents($this->borrowedFile()), true);
        if (!is_array($borrowed) || !isset($borrowed['id'], $borrowed['original'])) {
            // Never fall through to deleting: the row behind Gradus's email is a real user's.
            throw new LoginFailed("{$this->borrowedFile()} cannot be read: the user Gradus signed in as cannot be given back its email and password.");
        }
        $this->call(['action' => 'give-back', 'as' => (string) $borrowed['id'], 'original' => $borrowed['original']]);
        unlink($this->borrowedFile());
        TestUser::forget($this->projectPath);

        return (string) $borrowed['id'];
    }

    /** @return array<string, int> rows deleted per table */
    public function remove(): array
    {
        if (($id = $this->giveBack()) !== null) {
            return ["user #{$id} has its own email and password again" => 1];
        }
        $result = $this->call(['action' => 'remove']);
        TestUser::forget($this->projectPath);

        return $result['deleted'] ?? [];
    }

    /** @return array<string, mixed> */
    private function call(array $input): array
    {
        $input += ['email' => TestUser::emailFor($this->projectPath), 'username' => TestUser::USERNAME, 'login' => $this->loginPath ?? TestUser::loginPath($this->projectPath)];
        $old = umask(0077);
        $file = tempnam(sys_get_temp_dir(), 'lu-user-');
        umask($old);
        file_put_contents($file, json_encode($input));
        // The app's own PHP runs the helper: inside the .phar it is not a file that PHP can run, so copy it out first.
        $helper = __DIR__ . '/test-user-helper.php';
        if (str_starts_with($helper, 'phar://')) {
            $copy = tempnam(sys_get_temp_dir(), 'lu-helper-') . '.php';
            copy($helper, $copy);
            $helper = $copy;
        }
        try {
            $process = new Process([$this->phpBinary, $helper, $this->projectPath, $file], $this->projectPath, null, null, 120);
            \Gradus\Console\Activity::run($process, 'Preparing the test user', private: true);
        } finally {
            @unlink($file);
            if (isset($copy)) {
                @unlink($copy);
                @unlink(substr($copy, 0, -4));
            }
        }
        $output = $process->getOutput();
        $marker = strrpos($output, '@@LU@@');
        $result = $marker !== false ? json_decode(substr($output, $marker + 6), true) : null;
        if (!is_array($result)) {
            throw new LoginFailed('The test user helper failed: ' . trim(substr($process->getErrorOutput() . $output, -600)));
        }
        if (isset($result['error'])) {
            throw new LoginFailed((string) $result['error']);
        }

        return $result;
    }

    /** Signing in as the test user, for the candidate check. */
    public static function signInCheck(HttpClientInterface $http, string $url, string $loginPath, ?DirectLogin $direct = null): callable
    {
        return static function (TestUser $user) use ($http, $url, $loginPath, $direct): bool {
            (new FormLogin($http, $direct))->login($url, self::loginConfig($loginPath, $user->username, $direct !== null, $user->email), $user->password);

            return true;
        };
    }

    public static function loginConfig(string $loginPath, string $username = TestUser::USERNAME, bool $direct = false, string $email = TestUser::EMAIL): LoginConfig
    {
        return new LoginConfig($loginPath, $email, null, null, $username, $direct);
    }
}
