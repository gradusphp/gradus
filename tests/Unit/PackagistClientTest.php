<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\PackagistClient;
use Gradus\Upgrade\GitWorkspace;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PackagistClientTest extends TestCase
{
    public function testALostAnswerIsAskedForAgain(): void
    {
        $asked = 0;
        $http = PackagistClient::create(new MockHttpClient(static function () use (&$asked) {
            return ++$asked < 3 ? new MockResponse('', ['error' => 'Idle timeout reached']) : new MockResponse('{"packages": []}');
        }), 0);

        self::assertSame(['packages' => []], $http->request('GET', 'https://repo.packagist.org/p2/a/b.json')->toArray());
        self::assertSame(3, $asked);
    }

    public function testANetworkThatStaysDownLeavesTheTreeReadyForTheResume(): void
    {
        $dir = sys_get_temp_dir() . '/lu-net-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $shell = new Shell();
        $shell->mustRun(['git', 'init', '-q'], $dir);
        file_put_contents("{$dir}/composer.json", "{}\n");
        file_put_contents("{$dir}/composer.lock", "{}\n");
        $git = new GitWorkspace($dir, $shell);
        $git->commit('start', ['composer.json', 'composer.lock']);
        file_put_contents("{$dir}/composer.json", "{\"new\": 1}\n");
        $runner = (new \ReflectionClass(UpgradeRunner::class))->newInstanceWithoutConstructor();
        foreach (['path' => $dir, 'shell' => $shell, 'git' => $git] as $name => $value) {
            (new \ReflectionProperty($runner, $name))->setValue($runner, $value);
        }

        $failed = (new \ReflectionMethod($runner, 'packagistSilent'))->invoke($runner, new TransportException('Idle timeout reached'));
        $left = trim($shell->run(['git', 'status', '--porcelain'], $dir)->output);
        $shell->run(['rm', '-rf', $dir], sys_get_temp_dir());

        self::assertSame('', $left);
        self::assertStringContainsString('--resume', $failed->getMessage());
        self::assertFalse($failed->fixable, 'no agent can fix a network');
    }
}
