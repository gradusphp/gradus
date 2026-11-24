<?php

declare(strict_types=1);

namespace Lockstep\Tests\Unit;

use Lockstep\Console\Activity;
use Lockstep\Console\ProgressParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

final class ActivityTest extends TestCase
{
    public function testDescribesCommandsInPlainWords(): void
    {
        self::assertSame('Running the tests', Activity::describe("'/opt/homebrew/opt/php@8.3/bin/php' '-d' 'memory_limit=-1' 'vendor/bin/phpunit' '--log-junit=x.xml'"));
        self::assertSame('artisan migrate', Activity::describe("'/usr/bin/php8.3' 'artisan' 'migrate' '--force'"));
        self::assertSame('composer update', Activity::describe("'composer' 'update' '-W' '--no-interaction'"));
        self::assertSame('Rector process', Activity::describe("'php' 'vendor/bin/rector' 'process' '--dry-run'"));
    }

    public function testReadsPercentagesFromPhpunitAndComposer(): void
    {
        $parser = new ProgressParser();
        self::assertSame(39, $parser->feed('...............................................................  60 / 151 ( 39%)'));
        self::assertNull($parser->feed('Time: 00:04.696, Memory: 20.00 MB'));
        self::assertSame(0, $parser->feed('Package operations: 1 install, 2 updates, 1 removal'));
        self::assertSame(25, $parser->feed('  - Upgrading laravel/framework (v10.48.20 => v11.31.0)'));
        self::assertSame(50, $parser->feed('  - Removing doctrine/dbal (3.9.0)'));
    }

    public function testVerboseOutputListsTheCommandAndKeepsPrivateOutputOut(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERY_VERBOSE);
        Activity::configure($output);
        Activity::run(new Process([PHP_BINARY, '-r', 'echo getenv("LOCKSTEP_TEST_SECRET"), "\n";'], null, ['LOCKSTEP_TEST_SECRET' => 'secret-password']), 'Preparing the test user', private: true);
        Activity::run(new Process([PHP_BINARY, '-r', 'echo "public line\n";']));
        $text = $output->fetch();
        Activity::configure(new \Symfony\Component\Console\Output\NullOutput());

        self::assertStringContainsString('$ ', $text);
        self::assertStringContainsString('exit 0', $text);
        self::assertStringNotContainsString('secret-password', $text);
        self::assertStringContainsString('public line', $text);
    }
}
