<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * PHPFlasher 2 reads config/flasher.php with other names, and flash_bag as the bare list of session keys: with the file
 * of version 1 every page fails ("foreach() argument must be of type array|object, bool given"). It also serves its
 * script and stylesheet from public/vendor/flasher, never from a CDN: without them no notification shows, silently.
 */
final class FlasherConfigRule implements CodeRule
{
    private const FILE = 'config/flasher.php';
    private const ASSETS = 'public/vendor/flasher';
    private const RENAMED = ['auto_translate' => 'translate', 'auto_render' => 'inject_assets', 'filter_criteria' => 'filter'];

    public function id(): string
    {
        return 'flasher2-config';
    }

    public function title(): string
    {
        return 'PHPFlasher 2: config/flasher.php with its new names, and its script and stylesheet in public/vendor/flasher';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('php-flasher/flasher', 2) || $step->packageReachesMajor('php-flasher/flasher-laravel', 2);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $file = "{$projectPath}/" . self::FILE;
        if (is_file($file)) {
            $code = (string) file_get_contents($file);
            $new = self::convert($code);
            if ($new !== $code && file_put_contents($file, $new) !== false) {
                $changed[] = self::FILE;
            }
        }
        if (preg_match('#^/?public/(?:vendor|\*)?/?\s*$#m', (string) @file_get_contents("{$projectPath}/.gitignore"))) {
            return new RuleOutcome($changed, ['PHPFlasher 2 serves its files from ' . self::ASSETS . ', which this project keeps out of git: run php artisan flasher:install on every deploy, or no notification shows.']);
        }
        // What `php artisan flasher:install` does.
        foreach (glob("{$projectPath}/vendor/php-flasher/*/Resources/public", GLOB_ONLYDIR) ?: [] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $asset) {
                $target = self::ASSETS . substr($asset->getPathname(), strlen($folder));
                if (is_file("{$projectPath}/{$target}") && md5_file("{$projectPath}/{$target}") === md5_file($asset->getPathname())) {
                    continue;
                }
                @mkdir(dirname("{$projectPath}/{$target}"), 0777, true);
                if (copy($asset->getPathname(), "{$projectPath}/{$target}")) {
                    $changed[] = $target;
                }
            }
        }

        return new RuleOutcome($changed, $changed === [] ? [] : ['PHPFlasher 2 serves its script and stylesheet from ' . self::ASSETS . ' (version 1 could take them from a CDN): after each update of the package run php artisan flasher:install and commit them.']);
    }

    public static function convert(string $code): string
    {
        $edits = new SourceEdits();
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
            if (!$node instanceof Stmt\Return_ || !$node->expr instanceof Expr\Array_) {
                continue;
            }
            foreach ($node->expr->items as $item) {
                if (!$item instanceof Node\ArrayItem || !$item->key instanceof Scalar\String_) {
                    continue;
                }
                $key = $item->key->value;
                $local = self::item($item->value, 'local');
                if (isset(self::RENAMED[$key])) {
                    $edits->replace($item->key->getStartFilePos(), $item->key->getEndFilePos() + 1, "'" . self::RENAMED[$key] . "'");
                } elseif ($key === 'root_script') {
                    $edits->replace(SourceEdits::itemStart($code, $item), $item->getEndFilePos() + 1, "// The script, served by the app (php artisan flasher:install).\n    'main_script' => " . ($local !== null ? SourceEdits::text($code, $local) : "'/vendor/flasher/flasher.min.js'"));
                } elseif ($key === 'styles' && (self::item($item->value, 'cdn') ?? $local) !== null) {
                    $edits->replace(SourceEdits::itemStart($code, $item), $item->getEndFilePos() + 1, "// The stylesheets, served by the app.\n    'styles' => [" . ($local !== null ? SourceEdits::text($code, $local) : "'/vendor/flasher/flasher.min.css'") . ']');
                } elseif ($key === 'use_cdn') {
                    $edits->replace(SourceEdits::itemStart($code, $item), SourceEdits::itemEnd($code, $item), '');
                } elseif ($key === 'flash_bag' && ($enabled = self::item($item->value, 'enabled')) !== null) {
                    $mapping = self::item($item->value, 'mapping');
                    $off = $enabled instanceof Expr\ConstFetch && strtolower($enabled->name->toString()) === 'false';
                    $value = $off ? 'false' : ($mapping !== null ? SourceEdits::text($code, $mapping) : 'true');
                    $edits->replace($item->value->getStartFilePos(), $item->value->getEndFilePos() + 1, $value);
                }
            }
        }

        return $edits->applyTo($code);
    }

    private static function item(Expr $value, string $key): ?Expr
    {
        foreach ($value instanceof Expr\Array_ ? $value->items : [] as $item) {
            if ($item instanceof Node\ArrayItem && $item->key instanceof Scalar\String_ && $item->key->value === $key) {
                return $item->value;
            }
        }

        return null;
    }
}
