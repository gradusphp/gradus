<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * spatie/laravel-activitylog 5 keeps what changed on a model in a column of its own (attribute_changes) and publishes no
 * migration for tables made by version 4: every logged save() fails for a missing column, which no page shows. The app
 * gets the migration of the package's upgrade guide, which also moves the changes already logged, and the renamed
 * methods that only changed name. batch_uuid stays: version 5 does not use it, and dropping it would lose data.
 */
final class ActivitylogFiveRule implements CodeRule
{
    private const PACKAGE = 'spatie/laravel-activitylog';

    private const METHODS = ['dontSubmitEmptyLogs' => 'dontLogEmptyChanges', 'submitEmptyLogs' => 'logEmptyChanges', 'getExtraProperty' => 'getProperty'];

    public function id(): string
    {
        return 'activitylog5-schema';
    }

    public function title(): string
    {
        return 'laravel-activitylog 5: the migration for its new column, and its renamed methods';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor(self::PACKAGE, 5);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        $readers = [];
        foreach (PhpFiles::in($projectPath, ['app', 'database', 'resources/views', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = $code;
            // The first two belong to LogOptions only; getExtraProperty() is asked where the file names the package.
            foreach (self::METHODS as $old => $name) {
                if ($old !== 'getExtraProperty' || str_contains($code, 'Activitylog')) {
                    $new = (string) preg_replace('/->' . $old . '\(/', "->{$name}(", $new);
                }
            }
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
            if (preg_match('/->properties(?:->|\[[\'"]|->get\([\'"])(?:attributes|old)\b/', $new)) {
                $readers[] = $relative;
            }
        }
        if ($readers !== []) {
            $notes[] = 'Version 5 keeps what changed on a model in $activity->attribute_changes, no longer in properties: ' . implode(', ', array_slice($readers, 0, 5)) . ' may read it from there.';
        }

        $config = (string) @file_get_contents("{$projectPath}/config/activitylog.php");
        $migrations = "{$projectPath}/database/migrations";
        $made = false;
        foreach (glob("{$migrations}/*.php") ?: [] as $file) {
            $made = $made || str_contains((string) file_get_contents($file), 'attribute_changes');
        }
        if (!$made && is_dir($migrations)) {
            // After every migration the app has, at a time that does not depend on when the upgrade runs.
            $files = array_map('basename', glob("{$migrations}/[0-9]*.php") ?: []);
            sort($files);
            $name = self::after(end($files) ?: '') . '_add_attribute_changes_to_activity_log_table.php';
            file_put_contents("{$migrations}/{$name}", self::migration());
            $changed[] = "database/migrations/{$name}";
            $notes[] = "database/migrations/{$name} adds activity_log.attribute_changes, which version 5 writes on every logged change, and moves the changes already logged there. On a large table it takes time: run it when few people use the app.";
        }
        if (preg_match('/[\'"](?:table_name|database_connection)[\'"]\s*=>\s*(?!env\(\s*[\'"]\w+[\'"]\s*(?:,\s*[\'"]activity_log[\'"]\s*)?\)|[\'"]activity_log[\'"])\S/', $config)) {
            $notes[] = 'config/activitylog.php sets a table or a connection of its own, which version 5 does not read: set $table / $connection on an Activity model of the app, name it in activity_model, and change the table in the new migration.';
        }

        return new RuleOutcome($changed, $notes);
    }

    /** A migration's timestamp one second after another's. */
    private static function after(string $last): string
    {
        $time = \DateTimeImmutable::createFromFormat('!Y_m_d_His', substr($last, 0, 17));

        return ($time === false ? new \DateTimeImmutable('2026-01-01') : $time->modify('+1 second'))->format('Y_m_d_His');
    }

    private static function migration(): string
    {
        return <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\DB;
            use Illuminate\Support\Facades\Schema;

            /**
             * spatie/laravel-activitylog 5: what changed on a model has a column of its own, apart from the custom properties
             * (https://github.com/spatie/laravel-activitylog/blob/main/UPGRADING.md).
             */
            return new class extends Migration
            {
                public function up(): void
                {
                    if (! Schema::hasTable('activity_log') || Schema::hasColumn('activity_log', 'attribute_changes')) {
                        return;
                    }
                    Schema::table('activity_log', function (Blueprint $table) {
                        $table->json('attribute_changes')->nullable();
                    });

                    $this->move('properties', 'attribute_changes');
                }

                public function down(): void
                {
                    $this->move('attribute_changes', 'properties');

                    Schema::table('activity_log', function (Blueprint $table) {
                        $table->dropColumn('attribute_changes');
                    });
                }

                private function move(string $from, string $to): void
                {
                    DB::table('activity_log')->select('id', $from, $to)->whereNotNull($from)->chunkById(500, function ($rows) use ($from, $to) {
                        foreach ($rows as $row) {
                            $values = json_decode($row->{$from}, true);
                            if (! is_array($values)) {
                                continue;
                            }
                            $changes = array_intersect_key($values, ['attributes' => true, 'old' => true]);
                            if ($changes === []) {
                                continue;
                            }
                            $rest = array_diff_key($values, $changes);
                            $kept = json_decode($row->{$to} ?? '[]', true) ?: [];

                            DB::table('activity_log')->where('id', $row->id)->update([
                                $from => $rest === [] ? null : json_encode($rest),
                                $to => json_encode($kept + $changes),
                            ]);
                        }
                    });
                }
            };

            PHP;
    }
}
