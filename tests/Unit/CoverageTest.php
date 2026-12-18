<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\Baseline;
use Gradus\Baseline\Coverage;
use Gradus\Baseline\ResponseNormalizer;
use Gradus\Baseline\Snapshot;
use PHPUnit\Framework\TestCase;

final class CoverageTest extends TestCase
{
    /** @param array<int, int> $statuses status => how many pages */
    private static function coverage(array $statuses): Coverage
    {
        $snapshots = [];
        foreach ($statuses as $status => $many) {
            for ($i = 0; $i < $many; $i++) {
                $snapshots["/{$status}/{$i}"] = new Snapshot("/{$status}/{$i}", $status, null, null, '');
            }
        }

        return Coverage::of(new Baseline('2026-12-18', 'http://127.0.0.1', null, [], $snapshots, [], []));
    }

    public function testPagesThatShowNothingMakeAWeakBaseline(): void
    {
        $weak = self::coverage([200 => 25, 302 => 40, 404 => 19]);
        self::assertTrue($weak->isWeak());
        self::assertSame('25 of 84 recorded pages showed their content (40 redirected, 19 not found)', $weak->describe());
        self::assertStringContainsString('only redirect', $weak->advice());

        self::assertFalse(self::coverage([200 => 189, 302 => 30, 404 => 1])->isWeak());
        self::assertTrue(self::coverage([])->isWeak());
    }

    public function testAnErrorPageIsKeptAsItsMessage(): void
    {
        $page = '<html><head><title>Undefined variable $x</title></head>' . str_repeat('<pre>frame</pre>', 1000);

        self::assertSame("<title>Undefined variable \$x</title>\n", ResponseNormalizer::errorPage($page, 500));
        self::assertSame($page, ResponseNormalizer::errorPage($page, 200));
        self::assertSame('{"message":"x"}', ResponseNormalizer::errorPage('{"message":"x"}', 500));
    }

    public function testTheAdviceFollowsTheLargestGroup(): void
    {
        self::assertStringContainsString('--sign-in-as', self::coverage([200 => 5, 404 => 60])->advice());
        self::assertStringContainsString('database', self::coverage([200 => 5, 500 => 60, 302 => 3])->advice());
        self::assertStringContainsString('permissions', self::coverage([200 => 5, 403 => 60])->advice());
    }
}
