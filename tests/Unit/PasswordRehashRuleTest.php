<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\PasswordRehashRule;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class PasswordRehashRuleTest extends TestCase
{
    private const HASHES = 'public function setPasswordAttribute($value): void { if ($value != null && strlen($value) > 0) { $this->attributes[\'password\'] = bcrypt($value); } }';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-rehash-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/app/Models", 0777, true);
        mkdir("{$this->dir}/config");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function run_(string $method, ?string $config = null): \Gradus\Upgrade\Rule\RuleOutcome
    {
        @unlink("{$this->dir}/config/hashing.php");
        file_put_contents("{$this->dir}/app/Models/User.php", "<?php\nclass User extends Model\n{\n    {$method}\n}\n");
        if ($config !== null) {
            file_put_contents("{$this->dir}/config/hashing.php", $config);
        }

        return (new PasswordRehashRule())->apply($this->dir, new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '10', '12', ''), [11, 12], '8.2', '8.2'));
    }

    public function testAModelThatHashesEverythingIsNotRehashedAtSignIn(): void
    {
        $config = "<?php\n\nreturn [\n\n    // the driver [bcrypt]\n    'driver' => 'bcrypt',\n    'bcrypt' => ['rounds' => 10],\n];\n";
        self::assertSame(['config/hashing.php'], $this->run_(self::HASHES, $config)->changedFiles);
        self::assertSame(['rehash_on_login' => false, 'driver' => 'bcrypt', 'bcrypt' => ['rounds' => 10]], require "{$this->dir}/config/hashing.php");

        self::assertSame(['config/hashing.php'], $this->run_('protected function password(): Attribute { return Attribute::make(set: fn ($v) => Hash::make($v)); }')->changedFiles, 'no config file: one is made');
        self::assertStringContainsString("'rehash_on_login' => false", (string) file_get_contents("{$this->dir}/config/hashing.php"));
    }

    public function testAModelThatLooksFirstIsLeftAlone(): void
    {
        self::assertSame([], $this->run_('public function setPasswordAttribute($p) { $this->attributes[\'password\'] = Hash::needsRehash($p) ? Hash::make($p) : $p; }')->changedFiles);
        self::assertSame([], $this->run_('public function setNameAttribute($n) { $this->attributes[\'name\'] = bcrypt($n); }')->changedFiles);
        self::assertFileDoesNotExist("{$this->dir}/config/hashing.php");
    }

    public function testAChoiceTheAppMadeIsNotOverwritten(): void
    {
        $outcome = $this->run_(self::HASHES, "<?php\nreturn ['rehash_on_login' => true];\n");
        self::assertSame([], $outcome->changedFiles);
        self::assertCount(1, $outcome->notes);
        self::assertSame([], $this->run_(self::HASHES, "<?php\nreturn ['rehash_on_login' => false];\n")->notes);
    }
}
