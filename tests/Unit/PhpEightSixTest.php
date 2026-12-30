<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\Rule\PhpEightSixRule;
use Gradus\Upgrade\Rule\RuleOutcome;
use Gradus\Upgrade\StepContext;
use PHPUnit\Framework\TestCase;

final class PhpEightSixTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gradus-86-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheOldAliasesGetTheNameOfTheirFunction(): void
    {
        $outcome = $this->apply([
            'app/Prices.php' => <<<'PHP'
                <?php
                namespace App;

                class Prices
                {
                    public function read($x, $rows)
                    {
                        if (is_integer($x) || \is_long($x) || IS_DOUBLE($x)) {
                            return doubleval($x); // doubleval() of a number
                        }
                        $x->doubleval();
                        Money::is_long($x);
                        $labels = ['doubleval' => 'is_integer'];

                        return [array_map('doubleval', $rows), array_filter($rows, 'is_integer'), collect($rows)->map('doubleval'), array_map(is_long(...), $rows)];
                    }
                }
                PHP,
            'resources/views/price.blade.php' => "@if (is_integer(\$x))\n{{ doubleval(\$x) }}\n@endif\n@foreach (array_filter(\$a, fn (\$v) => is_long(\$v)) as \$b)\n@endforeach\n<script>if (is_integer(x)) {}</script>\n<p>is_long(</p>",
        ]);

        self::assertSame(['app/Prices.php', 'resources/views/price.blade.php'], $outcome->changedFiles);
        self::assertSame([], $outcome->notes);
        $code = $this->read('app/Prices.php');
        self::assertStringContainsString('if (is_int($x) || \is_int($x) || is_float($x)) {', $code);
        self::assertStringContainsString('return floatval($x); // doubleval() of a number', $code);
        self::assertStringContainsString('$x->doubleval();', $code);
        self::assertStringContainsString('Money::is_long($x);', $code);
        self::assertStringContainsString("['doubleval' => 'is_integer']", $code);
        self::assertStringContainsString("[array_map('floatval', \$rows), array_filter(\$rows, 'is_int'), collect(\$rows)->map('floatval'), array_map(is_int(...), \$rows)]", $code);
        self::assertSame("@if (is_int(\$x))\n{{ floatval(\$x) }}\n@endif\n@foreach (array_filter(\$a, fn (\$v) => is_int(\$v)) as \$b)\n@endforeach\n<script>if (is_integer(x)) {}</script>\n<p>is_long(</p>", $this->read('resources/views/price.blade.php'));
    }

    public function testEveryPlaceOfPhpInATemplateAndNoTextInIt(): void
    {
        $this->apply(['resources/views/a.blade.php' => <<<'BLADE'
            {{ __("Call is_long (x) first") }} {{ \is_long($x) }} @php($y = doubleval($x)) {{ collect($r)->map("doubleval") }}
            {{ $a ?:is_long($x) }} <x-foo title="is_long(1)" :a="is_integer($x)" /> <?php echo is_integer($x); ?> <?= is_double($x) ?>
            @php
                $z = is_long($x);
            @endphp
            @{{ is_long(x) }} {{-- is_long($x) --}} {!! doubleval($x) !!} @include('a', ['b' => is_long($x)])
            BLADE]);

        self::assertSame(<<<'BLADE'
            {{ __("Call is_long (x) first") }} {{ \is_int($x) }} @php($y = floatval($x)) {{ collect($r)->map("floatval") }}
            {{ $a ?:is_int($x) }} <x-foo title="is_long(1)" :a="is_int($x)" /> <?php echo is_int($x); ?> <?= is_float($x) ?>
            @php
                $z = is_int($x);
            @endphp
            @{{ is_long(x) }} {{-- is_long($x) --}} {!! floatval($x) !!} @include('a', ['b' => is_int($x)])
            BLADE, $this->read('resources/views/a.blade.php'));
    }

    public function testSessionHandlersThroughTheAppsInterfacesAndTraits(): void
    {
        $notes = implode("\n", $this->apply([
            'app/A.php' => "<?php\nnamespace App;\ninterface Store extends \\SessionHandlerInterface {}\ntrait Ids { function create_sid() {} function validateId(\$i) {} }\ntrait Other {}\n",
            'app/B.php' => "<?php\nnamespace App;\nclass ViaInterface implements Store {}\n",
            'app/C.php' => "<?php\nnamespace App;\nclass WithOther implements \\SessionHandlerInterface { use Other; }\n",
            'app/D.php' => "<?php\nnamespace App;\nclass WithIds implements \\SessionHandlerInterface { use Ids; }\n",
            'app/E.php' => "<?php\nclass E { function __construct() { yield 1; } }\nusort(\$r, 'strcoll');\nmb_regex_encoding();\n",
        ])->notes);

        self::assertStringContainsString('app/B.php:3, app/C.php:3: a session handler without', $notes);
        self::assertStringNotContainsString('app/D.php', $notes);
        self::assertStringContainsString('app/E.php:2: __construct() is a generator', $notes);
        self::assertStringContainsString('app/E.php:3: strcoll()', $notes);
        self::assertStringContainsString('app/E.php:4: the mb_ereg and mb_regex functions', $notes);
    }

    public function testAFunctionOfTheAppWithThatNameIsNotPhps(): void
    {
        $outcome = $this->apply([
            'app/helpers.php' => "<?php\nnamespace App;\nfunction is_long(\$text) { return strlen(\$text) > 80; }\nfunction clamp(\$a) { return \$a; }\n",
            'app/Text.php' => "<?php\nnamespace App;\nclass Text { function a(\$t) { return is_long(\$t); } }\n",
            'app/Other/Text.php' => "<?php\nnamespace App\\Other;\nuse function App\\is_long;\nclass Text { function a(\$t) { return is_long(\$t); } }\n",
        ]);

        self::assertSame([], $outcome->changedFiles);
        self::assertSame([], $outcome->notes);
    }

    public function testWhatNeedsAPersonIsListed(): void
    {
        $outcome = $this->apply([
            'app/helpers.php' => "<?php\nfunction clamp(\$min, \$x, \$max) { return max(\$min, min(\$x, \$max)); }\nif (! function_exists('grapheme_strrev')) {\n    function grapheme_strrev(\$x) { return \$x; }\n}\n",
            'app/Sessions.php' => "<?php\nclass Sessions implements \\SessionHandlerInterface { function open(\$a, \$b) {} }\n",
            'app/Fine.php' => "<?php\nclass Fine implements SessionHandlerInterface { function create_sid() {} function validateId(\$id) {} function __construct() { \$this->a = function () { return 1; }; return; } }\n",
            'app/Job.php' => "<?php\nclass Job extends Base { function __construct() { return parent::__construct(); }\nfunction run() { try { a(); } finally { return 1; } } }\n",
            'app/Import.php' => "<?php\n\$f = new SplFileObject('a.csv');\n\$row = \$f->fgetcsv();\n\$key = spl_object_hash(\$f);\ndefine('A', 1, true);\nsession_start();\n",
        ]);
        $notes = implode("\n", $outcome->notes);

        self::assertSame([], $outcome->changedFiles);
        self::assertStringContainsString('app/helpers.php:2: clamp() is PHP\'s own function from 8.6, and declaring it again stops the app', $notes);
        self::assertStringContainsString('app/helpers.php:4: grapheme_strrev() is PHP\'s own function from 8.6, so this one is no longer declared', $notes);
        self::assertStringContainsString('app/Sessions.php:2: a session handler without', $notes);
        self::assertStringNotContainsString('app/Fine.php', $notes);
        self::assertStringContainsString('app/Job.php:2: __construct() returns a value', $notes);
        self::assertStringContainsString('app/Job.php:3: a return inside finally', $notes);
        self::assertStringContainsString('app/Import.php:3: the CSV methods', $notes);
        self::assertStringContainsString('app/Import.php:4: spl_object_hash()', $notes);
        self::assertStringContainsString('app/Import.php:5: the third argument of define()', $notes);
        self::assertStringContainsString('app/Import.php:6: PHP\'s own sessions', $notes);
    }

    /** @param array<string, string> $files */
    private function apply(array $files): RuleOutcome
    {
        foreach ($files as $relative => $code) {
            @mkdir(dirname("{$this->dir}/{$relative}"), 0777, true);
            file_put_contents("{$this->dir}/{$relative}", $code);
        }
        file_put_contents("{$this->dir}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/"}}}');
        $rule = new PhpEightSixRule();
        $step = new StepContext(new UpgradeStep(UpgradeStep::PHP, '8.5', '8.6', ''), [], '8.5', '8.6');
        self::assertTrue($rule->appliesTo($step));
        self::assertFalse($rule->appliesTo(new StepContext(new UpgradeStep(UpgradeStep::PHP, '8.4', '8.5', ''), [], '8.4', '8.5')));

        return $rule->apply($this->dir, $step);
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents("{$this->dir}/{$relative}");
    }
}
