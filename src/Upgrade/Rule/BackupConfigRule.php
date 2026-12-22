<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * laravel-backup and a configuration published by an older version. Version 8 renamed its notifications (BackupHasFailed →
 * BackupHasFailedNotification): with the old names in config/backup.php nobody is told that a backup failed. Version 9
 * reads options that did not exist before without a default ("Undefined array key "relative_path""): backups stop. They
 * are added with the value that means what happened before, null.
 */
final class BackupConfigRule implements CodeRule
{
    private const PACKAGE = 'spatie/laravel-backup';
    private const FILE = 'config/backup.php';
    private const NOTIFICATIONS = 'BackupHasFailed|BackupWasSuccessful|CleanupHasFailed|CleanupWasSuccessful|HealthyBackupWasFound|UnhealthyBackupWasFound';
    /** Path of the section => options version 9 requires there, absent from older configurations. */
    private const REQUIRED = ['backup.source.files' => ['relative_path'], 'notifications.slack' => ['channel', 'username', 'icon']];

    public function id(): string
    {
        return 'laravel-backup-config';
    }

    public function title(): string
    {
        return 'laravel-backup 8 and 9: renamed notifications, and the options an older configuration does not have';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor(self::PACKAGE, 8) || $step->packageReachesMajor(self::PACKAGE, 9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        if ($step->packageReachesMajor(self::PACKAGE, 8)) {
            foreach (PhpFiles::in($projectPath, ['app', 'config', 'src', 'routes', 'tests']) as $relative => $absolute) {
                $code = (string) file_get_contents($absolute);
                $name = 'Spatie\\\\Backup\\\\Notifications\\\\Notifications\\\\(' . self::NOTIFICATIONS . ')\b';
                // An import keeps its short name in the file: the code below it stays as it is.
                $new = (string) preg_replace_callback("/^(\s*use\s+\\\\?){$name}\s*;/m", static fn (array $m) => $m[1] . 'Spatie\Backup\Notifications\Notifications\\' . "{$m[2]}Notification as {$m[2]};", $code);
                $new = (string) preg_replace_callback("/{$name}/", static fn (array $m) => "{$m[0]}Notification", $new);
                if ($new !== $code) {
                    file_put_contents($absolute, $new);
                    $changed[] = $relative;
                }
            }
        }
        $file = "{$projectPath}/" . self::FILE;
        if ($step->packageReachesMajor(self::PACKAGE, 9) && is_file($file)) {
            $code = (string) file_get_contents($file);
            $edits = new SourceEdits();
            foreach (SourceEdits::parse($code) ?? [] as $statement) {
                foreach ($statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\Array_ ? self::REQUIRED : [] as $path => $options) {
                    $section = self::section($statement->expr, explode('.', $path));
                    if ($section === null || $section->items === []) {
                        continue;
                    }
                    $missing = array_filter($options, static fn (string $o) => self::item($section, $o) === null);
                    $first = $section->items[0]->getStartFilePos();
                    $line = substr($code, 0, $first);
                    $indent = preg_match('/\n([ \t]*)$/', $line, $m) ? "\n{$m[1]}" : ' ';
                    foreach ($missing as $option) {
                        $edits->insert($first, "'{$option}' => null,{$indent}");
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($file, $edits->applyTo($code));
                $changed[] = self::FILE;
            }
        }

        return new RuleOutcome(array_values(array_unique($changed)));
    }

    /** @param list<string> $path */
    private static function section(Expr\Array_ $array, array $path): ?Expr\Array_
    {
        foreach ($path as $key) {
            $item = self::item($array, $key);
            if (!$item?->value instanceof Expr\Array_) {
                return null;
            }
            $array = $item->value;
        }

        return $array;
    }

    private static function item(Expr\Array_ $array, string $key): ?\PhpParser\Node\ArrayItem
    {
        foreach ($array->items as $item) {
            if ($item?->key instanceof String_ && $item->key->value === $key) {
                return $item;
            }
        }

        return null;
    }
}
