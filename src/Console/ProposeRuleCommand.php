<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Setup\SelfUpdater;
use Gradus\Setup\WorkingCopies;
use Gradus\Upgrade\RuleProposals;
use Gradus\Upgrade\Shell;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends a rule proposal to Gradus as a GitHub issue, after the owner has read it: the ones the agent wrote during an
 * upgrade (kept in .gradus/rule-proposals/), or a new one. Each is shown with what looks private in it; nothing is
 * sent without a yes. With the GitHub CLI signed in, the issue is created with it; otherwise the browser opens on
 * the issue form, filled in, and the owner submits it there.
 */
#[AsCommand(name: 'propose-rule', description: 'Send Gradus a rule your agent found (a fix every app on those versions would need), after you read it. Nothing is sent without your yes')]
final class ProposeRuleCommand extends Command
{
    /** GitHub's limit for a URL is about 8,000 characters: longer proposals open the form empty, with the file to paste. */
    private const URL_LIMIT = 7500;

    public function __construct(private readonly Shell $shell = new Shell())
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'The working copy (or the project: its copy is found)', '.')
            ->addOption('new', null, InputOption::VALUE_NONE, 'Write a new, empty proposal to fill in: a fix the agent made without proposing it, or one of your own')
            ->addOption('print', null, InputOption::VALUE_NONE, 'Show each proposal and the link to send it in the browser; send nothing')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Send the proposals not sent yet without asking (with the GitHub CLI; refused when one looks private)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $copy = rtrim((string) (realpath((string) $input->getArgument('path')) ?: $input->getArgument('path')), '/');
        $io->title('Gradus — propose a rule');
        if (!WorkingCopies::isCopy($copy)) {
            $io->error("{$copy} is not a working copy made by gradus init: proposals are kept in the copy an upgrade ran on.");

            return self::INVALID;
        }
        $repo = getenv('GRADUS_REPO') ?: SelfUpdater::DEFAULT_REPO;

        if ($input->getOption('new')) {
            $file = RuleProposals::blank($copy, Application::VERSION);
            $io->success("Written {$copy}/{$file}");
            $io->writeln(["Fill it in, then run: gradus propose-rule {$copy}", 'Describe the change in general terms: the versions, the error, the fix. Never your app\'s code or data.']);

            return self::SUCCESS;
        }

        $all = RuleProposals::all($copy);
        $pending = array_values(array_filter($all, static fn (array $p) => $p['sent'] === null));
        if ($pending === []) {
            $io->writeln($all === [] ? 'No rule proposals in this copy.' : 'Every proposal in this copy was already sent:');
            foreach ($all as $p) {
                $io->writeln("  - {$p['title']}: {$p['sent']}");
            }
            $io->writeln(['', "Your agent proposes a rule when it fixes something every app on those versions would need. To write one yourself: gradus propose-rule {$copy} --new"]);

            return self::SUCCESS;
        }
        $io->writeln([
            sprintf('%d proposal(s) not sent yet. Each one goes to github.com/%s as an issue, public: read it first, and remove anything', count($pending), $repo),
            'that belongs to your app or your client (names, paths, URLs, data). Once reviewed, a rule ships to everyone with the next release.',
        ]);

        // Asked only when something may be sent: the GitHub CLI answers over the network.
        $gh = !$input->getOption('print') && ($input->isInteractive() || $input->getOption('yes')) ? $this->ghUser($copy) : null;
        $sent = 0;
        foreach ($pending as $p) {
            $path = "{$copy}/{$p['file']}";
            while (true) {
                $p['text'] = (string) file_get_contents($path);
                $hints = RuleProposals::privateHints($p['text'], $copy);
                $io->section($p['title']);
                $io->writeln(["<comment>{$path}</comment>", '', trim($p['text']), '']);
                if ($hints !== []) {
                    $io->warning("Check before sending, it may be private:\n- " . implode("\n- ", $hints));
                }
                if (str_contains($p['title'], '<one line')) {
                    $io->writeln('<comment>Not filled in yet: edit it first.</comment>');
                }
                if ($input->getOption('print')) {
                    $io->writeln('Send it in the browser: ' . $this->formUrl($repo, $p)['url']);
                    break;
                }
                if (!$input->isInteractive()) {
                    if (!$input->getOption('yes')) {
                        $io->writeln('Not sent (no terminal to ask): run gradus propose-rule in a terminal, or add --yes.');
                        break;
                    }
                    if ($hints !== [] || $gh === null || str_contains($p['title'], '<one line')) {
                        $io->writeln($gh === null ? 'Not sent: --yes needs the GitHub CLI signed in (gh auth login).' : 'Not sent: it may hold private data or is not filled in. Edit it, then send it from a terminal.');
                        break;
                    }
                    $sent += (int) $this->send($io, $copy, $repo, $p, $gh);
                    break;
                }
                $choices = ['send' => $gh !== null ? "Send it (GitHub CLI, as {$gh})" : 'Send it (opens the issue form in your browser, filled in)', 'edit' => 'Edit it first', 'skip' => 'Not now'];
                $answer = $io->choice('What do you want to do?', $choices, 'skip');
                if ($answer === 'edit') {
                    $this->edit($io, $path);
                    continue;
                }
                if ($answer === 'send') {
                    if (str_contains($p['title'], '<one line')) {
                        $io->writeln('<comment>Fill it in first.</comment>');
                        continue;
                    }
                    $sent += (int) $this->send($io, $copy, $repo, $p, $gh);
                }
                break;
            }
        }
        $io->newLine();
        $io->writeln($sent > 0 ? "Thank you: {$sent} proposal(s) sent. You can follow them on GitHub." : 'Nothing was sent.');

        return self::SUCCESS;
    }

    /** The GitHub CLI's signed-in user, or null when it is missing or signed out. */
    private function ghUser(string $cwd): ?string
    {
        $status = $this->shell->run(['gh', 'api', 'user', '--jq', '.login'], $cwd, 30);
        $user = trim($status->output);

        return $status->ok() && $user !== '' ? $user : null;
    }

    /** @param array{file: string, title: string, text: string, sent: ?string} $p */
    private function send(SymfonyStyle $io, string $copy, string $repo, array $p, ?string $gh): bool
    {
        if ($gh !== null) {
            $body = tempnam(sys_get_temp_dir(), 'gradus-rule-');
            file_put_contents($body, self::body($p['text']));
            try {
                $result = $this->shell->run(['gh', 'issue', 'create', '--repo', $repo, '--title', self::title($p['title']), '--body-file', $body], $copy, 120);
            } finally {
                @unlink($body);
            }
            $url = trim((string) strrchr("\n" . trim($result->output), "\n"));
            if ($result->ok() && str_starts_with($url, 'https://')) {
                RuleProposals::markSent($copy, $p['file'], $url);
                $io->writeln("<info>Sent:</info> {$url}");

                return true;
            }
            $io->writeln('<comment>The GitHub CLI could not create the issue (' . trim($result->tail()) . '): opening the form in the browser instead.</comment>');
        }
        $form = $this->formUrl($repo, $p);
        $this->openBrowser($form['url'], $copy);
        $io->writeln(['The issue form, filled in, should be open in your browser: submit it there.', "If it did not open: {$form['url']}"]);
        if (!$form['filled']) {
            $io->writeln("The proposal is too long for a link: paste the text of {$copy}/{$p['file']} in the form.");
        }
        RuleProposals::markSent($copy, $p['file'], 'opened in the browser on ' . date('Y-m-d H:i') . ' (submitted there)');

        return true;
    }

    /**
     * @param array{title: string, text: string} $p
     * @return array{url: string, filled: bool}
     */
    private function formUrl(string $repo, array $p): array
    {
        $base = "https://github.com/{$repo}/issues/new?template=rule-proposal.yml&title=" . rawurlencode(self::title($p['title']));
        $url = $base . '&proposal=' . rawurlencode(self::body($p['text']));

        return strlen($url) <= self::URL_LIMIT ? ['url' => $url, 'filled' => true] : ['url' => $base, 'filled' => false];
    }

    private static function title(string $title): string
    {
        return RuleProposals::HEADING . ': ' . $title;
    }

    /** The proposal without its heading (the issue's title), and how it was sent. */
    private static function body(string $text): string
    {
        $text = trim((string) preg_replace('/^#\s*' . RuleProposals::HEADING . ':?.*(?>\r\n|\n|\r)+/u', '', trim($text), 1));

        return "{$text}\n\n_Sent with `gradus propose-rule`, read before sending by the person who ran the upgrade._\n";
    }

    private function edit(SymfonyStyle $io, string $path): void
    {
        $editor = trim((string) (getenv('VISUAL') ?: getenv('EDITOR') ?: (PHP_OS_FAMILY === 'Windows' ? 'notepad' : 'vi')));
        // An editor can carry its own arguments ("code -w"): split on spaces, never through a shell.
        $command = [...preg_split('/\s+/', $editor) ?: [$editor], $path];
        $process = @proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            $io->writeln("<comment>Could not run the editor ({$editor}): edit {$path} yourself, then answer again.</comment>");
            $io->ask('Press Enter when it is saved', '');
        }
    }

    private function openBrowser(string $url, string $cwd): void
    {
        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['open', $url],
            'Windows' => ['rundll32', 'url.dll,FileProtocolHandler', $url],
            default => ['xdg-open', $url],
        };
        $this->shell->run($command, $cwd, 30);
    }
}
