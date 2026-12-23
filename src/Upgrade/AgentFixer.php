<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Agent\AgentAdapter;

/**
 * Hands what rules cannot fix to the user's own coding agent, then checks what it did. The agent only edits files:
 * Gradus keeps Composer, git and verification for itself, and puts back anything the agent must not touch.
 * Whether the fix works is never the agent's word: the step is verified again (tests, baseline, code left to migrate).
 */
final class AgentFixer
{
    /** Never changed by the agent: dependencies are Gradus's job, secrets and history are not the agent's. */
    /** Reference files for the agent (the full report, the packages' notes): read on demand, outside the prompt. */
    public const BRIEF_DIR = '.gradus-brief';

    private const FORBIDDEN = ['composer.json', 'composer.lock', '.env', 'vendor/', '.gradus/', '.gradus-brief/', '.git/', 'storage/', 'bootstrap/cache/', 'node_modules/', 'public/vendor/'];
    /** Allowed, but a person must look at them: they can hide a regression instead of fixing it. */
    private const SENSITIVE = ['tests/', 'database/migrations/', 'phpunit.xml', '.github/'];

    private int $attempt = 0;

    public function __construct(
        private readonly AgentAdapter $agent,
        private readonly string $path,
        private readonly Shell $shell,
        private readonly int $timeoutSeconds = 1800,
    ) {
    }

    public function label(): string
    {
        return $this->agent->label();
    }

    /**
     * @param list<string> $context lines describing the step (packages moved, rules applied)
     * @return array{changed: list<string>, restored: list<string>, sensitive: list<string>, summary: string}
     */
    /**
     * @param array<string, string> $files reference files (name => Markdown), written to BRIEF_DIR and listed in the
     *        task: the prompt stays short, and the agent opens only what it needs
     */
    public function fix(string $stepLabel, string $goal, string $problem, array $context, array $files = []): array
    {
        $problem .= $this->writeBrief($files);
        $this->attempt++;
        $dir = "{$this->path}/.gradus/agent";
        @mkdir($dir, 0700, true);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($stepLabel)), '-');
        $task = "{$dir}/{$slug}-{$this->attempt}.md";
        file_put_contents($task, $this->task($stepLabel, $goal, $problem, $context));

        $head = $this->head();
        $before = $this->forbiddenState();
        $fingerprints = $this->fingerprints();
        $result = $this->agent->run(
            (string) file_get_contents($task),
            $this->path,
            allowEdits: true,
            timeoutSeconds: $this->timeoutSeconds,
        );
        file_put_contents(substr($task, 0, -3) . '.log', $result->output . "\n--- stderr ---\n" . $result->errorOutput);

        // The agent must not commit: anything it committed goes back to the working tree, for Gradus to verify.
        if ($this->head() !== $head) {
            $this->shell->run(['git', 'reset', '--soft', $head], $this->path, 60);
            $this->shell->run(['git', 'reset', '--quiet'], $this->path, 60);
        }
        [$changed, $restored] = $this->guard($before, $fingerprints);
        if (!$result->successful && $changed === []) {
            throw new UpgradeFailed("{$this->agent->label()} failed without changing anything:\n" . trim(substr($result->errorOutput ?: $result->output, -1500))
                . "\n\nThis is usually the agent itself (a usage limit reached, a session or login that ended), not the upgrade. The progress made so far is committed: run upgrade --resume once the agent is available again.");
        }

        return [
            'changed' => $changed,
            'restored' => $restored,
            'sensitive' => array_values(array_filter($changed, static fn (string $f) => self::matches($f, self::SENSITIVE))),
            'summary' => trim(mb_substr(trim($result->output), -3000)),
            'usage' => $result->usage,
            'decision' => self::decisionIn($result->output),
            'proposals' => RuleProposals::in($result->output),
            'seconds' => $result->durationSeconds,
        ];
    }

    /**
     * The decision the agent asks the owner for, from the "## Decision needed" section of its reply.
     *
     * @return array{title: string, problem: string, options: list<string>, recommended: int, why: string}|null
     */
    public static function decisionIn(string $reply): ?array
    {
        if (!preg_match('/^#{2,3}\s*Decision needed:?\s*(.*)$/miu', $reply, $h, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $title = trim($h[1][0]);
        $body = substr($reply, $h[0][1] + strlen($h[0][0]));
        $options = [];
        $problem = [];
        $recommended = 1;
        $why = '';
        foreach (preg_split('/(?>\r\n|\n|\r)/u', $body) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^#{1,3}\s/', $line) && $options !== []) {
                break;
            }
            if (preg_match('/^(\d+)[.)]\s+(.+)$/', $line, $o)) {
                $options[(int) $o[1]] = trim($o[2]);
            } elseif (preg_match('/^\**Recommended\**:?\s*\**\s*(\d+)\s*\**\s*(?:—|–|:|-)?\s*(.*)$/iu', $line, $r)) {
                $recommended = (int) $r[1];
                $why = trim($r[2]);
            } elseif ($line !== '' && $options === []) {
                $problem[] = $line;
            }
        }
        if ($options === [] || $title === '') {
            return null;
        }
        ksort($options);

        return ['title' => $title, 'problem' => implode(' ', $problem), 'options' => array_values($options),
            'recommended' => max(1, min(count($options), array_search($recommended, array_keys($options), true) === false ? 1 : array_search($recommended, array_keys($options), true) + 1)), 'why' => $why];
    }

    /** @param array<string, string> $files @return string the task's section listing them */
    private function writeBrief(array $files): string
    {
        $dir = "{$this->path}/" . self::BRIEF_DIR;
        foreach (glob("{$dir}/*") ?: [] as $old) {
            @unlink($old);
        }
        $files = array_filter($files, static fn (string $content) => trim($content) !== '');
        if ($files === []) {
            return '';
        }
        @mkdir($dir, 0700, true);
        \Gradus\Baseline\TestUser::keepOutOfGit($this->path);
        $lines = [];
        foreach ($files as $name => $content) {
            $name = basename($name);
            file_put_contents("{$dir}/{$name}", $content);
            $lines[] = sprintf('- `%s/%s` (%s KB)', self::BRIEF_DIR, $name, number_format(strlen($content) / 1024, 1));
        }

        return "\n\n## Reference files\n\nOpen them only for what the task above does not tell you (each file you open stays in the conversation):\n" . implode("\n", $lines);
    }

    /** @var list<string>|null the test command the agent may run, when its CLI can be limited to it */
    private ?array $testCommand = null;

    /**
     * Lets the agent run the app's tests (and nothing else) to check its own work, when its CLI can be limited to
     * that one command. Its word is still never taken: Gradus verifies every attempt itself.
     *
     * @param list<string> $command
     */
    public function allowTests(array $command): void
    {
        $this->testCommand = $this->agent->allowTestCommand($command) ? $command : null;
    }

    /** @var list<string>|null the step's `php -l`, when the agent may run it (it only checks syntax) */
    private ?array $lintCommand = null;

    /** @param list<string> $command */
    public function allowLint(array $command): void
    {
        $this->lintCommand = $this->agent->allowTestCommand($command) ? $command : null;
    }

    /** @var list<string>|null Gradus's read-only page view, when the agent may run it */
    private ?array $pageCommand = null;

    /**
     * Lets the agent open a page of the copy as the baseline's test user (gradus page): the status now and
     * before the upgrade and the errors the app logged. It never gets the password.
     *
     * @param list<string> $command
     */
    public function allowPages(array $command): void
    {
        $this->pageCommand = $this->agent->allowTestCommand($command) ? $command : null;
    }

    /** What the agent may run, told to it: each command on its own, since any of them may be missing (--skip-tests). */
    private function testsRule(): string
    {
        $rules = '';
        if ($this->testCommand !== null) {
            $command = implode(' ', $this->testCommand);
            // --list-tests loads every test class without running one: a test file that stops the whole suite shows there,
            // while --filter on one test would not see it.
            $rules .= "\n- You may run the app's tests to check your work: `{$command}` (add `--filter <test name>` to run a few; the whole suite is slow). "
                . "To check that the whole suite loads, without running it: `{$command} --list-tests`.";
        }
        if ($this->lintCommand !== null) {
            $rules .= "\n- Check the syntax of every PHP file you changed, written exactly so: `" . implode(' ', $this->lintCommand) . ' path/to/File.php`.';
        }
        if ($this->pageCommand !== null) {
            $rules .= "\n- To see a page the report lists (its error, its status before the upgrade), as the app's test user: `" . implode(' ', $this->pageCommand) . ' /the/page`.';
        }

        return $rules === '' ? '' : "{$rules}\n- Any other command is refused.";
    }

    private function task(string $stepLabel, string $goal, string $problem, array $context): string
    {
        $forbidden = implode(', ', self::FORBIDDEN);

        return <<<MD
            # Upgrade task: {$stepLabel}

            You are working on a disposable copy of a Laravel application that gradus is upgrading.
            Gradus has already updated the dependencies (composer.json and composer.lock) and applied its own rules, each as a git commit.
            What is left needs code changes, and that is your job.

            ## Goal

            {$goal}

            {$problem}

            ## Rules

            - Keep the behavior identical. Gradus compares every page with a recording made before the upgrade, and runs the app's tests: change only what the new versions require, never texts, markup, features or validation.
            - Edit files only. Do not run git, composer, npm, artisan commands that write (migrations, cache, publish), or anything that touches the database, mail or the network.{$this->testsRule()}
            - Never edit or delete: {$forbidden}. Changes there are reverted.
            - Do not read .env files or .gradus/ (credentials and recorded data): everything you need is in this task.
            - Do not weaken, skip or delete tests to make them pass. If a test must change for the new API, keep what it checks.
            - Never add routes, pages or files only to make a recorded URL answer again: a URL served by a package that the new major no longer provides (its own assets, for example) is expected to go; say so in your summary.
            - Fix the cause in the app's code, the smallest change that works, in the style of the surrounding code.
            - If something cannot be fixed without a decision by the owner (a feature that no longer exists, a package to replace, data that would change), do not guess: leave it, and end your reply with this section, exactly in this form (Gradus shows it to the owner and gives you the answer in the next attempt):

              ## Decision needed: <one line: what must be decided>
              <what you found, two to five lines>
              (an option that needs a new package says "require vendor/package": Gradus installs it, you cannot run Composer)
              1. <option> — <what it changes for the app and its users>
              2. <option> — <what it changes>
              Recommended: <number> — <why>

            - If a fix you made is not specific to this app, because any app on the same versions would need it (a method a Laravel contract added, an API a package renamed or removed), also end your reply with this section, once per such fix. Gradus may turn it into a rule for everyone, after the owner reads it. Write it without this app's code, names, paths, URLs or data: a made-up two-line example at most.

              ## Rule proposal: <one line: the change any app on these versions needs>
              Versions: <the Laravel, PHP or package versions where it is needed>
              Error: <what an app without the fix gets, naming the framework's or the package's classes and methods>
              Fix: <the general change, two to five lines>
              Same behavior because: <why the app behaves as before>

            ## Context

            - Project: {$this->path}
            {$this->bullets($context)}

            When you are done, reply with a summary: one line per file you changed, and anything you left unfixed with the reason.

            MD;
    }

    /** @param list<string> $lines */
    private function bullets(array $lines): string
    {
        return implode("\n", array_map(static fn (string $l) => "- {$l}", $lines));
    }

    /** @return array<string, string> dirty file => status code, for every file git reports (untracked included) */
    private function dirty(): array
    {
        $status = $this->shell->run(['git', 'status', '--porcelain', '--untracked-files=all', '-z'], $this->path, 60)->output;
        $files = [];
        $entries = explode("\0", rtrim($status, "\0"));
        for ($i = 0; $i < count($entries); $i++) {
            if ($entries[$i] === '') {
                continue;
            }
            $code = substr($entries[$i], 0, 2);
            $files[substr($entries[$i], 3)] = $code;
            if ($code[0] === 'R' || $code[0] === 'C') {
                $i++; // the original name follows a rename
            }
        }

        return $files;
    }

    /** @return array<string, string> files already dirty => hash, so that only what the agent changes is its own */
    private function fingerprints(): array
    {
        $out = [];
        foreach (array_keys($this->dirty()) as $file) {
            $out[$file] = $this->fingerprint($file);
        }

        return $out;
    }

    private function fingerprint(string $file): string
    {
        $full = "{$this->path}/{$file}";

        return is_file($full) ? (string) md5_file($full) : 'absent';
    }

    /** @return array<string, string|null> forbidden files already dirty before the agent ran => their content (null: absent) */
    private function forbiddenState(): array
    {
        $state = [];
        foreach ($this->dirty() as $file => $code) {
            if (self::matches($file, self::FORBIDDEN) && !self::isRuntime($file)) {
                $full = "{$this->path}/{$file}";
                $state[$file] = is_file($full) && filesize($full) < 5_000_000 ? (string) file_get_contents($full) : null;
            }
        }

        return $state;
    }

    /**
     * Puts back whatever the agent must not change, as it was before the agent ran (the user's own pending
     * changes included).
     *
     * @param array<string, string|null> $before
     * @param array<string, string> $fingerprints dirty files before the agent ran => hash
     * @return array{list<string>, list<string>} files the agent changed (kept), files restored
     */
    private function guard(array $before, array $fingerprints): array
    {
        $changed = [];
        $restored = [];
        $after = $this->dirty();
        foreach ($after as $file => $code) {
            if (!self::matches($file, self::FORBIDDEN)) {
                if (($fingerprints[$file] ?? null) !== $this->fingerprint($file)) {
                    $changed[] = $file;
                }
                continue;
            }
            if (self::isRuntime($file)) {
                continue;
            }
            $full = "{$this->path}/{$file}";
            if (array_key_exists($file, $before)) {
                if ($before[$file] === null || (is_file($full) && file_get_contents($full) === $before[$file])) {
                    continue;
                }
                file_put_contents($full, $before[$file]);
            } elseif ($code === '??') {
                @unlink($full);
            } else {
                $this->shell->run(['git', 'checkout', 'HEAD', '--', $file], $this->path, 60);
            }
            $restored[] = $file;
        }
        foreach ($before as $file => $content) {
            if (!isset($after[$file]) && $content !== null) {
                file_put_contents("{$this->path}/{$file}", $content);
                $restored[] = $file;
            }
        }

        return [$changed, $restored];
    }

    /** Gradus's own files and what the app writes while running are not the agent's changes. */
    private static function isRuntime(string $file): bool
    {
        return str_starts_with($file, '.gradus/') || str_starts_with($file, self::BRIEF_DIR . '/') || str_starts_with($file, 'storage/') || str_starts_with($file, 'bootstrap/cache/');
    }

    /** @param list<string> $prefixes */
    private static function matches(string $file, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($file === rtrim($prefix, '/') || str_starts_with($file, str_ends_with($prefix, '/') ? $prefix : "{$prefix}.") || ($prefix === '.env' && str_starts_with($file, '.env'))) {
                return true;
            }
        }

        return false;
    }

    private function head(): string
    {
        return trim($this->shell->run(['git', 'rev-parse', 'HEAD'], $this->path, 30)->output);
    }
}
