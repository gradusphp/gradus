<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Decision\DecisionCatalog;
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
    }

    public function testAnotherKindOfRefusalStillSaysSomething(): void
    {
        self::assertSame('Composer finds no set of packages with it', UpgradeRunner::composerReason('a/b', 'Something else went wrong'));
    }

    public function testTheAnswerNoLongerSaysThePackageIsInstalled(): void
    {
        $option = (new DecisionCatalog())->fromAgent(['title' => 'array subset?', 'problem' => 'p', 'options' => ['require a/b — the assertions stay'], 'recommended' => 1, 'why' => ''], 'Claude Code')->options[0];
        $hint = $option->actions[1][1];
        self::assertSame($hint, UpgradeRunner::decisionHint($hint, [], 'Laravel 9 → 10'));

        $told = UpgradeRunner::decisionHint($hint, ['a/b' => 'it has no release for Laravel 10'], 'Laravel 9 → 10');
        self::assertStringNotContainsString('has installed', $told);
        self::assertStringContainsString('a/b could not be installed in the step Laravel 9 → 10: it has no release for Laravel 10. In that step do not ask for it again', $told);
        self::assertSame([$told], UpgradeRunner::currentHints([$told], []));
        $now = UpgradeRunner::currentHints([$told], ['a/b' => '1.0.0'])[0];
        self::assertStringEndsWith('Implement this choice (a/b is installed now.)', $now);
    }
}
