<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Data\VersionCatalog;
use LaravelUpgrader\Doctor\Check;
use LaravelUpgrader\Doctor\Doctor;
use LaravelUpgrader\Upgrade\Shell;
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
        $doctor = new \LaravelUpgrader\Doctor\Doctor(\LaravelUpgrader\Data\VersionCatalog::default());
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
