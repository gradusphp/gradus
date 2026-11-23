<?php

declare(strict_types=1);

namespace LaravelUpgrader\Agent;

/**
 * A coding agent the user already has installed and signed in to.
 *
 * The tool never handles the user's credentials: it runs the agent's own
 * official CLI, which uses whatever login (subscription or API key) the user
 * configured for it. AI usage is billed to the user's own account.
 */
interface AgentAdapter
{
    /** Short id used on the command line: --agent=<id>. */
    public function id(): string;

    public function label(): string;

    /** How the user authenticates this agent, shown when it is missing. */
    public function authHint(): string;

    public function isInstalled(): bool;

    public function version(): ?string;

    /**
     * Run one non-interactive task inside $workingDirectory.
     *
     * @param bool $allowEdits false = read-only (analysis); true = the agent may edit files.
     */
    public function run(string $prompt, string $workingDirectory, bool $allowEdits = false, int $timeoutSeconds = 900): AgentResult;

    /**
     * Lets the agent run this command (the app's tests, the tool's read-only page view), and nothing else in a shell,
     * during edit runs. Each call adds one.
     *
     * @param list<string> $command e.g. ['/usr/bin/php8.3', 'vendor/bin/phpunit']
     * @return bool whether this agent's CLI can be limited to it (otherwise it gets no shell at all)
     */
    public function allowTestCommand(array $command): bool;
}
