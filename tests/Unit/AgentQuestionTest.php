<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Agent\AgentAdapter;
use Gradus\Agent\AgentRegistry;
use Gradus\Agent\AgentResult;
use Gradus\Console\AgentQuestion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class AgentQuestionTest extends TestCase
{
    private BufferedOutput $output;

    private function answering(string $answer): SymfonyStyle
    {
        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $answer . "\n");
        rewind($stream);
        $input->setStream($stream);
        $input->setInteractive(true);

        return new SymfonyStyle($input, $this->output = new BufferedOutput());
    }

    private static function agent(string $id, bool $installed): AgentAdapter
    {
        return new class($id, $installed) implements AgentAdapter {
            public function __construct(private string $id, private bool $installed)
            {
            }

            public function id(): string { return $this->id; }
            public function label(): string { return ucfirst($this->id); }
            public function authHint(): string { return ''; }
            public function isInstalled(): bool { return $this->installed; }
            public function version(): ?string { return null; }
            public function allowTestCommand(array $command): bool { return false; }
            public function run(string $prompt, string $workingDirectory, bool $allowEdits = false, int $timeoutSeconds = 900): AgentResult
            {
                throw new \LogicException('not run here');
            }
        };
    }

    public function testEnterIsEnoughToGoOnWithTheInstalledAgent(): void
    {
        $one = new AgentRegistry([self::agent('claude', true), self::agent('codex', false)]);

        self::assertSame('claude', AgentQuestion::afterStop($this->answering(''), null, $one)?->id());
        self::assertStringContainsString('your own plan', $this->output->fetch());
        self::assertNull(AgentQuestion::afterStop($this->answering('n'), null, $one));
    }

    public function testWithoutATerminalNobodyIsAsked(): void
    {
        $code = 'require $argv[1]; $i = new Symfony\Component\Console\Input\ArgvInput([]); echo json_encode([$i->isInteractive(), Gradus\Console\AgentQuestion::canAsk($i)]);';
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code, dirname(__DIR__, 2) . '/vendor/autoload.php']);
        $process->mustRun();

        self::assertSame('[true,false]', $process->getOutput(), 'Symfony alone would take the default answer, yes');
    }

    public function testWithSeveralAgentsOneIsChosen(): void
    {
        $two = new AgentRegistry([self::agent('claude', true), self::agent('codex', true)]);

        self::assertSame('codex', AgentQuestion::beforeUpgrade($this->answering('codex'), $two)?->id());
        self::assertNull(AgentQuestion::beforeUpgrade($this->answering('no'), $two));
    }

    public function testNothingIsAskedWithoutAnAgent(): void
    {
        self::assertNull(AgentQuestion::afterStop($this->answering(''), null, new AgentRegistry([self::agent('claude', false)])));
        self::assertSame('', $this->output->fetch());
    }

    public function testMoreAttemptsAreNotStartedByEnterAlone(): void
    {
        $agent = self::agent('claude', true);

        self::assertNull(AgentQuestion::afterStop($this->answering(''), $agent));
        self::assertSame($agent, AgentQuestion::afterStop($this->answering('y'), $agent));
    }
}
