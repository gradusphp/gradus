<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Data\VersionCatalog;
use Gradus\Doctor\Check;
use Gradus\Doctor\Doctor;
use Gradus\Upgrade\Shell;
use PHPUnit\Framework\TestCase;

final class DoctorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-doctor-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        file_put_contents("{$this->dir}/composer.json", json_encode(['require' => ['php' => '^8.2', 'laravel/framework' => '^12.0']]));
    }

    protected function tearDown(): void
    {
        (new Shell())->run(['rm', '-rf', $this->dir], sys_get_temp_dir());
    }

    public function testTheSuiteIsWherePhpunitXmlSaysOrNowhere(): void
    {
        mkdir("{$this->dir}/vendor/bin", 0777, true);
        touch("{$this->dir}/vendor/bin/phpunit");
        file_put_contents("{$this->dir}/phpunit.xml", '<phpunit><testsuites><testsuite name="x"><directory suffix="Test.php">./modules/*/Tests</directory></testsuite></testsuites></phpunit>');
        $suite = new \Gradus\Upgrade\TestSuite($this->dir, new Shell());

        self::assertFalse($suite->exists(), 'phpunit.xml alone is no suite');
        self::assertNull($suite->unsafeReason(false));

        mkdir("{$this->dir}/modules/Cms/Tests", 0777, true);
        file_put_contents("{$this->dir}/modules/Cms/Tests/ATest.php", "<?php\nclass ATest { use RefreshDatabase; }\n");

        self::assertTrue($suite->exists());
        self::assertStringContainsString('RefreshDatabase', (string) $suite->unsafeReason(false), 'tests outside tests/ can wipe the database too');
    }

    public function testEnvIsReadWithoutRunningItAndValuesAreNeverShown(): void
    {
        file_put_contents("{$this->dir}/.env", "APP_ENV=local\n# comment\nMAIL_MAILER=smtp\nMAIL_HOST=smtp.example.com\nDB_HOST=10.0.0.7\n"
            . "STRIPE_SECRET=\"sk_live_secret value\"\nJWT_SECRET=internal\nEMPTY_TOKEN=\nexport SLACK_WEBHOOK_URL='https://hooks.example/x' # note\n");

        $env = Doctor::readEnv("{$this->dir}/.env");
        self::assertSame('sk_live_secret value', $env['STRIPE_SECRET']);
        self::assertSame('https://hooks.example/x', $env['SLACK_WEBHOOK_URL']);

        $checks = $this->checks();
        $text = implode("\n", array_map(static fn (Check $c) => "{$c->status} {$c->title} {$c->detail}", $checks));

        self::assertStringContainsString('warn Mail can reach real people', $text);
        self::assertStringContainsString('warn DB_HOST is not local', $text);
        self::assertStringContainsString('STRIPE_SECRET, SLACK_WEBHOOK_URL', $text);
        self::assertStringNotContainsString('JWT_SECRET', $text, 'the app\'s own secrets are not outside services');
        self::assertStringNotContainsString('sk_live', $text, 'values are never printed');
        self::assertStringNotContainsString('10.0.0.7', $text);
        self::assertStringNotContainsString('smtp.example.com', $text);
    }

    public function testASafeCopyPassesTheEnvironmentChecks(): void
    {
        file_put_contents("{$this->dir}/.env", "APP_ENV=local\nMAIL_MAILER=log\nMAIL_HOST=sandbox.invalid\nDB_HOST=127.0.0.1\nDB_DATABASE=shop_sandbox\n");

        $env = array_filter($this->checks(), static fn (Check $c) => $c->group === Doctor::ENV);

        self::assertSame([Check::OK], array_values(array_unique(array_map(static fn (Check $c) => $c->status, $env))));
    }

    public function testProductionAndAMissingRepositoryAreBlocking(): void
    {
        file_put_contents("{$this->dir}/.env", "APP_ENV=production\n");

        $failed = array_map(static fn (Check $c) => $c->title, array_filter($this->checks(), static fn (Check $c) => $c->status === Check::FAIL));

        self::assertContains('Not a git repository', $failed);
        self::assertContains('APP_ENV is production', $failed);
        self::assertContains('No composer.lock', $failed);
    }

    public function testFollowsUpgradesPlanAndThePhpInitRecorded(): void
    {
        // A Laravel 8 copy made with init --php=8.1, while composer.json still allows 7.3.
        file_put_contents("{$this->dir}/composer.json", json_encode(['require' => ['php' => '^7.3|^8.0', 'laravel/framework' => '^8.0']]));
        file_put_contents("{$this->dir}/composer.lock", json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v8.83.0']]]));
        mkdir("{$this->dir}/.gradus");
        file_put_contents("{$this->dir}/.gradus/copy.json", json_encode(['source' => '/elsewhere/shop', 'copy' => $this->dir, 'php' => '8.1']));
        // Packagist: Laravel 9, 10 and 11 have no release without a known advisory, so upgrade crosses 8 → 12 at once.
        $versions = ['v8.83.0', 'v9.52.0', 'v10.48.0', 'v11.44.0', 'v12.0.0', 'v13.0.0'];
        $http = new \Symfony\Component\HttpClient\MockHttpClient([
            new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['packages' => ['laravel/framework' => array_map(static fn ($v) => ['version' => $v], $versions)]])),
            new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['advisories' => ['laravel/framework' => [['affectedVersions' => '>=9.0.0,<12.0.0']]]])),
        ]);

        $doctor = new Doctor(VersionCatalog::default(), secureReleases: new \Gradus\Audit\SecureReleaseChecker($http));
        $titles = implode("\n", array_map(static fn (Check $c) => $c->title, $doctor->check($this->dir, null, 13, runApp: false)));

        self::assertStringNotContainsString('PHP 7.3', $titles, 'the PHP recorded by init, not the lowest composer.json allows');
        self::assertMatchesRegularExpression('/PHP 8\.1[: ]/', $titles);
        // Laravel 12 needs PHP 8.2: the version upgrade will ask for, not the 8.3 a major-by-major plan would.
        self::assertMatchesRegularExpression('/PHP 8\.2[: ]/', $titles);
        self::assertDoesNotMatchRegularExpression('/PHP 8\.3[: ]/', $titles);
    }

    public function testAPhpNotInstalledYetGetsTheExtensionsTheAppNeeds(): void
    {
        $doctor = new Doctor(VersionCatalog::default());
        $doctor->missingPhp = ['8.5'];
        $doctor->missingExtensions = ['8.3' => ['gd']];
        $doctor->neededExtensions = ['gd', 'pdo_mysql'];

        self::assertSame(['8.3' => ['gd'], '8.5' => ['gd', 'pdo_mysql']], $doctor->extensionsToInstall());
    }

    /** @return list<Check> */
    private function checks(): array
    {
        return (new Doctor(VersionCatalog::default()))->check($this->dir, '8.2', 12, runApp: false);
    }

    public function testEveryPhpOfThePlanMustHaveTheExtensionsTheAppNeeds(): void
    {
        $dir = sys_get_temp_dir() . '/lu-ext-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/composer.json", json_encode(['require' => ['php' => '^8.2', 'ext-json' => '*']]));
        file_put_contents("{$dir}/composer.lock", json_encode(['packages' => [['name' => 'acme/fast', 'require' => ['ext-surely-missing-ext' => '*']]]]));
        $doctor = new \Gradus\Doctor\Doctor(\Gradus\Data\VersionCatalog::default());
        $m = new \ReflectionMethod($doctor, 'extensions');

        $checks = $m->invoke($doctor, $dir, ['8.x' => PHP_BINARY], ['DB_CONNECTION' => 'sqlite', 'CACHE_STORE' => 'redis']);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertCount(1, $checks);
        $text = $checks[0]->title . ' ' . $checks[0]->detail;
        self::assertStringContainsString('surely-missing-ext', $text);
        self::assertStringContainsString('acme/fast', $text, 'it says which package needs it');
        self::assertStringNotContainsString('json', $checks[0]->title, 'loaded extensions are not listed');
    }
}
