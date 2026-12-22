<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\AppServer;
use PHPUnit\Framework\TestCase;

final class AppServerTest extends TestCase
{
    public function testAnAppThatWritesALotToItsOutputKeepsAnswering(): void
    {
        $dir = sys_get_temp_dir() . '/lu-server-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/public", 0777, true);
        file_put_contents("{$dir}/public/index.php", "<?php file_put_contents('php://stderr', str_repeat('log line ', 20000)); echo 'ok';");
        $server = new AppServer($dir, PHP_BINARY, AppServer::portFor('http://127.0.0.1'));
        try {
            $url = $server->start();
            $context = stream_context_create(['http' => ['timeout' => 5]]);
            for ($i = 0; $i < 3; $i++) {
                self::assertSame('ok', @file_get_contents($url . '/', false, $context), "request {$i}: more than a pipe holds was written");
            }
        } finally {
            $server->stop();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testAnAppWithIndexInItsRootIsNotSentToTheOneMissingFromPublic(): void
    {
        $dir = sys_get_temp_dir() . '/lu-server-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/public", 0777, true);
        file_put_contents("{$dir}/index.php", "<?php echo 'app ' . \$_SERVER['REQUEST_URI'];");
        file_put_contents("{$dir}/server.php", "<?php require_once __DIR__.'/public/index.php';");
        $server = new AppServer($dir, PHP_BINARY, AppServer::portFor('http://127.0.0.1'));
        try {
            self::assertSame('app /add-post', @file_get_contents($server->start() . '/add-post'));
        } finally {
            $server->stop();
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
