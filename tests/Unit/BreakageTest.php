<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Breakage;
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

    public function testASignInThatWorksAgainIsProgressEvenIfPagesBehindItShowProblems(): void
    {
        $locked = new Breakage([], [], ['/login' => 'Signing in no longer works: HTTP 500']);
        $in = new Breakage([], [], ['/a' => 'HTTP 200 → 404.', '/b' => 'HTTP 200 → 500']);

        self::assertTrue($in->isProgressSince($locked, 0));
        self::assertSame([], $in->newSince($locked));
        self::assertFalse((new Breakage(['A::a' => 'Error: x'], [], ['/a' => 'x']))->isProgressSince($locked, 0), 'a test that broke is new all the same');
        self::assertFalse($locked->isProgressSince($locked, 0));
        self::assertFalse($locked->isProgressSince($in, 0), 'and losing the sign-in is no progress');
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

    public function testASuiteStoppingOnAnotherErrorMovedOn(): void
    {
        // Seen on BookStack 8 → 12: the agent fixed TestCase::createTestResponse(), the suite then stopped on a provider.
        $first = new Breakage(suiteError: "The test suite did not run:\nPHP Fatal error:  Declaration of Tests\\TestCase::createTestResponse(\$response) must be compatible with ...\n");
        $next = new Breakage(suiteError: "The test suite did not run:\n\n  In ExternalBaseUserProvider.php line 9:\n\n    Class BookStack\\Auth\\Access\\ExternalBaseUserProvider contains 1 abstract method\n\nPHP Fatal error:  Class BookStack\\Auth\\Access\\ExternalBaseUserProvider contains 1 abstract method and must therefore be declared abstract in /x/app/A.php on line 9\n");

        self::assertSame([], $next->newSince($first));
        self::assertArrayHasKey('suite:the whole suite', $next->movedSince($first));
        self::assertSame([], $first->movedSince($first), 'the same error again is no move');
        self::assertStringStartsWith('The test suite no longer starts: PHP Fatal error:  Class BookStack', $next->causes()[0]['cause'], 'the agent is told the error itself, not PHPUnit\'s heading');
    }
}
