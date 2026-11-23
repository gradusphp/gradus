<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Upgrade\Breakage;
use PHPUnit\Framework\TestCase;

final class BreakageTest extends TestCase
{
    public function testFewerProblemsAndNoneNewIsProgress(): void
    {
        $before = new Breakage(['A::a' => 'Error: x', 'A::b' => 'Error: x', 'B::c' => 'Error: y'], [], ['/home' => 'HTTP 200 → 500']);
        $fewer = new Breakage(['B::c' => 'Error: y'], [], ['/home' => 'HTTP 200 → 500']);
        $traded = new Breakage(['B::c' => 'Error: y', 'C::d' => 'Error: z']);

        self::assertTrue($fewer->isProgressSince($before, 100));
        self::assertFalse($traded->isProgressSince($before, 100), 'a new failure is never progress, even with fewer problems');
        self::assertSame(['test:C::d'], $traded->newSince($before));
        self::assertFalse($before->isProgressSince($before, 100));
    }

    public function testFixingASuiteThatDidNotStartIsProgressEvenIfFailuresShowUp(): void
    {
        $broken = new Breakage([], [], [], [], 'PHP Fatal error: Declaration of Tests\TestCase::setUp() must be compatible');
        $runs = new Breakage(['A::a' => 'Error: x', 'A::b' => 'Error: x']);

        self::assertTrue($runs->isProgressSince($broken, 50));
        self::assertSame([], $runs->newSince($broken), 'the failures the broken suite hid are not new');
        self::assertStringContainsString('no longer starts', $broken->causes()[0]['cause']);
    }

    public function testProblemsAreGroupedByCauseBiggestFirst(): void
    {
        $b = new Breakage([
            'A::a' => 'Error: Call to undefined method Laravel\Passport\Passport::ignoreMigrations()',
            'A::b' => 'Error: Call to undefined method Laravel\Passport\Passport::ignoreMigrations()',
            'B::c' => 'Illuminate\Database\QueryException: table "media" already exists (SQL: create table "media" …)',
            'C::d' => 'Failed asserting that 3 is identical to 4.',
            'C::e' => 'Failed asserting that 7 is identical to 9.',
            'C::f' => 'Failed asserting that 1 is identical to 2.',
        ], [], ['/contacts' => 'HTTP 200 → 500 at /Users/x/app/Http/Kernel.php:21'], ['Livewire 2 → 3' => ['app/Http/Livewire/Foo.php:12']]);

        $causes = $b->causes();

        self::assertSame('Failed asserting that N is identical to N.', $causes[0]['cause']);
        self::assertCount(3, $causes[0]['items']);
        self::assertSame(['A::a', 'A::b'], $causes[1]['items']);
        self::assertContains('Livewire 2 → 3: code still on the removed API', array_column($causes, 'cause'));
        self::assertContains('page /contacts', array_merge(...array_column($causes, 'items')));

        $classes = (new Breakage(['X::a' => 'Error: Class "PragmaRX\\Countries\\Facade" not found', 'X::b' => 'Error: Class "Foo\\Bar" not found']))->causes();
        self::assertCount(2, $classes, 'a missing class is its own cause');
    }

    public function testAnErrorThatMovedOnIsNotTheSameProblem(): void
    {
        $before = new Breakage([], [], ['/bills/1' => 'HTTP 200 → 500: Target class [image] does not exist.']);
        $after = new Breakage([], [], ['/bills/1' => 'HTTP 200 → 500: Call to undefined method ImageManager::make()']);

        self::assertFalse($after->isProgressSince($before, 10));
        self::assertSame([], $after->newSince($before));
        self::assertArrayHasKey('page:/bills/1', $after->movedSince($before));
        self::assertSame([], $before->movedSince($before));
    }
}
