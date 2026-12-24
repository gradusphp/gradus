<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LoginConfig;
use Gradus\Baseline\LoginFailed;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FormLoginTest extends TestCase
{
    public function testPasswordFieldWithTypeSetByJavascriptIsFound(): void
    {
        $page = '<form method="POST" action="/login"><input type="hidden" name="_token" value="t0k3n">'
            . '<input id="email" type="email" name="email">'
            . '<input :type="show ? \'password\' : \'text\'" id="password" name="password"></form>';
        $posted = null;
        $http = new \Symfony\Component\HttpClient\MockHttpClient(function (string $method, string $url, array $options) use ($page, &$posted) {
            if ($method === 'POST') {
                parse_str((string) ($options['body'] ?? ''), $posted);

                return new \Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/home', 'set-cookie: laravel_session=s1; path=/']]);
            }

            return new \Symfony\Component\HttpClient\Response\MockResponse(str_ends_with($url, '/home') ? '<h1>Home</h1>' : $page, ['http_code' => 200, 'response_headers' => ['content-type: text/html']]);
        });

        (new \Gradus\Baseline\FormLogin($http))->login('http://app.test', new \Gradus\Baseline\LoginConfig('/login', 'test@example.com'), 'secret');

        self::assertSame('test@example.com', $posted['email'] ?? null);
        self::assertSame('secret', $posted['password'] ?? null);
    }

    public function testHiddenDecoyFieldsAreNotTheOnesFilled(): void
    {
        // Snipe-IT puts fields nobody sees before the real ones, for browsers that autofill the first they find.
        $page = '<form method="POST" action="/login">'
            . '<input type="text" name="user_fake" value="" style="display:none;" aria-hidden="true">'
            . '<input type="password" name="password_fake" value="" style="display: none" aria-hidden="true">'
            . '<input type="text" name="username"><input type="password" name="password"></form>';
        $posted = null;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($page, &$posted) {
            if ($method === 'POST') {
                parse_str((string) ($options['body'] ?? ''), $posted);

                return new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/home', 'set-cookie: laravel_session=s1; path=/']]);
            }

            return new MockResponse(str_ends_with($url, '/home') ? '<h1>Home</h1>' : $page, ['response_headers' => ['content-type: text/html']]);
        });

        (new FormLogin($http))->login('http://app.test', new LoginConfig('/login', 'tester'), 'secret');

        self::assertSame(['user_fake' => '', 'password_fake' => '', 'username' => 'tester', 'password' => 'secret'], $posted);
    }

    public function testTheSessionCarriesWhatTheAppsOwnApiCallsNeed(): void
    {
        // Passport's cookie comes with the first real page, here behind a redirect; the XSRF token goes back decoded.
        $http = new MockHttpClient(static function (string $method, string $url) {
            $html = 'content-type: text/html';

            return match (true) {
                $method === 'POST' => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/', 'set-cookie: laravel_session=s1; path=/']]),
                str_ends_with($url, '/login') => new MockResponse('<form method="POST" action="/login"><input name="email"><input type="password" name="password"></form>', ['response_headers' => [$html]]),
                str_ends_with($url, '/home') => new MockResponse('<head><meta name="csrf-token" content="meta-token"></head><h1>Home</h1>', ['response_headers' => [$html, 'set-cookie: XSRF-TOKEN=abc%3D; path=/', 'set-cookie: laravel_token=jwt; path=/']]),
                default => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/home']]),
            };
        });

        $session = (new FormLogin($http))->session('http://app.test', new LoginConfig('/login', 'a@b.test'), 'secret');

        self::assertStringContainsString('laravel_token=jwt', $session['Cookie']);
        self::assertSame('abc=', $session['X-XSRF-TOKEN'] ?? null);
        self::assertSame('meta-token', $session['X-CSRF-TOKEN'] ?? null);
    }

    private const LOGIN_PAGE = <<<'HTML'
        <html><body>
          <form action="/search" method="GET"><input type="text" name="q"></form>
          <form id="loginForm" method="POST" action="/admin/check-login">
            <input type="hidden" name="_token" value="csrf123">
            <input type="text" name="username">
            <input type="password" name="password">
            <input type="checkbox" name="remember">
          </form>
        </body></html>
        HTML;

    /** @param callable(array<string, string>): MockResponse $onSubmit */
    private static function app(callable $onSubmit, ?array &$submitted = null, ?MockResponse $landing = null): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($onSubmit, &$submitted, $landing) {
            if ($method === 'GET' && str_ends_with($url, '/admin')) {
                return new MockResponse(self::LOGIN_PAGE, ['response_headers' => ['content-type: text/html', 'set-cookie: laravel_session=guest; path=/']]);
            }
            if ($method === 'GET') {
                return $landing ?? new MockResponse('<h1>Dashboard</h1>', ['response_headers' => ['content-type: text/html']]);
            }
            parse_str((string) ($options['body'] ?? ''), $submitted);

            return $onSubmit($submitted);
        });
    }

    public function testSignsInThroughTheFormThatHasAPasswordField(): void
    {
        $http = self::app(static fn () => new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['location: http://app.test/admin/dashboard', 'set-cookie: laravel_session=authenticated; path=/'],
        ]), $submitted);

        $cookie = (new FormLogin($http))->login('http://app.test', new LoginConfig('/admin', 'tester'), 'secret');

        self::assertSame(['_token' => 'csrf123', 'username' => 'tester', 'password' => 'secret'], $submitted, 'CSRF token kept, fields guessed, checkbox untouched');
        self::assertStringContainsString('laravel_session=authenticated', $cookie);
    }

    public function testTermsToAcceptAreAccepted(): void
    {
        $sent = '';
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            if ($method === 'POST') {
                $sent = (string) $options['body'];

                return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://app.test/home', 'Set-Cookie: s=1']]);
            }

            return new MockResponse('<form method="post" action="/login"><input name="email"><input type="password" name="password">'
                . '<input type="checkbox" name="terms" value="1"><input type="checkbox" name="age" required><input type="checkbox" name="remember"></form>', ['response_headers' => ['Content-Type: text/html']]);
        });

        (new FormLogin($http))->login('http://app.test', new LoginConfig('/login', 'a@b.test'), 'secret');

        parse_str($sent, $fields);
        self::assertSame(['email' => 'a@b.test', 'password' => 'secret', 'terms' => '1', 'age' => 'on'], $fields);
    }

    public function testAFieldThatOnlyItsHintsCallAnEmailGetsTheEmail(): void
    {
        $field = '';
        $sent = '';
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$field, &$sent): MockResponse {
            if ($method === 'POST') {
                $sent = (string) $options['body'];

                return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://app.test/home', 'Set-Cookie: s=1']]);
            }

            return new MockResponse("<form method=\"post\" action=\"\n /check\n \">{$field}<input type=\"password\" name=\"password\"></form>", ['response_headers' => ['Content-Type: text/html']]);
        });

        foreach ([
            '<input type="text" id="email" name="current" placeholder="Enter addresse email">' => 'a@b.test',
            '<input type="text" name="current" placeholder="Username or email">' => 'tester',
            '<input type="text" name="username" id="email">' => 'tester',
            '<input type="text" name="current">' => 'tester',
        ] as $field => $expected) {
            (new FormLogin($http))->login('http://app.test', new LoginConfig('/login', 'a@b.test', alternateUsername: 'tester'), 'secret');
            parse_str($sent, $fields);
            self::assertSame($expected, reset($fields), $field);
        }
    }

    public function testTheLoginPageIsFoundByItsNameToo(): void
    {
        $route = static fn (string $uri, ?string $name) => new \Gradus\Baseline\Route(['GET', 'HEAD'], $uri, $name, 'X@y', ['web']);

        self::assertSame('/', LoginConfig::pageAmong([$route('api/login', 'login'), $route('/', 'login'), $route('home', 'home')]));
        self::assertSame('/admin/login', LoginConfig::pageAmong([$route('enter', 'login'), $route('admin/login', null)]));
        self::assertNull(LoginConfig::pageAmong([$route('home', 'home')]));

        $post = static fn (string $uri, string $action) => new \Gradus\Baseline\Route(['POST'], $uri, null, $action, ['web']);
        self::assertSame('/', LoginConfig::guessedAmong([$route('/', 'index'), $route('register', 'register'), $post('register', 'App\Http\Controllers\RegisterController@register'), $post('/', 'App\Http\Controllers\LoginController@login')]));
        self::assertSame('/enter', LoginConfig::guessedAmong([$route('enter', null), $post('enter', 'App\Http\Controllers\AuthController@authenticate')]));
        self::assertNull(LoginConfig::guessedAmong([$route('/', 'index'), $post('/', 'App\Http\Controllers\HomeController@store'), $route('api/enter', null), $post('api/enter', 'App\Http\Controllers\AuthController@login')]));
        self::assertNull(LoginConfig::guessedAmong([$route('broadcasting/auth', null), $post('broadcasting/auth', '\Illuminate\Broadcasting\BroadcastController@authenticate')]));
        self::assertNull(LoginConfig::pageAmong([$route('enter', null), $post('enter', 'App\Http\Controllers\AuthController@authenticate')]), 'a guess, told apart: nobody getting in there is no error');
    }

    public function testALoginPageThatShowsItsFormToEveryone(): void
    {
        $php = (string) tempnam(sys_get_temp_dir(), 'lu-php-');
        file_put_contents($php, "#!/bin/sh\necho '@@LU@@{\"cookies\": {\"s\": \"in\"}, \"guarded\": [\"/admin\"]}'\n");
        chmod($php, 0700);
        $app = static fn (bool $letsIn) => new MockHttpClient(static function (string $method, string $url, array $options) use ($letsIn): MockResponse {
            $signedIn = str_contains(implode("\n", $options['normalized_headers']['cookie'] ?? []), 's=in');

            return match (true) {
                str_ends_with($url, '/login') => new MockResponse('<form><input name="email"><input type="password" name="password"></form>', ['response_headers' => ['Content-Type: text/html']]),
                str_ends_with($url, '/admin') && !($signedIn && $letsIn) => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://app.test/login']]),
                default => new MockResponse('<p>Fees</p>', ['response_headers' => ['Content-Type: text/html']]),
            };
        });
        $signIn = static fn (bool $letsIn) => (new FormLogin($app($letsIn), new \Gradus\Baseline\DirectLogin(sys_get_temp_dir(), $php)))->session('http://app.test', new LoginConfig('/login', 'a@b.test', direct: true), 'x');

        try {
            self::assertSame('s=in', $signIn(true)['Cookie']);
            $this->expectException(LoginFailed::class);
            $this->expectExceptionMessage('its login page still shows the form');
            $signIn(false);
        } finally {
            unlink($php);
        }
    }

    public function testRedirectBackToLoginMeansWrongCredentials(): void
    {
        $http = self::app(static fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/admin']]));

        $this->expectException(LoginFailed::class);
        $this->expectExceptionMessage('Sent back to the login page');
        (new FormLogin($http))->login('http://app.test', new LoginConfig('/admin', 'tester'), 'wrong');
    }

    public function testUserRejectedOnTheFirstPageIsReportedAtOnce(): void
    {
        $http = self::app(
            static fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/admin/dashboard', 'set-cookie: laravel_session=a; path=/']]),
            landing: new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/admin']]),
        );

        $this->expectException(LoginFailed::class);
        $this->expectExceptionMessage('sent the user back to the login');
        (new FormLogin($http))->login('http://app.test', new LoginConfig('/admin', 'tester'), 'secret');
    }

    public function testLandingPageErrorDoesNotFailTheLogin(): void
    {
        $http = self::app(
            static fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/admin/dashboard', 'set-cookie: laravel_session=a; path=/']]),
            landing: new MockResponse('Server Error', ['http_code' => 500]),
        );

        self::assertStringContainsString('laravel_session=a', (new FormLogin($http))->login('http://app.test', new LoginConfig('/admin', 'tester'), 'secret'));
    }

    public function testFormRenderedAgainMeansWrongCredentials(): void
    {
        $http = self::app(static fn () => new MockResponse(self::LOGIN_PAGE, ['http_code' => 200, 'response_headers' => ['content-type: text/html']]));

        $this->expectException(LoginFailed::class);
        (new FormLogin($http))->login('http://app.test', new LoginConfig('/admin', 'tester'), 'wrong');
    }

    public function testExplicitFieldNamesAreUsed(): void
    {
        $http = self::app(static fn () => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: /home', 'set-cookie: s=1; path=/']]), $submitted);

        (new FormLogin($http))->login('http://app.test', new LoginConfig('/admin', 'tester', 'username', 'password'), 'secret');

        self::assertSame('tester', $submitted['username']);
    }

    public function testPageWithoutLoginForm(): void
    {
        $http = new MockHttpClient(new MockResponse('<html><body><h1>Hello</h1></body></html>', ['response_headers' => ['content-type: text/html']]));

        $this->expectException(LoginFailed::class);
        $this->expectExceptionMessage('No form with a password field');
        (new FormLogin($http))->login('http://app.test', new LoginConfig('/home', 'tester'), 'secret');
    }

    public function testASignInTheAppPutsOffIsTriedAgainAfterTheTimeItAsks(): void
    {
        $page = '<form method="POST" action="/login"><input type="email" name="email"><input type="password" name="password"></form>';
        $posts = 0;
        $limited = 1;
        $http = new MockHttpClient(function (string $method, string $url) use ($page, &$posts, &$limited) {
            if ($method === 'POST') {
                return ++$posts <= $limited
                    ? new MockResponse('Too Many Attempts.', ['http_code' => 429, 'response_headers' => ['retry-after: 42']])
                    : new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: http://app.test/home', 'set-cookie: laravel_session=s1; path=/']]);
            }

            return new MockResponse(str_ends_with($url, '/home') ? '<h1>Home</h1>' : $page, ['response_headers' => ['content-type: text/html']]);
        });
        $slept = [];
        $login = new FormLogin($http, null, function (int $seconds) use (&$slept): void { $slept[] = $seconds; });

        self::assertStringContainsString('laravel_session=s1', $login->login('http://app.test', new LoginConfig('/login', 'a@b.test'), 'secret'));
        self::assertSame([42], $slept);

        [$posts, $limited, $slept] = [0, 99, []];
        try {
            $login->login('http://app.test', new LoginConfig('/login', 'a@b.test'), 'secret');
            self::fail('it cannot wait for ever');
        } catch (LoginFailed $e) {
            self::assertStringContainsString('HTTP 429', $e->getMessage());
            self::assertCount(2, $slept);
        }
    }
}
