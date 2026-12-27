<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\AppDomains;
use Gradus\Baseline\BaselineRecorder;
use Gradus\Baseline\FormLogin;
use Gradus\Baseline\LoginConfig;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AppDomainsTest extends TestCase
{
    private const COPY = 'http://127.0.0.1:5001';

    private static function route(string $uri, ?string $domain = null, array $methods = ['GET', 'HEAD']): Route
    {
        return new Route($methods, $uri, null, 'App\X@y', ['web'], null, true, $domain);
    }

    /** @param array<string, list<string>> $asked filled with "path" => the Host headers sent */
    private static function app(array &$asked, callable $answer): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$asked, $answer) {
            self::assertStringStartsWith(self::COPY, $url, 'nothing leaves the copy');
            $path = substr($url, strlen(self::COPY));
            $hosts = array_values(array_map(static fn (string $h) => substr($h, 6), array_filter($options['headers'], static fn (string $h) => stripos($h, 'host: ') === 0)));
            $asked[$path] = $hosts;

            return $answer($method, $path, $hosts[0] ?? '127.0.0.1:5001');
        });
    }

    public function testAPageOnADomainOfItsOwnIsAskedForByThatName(): void
    {
        $asked = [];
        $http = self::app($asked, static fn (string $method, string $path, string $host) => match (true) {
            $path === '/' && $host === '127.0.0.1:5001' => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://admin.shop.test:5001/admin']]),
            $host === 'admin.shop.test:5001' => new MockResponse('<a href="http://admin.shop.test:5001/admin/x">x</a> "http:\/\/admin.shop.test:5001\/y" http://admin.shop.test:3000/z http://my.admin.shop.test/w'),
            default => new MockResponse('Not found', ['http_code' => 404]),
        });
        $routes = [self::route('/'), self::route('admin', 'admin.shop.test'), self::route('admin/users/{user}', 'admin.shop.test'), self::route('/', 'admin.shop.test'), self::route('home', '{tenant}.shop.test'), self::route('any', '{domain}')];
        $recorder = new BaselineRecorder(AppDomains::over($http, $routes), new ResponseNormalizer(), [], ['user' => '7']);

        $baseline = $recorder->record($routes, self::COPY, null);

        self::assertSame(['/' => 302, '/admin' => 200, '/admin/users/7' => 200, '//admin.shop.test/' => 200, '/any' => 404], array_map(static fn ($s) => $s->status, $baseline->snapshots));
        self::assertSame('/admin', $baseline->snapshots['/']->location);
        self::assertSame("<a href=\"/admin/x\">x</a> \"\/y\" http://admin.shop.test:3000/z http://my.admin.shop.test/w\n", $baseline->bodies['/admin']);
        self::assertSame(['admin.shop.test:5001'], $asked['/'], 'the last one asked');
        self::assertSame(['admin.shop.test:5001'], $asked['/admin/users/7']);
        self::assertSame([], $asked['/any']);
        self::assertSame($baseline->skipped, $baseline->onOtherDomains());
        self::assertSame(['/home: answers only on {tenant}.shop.test'], array_values(preg_grep('/home/', $baseline->skipped) ?: []));
        self::assertSame('admin.shop.test', Route::fromArray($routes[1]->toArray())->domain);
    }

    public function testSigningInOnAPageWithADomain(): void
    {
        $asked = [];
        $http = self::app($asked, static fn (string $method, string $path, string $host) => match (true) {
            $host !== 'admin.shop.test:5001' => new MockResponse('', ['http_code' => 404]),
            $method === 'POST' => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://admin.shop.test:5001/admin', 'Set-Cookie' => 'session=in; path=/']]),
            $path === '/admin/login' => new MockResponse('<form method="post" action="http://admin.shop.test:5001/admin/login"><input name="email"><input type="password" name="password"></form>', ['response_headers' => ['Content-Type' => 'text/html']]),
            default => new MockResponse('Hello'),
        });
        $routes = [self::route('admin/login', 'admin.shop.test'), self::route('admin/login', 'admin.shop.test', ['POST']), self::route('admin', 'admin.shop.test')];

        $session = (new FormLogin(AppDomains::over($http, $routes)))->session(self::COPY, new LoginConfig('/admin/login', 'a@b.test'), 'secret');

        self::assertSame('session=in', $session['Cookie']);
        self::assertSame(['admin.shop.test:5001'], $asked['/admin'], 'one Host only');
    }

    public function testASubdomainOfAnAddressIsNoDomain(): void
    {
        $route = static fn (string $domain) => new Route(['GET'], 'x', null, 'A@b', [], null, true, $domain);
        self::assertSame([true, true, false, false, false], array_map(static fn (string $d) => AppDomains::unknown($route($d)), ['admin.127.0.0.1', '{t}.example.com', 'admin.localhost', '10.0.0.5', 'v2.example.com']));
        self::assertNull(AppDomains::fixed($route('admin.127.0.0.1')));
    }

    public function testAnotherServerIsLeftAsItIs(): void
    {
        $routes = [self::route('admin', 'admin.shop.test')];
        $sent = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent) {
            $sent = $options['headers'];

            return new MockResponse('ok');
        });
        (new BaselineRecorder(AppDomains::over($http, $routes), new ResponseNormalizer()))->record($routes, 'http://shop.test', null);

        self::assertSame([], preg_grep('/^host:/i', $sent ?? ['host: none']));
        self::assertSame($http, AppDomains::over($http, [self::route('a')]), 'no domains, nothing changes');
    }

    public function testAPageMostOthersSendToIsNamed(): void
    {
        $snapshot = static fn (string $path, ?string $to) => new \Gradus\Baseline\Snapshot($path, $to === null ? 200 : 302, $to, null, '');
        $pages = static fn (string $to, int $times) => array_map(static fn (int $i) => $snapshot("/p{$i}", $to), range(1, $times));
        $login = new LoginConfig('/login', 'a@b.test');
        $of = static fn (array $snapshots) => \Gradus\Console\BaselineRecordCommand::sentToOnePage(new \Gradus\Baseline\Baseline('', self::COPY, null, [], $snapshots, [], []), $login);

        self::assertSame(['/company-select', 6], $of([...$pages('/company-select?x=1', 6), $snapshot('/a', null)]));
        self::assertNull($of([...$pages('/login', 6), $snapshot('/a', null)]));
        self::assertNull($of($pages('/customer/login', 6)));
        self::assertNull($of($pages('/company-select', 4)));

        $with = LoginConfig::fromArray($login->withSession(['company_id' => '1'])->toArray());
        self::assertTrue($with->direct);
        self::assertSame(['company_id' => '1'], $with->session);
        self::assertSame($login, $login->withSession([]));
    }

    public function testLinksThatForgetTheChosenCompanyAreNotOpened(): void
    {
        $uris = ['change-company', 'team/{team}/switch', 'teams/{team}/leave', 'companies/{team}/change', 'screen/lock', 'companies', 'switches', 'company/leave', 'company/changes', 'company-select'];
        $http = new MockHttpClient(static fn () => new MockResponse('ok'));
        $baseline = (new BaselineRecorder($http, new ResponseNormalizer(), BaselineRecorder::DEFAULT_EXCLUDES, ['team' => '1']))->record(array_map(static fn (string $u) => self::route($u), $uris), self::COPY, null);

        self::assertSame(['/companies', '/switches', '/company/leave', '/company/changes', '/company-select'], array_keys($baseline->snapshots));
    }
}
