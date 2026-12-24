<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\ArrayFirstLastRule;
use Gradus\Upgrade\Rule\BladeVueEventsRule;
use Gradus\Upgrade\Rule\CurrentPasswordValidationRule;
use Gradus\Upgrade\Rule\OrderedUuidsRule;
use Gradus\Upgrade\Rule\PaginationViewNamesRule;
use Gradus\Upgrade\Rule\PostgresSearchPathRule;
use Gradus\Upgrade\Rule\PublicPathBindingRule;
use Gradus\Upgrade\Rule\UlidAndRedirectHomeRule;
use Gradus\Upgrade\Rule\UnsignedFloatColumnsRule;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

/** Rules from the Laravel 9–13 upgrade guides: each one-to-one, keeping the app's behavior. */
final class GuideRulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-guide-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function file(string $relative, string $code): void
    {
        @mkdir(dirname("{$this->dir}/{$relative}"), 0777, true);
        file_put_contents("{$this->dir}/{$relative}", $code);
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents("{$this->dir}/{$relative}");
    }

    private static function step(int $from, int $to, string $phpBefore = '8.3', string $phpAfter = '8.3'): StepContext
    {
        return new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, (string) $from, (string) $to, ''), range($from + 1, $to), $phpBefore, $phpAfter);
    }

    public function testVueEventsAreEscapedButBladeDirectivesStay(): void
    {
        $this->file('resources/views/form.blade.php', "<option @selected(\$a)>A</option>\n<my-list @selected=\"onSelect\" @checked = 'x' @@disabled=\"y\"></my-list>\n<p>mail@selected=\"no\"</p>\n");
        $rule = new BladeVueEventsRule();
        self::assertTrue($rule->appliesTo(self::step(8, 9)));

        self::assertSame(['resources/views/form.blade.php'], $rule->apply($this->dir, self::step(8, 9))->changedFiles);
        self::assertSame("<option @selected(\$a)>A</option>\n<my-list @@selected=\"onSelect\" @@checked = 'x' @@disabled=\"y\"></my-list>\n<p>mail@selected=\"no\"</p>\n", $this->read('resources/views/form.blade.php'));
    }

    public function testThePasswordRuleIsCurrentPasswordOnlyInRuleLists(): void
    {
        $this->file('app/Http/Requests/ChangePassword.php', <<<'PHP'
            <?php
            class ChangePassword {
                public function rules() {
                    return [
                        'old' => 'required|password:api',
                        'again' => ['required', 'password'],
                        'password' => 'required|confirmed|min:8',
                        'type' => 'password',
                        'mode' => 'required|in:password,code',
                    ];
                }
                public function field() { return ['name' => 'secret', 'type' => 'password']; }
            }
            PHP);
        (new CurrentPasswordValidationRule())->apply($this->dir, self::step(8, 9));

        $code = $this->read('app/Http/Requests/ChangePassword.php');
        self::assertStringContainsString("'old' => 'required|current_password:api'", $code);
        self::assertStringContainsString("'again' => ['required', 'current_password']", $code);
        self::assertStringContainsString("'password' => 'required|confirmed|min:8'", $code);
        self::assertStringContainsString("'type' => 'password',", $code);
        self::assertStringContainsString("'required|in:password,code'", $code);
        self::assertStringContainsString("['name' => 'secret', 'type' => 'password']", $code);
    }

    public function testPostgresSchemaIsSearchPath(): void
    {
        $this->file('config/database.php', "<?php\nreturn ['connections' => [\n    'pgsql' => ['driver' => 'pgsql', 'schema' => 'app'],\n    'other' => ['driver' => 'pgsql', 'schema' => 'x', 'search_path' => 'y'],\n    'mysql' => ['driver' => 'mysql', 'schema' => 'z'],\n]];\n");
        (new PostgresSearchPathRule())->apply($this->dir, self::step(8, 9));

        $code = $this->read('config/database.php');
        self::assertStringContainsString("'pgsql' => ['driver' => 'pgsql', 'search_path' => 'app']", $code);
        self::assertStringContainsString("'schema' => 'x', 'search_path' => 'y'", $code);
        self::assertStringContainsString("'driver' => 'mysql', 'schema' => 'z'", $code);
    }

    public function testAPublicPathBindingBecomesUsePublicPath(): void
    {
        $this->file('app/Providers/AppServiceProvider.php', <<<'PHP'
            <?php
            class AppServiceProvider {
                public function register() {
                    $this->app->bind('path.public', function () {
                        return base_path('public_html');
                    });
                    app()->instance('path.public', __DIR__ . '/../../web');
                    $this->app->singleton('path.public', fn ($app) => $app->basePath('x'));
                }
            }
            PHP);
        $outcome = (new PublicPathBindingRule())->apply($this->dir, self::step(9, 10));

        $code = $this->read('app/Providers/AppServiceProvider.php');
        self::assertStringContainsString("\$this->app->usePublicPath(base_path('public_html'));", $code);
        self::assertStringContainsString("app()->usePublicPath(__DIR__ . '/../../web');", $code);
        self::assertStringContainsString("singleton('path.public'", $code, 'a closure using its arguments is listed, not rewritten');
        self::assertCount(1, $outcome->notes);
    }

    public function testUlidKeepsItsColumnNameAndRedirectHomeIsTheHomeRoute(): void
    {
        $this->file('database/migrations/2023_create_orders.php', "<?php\nSchema::create('orders', function (\$table) {\n    \$table->ulid();\n    \$table->ulid('code');\n});\n");
        $this->file('app/Http/Controllers/Back.php', "<?php\nuse Illuminate\\Support\\Facades\\Redirect;\nclass Back {\n    public function a() { return Redirect::home(); }\n    public function b() { return redirect()->home(301); }\n    public function c(\$r) { return \$r->home(); }\n}\n");
        (new UlidAndRedirectHomeRule())->apply($this->dir, self::step(9, 10));

        self::assertStringContainsString("\$table->ulid('uuid');\n    \$table->ulid('code');", $this->read('database/migrations/2023_create_orders.php'));
        $code = $this->read('app/Http/Controllers/Back.php');
        self::assertStringContainsString("return Redirect::route('home');", $code);
        self::assertStringContainsString("return redirect()->route('home', [], 301);", $code);
        self::assertStringContainsString('return $r->home();', $code, 'an unknown object is not touched');
    }

    public function testUnsignedFloatColumnsBecomeTheTypeWithUnsigned(): void
    {
        $this->file('database/migrations/2020_create_products.php', "<?php\nSchema::create('products', function (\$table) {\n    \$table->unsignedDecimal('price', 8, 2)->nullable();\n    \$table->unsignedDouble('weight', 10, 3);\n    \$table->unsignedFloat('ratio');\n});\n");
        $outcome = (new UnsignedFloatColumnsRule())->apply($this->dir, self::step(10, 11));

        $code = $this->read('database/migrations/2020_create_products.php');
        self::assertStringContainsString("\$table->decimal('price', 8, 2)->unsigned()->nullable();", $code);
        self::assertStringContainsString("\$table->double('weight')->unsigned();", $code);
        self::assertStringContainsString("\$table->float('ratio')->unsigned();", $code);
        self::assertStringContainsString('2020_create_products.php:4', $outcome->notes[0]);
    }

    public function testModelsKeepOrderedUuidV4Keys(): void
    {
        $this->file('app/Models/Order.php', "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;\nclass Order { use HasUuids; }\n");
        $this->file('app/Models/Event.php', "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Concerns\\HasVersion7Uuids;\nclass Event { use HasVersion7Uuids; }\n");
        $this->file('app/Models/Log.php', "<?php\nnamespace App\\Models;\nclass Log { use \\Illuminate\\Database\\Eloquent\\Concerns\\HasUuids; }\n");
        $rule = new OrderedUuidsRule();
        $rule->apply($this->dir, self::step(11, 12));

        self::assertStringContainsString("use Illuminate\\Database\\Eloquent\\Concerns\\HasVersion4Uuids as HasUuids;\nclass Order { use HasUuids; }", $this->read('app/Models/Order.php'));
        self::assertStringContainsString("use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids as HasVersion7Uuids;", $this->read('app/Models/Event.php'));
        self::assertStringContainsString("use \\Illuminate\\Database\\Eloquent\\Concerns\\HasVersion4Uuids;", $this->read('app/Models/Log.php'));
        self::assertSame([], $rule->apply($this->dir, self::step(11, 12))->changedFiles, 'applied once');
    }

    public function testTheEagerLimitTraitLeavesTheModels(): void
    {
        $head = "<?php\nnamespace App\\Models;\nuse Staudenmeir\\EloquentEagerLimit\\HasEagerLimit;\n";
        $this->file('app/Models/Flat.php', $head . "class Flat\n{\n    use HasEagerLimit;\n    public \$a;\n}\n");
        $this->file('app/Models/House.php', $head . "class House\n{\n    use HasFactory, HasEagerLimit;\n}\n");
        $rule = new \Gradus\Upgrade\Rule\EagerLimitRule();
        $step = new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '10', '12', ''), [11, 12], '8.2', '8.2', ['staudenmeir/eloquent-eager-limit' => 'v1.8.3'], []);
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(self::step(10, 12)), 'not installed');

        self::assertCount(2, $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame("<?php\nnamespace App\\Models;\nclass Flat\n{\n    public \$a;\n}\n", $this->read('app/Models/Flat.php'));
        self::assertSame("<?php\nnamespace App\\Models;\nclass House\n{\n    use HasFactory;\n}\n", $this->read('app/Models/House.php'));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'applied once');
    }

    public function testTheAppsOwnProviderFolderIsFound(): void
    {
        $this->file('config/app.php', "<?php return ['providers' => [App\\Base\\Providers\\AppServiceProvider::class]];\n");
        $this->file('app/Other/AppServiceProvider.php', "<?php\nnamespace App\\Other;\nclass AppServiceProvider { function boot() {} }\n");
        $this->file('app/Base/Providers/AppServiceProvider.php', "<?php\nnamespace App\\Base\\Providers;\nclass AppServiceProvider { function boot() {} }\n");

        self::assertSame('app/Base/Providers/AppServiceProvider.php', \Gradus\Upgrade\Rule\ProviderBoot::file($this->dir));
        self::assertTrue(\Gradus\Upgrade\Rule\ProviderBoot::prepend($this->dir, 'Why.', 'x();'));
        self::assertStringContainsString("// Why.\n        x();", $this->read('app/Base/Providers/AppServiceProvider.php'));
    }

    public function testArrayFirstAndLastHelpersBecomeArrCalls(): void
    {
        $this->file('app/Services/Pick.php', "<?php\nnamespace App\\Services;\nclass Pick {\n    public function a(\$u) { return array_first(\$u, fn (\$x) => \$x->active, 'none'); }\n    public function b(\$u) { return array_last(\$u); }\n    public function c(\$u) { return \\Other\\array_first(\$u); }\n}\n");
        $this->file('resources/views/list.blade.php', "{{ array_first(\$items) }} {{ \$obj->array_first(1) }}\n");
        $rule = new ArrayFirstLastRule();
        self::assertTrue($rule->appliesTo(self::step(12, 13)));
        self::assertTrue($rule->appliesTo(new StepContext(new UpgradeStep(UpgradeStep::PHP, '8.4', '8.5', ''), [], '8.4', '8.5')));

        $rule->apply($this->dir, self::step(12, 13));

        $code = $this->read('app/Services/Pick.php');
        self::assertStringContainsString("return \\Illuminate\\Support\\Arr::first(\$u, fn (\$x) => \$x->active, 'none');", $code);
        self::assertStringContainsString('return \Illuminate\Support\Arr::last($u);', $code);
        self::assertStringContainsString('\Other\array_first($u)', $code);
        self::assertSame("{{ \\Illuminate\\Support\\Arr::first(\$items) }} {{ \$obj->array_first(1) }}\n", $this->read('resources/views/list.blade.php'));
    }

    public function testAnAppDeclaringItsOwnArrayFirstIsListed(): void
    {
        $this->file('app/helpers.php', "<?php\nfunction array_first(\$a, \$c = null) { return 1; }\n");
        $this->file('app/Uses.php', "<?php\narray_first([1]);\n");
        $outcome = (new ArrayFirstLastRule())->apply($this->dir, self::step(12, 13));

        self::assertSame([], $outcome->changedFiles);
        self::assertStringContainsString('declares its own array_first()', $outcome->notes[0]);
    }

    public function testPaginationViewsAreRenamedAndPublishedCopiesKept(): void
    {
        $this->file('app/Providers/AppServiceProvider.php', "<?php\nPaginator::defaultView('pagination::default');\nPaginator::defaultSimpleView(\"pagination::simple-default\");\n");
        $this->file('resources/views/vendor/pagination/default.blade.php', '<nav class="custom"></nav>');
        $this->file('resources/views/list.blade.php', "{{ \$items->links('pagination::default') }}\n");
        $outcome = (new PaginationViewNamesRule())->apply($this->dir, self::step(12, 13));

        self::assertStringContainsString("'pagination::bootstrap-3'", $this->read('app/Providers/AppServiceProvider.php'));
        self::assertStringContainsString('"pagination::simple-bootstrap-3"', $this->read('app/Providers/AppServiceProvider.php'));
        self::assertStringContainsString("links('pagination::bootstrap-3')", $this->read('resources/views/list.blade.php'));
        self::assertSame('<nav class="custom"></nav>', $this->read('resources/views/vendor/pagination/bootstrap-3.blade.php'));
        self::assertContains('resources/views/vendor/pagination/bootstrap-3.blade.php', $outcome->changedFiles);
    }

    public function testInterventionImageKeepsItsNameUnderLaravelThirteen(): void
    {
        $rule = new \Gradus\Upgrade\Rule\InterventionImageBindingRule();
        $step = static fn (array $locked) => new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '12', '13', ''), [13], '8.4', '8.4', $locked, $locked);
        self::assertFalse($rule->appliesTo($step(['laravel/framework' => 'v13.49.0'])));
        self::assertTrue($rule->appliesTo($step(['intervention/image' => '2.7.2'])));

        $head = "<?php\nnamespace App\\Providers;\nuse Illuminate\\Support\\ServiceProvider;\nclass AppServiceProvider extends ServiceProvider\n{\n";
        $this->file('app/Providers/AppServiceProvider.php', $head . "    public function register() {}\n}\n");
        $rule->apply($this->dir, $step(['intervention/image' => '2.7.2']));
        $code = $this->read('app/Providers/AppServiceProvider.php');
        self::assertStringContainsString("    public function boot()\n    {\n        // 'image' stays", $code, 'boot() is written when the provider has none');
        self::assertStringContainsString("removeDeferredServices(['image']);\n    }\n}\n", $code);

        $facade = 'vendor/intervention/image-laravel/src/Facades/Image.php';
        $locked = ['intervention/image' => '3.11.0', 'intervention/image-laravel' => '1.5.9'];
        $this->file('app/Providers/AppServiceProvider.php', $head . "    public function boot(): void {}\n}\n");
        $this->file($facade, "<?php class Image { public const BINDING = 'intervention.image'; }");
        self::assertSame([], $rule->apply($this->dir, $step($locked))->changedFiles, 'the newer releases have a name of their own');
        $this->file($facade, "<?php class Image { public const BINDING = 'image'; }");
        self::assertSame(['app/Providers/AppServiceProvider.php'], $rule->apply($this->dir, $step($locked))->changedFiles);
    }
}
