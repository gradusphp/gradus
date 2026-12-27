<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Baseline\Route;
use Gradus\Setup\CopyEnvironment;
use Gradus\Setup\PassportKeys;
use Gradus\Setup\RouteParameters;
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

    public function testSettingsNamedAfterASecretAreKept(): void
    {
        file_put_contents("{$this->dir}/source.env", implode("\n", [
            'PASSWORD_CONFIRM_TIMEOUT=10800', 'API_TOKEN_EXPIRATION_YEARS="15"', 'PASSWORD_RESET_MAX_ATTEMPTS_PER_MIN=50', 'RESET_PASSWORD_LINK_EXPIRES=900 # minutes',
            'MAIL_PASSWORD=123456', 'TOKEN_TTL=abc123',
        ]));
        $blanked = CopyEnvironment::write("{$this->dir}/source.env", "{$this->dir}/.env", []);
        $env = CopyEnvironment::read("{$this->dir}/.env");

        self::assertSame(['MAIL_PASSWORD', 'TOKEN_TTL'], $blanked, 'a numeric password is still a password');
        self::assertSame('10800', $env['PASSWORD_CONFIRM_TIMEOUT']);
        self::assertSame('15', $env['API_TOKEN_EXPIRATION_YEARS']);
        self::assertSame('900', $env['RESET_PASSWORD_LINK_EXPIRES']);
    }

    public function testTheTestsKeepThePasswordOfTheirOwnLocalDatabase(): void
    {
        $write = function (string ...$lines): array {
            file_put_contents("{$this->dir}/source.env", implode("\n", $lines));

            return CopyEnvironment::write("{$this->dir}/source.env", "{$this->dir}/.env", []);
        };
        self::assertSame(['TEST_API_PASSWORD'], $write('DB_HOST=db.example.com', 'DB_TEST_HOST=127.0.0.1', 'DB_TEST_PASSWORD=pw', 'TEST_API_PASSWORD=x'));
        self::assertSame('pw', CopyEnvironment::read("{$this->dir}/.env")['DB_TEST_PASSWORD']);
        self::assertSame([], $write('DB_HOST=localhost', 'TEST_DB_PASSWORD=pw'), 'no host of its own: the one of the app');
        self::assertSame(['DB_TEST_PASSWORD'], $write('DB_HOST=127.0.0.1', 'DB_TEST_HOST=db.example.com', 'DB_TEST_PASSWORD=pw'), 'on another server');
        self::assertSame(['DB_TEST_PASSWORD'], $write('DB_HOST=db.example.com', 'DB_TEST_PASSWORD=pw'));
        self::assertSame(['DB_TEST_PASSWORD'], $write('DATABASE_URL=mysql://u:p@db.example.com/x', 'DB_TEST_PASSWORD=pw'));
        self::assertSame(['DB_TEST_PASSWORD'], $write('DB_HOST=127.0.0.1', 'DB_TEST_URL=mysql://db.example.com/x', 'DB_TEST_PASSWORD=pw'));
        self::assertSame(['DB_TEST_PASSWORD'], $write('DB_HOST=127.0.0.1', 'DB_HOST_TEST=db.example.com', 'DB_TEST_PASSWORD=pw'));
        self::assertSame([], $write('DB_HOST=127.0.0.1', 'DB_TEST_HOST=${DB_HOST}', 'DB_TEST_DATABASE=shop_test', 'DB_TEST_PASSWORD=pw'));
        self::assertSame([], $write('DB_HOST=127.0.0.1', 'FIREBASE_DATABASE_URL=https://x.firebaseio.com', 'MONGODB_HOST=mongo.example.com', 'TEST_URL=https://shop.example.com', 'DB_DATABASE=shop', 'DB_TEST_DATABASE="${DB_DATABASE}_test"', 'DB_TEST_PASSWORD=pw'));
        self::assertSame(['DB_TEST_PASSWORD' => 'shop_test'], CopyEnvironment::testDatabases(CopyEnvironment::read("{$this->dir}/.env")));
    }

    public function testAPrivateKeyOverSeveralLinesIsBlankedWhole(): void
    {
        file_put_contents("{$this->dir}/source.env", implode("\n", [
            'PASSPORT_PRIVATE_KEY="-----BEGIN RSA PRIVATE KEY-----', 'c2VjcmV0', 'QUJD=', '-----END RSA PRIVATE KEY-----"',
            'STRIPE_SECRET="', 'sk_live_x"', 'WELCOME="Hello', 'there"', "TYPO='never closed", 'FEATURE_FLAG=on',
        ]));
        $blanked = CopyEnvironment::write("{$this->dir}/source.env", "{$this->dir}/.env", []);
        $written = (string) file_get_contents("{$this->dir}/.env");

        self::assertSame(['PASSPORT_PRIVATE_KEY', 'STRIPE_SECRET'], $blanked);
        foreach (['c2VjcmV0', 'QUJD', 'END RSA', 'sk_live_x'] as $secret) {
            self::assertStringNotContainsString($secret, $written);
        }
        self::assertStringContainsString("WELCOME=\"Hello\nthere\"\nTYPO='never closed\nFEATURE_FLAG=on\n", $written);
    }

    public function testACopyOfAPassportAppGetsKeysOfItsOwnOutOfGit(): void
    {
        self::assertNull(PassportKeys::create($this->dir, PHP_BINARY), 'no Passport, nothing to do');

        mkdir("{$this->dir}/vendor/laravel/passport", 0777, true);
        mkdir("{$this->dir}/storage");
        exec('git init -q ' . escapeshellarg($this->dir));
        file_put_contents("{$this->dir}/artisan", '<?php if ($argv[1] !== "passport:keys") { exit(1); } foreach (["private", "public"] as $k) { file_put_contents(__DIR__ . "/storage/oauth-{$k}.key", $k); }');

        self::assertStringContainsString('new encryption keys', (string) PassportKeys::create($this->dir, PHP_BINARY));
        self::assertFileExists("{$this->dir}/storage/oauth-private.key");
        exec('git -C ' . escapeshellarg($this->dir) . ' status --porcelain -uall', $status);
        self::assertStringNotContainsString('oauth', implode("\n", $status));
        self::assertNull(PassportKeys::create($this->dir, PHP_BINARY), 'existing keys are left alone');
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
            new Route(['GET', 'HEAD'], '{contact_id}/{categoryId}/{year_id}', null, 'R@tenant', ['web']),
            new Route(['DELETE'], 'contacts/{contact}', null, 'C@destroy', ['web']),
        ];

        $values = RouteParameters::guess($routes, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db]);

        self::assertSame('7', $values['contact'], 'the first binding wins: {contact} is the id');
        self::assertSame('3', $values['category'], 'category → categories');
        self::assertArrayNotHasKey('year', $values, 'no table: those pages are skipped');
        self::assertSame(['7', '3', null], [$values['contact_id'] ?? null, $values['categoryId'] ?? null, $values['year_id'] ?? null], '{company_id} is the id of a company');
    }

    public function testEachFilamentResourceHasItsOwnRecord(): void
    {
        $db = "{$this->dir}/app.sqlite";
        $pdo = new \PDO("sqlite:{$db}");
        $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, deleted_at TEXT); INSERT INTO posts VALUES (4, "2024-01-01"), (5, NULL);');
        $pdo->exec('CREATE TABLE shop_brands (id INTEGER PRIMARY KEY, slug TEXT); INSERT INTO shop_brands VALUES (2, "acme");');
        mkdir("{$this->dir}/vendor/composer", 0777, true);
        file_put_contents("{$this->dir}/vendor/composer/autoload_psr4.php", '<?php return ["App\\\\" => [dirname(__DIR__, 2) . "/app"]];');
        foreach (['Post' => ['', ''], 'Brand' => ["protected static ?string \$model = \\App\\Models\\Shop\\Brand::class;", '\Shop']] as $name => [$model, $space]) {
            @mkdir("{$this->dir}/app/Filament/Resources/{$name}Resource/Pages", 0777, true);
            @mkdir("{$this->dir}/app/Models/Shop", 0777, true);
            file_put_contents("{$this->dir}/app/Filament/Resources/{$name}Resource.php", "<?php\nnamespace App\\Filament\\Resources;\nclass {$name}Resource {\n{$model}\n}\n");
            file_put_contents("{$this->dir}/app/Filament/Resources/{$name}Resource/Pages/Edit{$name}.php", "<?php\nnamespace App\\Filament\\Resources\\{$name}Resource\\Pages;\nuse App\\Filament\\Resources\\{$name}Resource;\nclass Edit{$name} { protected static string \$resource = {$name}Resource::class; }\n");
            file_put_contents("{$this->dir}/app/Models" . str_replace('\\', '/', $space) . "/{$name}.php", "<?php\nnamespace App\\Models{$space};\nclass {$name} {" . ($name === 'Brand' ? " protected \$table = 'shop_brands'; public function getRouteKeyName() { return 'slug'; }" : '') . "}\n");
        }
        $route = static fn (string $uri, string $name) => new Route(['GET', 'HEAD'], $uri, null, "App\\Filament\\Resources\\{$name}Resource\\Pages\\Edit{$name}", ['web']);

        self::assertSame(['admin/posts/{record}' => '5', 'admin/shop/brands/{record}' => 'acme'],
            RouteParameters::guess([$route('admin/posts/{record}/edit', 'Post'), $route('admin/shop/brands/{record}/edit', 'Brand')], ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db], $this->dir));
    }

    public function testTheCopySignsItsTokensWithAKeyOfItsOwn(): void
    {
        $from = (string) tempnam(sys_get_temp_dir(), 'lu-env-');
        $to = (string) tempnam(sys_get_temp_dir(), 'lu-env-');
        file_put_contents($from, "JWT_SECRET=real-signing-secret\nJWT_REFRESH_SECRET=\nSTRIPE_SECRET=sk_live_x\n");

        $blanked = \Gradus\Setup\CopyEnvironment::write($from, $to, []);
        $env = \Gradus\Setup\CopyEnvironment::read($to);

        self::assertSame(['STRIPE_SECRET'], $blanked);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $env['JWT_SECRET'], 'not empty, and not the real one');
        self::assertSame('', $env['JWT_REFRESH_SECRET']);
        @unlink($from);
        @unlink($to);
    }

    public function testCompiledPagesAreMadeAgainAfterAPackageChanges(): void
    {
        $dir = sys_get_temp_dir() . '/lu-views-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/storage/framework/views", 0777, true);
        touch("{$dir}/storage/framework/views/abc.php");
        touch("{$dir}/storage/framework/views/.gitignore");

        \Gradus\Upgrade\UpgradeRunner::forgetCompiledViews($dir);

        self::assertSame(['.gitignore'], array_values(array_diff(scandir("{$dir}/storage/framework/views") ?: [], ['.', '..'])));
        (new \Gradus\Upgrade\Shell())->run(['rm', '-rf', $dir], sys_get_temp_dir());
    }
}
