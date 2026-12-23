<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * An app on Laravel 11 that defines no 'local' disk uses the framework's, which moved from storage/app to
 * storage/app/private in Laravel 12: the files saved so far would no longer be found (InvoiceShelf asks to be installed
 * again). The disk Laravel 11 gave is written in config/filesystems.php. Up to Laravel 10 the framework gave none.
 */
final class LocalDiskRootRule implements CodeRule
{
    private const DISK = "'local' => [\n            'driver' => 'local',\n            'root' => storage_path('app'), // Laravel 12's own default is app/private\n            'throw' => false,\n        ],";

    public function id(): string
    {
        return 'laravel12-local-disk';
    }

    public function title(): string
    {
        return 'Laravel 12: the default local disk stays in storage/app, where the app\'s files are';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12) && !$step->reachesLaravel(11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $file = "{$projectPath}/config/filesystems.php";
        if (!is_file($file)) {
            if (!is_dir(dirname($file))) {
                return new RuleOutcome();
            }
            file_put_contents($file, "<?php\n\nreturn [\n    'disks' => [\n        " . self::DISK . "\n    ],\n];\n");

            return new RuleOutcome(['config/filesystems.php']);
        }
        $code = (string) file_get_contents($file);
        $note = new RuleOutcome([], ["config/filesystems.php: Gradus could not tell whether the app defines its 'local' disk. If it does not, define it with root storage_path('app'): Laravel 12's default one is in storage/app/private, and the files saved so far would not be found."]);
        if (($stmts = SourceEdits::parse($code)) === null) {
            return $note;
        }
        $config = null;
        foreach ($stmts as $stmt) {
            $config = $stmt instanceof Node\Stmt\Return_ ? $stmt->expr : $config;
        }
        if (!$config instanceof Expr\Array_) {
            return $note;
        }
        $disks = null;
        foreach ($config->items as $item) {
            if ($item === null || $item->unpack) {
                return $note;
            }
            if ($item->key instanceof Node\Scalar\String_ && $item->key->value === 'disks') {
                $disks = $item->value;
            }
        }
        if ($disks !== null && !$disks instanceof Expr\Array_) {
            return $note;
        }
        foreach ($disks->items ?? [] as $disk) {
            if ($disk === null || $disk->unpack || !$disk->key instanceof Node\Scalar\String_) {
                return $note;
            }
            if ($disk->key->value === 'local') {
                return new RuleOutcome();
            }
        }
        $array = $disks ?? $config;
        $start = $array->getStartFilePos() + (str_starts_with(substr($code, $array->getStartFilePos(), 5), 'array') ? (int) strpos(substr($code, $array->getStartFilePos()), '(') : 0) + 1;
        $edits = new SourceEdits();
        $edits->replace($start, $start, $disks !== null
            ? "\n        " . self::DISK
            : "\n    'disks' => [\n        " . self::DISK . "\n    ],");
        file_put_contents($file, $edits->applyTo($code));

        return new RuleOutcome(['config/filesystems.php']);
    }
}
