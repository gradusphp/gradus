<?php

declare(strict_types=1);

namespace Lockstep\Baseline;

use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates and removes Lockstep's test user through the app itself (see test-user-helper.php): the user is a copy of
 * an existing, privileged and active user, so it inherits whatever columns, flags and roles the app relies on,
 * with its own identity, a random password and no personal data. Candidates are tried until signing in works.
 */
final class TestUserManager
{
    public function __construct(private readonly string $projectPath, private readonly string $phpBinary)
    {
    }

    /**
     * @param string|null $template id of the user to copy; default: the most privileged active users, in order
     * @param callable(TestUser): bool $canSignIn checks the login on the running app
     */
    public function create(?string $template, callable $canSignIn, ?callable $progress = null): TestUser
    {
        $candidates = $template !== null ? [$template] : $this->call(['action' => 'candidates'])['candidates'] ?? [];
        if ($candidates === []) {
            throw new LoginFailed('No active user to copy as a test user: create one by hand and pass --login-user.');
        }

        $tried = [];
        foreach ($candidates as $candidate) {
            $password = bin2hex(random_bytes(16));
            $preferId = TestUser::lastId($this->projectPath);
            $result = $this->call(['action' => 'create', 'template' => $candidate, 'password' => $password, 'prefer_id' => $preferId]);
            $user = new TestUser(TestUser::EMAIL, TestUser::USERNAME, $password, (string) $result['id'], (string) $candidate, date(DATE_ATOM));
            $user->save($this->projectPath);
            if ($progress !== null && $preferId !== null && $preferId !== $user->id) {
                $progress("User #{$preferId}, the id the baseline was recorded with, is taken: the test user is #{$user->id}, so pages listing users will differ from the baseline");
            }
            if ($progress !== null) {
                $progress("Test user created as a copy of user #{$candidate}" . (($result['copied'] ?? []) !== [] ? ' (with its ' . implode(', ', array_keys($result['copied'])) . ')' : ''));
            }
            try {
                if ($canSignIn($user)) {
                    return $user;
                }
            } catch (LoginFailed $e) {
                $tried[] = "#{$candidate}: " . $e->getMessage();
            }
            $this->remove();
        }

        throw new LoginFailed("No copied user could sign in:\n- " . implode("\n- ", $tried) . "\nPick the user to copy with --test-user-like=<id>.");
    }

    /** @return array<string, int> rows deleted per table */
    public function remove(): array
    {
        $result = $this->call(['action' => 'remove']);
        TestUser::forget($this->projectPath);

        return $result['deleted'] ?? [];
    }

    /** @return array<string, mixed> */
    private function call(array $input): array
    {
        $input += ['email' => TestUser::EMAIL, 'username' => TestUser::USERNAME];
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
            \Lockstep\Console\Activity::run($process, 'Preparing the test user', private: true);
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
    public static function signInCheck(HttpClientInterface $http, string $url, string $loginPath): callable
    {
        return static function (TestUser $user) use ($http, $url, $loginPath): bool {
            (new FormLogin($http))->login($url, self::loginConfig($loginPath), $user->password);

            return true;
        };
    }

    public static function loginConfig(string $loginPath): LoginConfig
    {
        return new LoginConfig($loginPath, TestUser::EMAIL, null, null, TestUser::USERNAME);
    }
}
