<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LoginConfig;
use Gradus\Baseline\TestUser;
use Gradus\Baseline\TestUserManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TestUserTest extends TestCase
{
    public function testStoredPrivatelyAndKeptOutOfGit(): void
    {
        $dir = sys_get_temp_dir() . '/lu-testuser-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/.git/info", 0777, true);
        file_put_contents("{$dir}/.git/info/exclude", "# git ls-files --others --exclude-from=.git/info/exclude\n");

        (new TestUser(TestUser::EMAIL, TestUser::USERNAME, 'r4nd0m', '42', '1', '2026-11-21T00:00:00+00:00'))->save($dir);
        TestUser::keepOutOfGit($dir); // idempotent

        self::assertSame('0600', substr(sprintf('%o', fileperms(TestUser::file($dir))), -4));
        self::assertSame(1, substr_count((string) file_get_contents("{$dir}/.git/info/exclude"), '/.gradus/'));
        self::assertSame('r4nd0m', TestUser::load($dir)?->password);

        TestUser::forget($dir);
        self::assertNull(TestUser::load($dir));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testLaterTestUsersKeepTheIdTheBaselineWasRecordedWith(): void
    {
        $dir = sys_get_temp_dir() . '/lu-testuser-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $user = static fn (string $id) => new TestUser(TestUser::EMAIL, TestUser::USERNAME, 'x', $id, '1', '2026-11-21T00:00:00+00:00');

        $user('5')->save($dir);
        $user('10')->save($dir); // id 5 was taken when it was created again
        self::assertSame('5', TestUser::lastId($dir));

        $user('10')->rememberIdForBaseline($dir); // a new baseline was recorded with it
        self::assertSame('10', TestUser::lastId($dir));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testUsernameIsUsedWhenTheFormDoesNotAskForAnEmail(): void
    {
        $posted = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$posted) {
            if ($method === 'POST') {
                parse_str((string) ($options['body'] ?? ''), $posted);

                return new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/admin/dashboard', 'set-cookie: s=1; path=/']]);
            }
            $form = '<form method="POST" action="/admin/login"><input type="hidden" name="_token" value="t"><input type="text" name="username"><input type="password" name="password"></form>';

            return new MockResponse(str_contains($url, 'dashboard') ? '<h1>Dashboard</h1>' : $form, ['http_code' => 200, 'response_headers' => ['content-type: text/html']]);
        });

        (new FormLogin($http))->login('http://app.test', TestUserManager::loginConfig('/admin'), 'pw');

        self::assertSame(TestUser::USERNAME, $posted['username'] ?? null);
    }

    public function testLoginConfigKeepsTheAlternateUsername(): void
    {
        $config = LoginConfig::fromArray(TestUserManager::loginConfig('/login')->toArray());

        self::assertSame(TestUser::EMAIL, $config->username);
        self::assertSame(TestUser::USERNAME, $config->alternateUsername);
    }

    public function testTheEmailIsOneThePanelLetsIn(): void
    {
        $dir = sys_get_temp_dir() . '/gr-email-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app/Models", 0777, true);
        mkdir("{$dir}/.gradus");
        $model = static fn (string $body) => file_put_contents("{$dir}/app/Models/User.php", "<?php\nclass User {\n    public function staff(): bool { return str_ends_with(\$this->email, '@other.test'); }\n    public function canAccessFilament(): bool\n    {\n        {$body}\n    }\n    public function x(): bool { return str_ends_with(\$this->email, '@later.test'); }\n}\n");

        $model('return $this->is_admin;');
        self::assertSame(TestUser::EMAIL, TestUser::emailFor($dir));
        $model("return str_ends_with(\$this->email, '@Example.com') && \$this->hasVerifiedEmail();");
        self::assertSame('gradus-test-user@example.com', $email = TestUser::emailFor($dir));
        self::assertTrue(TestUser::isOurs($email));
        self::assertTrue(TestUser::isOurs(TestUser::EMAIL));
        self::assertFalse(TestUser::isOurs('anna@example.com'));

        (new TestUser($email, 'gradus', 'pw', '7', '1', 'now'))->save($dir);
        TestUser::forget($dir);
        $model('return true;');
        self::assertSame($email, TestUser::emailFor($dir), 'the same user after the upgrade changed the code');
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
