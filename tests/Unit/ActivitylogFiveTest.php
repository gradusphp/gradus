<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\ActivitylogFiveRule;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class ActivitylogFiveTest extends TestCase
{
    public function testTheNewColumnGetsItsMigrationOnce(): void
    {
        $dir = sys_get_temp_dir() . '/lu-activity-' . bin2hex(random_bytes(4));
        foreach (['app', 'config', 'database/migrations', 'resources/views'] as $folder) {
            mkdir("{$dir}/{$folder}", 0777, true);
        }
        file_put_contents("{$dir}/composer.json", '{}');
        file_put_contents("{$dir}/database/migrations/2024_03_26_235959_create_activity_log_table.php", '<?php');
        file_put_contents("{$dir}/app/Post.php", "<?php\nreturn LogOptions::defaults()->logAll()->dontSubmitEmptyLogs();\n");
        file_put_contents("{$dir}/resources/views/log.blade.php", "{{ \$activity->properties['old']['name'] }}");
        file_put_contents("{$dir}/config/activitylog.php", "<?php return ['table_name' => env('ACTIVITY_LOGGER_TABLE_NAME', 'activity_log'), 'database_connection' => env('ACTIVITY_LOGGER_DB_CONNECTION')];");
        $step = new StepContext(new UpgradeStep(UpgradeStep::LARAVEL, '12', '13', ''), [13], '8.4', '8.4', ['spatie/laravel-activitylog' => '4.12.3'], ['spatie/laravel-activitylog' => '5.1.8']);
        $rule = new ActivitylogFiveRule();

        self::assertTrue($rule->appliesTo($step));
        $outcome = $rule->apply($dir, $step);
        $migration = "{$dir}/database/migrations/2024_03_27_000000_add_attribute_changes_to_activity_log_table.php";
        $again = $rule->apply($dir, $step);
        $post = (string) file_get_contents("{$dir}/app/Post.php");
        $code = (string) @file_get_contents($migration);
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($migration), $out, $exit);
        file_put_contents("{$dir}/config/activitylog.php", "<?php return ['table_name' => 'audit'];");
        $custom = $rule->apply($dir, $step);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertEqualsCanonicalizing(['app/Post.php', 'database/migrations/2024_03_27_000000_add_attribute_changes_to_activity_log_table.php'], $outcome->changedFiles);
        self::assertSame([], $again->changedFiles, 'one migration, whatever the runs');
        self::assertStringContainsString('->dontLogEmptyChanges()', $post);
        self::assertStringStartsWith("<?php\n", $code);
        self::assertSame(0, $exit);
        self::assertCount(2, $outcome->notes);
        self::assertStringContainsString('resources/views/log.blade.php', $outcome->notes[0]);
        self::assertStringContainsString('a table or a connection of its own', implode(' ', $custom->notes));
    }
}
