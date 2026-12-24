<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Decision;

/**
 * One way out of a decision: what Gradus will do, and what it means for the app.
 *
 * Actions, run in order by the upgrade runner:
 * - ['fork', package]: keep the installed package as a local fork in packages/, Laravel constraint widened;
 * - ['remove', package]: remove the package (code that used it is left to the tests and the agent);
 * - ['require', package, constraint]: require the package at that constraint (a new major);
 * - ['raise-php', minor]: run this Laravel step on that PHP (the servers switch with the deploy);
 * - ['accept-advisories', package, ids]: the package stays although all its releases have known vulnerabilities;
 * - ['wait', package]: the upgrade stops until a release without the advisories is out;
 * - ['agent', text]: guidance for the coding agent while it adapts the code.
 */
final class DecisionOption
{
    /**
     * @param list<string> $consequences what changes for the app, its users or its security
     * @param list<list<string>> $actions
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly array $consequences,
        public readonly array $actions,
    ) {
    }

    /** @return array{id: string, label: string, consequences: list<string>, actions: list<list<string>>} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'consequences' => $this->consequences, 'actions' => $this->actions];
    }
}
