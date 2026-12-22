<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\BackupConfigRule;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class BackupConfigRuleTest extends TestCase
{
    private const CONFIG = <<<'PHP'
        <?php

        return [
            'backup' => [
                'source' => [
                    'files' => [
                        // what goes in
                        'include' => ['/app'],
                        'exclude' => [],
                    ],
                ],
            ],
            'notifications' => [
                'notifications' => [
                    \Spatie\Backup\Notifications\Notifications\BackupHasFailed::class => ['mail'],
                    \Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification::class => ['mail'],
                ],
                'slack' => ['webhook_url' => '', 'channel' => null],
            ],
        ];
        PHP;

    public function testAnOlderConfigurationWorksWithVersionNine(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-backup-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/config", 0777, true);
        mkdir("{$dir}/app");
        file_put_contents("{$dir}/config/backup.php", self::CONFIG);
        file_put_contents("{$dir}/app/Failed.php", "<?php\nuse Spatie\\Backup\\Notifications\\Notifications\\BackupHasFailed;\nclass Failed extends BackupHasFailed {}\n");
        $step = static fn (string $from, string $to) => new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '8', '12', ''), [9, 10, 11, 12], '8.2', '8.2', ['spatie/laravel-backup' => $from], ['spatie/laravel-backup' => $to]);
        try {
            $rule = new BackupConfigRule();
            self::assertFalse($rule->appliesTo($step('9.0.0', '9.3.6')));
            self::assertTrue($rule->appliesTo($step('6.16.5', '9.3.6')));
            self::assertEqualsCanonicalizing(['config/backup.php', 'app/Failed.php'], $rule->apply($dir, $step('6.16.5', '9.3.6'))->changedFiles);

            $config = require "{$dir}/config/backup.php";
            self::assertSame(['relative_path' => null, 'include' => ['/app'], 'exclude' => []], $config['backup']['source']['files']);
            self::assertEqualsCanonicalizing(['username' => null, 'icon' => null, 'webhook_url' => '', 'channel' => null], $config['notifications']['slack']);
            self::assertEqualsCanonicalizing(['username', 'icon', 'webhook_url', 'channel'], array_keys($config['notifications']['slack']));
            self::assertSame(['Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification', 'Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification'], array_keys($config['notifications']['notifications']));
            self::assertStringContainsString("\nuse Spatie\\Backup\\Notifications\\Notifications\\BackupHasFailedNotification as BackupHasFailed;\nclass Failed extends BackupHasFailed {}", (string) file_get_contents("{$dir}/app/Failed.php"));
            self::assertSame([], $rule->apply($dir, $step('6.16.5', '9.3.6'))->changedFiles, 'once');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
