<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Rule\CodeRule;
use Gradus\Upgrade\UpgradeGuide;
use PHPUnit\Framework\TestCase;

/** data/upgrade-guides.json: every item of the Laravel guides, who covers it, and the review checks. */
final class UpgradeGuideTest extends TestCase
{
    private const COVERAGE = ['rule', 'rector', 'data', 'dependencies', 'agent', 'review', 'verified', 'not-needed', 'gap'];

    public function testEveryItemSaysWhoCoversItAndRulesExist(): void
    {
        $ids = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Upgrade/Rule/*.php') ?: [] as $file) {
            $class = 'Gradus\\Upgrade\\Rule\\' . basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, CodeRule::class)) {
                $ids[] = (new \ReflectionClass($class))->newInstanceWithoutConstructor()->id();
            }
        }
        $guides = (new UpgradeGuide())->guides();
        self::assertSame(['9', '10', '11', '12', '13'], array_map('strval', array_keys($guides)));
        foreach ($guides as $major => $guide) {
            foreach ($guide['items'] as $item) {
                $where = "Laravel {$major}, {$item['title']}";
                self::assertContains($item['coverage'], self::COVERAGE, $where);
                if ($item['coverage'] === 'rule') {
                    $named = array_filter($ids, static fn (string $id) => str_contains((string) ($item['by'] ?? ''), $id));
                    self::assertNotEmpty($named, "{$where}: 'by' must name a Gradus rule");
                }
                if ($item['coverage'] === 'review') {
                    self::assertNotEmpty($item['check'] ?? [], "{$where}: a review item has a check");
                }
                foreach ($item['check'] ?? [] as $check) {
                    self::assertNotFalse(@preg_match('#' . str_replace('#', '\#', $check['pattern']) . '#', ''), "{$where}: the pattern compiles");
                    self::assertTrue(isset($check['paths']) xor isset($check['files']), "{$where}: paths or files");
                }
            }
        }
    }

    public function testChecksListWhatTheAppMustReviewWithoutBlocking(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-guide-check-' . bin2hex(random_bytes(4));
        @mkdir("{$dir}/database/migrations", 0777, true);
        @mkdir("{$dir}/config", 0777, true);
        file_put_contents("{$dir}/database/migrations/2022_alter.php", "<?php\n\$t->integer('votes')->nullable()->change();\n");
        file_put_contents("{$dir}/config/session.php", "<?php\nreturn ['driver' => 'file'];\n");
        file_put_contents("{$dir}/config/cache.php", "<?php\nreturn ['prefix' => 'app'];\n");
        try {
            $lines = (new UpgradeGuide())->reviewIn($dir, [11, 12, 13]);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $text = implode("\n", $lines);
        self::assertStringContainsString('Laravel 11 (Modifying Columns): database/migrations/2022_alter.php:2 — Laravel 11 keeps only the modifiers', $text);
        self::assertStringContainsString('Laravel 13 (Cache Prefixes and Session Cookie Names): config/session.php — config/session.php sets no cookie name', $text);
        self::assertStringNotContainsString('config/cache.php sets no prefix', $text, 'the app sets one');
        self::assertStringNotContainsString('config/filesystems.php', $text, 'a missing file is not reported as missing a key');
    }
}
