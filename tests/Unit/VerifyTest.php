<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Baseline\Difference;
use LaravelUpgrader\Verify\ChangeVerifier;
use LaravelUpgrader\Verify\VerifyResult;
use PHPUnit\Framework\TestCase;

final class VerifyTest extends TestCase
{
    public function testPackageChangesListMovesAdditionsAndRemovals(): void
    {
        self::assertSame(
            ['laravel/framework 10.48.20 → 12.40.0', 'laravel/ui removed (was 4.5.0)', 'symfony/clock added (7.3.0)'],
            ChangeVerifier::packageChanges(
                ['laravel/framework' => '10.48.20', 'laravel/ui' => '4.5.0', 'monolog/monolog' => '3.0.0'],
                ['laravel/framework' => '12.40.0', 'monolog/monolog' => '3.0.0', 'symfony/clock' => '7.3.0'],
            ),
        );
    }

    public function testReportSaysWhatBrokeAndWhatToReview(): void
    {
        $result = new VerifyResult('main', 'shift-123', '8.1', '8.3');
        $result->testsBefore = 10;
        $result->testsAfter = 9;
        $result->missingTests = ['Tests\\Feature\\A::b'];
        $result->differences = [
            new Difference(Difference::ERROR, 'server_error', '/orders', 'HTTP 200 → 500: server error after the upgrade.'),
            new Difference(Difference::WARNING, 'body_changed', '/about', 'Response body changed.', ['- old', '+ new']),
        ];
        $result->unstable = ['/dashboard'];

        $md = $result->markdown();

        self::assertTrue($result->broke());
        self::assertStringContainsString('**Something broke.**', $md);
        self::assertStringContainsString('1 test(s) no longer run', $md);
        self::assertStringContainsString(':x: `/orders`', $md);
        self::assertStringContainsString("- old\n  + new", $md);
        self::assertStringContainsString('already differ on the base: `/dashboard`', $md);
    }

    public function testAChangeThatDoesNotInstallComparesNothingElse(): void
    {
        $result = new VerifyResult('main', 'shift-123', '8.1', '8.3');
        $result->problems[] = 'composer install fails';
        $result->stoppedEarly = true;

        self::assertStringContainsString('were not compared: the change does not install', $result->markdown());
        self::assertStringNotContainsString('Same responses', $result->markdown());
    }
}
