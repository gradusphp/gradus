<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Console\Application;
use Gradus\Upgrade\RuleProposals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Rules the agent proposes for Gradus: kept in the copy, shown with what looks private, never sent on their own. */
final class RuleProposalsTest extends TestCase
{
    private string $copy;
    private string|false $config;

    protected function setUp(): void
    {
        $this->copy = realpath(sys_get_temp_dir()) . '/gradus-proposals-' . bin2hex(random_bytes(4));
        @mkdir("{$this->copy}/.gradus", 0777, true);
        file_put_contents("{$this->copy}/.gradus/copy.json", '{}');
        file_put_contents("{$this->copy}/composer.json", '{"autoload": {"psr-4": {"App\\\\": "app/", "Acme\\\\Shop\\\\": "src/"}}}');
        $this->config = getenv('XDG_CONFIG_HOME');
        putenv("XDG_CONFIG_HOME={$this->copy}/config");
    }

    protected function tearDown(): void
    {
        putenv($this->config === false ? 'XDG_CONFIG_HOME' : "XDG_CONFIG_HOME={$this->config}");
        exec('rm -rf ' . escapeshellarg($this->copy));
    }

    private function reply(): string
    {
        return <<<MD
            Changed app/Auth/Provider.php.

            ## Rule proposal: Laravel 11 UserProvider needs rehashPasswordIfRequired()
            Versions: Laravel 11+
            Error: Class contains 1 abstract method (Illuminate\\Contracts\\Auth\\UserProvider::rehashPasswordIfRequired)
            Fix: add the method, empty, to classes implementing the contract themselves. Seen in {$this->copy}/app/Auth/Provider.php.
            Same behavior because: no provider rehashed before Laravel 11.

            ## Rule proposal: Carbon 3 diffInDays signed
            Versions: Carbon 3
            Error: negative days
            Fix: wrap in abs()
            Same behavior because: Carbon 2 returned absolute values.

            ## Summary
            Done.
            MD;
    }

    public function testProposalsAreReadFromTheReplyAndKeptOnceWithoutThisMachinesPaths(): void
    {
        $found = RuleProposals::in($this->reply());
        self::assertSame(['Laravel 11 UserProvider needs rehashPasswordIfRequired()', 'Carbon 3 diffInDays signed'], array_column($found, 'title'));
        self::assertStringNotContainsString('Done.', $found[1]['body'], 'a proposal ends at the next heading');
        self::assertSame([], RuleProposals::in("## Decision needed: x\n1. a\n2. b"));

        $files = RuleProposals::save($this->copy, $found, 'Laravel 10 → 11', 'Claude Code', '0.1.0-dev');
        self::assertCount(2, $files);
        $text = (string) file_get_contents("{$this->copy}/{$files[0]}");
        self::assertStringStartsWith('# Rule proposal: Laravel 11 UserProvider', $text);
        self::assertStringContainsString('Seen in <app>/app/Auth/Provider.php', $text);
        self::assertStringNotContainsString($this->copy, $text);
        self::assertStringContainsString('Found during Laravel 10 → 11, by Claude Code', $text);
        self::assertSame([], RuleProposals::save($this->copy, $found, 'Laravel 11 → 12', 'Claude Code', '0.1.0-dev'), 'the same proposal in the next attempt is not kept twice');
    }

    public function testWhatLooksPrivateIsPointedOut(): void
    {
        $hints = RuleProposals::privateHints("See https://laravel.com/docs/11.x and https://github.com/x/y. Mail mario@acme-client.it, not test@example.com.\n"
            . "Server 10.0.12.7 on PHP 8.3.0.1. Acme\\Shop\\Billing breaks; App\\Models\\User too. DB_PASSWORD=hunter2", $this->copy);

        self::assertCount(4, $hints, implode("\n", $hints));
        self::assertStringContainsString('mario@acme-client.it', $hints[0]);
        self::assertStringNotContainsString('example.com', $hints[0]);
        self::assertStringContainsString('10.0.12.7', $hints[1]);
        self::assertStringNotContainsString('8.3.0.1', $hints[1]);
        self::assertStringContainsString('password', $hints[2]);
        self::assertStringContainsString('Acme\\Shop', $hints[3]);
        self::assertSame([], RuleProposals::privateHints('Laravel 11 added rehashPasswordIfRequired() to Illuminate\\Contracts\\Auth\\UserProvider; App\\ classes too. https://laravel.com/docs/11.x/upgrade', $this->copy));
    }

    public function testTheCommandSendsNothingWithoutAYes(): void
    {
        RuleProposals::save($this->copy, RuleProposals::in($this->reply()), 'Laravel 10 → 11', 'Claude Code', '0.1.0-dev');

        $tester = new CommandTester((new Application())->find('propose-rule'));
        self::assertSame(0, $tester->execute(['path' => $this->copy], ['interactive' => false]));
        $out = $tester->getDisplay();
        self::assertStringContainsString('2 proposal(s) not sent yet', $out);
        self::assertStringContainsString('Not sent (no terminal to ask)', $out);
        self::assertStringContainsString('Nothing was sent.', $out);
        self::assertStringContainsString('paths of the app', $out, 'the redacted path is pointed out too');

        $tester->execute(['path' => $this->copy, '--print' => true], ['interactive' => false]);
        self::assertMatchesRegularExpression('#https://github\.com/gradusphp/gradus/issues/new\?template=rule-proposal\.yml&title=Rule%20proposal%3A%20Laravel%2011.*&proposal=Versions%3A#', $tester->getDisplay());
        self::assertFileDoesNotExist("{$this->copy}/.gradus/rule-proposals/sent.json");

        RuleProposals::markSent($this->copy, '.gradus/rule-proposals/01-laravel-11-userprovider-needs-rehashpasswordifrequired.md', 'https://github.com/gradusphp/gradus/issues/1');
        $tester->execute(['path' => $this->copy], ['interactive' => false]);
        self::assertStringContainsString('1 proposal(s) not sent yet', $tester->getDisplay());
    }

    public function testANewProposalIsATemplateToFillIn(): void
    {
        $tester = new CommandTester((new Application())->find('propose-rule'));
        self::assertSame(0, $tester->execute(['path' => $this->copy, '--new' => true], ['interactive' => false]));
        $file = "{$this->copy}/.gradus/rule-proposals/01-new.md";
        self::assertFileExists($file);
        self::assertStringContainsString('Same behavior because:', (string) file_get_contents($file));

        $tester->execute(['path' => $this->copy, '--yes' => true], ['interactive' => false]);
        self::assertStringContainsString('Not filled in yet', $tester->getDisplay());
        self::assertStringContainsString('Nothing was sent.', $tester->getDisplay());
    }

    public function testNotACopyIsRefused(): void
    {
        $tester = new CommandTester((new Application())->find('propose-rule'));
        self::assertSame(2, $tester->execute(['path' => sys_get_temp_dir()], ['interactive' => false]));
    }
}
