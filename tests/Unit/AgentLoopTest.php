<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Agent\AgentAdapter;
use Gradus\Agent\AgentResult;
use Gradus\Audit\UpgradeStep;
use Gradus\Upgrade\AgentFixer;
use Gradus\Upgrade\AppLog;
use Gradus\Upgrade\Migration;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeState;
use PHPUnit\Framework\TestCase;

final class AgentLoopTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lu-agent-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/app', 0777, true);
        mkdir($this->dir . '/resources/views', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Shell())->run(['rm', '-rf', $this->dir], sys_get_temp_dir());
    }

    public function testMigrationIsActiveOnlyWhenTheStepCrossesItsMajor(): void
    {
        $titles = static fn (array $ms) => array_map(static fn (Migration $m) => $m->title, $ms);

        self::assertSame(['Livewire 2 → 3'], $titles(Migration::active(['livewire/livewire' => '2.12.6'], ['livewire/livewire' => '3.6.4'])));
        self::assertSame([], Migration::active(['livewire/livewire' => '3.0.0'], ['livewire/livewire' => '3.6.4']));
        self::assertSame([], Migration::active([], ['livewire/livewire' => '3.6.4']));
        self::assertSame(['Livewire 2 → 3'], $titles(Migration::installed(['livewire/livewire' => 'v3.6.4'])));
        self::assertSame([], Migration::installed(['livewire/livewire' => '2.12.6']));
    }

    public function testResidueFindsTheRemovedLivewireApi(): void
    {
        file_put_contents("{$this->dir}/app/Form.php", "<?php\nclass Form {\n    function save() {\n        \$this->emit('saved');\n        \$this->dispatch('ok');\n        \$this->dispatchBrowserEvent('toast');\n    }\n}\n");
        file_put_contents("{$this->dir}/resources/views/form.blade.php", "<input wire:model.defer=\"name\">\n<input wire:model.live=\"q\">\n<button wire:click=\"\$emit('x')\">\n<input wire:model.blur=\"a\">\n<el-date-picker :picker-options=\"{ onClick(picker) { picker.\$emit('pick', [a, b]) } }\">\n<script>this.\$emit('change')</script>\n");
        $livewire = Migration::installed(['livewire/livewire' => '3.6.4'])[0];

        $left = $livewire->residueIn($this->dir);

        $where = array_map(static fn (string $l) => strstr($l, ':', true) . ':' . explode(':', $l)[1], $left);
        sort($where);
        self::assertSame(['app/Form.php:4', 'app/Form.php:6', 'resources/views/form.blade.php:3'], $where, '.defer changes nothing in Livewire 3, and its rule drops it');
    }

    public function testStateSurvivesASaveAndLoad(): void
    {
        $state = new UpgradeState('gradus/laravel-13', 'main', '8.1', 13, false, [
            new UpgradeStep(UpgradeStep::PHP, '8.1', '8.2', 'why'),
            new UpgradeStep(UpgradeStep::LARAVEL, '9', '12', 'why', [10, 11]),
        ], 1, UpgradeState::VERIFY, ['names' => ['A::b'], 'failed' => []], ['/x'], ['commits' => ['abc first'], 'toReview' => [], 'notes' => []], ['livewire/livewire' => '2.12.6']);
        $state->save($this->dir);

        $loaded = UpgradeState::load($this->dir);

        self::assertNotNull($loaded);
        self::assertSame('Laravel 9 → 12 (via 10, 11)', $loaded->steps[1]->label());
        self::assertSame(1, $loaded->done);
        self::assertSame(UpgradeState::VERIFY, $loaded->stoppedIn);
        self::assertSame('8.2', $loaded->phpAfterDone());
        self::assertSame(['livewire/livewire' => '2.12.6'], $loaded->stepLockBefore);
        self::assertSame(['abc first'], $loaded->log['commits']);
    }

    public function testLogErrorsAreReadFromTheMarkOnwardWithAppFrames(): void
    {
        mkdir("{$this->dir}/storage/logs", 0777, true);
        $file = "{$this->dir}/storage/logs/laravel.log";
        file_put_contents($file, "[2026-11-21 10:00:00] local.ERROR: old problem {\"exception\":\"x\"}\n");
        $log = new AppLog($this->dir);
        $log->mark();
        file_put_contents($file, "[2026-11-21 10:05:00] local.ERROR: Method App\\Http\\Livewire\\Form::emit does not exist. {\"userId\":1,\"exception\":\"[object] ...\"}\n"
            . "[stacktrace]\n#0 {$this->dir}/vendor/livewire/livewire/src/Component.php(10): x()\n#1 {$this->dir}/app/Http/Livewire/Form.php(42): y()\n"
            . "[2026-11-21 10:05:01] local.INFO: fine\n", FILE_APPEND);

        $errors = $log->errorsSinceMark();

        self::assertSame(["Method App\\Http\\Livewire\\Form::emit does not exist.\n    at app/Http/Livewire/Form.php(42):"], $errors);
    }

    public function testErrorsTheAppAlreadyLoggedBeforeComeLast(): void
    {
        mkdir("{$this->dir}/storage/logs", 0777, true);
        $file = "{$this->dir}/storage/logs/laravel.log";
        $entry = static fn (string $message, int $user) => "[2026-11-21 10:00:00] local.ERROR: {$message} {\"userId\":{$user},\"exception\":\"x\"}\n";
        file_put_contents($file, $entry('always failed', 1));
        $log = new AppLog($this->dir);
        $log->mark();
        file_put_contents($file, $entry('always failed', 2) . $entry('broke now', 2), FILE_APPEND);

        self::assertSame(['broke now', 'always failed'], $log->errorsSinceMark());
        self::assertSame(['broke now'], $log->errorsSinceMark(1));
    }

    public function testAgentChangesAreKeptButForbiddenFilesAndCommitsAreUndone(): void
    {
        $shell = new Shell();
        file_put_contents("{$this->dir}/composer.json", "{}\n");
        file_put_contents("{$this->dir}/app/A.php", "<?php // old\n");
        file_put_contents("{$this->dir}/notes.txt", "user's own untracked file\n");
        foreach ([['init', '-q'], ['add', 'composer.json', 'app/A.php'], ['-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-qm', 'init']] as $args) {
            $shell->mustRun(['git', ...$args], $this->dir);
        }
        // The user's own pending change to composer.json must survive too.
        file_put_contents("{$this->dir}/composer.json", "{\"user\": true}\n");

        $agent = new class ($this->dir) implements AgentAdapter {
            public string $prompt = '';

            public function __construct(private readonly string $dir)
            {
            }

            public function id(): string { return 'fake'; }
            public function label(): string { return 'Fake agent'; }
            public function authHint(): string { return ''; }
            public function isInstalled(): bool { return true; }
            public function version(): ?string { return '1'; }
            public function allowTestCommand(array $command): bool { return false; }

            public function run(string $prompt, string $workingDirectory, bool $allowEdits = false, int $timeoutSeconds = 900): AgentResult
            {
                $this->prompt = $prompt;
                file_put_contents("{$this->dir}/app/A.php", "<?php // fixed\n");
                file_put_contents("{$this->dir}/app/B.php", "<?php // new\n");
                file_put_contents("{$this->dir}/composer.json", "{\"agent\": true}\n");
                file_put_contents("{$this->dir}/.env", "SECRET=1\n");
                (new Shell())->mustRun(['git', '-c', 'user.name=a', '-c', 'user.email=a@a', 'commit', '-qam', 'agent commit'], $this->dir);

                return new AgentResult('fake', true, "app/A.php: fixed\napp/B.php: added", '', 1.0);
            }
        };
        $head = trim($shell->run(['git', 'rev-parse', 'HEAD'], $this->dir)->output);

        $result = (new AgentFixer($agent, $this->dir, $shell))->fix('Laravel 9 → 12', 'Fix it.', '## What broke', ['Laravel upgrade guide']);

        self::assertSame($head, trim($shell->run(['git', 'rev-parse', 'HEAD'], $this->dir)->output), 'the agent\'s commit is undone');
        self::assertEqualsCanonicalizing(['app/A.php', 'app/B.php'], $result['changed'], 'the user\'s own untracked file is not the agent\'s');
        self::assertEqualsCanonicalizing(['composer.json', '.env'], $result['restored']);
        self::assertSame("{\"user\": true}\n", file_get_contents("{$this->dir}/composer.json"));
        self::assertFileDoesNotExist("{$this->dir}/.env");
        self::assertSame("<?php // fixed\n", file_get_contents("{$this->dir}/app/A.php"));
        self::assertStringContainsString('## What broke', $agent->prompt);
        self::assertStringContainsString('Keep the behavior identical', $agent->prompt);
    }

    public function testTheAgentIsToldEachCommandItMayRunEvenWithoutTests(): void
    {
        $fixer = new AgentFixer(new \Gradus\Agent\ClaudeCodeAdapter(), $this->dir, new Shell());
        $rule = static fn () => (new \ReflectionMethod(AgentFixer::class, 'testsRule'))->invoke($fixer);
        self::assertSame('', $rule());

        $fixer->allowLint(['/usr/bin/php8.3', '-l']); // --skip-tests: no test command
        self::assertStringContainsString('`/usr/bin/php8.3 -l path/to/File.php`', $rule());
        self::assertStringNotContainsString('phpunit', $rule());
        self::assertStringContainsString('Any other command is refused', $rule());
    }

    public function testFilesTheAgentLeftUnreadableAreFound(): void
    {
        file_put_contents("{$this->dir}/app/A.php", "<?php\nclass A { useB, C; }\n");
        file_put_contents("{$this->dir}/app/B.php", "<?php\nclass B { use C; }\n");
        file_put_contents("{$this->dir}/resources/views/a.blade.php", "@if(\$a) <?php if ?> @endif");

        self::assertSame(['app/A.php'], array_keys(\Gradus\Upgrade\UpgradeRunner::notPhp($this->dir, ['app/A.php', 'app/B.php', 'app/gone.php', 'resources/views/a.blade.php'])));
    }

    public function testASignInThatFailsFurtherOnIsProgress(): void
    {
        $moved = static fn (array $m) => (new \ReflectionMethod(\Gradus\Upgrade\UpgradeRunner::class, 'signInMoved'))->invoke(null, $m);

        self::assertTrue($moved(['page:/login' => ['Signing in no longer works: A', 'Signing in no longer works: B']]));
        self::assertFalse($moved(['page:/users' => ['HTTP 500: A', 'HTTP 500: B']]));
    }

    public function testMethodsNamedLikeLivewiresOwnFunctionsAreFound(): void
    {
        file_put_contents("{$this->dir}/resources/views/f.blade.php", "<b wire:click=\"upload\">\n<b wire:change.debounce=\"upload(1)\">\n<b wire:click=\"uploadFile\">\n<b wire:model=\"upload\">\n<b wire:target=\"upload\">\n<b wire:click=\"set-x\">\n<b wire:click=\"\$set('a', 1)\">\n");
        $left = Migration::installed(['livewire/livewire' => '3.6.4'])[0]->residueIn($this->dir);

        self::assertSame(['1', '2'], array_map(static fn (string $l) => explode(':', $l)[1], $left));
    }

    public function testClaudeMayRunTheTestsAndNoOtherCommand(): void
    {
        $claude = new \Gradus\Agent\ClaudeCodeAdapter();
        $closed = $claude->argumentsFor('task', true);
        self::assertContains('Bash', $closed, 'no shell unless the tests are allowed');
        self::assertNotContains('--allowedTools', $closed);

        self::assertTrue($claude->allowTestCommand(['/usr/bin/php8.3', 'vendor/bin/phpunit']));
        $args = $claude->argumentsFor('task', true);
        self::assertContains('Bash(/usr/bin/php8.3 vendor/bin/phpunit:*)', $args);
        self::assertNotContains('Bash', $args, 'a deny on Bash would override the allow');
        self::assertContains('Read(./.env*)', $args);
        self::assertContains('Bash', $claude->argumentsFor('task', false), 'read-only runs never get a shell');

        $claude->allowTestCommand(['/usr/bin/php', '/opt/lu/bin/gradus', 'page', '--php=/usr/bin/php8.3']);
        $args = $claude->argumentsFor('task', true);
        self::assertContains('Bash(/usr/bin/php /opt/lu/bin/gradus page --php=/usr/bin/php8.3:*)', $args, 'the page view, beside the tests');
        self::assertContains('Bash(/usr/bin/php8.3 vendor/bin/phpunit:*)', $args);
    }

    public function testClaudeRunsLeanAndReportsItsTokens(): void
    {
        $claude = new \Gradus\Agent\ClaudeCodeAdapter();
        $args = $claude->argumentsFor('task', true);
        foreach (['--strict-mcp-config', '--disable-slash-commands', 'json'] as $flag) {
            self::assertContains($flag, $args);
        }
        self::assertSame('project,local', $args[array_search('--setting-sources', $args, true) + 1], 'the user\'s plugins and hooks stay out');

        [$text, $usage] = $claude->parseOutputFor('{"type":"result","result":"Fixed it.","num_turns":7,"usage":{"input_tokens":10,"cache_read_input_tokens":90000,"cache_creation_input_tokens":5000,"output_tokens":1200}}');
        self::assertSame('Fixed it.', $text);
        self::assertSame(['output' => 1200, 'context' => 95010, 'turns' => 7], $usage);
        self::assertSame(['plain text', null], $claude->parseOutputFor('plain text'));
    }
}
