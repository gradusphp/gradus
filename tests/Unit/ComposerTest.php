<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Composer;
use Gradus\Upgrade\Shell;
use PHPUnit\Framework\TestCase;

final class ComposerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-composer-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        // A stand-in for composer: it saves the composer.json it was run with.
        file_put_contents("{$this->dir}/fake-composer", '<?php file_put_contents(getcwd() . "/seen-" . $argv[1] . ".json", file_get_contents(getcwd() . "/composer.json"));');
    }

    protected function tearDown(): void
    {
        (new Shell())->run(['rm', '-rf', $this->dir], sys_get_temp_dir());
    }

    public function testAnOldLockInstallsWithItsPluginsAllowedAndComposerJsonUntouched(): void
    {
        // An app from before Composer 2.2: plugins in the lock, no allow-plugins (Composer 2.11 refuses it as is).
        $original = "{\n    \"require\": {\"laravel/framework\": \"^8.0\"},\n    \"autoload-dev\": {},\n    \"config\": {\"sort-packages\": true}\n}\n";
        file_put_contents("{$this->dir}/composer.json", $original);
        file_put_contents("{$this->dir}/composer.lock", json_encode(['packages' => [
            ['name' => 'composer/package-versions-deprecated', 'type' => 'composer-plugin'],
            ['name' => 'laravel/framework', 'type' => 'library'],
        ], 'packages-dev' => [['name' => 'pestphp/pest-plugin', 'type' => 'composer-plugin']]]));

        $result = (new Composer($this->dir, new Shell(), "{$this->dir}/fake-composer"))->install(PHP_BINARY);

        self::assertTrue($result->ok());
        $seen = json_decode((string) file_get_contents("{$this->dir}/seen-install.json"), true);
        self::assertSame(['composer/package-versions-deprecated' => true, 'pestphp/pest-plugin' => true], $seen['config']['allow-plugins']);
        self::assertTrue($seen['config']['sort-packages']);
        self::assertStringContainsString('"autoload-dev": {}', (string) file_get_contents("{$this->dir}/seen-install.json"), 'empty objects stay objects');
        self::assertFileExists("{$this->dir}/seen-dump-autoload.json", 'the autoloader dump runs with them allowed too');
        self::assertSame($original, file_get_contents("{$this->dir}/composer.json"), 'put back byte for byte');
    }

    public function testAnAppThatListsItsPluginsIsLeftAlone(): void
    {
        $original = json_encode(['config' => ['allow-plugins' => ['pestphp/pest-plugin' => false]]]);
        file_put_contents("{$this->dir}/composer.json", $original);
        file_put_contents("{$this->dir}/composer.lock", json_encode(['packages' => [['name' => 'pestphp/pest-plugin', 'type' => 'composer-plugin']]]));

        (new Composer($this->dir, new Shell(), "{$this->dir}/fake-composer"))->install(PHP_BINARY);

        self::assertSame($original, file_get_contents("{$this->dir}/seen-install.json"), 'the owner\'s choice is kept, even a refusal');
    }

    public function testAnUpdateThatDiesOnItsOwnPluginsIsFinishedByAFreshInstall(): void
    {
        file_put_contents("{$this->dir}/composer.json", '{}');
        $composer = fn (string $message) => file_put_contents("{$this->dir}/fake-composer", '<?php touch(getcwd() . "/ran-" . $argv[1]); if ($argv[1] === "update") { echo "' . $message . '"; exit(255); }');

        $composer('Fatal error: Cannot redeclare Amp\\delay() (previously declared in x)');
        self::assertTrue((new Composer($this->dir, new Shell(), "{$this->dir}/fake-composer"))->update(PHP_BINARY)->ok());
        self::assertFileExists("{$this->dir}/ran-install");

        unlink("{$this->dir}/ran-install");
        $composer('Your requirements could not be resolved');
        self::assertFalse((new Composer($this->dir, new Shell(), "{$this->dir}/fake-composer"))->update(PHP_BINARY)->ok());
        self::assertFileDoesNotExist("{$this->dir}/ran-install", 'a real conflict is reported as it is');
    }
}
