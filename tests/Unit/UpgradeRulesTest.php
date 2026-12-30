<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\PackageReplacement;
use Gradus\Upgrade\Rule\CarbonDiffInRule;
use Gradus\Upgrade\Rule\LaravelExcel4Rule;
use Gradus\Upgrade\Rule\InterventionImageCacheRule;
use Gradus\Upgrade\Rule\LaravelNineBuiltinMiddlewareRule;
use Gradus\Upgrade\Rule\DispatchNowRule;
use Gradus\Upgrade\Rule\PackageNamespaceRule;
use Gradus\Upgrade\Rule\PassportMigrationsRule;
use Gradus\Upgrade\Rule\RawExpressionQueriesRule;
use Gradus\Upgrade\Rule\PdoMysqlConstantsRule;
use Gradus\Upgrade\Rule\PhpUnitAttributesRule;
use Gradus\Upgrade\Rule\TranslationKeysRule;
use Gradus\Upgrade\Rule\ContractMethodsRule;
use Gradus\Upgrade\Rule\VendorMethodParametersRule;
use Gradus\Upgrade\Rule\VendorReturnTypesRule;
use Gradus\Upgrade\StepContext;
use Gradus\Upgrade\TestRun;
use PHPUnit\Framework\TestCase;

final class UpgradeRulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-rules-' . bin2hex(random_bytes(4));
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

    private static function laravelStep(int $from, int $to, array $before = [], array $after = []): StepContext
    {
        return new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, (string) $from, (string) $to, ''), range($from + 1, $to), '8.3', '8.3', $before, $after);
    }

    public function testCarbonDiffInKeepsCarbon2Results(): void
    {
        $this->file('app/Service.php', <<<'PHP'
            <?php
            class Service {
                public function f($a, $b, $c) {
                    $days = $a->diffInDays($b);
                    $cast = (int) $a->diffInDays($b);
                    $guarded = $a->gt($b) ? 0 : (int) $a->diffInDays($b);
                    $signed = $a->diffInDays($b, false);
                    $abs = abs($a->diffInHours($c));
                    $done = (int) abs($a->diffInMinutes($c));
                    $nested = \Carbon\Carbon::parse($c->start)->diffInDays(\Carbon\Carbon::now());
                    $label = "{$a->diffInDays($b)} days";
                }
            }
            PHP);

        $rule = new CarbonDiffInRule();
        self::assertTrue($rule->appliesTo(self::laravelStep(10, 12)));
        self::assertFalse($rule->appliesTo(self::laravelStep(10, 11)));
        $outcome = $rule->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['app/Service.php'], $outcome->changedFiles);
        $code = $this->read('app/Service.php');
        self::assertStringContainsString('$days = (int) abs($a->diffInDays($b));', $code);
        self::assertStringContainsString('$cast = (int) abs($a->diffInDays($b));', $code);
        self::assertStringContainsString('? 0 : (int) abs($a->diffInDays($b));', $code);
        self::assertStringContainsString('$signed = (int) $a->diffInDays($b, false);', $code, 'an explicit $absolute keeps its sign');
        self::assertStringContainsString('$abs = (int) abs($a->diffInHours($c));', $code);
        self::assertStringContainsString('$done = (int) abs($a->diffInMinutes($c));', $code, 'already safe: unchanged');
        self::assertStringContainsString('$nested = (int) abs(\Carbon\Carbon::parse($c->start)->diffInDays(\Carbon\Carbon::now()));', $code);
        self::assertStringContainsString('$label = "{$a->diffInDays($b)} days";', $code, 'inside a string a cast is not valid PHP: left alone');
        self::assertStringContainsString('inside a string', implode("\n", $outcome->notes));
        self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($code), 'still valid PHP');

        // Idempotent: a second run changes nothing.
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles);
    }

    public function testCarbonDiffInInBladeTemplates(): void
    {
        $this->file('resources/views/list.blade.php', <<<'BLADE'
            @php
                $daysDiff = \Carbon\Carbon::parse($value->start)->diffInDays(\Carbon\Carbon::now());
            @endphp
            <span>{{ $a->diffInDays($b) }} giorni</span>
            @if($a->diffInDays($b) > 30) <b>late</b> @endif
            <p>{{ $name }}</p>
            BLADE);

        (new CarbonDiffInRule())->apply($this->dir, self::laravelStep(11, 12));
        $blade = $this->read('resources/views/list.blade.php');

        self::assertStringContainsString('$daysDiff = (int) abs(\Carbon\Carbon::parse($value->start)->diffInDays(\Carbon\Carbon::now()));', $blade);
        self::assertStringContainsString('{{ (int) abs($a->diffInDays($b)) }} giorni', $blade);
        self::assertStringContainsString('@if((int) abs($a->diffInDays($b)) > 30)', $blade);
        self::assertStringContainsString('<p>{{ $name }}</p>', $blade);
    }

    public function testLaravelNineMiddlewareComesFromTheFramework(): void
    {
        $this->file('app/Http/Middleware/TrustProxies.php', <<<'PHP'
            <?php
            namespace App\Http\Middleware;

            use Fideloper\Proxy\TrustProxies as Middleware;
            use Illuminate\Http\Request;

            class TrustProxies extends Middleware
            {
                protected $proxies;

                protected $headers = Request::HEADER_X_FORWARDED_ALL;
            }
            PHP);
        $this->file('app/Http/Kernel.php', "<?php\nclass Kernel {\n    protected \$middleware = [\n        \\App\\Http\\Middleware\\TrustProxies::class,\n        \\Fruitcake\\Cors\\HandleCors::class,\n    ];\n}\n");

        $rule = new LaravelNineBuiltinMiddlewareRule();
        self::assertFalse($rule->appliesTo(self::laravelStep(9, 10)));
        self::assertTrue($rule->appliesTo(self::laravelStep(9, 12, ['fruitcake/laravel-cors' => 'v3.0.0'], ['laravel/framework' => 'v12.0.0'])), 'the package leaves later');
        $outcome = $rule->apply($this->dir, self::laravelStep(8, 10));

        self::assertEqualsCanonicalizing(['app/Http/Middleware/TrustProxies.php', 'app/Http/Kernel.php'], $outcome->changedFiles);
        $proxies = $this->read('app/Http/Middleware/TrustProxies.php');
        self::assertStringContainsString('use Illuminate\\Http\\Middleware\\TrustProxies as Middleware;', $proxies);
        self::assertStringContainsString("protected \$headers = Request::HEADER_X_FORWARDED_FOR |\n        Request::HEADER_X_FORWARDED_HOST |", $proxies);
        self::assertStringNotContainsString('HEADER_X_FORWARDED_ALL', $proxies);
        self::assertStringContainsString('\\Illuminate\\Http\\Middleware\\HandleCors::class', $this->read('app/Http/Kernel.php'));
        self::assertSame([], $outcome->notes);

        // An app that keeps its code in src/ (OpenDominion).
        $this->file('composer.json', '{"autoload": {"psr-4": {"Acme\\\\": "src"}}}');
        $this->file('src/Http/Middleware/TrustProxies.php', "<?php\nnamespace Acme\\Http\\Middleware;\n\nuse Fideloper\\Proxy\\TrustProxies as Middleware;\n\nclass TrustProxies extends Middleware {}\n");
        self::assertSame(['src/Http/Middleware/TrustProxies.php'], $rule->apply($this->dir, self::laravelStep(8, 10))->changedFiles);
        $this->file('app/Http/Middleware/TrustProxies.php', "<?php\nuse Fideloper\\Proxy\\TrustProxies as Middleware;\nclass TrustProxies extends Middleware {\n    // protected \$headers = Request::HEADER_X_FORWARDED_ALL;\n    public function __construct(\$config)\n    {\n        parent::__construct(\$config);\n\n        \$this->proxies = config('x');\n    }\n}\n");
        $rule->apply($this->dir, self::laravelStep(8, 10));
        self::assertStringContainsString("    // protected \$headers = Request::HEADER_X_FORWARDED_ALL;\n", $this->read('app/Http/Middleware/TrustProxies.php'), 'a comment stays one line');
        self::assertStringContainsString("{\n        \$this->proxies = config('x');", $this->read('app/Http/Middleware/TrustProxies.php'), 'a constructor the framework\'s class does not have');
        $this->file('app/Http/Middleware/HandleCors.php', "<?php\nuse Asm89\\Stack\\CorsService;\nclass HandleCors extends \\Fruitcake\\Cors\\HandleCors {\n    function __construct(\$c) { parent::__construct(\$cors, \$c); }\n}\n");
        $rule->apply($this->dir, self::laravelStep(8, 10));
        self::assertStringContainsString("use Fruitcake\\Cors\\CorsService;\nclass HandleCors extends \\Illuminate\\Http\\Middleware\\HandleCors {\n    function __construct(\$c) { parent::__construct(\$c, \$cors); }", $this->read('app/Http/Middleware/HandleCors.php'));
    }

    public function testTheCorsMiddlewareIsAlsoFoundWhenImported(): void
    {
        $this->file('app/Http/Kernel.php', "<?php\nuse Fruitcake\\Cors\\HandleCors;\n\$m = [HandleCors::class];\n");
        $outcome = (new LaravelNineBuiltinMiddlewareRule())->apply($this->dir, self::laravelStep(8, 10));

        self::assertSame("<?php\nuse Illuminate\\Http\\Middleware\\HandleCors;\n\$m = [HandleCors::class];\n", $this->read('app/Http/Kernel.php'));
        self::assertSame([], $outcome->notes);
    }

    public function testTheOldProxyConfigNoLongerStopsTheApp(): void
    {
        $this->file('config/trustedproxy.php', "<?php\nreturn [\n    'proxies' => '*',\n    // 'HEADER_X_FORWARDED_ALL' (use all)\n    'headers' => Illuminate\\Http\\Request::HEADER_X_FORWARDED_ALL,\n];\n");
        $outcome = (new LaravelNineBuiltinMiddlewareRule())->apply($this->dir, self::laravelStep(8, 10));

        self::assertSame(['config/trustedproxy.php'], $outcome->changedFiles);
        self::assertStringContainsString("'headers' => Illuminate\\Http\\Request::HEADER_X_FORWARDED_FOR | Illuminate\\Http\\Request::HEADER_X_FORWARDED_HOST |", $this->read('config/trustedproxy.php'));
        self::assertStringContainsString('copy its value to $proxies', implode($outcome->notes));
    }

    public function testPackagesAreReplacedFromTheirMajor(): void
    {
        $names = static fn (array $rs) => array_map(static fn (PackageReplacement $r) => $r->describe(), $rs);
        $installed = ['laravel/framework', 'fideloper/proxy', 'nunomaduro/larastan', 'laravel/legacy-factories'];

        self::assertSame(['nunomaduro/larastan → larastan/larastan (renamed to larastan/larastan (same code, same configuration))'], $names(PackageReplacement::forStep($installed, 8)));
        self::assertCount(2, PackageReplacement::forStep($installed, 10), 'fideloper/proxy goes from Laravel 9 on; legacy-factories is kept');
    }

    public function testOverridesAreAsOpenAsTheLibraryNowDeclares(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn ['Lib\\\\' => [\$vendorDir . '/lib/src'], 'App\\\\' => [\$baseDir . '/app']];\n");
        $this->file('vendor/lib/src/Component.php', "<?php\nnamespace Lib;\nclass Component {\n    public function getRules() {}\n    protected function closed() {}\n    private function own() {}\n}\n");
        $this->file('app/User.php', "<?php\nnamespace App;\nclass User extends \\Lib\\Component\n{\n    protected function getRules() {}\n    protected function closed() {}\n    private function own() {}\n    protected function mine() {}\n}\n");
        self::assertSame(['app/User.php'], (new \Gradus\Upgrade\Rule\VendorMethodVisibilityRule())->apply($this->dir, self::laravelStep(8, 10))->changedFiles);
        self::assertStringContainsString("    public function getRules() {}\n    protected function closed() {}\n    private function own() {}\n    protected function mine() {}", $this->read('app/User.php'));
    }

    public function testOverridesGetTheReturnTypeTheLibraryNowDeclares(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn ['Lib\\\\' => [\$vendorDir . '/lib/src'], 'App\\\\' => [\$baseDir . '/app']];\n");
        $this->file('vendor/lib/src/Request.php', "<?php\nnamespace Lib;\nclass Request implements Contract {\n    public function host(): string { return ''; }\n    public function copy(): self { return \$this; }\n    public function untyped() {}\n}\n");
        $this->file('vendor/lib/src/Contract.php', "<?php\nnamespace Lib;\ninterface Contract { public function items(): ?array; }\n");
        $this->file('app/Http/Request.php', "<?php\nnamespace App\\Http;\n\nuse Lib\\Request as Base;\n\nclass Request extends Base\n{\n    public function host()\n    {\n        return 'x';\n    }\n\n    public function copy() { return \$this; }\n\n    public function untyped() {}\n\n    public function items() { return []; }\n\n    public function own() {}\n}\n");
        $this->file('app/Http/AdminRequest.php', "<?php\nnamespace App\\Http;\n\nclass AdminRequest extends Request\n{\n    public function host() { return 'admin'; }\n}\n");

        $outcome = (new VendorReturnTypesRule())->apply($this->dir, self::laravelStep(8, 10));

        self::assertEqualsCanonicalizing(['app/Http/Request.php', 'app/Http/AdminRequest.php'], $outcome->changedFiles);
        $code = $this->read('app/Http/Request.php');
        self::assertStringContainsString("public function host(): string\n    {", $code);
        self::assertStringContainsString('public function copy(): \\Lib\\Request {', $code, 'self means the library class');
        self::assertStringContainsString('public function untyped() {}', $code, 'no type in the library, none added');
        self::assertStringContainsString('public function items(): ?array {', $code, 'from an interface the parent implements');
        self::assertStringContainsString('public function own() {}', $code);
        self::assertStringContainsString('public function host(): string {', $this->read('app/Http/AdminRequest.php'), 'through an app class in between');
    }

    public function testAMethodThatReturnedNothingSaysNullOnceItHasAType(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn ['Lib\\\\' => [\$vendorDir . '/lib/src'], 'App\\\\' => [\$baseDir . '/app']];\n");
        $this->file('vendor/lib/src/ToModel.php', "<?php\nnamespace Lib;\ninterface ToModel { public function model(array \$r): ?array; public function log(): void; public function name(): string; }\n");
        $this->file('app/Taxes.php', "<?php\nnamespace App;\n\nclass Taxes implements \\Lib\\ToModel\n{\n    public function model(array \$r)\n    {\n        if (!\$r) {\n            return;\n        }\n        \$f = function () { return; };\n        if (\$f) {\n            return [1];\n        }\n    }\n\n    public function log() { return null; }\n\n    public function name() { return; }\n}\n");
        $notes = (new VendorReturnTypesRule())->apply($this->dir, self::laravelStep(8, 10))->notes;

        $code = $this->read('app/Taxes.php');
        self::assertStringContainsString("        if (!\$r) {\n            return null;\n        }\n        \$f = function () { return; };\n        if (\$f) {\n            return [1];\n        }\n\n        return null;\n    }", $code);
        self::assertStringContainsString('log(): void { return; }', $code);
        self::assertCount(1, $notes, 'name() cannot return nothing as a string');
    }

    public function testOverridesGetTheParametersTheLibraryNowDeclares(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn ['Lib\\\\' => [\$vendorDir . '/lib/src'], 'App\\\\' => [\$baseDir . '/app'], 'Tests\\\\' => [\$baseDir . '/tests']];\n");
        $this->file('vendor/lib/src/MakesRequests.php', <<<'PHP'
            <?php
            namespace Lib;
            trait MakesRequests {
                protected function createTestResponse($response, $request) { return $response; }
            }
            PHP);
        $this->file('vendor/lib/src/TestCase.php', <<<'PHP'
            <?php
            namespace Lib;
            use Lib\Http\Mode;
            abstract class TestCase implements Contract {
                use MakesRequests;
                const LIMIT = 10;
                public function get(string $uri, array $headers = [], int $limit = self::LIMIT, Mode $mode = Mode::Fast) {}
                public function put(string $uri, Request $request, string|int $id, #[\SensitiveParameter] ?string $token = null, ...$more) {}
                public function find($id, $columns = ['*']) {}
                public function same($a) {}
                private function secret($a, $b) {}
            }
            PHP);
        $this->file('vendor/lib/src/Contract.php', "<?php\nnamespace Lib;\ninterface Contract { public function handle(\$job, \$queue = null); }\n");
        $this->file('tests/TestCase.php', <<<'PHP'
            <?php
            namespace Tests;

            abstract class TestCase extends \Lib\TestCase
            {
                protected function createTestResponse($response)
                {
                    return new MyResponse($response);
                }

                public function get($uri) {}

                public function put($uri, $request) {}

                public function find($id, $columns) {}

                public function same($a) {}

                private function secret($a) {}

                public function handle($job) {}
            }
            PHP);

        $outcome = (new VendorMethodParametersRule())->apply($this->dir, self::laravelStep(10, 11));

        self::assertSame(['tests/TestCase.php'], $outcome->changedFiles);
        $code = $this->read('tests/TestCase.php');
        self::assertStringContainsString('protected function createTestResponse($response, $request = null)', $code, 'from a trait the parent uses, made optional');
        self::assertStringContainsString('public function get($uri, array $headers = [], int $limit = \Lib\TestCase::LIMIT, \Lib\Http\Mode $mode = \Lib\Http\Mode::Fast) {}', $code);
        self::assertStringContainsString('public function put($uri, $request, string|int|null $id = null, #[\SensitiveParameter] ?string $token = null, ...$more) {}', $code);
        self::assertStringContainsString("public function find(\$id, \$columns = ['*']) {}", $code, 'made optional as in the library');
        self::assertStringContainsString('public function same($a) {}', $code);
        self::assertStringContainsString('private function secret($a) {}', $code, 'private methods are not inherited');
        self::assertStringContainsString('public function handle($job, $queue = null) {}', $code, 'from an interface');
        self::assertStringContainsString('the method ignores it, as before', implode("\n", $outcome->notes));

        // Once fixed, nothing more to do.
        self::assertSame([], (new VendorMethodParametersRule())->apply($this->dir, self::laravelStep(10, 11))->changedFiles);
        exec('php -l ' . escapeshellarg("{$this->dir}/tests/TestCase.php"), $lint, $status);
        self::assertSame(0, $status, implode("\n", $lint));
    }

    public function testRewordedFrameworkStringsKeepTheAppsTranslation(): void
    {
        $this->file('lang/it.json', "{\n    \"Reset Password\": \"Reimposta password\",\n    \"Reset Password Notification\": \"Imposta nuova password\",\n    \"Verify Email Address\": \"Verifica l'indirizzo email\"\n}\n");
        $this->file('lang/de.json', "{\"Reset your password\": \"Schon da\", \"Reset Password Notification\": \"Alt\"}\n");

        $rule = new TranslationKeysRule();
        self::assertFalse($rule->appliesTo(self::laravelStep(9, 10)));
        $outcome = $rule->apply($this->dir, self::laravelStep(12, 13));

        self::assertSame(['lang/it.json'], $outcome->changedFiles, 'a translation the app already has for the new key is kept');
        self::assertSame("{\n    \"Reset Password\": \"Reimposta password\",\n    \"Reset Password Notification\": \"Imposta nuova password\",\n    \"Reset your password\": \"Imposta nuova password\",\n"
            . "    \"Verify Email Address\": \"Verifica l'indirizzo email\",\n    \"Verify your email address\": \"Verifica l'indirizzo email\"\n}\n", $this->read('lang/it.json'));
    }

    public function testPhpUnitAttributesAlreadyPresentAreNotAddedTwice(): void
    {
        $this->file('tests/Feature/HalfMigratedTest.php', <<<'PHP'
            <?php
            namespace Tests\Feature;

            use PHPUnit\Framework\Attributes\DataProvider;

            class HalfMigratedTest extends \Tests\TestCase
            {
                /**
                 * Explains the cases.
                 *
                 * @dataProvider states
                 */
                #[DataProvider('states')]
                public function test_described(string $s): void {}

                /**
                 * @dataProvider states
                 * @group slow
                 */
                #[DataProvider('states')]
                public function test_only_tags(string $s): void {}

                /** @dataProvider states */
                #[\PHPUnit\Framework\Attributes\DataProvider('states')]
                public function test_one_line(string $s): void {}
            }
            PHP);

        $step = self::laravelStep(12, 13, ['phpunit/phpunit' => '11.5.58'], ['phpunit/phpunit' => '12.5.45']);
        (new PhpUnitAttributesRule())->apply($this->dir, $step);
        $code = $this->read('tests/Feature/HalfMigratedTest.php');

        self::assertSame(3, substr_count($code, "DataProvider('states')"), 'one attribute per method, as before');
        self::assertStringNotContainsString('@dataProvider', $code);
        self::assertStringContainsString("     * Explains the cases.\n     *\n     */\n    #[DataProvider('states')]\n    public function test_described", $code);
        self::assertStringContainsString("#[\\PHPUnit\\Framework\\Attributes\\Group('slow')]\n    #[DataProvider('states')]\n    public function test_only_tags", $code);
        self::assertStringContainsString("void {}\n\n    #[\\PHPUnit\\Framework\\Attributes\\DataProvider('states')]\n    public function test_one_line", $code);
    }

    public function testPhpUnitAnnotationsBecomeAttributes(): void
    {
        $this->file('tests/Feature/DatesTest.php', <<<'PHP'
            <?php
            namespace Tests\Feature;

            class DatesTest extends \Tests\TestCase
            {
                /**
                 * @dataProvider invalidDates
                 */
                public function test_store(string $value): void {}

                /**
                 * Keeps the description.
                 *
                 * @test
                 * @group slow
                 * @depends test_store
                 */
                public function it_works(): void {}

                /** @test */
                public function one_liner(): void {}

                /** @dataProvider \Tests\Data::dates */
                public function external(string $d): void {}
            }
            PHP);

        $step = self::laravelStep(12, 13, ['phpunit/phpunit' => '11.5.58'], ['phpunit/phpunit' => '12.5.45']);
        $rule = new PhpUnitAttributesRule();
        self::assertTrue($rule->appliesTo($step));
        $rule->apply($this->dir, $step);
        $code = $this->read('tests/Feature/DatesTest.php');

        self::assertStringContainsString("    #[\\PHPUnit\\Framework\\Attributes\\DataProvider('invalidDates')]\n    public function test_store", $code);
        self::assertStringContainsString("     * Keeps the description.\n     *\n     */\n    #[\\PHPUnit\\Framework\\Attributes\\Test]\n    #[\\PHPUnit\\Framework\\Attributes\\Group('slow')]\n    #[\\PHPUnit\\Framework\\Attributes\\Depends('test_store')]\n    public function it_works", $code);
        self::assertStringContainsString("    #[\\PHPUnit\\Framework\\Attributes\\Test]\n    public function one_liner", $code);
        self::assertStringContainsString("#[\\PHPUnit\\Framework\\Attributes\\DataProviderExternal(\\Tests\\Data::class, 'dates')]", $code);
        self::assertStringNotContainsString('@dataProvider', $code);
        self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($code), 'still valid PHP');
    }

    public function testPdoMysqlConstantsAreGuarded(): void
    {
        $this->file('config/database.php', <<<'PHP'
            <?php
            return ['options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
                (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_KEY : \PDO::MYSQL_ATTR_SSL_KEY) => env('X'),
            ]) : []];
            PHP);

        $step = new StepContext(new UpgradeStep(UpgradeStep::PHP, '8.3', '8.5', ''), [], '8.3', '8.5');
        $rule = new PdoMysqlConstantsRule();
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(new StepContext(new UpgradeStep(UpgradeStep::PHP, '8.3', '8.4', ''), [], '8.3', '8.4')));
        $rule->apply($this->dir, $step);
        $code = $this->read('config/database.php');

        self::assertStringContainsString('(PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA) => env(', $code);
        self::assertSame(1, substr_count($code, 'ATTR_SSL_KEY : \PDO::MYSQL_ATTR_SSL_KEY'), 'already guarded: unchanged');
    }

    public function testLaravelExcel4ReturnTypes(): void
    {
        $this->file('app/Exports/ActivityExport.php', <<<'PHP'
            <?php
            namespace App\Exports;

            use Maatwebsite\Excel\Concerns\FromCollection;
            use Maatwebsite\Excel\Concerns\WithHeadings;
            use Maatwebsite\Excel\Concerns\WithStyles;
            use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

            class ActivityExport implements FromCollection, WithHeadings, WithStyles
            {
                public function collection()
                {
                    return collect([])->map(function ($row) {
                        return $row;
                    });
                }

                public function headings(): array
                {
                    return ['A'];
                }

                public function styles(Worksheet $sheet)
                {
                    $sheet->getStyle('A1')->getFont()->setBold(true);
                    collect([1])->each(function ($i) {
                        return $i;
                    });
                }
            }
            PHP);

        $step = self::laravelStep(12, 13, ['maatwebsite/excel' => '3.1.70'], ['maatwebsite/excel' => '4.0.7']);
        (new LaravelExcel4Rule())->apply($this->dir, $step);
        $code = $this->read('app/Exports/ActivityExport.php');

        self::assertStringContainsString('public function collection(): \Illuminate\Support\Enumerable', $code);
        self::assertSame(1, substr_count($code, 'headings(): array'), 'already typed: unchanged');
        self::assertStringContainsString("public function styles(Worksheet \$sheet): ?array", $code);
        self::assertStringContainsString("        });\n\n        return null;\n    }", $code, 'a return inside a closure does not count');
        self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($code));
    }

    public function testTestRunComparisonCatchesSilentlyDroppedTests(): void
    {
        $junit = static fn (array $cases) => '<?xml version="1.0"?><testsuites><testsuite>' . implode('', array_map(
            static fn ($c) => '<testcase class="T" name="' . $c[0] . '">' . ($c[1] ? '<error>T::' . $c[0] . "\nArgumentCountError: Too few arguments</error>" : '') . '</testcase>',
            $cases,
        )) . '</testsuite></testsuites>';

        $before = TestRun::fromJunit($junit([['a', false], ['b with data set #0', false], ['b with data set #1', false], ['old', true]]));
        $after = TestRun::fromJunit($junit([['a', false], ['b', true], ['old', true]]));

        self::assertSame(['T::b' => 'ArgumentCountError: Too few arguments'], $after->newFailuresSince($before));
        self::assertSame(['T::b with data set #0', 'T::b with data set #1'], $after->missingSince($before));
    }
    public function testRouteDefinitionsAreMatchedToTheMostSpecificUri(): void
    {
        $best = new \ReflectionMethod(\Gradus\Upgrade\Rule\DuplicateRouteNamesRule::class, 'bestDefinition');
        $definitions = [
            ['uri' => '', 'verb' => 'get'],                       // Route::get('/') in a prefix group
            ['uri' => 'update-status', 'verb' => 'post'],
            ['uri' => 'billing/update-status', 'verb' => 'post'],
            ['uri' => 'pending-tasks-list/{$type}', 'verb' => 'get'],
        ];
        $route = static fn (string $uri, string $method) => ['uri' => $uri, 'methods' => [$method]];

        self::assertSame('update-status', $best->invoke(null, $definitions, $route('api/update-status', 'POST'))['uri']);
        self::assertSame('billing/update-status', $best->invoke(null, $definitions, $route('api/billing/update-status', 'POST'))['uri']);
        self::assertSame('pending-tasks-list/{$type}', $best->invoke(null, $definitions, $route('admin/pending-tasks-list/{$type}', 'GET'))['uri']);
        self::assertNull($best->invoke(null, $definitions, $route('admin', 'GET')), 'an empty URI does not match a prefixed route');
        self::assertSame('', $best->invoke(null, $definitions, $route('/', 'GET'))['uri'], 'it matches the root route');
        self::assertNull($best->invoke(null, $definitions, $route('api/update-status', 'GET')), 'verb must match');
    }

    public function testImageCacheCallbacksRunTheirChainDirectly(): void
    {
        $this->file('app/Http/ViewComposers/Logo.php', <<<'PHP'
            <?php
            namespace App\Http\ViewComposers;

            use Image;

            class Logo
            {
                public function compose($path)
                {
                    $image = Image::cache(function($image) use ($path) {
                        $width = 64;

                        $image->make($path)->resize($width, $width)->encode();
                    });
                    $object = Image::cache(function ($img) { $img->make('a.png')->encode(); }, 10, true);
                    $other = Image::cache(function ($img) { return 1; });

                    return [$image, $object, $other];
                }
            }
            PHP);
        $rule = new InterventionImageCacheRule();
        $step = self::laravelStep(8, 12, ['intervention/imagecache' => '2.5.1'], []);
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(self::laravelStep(8, 12, ['intervention/imagecache' => '2.5.1'], ['intervention/imagecache' => '2.5.1'])));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['app/Http/ViewComposers/Logo.php'], $outcome->changedFiles);
        $code = $this->read('app/Http/ViewComposers/Logo.php');
        self::assertStringContainsString(<<<'PHP'
                    $image = (function() use ($path) {
                        $image = app('image');
                        $width = 64;

                        return (string) $image->make($path)->resize($width, $width)->encode();
                    })();
            PHP, $code);
        self::assertStringContainsString("\$object = (function () { \$img = app('image'); return \$img->make('a.png')->encode(); })();", $code);
        self::assertStringContainsString('Image::cache(function ($img) { return 1; })', $code, 'another shape is left as it is');
        self::assertStringContainsString('Logo.php:16: Image::cache()', implode("\n", $outcome->notes));
    }

    public function testRawSqlGoesToTheConnectionAsAString(): void
    {
        $this->file('app/Providers/AppServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;

            use Illuminate\Support\Facades\DB;

            class AppServiceProvider
            {
                public function boot($db)
                {
                    $db->statement($db->raw('PRAGMA foreign_keys = ON'));
                    DB::select(DB::raw("select 1"));
                    DB::connection('mysql')->statement(DB::raw('SET x = 1'));
                    DB::table('users')->select(DB::raw('count(*) as n'))->get();
                    $other->statement($db->raw('kept'));
                }
            }
            PHP);
        $rule = new RawExpressionQueriesRule();
        self::assertFalse($rule->appliesTo(self::laravelStep(8, 9)));
        $step = self::laravelStep(9, 10);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['app/Providers/AppServiceProvider.php'], $outcome->changedFiles);
        $code = $this->read('app/Providers/AppServiceProvider.php');
        self::assertStringContainsString("\$db->statement('PRAGMA foreign_keys = ON');", $code);
        self::assertStringContainsString('DB::select("select 1");', $code);
        self::assertStringContainsString("DB::connection('mysql')->statement('SET x = 1');", $code);
        self::assertStringContainsString("->select(DB::raw('count(*) as n'))", $code, 'the query builder still takes expressions');
        self::assertStringContainsString("\$other->statement(\$db->raw('kept'))", $code);
    }

    public function testDoctrinesEnumMappingLeavesMigrationsAndCommentsAreNotCode(): void
    {
        $this->file('database/migrations/a.php', "<?php\nclass A {\n    function up() {\n        DB::getDoctrineSchemaManager()\n            ->getDatabasePlatform()->registerDoctrineTypeMapping('enum', 'string');\n        Schema::table('t', fn (\$t) => \$t->text('x')->change());\n        // \$p = Schema::getConnection()->getDoctrineSchemaManager();\n    }\n}\n");
        $this->file('database/migrations/b.php', "<?php\n\$p = DB::getDoctrineSchemaManager()->getDatabasePlatform();\n\$p->registerDoctrineTypeMapping('enum', 'string');\n\$x = 1;\n");
        $this->file('database/migrations/c.php', "<?php\n\$p = DB::getDoctrineSchemaManager()->getDatabasePlatform();\n\$p->registerDoctrineTypeMapping('enum', 'string');\necho \$p->getName();\n");

        $outcome = $this->doctrine(12);

        self::assertSame(['database/migrations/a.php', 'database/migrations/b.php', 'database/migrations/c.php'], $outcome->changedFiles);
        self::assertStringContainsString("up() {\n        Schema::table", $this->read('database/migrations/a.php'));
        self::assertSame("<?php\n\$x = 1;\n", $this->read('database/migrations/b.php'));
        self::assertSame("<?php\n\$p = DB::getDoctrineSchemaManager()->getDatabasePlatform();\necho \$p->getName();\n", $this->read('database/migrations/c.php'), 'still read: the assignment stays');
        $left = array_merge(...array_map(fn ($m) => $m->residueIn($this->dir), \Gradus\Upgrade\Migration::installed(['laravel/framework' => 'v12.0.0'])));
        self::assertNotSame([], $left);
        self::assertSame([], array_filter($left, static fn (string $l) => str_contains($l, 'a.php')), 'the commented line does not stop the upgrade');
    }

    /** @return iterable<string, array{string, string}> */
    public static function doctrineCode(): iterable
    {
        yield 'index of a table, through variables (Pixelfed)' => [
            "Schema::table('stories', function (\$table) {\n    \$sm = Schema::getConnection()->getDoctrineSchemaManager();\n    \$details = \$sm->listTableDetails('stories');\n    if (\$details->hasIndex('Stories_index')) {\n        \$table->dropIndex('Stories_index');\n    }\n});",
            "Schema::table('stories', function (\$table) {\n    if (Schema::hasIndex('stories', 'stories_index')) {\n        \$table->dropIndex('Stories_index');\n    }\n});"];
        yield 'the prefix is added by Laravel (Akaunting)' => [
            "\$connection = Schema::getConnection();\n\$d = \$connection->getDoctrineSchemaManager()->listTableDetails(\$connection->getTablePrefix() . 'items');\n\$a = \$d->hasIndex(\$name) || \$d->hasColumn('sku');",
            "\$connection = Schema::getConnection();\n\$a = Schema::hasIndex('items', strtolower(\$name)) || Schema::hasColumn('items', 'sku');"];
        yield 'names of the foreign keys (LibreNMS)' => [
            "\$n = array_map(function (\$k) {\n    return \$k->getName();\n}, Schema::getConnection()->getDoctrineSchemaManager()->listTableForeignKeys('users'));",
            "\$n = array_column(Schema::getForeignKeys('users'), 'name');"];
        yield 'a closure with a parameter of the same name (LibreNMS)' => [
            "\$table = Schema::getConnection()->getDoctrineSchemaManager()->listTableDetails('groups');\nif (! \$table->hasIndex('a')) {\n    Schema::table('groups', function (Blueprint \$table) {\n        \$table->unique('name');\n    });\n}",
            "if (! Schema::hasIndex('groups', 'a')) {\n    Schema::table('groups', function (Blueprint \$table) {\n        \$table->unique('name');\n    });\n}"];
        yield 'a connection named by a property (LinkAce)' => [
            "\$t = DB::connection(\$this->connection)\n    ->getDoctrineSchemaManager()\n    ->listTableNames();",
            "\$t = \\Illuminate\\Support\\Facades\\Schema::connection(\$this->connection)->getTableListing(\\Illuminate\\Support\\Facades\\Schema::connection(\$this->connection)->getCurrentSchemaName(), false);"];
        yield 'names of the indexes' => [
            "\$i = Schema::getConnection()->getDoctrineSchemaManager()->listTableIndexes('users');\n\$a = array_key_exists('users_email_unique', \$i) || isset(\$i['primary']);",
            "\$i = array_flip(Schema::getIndexListing('users'));\n\$a = array_key_exists('users_email_unique', \$i) || isset(\$i['primary']);"];
        yield 'only the tables of this database (Snipe-IT)' => [
            "\$t = DB::connection()->getDoctrineSchemaManager()->listTableNames();",
            "\$t = \\Illuminate\\Support\\Facades\\Schema::getTableListing(\\Illuminate\\Support\\Facades\\Schema::getCurrentSchemaName(), false);"];
        yield 'another connection' => [
            "Schema::hasTable('x');\n\$t = DB::connection('old')->getDoctrineSchemaManager()->tablesExist(['posts']);",
            "Schema::hasTable('x');\n\$t = Schema::connection('old')->hasTable('posts');"];
        foreach ([
            'index objects are Doctrine\'s' => "foreach (Schema::getConnection()->getDoctrineSchemaManager()->listTableIndexes('users') as \$index) {\n    echo \$index->getName();\n}",
            'a name that may carry the prefix' => "\$n = \$prefix . 'users';\n\$a = DB::getDoctrineSchemaManager()->listTableDetails(\$n)->hasIndex('x');",
            'several tables at once' => "\$a = DB::getDoctrineSchemaManager()->tablesExist(['a', 'b']);",
            'not known which connection' => "\$a = \$this->connection->getDoctrineSchemaManager()->listTableNames();",
            'a variable with two meanings' => "\$d = DB::getDoctrineSchemaManager()->listTableDetails('a');\n\$d = DB::getDoctrineSchemaManager()->listTableDetails('b');\necho \$d->hasIndex('x');",
            'read inside another function' => "\$sm = DB::getDoctrineSchemaManager();\n\$f = function () use (\$sm) {\n    return \$sm->listTableNames();\n};",
        ] as $name => $same) {
            yield $name => [$same, $same];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('doctrineCode')]
    public function testDoctrinesSchemaManagerBecomesTheSchemaFacade(string $before, string $after): void
    {
        $this->file('app/a.php', "<?php\n{$before}\n");

        $this->doctrine(12);

        self::assertSame("<?php\n{$after}\n", $this->read('app/a.php'));
    }

    public function testTableNamesAreLeftWhenTheStepStopsAtLaravelEleven(): void
    {
        $this->file('app/a.php', $code = "<?php\n\$t = DB::getDoctrineSchemaManager()->listTableNames();\n");

        $this->doctrine(11);

        self::assertSame($code, $this->read('app/a.php'), 'getCurrentSchemaName() is of Laravel 12');
    }

    private function doctrine(int $to): \Gradus\Upgrade\Rule\RuleOutcome
    {
        return (new \Gradus\Upgrade\Rule\DoctrineSchemaRule())->apply($this->dir, self::laravelStep(10, $to));
    }

    public function testSanctumAndCashierMigrationsBelongToTheApp(): void
    {
        $this->file('app/Providers/AuthServiceProvider.php', "<?php\nclass A {\n    function register() {\n        Sanctum::ignoreMigrations();\n    }\n}\n");
        $this->file('vendor/laravel/sanctum/database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php', '<?php');
        $this->file('vendor/laravel/cashier/database/migrations/2019_05_03_000001_create_customer_columns.php', '<?php');
        $this->file('database/migrations/2020_01_01_000000_x.php', '<?php');
        $rule = new \Gradus\Upgrade\Rule\FirstPartyMigrationsRule();
        $step = self::laravelStep(10, 12, ['laravel/sanctum' => 'v3.3.3', 'laravel/cashier' => 'v14.0.0'], ['laravel/sanctum' => 'v4.1.0', 'laravel/cashier' => 'v15.6.0']);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['app/Providers/AuthServiceProvider.php', 'database/migrations/2019_05_03_000001_create_customer_columns.php'], $outcome->changedFiles);
        self::assertStringNotContainsString('ignoreMigrations', $this->read('app/Providers/AuthServiceProvider.php'));
    }

    public function testSanctumsMigrationIsNotCopiedOverTheAppsOwn(): void
    {
        $step = self::laravelStep(10, 12, ['laravel/sanctum' => 'v3.3.3'], ['laravel/sanctum' => 'v4.1.0']);
        $rule = new \Gradus\Upgrade\Rule\FirstPartyMigrationsRule();
        $this->file('vendor/laravel/sanctum/database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php', '<?php');
        $this->file('database/migrations/2020_01_01_000000_x.php', '<?php');
        $this->file('app/A.php', "<?php\nSanctum::ignoreMigrations();\n");
        self::assertSame(['app/A.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'again after a resume: the call is gone, not the choice');

        unlink("{$this->dir}/.gradus/ignored-migrations.json");
        $this->file('database/migrations/2020_01_01_000000_x.php', "<?php\nSchema::create('personal_access_tokens', function (\$t) {});\n");
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'the table is made by a migration with another name');
    }

    public function testANamespaceThePackageMovedItselfIsFollowed(): void
    {
        $this->file('composer.json', (string) json_encode(['require' => ['tonysm/turbo-laravel' => '^1.0', 'acme/same' => '^1.0']]));
        $this->file('vendor/tonysm/turbo-laravel/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['Tonysm\\TurboLaravel\\' => 'src/']]]));
        $this->file('vendor/acme/same/composer.json', (string) json_encode(['autoload' => ['psr-4' => ['Acme\\Same\\' => 'src/']]]));
        PackageNamespaceRule::setAside($this->dir);

        $psr4 = ['HotwiredLaravel\\TurboLaravel\\' => 'src'];
        $this->file('vendor/tonysm/turbo-laravel/composer.json', (string) json_encode(['autoload' => ['psr-4' => $psr4]]));
        $this->file('vendor/tonysm/turbo-laravel/src/Models/Broadcasts.php', '<?php');
        $this->file('vendor/tonysm/turbo-laravel/src/Events/Sent.php', '<?php');
        $this->file('vendor/tonysm/turbo-laravel/src/helpers.php', "<?php\nnamespace HotwiredLaravel\\TurboLaravel;\nfunction dom_id(\$m) {}\n");
        $this->file('composer.lock', (string) json_encode(['packages' => [['name' => 'tonysm/turbo-laravel', 'autoload' => ['psr-4' => $psr4]], ['name' => 'acme/same', 'autoload' => ['psr-4' => ['Acme\\Same\\' => 'src/']]]]]));
        $this->file('app/Post.php', "<?php\nuse Tonysm\\TurboLaravel\\Models\\Broadcasts;\nuse function Tonysm\\TurboLaravel\\dom_id;\nuse Tonysm\\TurboLaravel\\Gone;\nuse Tonysm\\Other\\X;\nuse Acme\\Same\\Y;\n");
        $this->file('resources/js/app.js', "Echo.listen('.Tonysm\\\\TurboLaravel\\\\Events\\\\Sent', f);\n");
        $this->file('resources/views/a.blade.php', '<a id="\\Tonysm\\TurboLaravel\\dom_id($c)">');

        $outcome = (new PackageNamespaceRule())->apply($this->dir, self::laravelStep(9, 12));

        self::assertSame("<?php\nuse HotwiredLaravel\\TurboLaravel\\Models\\Broadcasts;\nuse function HotwiredLaravel\\TurboLaravel\\dom_id;\nuse Tonysm\\TurboLaravel\\Gone;\nuse Tonysm\\Other\\X;\nuse Acme\\Same\\Y;\n", $this->read('app/Post.php'));
        self::assertSame("Echo.listen('.HotwiredLaravel\\\\TurboLaravel\\\\Events\\\\Sent', f);\n", $this->read('resources/js/app.js'));
        self::assertSame('<a id="\\HotwiredLaravel\\TurboLaravel\\dom_id($c)">', $this->read('resources/views/a.blade.php'));
        self::assertStringContainsString('app/Post.php (Gone)', $outcome->notes[0]);
    }

    public function testObserversRegisteredInBootWaitForTheModelToHaveBooted(): void
    {
        $this->file('app/Ticket.php', "<?php\nnamespace App;\nclass Ticket extends Model {\n    public static function boot()\n    {\n        parent::boot();\n        Ticket::observe(new Obs(1));\n        static::observe(Other::class);\n        User::observe(X::class);\n        static::saved(function () { static::observe(Y::class); });\n        \$t = (new static)->getTable();\n    }\n    protected static function booted() { static::observe(Z::class); }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\ModelBootObserversRule();

        $outcome = $rule->apply($this->dir, self::laravelStep(12, 13));

        $code = $this->read('app/Ticket.php');
        self::assertStringContainsString("static::whenBooted(static fn () => Ticket::observe(new Obs(1)));\n        static::whenBooted(static fn () => static::observe(Other::class));\n        User::observe(X::class);\n        static::saved(function () { static::observe(Y::class); });", $code);
        self::assertStringContainsString('booted() { static::observe(Z::class); }', $code);
        self::assertCount(1, $outcome->notes);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles, 'idempotent');
    }

    public function testLivewireAssetsInsideViewsBecomeTheirDirectives(): void
    {
        self::assertSame("@livewireStyles\n@livewireScripts(['nonce' => n()])\n{{ \$x }}", \Gradus\Upgrade\Rule\LivewireModelRule::convert("{!! Livewire::styles() !!}\n{{ \\Livewire\\Livewire::scripts(['nonce' => n()]) }}\n{{ \$x }}"));
    }

    public function testAnOverrideAcceptsThePlainTypesTheLibraryAccepts(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Lib\\\\' => ['{$this->dir}/vendor/acme/lib/src']];\n");
        $this->file('vendor/acme/lib/src/Contract.php', "<?php\nnamespace Lib;\ninterface Contract {\n    public static function findById(int|string \$id, ?string \$guard);\n    public function same(int \$a);\n    public function model(\\Lib\\Model|int \$m);\n    public function opt(?int \$n = null);\n    public static function can(\\UnitEnum|string \$action, \$r);\n}\n");
        $this->file('app/Permission.php', "<?php\nnamespace App;\nclass Permission implements \\Lib\\Contract {\n    public static function findById(int \$id, \$guard = null) {}\n    public function same(int \$a) {}\n    public function model(\\App\\Model \$m) {}\n    public function opt(int \$n) {}\n    public static function can(string \$action, \$r) {}\n}\n");

        $outcome = (new VendorMethodParametersRule())->apply($this->dir, self::laravelStep(10, 12));

        $code = $this->read('app/Permission.php');
        self::assertStringContainsString('findById(int|string $id, $guard = null)', $code);
        self::assertStringContainsString('same(int $a)', $code);
        self::assertStringContainsString('model(\\App\\Model $m)', $code);
        self::assertStringContainsString('opt(int|null $n = null)', $code);
        self::assertStringContainsString('can(\\UnitEnum|string $action, $r)', $code);
        self::assertStringContainsString('accepts the types', implode("\n", $outcome->notes));
    }

    public function testDatesInWordsKeepTheirFormatWithoutFormatLocalized(): void
    {
        $this->file('app/a.php', "<?php\n\$d->formatLocalized('%A %e de %B %Y');\n\$d?->formatLocalized(\"%d/%m %H:%M\");\n\$d->formatLocalized('%c');\n\$d->formatLocalized(\$f);\n");
        $rule = new \Gradus\Upgrade\Rule\CarbonFormatLocalizedRule();

        $outcome = $rule->apply($this->dir, self::laravelStep(10, 12));
        self::assertSame("<?php\n\$d->format('l j \\d\\e F Y');\n\$d?->format('d/m H:i');\n\$d->formatLocalized('%c');\n\$d->formatLocalized(\$f);\n", $this->read('app/a.php'));
        self::assertCount(1, $outcome->notes);

        $this->file('resources/views/b.blade.php', "{{ \$d->formatLocalized('%d %B') }}");
        $this->file('app/Locale.php', "<?php\nsetlocale(LC_TIME, 'it_IT');\n");
        $rule->apply($this->dir, self::laravelStep(10, 12));
        self::assertSame("{{ \$d->translatedFormat('d F') }}", $this->read('resources/views/b.blade.php'));
    }

    public function testPropertiesSetAgainGetTheLibrarysType(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Lib\\\\' => ['{$this->dir}/vendor/acme/lib/src']];\n");
        $this->file('vendor/acme/lib/src/HasIcon.php', "<?php\nnamespace Lib;\nuse BackedEnum;\ntrait HasIcon { protected static string | BackedEnum | null \$icon = null; protected int \$n = 0; }\n");
        $this->file('vendor/acme/lib/src/Resource.php', "<?php\nnamespace Lib;\nclass Resource { use HasIcon; protected ?string \$same = null; public \$free; protected string \$view = ''; private int \$own = 1; }\n");
        $this->file('app/PostResource.php', "<?php\nnamespace App;\nclass PostResource extends \\Lib\\Resource {\n    protected static ?string \$icon = 'x';\n    protected null|string \$same = 'a';\n    public string \$free = 'b';\n    protected \$view = 'c';\n    protected string \$n = 'no';\n    private string \$own = 'd';\n    protected ?string \$mine = null;\n}\n");
        $rule = new \Gradus\Upgrade\Rule\VendorPropertyTypesRule();

        $outcome = $rule->apply($this->dir, self::laravelStep(12, 13));

        self::assertSame("<?php\nnamespace App;\nclass PostResource extends \\Lib\\Resource {\n    protected static string|\\BackedEnum|null \$icon = 'x';\n    protected null|string \$same = 'a';\n    public \$free = 'b';\n    protected string \$view = 'c';\n    protected string \$n = 'no';\n    private string \$own = 'd';\n    protected ?string \$mine = null;\n}\n", $this->read('app/PostResource.php'));
        self::assertCount(1, $outcome->notes);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles, 'idempotent');
    }

    public function testCashiersRenamedColumnsGetTheMigrationItsGuideGives(): void
    {
        $this->file('database/migrations/2020_01_01_000000_x.php', '<?php');
        $this->file('app/Billing.php', "<?php\n\$item->stripe_plan;\n");
        $rule = new \Gradus\Upgrade\Rule\CashierColumnsRule();
        $step = self::laravelStep(8, 12, ['laravel/cashier' => 'v12.6.0'], ['laravel/cashier' => 'v16.0.0']);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['database/migrations/2024_01_01_000000_cashier_columns_after_upgrade.php'], $outcome->changedFiles);
        self::assertStringContainsString("renameColumn('stripe_plan', 'stripe_price')", $this->read($outcome->changedFiles[0]));
        self::assertStringContainsString('app/Billing.php names stripe_plan', implode("\n", $outcome->notes));
        exec('php -l ' . escapeshellarg("{$this->dir}/{$outcome->changedFiles[0]}"), $lint, $code);
        self::assertSame(0, $code);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }

    public function testJetstreamTwoNavigationAndTheAuthPagesItNames(): void
    {
        $this->file('resources/views/navigation-dropdown.blade.php', '<nav></nav>');
        $this->file('resources/views/layouts/app.blade.php', "@livewire('navigation-dropdown')");
        $this->file('config/jetstream.php', "<?php return ['stack' => 'livewire'];");
        $this->file('vendor/laravel/jetstream/src/JetstreamServiceProvider.php', "<?php Fortify::confirmPasswordView(fn () => view('auth.confirm-password')); Fortify::loginView(fn () => view('auth.login'));");
        $this->file('vendor/laravel/jetstream/stubs/livewire/resources/views/auth/confirm-password.blade.php', 'confirm');
        $this->file('resources/views/auth/login.blade.php', 'mine');
        $rule = new \Gradus\Upgrade\Rule\JetstreamViewsRule();
        $step = self::laravelStep(8, 12, ['laravel/jetstream' => 'v1.6.6'], ['laravel/jetstream' => 'v5.6.0']);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertEqualsCanonicalizing(['resources/views/navigation-menu.blade.php', 'resources/views/layouts/app.blade.php', 'resources/views/auth/confirm-password.blade.php'], $outcome->changedFiles);
        self::assertSame("@livewire('navigation-menu')", $this->read('resources/views/layouts/app.blade.php'));
        self::assertSame('mine', $this->read('resources/views/auth/login.blade.php'));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }

    public function testFilamentThreeGetsItsPanelProviderAndTheNewSignatures(): void
    {
        $this->file('config/filament.php', "<?php\nreturn ['path' => env('FILAMENT_PATH', 'admin'), 'dark_mode' => false];\n");
        $this->file('config/app.php', "<?php\nreturn ['providers' => [\n        App\\Providers\\RouteServiceProvider::class,\n    ]];\n");
        $this->file('app/Models/User.php', "<?php\nnamespace App\\Models;\nclass User implements \\Filament\\Models\\Contracts\\FilamentUser {\n    public function canAccessFilament(): bool\n    {\n        return true;\n    }\n}\n");
        $this->file('app/Http/Livewire/Recent.php', "<?php\nnamespace App\\Http\\Livewire;\nuse Filament\\Tables\\Contracts\\HasTable;\nclass Recent extends \\Livewire\\Component implements HasTable\n{\n    use \\Filament\\Tables\\Concerns\\InteractsWithTable;\n}\n");
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Filament\\\\' => ['{$this->dir}/vendor/filament/src']];\n");
        $this->file('vendor/filament/src/Resources/Pages/ViewRecord.php', "<?php\nnamespace Filament\\Resources\\Pages;\nclass ViewRecord { use \\Filament\\Forms\\Concerns\\InteractsWithForms; }\n");
        $this->file('app/Filament/ViewTicket.php', "<?php\nnamespace App\\Filament;\nuse Filament\\Forms\\Concerns\\InteractsWithForms;\nclass ViewTicket extends \\Filament\\Resources\\Pages\\ViewRecord\n{\n    use InteractsWithForms;\n}\n");
        $this->file('app/Filament/OrderResource.php', "<?php\nnamespace App\\Filament;\nuse Filament\\Tables\\Columns\\BadgeColumn;\nBadgeColumn::make('status')->enum(['new' => 'New'])->colors([]);\n\$x->enum('a');\n");
        $this->file('vendor/filament/src/Widgets/Widget.php', "<?php\nnamespace Filament\\Widgets;\nclass Widget {}\n");
        $this->file('app/Filament/RecentActivity.php', "<?php\nnamespace App\\Filament;\nclass RecentActivity extends \\Filament\\Widgets\\Widget implements \\Filament\\Tables\\Contracts\\HasTable\n{\n}\n");
        $this->file('app/Filament/ListTickets.php', "<?php\nnamespace App\\Filament;\nclass ListTickets extends \\Filament\\Resources\\Pages\\ViewRecord implements \\Filament\\Tables\\Contracts\\HasTable\n{\n}\n");
        $rule = new \Gradus\Upgrade\Rule\FilamentPanelRule();
        $step = self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertEqualsCanonicalizing(['app/Providers/Filament/AdminPanelProvider.php', 'config/app.php', 'app/Models/User.php', 'app/Http/Livewire/Recent.php', 'app/Filament/ViewTicket.php', 'app/Filament/OrderResource.php', 'app/Filament/RecentActivity.php'], $outcome->changedFiles);
        self::assertStringContainsString("BadgeColumn::make('status')->formatStateUsing(fn (\$state) => (['new' => 'New'])[\$state] ?? \$state)->colors([]);\n\$x->enum('a');", $this->read('app/Filament/OrderResource.php'));
        self::assertStringContainsString("App\\Providers\\RouteServiceProvider::class,\n        App\\Providers\\Filament\\AdminPanelProvider::class,", $this->read('config/app.php'));
        self::assertStringContainsString('public function canAccessPanel(\\Filament\\Panel $panel): bool', $this->read('app/Models/User.php'));
        self::assertStringContainsString('implements HasTable, \\Filament\\Forms\\Contracts\\HasForms', $this->read('app/Http/Livewire/Recent.php'));
        self::assertStringNotContainsString('    use InteractsWithForms;', $this->read('app/Filament/ViewTicket.php'));
        exec('php -l ' . escapeshellarg("{$this->dir}/app/Providers/Filament/AdminPanelProvider.php"), $lint, $code);
        self::assertSame(0, $code);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }

    public function testTheButtonsFilamentTwoAddedByItselfAreDeclared(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', '<?php return ["App\\\\" => [dirname(__DIR__, 2) . "/app"]];');
        $resource = static fn (string $name, string $table, string $pages) => "<?php\nnamespace App\\Filament;\nuse Filament\\Resources\\Resource;\nclass {$name}Resource extends Resource\n{\n    public static function table(\$table)\n    {\n        return \$table\n            ->columns([\$table->a()\n                ->b()]){$table};\n    }\n    public static function getPages(): array\n    {\n        return [{$pages}];\n    }\n}\n";
        $page = static fn (string $kind, string $name, string $body = '') => "<?php\nnamespace App\\Filament;\nuse Filament\\Resources\\Pages\\{$kind}Record" . ($kind === 'List' ? 's' : '') . ";\nclass {$kind}{$name} extends {$kind}Record" . ($kind === 'List' ? 's' : '') . "\n{\n    protected static string \$resource = {$name}Resource::class;\n{$body}}\n";
        $this->file('app/Filament/PostResource.php', $resource('Post', '', "'index' => ListPost::route('/'), 'create' => X::route('/c'), 'edit' => EditPost::route('/e')"));
        $this->file('app/Filament/TagResource.php', $tag = $resource('Tag', '->actions([])->bulkActions([])', "'index' => ListTag::route('/')"));
        $this->file('app/Filament/ListPost.php', $page('List', 'Post'));
        $this->file('app/Filament/EditPost.php', $page('Edit', 'Post', "    protected function getActions(): array\n    {\n        return [1, ...parent::getActions()];\n    }\n"));
        $this->file('app/Filament/ListTag.php', $list = $page('List', 'Tag'));
        $rule = new \Gradus\Upgrade\Rule\FilamentDefaultActionsRule();
        $step = self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']);
        self::assertTrue($rule->appliesTo($step));

        self::assertSame(['app/Filament/EditPost.php', 'app/Filament/ListPost.php', 'app/Filament/PostResource.php'], $rule->apply($this->dir, $step)->changedFiles);

        self::assertStringContainsString("\n            ->actions([\\Filament\\Tables\\Actions\\EditAction::make()])\n            ->bulkActions([\\Filament\\Tables\\Actions\\DeleteBulkAction::make()]);", $this->read('app/Filament/PostResource.php'));
        self::assertStringContainsString("protected function getHeaderActions(): array\n    {\n        return [\n            \\Filament\\Actions\\CreateAction::make(),\n        ];\n    }\n}\n", $this->read('app/Filament/ListPost.php'));
        self::assertStringContainsString('return [1, \Filament\Actions\DeleteAction::make()];', $this->read('app/Filament/EditPost.php'));
        self::assertSame([$tag, $list], [$this->read('app/Filament/TagResource.php'), $this->read('app/Filament/ListTag.php')], 'it named its own, and has no page to create one');
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }

    public function testButtonsTheAppHidOrThatCannotBeReadAreTold(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', '<?php return ["App\\\\" => [dirname(__DIR__, 2) . "/app"]];');
        $class = fn (string $name, string $extends, string $body) => $this->file("app/F/{$name}.php", "<?php\nnamespace App\\F;\nclass {$name} extends {$extends}\n{\n{$body}\n}\n");
        $table = 'public static function table($table) { return $table->columns([]); }';
        $pages = static fn (string $list, string $more = '') => "public static function getPages(): array { return ['index' => {$list}::route('/'){$more}]; }";
        $page = static fn (string $resource) => "protected static string \$resource = {$resource}::class;";
        // A simple resource, whose parent is the app's own.
        $class('Base', '\\Filament\\Resources\\Resource', '');
        $class('Tags', 'Base', $table . $pages('ManageTags'));
        $class('ManageTags', '\\Filament\\Resources\\Pages\\ManageRecords', $page('Tags') . "\nuse Other;");
        $this->file('app/F/Other.php', "<?php\nnamespace App\\F;\ntrait Other { function x() {} }\n");
        // Hidden by the app.
        $class('Logs', '\\Filament\\Resources\\Resource', $table . $pages('ListLogs', ", 'edit' => X::route('/e'), 'create' => X::route('/c')"));
        $class('ListLogs', '\\Filament\\Resources\\Pages\\ListRecords', $page('Logs') . 'protected function hasCreateAction(): bool { return false; } protected function hasEditAction(): bool { return false; }');
        $class('BaseList', '\\Filament\\Resources\\Pages\\ListRecords', 'protected function getActions(): array { return [...parent::getActions(), 1]; }');
        // Written elsewhere.
        $class('Notes', '\\Filament\\Resources\\Resource', 'public static function table($table) { return NoteTable::make($table); }' . $pages('ListNotes'));
        $class('ListNotes', '\\Filament\\Resources\\Pages\\ListRecords', $page('Notes'));

        $outcome = (new \Gradus\Upgrade\Rule\FilamentDefaultActionsRule())->apply($this->dir, self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']));

        self::assertSame(['app/F/Logs.php', 'app/F/ManageTags.php', 'app/F/Tags.php'], $outcome->changedFiles);
        self::assertStringContainsString('->actions([\Filament\Tables\Actions\EditAction::make(), \Filament\Tables\Actions\DeleteAction::make()])->bulkActions([\Filament\Tables\Actions\DeleteBulkAction::make()]);', $this->read('app/F/Tags.php'));
        self::assertStringContainsString('CreateAction', $this->read('app/F/ManageTags.php'));
        self::assertStringContainsString('return $table->columns([])->bulkActions([', $this->read('app/F/Logs.php'));
        self::assertStringContainsString('BaseList (the pages that extend it', $outcome->notes[0]);
        self::assertStringContainsString('ListLogs (it has its own has', $outcome->notes[0]);
        self::assertStringContainsString('Notes (its table is not written in one place', $outcome->notes[0]);
    }

    public function testANotifyOfTheAppsOwnIsLeftAlone(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', '<?php return ["App\\\\" => [dirname(__DIR__, 2) . "/app"]];');
        $this->file('app/Notifies.php', "<?php\nnamespace App;\ntrait Notifies { function notify(\$a, \$b) {} }\n");
        $this->file('app/Cart.php', $cart = "<?php\nnamespace App;\nclass Cart extends \\Livewire\\Component { use Notifies; function a() { \$this->notify('success', 'Added'); } }\n");
        $this->file('app/OwnPage.php', $own = "<?php\nnamespace App;\nclass OwnPage extends \\Filament\\Pages\\Page { use Notifies; function a() { \$this->notify('success', 'Added'); } }\n");
        $this->file('app/Shared.php', "<?php\nnamespace App;\ntrait Shared { function a() { \$this->notify('success', 'x'); } }\n");
        $this->file('app/Uses.php', "<?php\nnamespace App;\nclass Uses extends \\Livewire\\Component {\n    use \\Filament\\Http\\Livewire\\Concerns\\CanNotify;\n    function a(\$ok) { \$this->notify(\$ok ? 'success' : 'danger', 'Done'); \$this->notify(status: 'success', message: 'x'); }\n}\n");
        $this->file('app/Providers/Panel.php', "<?php\nclass Panel extends PanelProvider { function panel(\$p) { return \$p->id('admin'); } }\n");
        $this->file('config/menu.php', "<?php return ['route' => 'filament.resources.posts.index', 'v' => view('filament.pages.x'), 'g' => config('filament.auth.guard')];\n");
        $this->file('app/Menu.php', "<?php\nrequest()->routeIs('home', 'filament.resources.a.*', 'filament.pages.b'); Route::is(['filament.auth.login', \"filament.pages.c\"]);\n");

        $outcome = (new \Gradus\Upgrade\Rule\FilamentAppCodeRule())->apply($this->dir, self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']));

        self::assertSame(['app/Menu.php', 'app/Uses.php'], $outcome->changedFiles);
        self::assertSame([$cart, $own], [$this->read('app/Cart.php'), $this->read('app/OwnPage.php')]);
        self::assertStringContainsString("Notification::make()->title('Done')->status(\$ok ? 'success' : 'danger')->send();", $this->read('app/Uses.php'));
        self::assertStringNotContainsString('CanNotify', $this->read('app/Uses.php'));
        self::assertSame("<?php\nrequest()->routeIs('home', 'filament.admin.resources.a.*', 'filament.admin.pages.b'); Route::is(['filament.admin.auth.login', \"filament.admin.pages.c\"]);\n", $this->read('app/Menu.php'));
        self::assertStringContainsString('app/Uses.php:5: notify()', $outcome->notes[0]);
        self::assertStringContainsString('app/Shared.php:3: $this->notify() in a trait; app/Uses.php:5: notify(); config/menu.php:1: filament.resources.posts.index.', $outcome->notes[0]);
    }

    public function testEveryRuleOfTheRunnerCanBeMade(): void
    {
        $rules = (new \ReflectionMethod(\Gradus\Upgrade\UpgradeRunner::class, 'laravelRules'))->invoke(null);
        self::assertGreaterThan(50, count($rules));
        // The classes the runner names without importing them would fail only during an upgrade.
        $code = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Upgrade/UpgradeRunner.php');
        preg_match_all('/\b([A-Z]\w+Rule)::setAside/', $code, $m);
        foreach ($m[1] as $name) {
            self::assertStringContainsString("use Gradus\\Upgrade\\Rule\\{$name};", $code);
        }
    }

    public function testFilamentTwosNamesInTheAppsOwnCode(): void
    {
        $this->file('vendor/composer/installed.json', '{"packages": [{"name": "filament/filament", "version": "v2.17.0"}]}');
        $this->file('vendor/filament/filament/resources/views/components/modal/index.blade.php', "<div>\n  old</div>");
        $this->file('vendor/filament/filament/resources/views/components/brand.blade.php', 'Name');
        $this->file('resources/views/vendor/filament/components/modal/index.blade.php', '<div>old</div>');
        $this->file('resources/views/vendor/filament/components/brand.blade.php', '<img src="logo.svg">');
        foreach (['hr', 'user-avatar'] as $view) {
            $this->file("vendor/filament/filament/resources/views/components/{$view}.blade.php", 'x');
            $this->file("resources/views/vendor/filament/components/{$view}.blade.php", 'x');
        }
        $this->file('resources/views/line.blade.php', '<x-filament::hr />');
        \Gradus\Upgrade\Rule\FilamentAppCodeRule::setAside($this->dir);
        $this->file('vendor/filament/support/resources/views/components/modal/index.blade.php', 'new');
        $this->file('vendor/filament/filament/resources/lang/en/pages/dashboard.php', "<?php return ['title' => 'Dashboard'];");
        $this->file('app/Providers/Panel.php', "<?php\nclass Panel extends PanelProvider { function panel(\$p) { return \$p->id('staff'); } }\n");
        $this->file('routes/web.php', "<?php\nreturn [route('filament.pages.dashboard'), redirect()->route(\"filament.resources.posts.edit\", 1), view('filament.pages.dashboard'), route('filament.staff.pages.x'), __('filament::pages/dashboard.title'), __('filament::login.gone')];\n");
        $this->file('resources/views/home.blade.php', "<x-filament::widgets\n  :widgets=\"\$this->getWidgets()\" :columns=\"2\" />\n<x-filament::widgets-old />\n    <x-filament::notification-manager/>\n");
        $this->file('app/Page.php', "<?php\nuse Filament\\Facades\\Filament;\nuse Illuminate\\Support\\Facades\\Route;\nclass Page extends \\Filament\\Pages\\Page\n{\n    public static function getRoutes(): \\Closure\n    {\n        return function () {\n            Route::get('/', static::class)->name(static::getSlug());\n        };\n    }\n    function a(\$user)\n    {\n        \$this->notify('success', 'Saved', true);\n        Filament::notify('primary', 'Hi');\n        \$user->notify(new X());\n        \$this->notify(new X());\n    }\n}\n");
        $this->file('app/Own.php', $own = "<?php\nclass Own extends \\Filament\\Pages\\Page\n{\n    public static function getRoutes(): \\Closure\n    {\n        return function () {\n            Route::get('/', static::class)->middleware('x')->name('y');\n        };\n    }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\FilamentAppCodeRule();
        $step = self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']);

        $outcome = $rule->apply($this->dir, $step);

        self::assertEqualsCanonicalizing(['resources/views/vendor/filament/components/modal/index.blade.php', 'resources/views/vendor/filament/components/user-avatar.blade.php', 'routes/web.php', 'resources/views/home.blade.php', 'app/Page.php'], $outcome->changedFiles);
        self::assertFileDoesNotExist("{$this->dir}/resources/views/vendor/filament/components/modal/index.blade.php");
        self::assertFileExists("{$this->dir}/resources/views/vendor/filament/components/brand.blade.php");
        self::assertStringContainsString('its own version of 1 view(s) of Filament 2 (filament/components/brand.blade.php)', implode('', $outcome->notes));
        self::assertSame("<?php\nreturn [route('filament.staff.pages.dashboard'), redirect()->route(\"filament.staff.resources.posts.edit\", 1), view('filament.pages.dashboard'), route('filament.staff.pages.x'), __('filament-panels::pages/dashboard.title'), __('filament::login.gone')];\n", $this->read('routes/web.php'));
        self::assertSame("<x-filament-widgets::widgets\n  :widgets=\"array_filter(\$this->getWidgets(), fn (\$widget) => (\$widget instanceof \\Filament\\Widgets\\WidgetConfiguration ? \$widget->widget : \$widget)::canView())\" :columns=\"2\" />\n<x-filament::widgets-old />\n", $this->read('resources/views/home.blade.php'));
        $page = $this->read('app/Page.php');
        self::assertStringContainsString("public static function getRoutePath(): string\n    {\n        return '/';\n    }", $page);
        self::assertStringContainsString("\\Filament\\Notifications\\Notification::make()->title('Saved')->success()->send();", $page);
        self::assertStringContainsString("Notification::make()->title('Hi')->status('primary')->send();", $page);
        self::assertStringContainsString("\$user->notify(new X());\n        \$this->notify(new X());", $page);
        self::assertSame($own, $this->read('app/Own.php'));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }

    public function testThePluginsFilamentTwoUsedByItselfAreRegistered(): void
    {
        $this->file('config/filament.php', "<?php return ['path' => null];");
        $this->file('composer.json', '{"require": {"acme/calendar": "^3.0", "acme/new": "^1.0"}}');
        $this->file('vendor/composer/installed.json', json_encode(['packages' => array_map(static fn (string $n) => ['name' => "acme/{$n}", 'install-path' => "../acme/{$n}", 'autoload' => ['psr-4' => ['Acme\\' . ucfirst($n) . '\\' => 'src/']]], ['calendar', 'new', 'indirect'])]));
        foreach (['Calendar', 'New', 'Indirect'] as $name) {
            $this->file('vendor/acme/' . strtolower($name) . "/src/{$name}Plugin.php", "<?php\nnamespace Acme\\{$name};\nuse Filament\\Contracts\\Plugin;\nclass {$name}Plugin implements Plugin { public static function make(): static { return new static(); } }\n");
        }
        $locked = ['filament/filament' => 'v2.17.0', 'acme/calendar' => 'v2.0.0', 'acme/indirect' => 'v2.0.0'];
        $step = self::laravelStep(10, 12, $locked, ['filament/filament' => 'v3.3.0'] + $locked);

        $outcome = (new \Gradus\Upgrade\Rule\FilamentPanelRule())->apply($this->dir, $step);

        $provider = $this->read('app/Providers/Filament/AdminPanelProvider.php');
        self::assertStringContainsString("->plugins([\\Acme\\Calendar\\CalendarPlugin::make()])\n            ->authMiddleware(", $provider);
        self::assertStringContainsString("array_key_exists('path', \$config) ? (string) \$config['path'] : 'admin'", $provider);
        self::assertStringContainsString('(CalendarPlugin)', implode('', $outcome->notes));
    }

    public function testFilamentThreesScriptsReachTheAppsOwnPages(): void
    {
        $layout = "<html>\n<head>\n    @livewireStyles\n    {{-- @livewireScripts --}}\n    @livewireScripts\n</head>\n<body>{{ \$slot }}\n@livewire('notifications')\n</body></html>\n";
        $this->file('resources/views/layouts/app.blade.php', $layout);
        $this->file('resources/views/partials/end.blade.php', "<livewire:scripts />\n");
        $this->file('resources/views/welcome.blade.php', $welcome = "<html><head>\n@livewireStyles\n</head><body>Hello\n@livewireScripts\n</body></html>\n");
        $this->file('resources/views/vendor/filament/base.blade.php', $layout);
        $this->file('resources/js/app.js', "import Alpine from 'alpinejs'\nimport FormsAlpinePlugin from '../../vendor/filament/forms/dist/module.esm'\nimport Notifications from \"../../vendor/filament/notifications/dist/module.esm.js\";\nimport '../../vendor/acme/export/gone.js'\nimport '../../vendor/acme/export/here.js'\n\nAlpine.plugin(FormsAlpinePlugin)\nAlpine.plugin(Notifications);\nAlpine.start()\n");
        $this->file('resources/js/odd.js', $odd = "import Forms from '../../vendor/filament/forms/dist/module.esm'\nwindow.x = Forms\n");
        $this->file('resources/css/app.css', "@import '../../vendor/filament/forms/dist/module.esm.css';\n@tailwind base;\n");
        $this->file('vendor/filament/forms/composer.json', '{}');
        $this->file('vendor/acme/export/here.js', '');
        $this->file('composer.json', "{\n    \"scripts\": {\n        \"post-autoload-dump\": [\n            \"Illuminate\\\\Foundation\\\\ComposerScripts::postAutoloadDump\",\n            \"@php artisan package:discover --ansi\"\n        ],\n        \"post-update-cmd\": [\n            \"@php artisan filament:upgrade\"\n        ]\n    }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\FilamentAssetsRule();
        $step = self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']);
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(self::laravelStep(12, 13, ['filament/filament' => 'v3.3.0'], ['filament/filament' => 'v4.0.0'])));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['composer.json', 'resources/css/app.css', 'resources/js/app.js', 'resources/views/layouts/app.blade.php', 'resources/views/partials/end.blade.php'], $outcome->changedFiles);
        self::assertStringContainsString("    @livewireStyles\n    @filamentStyles\n    {{-- @livewireScripts --}}\n    @livewireScripts\n    @filamentScripts\n</head>", $this->read('resources/views/layouts/app.blade.php'));
        self::assertSame("<livewire:scripts />\n@filamentScripts\n", $this->read('resources/views/partials/end.blade.php'));
        self::assertSame($welcome, $this->read('resources/views/welcome.blade.php'), 'nothing of Livewire on it');
        self::assertSame("import Alpine from 'alpinejs'\nimport '../../vendor/acme/export/gone.js'\nimport '../../vendor/acme/export/here.js'\n\nAlpine.start()\n", $this->read('resources/js/app.js'));
        self::assertSame($odd, $this->read('resources/js/odd.js'), 'used in its own way');
        self::assertSame("@tailwind base;\n", $this->read('resources/css/app.css'));
        self::assertStringContainsString("            \"@php artisan package:discover --ansi\",\n            \"@php artisan filament:upgrade\"\n        ],\n        \"post-update-cmd\"", $this->read('composer.json'));
        $notes = implode("\n", $outcome->notes);
        self::assertStringContainsString('resources/js/app.js imports ../../vendor/acme/export/gone.js', $notes);
        self::assertStringContainsString('resources/js/odd.js imports ../../vendor/filament/forms/dist/module.esm', $notes);
        self::assertStringNotContainsString('here.js', $notes);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'idempotent');
    }

    public function testFilamentsDirectivesGoBesideLivewiresWhereverTheyAre(): void
    {
        $rule = \Gradus\Upgrade\Rule\FilamentAssetsRule::class;
        self::assertSame("@livewireScripts(['nonce' => csp_nonce()])\n@filamentScripts\n", $rule::inView("@livewireScripts(['nonce' => csp_nonce()])\n"));
        self::assertSame("<title>x</title> @livewireStyles @filamentStyles\n\t@stack('modals') @livewireScripts @filamentScripts</body> {{ \$slot }}", $rule::inView("<title>x</title> @livewireStyles\n\t@stack('modals') @livewireScripts</body> {{ \$slot }}"));
        self::assertSame("@livewireScripts(['a' => ':)'])\n@filamentScripts\n", $rule::inView("@livewireScripts(['a' => ':)'])\n"));
        self::assertSame("  @livewireScriptConfig\n  @filamentScripts\n", $rule::inView("  @livewireScriptConfig\n"));
        self::assertSame("a@livewireStyles.test\n", $rule::inView("a@livewireStyles.test\n"));

        $this->file('resources/js/odd.js', "import Forms from '../../vendor/filament/forms/dist/module.esm'\n");
        $this->file('resources/js/mix.js', "// require('../../vendor/filament/forms/dist/module.esm')\nconst F = require('../../vendor/filament/forms/dist/module.esm')\nimport {\n  a\n} from '../../vendor/filament/tables/dist/module.esm'\n");
        $this->file('resources/css/old.css', "/*\n@import '../../vendor/filament/filament/resources/css/app.css';\n*/\n");
        $this->file('resources/css/app.css', "@import '../../vendor/filament/filament/resources/css/app.css';\n@import '../../vendor/filament/filament/resources/css/theme.css';\n");
        $filament = array_values(array_filter(\Gradus\Upgrade\Migration::all(), static fn ($m) => $m->package === 'filament/filament'))[0];
        $at = array_map(static fn (string $f) => implode(':', array_slice(explode(':', $f), 0, 2)), $filament->residueIn($this->dir));
        sort($at);
        self::assertSame(['resources/css/app.css:1', 'resources/js/mix.js:2', 'resources/js/mix.js:5', 'resources/js/odd.js:1'], $at);
    }

    public function testAnAppWithFilamentOnlyInItsPanelKeepsItsLayouts(): void
    {
        $this->file('resources/views/layouts/app.blade.php', $layout = "<html><head>\n@livewireStyles\n</head><body>@yield('content')\n@livewireScripts\n</body></html>\n");
        $this->file('app/Filament/EditUser.php', "<?php\nnamespace App\\Filament;\nclass EditUser extends Base\n{\n    use \\Filament\\Forms\\Concerns\\InteractsWithForms;\n}\n");
        $this->file('app/Filament/Base.php', "<?php\nnamespace App\\Filament;\nclass Base extends \\Filament\\Pages\\Page {}\n");
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['App\\\\' => ['{$this->dir}/app']];\n");
        $this->file('composer.json', '{"scripts": {"post-autoload-dump": ["@php artisan filament:upgrade"]}}');
        $rule = new \Gradus\Upgrade\Rule\FilamentAssetsRule();
        $step = self::laravelStep(10, 12, ['filament/filament' => 'v2.17.0'], ['filament/filament' => 'v3.3.0']);

        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles);

        $this->file('app/Http/Livewire/Pick.php', "<?php\nnamespace App\\Http\\Livewire;\nclass Pick extends \\Livewire\\Component\n{\n    use \\Filament\\Forms\\Concerns\\InteractsWithForms;\n}\n");
        self::assertSame(['resources/views/layouts/app.blade.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertNotSame($layout, $this->read('resources/views/layouts/app.blade.php'));
    }

    public function testTheAuthenticationRedirectGetsTheRequest(): void
    {
        $this->file('app/Exceptions/Handler.php', "<?php\nuse Illuminate\\Auth\\AuthenticationException;\nclass Handler {\n    protected function unauthenticated(\$request, AuthenticationException \$exception)\n    {\n        return redirect()->guest(\$exception->redirectTo() ?? route('login'));\n    }\n    function other(\$e) { return \$e->redirectTo(); }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\AuthenticationRedirectRule();

        self::assertSame(['app/Exceptions/Handler.php'], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles);
        self::assertStringContainsString('guest($exception->redirectTo($request) ??', $this->read('app/Exceptions/Handler.php'));
        self::assertStringContainsString('return $e->redirectTo(); }', $this->read('app/Exceptions/Handler.php'));
    }

    public function testTheLocalDiskStaysWhereLaravelElevenHadIt(): void
    {
        $rule = new \Gradus\Upgrade\Rule\LocalDiskRootRule();
        self::assertTrue($rule->appliesTo(self::laravelStep(11, 12)));
        self::assertFalse($rule->appliesTo(self::laravelStep(10, 12)), 'Laravel 10 gave no disk of its own');
        foreach (["<?php\nreturn [\n    'default' => 'media',\n    'disks' => [\n        'media' => ['driver' => 'local', 'root' => public_path('media')],\n    ],\n];\n", "<?php\nreturn array('disks' => array('media' => ['driver' => 's3']));\n", "<?php\nreturn ['default' => 's3'];\n", null] as $code) {
            @unlink("{$this->dir}/config/filesystems.php");
            $this->file('config/app.php', "<?php\nreturn [];\n");
            if ($code !== null) {
                $this->file('config/filesystems.php', $code);
            }
            self::assertSame(['config/filesystems.php'], $rule->apply($this->dir, self::laravelStep(11, 12))->changedFiles);
            $new = $this->read('config/filesystems.php');
            self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($new), $new);
            self::assertStringContainsString("'root' => storage_path('app'),", $new);
            self::assertSame([], $rule->apply($this->dir, self::laravelStep(11, 12))->changedFiles, 'idempotent');
        }
        $this->file('config/filesystems.php', "<?php\nreturn ['disks' => [...disks()]];\n");
        $outcome = $rule->apply($this->dir, self::laravelStep(11, 12));
        self::assertSame([], $outcome->changedFiles);
        self::assertCount(1, $outcome->notes);
    }

    public function testTheSortableScriptGetsItsReleaseForLivewireThree(): void
    {
        $tag = static fn (string $src, string $more = ''): string => "<script src=\"https://{$src}/dist/livewire-sortable.js\"{$more}></script>\n";
        $this->file('resources/views/a.blade.php', $tag('unpkg.com/@nextapps-be/livewire-sortablejs@0.2.0') . $tag('cdn.jsdelivr.net/gh/livewire/sortable@v0.x.x') . $tag('cdn.jsdelivr.net/gh/livewire/sortable@v1.0.0') . $tag('unpkg.com/@nextapps-be/livewire-sortablejs@0.3.6'));
        $this->file('resources/views/b.blade.php', $b = $tag('unpkg.com/@nextapps-be/livewire-sortablejs@0.2.0', ' integrity="sha384-x"'));
        $this->file('package.json', '{"devDependencies": {"livewire-sortable": "^0.2.2", "@nextapps-be/livewire-sortablejs": "^0.4.0"}}');
        $rule = new \Gradus\Upgrade\Rule\LivewireSortableRule();
        $outcome = $rule->apply($this->dir, self::laravelStep(11, 12));

        self::assertSame(['resources/views/a.blade.php'], $outcome->changedFiles);
        self::assertSame($tag('unpkg.com/@nextapps-be/livewire-sortablejs@0.4.1') . $tag('cdn.jsdelivr.net/gh/livewire/sortable@v1.0.0') . $tag('cdn.jsdelivr.net/gh/livewire/sortable@v1.0.0') . $tag('unpkg.com/@nextapps-be/livewire-sortablejs@0.3.6'), $this->read('resources/views/a.blade.php'));
        self::assertSame($b, $this->read('resources/views/b.blade.php'));
        self::assertCount(2, $outcome->notes);
        self::assertStringContainsString('npm install livewire-sortable@^1.0', $outcome->notes[1]);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(11, 12))->changedFiles, 'idempotent');
    }

    public function testOnlyTheDiskLaravelTwelveServedKeepsServing(): void
    {
        $this->file('config/filesystems.php', "<?php\nreturn ['disks' => [\n    'local' => ['driver' => 'local', 'serve' => true],\n    'temp' => ['driver' => 'local', 'serve' => true],\n    'public' => ['driver' => 'local', 'url' => env('APP_URL').'/storage'],\n    'other' => ['driver' => 'local', 'serve' => true, 'url' => 'http://x.test/files'],\n]];\n");
        $rule = new \Gradus\Upgrade\Rule\ServedDisksRule();

        self::assertSame(['config/filesystems.php'], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles);
        $code = $this->read('config/filesystems.php');
        self::assertStringContainsString("'local' => ['driver' => 'local', 'serve' => false /*", $code);
        self::assertStringContainsString("'temp' => ['driver' => 'local', 'serve' => true],", $code);
        self::assertStringContainsString("'serve' => true, 'url' => 'http://x.test/files'", $code);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles, 'idempotent');
    }

    public function testTheSignatureRulesLookOnlyWhereTheyAreToldWhenGivenFolders(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Lib\\\\' => ['{$this->dir}/vendor/acme/lib/src']];\n");
        $this->file('vendor/acme/lib/src/Page.php', "<?php\nnamespace Lib;\nclass Page { protected static string|\\BackedEnum|null \$icon = null; }\n");
        $code = "<?php\nnamespace X;\nclass Themes extends \\Lib\\Page { protected static ?string \$icon = 'a'; }\n";
        $this->file('packages/hasnayeen/themes/src/Themes.php', $code);
        $this->file('app/Themes.php', $code);

        $outcome = (new \Gradus\Upgrade\Rule\VendorPropertyTypesRule(['packages/hasnayeen/themes']))->apply($this->dir, self::laravelStep(11, 12));

        self::assertSame(['packages/hasnayeen/themes/src/Themes.php'], $outcome->changedFiles);
        self::assertSame($code, $this->read('app/Themes.php'));
    }

    public function testTelescopeFiveMigrationsBelongToTheApp(): void
    {
        $rule = new \Gradus\Upgrade\Rule\FirstPartyMigrationsRule();
        $step = self::laravelStep(9, 12, ['laravel/telescope' => 'v4.17.0'], ['laravel/telescope' => 'v5.29.0']);
        $file = 'database/migrations/2018_08_08_100000_create_telescope_entries_table.php';
        $this->file("vendor/laravel/telescope/{$file}", '<?php');
        $this->file('database/migrations/2020_01_01_000000_x.php', '<?php');
        self::assertTrue($rule->appliesTo($step));
        self::assertSame([$file], $rule->apply($this->dir, $step)->changedFiles);
        unlink("{$this->dir}/{$file}");

        $this->file('app/Providers/TelescopeServiceProvider.php', "<?php\n        Telescope::ignoreMigrations();\n        Telescope::night();\n");
        self::assertSame(['app/Providers/TelescopeServiceProvider.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame("<?php\n        Telescope::night();\n", $this->read('app/Providers/TelescopeServiceProvider.php'));
    }

    public function testCarbonThreeAmountsFromSettingsAreNumbersAlsoInModules(): void
    {
        $this->file('composer.json', (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/', 'Acme\\Shop\\' => './packages/Acme/Shop/src', 'Root\\' => '']]]));
        $this->file('packages/Acme/Shop/src/Provider.php', "<?php\n\$a = now()->addSeconds(config('api.ttl'))->subDays(env('DAYS', 3));\n\$b = now()->addMinutes(\$minutes)->addHours(2);\n\$c = \$cart->addItem(config('x'));\n");
        $this->file('packages/Acme/Shop/src/vendor/x.php', "<?php\nnow()->addSeconds(config('api.ttl'));\n");

        $outcome = (new \Gradus\Upgrade\Rule\CarbonNumericStringsRule())->apply($this->dir, self::laravelStep(11, 12));

        self::assertSame(['packages/Acme/Shop/src/Provider.php'], $outcome->changedFiles);
        self::assertSame("<?php\n\$a = now()->addSeconds((int) config('api.ttl'))->subDays((int) env('DAYS', 3));\n\$b = now()->addMinutes(\$minutes)->addHours(2);\n\$c = \$cart->addItem(config('x'));\n", $this->read('packages/Acme/Shop/src/Provider.php'));
    }

    public function testPassportThirteenWantsItsKeysToItself(): void
    {
        $rule = new \Gradus\Upgrade\Rule\PassportKeyPermissionsRule();
        $step = self::laravelStep(12, 13, ['laravel/passport' => 'v12.4.2'], ['laravel/passport' => 'v13.14.0']);
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(self::laravelStep(10, 12, ['laravel/passport' => 'v11.0.0'], ['laravel/passport' => 'v12.4.2'])));
        $this->file('app/Providers/AuthServiceProvider.php', "<?php\nPassport::hashClientSecrets();\n");
        self::assertSame([], $rule->apply($this->dir, $step)->notes, 'no key files: they are in .env');
        unlink("{$this->dir}/app/Providers/AuthServiceProvider.php");
        self::assertStringContainsString('passport:hash', $rule->apply($this->dir, $step)->notes[0]);

        $this->file('storage/oauth-private.key', 'x');
        chmod("{$this->dir}/storage/oauth-private.key", 0644);

        self::assertStringContainsString('chmod 600 storage/oauth-*.key', implode(' ', $rule->apply($this->dir, $step)->notes));
        clearstatcache();
        self::assertSame(0600, fileperms("{$this->dir}/storage/oauth-private.key") & 0777);
    }

    public function testGuestsStillGoToTheLoginPageOnLaravelThirteen(): void
    {
        $rule = new \Gradus\Upgrade\Rule\GuestRedirectRule();
        $step = self::laravelStep(12, 13);
        $provider = "<?php\nclass AppServiceProvider {\n    public function boot(): void\n    {\n        \$a = 1;\n    }\n}\n";
        $this->file('bootstrap/app.php', '<?php $app = new Illuminate\Foundation\Application();');
        $this->file('app/Providers/AppServiceProvider.php', $provider);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'no login route');

        $this->file('routes/web.php', "<?php\nRoute::get('login', 'X')->name('login');\n");
        self::assertSame(['app/Providers/AppServiceProvider.php'], $rule->apply($this->dir, $step)->changedFiles);
        $code = $this->read('app/Providers/AppServiceProvider.php');
        self::assertStringContainsString("\\Illuminate\\Auth\\AuthenticationException::redirectUsing(static fn () => route('login'));\n\n        \$a = 1;", $code);
        self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($code));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'once');

        $this->file('app/Providers/AppServiceProvider.php', $provider);
        $this->file('app/Http/Middleware/Authenticate.php', "<?php\nuse Illuminate\\Auth\\Middleware\\Authenticate as Middleware;\nclass Authenticate extends Middleware { protected function redirectTo(\$r) { return route('login'); } }\n");
        self::assertSame(['app/Providers/AppServiceProvider.php'], $rule->apply($this->dir, $step)->changedFiles, 'a package may have a middleware of its own');

        $this->file('app/Providers/AppServiceProvider.php', $provider);
        $this->file('bootstrap/app.php', '<?php return Application::configure()->create();');
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'the framework does it');
    }

    public function testPassportThirteenContractAndAuthorizationPage(): void
    {
        $rule = new \Gradus\Upgrade\Rule\PassportThirteenRule();
        $step = self::laravelStep(12, 13, ['laravel/passport' => 'v12.4.2'], ['laravel/passport' => 'v13.14.0']);
        $head = "<?php\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\nuse Laravel\\Passport\\HasApiTokens;\n";
        $this->file('app/User.php', $head . "class User extends Authenticatable implements A, B\n{\n    use HasApiTokens;\n}\n");
        $this->file('app/Admin.php', $head . "class Admin extends Authenticatable {\n    use HasApiTokens;\n}\n");
        $this->file('app/Own.php', $own = $head . "class Own extends Authenticatable {\n    use HasApiTokens;\n    function tokens() {}\n}\n");
        $this->file('app/Providers/AppServiceProvider.php', "<?php\nclass AppServiceProvider {\n    function boot() {}\n}\n");

        $this->file('resources/views/vendor/passport/authorize.twig', 'x');
        self::assertSame(['app/Admin.php', 'app/User.php', 'app/Providers/AppServiceProvider.php'], $rule->apply($this->dir, $step)->changedFiles, 'the app has its own page');
        self::assertStringContainsString("implements A, B, \\Laravel\\Passport\\Contracts\\OAuthenticatable\n", $this->read('app/User.php'));
        self::assertStringContainsString('extends Authenticatable implements \Laravel\Passport\Contracts\OAuthenticatable {', $this->read('app/Admin.php'));
        self::assertSame($own, $this->read('app/Own.php'), 'its own tokens() may not match the contract');
        self::assertStringContainsString("\\Laravel\\Passport\\Passport::authorizationView('vendor.passport.authorize');", $this->read('app/Providers/AppServiceProvider.php'));
        self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($this->read('app/Providers/AppServiceProvider.php')));
        self::assertEquals(new \Gradus\Upgrade\Rule\RuleOutcome(), $rule->apply($this->dir, $step), 'once');

        unlink("{$this->dir}/resources/views/vendor/passport/authorize.twig");
        unlink("{$this->dir}/app/Providers/AppServiceProvider.php");
        $outcome = $rule->apply($this->dir, $step);
        self::assertSame(['resources/views/vendor/passport/authorize.blade.php'], $outcome->changedFiles, 'Passport 12\'s own page');
        self::assertStringContainsString('MIT License', $this->read('resources/views/vendor/passport/authorize.blade.php'));
        self::assertStringContainsString('Passport::authorizationView', $outcome->notes[0]);
    }

    public function testLivewireThreeFieldsKeepUpdating(): void
    {
        $convert = \Gradus\Upgrade\Rule\LivewireModelRule::convert(...);
        foreach ([
            '<input wire:model="q">' => '<input wire:model.live="q">',
            '<input wire:model.debounce.500ms="q">' => '<input wire:model.live.debounce.500ms="q">',
            '<x-input wire:model.defer="state.name" />' => '<x-input wire:model="state.name" />',
            '<input wire:model.lazy="q">' => '<input wire:model.lazy="q">',
            '<input wire:model.live="q" :wire:model="$x">' => '<input wire:model.live="q" :wire:model="$x">',
            "{ open: @entangle('open'), b: @entangle('b').defer }" => "{ open: @entangle('open').live, b: @entangle('b') }",
            "{ show: @entangle(\$attributes->wire('model')).defer }" => "{ show: @entangle(\$attributes->wire('model')) }",
            "{ show: @entangle(\$attributes->wire('model')) }" => "{ show: @entangle(\$attributes->wire('model')) }",
            "\$wire.entangle('a.b')" => "\$wire.entangle('a.b').live",
            'wire:model in a sentence' => 'wire:model in a sentence',
        ] as $before => $after) {
            self::assertSame($after, $convert($before));
        }
        self::assertTrue((new \Gradus\Upgrade\Rule\LivewireModelRule())->appliesTo(self::laravelStep(10, 12, ['livewire/livewire' => 'v2.12.6'], ['livewire/livewire' => 'v3.8.15'])));
        self::assertFalse((new \Gradus\Upgrade\Rule\LivewireModelRule())->appliesTo(self::laravelStep(11, 12, ['livewire/livewire' => 'v3.1.0'], ['livewire/livewire' => 'v3.8.15'])));
    }

    public function testLivewireThreeViewsWithSeveralTopElementsGetOne(): void
    {
        $roots = \Gradus\Upgrade\Rule\LivewireRootRule::roots(...);
        foreach ([
            ['<div><p>a</p></div>', 1],
            ["<title>Home</title>\n<div>a</div>", 2],
            ["<div :class=\"a > b ? 'x' : 'y'\" @if(\$a > 1) hidden @endif><br><img src=\"a\"></div>\n<script>'<p>'</script>", 1],
            ["{{-- <p> --}}\n@if(\$a)\n<div>a</div>\n@else\n<p>b</p>\n@endif", 1],
            ["@foreach(\$a as \$b)\n<p>{{ \$b }}</p>\n@endforeach", 2],
            ["<div>a</div>\n@push('js')\n<p>b</p>\n@endpush", 1],
            ["<x-slot name=\"header\"><h1>a</h1></x-slot>\n<div>a</div>", 1],
            ["<div>a</div>\n@include('modal')", 2],
            ['<div><p>a</div>', null],
            ["@extends('app')\n<div>a</div>\n<div>b</div>", null],
        ] as [$view, $count]) {
            self::assertSame($count, $roots($view), $view);
        }

        $this->file('app/Http/Livewire/Page.php', "<?php\nnamespace App\\Http\\Livewire;\nclass Page extends \\Livewire\\Component {\n    public function render() { return view('pages.home'); }\n}\n");
        $this->file('app/Http/Livewire/Box/FileList.php', "<?php\nnamespace App\\Http\\Livewire\\Box;\nuse Livewire\\Component;\nclass FileList extends Component {}\n");
        $two = "<div>a</div>\n<div>b</div>\n";
        foreach (['pages/home', 'livewire/box/file-list', 'welcome'] as $view) {
            $this->file("resources/views/{$view}.blade.php", $two);
        }
        // A component that only fills a slot of the layout puts nothing there.
        $this->file('resources/views/components/title.blade.php', "@props(['title'])\n@if(\$title)\n<x-slot name=\"header\"><h1>{{ \$title }}</h1></x-slot>\n@endif\n");
        self::assertSame(1, $roots("<x-title title=\"a\" />\n<div>a</div>", "{$this->dir}/resources/views"));
        self::assertSame(2, $roots("<x-unknown />\n@include('components.title')\n<div>a</div>", "{$this->dir}/resources/views"));

        $outcome = (new \Gradus\Upgrade\Rule\LivewireRootRule())->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['resources/views/livewire/box/file-list.blade.php', 'resources/views/pages/home.blade.php'], $outcome->changedFiles);
        self::assertSame("<div style=\"display: contents\">\n{$two}</div>\n", $this->read('resources/views/pages/home.blade.php'));
        $wrap = \Gradus\Upgrade\Rule\LivewireRootRule::wrap(...);
        self::assertSame("<div style=\"display: contents\">\n<script>a()</script>\n</div>\n", $wrap("<script>a()</script>\n"));
        self::assertSame('{{ $text }}', $wrap('{{ $text }}'));
        self::assertSame($two, $this->read('resources/views/welcome.blade.php'), 'not a component\'s view');
    }

    public function testARoutesFileLoadedTwiceIsToldOnce(): void
    {
        $group = static fn (string $name, string $first, string $last) => [$name => [
            ['name' => $name, 'uri' => $first, 'methods' => ['GET'], 'winner' => false],
            ['name' => $name, 'uri' => $last, 'methods' => ['GET'], 'winner' => true],
        ]];
        $twice = static fn (array $groups) => (new \ReflectionMethod(\Gradus\Upgrade\Rule\DuplicateRouteNamesRule::class, 'loadedTwice'))->invoke(null, $groups);
        $web = [...$group('home', 'api', '/'), ...$group('login', 'api/login', 'login'), ...$group('posts.show', 'api/posts/{post}', 'posts/{post}')];

        self::assertSame(['api' => ['home', 'login', 'posts.show']], $twice([...$web, ...$group('shop', 'store', 'shop')]));
        self::assertSame([], $twice(array_slice($web, 0, 2)), 'two may be a coincidence');
    }

    public function testLivewireThreeComponentIds(): void
    {
        $component = static fn (string $name, string $body) => "<?php\nnamespace App\\Http\\Livewire;\nuse Livewire\\Component;\nclass {$name} extends Component {\n{$body}\n}\n";
        $this->file('app/Http/Livewire/Menu.php', $component('Menu', 'public function a() { return [$this->id, "a-$this->id", "b-{$this->id}", $this->idea]; }'));
        $this->file('app/Http/Livewire/Edit.php', $component('Edit', 'public $id; public function a() { return $this->id; }'));
        $this->file('app/Http/Livewire/Load.php', $component('Load', 'public function mount($id) { $this->id = $id; }'));
        foreach (['menu', 'edit', 'load', 'other'] as $view) {
            $this->file("resources/views/livewire/{$view}.blade.php", "<div id=\"{{ \$this->id }}\">{{ \$this->idea }}</div>\n");
        }

        $outcome = (new \Gradus\Upgrade\Rule\LivewireIdRule())->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['app/Http/Livewire/Menu.php', 'resources/views/livewire/menu.blade.php'], $outcome->changedFiles);
        self::assertStringContainsString('[$this->getId(), "a-{$this->getId()}", "b-{$this->getId()}", $this->idea]', $this->read('app/Http/Livewire/Menu.php'));
        self::assertSame("<div id=\"{{ \$this->getId() }}\">{{ \$this->idea }}</div>\n", $this->read('resources/views/livewire/menu.blade.php'));
    }

    public function testLivewireThreePageOfAPaginatedComponent(): void
    {
        $component = static fn (string $name, string $body) => "<?php\nnamespace App\\Http\\Livewire;\nuse Livewire\\Component;\nuse Livewire\\WithPagination;\nclass {$name} extends Component {\n{$body}\n}\n";
        $this->file('app/Http/Livewire/Users.php', $component('Users', 'use WithPagination; public function a() { return "p$this->page" . $this->page; }'));
        $this->file('app/Http/Livewire/Wizard.php', $component('Wizard', 'public function a() { return $this->page; }'));
        $this->file('app/Http/Livewire/Search.php', $component('Search', 'use WithPagination; public function a() { $this->page = 1; return $this->page; }'));
        $this->file('resources/views/livewire/users.blade.php', "<div>{{ \$this->page }}</div>\n");

        $outcome = (new \Gradus\Upgrade\Rule\LivewireIdRule())->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['app/Http/Livewire/Users.php', 'resources/views/livewire/users.blade.php'], $outcome->changedFiles);
        self::assertStringContainsString('"p{$this->getPage()}" . $this->getPage()', $this->read('app/Http/Livewire/Users.php'));
        self::assertSame("<div>{{ \$this->getPage() }}</div>\n", $this->read('resources/views/livewire/users.blade.php'));
        self::assertCount(1, $outcome->notes);
        self::assertStringContainsString('Search.php', $outcome->notes[0]);
    }

    public function testLivewireThreeKeepsThePageInTheAddressByItself(): void
    {
        $component = static fn (string $name, string $body) => "<?php\nnamespace App\\Http\\Livewire;\nuse Livewire\\Component;\nclass {$name} extends Component {\n{$body}\n}\n";
        $this->file('app/Http/Livewire/Users.php', $component('Users', "    protected \$queryString = [\n        'q' => ['except' => ''],\n        'page' => ['except' => 1],\n        'sort',\n    ];"));
        $this->file('app/Http/Livewire/Logs.php', $component('Logs', "    protected \$queryString = ['page', 'q' => ['as' => 'page']];"));
        $this->file('app/Http/Livewire/Own.php', $own = $component('Own', "    public \$page = 1;\n    protected \$queryString = ['page'];"));

        $outcome = (new \Gradus\Upgrade\Rule\LivewireIdRule())->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['app/Http/Livewire/Logs.php', 'app/Http/Livewire/Users.php'], $outcome->changedFiles);
        self::assertStringContainsString("[\n        'q' => ['except' => ''],\n        'sort',\n    ];", $this->read('app/Http/Livewire/Users.php'));
        self::assertStringContainsString("\$queryString = ['q' => ['as' => 'page']];", $this->read('app/Http/Livewire/Logs.php'));
        self::assertSame($own, $this->read('app/Http/Livewire/Own.php'));
    }

    public function testLivewireThreeMethodsNamedLikeItsBrowserFunctions(): void
    {
        $component = static fn (string $name, string $body) => "<?php\nnamespace App\\Http\\Livewire;\nuse Livewire\\Component;\nclass {$name} extends Component {\n{$body}\n}\n";
        $this->file('app/Http/Livewire/Files.php', $component('Files', 'public function upload() { $file->upload(); } public function again() { $this->upload(); }'));
        $this->file('app/Http/Livewire/Heard.php', $component('Heard', 'protected $listeners = ["x" => "upload"]; public function upload() {}'));
        $this->file('app/Http/Livewire/Quiet.php', $component('Quiet', 'public function set() {}'));
        $view = "<div><b wire:click.prevent=\"upload\" wire:target=\"photo, upload\"><i wire:submit='upload(1)'><u wire:click=\"uploadAll\"><input wire:model=\"upload\"></div>\n";
        foreach (['files', 'heard', 'quiet'] as $name) {
            $this->file("resources/views/livewire/{$name}.blade.php", $view);
        }
        $rule = new \Gradus\Upgrade\Rule\LivewireMethodNamesRule();

        self::assertSame(['app/Http/Livewire/Files.php', 'resources/views/livewire/files.blade.php'], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles);
        self::assertStringContainsString('function runUpload() { $file->upload(); } public function again() { $this->runUpload(); }', $this->read('app/Http/Livewire/Files.php'));
        self::assertSame("<div><b wire:click.prevent=\"runUpload\" wire:target=\"photo, runUpload\"><i wire:submit='runUpload(1)'><u wire:click=\"uploadAll\"><input wire:model=\"upload\"></div>\n", $this->read('resources/views/livewire/files.blade.php'));
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles, 'idempotent');

        $this->file('app/Http/Livewire/Stars.php', $component('Stars', 'public function render() { $y->getId(); return view("livewire.stars", [$this->getId($x)]); } public function getId($favorite) { return $this->id; }'));
        $this->file('resources/views/livewire/stars.blade.php', "<div>{{ \$this->getId(1) }}</div>\n");
        self::assertSame(['app/Http/Livewire/Stars.php', 'resources/views/livewire/stars.blade.php'], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles);
        self::assertStringContainsString('$y->getId(); return view("livewire.stars", [$this->ownGetId($x)]); } public function ownGetId($favorite)', $this->read('app/Http/Livewire/Stars.php'));
        self::assertSame("<div>{{ \$this->ownGetId(1) }}</div>\n", $this->read('resources/views/livewire/stars.blade.php'));
    }

    public function testLivewireThreeViewsNamedInAVariableAndEmptyOnesGetARoot(): void
    {
        $this->file('app/Http/Livewire/Browser.php', "<?php\nnamespace App\\Http\\Livewire;\nclass Browser extends \\Livewire\\Component {\n public \$menu = []; public \$rows = [];\n public function render() { \$view = 'livewire.none'; if (x()) { \$view = 'livewire.two'; } foreach (items() as \$item) { \$item->isActive(); \$this->menu[] = \$item; } foreach (rows() as \$row) { \$row->id; \$this->rows[] = \$row; } return view(\$view); }\n}\n");
        $this->file('resources/views/livewire/none.blade.php', "\n");
        $this->file('resources/views/livewire/two.blade.php', "<b></b><i></i>\n");
        $changed = (new \Gradus\Upgrade\Rule\LivewireRootRule())->apply($this->dir, self::laravelStep(10, 12))->changedFiles;
        self::assertSame(['resources/views/livewire/none.blade.php', 'resources/views/livewire/two.blade.php'], $changed);
        self::assertStringStartsWith('<div style="display: contents">', $this->read('resources/views/livewire/none.blade.php'));

        $notes = (new \Gradus\Upgrade\Rule\LivewirePropertiesRule())->apply($this->dir, self::laravelStep(10, 12))->notes;
        self::assertCount(1, $notes, 'rows with an id are models, which Livewire 3 keeps');
        self::assertStringContainsString('$menu collects objects', $notes[0]);
    }

    public function testLivewireThreeAndTheAppShareOneAlpine(): void
    {
        $this->file('resources/js/app.js', "import './bootstrap';\nimport Alpine from 'alpinejs';\nimport focus from '@alpinejs/focus';\n\nwindow.Alpine = Alpine;\nAlpine.plugin(focus);\n\nAlpine.start();\n");
        $this->file('resources/js/old.js', "require('./bootstrap');\n\nrequire('alpinejs');\n");
        $this->file('resources/js/none.js', "// import Alpine from 'alpinejs'\n");
        $this->file('resources/js/odd.js', "window.Alpine = require('alpinejs').default;\n");
        $this->file('resources/views/layouts/app.blade.php', "<head>\n    <script defer src=\"https://unpkg.com/@alpinejs/focus@3.x.x/dist/cdn.min.js\"></script>\n    <script defer src=\"https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js\"></script>\n</head>\n@livewireScripts\n");
        $this->file('resources/views/layouts/guest.blade.php', "<script src=\"{{ asset('vendor/alpine.js') }}\" integrity=\"sha\" defer></script>\n{{-- <script src=\"/alpine.js\"></script> --}}\n");
        $rule = new \Gradus\Upgrade\Rule\LivewireAlpineRule();
        $outcome = $rule->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['resources/js/app.js', 'resources/js/old.js', 'resources/views/layouts/app.blade.php', 'resources/views/layouts/guest.blade.php'], $outcome->changedFiles);
        $app = $this->read('resources/js/app.js');
        self::assertStringContainsString("import OwnAlpine from 'alpinejs';\n", $app);
        self::assertStringContainsString("const Alpine = window.Livewire ? window.Alpine : OwnAlpine;\nimport focus from '@alpinejs/focus';\n\nwindow.Alpine = Alpine;\nAlpine.plugin(focus);\n\ndocument.readyState === 'loading' ? ", $app);
        self::assertStringEndsWith(": window.Livewire || Alpine.start();\n", $app);
        self::assertStringContainsString("() => window.Livewire || require('alpinejs')) : window.Livewire || require('alpinejs');", $this->read('resources/js/old.js'));
        self::assertSame("<head>\n    <script defer src=\"https://unpkg.com/@alpinejs/focus@3.x.x/dist/cdn.min.js\"></script>\n</head>\n@livewireScripts\n", $this->read('resources/views/layouts/app.blade.php'));
        $guest = $this->read('resources/views/layouts/guest.blade.php');
        self::assertStringContainsString("if (!window.Livewire) { var s = document.createElement('script'); s.integrity = \"sha\"; s.src = \"{{ asset('vendor/alpine.js') }}\";", $guest);
        self::assertStringEndsWith("{{-- <script src=\"/alpine.js\"></script> --}}\n", $guest);
        self::assertCount(2, $outcome->notes);
        self::assertStringStartsWith('resources/js/odd.js: ', $outcome->notes[0]);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles, 'idempotent');
    }

    public function testLivewireThreeDeclaresThePropertiesAComponentWrites(): void
    {
        $head = "<?php\nnamespace App\\Http\\Livewire;\nuse Livewire\\Component;\n";
        $livewire = 'vendor/livewire/livewire/src';
        $this->file("{$livewire}/Component.php", "<?php\nnamespace Livewire;\nabstract class Component { protected \$listeners = []; }\n");
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Livewire\\\\' => ['{$this->dir}/{$livewire}'], 'App\\\\' => ['{$this->dir}/app']];\n");
        $this->file('app/Http/Livewire/Chat.php', $head . <<<'PHP'
            class Chat extends Component
            {
                public $open; // shown
                protected $rows = 10;

                public function load() { $this->count = 1; $this->open = true; [$this->first, $x] = [1, 2]; foreach ([1] as $this->last) {} $this->id = 3; $this->rules = []; }
                public function calc() { $this->sum = 1; $this->tags[] = 1; $o = new class { function f() { $this->inner = 1; } }; }
                public function getSumProperty() { return 2; }
                public function render() { return view('chat', ['count' => $this->count]); }
            }

            PHP);
        $this->file('app/Http/Livewire/Bare.php', $head . "class Bare extends Component\n{\n    use Sorts;\n\n    public function a() { \$this->total = 1; }\n}\n");
        $this->file('app/Http/Livewire/Sorts.php', "<?php\nnamespace App\\Http\\Livewire;\ntrait Sorts {\n    public \$by;\n    public function s() { \$this->by = 1; \$this->order = 2; }\n}\n");
        $this->file('app/Http/Livewire/Empty1.php', $head . "class Empty1 extends Component {\n    public function mount() { \$this->x = 1; }\n}\n");
        $this->file('app/Http/Livewire/Given.php', $head . "class Given extends Component {\n    function a() { \$this->list = 1; \$this->data = ['u' => User::paginate(2)]; }\n    function render() { return view('v', ['list' => User::all()]); }\n}\n");
        $this->file('app/Http/Livewire/Base.php', $head . "class Base extends Component {\n    function a() { \$this->title = 1; \$this->own = 2; }\n}\n");
        $this->file('app/Http/Livewire/Child.php', "<?php\nnamespace App\\Http\\Livewire;\nclass Child extends Base {\n    protected string \$title = 'a';\n}\n");
        $rule = new \Gradus\Upgrade\Rule\LivewirePropertiesRule();

        $outcome = $rule->apply($this->dir, self::laravelStep(10, 12));

        self::assertSame(['app/Http/Livewire/Bare.php', 'app/Http/Livewire/Base.php', 'app/Http/Livewire/Chat.php', 'app/Http/Livewire/Empty1.php'], $outcome->changedFiles);
        self::assertStringContainsString("    public \$open; // shown\n    public \$count;\n    public \$first;\n    public \$last;\n    protected \$rows = 10;\n", $this->read('app/Http/Livewire/Chat.php'));
        self::assertStringNotContainsString('public $sum', $this->read('app/Http/Livewire/Chat.php'), 'a computed property would be hidden');
        self::assertStringContainsString("    use Sorts;\n\n    public \$total;\n    public \$order;\n\n    public function a()", $this->read('app/Http/Livewire/Bare.php'));
        self::assertStringContainsString("extends Component {\n    public \$x;\n\n    public function mount()", $this->read('app/Http/Livewire/Empty1.php'));
        self::assertStringContainsString('public $own;', $this->read('app/Http/Livewire/Base.php'));
        self::assertStringNotContainsString('public $title', $this->read('app/Http/Livewire/Base.php'), 'a class below declares it its own way');
        self::assertCount(2, $outcome->notes);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(10, 12))->changedFiles, 'idempotent');
    }

    public function testLarapexChartsNineTakesTheValuesFirst(): void
    {
        $convert = \Gradus\Upgrade\Rule\LarapexChartsRule::convert(...);
        $code = "<?php\nuse ArielMejiaDev\\LarapexCharts\\LarapexChart;\n\$c->addData('Sales', \$sales)->addData(__('Costs'), [1, 2])->addData([3])->addData([4], 'New');\n";

        self::assertSame(str_replace(["'Sales', \$sales", "__('Costs'), [1, 2]"], ["\$sales, 'Sales'", "[1, 2], __('Costs')"], $code), $convert($code));
        self::assertSame("<?php\n\$c->addData('Sales', \$sales);\n", $convert("<?php\n\$c->addData('Sales', \$sales);\n"), 'not this library');
    }

    public function testFlasherTwoReadsItsConfigWithNewNames(): void
    {
        $convert = \Gradus\Upgrade\Rule\FlasherConfigRule::convert(...);
        $old = <<<'PHP'
            <?php
            return array(
                'default' => 'flasher',
                /* The script, from a CDN */
                'root_script' => array('cdn' => 'https://cdn.test/f.js', 'local' => '/vendor/flasher/flasher.min.js'),
                'styles' => array('cdn' => 'https://cdn.test/f.css', 'local' => '/vendor/flasher/flasher.min.css'),
                /* CDN or not */
                'use_cdn' => true, // yes
                'auto_translate' => false,
                'auto_render' => true,
                'flash_bag' => array(
                    'enabled' => true,
                    'mapping' => array('error' => array('danger')),
                ),
                'filter_criteria' => array('limit' => 5),
            );
            PHP;
        $new = $convert($old);

        self::assertSame([
            'default' => 'flasher', 'main_script' => '/vendor/flasher/flasher.min.js', 'styles' => ['/vendor/flasher/flasher.min.css'],
            'translate' => false, 'inject_assets' => true, 'flash_bag' => ['error' => ['danger']], 'filter' => ['limit' => 5],
        ], eval('?>' . $new));
        self::assertStringNotContainsString('CDN', $new);
        self::assertStringNotContainsString('// yes', $new);
        self::assertSame($new, $convert($new), 'a file of version 2 stays as it is');
        $off = eval('?>' . $convert(str_replace("'enabled' => true", "'enabled' => false", $old)));
        self::assertFalse($off['flash_bag']);
    }

    public function testBackpackSixTakesThePanelsSettingsFromUi(): void
    {
        $base = <<<'PHP'
            <?php
            return [
                // Name of the panel
                'project_name' => 'My Desks', // shown in the menu
                /* Who can register */
                'registration_open' => false,
                'styles' => ['packages/backpack/base/css/bundle.css', 'css/mine.css'],
                'body_class' => 'app dark',
                'cachebusting_string' => \PackageVersions\Versions::getVersion('backpack/crud'),
                'view_namespace' => 'backpack::',
                'component_view_namespaces' => ['widgets' => ['backpack::widgets']],
                'guard' => 'backpack',
            ];
            PHP;
        $ui = "<?php\nreturn [\n    'view_namespace' => 'backpack.theme-tabler::',\n    'project_name' => 'Backpack',\n    'home_link' => '',\n    'styles' => [\n    ],\n];\n";
        [$newBase, $newUi, $classes] = \Gradus\Upgrade\Rule\BackpackSixRule::split($base, $ui);

        self::assertSame(['registration_open' => false, 'guard' => 'backpack'], eval('?>' . $newBase));
        self::assertStringContainsString('/* Who can register */', $newBase);
        self::assertStringNotContainsString('shown in the menu', $newBase);
        self::assertSame(['view_namespace' => 'backpack.theme-coreuiv2::', 'project_name' => 'My Desks', 'home_link' => '', 'styles' => ['css/mine.css']], eval('?>' . $newUi));
        self::assertSame(['body' => "'app dark'"], $classes);

        $convert = static fn (string $code, bool $blade) => \Gradus\Upgrade\Rule\BackpackSixRule::convert($code, $blade, ['project_name']);
        self::assertSame("@extends(\$a ? backpack_view('layouts.top_left') : backpack_view('blank')) {{ trans('backpack::base.dashboard') }} {{ config('backpack.ui.project_name') }}",
            $convert("@extends(\$a ? 'backpack::layouts.top_left' : 'backpack::blank') {{ trans('backpack::base.dashboard') }} {{ config('backpack.base.project_name') }}", true));
        self::assertSame("<?php return view(backpack_view('dashboard'), [config('backpack.base.route_prefix')]);", $convert("<?php return view('backpack::dashboard', [config('backpack.base.route_prefix')]);", false));
        self::assertSame("<?php class A { protected \$view = 'backpack::blank'; }", $convert("<?php class A { protected \$view = 'backpack::blank'; }", false));
    }

    public function testLivewireThreeEventsInComponents(): void
    {
        $this->file('app/Http/Livewire/Cart.php', <<<'PHP'
            <?php
            namespace App\Http\Livewire;
            class Cart extends \Livewire\Component
            {
                protected $listeners = ['mine' => 'reload'];
                public function go(array $row, $any)
                {
                    $this->emit('saved', $row, 2);
                    $this->emitUp('parent', 1);
                    $this->emitUp('mine');
                    $this->emitSelf('own');
                    $this->emitTo('cart-list', 'refresh', $any);
                    $this->emitTo(Cart::class, 'refresh');
                    $this->emit('x')->up();
                    $this->dispatchBrowserEvent('close');
                    $this->dispatchBrowserEvent('toast', ['type' => 'ok', 'text' => __('a, b')]);
                    $this->dispatchBrowserEvent('toast', [
                        'type' => 'ok',
                        'id' => 3,
                    ]);
                    $this->dispatchBrowserEvent('toast', ['a-b' => 1]);
                    $this->dispatchBrowserEvent('toast', $row);
                    $this->dispatchBrowserEvent('toast', compact('any'));
                    $this->dispatchBrowserEvent('toast', []);
                    $this->dispatchBrowserEvent('toast', $any);
                    $this->dispatchBrowserEvent('toast', 'text');
                    $this->dispatchBrowserEvent('toast', ['event' => 1]);
                    $this->dispatchBrowserEvent('saved', ['id' => 1]);
                    $this->socket->emit('message', 1);
                }
            }
            PHP);
        $this->file('app/Open.php', "<?php\nclass Open { public function a(\\Livewire\\Component \$c, \$d) { \$c->emit('x', 1); \$d->emit('x', 1); } }\n");
        $this->file('app/Socket.php', "<?php\nclass Socket { public function a() { \$this->emit('x', 1); } }\n");
        $rule = new \Gradus\Upgrade\Rule\LivewireEventsRule();
        $step = self::laravelStep(10, 12, ['livewire/livewire' => 'v2.12.6'], ['livewire/livewire' => 'v3.6.4']);
        self::assertTrue($rule->appliesTo($step));
        self::assertSame(['app/Http/Livewire/Cart.php', 'app/Open.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertStringContainsString("\$c->dispatch('x', 1); \$d->emit('x', 1);", $this->read('app/Open.php'));
        $code = $this->read('app/Http/Livewire/Cart.php');
        self::assertStringContainsString(<<<'PHP'
                    $this->dispatch('saved', $row, 2);
                    $this->dispatch('parent', 1);
                    $this->emitUp('mine');
                    $this->dispatch('own')->self();
                    $this->dispatch('refresh', $any)->to('cart-list');
                    $this->dispatch('refresh')->to(Cart::class);
                    $this->emit('x')->up();
                    $this->dispatch('close');
                    $this->dispatch('toast', type: 'ok', text: __('a, b'));
                    $this->dispatch('toast',
                        type: 'ok',
                        id: 3,
                    );
                    $this->dispatch('toast', ...['a-b' => 1]);
                    $this->dispatch('toast', ...$row);
                    $this->dispatch('toast', ...compact('any'));
                    $this->dispatch('toast');
                    $this->dispatchBrowserEvent('toast', $any);
                    $this->dispatchBrowserEvent('toast', 'text');
                    $this->dispatchBrowserEvent('toast', ['event' => 1]);
                    $this->dispatchBrowserEvent('saved', ['id' => 1]);
                    $this->socket->emit('message', 1);
            PHP, $code);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'a resumed run changes nothing');
    }

    public function testLivewireThreeEventsInScripts(): void
    {
        $convert = static fn (string $code): string => \Gradus\Upgrade\Rule\LivewireEventsRule::convertScript($code, ['heard']);
        foreach ([
            "Livewire.emit('a', 1, {b: [2, 3]})" => "Livewire.dispatch('a', [1, {b: [2, 3]}])",
            "window.livewire.emit('a')" => "window.Livewire.dispatch('a')",
            "Livewire.emit('heard')" => "Livewire.dispatch('heard', [])",
            "@this.emitSelf('a', x)" => "@this.dispatchSelf('a', [x])",
            "Livewire.emitTo('list', 'a', x)" => "Livewire.dispatchTo('list', 'a', [x])",
            '<a wire:click="$emit(\'a\', {{ $id }})">' => '<a wire:click="$dispatch(\'a\', [{{ $id }}])">',
            '<a wire:click.prevent="$emitUp(\'a\')">' => '<a wire:click.prevent="$dispatch(\'a\')">',
            '<a wire:click="go" @click="$emit(\'a\')">' => '<a wire:click="go" @click="$emit(\'a\')">',
            '<a x-on:click="$wire.emit(\'a\', id)">' => '<a x-on:click="$wire.dispatch(\'a\', [id])">',
            "this.\$emit('a', 1)" => "this.\$emit('a', 1)",
            "Livewire.on('a', (x, y) => { Livewire.emit('b', x) })" => "Livewire.on('a', ([x, y]) => { Livewire.dispatch('b', [x]) })",
            "Livewire.on('a', id => go(id))" => "Livewire.on('a', ([id]) => go(id))",
            "Livewire.on('a', function (id) { go(id) })" => "Livewire.on('a', function ([id]) { go(id) })",
            "Livewire.on('a', () => go())" => "Livewire.on('a', () => go())",
            "Livewire.on('a', reload)" => "Livewire.on('a', ([...args]) => reload(...args))",
            "document.addEventListener('livewire:load', f)" => "document.addEventListener('livewire:initialized', f)",
            "'<a wire:click=\"\$emit(\\'a\\', ' . \$id . ')\">'" => "'<a wire:click=\"\$dispatch(\\'a\\', [' . \$id . '])\">'",
        ] as $before => $after) {
            self::assertSame($after, $convert($before));
            self::assertSame($after, $convert($after), 'a resumed run changes nothing');
        }
    }

    public function testLivewireThreeEventsInTests(): void
    {
        self::assertSame("<?php\nLivewire::test(A::class)->dispatch('a', 1)->assertDispatched('b')->assertDispatched('c', id: 1)->assertNotDispatched('d');",
            \Gradus\Upgrade\Rule\LivewireEventsRule::convertTest("<?php\nLivewire::test(A::class)->emit('a', 1)->assertEmitted('b')->assertDispatchedBrowserEvent('c', ['id' => 1])->assertNotEmitted('d');"));
    }

    public function testJetstreamComponentsBecomeTheAppsOwn(): void
    {
        $this->file('vendor/laravel/jetstream/src/JetstreamServiceProvider.php', "<?php Blade::component('jetstream::components.'.\$component, 'jet-'.\$component);");
        $this->file('vendor/laravel/jetstream/resources/views/components/modal.blade.php', 'modal');
        $this->file('vendor/laravel/jetstream/resources/views/components/label.blade.php', 'label');
        $this->file('vendor/laravel/jetstream/resources/views/components/dialog-modal.blade.php', '<x-jet-modal>');
        $this->file('resources/views/vendor/jetstream/components/modal.blade.php', 'the published modal');
        $this->file('resources/views/page.blade.php', '<x-jet-dialog-modal /> <x-jet-mine />');
        $rule = new \Gradus\Upgrade\Rule\JetstreamComponentsRule();
        $rule::setAside($this->dir);
        $step = self::laravelStep(9, 12, ['laravel/jetstream' => 'v2.5.1'], ['laravel/jetstream' => 'v5.3.0']);
        self::assertTrue($rule->appliesTo($step));
        self::assertSame(['resources/views/components/jet-dialog-modal.blade.php', 'resources/views/components/jet-modal.blade.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame('the published modal', $this->read('resources/views/components/jet-modal.blade.php'));
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles);
    }

    public function testConstantsAPackageDroppedKeepTheirValueInConfig(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Lib\\\\' => [dirname(__DIR__) . '/lib/src']];\n");
        $this->file('vendor/lib/src/Up.php', "<?php\nnamespace Lib;\nclass Up { const ADD = 'increment'; const KEEP = 2; }\n");
        $this->file('vendor/lib/src/Gone.php', "<?php\nnamespace Lib;\nclass Gone { const A = 1; }\n");
        $this->file('config/up.php', "<?php\nuse Lib\\Up;\nreturn ['a' => Up::ADD, 'b' => Up::KEEP, 'c' => \\Lib\\Gone::A, 'd' => Up::class, 'e' => \\PDO::ATTR_CASE];\n");
        $rule = new \Gradus\Upgrade\Rule\ConfigConstantsRule();
        $rule::setAside($this->dir);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(8, 12))->changedFiles);
        $this->file('vendor/lib/src/Up.php', "<?php\nnamespace Lib;\nclass Up { const KEEP = 2; }\n");
        unlink("{$this->dir}/vendor/lib/src/Gone.php");
        self::assertSame(['config/up.php'], $rule->apply($this->dir, self::laravelStep(8, 12))->changedFiles);
        self::assertStringContainsString("['a' => 'increment', 'b' => Up::KEEP, 'c' => 1, 'd' => Up::class, 'e' => \\PDO::ATTR_CASE]", $this->read('config/up.php'));
    }

    public function testLogFormattersTakeMonologThreesRecord(): void
    {
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Monolog\\\\' => [dirname(__DIR__) . '/monolog']];\n");
        $this->file('vendor/monolog/Formatter/LineFormatter.php', "<?php\nnamespace Monolog\\Formatter;\nuse Monolog\\LogRecord;\nclass LineFormatter { public function format(LogRecord \$record): string {} public function formatBatch(array \$records): string {} }\n");
        $this->file('vendor/monolog/Processor/ProcessorInterface.php', "<?php\nnamespace Monolog\\Processor;\nuse Monolog\\LogRecord;\ninterface ProcessorInterface { public function __invoke(LogRecord \$record); }\n");
        $this->file('app/Logging/Plain.php', "<?php\nclass Plain extends \\Monolog\\Formatter\\LineFormatter {\n    public function format(array \$record): string { return \$record['message']; }\n    public function formatBatch(array \$records): string { return ''; }\n    public function mine(array \$record) {}\n}\n");
        $this->file('app/Logging/Add.php', "<?php\nclass Add implements \\Monolog\\Processor\\ProcessorInterface {\n    public function __invoke(array \$record) { return array_merge(\$record, []); }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\MonologRecordRule();
        $step = self::laravelStep(9, 12, ['monolog/monolog' => '2.8.0'], ['monolog/monolog' => '3.9.0']);
        self::assertTrue($rule->appliesTo($step));
        $outcome = $rule->apply($this->dir, $step);
        self::assertSame(['app/Logging/Add.php', 'app/Logging/Plain.php'], $outcome->changedFiles);
        self::assertStringContainsString("format(\\Monolog\\LogRecord \$record): string { return \$record['message']; }\n    public function formatBatch(array \$records): string { return ''; }\n    public function mine(array \$record) {}", $this->read('app/Logging/Plain.php'));
        self::assertCount(1, $outcome->notes);
        self::assertStringContainsString('app/Logging/Add.php:3', $outcome->notes[0]);
    }

    public function testRouteWithAnEmptyParameter(): void
    {
        $convert = \Gradus\Upgrade\Rule\EmptyRouteParameterRule::convert(...);
        $new = "rtrim(str_replace('_none_', '', route('a.b', '_none_')), '/')";
        self::assertSame("`{{ {$new} }}/\${id}` route('a.b', '')", $convert("`{{ route('a.b', '') }}/\${id}` route('a.b', '')", true), 'not Ziggy\'s in a script');
        self::assertSame("\$u = {$new};", $convert("\$u = route('a.b', ['']);", false));
        self::assertSame("rtrim(str_replace('_none_', '', route('a', ['id' => '_none_'])), '/')", $convert("route('a', ['id' => ''])", false));
        foreach (["route('a', ['x' => '', 'y' => 1])", "\$r->route('a', '')", "to_route('a', '')", "route('a', \$id)", $new] as $same) {
            self::assertSame($same, $convert($same, false));
        }
    }

    public function testAnchorsPassedToRouteAsAParameter(): void
    {
        $php = static fn (string $code): string => substr(\Gradus\Upgrade\Rule\RouteFragmentRule::convert("<?php {$code};", false)[0], 6, -1);
        foreach ([
            "route('a.b', [\$x, '#t'])" => "route('a.b', [\$x]).'#t'",
            "route('a.b', [\$x, 'k' => 1, '#t'], false)" => "route('a.b', [\$x, 'k' => 1], false).'#t'",
            "route('a.b', [\$x, '#t', 'k' => 1])" => "route('a.b', [\$x, 'k' => 1]).'#t'",
            "route('home', ['#t'])" => "route('home').'#t'",
            "route('home', '#t', false)" => "route('home', [], false).'#t'",
            "route('a.b', [\$x, '#c-' . \$c->id])" => "route('a.b', [\$x]).'#c-' . \$c->id",
            "route('a.b', [\$x, \"#c-{\$c->id}\"])" => "route('a.b', [\$x]).\"#c-{\$c->id}\"",
            "url()->route('a.b', [\$x, '#t'])" => "url()->route('a.b', [\$x]).'#t'",
            "redirect()->route('a.b', [\$x, '#t'])->with('ok', 1)" => "redirect()->route('a.b', [\$x])->withFragment('#t')->with('ok', 1)",
            "to_route('a.b', [\$x, '#t'])" => "to_route('a.b', [\$x])->withFragment('#t')",
            "link_to_route('a.b', __('t'), [\$x, '#t'], ['class' => 'c'])" => "link_to(route('a.b', [\$x]).'#t', __('t'), ['class' => 'c'])",
            "Html::linkRoute('a.b', 't', [\$x, '#t'])" => "Html::link(route('a.b', [\$x]).'#t', 't')",
            "route('posts.index', ['page=2'])" => "route('posts.index', ['page' => '2'])",
            "route('posts.index', 'page=2')" => "route('posts.index', ['page' => '2'])",
            "route('admin.invoices.download', 'id=' . \$p->id)" => "route('admin.invoices.download', ['id' => \$p->id])",
        ] as $before => $after) {
            self::assertSame($after, $php($before));
            self::assertSame($after, $php($after), 'once is enough');
        }
        foreach (["route('a.b', [\$x, 'k' => '#t'])", "\$request->route('id')", "route('a.b', \$x)", "route('a.b', ['a', 'b'])", "route(...)", "Route::get('/', 'x')->name('#t')"] as $same) {
            self::assertSame([$same, []], [$php($same), \Gradus\Upgrade\Rule\RouteFragmentRule::convert("<?php {$same};", false)[1]]);
        }
        // A tag called #php, two anchors, a signed address, a method nobody knows: left to a person.
        foreach (["route('tags.show', '#php')", "route('a.b', [\$x, '#t', \$y])", "route('a.b', [\$x, '#t', '#u'])", "URL::signedRoute('a.b', [\$x, '#t'])", "\$this->redirectRoute('a.b', [\$x, '#t'])", "route('a.b', [\$x, 'q=' . \$q . '&p=' . \$p])", "route(\$name, '#t')"] as $unsure) {
            self::assertSame(["<?php\n\n{$unsure};", [3]], \Gradus\Upgrade\Rule\RouteFragmentRule::convert("<?php\n\n{$unsure};", false));
        }

        $convert = static fn (string $code, array $routes = []) => \Gradus\Upgrade\Rule\RouteFragmentRule::convert("<?php {$code};", false, $routes);
        self::assertSame(["<?php route('a.b', [route('c.d', [\$y]).'#u']).'#t';", []], $convert("route('a.b', [route('c.d', [\$y, '#u']), '#t'])"), 'one inside the other');
        self::assertSame(["<?php route('s', 'q=' . urlencode(\$q));", [1]], $convert("route('s', 'q=' . urlencode(\$q))"), 'encoded already');

        // What the app's routes need is not an anchor.
        $this->file('routes/web.php', "<?php\nRoute::get('tag/{tag}', 'x')->name('tag');\nRoute::middleware('a')->get('t/{team}/{channel}', 'x')->where('a', 'b')->name('channels.view');\nRoute::get('blog/{page?}', ['as' => 'blog', 'uses' => 'x']);\nRoute::get('u/{user:slug}', 'x')->name('admin.user');\n");
        $this->file('app/A.php', "<?php\nroute('tag', '#php');\nroute('channels.view', [\$t, '#general']);\nroute('channels.view', [\$t, \$c, '#x']);\nroute('blog', '#x');\nroute('admin.user', ['user' => \$u, '#x']);\n");
        $outcome = (new \Gradus\Upgrade\Rule\RouteFragmentRule())->apply($this->dir, self::laravelStep(11, 12));
        self::assertSame("<?php\nroute('tag', '#php');\nroute('channels.view', [\$t, '#general']);\nroute('channels.view', [\$t, \$c]).'#x';\nroute('blog').'#x';\nroute('admin.user', ['user' => \$u]).'#x';\n", $this->read('app/A.php'));
        self::assertCount(2, $outcome->notes);

        $blade = <<<'BLADE'
            <a href="{{ route('a.b', [$x, '#t']) }}">
            <x-link :href="route('a.b', [$x, '#t'])" title="a > b"/>
            <my-link :href="route('a.b', [x, '#t'])"></my-link>
            <script>const u = route('a.b', [x, '#t']);</script>
            BLADE;
        self::assertSame(<<<'BLADE'
            <a href="{{ route('a.b', [$x]).'#t' }}">
            <x-link :href="route('a.b', [$x]).'#t'" title="a > b"/>
            <my-link :href="route('a.b', [x, '#t'])"></my-link>
            <script>const u = route('a.b', [x, '#t']);</script>
            BLADE, \Gradus\Upgrade\Rule\RouteFragmentRule::convert($blade, true)[0], 'neither Vue\'s nor Ziggy\'s');
    }

    public function testFormsOpenedBetweenTableCellsAreListed(): void
    {
        $lines = \Gradus\Upgrade\Rule\FormsInTableRowsRule::misplaced(...);
        self::assertSame([2], $lines("<tr class=\"{{ \$a->b ? 'x' : 'y' }}\">\n  <form method=\"post\">\n  <td><input></td></form></tr>"));
        self::assertSame([4], $lines("<tr>\n<td>1</td>\n<?php \$no++;?>\n{{ Form::open(['route' => 'x']) }}\n<td></td>"));
        self::assertSame([3], $lines("<table>\n@foreach (\$a->b() as \$c) {{-- x --}}\n<form>"));
        self::assertSame([5001], $lines(str_repeat("<tr><td>{{ \$a->b('x') }}</td>  </tr>\n", 5000) . '<tr> <form>'), 'a long page is read to its end');
        self::assertSame([], $lines("<tr><td><form><input></form></td>\n</tr></table>\n<form>"));

        $rule = new \Gradus\Upgrade\Rule\FormsInTableRowsRule();
        $step = static fn (string $phpBefore, string $php, string $before, string $after) => new StepContext(new UpgradeStep(UpgradeStep::PHP, $phpBefore, $php, ''), [], $phpBefore, $php, ['symfony/dom-crawler' => $before], ['symfony/dom-crawler' => $after]);
        self::assertTrue($rule->appliesTo($step('8.3', '8.5', 'v7.4.1', 'v7.4.1')));
        self::assertTrue($rule->appliesTo($step('8.4', '8.4', 'v7.3.0', 'v8.0.1')));
        self::assertFalse($rule->appliesTo($step('8.4', '8.5', 'v7.4.1', 'v7.4.1')), 'already so before');
        self::assertFalse($rule->appliesTo($step('8.2', '8.3', 'v7.4.1', 'v7.4.1')));

        $this->file('resources/views/a.blade.php', "<tr>\n<form>");
        $this->file('tests/ATest.php', '<?php $this->get("/")->assertOk();');
        self::assertSame([], $rule->apply($this->dir, $step('8.3', '8.5', 'v7.4.1', 'v7.4.1'))->notes, 'no test submits a form');
        $this->file('tests/BTest.php', '<?php $this->submitForm("Save");');
        $notes = $rule->apply($this->dir, $step('8.3', '8.5', 'v7.4.1', 'v7.4.1'))->notes;
        self::assertCount(1, $notes);
        self::assertStringStartsWith('resources/views/a.blade.php:2: ', $notes[0]);
    }

    public function testAStandInForAnAbandonedPackageOfOthers(): void
    {
        $output = 'luthfi/formfield 1.1.1 requires laravelcollective/html ^6.0 -> satisfiable by laravelcollective/html[v6.4.1].';
        $names = static fn (string $output, array $locked, array $direct, int $laravel) => array_map(static fn (PackageReplacement $r) => $r->replacement, PackageReplacement::dropInsFor($output, $locked, $direct, $laravel));
        $locked = ['laravelcollective/html' => 'v6.3.0', 'luthfi/formfield' => '1.1.1'];
        self::assertSame(['konekt/html'], $names($output, $locked, ['luthfi/formfield'], 12));
        self::assertSame([], $names($output, $locked, ['luthfi/formfield'], 10), 'it still has a release there');
        self::assertSame([], $names('acme/laravelcollective/html-x', $locked, [], 12), 'not what Composer stops at');
        self::assertSame([], $names($output, ['luthfi/formfield' => '3.1.0'], [], 12), 'the app does not have it');
        self::assertSame([], $names($output, $locked, ['laravelcollective/html'], 12), 'required by the app: replaced before');
        self::assertSame(['konekt/html'], array_map(static fn (PackageReplacement $r) => $r->replacement, PackageReplacement::forStep(['laravelcollective/html'], 11)));
        self::assertSame([], PackageReplacement::forStep(['laravelcollective/html'], 10));
        self::assertSame([], PackageReplacement::forStep(['laravelcollective/html'], 12, own: ['laravelcollective/html']), 'the owner\'s own version of it stays');
    }

    public function testLoopsWithALineBreakAroundAs(): void
    {
        $convert = \Gradus\Upgrade\Rule\LoopLineBreaksRule::convert(...);
        self::assertSame('@foreach ($a->b(1)->c("x") as $d)', $convert("@foreach (\$a->b(1)->c(\"x\") as\n    \$d)"));
        self::assertSame('@forelse ($a as $k => $d)', $convert("@forelse (\$a\n  as \$k => \$d)"));
        $same = "@foreach (f([\n 1]) as \$d)\n as \$x";
        self::assertSame($same, $convert($same));
    }

    public function testLivewireTwoDefaultsAreWrittenDown(): void
    {
        $rule = new \Gradus\Upgrade\Rule\LivewireConfigRule();
        $step = self::laravelStep(10, 12, ['livewire/livewire' => 'v2.12.6'], ['livewire/livewire' => 'v3.8.15']);
        mkdir("{$this->dir}/config", 0777, true);
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'no components of its own');

        $this->file('app/Http/Livewire/Search.php', '<?php');
        self::assertSame(['config/livewire.php'], $rule->apply($this->dir, $step)->changedFiles);
        self::assertSame(['class_namespace' => 'App\Http\Livewire', 'layout' => 'layouts.app'], require "{$this->dir}/config/livewire.php");
        self::assertSame([], $rule->apply($this->dir, $step)->changedFiles, 'once');

        $this->file('resources/views/a.blade.php', '<input wire:model.defer="post.title">');
        self::assertSame(['config/livewire.php'], $rule->apply($this->dir, $step)->changedFiles);
        $config = eval('?>' . $this->read('config/livewire.php'));
        self::assertTrue($config['legacy_model_binding']);
        self::assertSame('App\Http\Livewire', $config['class_namespace']);
    }

    public function testVuesOwnEmitIsNotLivewire(): void
    {
        $this->file('resources/js/Cart.vue', "<button @click=\"\$emit('close')\">\n<a @click=\"Livewire.emit('x')\">\n");
        $left = \Gradus\Upgrade\Migration::installed(['livewire/livewire' => 'v3.6.4'])[0]->residueIn($this->dir);

        self::assertCount(1, $left);
        self::assertStringStartsWith('resources/js/Cart.vue:2', $left[0]);
    }

    public function testMiddlewareSetsHeadersOnAnyResponse(): void
    {
        $rule = new \Gradus\Upgrade\Rule\PassportMiddlewareResponsesRule();
        $step = self::laravelStep(12, 13, ['laravel/passport' => 'v12.4.2'], ['laravel/passport' => 'v13.14.0']);
        $middleware = static fn (string $body) => "<?php\nclass M {\n    public function handle(\$request, \\Closure \$next)\n    {\n        {$body}\n    }\n}\n";
        foreach ([
            "return \$next(\$request)\n        ->header('A', '*')\n        ->header('B', \$this->b);" => "return tap(\$next(\$request), fn (\$answer) => [\$answer->headers->set('A', '*'), \$answer->headers->set('B', \$this->b)]);",
            "\$response = \$next(\$request);\n        \$response->cookie('locale', \$locale, 120);\n        return \$response;" => "\$response = \$next(\$request);\n        tap(\$response, fn (\$answer) => \$answer->headers->setCookie(cookie('locale', \$locale, 120)));\n        return \$response;",
            "return \$next(\$request)->withHeaders(['A' => 'b']);" => "return tap(\$next(\$request), fn (\$answer) => \$answer->headers->add(['A' => 'b']));",
            "\$response = \$next(\$request);\n        if (\$response->exception instanceof X || isset(\$response->exception) || \$request->exception) { a(\$response->content(), \$request->content()); }\n        return \$response;" => "\$response = \$next(\$request);\n        if ((\$response->exception ?? null) instanceof X || isset(\$response->exception) || \$request->exception) { a(\$response->getContent(), \$request->content()); }\n        return \$response;",
            "\$x = \$request->header('A');\n        return response('no')->header('A', 'b');" => null,
            "\$response = \$next(\$request);\n        \$response = response('x');\n        return \$response->header('A', 'b');" => null,
        ] as $before => $after) {
            $this->file('app/Http/Middleware/M.php', $middleware($before));
            $outcome = $rule->apply($this->dir, $step);
            self::assertSame($middleware($after ?? $before), $this->read('app/Http/Middleware/M.php'));
            self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($this->read('app/Http/Middleware/M.php')));
            self::assertSame([], $outcome->notes);
        }
        $this->file('app/Http/Middleware/M.php', $middleware('return $next($request)->withHeaders($headers);'));
        self::assertStringContainsString('app/Http/Middleware/M.php:5', $rule->apply($this->dir, $step)->notes[0]);
    }

    public function testABrowserEventsDataFromAVariableThatOnlyHoldsNamedArrays(): void
    {
        $component = static fn (string $body) => "<?php\nclass A extends \\Livewire\\Component {\n    function a() {\n        {$body}\n        \$this->dispatchBrowserEvent('alert', \$msg);\n    }\n}\n";
        $index = new \Gradus\Upgrade\Rule\ClassIndex($this->dir);
        $convert = static fn (string $body) => \Gradus\Upgrade\Rule\LivewireEventsRule::convertPhp($component($body), $index);

        self::assertStringContainsString("dispatch('alert', ...\$msg)", $convert("\$msg = ['type' => 'a'];\n        if (b()) { \$msg = ['type' => 'c', 'message' => d()]; }"));
        foreach (["\$msg = ['type' => 'a'];\n        \$msg[] = 1;", "\$msg = b();", "\$msg = ['a'];", "\$msg = ['type' => 'a'];\n        change(\$msg);", "\$msg = ['event' => 'a'];"] as $body) {
            self::assertSame($component($body), $convert($body));
        }
    }

    public function testALogViewerConfigThatCallsAClassThatIsGone(): void
    {
        $this->file('config/log-viewer.php', "<?php\nuse Opcodes\\LogViewer\\Level;\nreturn ['p' => implode('|', array_filter(Level::caseValues()))];\n");

        self::assertSame(['config/log-viewer.php'], (new \Gradus\Upgrade\Rule\ConfigConstantsRule())->apply($this->dir, self::laravelStep(9, 12))->changedFiles);
        self::assertStringStartsWith('debug|info|notice', (require "{$this->dir}/config/log-viewer.php")['p']);
    }

    public function testTheMigrationsANewReleaseAsksToPublish(): void
    {
        $log = 'vendor/rappasoft/laravel-authentication-log/database/migrations';
        $this->file('composer.json', '{"require": {"rappasoft/laravel-authentication-log": "^2.0", "acme/calls": "^1.0", "acme/unused": "^1.0"}}');
        $this->file("{$log}/create_authentication_log_table.php.stub", '<?php // create');
        $this->file('vendor/acme/calls/database/migrations/create_calls_table.php.stub', '<?php');
        $this->file('vendor/acme/unused/database/migrations/create_unused_table.php.stub', '<?php');
        $this->file('database/migrations/2022_12_22_130653_create_authentication_log_table.php', '<?php');
        $this->file('database/migrations/2023_01_01_000000_create_calls_table.php', '<?php');
        \Gradus\Upgrade\Rule\PackageMigrationsRule::setAside($this->dir);
        $this->file("{$log}/add_new_features_to_authentication_log_table.php.stub", '<?php // add');
        $this->file('vendor/acme/calls/database/migrations/add_files_to_calls_table.php.stub', '<?php');
        $this->file('vendor/acme/unused/database/migrations/add_files_to_unused_table.php.stub', '<?php');
        $rule = new \Gradus\Upgrade\Rule\PackageMigrationsRule();
        $outcome = $rule->apply($this->dir, self::laravelStep(12, 13));

        self::assertSame(['database/migrations/2023_01_01_000001_add_new_features_to_authentication_log_table.php'], $outcome->changedFiles);
        self::assertSame('<?php // add', $this->read($outcome->changedFiles[0]));
        self::assertCount(2, $outcome->notes);
        self::assertStringContainsString('acme/calls now offers one more migration to publish, add_files_to_calls_table', $outcome->notes[1]);
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles, 'once');
    }

    public function testTheMiddlewaresHelperReadsAnyResponse(): void
    {
        $this->file('app/Http/Middleware/M.php', "<?php\nclass M {\n    private function p(\$data, \$response) { \$response->setContent(\$response->content()); }\n}\n");
        (new \Gradus\Upgrade\Rule\PassportMiddlewareResponsesRule())->apply($this->dir, self::laravelStep(12, 13, ['laravel/passport' => 'v12.4.2'], ['laravel/passport' => 'v13.14.0']));
        self::assertStringContainsString('setContent($response->getContent())', $this->read('app/Http/Middleware/M.php'));
    }

    public function testTheUserModelAsksWhoIsSignedInOnceBooted(): void
    {
        $trait = static fn (string $name) => "<?php\nnamespace App\\Traits;\ntrait {$name}\n{\n    public static function boot{$name}()\n    {\n        if (auth()->user()) {\n            static::creating(fn (\$m) => 1);\n        }\n    }\n}\n";
        $this->file('app/Traits/Stamps.php', $trait('Stamps'));
        $this->file('app/Traits/Other.php', $trait('Other'));
        $this->file('app/Models/Post.php', "<?php\nnamespace App\\Models;\nuse App\\Traits\\Other;\nclass Post extends \\Illuminate\\Database\\Eloquent\\Model { use Other; }\n");
        $this->file('app/Models/User.php', "<?php\nnamespace App\\Models;\nuse App\\Traits\\Stamps;\nuse Illuminate\\Foundation\\Auth\\User as Authenticatable;\nclass User extends Authenticatable\n{\n    use Stamps;\n    protected static function boot()\n    {\n        parent::boot();\n        \$a = \\Illuminate\\Support\\Facades\\Auth::id();\n    }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\ModelBootObserversRule();

        self::assertSame(['app/Models/User.php', 'app/Traits/Stamps.php'], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles);
        self::assertStringContainsString("        static::whenBooted(static function () {\n        if (auth()->user()) {\n            static::creating(fn (\$m) => 1);\n        }\n        });\n    }", $this->read('app/Traits/Stamps.php'));
        self::assertStringContainsString("parent::boot();\n        // Laravel 13", $this->read('app/Models/User.php'));
        self::assertNotNull(\Gradus\Upgrade\Rule\SourceEdits::parse($this->read('app/Models/User.php')));
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(12, 13))->changedFiles, 'once');
    }

    public function testSpatiePermissionSixMiddlewareFollow(): void
    {
        $this->file('app/Http/Kernel.php', "<?php\nuse Spatie\\Permission\\Middlewares\\RoleMiddleware;\n\$a = ['role' => RoleMiddleware::class, 'permission' => \\Spatie\\Permission\\Middlewares\\PermissionMiddleware::class];\n");

        (new \Gradus\Upgrade\Rule\PackageNamespaceRule())->apply($this->dir, self::laravelStep(10, 12, ['spatie/laravel-permission' => '5.11.1'], ['spatie/laravel-permission' => '6.21.0']));

        self::assertSame("<?php\nuse Spatie\\Permission\\Middleware\\RoleMiddleware;\n\$a = ['role' => RoleMiddleware::class, 'permission' => \\Spatie\\Permission\\Middleware\\PermissionMiddleware::class];\n", $this->read('app/Http/Kernel.php'));
    }

    public function testPassportThirteenScopeMiddlewareFollow(): void
    {
        $this->file('app/Http/Kernel.php', "<?php\nclass Kernel {\n    protected \$a = [\n        'scope' => \\Laravel\\Passport\\Http\\Middleware\\CheckForAnyScope::class,\n        'scopes' => \\Laravel\\Passport\\Http\\Middleware\\CheckScopes::class,\n    ];\n}\n");

        (new \Gradus\Upgrade\Rule\PackageNamespaceRule())->apply($this->dir, self::laravelStep(12, 13, ['laravel/passport' => 'v12.4.2'], ['laravel/passport' => 'v13.14.0']));

        $code = $this->read('app/Http/Kernel.php');
        self::assertStringContainsString("'scope' => \\Laravel\\Passport\\Http\\Middleware\\CheckTokenForAnyScope::class", $code);
        self::assertStringContainsString("'scopes' => \\Laravel\\Passport\\Http\\Middleware\\CheckToken::class", $code);
    }

    public function testPassportElevenRegistersItsOwnRoutes(): void
    {
        $this->file('app/Providers/AuthServiceProvider.php', "<?php\nuse Laravel\\Passport\\Passport;\nclass A {\n    function boot() {\n        Passport::routes();\n        Passport::tokensCan([]);\n    }\n}\n");
        $this->file('app/Providers/OwnProvider.php', "<?php\nclass B {\n    function boot() {\n        Passport::routes(null, ['prefix' => 'auth']);\n    }\n}\n");
        $rule = new \Gradus\Upgrade\Rule\PassportRoutesRule();
        $step = self::laravelStep(8, 12, ['laravel/passport' => 'v10.4.1'], ['laravel/passport' => 'v12.4.2']);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['app/Providers/AuthServiceProvider.php'], $outcome->changedFiles);
        self::assertStringNotContainsString('Passport::routes', $this->read('app/Providers/AuthServiceProvider.php'));
        self::assertStringContainsString('Passport::tokensCan([]);', $this->read('app/Providers/AuthServiceProvider.php'));
        self::assertStringContainsString('OwnProvider.php calls Passport::routes() with arguments', implode($outcome->notes));
    }

    public function testPassportTwelveMigrationsBelongToTheApp(): void
    {
        $this->file('app/Providers/AppServiceProvider.php', "<?php\nnamespace App\\Providers;\n\nuse Laravel\\Passport\\Passport;\n\nclass AppServiceProvider\n{\n    public function register()\n    {\n        Passport::ignoreMigrations();\n        Cashier::ignoreMigrations();\n    }\n}\n");
        $rule = new PassportMigrationsRule();
        $step = self::laravelStep(10, 11, ['laravel/passport' => '10.4.1'], ['laravel/passport' => '12.4.2']);
        self::assertTrue($rule->appliesTo($step));

        $outcome = $rule->apply($this->dir, $step);

        self::assertSame(['app/Providers/AppServiceProvider.php'], $outcome->changedFiles);
        $code = $this->read('app/Providers/AppServiceProvider.php');
        self::assertStringNotContainsString('Passport::ignoreMigrations', $code);
        self::assertStringContainsString('Cashier::ignoreMigrations();', $code, 'only Passport\'s call');
    }

    public function testPassportMigrationsAreCopiedWhenTheAppRanThemFromVendor(): void
    {
        $this->file('vendor/laravel/passport/database/migrations/2016_06_01_000001_create_oauth_auth_codes_table.php', '<?php // migration');
        $this->file('database/migrations/2014_10_12_000000_create_users_table.php', '<?php // users');

        $outcome = (new PassportMigrationsRule())->apply($this->dir, self::laravelStep(10, 11, ['laravel/passport' => '11.0.0'], ['laravel/passport' => '12.0.0']));

        self::assertSame(['database/migrations/2016_06_01_000001_create_oauth_auth_codes_table.php'], $outcome->changedFiles);
        self::assertFileExists("{$this->dir}/database/migrations/2016_06_01_000001_create_oauth_auth_codes_table.php");
    }

    public function testDispatchNowKeepsRunningJobsInTheProcessButNotTheAppsOwnMethod(): void
    {
        $this->file('app/Traits/Jobs.php', "<?php\nnamespace App\\Traits;\n\ntrait Jobs\n{\n    public function dispatchNow(\$job, \$handler = null)\n    {\n        return dispatch_now(\$job, \$handler);\n    }\n\n    public function getDispatchFunction()\n    {\n        return \$sync ? 'dispatch_now' : 'dispatch';\n    }\n}\n");
        $this->file('app/Utilities/Installer.php', "<?php\nuse Illuminate\\Support\\Facades\\Bus;\n\nBus::dispatchNow(new A());\n\$this->dispatchNow(new B());\n");
        $rule = new DispatchNowRule();
        self::assertTrue($rule->appliesTo(self::laravelStep(8, 12)));

        $outcome = $rule->apply($this->dir, self::laravelStep(8, 12));

        $files = $outcome->changedFiles;
        sort($files);
        self::assertSame(['app/Traits/Jobs.php', 'app/Utilities/Installer.php'], $files);
        $jobs = $this->read('app/Traits/Jobs.php');
        self::assertStringContainsString('return app(\\Illuminate\\Bus\\Dispatcher::class)->dispatchNow($job, $handler);', $jobs, 'in the process, without the sync queue (which serializes ShouldQueue jobs)');
        self::assertStringContainsString("[app(\\Illuminate\\Bus\\Dispatcher::class), 'dispatchNow'] : 'dispatch'", $jobs);
        self::assertStringContainsString('public function dispatchNow(', $jobs, 'the app\'s own method keeps its name');
        $installer = $this->read('app/Utilities/Installer.php');
        self::assertStringContainsString('app(\\Illuminate\\Bus\\Dispatcher::class)->dispatchNow(new A())', $installer);
        self::assertStringContainsString('$this->dispatchNow(new B())', $installer, 'the app defines dispatchNow itself');
    }

    public function testAPackageNamespaceThatMovedWithItsMajorIsFollowed(): void
    {
        $this->file('app/Providers/App.php', "<?php\nnamespace App\\Providers;\n\nuse Barryvdh\\Debugbar\\Facades\\Debugbar;\n\nclass App\n{\n    public function register()\n    {\n        \$this->app->register(\\Barryvdh\\Debugbar\\ServiceProvider::class);\n        \$x = 'Barryvdh\\Debugbar\\LaravelDebugbar';\n        \$y = \"Barryvdh\\\\Debugbar\\\\LaravelDebugbar\";\n        \$z = 'Barryvdh\\DebugbarExtra\\Thing';\n    }\n}\n");
        $rule = new PackageNamespaceRule();
        $step = self::laravelStep(12, 13, ['barryvdh/laravel-debugbar' => '3.16.0'], ['barryvdh/laravel-debugbar' => '4.4.5']);
        self::assertTrue($rule->appliesTo($step));

        $rule->apply($this->dir, $step);

        $code = $this->read('app/Providers/App.php');
        self::assertStringContainsString('use Fruitcake\LaravelDebugbar\Facades\Debugbar;', $code);
        self::assertStringContainsString('\Fruitcake\LaravelDebugbar\ServiceProvider::class', $code);
        self::assertStringContainsString("'Fruitcake\\LaravelDebugbar\\LaravelDebugbar'", $code);
        self::assertStringContainsString('"Fruitcake\\\\LaravelDebugbar\\\\LaravelDebugbar"', $code);
        self::assertStringContainsString("'Barryvdh\\DebugbarExtra\\Thing'", $code, 'only that namespace, not one that starts the same');
    }

    public function testContractMethodsLaravelAddedAreAddedWithTheInstalledSignature(): void
    {
        // vendor/: Laravel 11's contracts, found through Composer's PSR-4 map as in a real app.
        $this->file('vendor/composer/autoload_psr4.php', "<?php\nreturn ['Illuminate\\\\' => [__DIR__ . '/../laravel/src/Illuminate'], 'App\\\\' => [__DIR__ . '/../../app']];\n");
        $this->file('vendor/laravel/src/Illuminate/Contracts/Auth/UserProvider.php', "<?php\nnamespace Illuminate\\Contracts\\Auth;\ninterface UserProvider\n{\n    public function rehashPasswordIfRequired(Authenticatable \$user, #[\\SensitiveParameter] array \$credentials, bool \$force = false);\n}\n");
        $this->file('vendor/laravel/src/Illuminate/Contracts/Auth/Authenticatable.php', "<?php\nnamespace Illuminate\\Contracts\\Auth;\ninterface Authenticatable\n{\n    public function getAuthPassword();\n    public function getAuthPasswordName();\n}\n");
        $this->file('vendor/laravel/src/Illuminate/Auth/EloquentUserProvider.php', "<?php\nnamespace Illuminate\\Auth;\nclass EloquentUserProvider implements \\Illuminate\\Contracts\\Auth\\UserProvider\n{\n    public function retrieveById(\$identifier) {}\n    public function rehashPasswordIfRequired(\\Illuminate\\Contracts\\Auth\\Authenticatable \$user, array \$credentials, bool \$force = false) {}\n}\n");
        $this->file('vendor/laravel/src/Illuminate/Auth/GenericUser.php', "<?php\nnamespace Illuminate\\Auth;\ntrait AuthPasswordName\n{\n    public function getAuthPasswordName() { return 'password'; }\n}\n");
        $this->file('app/Auth/ExternalProvider.php', <<<'PHP'
            <?php

            namespace App\Auth;

            use Illuminate\Contracts\Auth\Authenticatable;
            use Illuminate\Contracts\Auth\UserProvider as Contract;

            class ExternalProvider implements \Countable, Contract
            {
                public function count(): int
                {
                    return 0;
                }

                public function retrieveById($identifier)
                {
                    return null;
                }
            }
            PHP);
        $this->file('app/Auth/Eloquent.php', "<?php\nnamespace App\\Auth;\n\nclass Eloquent extends \\Illuminate\\Auth\\EloquentUserProvider implements \\Illuminate\\Contracts\\Auth\\UserProvider\n{\n}\n");
        $this->file('app/Auth/Done.php', "<?php\nnamespace App\\Auth;\n\nclass Done implements \\Illuminate\\Contracts\\Auth\\UserProvider\n{\n    public function rehashPasswordIfRequired(\$user, array \$credentials, bool \$force = false)\n    {\n    }\n}\n");
        $this->file('app/Auth/Empty.php', "<?php\nnamespace App\\Auth;\n\nclass Blank implements \\Illuminate\\Contracts\\Auth\\UserProvider {}\n");
        $this->file('app/Models/Member.php', "<?php\nnamespace App\\Models;\n\nclass Member implements \\Illuminate\\Contracts\\Auth\\Authenticatable\n{\n    public function getAuthPassword()\n    {\n        return \$this->pass_hash;\n    }\n}\n");
        $rule = new ContractMethodsRule();
        self::assertTrue($rule->appliesTo(self::laravelStep(10, 11)));
        self::assertFalse($rule->appliesTo(self::laravelStep(11, 12)));

        $outcome = $rule->apply($this->dir, self::laravelStep(8, 12));

        self::assertSame(['app/Auth/Empty.php', 'app/Auth/ExternalProvider.php', 'app/Models/Member.php'], $outcome->changedFiles, 'not the class that inherits it from Laravel, nor the one that has it');
        $code = $this->read('app/Auth/ExternalProvider.php');
        self::assertStringContainsString("        return null;\n    }\n\n    /**\n     * Laravel 11 added this method to UserProvider", $code);
        self::assertStringContainsString("    public function rehashPasswordIfRequired(\\Illuminate\\Contracts\\Auth\\Authenticatable \$user, #[\\SensitiveParameter] array \$credentials, bool \$force = false)\n    {\n    }\n}", $code);
        self::assertStringContainsString("public function getAuthPasswordName()\n    {\n        return 'pass_hash';\n    }", $this->read('app/Models/Member.php'), 'the column the class already reads');
        self::assertSame(1, substr_count($this->read('app/Auth/Done.php'), 'rehashPasswordIfRequired'));
        // The classes load against the contracts.
        foreach (['Auth/ExternalProvider', 'Auth/Empty', 'Models/Member'] as $class) {
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("require '{$this->dir}/vendor/laravel/src/Illuminate/Contracts/Auth/Authenticatable.php'; require '{$this->dir}/vendor/laravel/src/Illuminate/Contracts/Auth/UserProvider.php'; require '{$this->dir}/app/{$class}.php'; echo 'loaded';") . ' 2>&1', $out);
        }
        self::assertSame(['loaded'], array_unique($out), implode("\n", $out));
        self::assertSame([], $rule->apply($this->dir, self::laravelStep(8, 12))->changedFiles, 'applied once');

        // Laravel 13: a method nothing could call before throws, so the class loads and the behavior is the same.
        $this->file('vendor/laravel/src/Illuminate/Contracts/Cache/Store.php', "<?php\nnamespace Illuminate\\Contracts\\Cache;\ninterface Store\n{\n    public function touch(\$key, \$seconds);\n}\n");
        $this->file('app/Cache/Store.php', "<?php\nnamespace App\\Cache;\nuse Illuminate\\Contracts\\Cache\\Store as CacheStore;\nclass Store implements CacheStore\n{\n}\n");
        $rule->apply($this->dir, self::laravelStep(12, 13));
        self::assertStringContainsString("public function touch(\$key, \$seconds)\n    {\n        throw new \\BadMethodCallException(static::class . '::touch() is not implemented (Laravel 13 added it to Store).');\n    }", $this->read('app/Cache/Store.php'));
    }
}
