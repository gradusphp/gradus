<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\BaselineRecorder;
use Gradus\Baseline\DatabaseResets;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DatabaseResetsTest extends TestCase
{
    public function testAPageThatEmptiesTheDatabaseIsNotOpened(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-resets-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/app/Http", 0777, true);
        mkdir("{$dir}/routes");
        file_put_contents("{$dir}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        file_put_contents("{$dir}/app/Http/Command.php", <<<'PHP'
            <?php
            namespace App\Http;
            class Command {
                public function refreshSeed() { Artisan::call('migrate:refresh --seed'); }
                public function again() { return $this->wipe(); }
                private function wipe() { Artisan::call("db:wipe", ['--force' => true]); }
                public function clear() { Artisan::call('optimize:clear'); }
                public function logs() { Log::query()->truncate(); }
            }
            PHP);
        file_put_contents("{$dir}/routes/web.php", "<?php\nuse Database\\Seeders\\DevDemo;\nRoute::get('/demo', function () { \$s = new DevDemo(); \$s->run(); });\nRoute::get('/seed', fn () => Artisan::call('db:seed'));\nRoute::get('/fresh', function () { Artisan::call('migrate:fresh'); });\nRoute::get('/ping', fn () => 'migrate');\n");
        $routes = array_map(static fn (array $r) => new Route(['GET', 'HEAD'], $r[0], null, $r[1], [], null, true), [
            ['command/refresh-seed', 'App\Http\Command@refreshSeed'], ['again', 'App\Http\Command@again'], ['clear', 'App\Http\Command@clear'], ['logs', 'App\Http\Command@logs'], ['demo', 'Closure'], ['seed', 'Closure'], ['tools/fresh', 'Closure'], ['ping', 'Closure'], ['gone', 'App\Http\Gone@x'],
        ]);

        try {
            $resets = DatabaseResets::in($dir, $routes);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        self::assertSame(['command/refresh-seed' => 'migrate:refresh', 'again' => 'db:wipe', 'logs' => 'truncate', 'demo' => 'DevDemo', 'seed' => 'db:seed', 'tools/fresh' => 'migrate:fresh'], $resets);

        $opened = [];
        $recorder = new BaselineRecorder(new MockHttpClient(static function (string $method, string $url) use (&$opened) {
            $opened[] = parse_url($url, PHP_URL_PATH);

            return new MockResponse('ok');
        }), new ResponseNormalizer());
        $recorder->databaseResets = $resets;
        $baseline = $recorder->record($routes, 'http://app.test', '10.0');

        self::assertSame(['/clear', '/ping', '/gone'], $opened);
        self::assertContains('/again: empties or refills the database (db:wipe)', $baseline->skipped);

        $opened = [];
        $recorder->leftOut = ['/ping' => 'signs the test user out'];
        self::assertContains('/ping: signs the test user out', $recorder->record($routes, 'http://app.test', '10.0')->skipped);
        self::assertSame(['/clear', '/gone'], $opened);
    }
}
