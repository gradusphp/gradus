<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Rule\CodeRule;
use PHPUnit\Framework\TestCase;

/** Every rule written in code is described in data/code-rules.json, which the site's rules page is generated from. */
final class CodeRulesDocumentedTest extends TestCase
{
    public function testEveryCodeRuleHasItsDescriptionAndEveryDescriptionARule(): void
    {
        $ids = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Upgrade/Rule/*.php') ?: [] as $file) {
            $class = 'Gradus\\Upgrade\\Rule\\' . basename($file, '.php');
            if (!class_exists($class) || !is_subclass_of($class, CodeRule::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $ids[] = (new \ReflectionClass($class))->newInstanceWithoutConstructor()->id();
        }
        $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/data/code-rules.json'), true, flags: JSON_THROW_ON_ERROR);
        $described = array_values(array_filter(array_keys($data), static fn (string $k) => !str_starts_with($k, '_')));

        sort($ids);
        sort($described);
        self::assertSame($ids, $described, 'add the rule to data/code-rules.json (or remove the entry of a rule that is gone)');
        foreach ($described as $id) {
            foreach (['when', 'change', 'same'] as $field) {
                self::assertNotSame('', trim((string) ($data[$id][$field] ?? '')), "{$id}: {$field}");
            }
        }
    }
}
