<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;

/** Koel: the agent asked twice for a package Composer could not install, because nobody told it. */
final class AgentInstallRefusedTest extends TestCase
{
    public function testTheAgentReadsWhyThePackageDoesNotInstall(): void
    {
        $output = <<<'TXT'
              Problem 1
                - Root composer.json requires dms/phpunit-arraysubset-asserts ^0.5 -> satisfiable by dms/phpunit-arraysubset-asserts[v0.5.0].
                - dms/phpunit-arraysubset-asserts v0.5.0 requires phpunit/phpunit ^9.0 || ^10.0 -> found phpunit/phpunit[9.0.0, ..., 10.5.67] but it
            conflicts with your root composer.json require (^11.5.3).
            TXT;
        $why = UpgradeRunner::composerReason('dms/phpunit-arraysubset-asserts', $output);

        self::assertSame('dms/phpunit-arraysubset-asserts v0.5.0 requires phpunit/phpunit ^9.0 || ^10.0; it conflicts with your root composer.json require (^11.5.3)', $why);
        self::assertStringContainsString('Do not ask for it again', UpgradeRunner::notInstalled('dms/phpunit-arraysubset-asserts', $why));
    }

    public function testAnotherKindOfRefusalStillSaysSomething(): void
    {
        self::assertSame('Composer finds no set of packages with it', UpgradeRunner::composerReason('a/b', 'Something else went wrong'));
    }
}
