<?php

declare(strict_types=1);

namespace LaravelUpgrader\Tests\Unit;

use LaravelUpgrader\Baseline\Route;
use LaravelUpgrader\Setup\CopyEnvironment;
use LaravelUpgrader\Setup\RouteParameters;
use PHPUnit\Framework\TestCase;

final class InitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-init-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheCopysEnvReachesNoRealService(): void
    {
        file_put_contents("{$this->dir}/source.env", implode("\n", [
            'APP_ENV=production', 'APP_KEY=base64:abc', 'APP_URL=https://shop.example.com', 'DB_DATABASE=shop', 'DB_PASSWORD=secret-db',
            'MAIL_MAILER=smtp', 'MAIL_PASSWORD=mailpass', 'STRIPE_SECRET=sk_live_x', 'AWS_ACCESS_KEY_ID=AKIA', 'PUSHER_APP_KEY=pk', 'SENTRY_LARAVEL_DSN=https://x@sentry',
            'QUEUE_CONNECTION=redis', '# a comment', 'FEATURE_FLAG=on',
        ]));
        $blanked = CopyEnvironment::write("{$this->dir}/source.env", "{$this->dir}/.env", ['DB_DATABASE' => 'shop_upgrade'] + CopyEnvironment::safeOverrides('http://127.0.0.1:8800', 'shop_upgrade'));
        $env = CopyEnvironment::read("{$this->dir}/.env");

        self::assertSame('local', $env['APP_ENV']);
        self::assertSame('base64:abc', $env['APP_KEY'], 'encrypted data must still read');
        self::assertSame('secret-db', $env['DB_PASSWORD'], 'the copy connects to its database');
        self::assertSame('shop_upgrade', $env['DB_DATABASE']);
        self::assertSame('log', $env['MAIL_MAILER']);
        self::assertSame('sync', $env['QUEUE_CONNECTION']);
        self::assertSame('http://127.0.0.1:8800', $env['APP_URL']);
        foreach (['MAIL_PASSWORD', 'STRIPE_SECRET', 'AWS_ACCESS_KEY_ID', 'PUSHER_APP_KEY', 'SENTRY_LARAVEL_DSN'] as $name) {
            self::assertSame('', $env[$name], "{$name} is blanked");
            self::assertContains($name, $blanked);
        }
        self::assertSame('on', $env['FEATURE_FLAG']);
        self::assertSame('14', $env['REDIS_DB']);
    }

    public function testRouteParametersComeFromTheFirstRowOfTheirTable(): void
    {
        $db = "{$this->dir}/app.sqlite";
        $pdo = new \PDO("sqlite:{$db}");
        $pdo->exec('CREATE TABLE contacts (id INTEGER PRIMARY KEY, slug TEXT); INSERT INTO contacts VALUES (7, "anna"), (9, "bruno");');
        $pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY); INSERT INTO categories VALUES (3);');
        $routes = [
            new Route(['GET', 'HEAD'], 'contacts/{contact}', null, 'C@show', ['web']),
            new Route(['GET', 'HEAD'], 'people/{contact:slug}/edit', null, 'C@edit', ['web']),
            new Route(['GET', 'HEAD'], 'categories/{category}', null, 'Cat@show', ['web']),
            new Route(['GET', 'HEAD'], 'reports/{year}', null, 'R@show', ['web']),
            new Route(['DELETE'], 'contacts/{contact}', null, 'C@destroy', ['web']),
        ];

        $values = RouteParameters::guess($routes, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db]);

        self::assertSame('7', $values['contact'], 'the first binding wins: {contact} is the id');
        self::assertSame('3', $values['category'], 'category → categories');
        self::assertArrayNotHasKey('year', $values, 'no table: those pages are skipped');
    }
}
