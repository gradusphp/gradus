<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\Baseline;
use Gradus\Baseline\BaselineComparer;
use Gradus\Baseline\BaselineRecorder;
use Gradus\Baseline\Difference;
use Gradus\Baseline\LineDiff;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\LostElements;
use Gradus\Baseline\Route;
use Gradus\Baseline\Snapshot;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BaselineTest extends TestCase
{
    private const BASE = 'http://app.test';

    public function testAPageThatTakesTheServerDownDoesNotFailTheOnesAfterIt(): void
    {
        $up = true;
        $http = new \Symfony\Component\HttpClient\MockHttpClient(static function (string $method, string $url) use (&$up) {
            $up = $up && !str_ends_with($url, '/slow');

            return new \Symfony\Component\HttpClient\Response\MockResponse($up ? 'ok' : '', $up ? [] : ['error' => 'Idle timeout reached']);
        });
        $recorder = new \Gradus\Baseline\BaselineRecorder($http, new \Gradus\Baseline\ResponseNormalizer());
        $recorder->restartServer = static function () use (&$up): void {
            $up = true;
        };
        $route = static fn (string $uri) => new \Gradus\Baseline\Route(['GET'], $uri, null, 'App\X', []);

        $baseline = $recorder->record([$route('a'), $route('slow'), $route('b')], 'http://app.test', null);

        self::assertSame([200, 0, 200], array_values(array_map(static fn ($s) => $s->status, $baseline->snapshots)));
    }

    public function testTheTestUsersOwnDatesAreNotComparedInJson(): void
    {
        $users = static fn (string $login, string $other) => (string) json_encode(['rows' => [
            ['username' => 'gradus', 'name' => 'Upgrader', 'last_login' => ['datetime' => $login], 'updated_at' => $login],
            ['username' => 'anna', 'last_login' => $other],
        ]]);
        $normalize = static fn (string $body) => (new \Gradus\Baseline\ResponseNormalizer())->normalize($body, 'application/json', 'http://app.test');

        self::assertSame($normalize($users('2026-12-18 13:44:10', '2026-01-01')), $normalize($users('2026-12-18 13:44:34', '2026-01-01')));
        self::assertNotSame($normalize($users('x', '2026-01-01')), $normalize($users('x', '2026-01-02')), 'other users are compared');
        self::assertStringContainsString('Upgrader', $normalize($users('x', 'y')));
    }

    public function testNormalizerRemovesPerRequestNoise(): void
    {
        $normalizer = new ResponseNormalizer();
        $page = static fn (string $token, string $mix) => <<<HTML
            <meta name="csrf-token" content="{$token}">
            <link href="http://app.test/css/app.css?id={$mix}" rel="stylesheet">
            <script nonce="{$token}">window.Laravel = {"csrfToken": "{$token}"};</script>
            <script src="/build/assets/app-{$mix}.js"></script>
            <form><input type="hidden" name="_token" value="{$token}"></form>
            HTML;

        $a = $normalizer->normalize($page('aaaaaaaa11111111', 'abc123def456'), 'text/html', self::BASE);
        $b = $normalizer->normalize($page('bbbbbbbb22222222', 'ffff0000eeee'), 'text/html', self::BASE);

        self::assertSame($a, $b);
        self::assertStringContainsString('href="/css/app.css"', $a, 'own absolute URLs become relative');
    }

    public function testCacheBustingQueriesOnStaticFilesAreIgnored(): void
    {
        $normalizer = new ResponseNormalizer();
        $page = static fn (string $q) => "<link href=\"/assets/css/style.css?{$q}\" rel=\"stylesheet\"><script src='/js/app.js?{$q}'></script>";

        self::assertSame(
            $normalizer->normalize($page('time=1795249260'), 'text/html', self::BASE),
            $normalizer->normalize($page('v=2&amp;build=abc'), 'text/html', self::BASE),
        );
        self::assertNotSame(
            $normalizer->normalize('<a href="/report?time=1">', 'text/html', self::BASE),
            $normalizer->normalize('<a href="/report?time=2">', 'text/html', self::BASE),
            'queries on app routes are behavior',
        );
    }

    public function testCsrfTokenIsRemovedFromInlineJavascript(): void
    {
        $normalizer = new ResponseNormalizer();
        $page = static fn (string $t) => "<meta name=\"csrf-token\" content=\"{$t}\">\n<script>$.ajax({data: { _token: '{$t}', _method: 'PUT' }});</script>";

        self::assertSame(
            $normalizer->normalize($page('80iXndNwb79F2p8ucrrCmNuD076UOpODQ2PhFJdI'), 'text/html', self::BASE),
            $normalizer->normalize($page('DqqUQltSNNHS5ISbScRgnR9lDTu3LkgVsqCQSbZo'), 'text/html', self::BASE),
        );
    }

    public function testLivewireRenderNoiseIsIgnored(): void
    {
        $normalizer = new ResponseNormalizer();
        $page = static fn (string $key, string $id, string $sum) => "<div @click=\"open = ! open\" wire:key=\"{$key}\"></div>"
            . "<div wire:id=\"{$id}\" wire:initial-data=\"{&quot;fingerprint&quot;:{&quot;id&quot;:&quot;{$id}&quot;,&quot;name&quot;:&quot;dossiers&quot;},&quot;serverMemo&quot;:{&quot;htmlHash&quot;:&quot;{$sum}&quot;,&quot;checksum&quot;:&quot;{$sum}{$sum}&quot;}}\"></div>";

        self::assertSame(
            $normalizer->normalize($page('6b018a75b6b73', 'aB3dE5gH7jK9mN1pQ3sT', '1a2b3c4d'), 'text/html', self::BASE),
            $normalizer->normalize($page('6b018a9c055c6', 'zY8xW6vU4tS2rQ0pO9nM', '9f8e7d6c'), 'text/html', self::BASE),
        );
        self::assertNotSame(
            $normalizer->normalize('<li wire:key="dossier-1">', 'text/html', self::BASE),
            $normalizer->normalize('<li wire:key="dossier-2">', 'text/html', self::BASE),
            'keys made of data are behavior',
        );
    }

    public function testCsrfTokenInJavascriptWithoutMetaTagIsIgnored(): void
    {
        $normalizer = new ResponseNormalizer();
        $page = static fn (string $t) => "<script>\$.post(url, { _token: '{$t}', id: 3 });</script>";

        self::assertSame(
            $normalizer->normalize($page('C9Dvfje1EKesZsBiWE2Q7hP5wRRJcqZoHLP2yzY5'), 'text/html', self::BASE),
            $normalizer->normalize($page('VzDR3qhbNL8e7f5NTSRfh7g3BEVYWy2kh1Z488E9'), 'text/html', self::BASE),
        );
    }

    public function testDebugQueryTimingsAreIgnored(): void
    {
        $normalizer = new ResponseNormalizer();
        $json = static fn (float $t) => json_encode(['data' => [['id' => 1]], 'queries' => [['query' => 'select 1', 'bindings' => [], 'time' => $t]]]);

        self::assertSame(
            $normalizer->normalize($json(1.7), 'application/json', self::BASE),
            $normalizer->normalize($json(2.2), 'application/json', self::BASE),
        );
        self::assertNotSame(
            $normalizer->normalize('{"data":[{"id":1}]}', 'application/json', self::BASE),
            $normalizer->normalize('{"data":[{"id":2}]}', 'application/json', self::BASE),
        );
    }

    public function testDebugQueryLogFieldsAddedByNewerLaravelAreIgnored(): void
    {
        $normalizer = new ResponseNormalizer();
        $l10 = '{"queries":[{"query":"select 1","bindings":[1],"time":1.2}]}';
        $l12 = '{"queries":[{"query":"select 1","bindings":[1],"time":3.4,"readWriteType":"write"}]}';

        self::assertSame($normalizer->normalize($l10, 'application/json', self::BASE), $normalizer->normalize($l12, 'application/json', self::BASE));
        self::assertNotSame(
            $normalizer->normalize($l10, 'application/json', self::BASE),
            $normalizer->normalize(str_replace('[1]', '[2]', $l10), 'application/json', self::BASE),
            'changed bindings are a real change',
        );
    }

    public function testFrameworkErrorPagesAreComparedByTitle(): void
    {
        $normalizer = new ResponseNormalizer();
        $page = static fn (string $title, string $markup) => "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<title>{$title}</title>\n"
            . "<style>/*! normalize.css v8.0.1 | MIT License */html{line-height:1.15}</style>\n</head>\n<body class=\"antialiased\">{$markup}</body></html>";

        $l10 = $normalizer->normalize($page('Not Found', '<div class="text-gray-500">404</div>'), 'text/html', self::BASE);
        $l12 = $normalizer->normalize($page('Not Found', '<h1 class="text-gray-700">404</h1>'), 'text/html', self::BASE);

        self::assertSame("{framework error page: Not Found}\n", $l10);
        self::assertSame($l10, $l12);
        self::assertNotSame($l10, $normalizer->normalize($page('Forbidden', ''), 'text/html', self::BASE));
        self::assertStringNotContainsString('framework error page', $normalizer->normalize('<!DOCTYPE html><title>Not Found</title><p>Our own page</p>', 'text/html', self::BASE));
    }

    public function testBinaryDownloadsAreComparedByType(): void
    {
        $normalizer = new ResponseNormalizer();
        $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        self::assertSame(
            $normalizer->normalize("PK\x03\x04\x00\x01timestampA", $xlsx, self::BASE),
            $normalizer->normalize("PK\x03\x04\x00\x02timestampB", $xlsx, self::BASE),
        );
        self::assertSame("{binary {$xlsx}}\n", $normalizer->normalize("PK\x03\x04", $xlsx, self::BASE));
    }

    public function testNormalizerKeepsRealChanges(): void
    {
        $normalizer = new ResponseNormalizer();

        self::assertNotSame(
            $normalizer->normalize('<h1>Orders</h1>', 'text/html', self::BASE),
            $normalizer->normalize('<h1>Order</h1>', 'text/html', self::BASE),
        );
    }

    public function testOwnUrlsInJsonBecomeRelative(): void
    {
        $normalizer = new ResponseNormalizer();

        self::assertSame(
            $normalizer->normalize('{"image":"http:\/\/app.test\/images\/a.svg"}', 'application/json', self::BASE),
            $normalizer->normalize('{"image":"http://other.test:8080/images/a.svg"}', 'application/json', 'http://other.test:8080'),
        );
    }

    public function testJsonIsComparedIndependentlyOfKeyOrder(): void
    {
        $normalizer = new ResponseNormalizer();

        self::assertSame(
            $normalizer->normalize('{"b":1,"a":{"y":2,"x":1}}', 'application/json', self::BASE),
            $normalizer->normalize('{"a":{"x":1,"y":2},"b":1}', 'application/json; charset=utf-8', self::BASE),
        );
    }

    public function testRecorderSkipsUnsafeAndParameterizedRoutes(): void
    {
        $requested = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$requested) {
            $requested[] = $url;

            return new MockResponse('ok', ['http_code' => 200, 'response_headers' => ['content-type: text/html']]);
        });
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), BaselineRecorder::DEFAULT_EXCLUDES, ['id' => '7']);

        $baseline = $recorder->record([
            new Route(['GET', 'HEAD'], '/', 'home', 'Closure', ['web']),
            new Route(['GET', 'HEAD'], 'admin/logout', null, 'App\\Http\\Controllers\\Auth@logout', ['web']),
            new Route(['GET', 'HEAD'], 'users/{id}/{tab?}', null, 'App\\Http\\Controllers\\Users@show', ['web']),
            new Route(['GET', 'HEAD'], 'users/{id}/invite', null, 'App\\Http\\Controllers\\Users@invite', ['web']),
            new Route(['GET', 'HEAD'], 'posts/{slug}', null, 'App\\Http\\Controllers\\Posts@show', ['web']),
            new Route(['POST'], 'orders', null, 'App\\Http\\Controllers\\Orders@store', ['web']),
        ], self::BASE, '10.48.0');

        self::assertSame([self::BASE . '/', self::BASE . '/users/7'], $requested);
        self::assertCount(3, $baseline->skipped, 'an invitation is made on every visit');
        self::assertStringContainsString('{slug}', implode("\n", $baseline->skipped));
    }

    public function testComparerFlagsBreakageAndChanges(): void
    {
        $routes = [
            new Route(['GET', 'HEAD'], 'dashboard', null, 'App\\Http\\Controllers\\Dashboard@index', ['web', 'auth']),
            new Route(['GET', 'HEAD'], 'reports', null, 'App\\Http\\Controllers\\Reports@index', ['web', 'auth']),
            new Route(['GET', 'HEAD'], 'about', null, 'Closure', ['web']),
            new Route(['GET', 'HEAD'], '_ignition/health-check', null, 'Spatie\\Ignition\\Health', []),
        ];
        $baseline = new Baseline('2026-11-20T00:00:00Z', self::BASE, '10.48.0', $routes, [
            '/dashboard' => new Snapshot('/dashboard', 200, null, 'text/html', sha1("a\n")),
            '/about' => new Snapshot('/about', 200, null, 'text/html', sha1("<h1>About</h1>\n")),
            '/legacy' => new Snapshot('/legacy', 500, null, 'text/html', 'x'),
        ], ['/about' => "<h1>About</h1>\n"], []);

        $currentRoutes = [
            new Route(['GET', 'HEAD'], 'dashboard', null, 'App\\Http\\Controllers\\Dashboard@index', ['web']),  // lost "auth"!
            new Route(['GET', 'HEAD'], 'about', null, 'Closure', ['web']),
            new Route(['GET', 'HEAD'], 'up', null, 'Closure', []),
        ];
        $currentSnapshots = [
            '/dashboard' => new Snapshot('/dashboard', 500, null, 'text/html', 'y'),
            '/about' => new Snapshot('/about', 200, null, 'text/html', sha1("<h1>About us</h1>\n")),
            '/legacy' => new Snapshot('/legacy', 500, null, 'text/html', 'x'),
        ];

        $differences = (new BaselineComparer())->compare($baseline, $currentRoutes, $currentSnapshots, ['/about' => "<h1>About us</h1>\n"]);
        $byKind = [];
        foreach ($differences as $d) {
            $byKind[$d->kind][] = $d;
        }

        self::assertSame(Difference::ERROR, $differences[0]->severity, 'errors come first');
        self::assertSame(Difference::ERROR, $byKind['server_error'][0]->severity, '200 → 500 is an error');
        self::assertSame(Difference::INFO, $byKind['server_error'][1]->severity, '500 before and after is not blamed on the upgrade');
        self::assertSame(Difference::ERROR, $byKind['route_removed'][0]->severity, 'app route removed');
        self::assertSame(Difference::INFO, $byKind['route_removed'][1]->severity, 'package route removed');
        self::assertStringContainsString('-auth', $byKind['route_middleware'][0]->message);
        self::assertSame(Difference::WARNING, $byKind['body_changed'][0]->severity);
        self::assertContains('+ <h1>About us</h1>', $byKind['body_changed'][0]->diff);
        self::assertSame(Difference::INFO, $byKind['route_added'][0]->severity);
    }

    public function testBaselineRoundTripsThroughDisk(): void
    {
        $dir = sys_get_temp_dir() . '/lu-baseline-' . bin2hex(random_bytes(4));
        $baseline = new Baseline('2026-11-20T00:00:00Z', self::BASE, '10.48.0',
            [new Route(['GET', 'HEAD'], '/', null, 'Closure', ['web'])],
            ['/' => new Snapshot('/', 200, null, 'text/html', sha1("hi\n"))],
            ['/' => "hi\n"],
            ['/x/{id}: needs a value'],
        );
        $baseline->save($dir);
        $loaded = Baseline::load($dir);

        self::assertEquals($baseline->snapshots, $loaded->snapshots);
        self::assertSame("hi\n", $loaded->bodies['/']);
        self::assertSame('/', $loaded->routes[0]->uri);
    }

    public function testLineDiffShowsOnlyTheChangeWithContext(): void
    {
        $old = implode("\n", range(1, 20));
        $new = str_replace("\n10\n", "\nten\n", $old);

        self::assertSame(['  8', '  9', '- 10', '+ ten', '  11', '  12'], LineDiff::diff($old, $new));
    }
    public function testRouteAnyGainingAMethodIsNotARemovedRoute(): void
    {
        $any = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        $baseline = new Baseline('2026-11-21T00:00:00Z', self::BASE, '12.0.0', [
            new Route($any, 'admin/login', null, 'App\Http\Controllers\Auth@check', ['web']),
            new Route(['GET', 'HEAD', 'POST'], 'search', null, 'App\Http\Controllers\Search@index', ['web']),
        ], [], [], []);

        $differences = (new BaselineComparer())->compare($baseline, [
            new Route([...$any, 'QUERY'], 'admin/login', null, 'App\Http\Controllers\Auth@check', ['web']),
            new Route(['GET', 'HEAD'], 'search', null, 'App\Http\Controllers\Search@index', ['web']),
        ], [], []);

        $summary = array_map(static fn (Difference $d) => "{$d->severity} {$d->kind} {$d->message}", $differences);
        self::assertSame([
            'error route_methods Methods no longer accepted: POST.',
            'info route_methods Methods now also accepted: QUERY.',
        ], $summary);
    }

    public function testIdentifierQuotingInDebugQueryLogsIsIgnored(): void
    {
        $normalizer = new ResponseNormalizer();
        $log = static fn (string $sql) => json_encode(['queries' => [['query' => $sql, 'bindings' => [], 'time' => 1]]]);

        self::assertSame(
            $normalizer->normalize($log('select count(*) as aggregate from t'), 'application/json', self::BASE),
            $normalizer->normalize($log('select count(*) as `aggregate` from t'), 'application/json', self::BASE),
        );
    }

    public function testSpreadsheetExportsAreComparedByCellValues(): void
    {
        $xlsx = static function (string $created, string $amount): string {
            $file = tempnam(sys_get_temp_dir(), 'lu-test-') . '.xlsx';
            $zip = new \ZipArchive();
            $zip->open($file, \ZipArchive::CREATE);
            $zip->addFromString('docProps/core.xml', "<cp><created>{$created}</created></cp>");
            $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Hours" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
            $zip->addFromString('xl/sharedStrings.xml', '<sst><si><t>Name</t></si><si><t>Mario</t></si></sst>');
            $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>Hours</t></is></c></row>'
                . "<row r=\"2\"><c r=\"A2\" t=\"s\"><v>1</v></c><c r=\"B2\"><v>{$amount}</v></c></row></sheetData></worksheet>");
            $zip->close();
            $body = (string) file_get_contents($file);
            unlink($file);

            return $body;
        };
        $normalizer = new ResponseNormalizer();
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $one = $normalizer->normalize($xlsx('2026-11-21T10:00:00Z', '7.5'), $type, 'http://x');

        self::assertSame("{spreadsheet}\n# Sheet: Hours\nA=Name\tB=Hours\nA=Mario\tB=7.5\n", $one);
        self::assertSame($one, $normalizer->normalize($xlsx('2027-01-01T00:00:00Z', '7.5'), $type, 'http://x'), 'creation time is not content');
        self::assertNotSame($one, $normalizer->normalize($xlsx('2026-11-21T10:00:00Z', '7'), $type, 'http://x'), 'a changed cell is');
    }

    public function testPagesOfPackageRoutesThatNoLongerExistAreNotBlamedOnTheApp(): void
    {
        $route = new Route(['GET', 'HEAD'], 'livewire/livewire.js.map', null, 'Livewire\\Controllers\\LivewireJavaScriptAssets@maps', []);
        $before = new Snapshot('/livewire/livewire.js.map', 200, null, 'application/json', sha1('map'));
        $baseline = new Baseline('2026-11-21', 'http://x', '9.0', [$route], ['/livewire/livewire.js.map' => $before], ['/livewire/livewire.js.map' => 'map'], []);

        $differences = (new BaselineComparer())->compare($baseline, [], ['/livewire/livewire.js.map' => new Snapshot('/livewire/livewire.js.map', 404, null, 'text/html', sha1('404'))], ['/livewire/livewire.js.map' => '404']);

        self::assertSame([['info', 'route_removed']], array_map(static fn (Difference $d) => [$d->severity, $d->kind], $differences));
    }

    public function testAPackagesPageThatPeopleOpenedIsLostWhenItsRouteGoes(): void
    {
        $class = 'Kenepa\\TranslationManager\\Pages\\ListLines';
        $route = static fn (string $uri, string $action, ?string $name = null, ?bool $app = false, ?string $domain = null) => new Route(['GET', 'HEAD'], $uri, $name, $action, [], null, $app, $domain);
        $severity = static function (Route $was, array $now, int $status = 404, string $path = '/lines', string $type = 'text/html; charset=UTF-8', int $before = 200, ?array $installed = ['kenepa/lines' => ['Kenepa\\TranslationManager\\']], array $also = []): array {
            $baseline = new Baseline('2026-11-21', 'http://x', '10.0', [$was, ...$also], [$path => new Snapshot($path, $before, null, $type, sha1('x'))], [$path => 'x'], []);
            $differences = (new BaselineComparer(installed: $installed))->compare($baseline, [...$now, ...$also], [$path => new Snapshot($path, $status, null, $type, sha1('y'))], [$path => 'y']);

            return array_values(array_map(static fn (Difference $d) => $d->severity, array_filter($differences, static fn (Difference $d) => $d->kind === 'page_lost')));
        };
        $lines = $route('lines', $class);
        $all = $route('{any}', 'App\\Http\\Controllers\\Spa', app: true);

        self::assertSame(['error'], $severity($lines, []));
        self::assertSame(['error'], $severity($lines, [], installed: null));
        self::assertSame(['error'], $severity($route('lines', $class, domain: 'admin.x'), [], path: '//admin.x/lines'));
        self::assertSame(['error'], $severity($route('lines/{id}', $class), [], path: '/lines/1'));
        self::assertSame(['error'], $severity($route('lines/{view?}', $class), []));
        self::assertSame(['error'], $severity($lines, [], 200, also: [$all]), 'the app\'s catch-all answers for it');
        self::assertSame(['error'], $severity($lines, [], 302));

        self::assertSame(['warning'], $severity($lines, [], installed: ['kenepa/other' => ['Kenepa\\Translation\\']]), 'the package went');
        $breezy = new Route(['GET', 'HEAD'], 'lines', null, 'JeffGreco13\\FilamentBreezy\\Pages\\MyProfile', [], null, false, null, 'jeffgreco13/filament-breezy');
        self::assertSame(['error'], $severity($breezy, [], installed: ['jeffgreco13/filament-breezy' => ['New\\Breezy\\']]), 'its namespace changed, the package stayed');
        self::assertSame(['warning'], $severity($breezy, [], installed: ['other/breezy' => ['JeffGreco13\\FilamentBreezy\\']]));
        self::assertSame(['error'], $severity($lines, [], also: [$route('{segments?}', 'Statamic\\Http\\Controllers\\FrontendController@index')]), 'a CMS\'s catch-all');
        self::assertSame(['error'], $severity($lines, [], also: [$route('lines/all', $class)]), 'that one was there before');
        self::assertSame(['warning'], $severity($route('lines', 'Closure'), []), 'nobody can tell whose it was');
        self::assertSame(['warning'], $severity($lines, [$route('translations', $class)]), 'moved');
        self::assertSame(['warning'], $severity($route('lines', $class, 'lines.index'), [$route('translations', 'Kenepa\\Other', 'lines.index')]), 'moved');

        self::assertSame([], $severity($lines, [], type: 'application/json'));
        self::assertSame([], $severity($lines, [], before: 403));
        self::assertSame([], $severity($route('lines/{view?}', $class), [$route('lines/{any?}', $class)], 200), 'the same page, written differently');
        self::assertSame([], $severity($lines, [$route('lines', 'App\\Lines', app: true)], 200), 'the app has its own now');
    }

    public function testTodaysDateAndDayCountersDoNotAgeTheBaseline(): void
    {
        $then = new \DateTimeImmutable('2026-11-21T12:42:57Z');
        $now = new \DateTimeImmutable('2026-11-22T08:00:00Z');
        $old = "<h2>Lista ritiri - Sab 21 Nov 2026</h2>\n<input type=\"date\" value=\"2026-11-21\" min=\"2026-11-22\">\n<td>21/11/2026</td>\n<small> da 402 giorni</small>\n<p>Invoice 2025-03-04, total 120</p>";
        $new = "<h2>Lista ritiri - Dom 22 Nov 2026</h2>\n<input type=\"date\" value=\"2026-11-22\" min=\"2026-11-23\">\n<td>22/11/2026</td>\n<small> da 403 giorni</small>\n<p>Invoice 2025-03-04, total 120</p>";

        self::assertTrue(\Gradus\Baseline\DateShift::equivalent($old, $new, $then, $now));
        self::assertFalse(\Gradus\Baseline\DateShift::equivalent($old, str_replace('total 120', 'total 121', $new), $then, $now), 'other numbers still count');
        self::assertFalse(\Gradus\Baseline\DateShift::equivalent($old, str_replace('403 giorni', '404 giorni', $new), $then, $now), 'a counter must move by the days elapsed');
        self::assertFalse(\Gradus\Baseline\DateShift::equivalent($old, $old, $then, $then), 'same day: nothing to shift');
        self::assertSame('{day} and {day-1}', \Gradus\Baseline\DateShift::maskDays('November 21, 2026 and 20.11.2026', $then));

        // A week's or month's first day, derived from today, moves with it too (a new week began in between).
        $weekThen = new \DateTimeImmutable('2026-11-21T10:00:00Z');
        $weekNow = new \DateTimeImmutable('2026-11-23T10:00:00Z');
        self::assertTrue(\Gradus\Baseline\DateShift::equivalent('<input id="defaultWeekStart" value="2026-11-16" /> from 2026-11-01', '<input id="defaultWeekStart" value="2026-11-23" /> from 2026-11-01', $weekThen, $weekNow));

        self::assertTrue(\Gradus\Baseline\DateShift::equivalent("Dal 16/11/2026\nal 22/11/2026", "Dal 23/11/2026\nal 29/11/2026", $weekThen, $weekNow), 'this week, Monday to Sunday');

        // Dates computed from today move with it; fixed dates stay.
        $o = "dataDal: '2026-08-21', dataAl: '2026-12-21', fattura 2025-03-04, scade 20/12/2026";
        $n = "dataDal: '2026-08-22', dataAl: '2026-12-22', fattura 2025-03-04, scade 21/12/2026";
        self::assertTrue(\Gradus\Baseline\DateShift::equivalent($o, $n, $then, $now));
        self::assertFalse(\Gradus\Baseline\DateShift::equivalent($o, str_replace('2025-03-04', '2025-03-06', $n), $then, $now), 'a date that moved by other than the days elapsed is a change');
        self::assertFalse(\Gradus\Baseline\DateShift::equivalent($o, str_replace('2026-08-22', '2026-08-25', $n), $then, $now), 'only by the days elapsed');
    }

    public function testAPageBehindItsLanguageIsRecordedToo(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url): MockResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);

            return str_starts_with($path, '/ar') || $path === '/about'
                ? new MockResponse("<p>{$path}</p>", ['response_headers' => ['Content-Type' => 'text/html']])
                : new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://app.test' . ($path === '/old' ? '/en/new' : rtrim("/ar{$path}", '/'))]]);
        });
        $route = static fn (string $uri) => new Route(['GET', 'HEAD'], $uri, null, 'X@y', ['web']);

        $baseline = (new BaselineRecorder($http, new ResponseNormalizer()))->record([$route('/'), $route('admin'), $route('old'), $route('about')], 'http://app.test', '9.0');

        self::assertSame(['/', '/admin', '/old', '/about', '/ar', '/ar/admin'], array_keys($baseline->snapshots), '/en/new is another page, not this one in its language');
        self::assertSame("<p>/ar/admin</p>\n", $baseline->bodies['/ar/admin']);
    }

    public function testTheLoginPageIsRecordedAsAGuestTooAndEachAddressHasItsRecord(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options) {
            $in = str_contains(implode("\n", $options['headers']), 'Cookie');
            $path = substr($url, 15);

            return match (true) {
                str_starts_with($path, '/login') && $in => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://app.test/']]),
                $path === '/admin/tags/9' => new MockResponse('', ['http_code' => 404]),
                default => new MockResponse($in ? 'in' : 'guest', ['response_headers' => ['Content-Type' => 'text/html']]),
            };
        });
        $route = static fn (string $uri) => new Route(['GET', 'HEAD'], $uri, null, 'X@y', ['web']);
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), BaselineRecorder::DEFAULT_EXCLUDES, ['admin/posts/{record}' => '5', 'admin/tags/{record}' => '9'], ['Cookie' => 'a=b']);

        $baseline = $recorder->record([$route('login'), $route('admin/posts/{record}/edit'), $route('admin/tags/{record}'), $route('users/{id}/login-as'), $route('admin/users/loginas/{id}')], 'http://app.test', '10.0');

        self::assertSame(['/login', '/admin/posts/5/edit', '/login?gradus-guest'], array_keys($baseline->snapshots));
        self::assertSame([302, 200], [$baseline->snapshots['/login']->status, $baseline->snapshots['/login?gradus-guest']->status]);
        self::assertStringStartsWith('guest', $baseline->bodies['/login?gradus-guest']);
        self::assertStringContainsString('/admin/tags/{record}: the test user cannot open the record', implode("\n", $baseline->skipped));
        self::assertStringContainsString('/users/{id}/login-as: excluded', implode("\n", $baseline->skipped));

        $broken = [...$baseline->snapshots, '/login?gradus-guest' => new Snapshot('/login?gradus-guest', 500, null, 'text/html', 'x')];
        $differences = (new BaselineComparer())->compare($baseline, $baseline->routes, $broken, $baseline->bodies);
        self::assertSame(['Opened without signing in: HTTP 200 → 500: server error after the upgrade.'], array_map(static fn (Difference $d) => $d->message, $differences));
    }

    public function testWhatMostPagesHadAndNoneHasNowIsTold(): void
    {
        $page = static fn (string $menu, string $body) => "<html><head><title>Old title</title></head><body><a href=\"/\"><img class=\"x\" src=\"/build/logo-BvX3a9Qz.svg\"></a><a href=\"https://example.org/me\">Made with love</a>{$menu}<p>{$body}</p></body></html>";
        $before = $snapshots = $after = [];
        foreach (['/admin/a', '/admin/b', '/admin/c', '/x', '/y', '/z', '/w'] as $path) {
            $snapshots[$path] = new Snapshot($path, 200, null, 'text/html', '');
            $before[$path] = $page(str_starts_with($path, '/admin') ? '<span>Lock  Screen</span> <i>Toggle dark mode</i> <span>Log out</span>' : '', "Only here {$path}");
            $after[$path] = '<body><img src="/build/logo-ZZZZ1111.svg"><button aria-label="Log out"></button></body>';
        }

        self::assertSame(['the link to https://example.org/me', 'the text "Made with love"', 'the text "Lock Screen"'], LostElements::between($snapshots, $before, $snapshots, $after));
        self::assertSame([], LostElements::between($snapshots, $before, $snapshots, $before));
        self::assertSame([], LostElements::between(array_slice($snapshots, 0, 2), $before, $snapshots, $after), 'two pages say nothing');
    }

    public function testAGetThatCreatesARecordOnEveryVisitIsLeftOut(): void
    {
        $drafts = 24;
        $http = new MockHttpClient(function (string $method, string $url) use (&$drafts) {
            if (str_ends_with($url, '/books/x/create-page')) {
                return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://app.test/books/x/draft/' . ++$drafts]]);
            }
            if (str_ends_with($url, '/login')) {
                return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://app.test/']]);
            }

            return new MockResponse('<p>Created 10 minutes ago</p>', ['response_headers' => ['Content-Type' => 'text/html']]);
        });
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), BaselineRecorder::DEFAULT_EXCLUDES);

        $baseline = $recorder->record([
            new Route(['GET', 'HEAD'], 'books/x/create-page', null, 'PageController@create', ['web']),
            new Route(['GET', 'HEAD'], 'login', null, 'LoginController@show', ['web']),
            new Route(['GET', 'HEAD'], 'books', null, 'BookController@index', ['web']),
        ], 'http://app.test', '8.76.1');

        self::assertSame(['/login', '/books'], array_keys($baseline->snapshots), 'a redirect that always goes to the same place is kept');
        self::assertStringContainsString('creates a record on every visit', implode("\n", $baseline->skipped));
        self::assertSame("<p>Created {time} ago</p>\n", $baseline->bodies["/books"]);
    }

    public function testARateLimitedPageIsAskedAgainAfterTheWaitItGives(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls) {
            return ++$calls === 1
                ? new MockResponse('Too Many Requests', ['http_code' => 429, 'response_headers' => ['Retry-After' => '7']])
                : new MockResponse('{"data":[]}', ['response_headers' => ['Content-Type' => 'application/json']]);
        });
        $slept = [];
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), [], [], [], static function (int $s) use (&$slept): void {
            $slept[] = $s;
        });

        [$snapshot] = $recorder->capture('http://app.test', '/api/contacts');

        self::assertSame(200, $snapshot->status);
        self::assertSame([7], $slept);
    }

    public function testAVeryStrictRateLimitDoesNotHoldTheRecordingForHours(): void
    {
        $slept = 0;
        $http = new MockHttpClient(static fn () => new MockResponse('Too Many Requests', ['http_code' => 429, 'response_headers' => ['Retry-After' => '60']]));
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), [], [], [], static function (int $s) use (&$slept): void {
            $slept += $s;
        });

        foreach (range(1, 40) as $i) {
            [$snapshot] = $recorder->capture('http://app.test', "/api/contacts/{$i}");
        }

        self::assertSame(429, $snapshot->status);
        self::assertSame(300, $slept);
    }

    public function testDebugbarDataIsNotPartOfThePage(): void
    {
        $page = "<script>\nphpdebugbar.addDataSet({\"__meta\":{\"id\":\"X1\",\"utime\":1795364905.2}}, \"X1\");\n</script>";
        $other = "<script>\nphpdebugbar.addDataSet({\"__meta\":{\"id\":\"X2\",\"utime\":1795364999.9}}, \"X2\");\n</script>";
        $n = new ResponseNormalizer();

        self::assertSame($n->normalize($page, 'text/html', 'http://app.test'), $n->normalize($other, 'text/html', 'http://app.test'));
    }

    public function testAFatalErrorPhpPrintsWithStatus200IsAFailedPage(): void
    {
        $page = "<br />\n<b>Fatal error</b>:  Uncaught Error: Failed opening required 'x'\nStack trace:\n#0 {main}\n  thrown in <b>/app/server.php</b> on line <b>21</b><br />\n";
        $http = new MockHttpClient(static fn (string $method, string $url) => new MockResponse(
            str_ends_with($url, '/broken') ? $page : '<p>What a <b>Fatal error</b>: is</p>',
            ['response_headers' => ['Content-Type' => 'text/html']],
        ));
        $recorder = new BaselineRecorder($http, new ResponseNormalizer(), []);

        self::assertSame(500, $recorder->capture('http://app.test', '/broken')[0]->status);
        self::assertSame(200, $recorder->capture('http://app.test', '/glossary')[0]->status);
    }
}
