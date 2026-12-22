<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\CarbonWeekRule;
use Gradus\Upgrade\Rule\PassportGuardRule;
use Gradus\Upgrade\Rule\RuleOutcome;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class CarbonWeekRuleTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-week-' . bin2hex(random_bytes(4));
        $lang = "{$this->dir}/vendor/nesbot/carbon/src/Carbon/Lang";
        foreach (["{$this->dir}/app", "{$this->dir}/config", "{$this->dir}/resources/views", "{$this->dir}/lang/en", $lang] as $folder) {
            mkdir($folder, 0777, true);
        }
        file_put_contents("{$lang}/en.php", "<?php return ['first_day_of_week' => 1];");
        file_put_contents("{$lang}/pt.php", "<?php return ['first_day_of_week' => 1];");
        file_put_contents("{$lang}/pt_BR.php", "<?php return array_replace_recursive(require __DIR__.'/pt.php', ['first_day_of_week' => 0]);");
        file_put_contents("{$lang}/ar.php", "<?php return ['first_day_of_week' => 6];");
        file_put_contents("{$lang}/ar_XX.php", "<?php return require __DIR__.'/ar.php';");
        file_put_contents("{$this->dir}/app/Stats.php", "<?php\nclass Stats {\n    function a() { return [now()->startOfWeek(), now()?->endOfWeek( ), now()->startOf('week'), now()->startOfWeek(3), \$this->startOfWeek(), now()->startOf('month')]; }\n}\n");
        file_put_contents("{$this->dir}/resources/views/a.blade.php", '{{ now()->startOfWeek()->format("d") }} <script>moment().startOf("week")</script>');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function week(): RuleOutcome
    {
        $step = new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '10', '12', ''), [11, 12], '8.2', '8.2', ['nesbot/carbon' => '2.72.0'], ['nesbot/carbon' => '3.8.0']);
        self::assertTrue((new CarbonWeekRule())->appliesTo($step));

        return (new CarbonWeekRule())->apply($this->dir, $step);
    }

    public function testAnAppInLanguagesThatStartOnMondayStaysAsItIs(): void
    {
        self::assertSame([], $this->week()->changedFiles);
    }

    public function testALanguageThatStartsOnAnotherDayKeepsMonday(): void
    {
        file_put_contents("{$this->dir}/config/app.php", "<?php return [\n    'locale' => env('APP_LOCALE', 'pt-BR'),\n];");
        $outcome = $this->week();

        self::assertSame(['app/Stats.php', 'resources/views/a.blade.php'], $outcome->changedFiles);
        self::assertStringContainsString('pt-BR', $outcome->notes[0]);
        self::assertStringContainsString('[now()->startOfWeek(\\Carbon\\Carbon::MONDAY), now()?->endOfWeek(\\Carbon\\Carbon::SUNDAY), now()->startOf(\'week\', \\Carbon\\Carbon::MONDAY), now()->startOfWeek(3), $this->startOfWeek(), now()->startOf(\'month\')]', (string) file_get_contents("{$this->dir}/app/Stats.php"));
        self::assertStringContainsString('moment().startOf("week")', (string) file_get_contents("{$this->dir}/resources/views/a.blade.php"));
        self::assertSame([], $this->week()->changedFiles, 'once');
    }

    public function testARegionalFileTakesTheDayOfItsLanguage(): void
    {
        mkdir("{$this->dir}/lang/ar_XX");
        self::assertCount(2, $this->week()->changedFiles);
    }

    public function testTheDayTheAppHadSet(): void
    {
        file_put_contents("{$this->dir}/app/Provider.php", "<?php\nclass Provider {\n    function boot() {\n        Carbon::setWeekStartsAt(Carbon::SATURDAY);\n        Carbon::setWeekEndsAt(5);\n        b();\n    }\n}\n");
        $outcome = $this->week();

        self::assertContains('app/Provider.php', $outcome->changedFiles);
        self::assertSame("<?php\nclass Provider {\n    function boot() {\n        b();\n    }\n}\n", file_get_contents("{$this->dir}/app/Provider.php"));
        self::assertStringContainsString('startOfWeek(\\Carbon\\Carbon::SATURDAY), now()?->endOfWeek(\\Carbon\\Carbon::FRIDAY)', (string) file_get_contents("{$this->dir}/app/Stats.php"));
        self::assertCount(1, $outcome->notes);
    }

    public function testADayDecidedAtRunTimeIsLeftToThePerson(): void
    {
        file_put_contents("{$this->dir}/app/Provider.php", "<?php\nCarbon::setWeekStartsAt(config('x'));\n");
        $outcome = $this->week();

        self::assertSame([], $outcome->changedFiles);
        self::assertStringContainsString('app/Provider.php:2', $outcome->notes[0]);
    }

    public function testPassportsPagesKeepTheDefaultGuard(): void
    {
        $step = new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '9', '12', ''), [10, 11, 12], '8.2', '8.2', ['laravel/passport' => 'v11.0.1'], ['laravel/passport' => 'v12.4.3']);
        $rule = new PassportGuardRule();
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(new StepContext($step->step, [12], '8.2', '8.2', ['laravel/passport' => 'v11.10.6'], ['laravel/passport' => 'v12.4.3'])));

        file_put_contents("{$this->dir}/config/auth.php", "<?php return [\n    'defaults' => [\n        'guard' => 'web',\n    ],\n];");
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles);

        file_put_contents("{$this->dir}/config/auth.php", "<?php return [\n    'defaults' => [\n        'guard' => 'admin',\n    ],\n];");
        self::assertSame(['config/passport.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame(['guard' => null], require "{$this->dir}/config/passport.php");
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'once');

        file_put_contents("{$this->dir}/config/passport.php", "<?php\n\nreturn [\n    'private_key' => 'k',\n];\n");
        self::assertSame(['config/passport.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertStringContainsString("'guard' => null,\n    'private_key'", (string) file_get_contents("{$this->dir}/config/passport.php"));
    }
}
