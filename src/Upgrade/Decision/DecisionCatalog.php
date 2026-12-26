<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Decision;

/**
 * Builds the decisions an upgrade can stop on: the known ones (data/decisions.json, matched on Composer's failure)
 * and the generic ones every app can meet (a package with no release for the new major, a dependency that holds
 * another one back, a secure release that needs a newer PHP).
 */
final class DecisionCatalog
{
    /** Ends what the agent is told of a choice that names packages, once they are there. */
    public const INSTALLED = ' (Gradus has installed the package(s) it names).';

    /** @var array<string, array<string, mixed>> */
    private array $known;

    /** @param array<string, array<string, mixed>>|null $known */
    public function __construct(?array $known = null)
    {
        if ($known === null) {
            $known = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/data/decisions.json'), true) ?: [];
            unset($known['_comment']);
        }
        $this->known = $known;
    }

    /**
     * A known decision that Composer's failure points to.
     *
     * @param array<string, string> $direct the app's requirements as they are now (name => constraint)
     * @param array<string, string> $locked installed versions
     * @return array{Decision, list<string>}|null the decision and the packages asking for the new major
     */
    public function known(string $composerOutput, array $direct, array $locked): ?array
    {
        $flat = (string) preg_replace('/\s+/', ' ', $composerOutput);
        foreach ($this->known as $id => $entry) {
            $package = (string) $entry['package'];
            $installed = $locked[$package] ?? null;
            if (($entry['blocked'] ?? false) || !isset($direct[$package]) || $installed === null || (int) ltrim($installed, 'v') >= (int) $entry['below'] || !str_contains($flat, $package)) {
                continue;
            }
            // "laravolt/avatar[6.5.0, 6.5.1] require intervention/image ^4.0", "x/y v1.2 requires intervention/image ^3"
            preg_match_all('/([a-z0-9_.-]+\/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*)? requires? ' . preg_quote($package, '/') . ' ([^ ,]+)/', $flat, $m, PREG_SET_ORDER);
            $needs = null;
            $dependents = [];
            foreach ($m as [, $dependent, $constraint]) {
                if (preg_match('/(\d+)/', $constraint, $major) && (int) $major[1] >= (int) $entry['below'] && isset($direct[$dependent])) {
                    $dependents[] = $dependent;
                    $needs ??= $constraint;
                }
            }
            if ($needs === null) {
                continue;
            }
            $dependents = array_values(array_unique($dependents));

            return [self::fromEntry($id, $entry, $needs, $dependents), $dependents];
        }

        return null;
    }

    /**
     * A known decision before Composer runs: the upgrade is about to move the package across that major on its own
     * (the new constraint is the newest compatible release, nothing forces it).
     */
    public function forBump(string $package, string $installed, string $newConstraint): ?Decision
    {
        foreach ($this->known as $id => $entry) {
            if ($entry['package'] !== $package || (int) ltrim($installed, 'v') >= (int) $entry['below']
                || !preg_match('/(\d+)/', $newConstraint, $m) || (int) $m[1] < (int) $entry['below']) {
                continue;
            }

            return self::fromEntry($id, $entry, $newConstraint, []);
        }

        return null;
    }

    /** A known decision for a package with no release for the new major ("blocked" in data/decisions.json). */
    public function forBlocked(string $package): ?Decision
    {
        foreach ($this->known as $id => $entry) {
            if ($entry['package'] === $package && ($entry['blocked'] ?? false)) {
                return self::fromEntry($id, $entry, '', []);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entry @param list<string> $dependents */
    private static function fromEntry(string $id, array $entry, string $needs, array $dependents): Decision
    {
        $fill = static fn (string $text) => strtr($text, ['{needs}' => $needs, '{dependents}' => $dependents === [] ? 'none so far' : implode(', ', $dependents)]);
        $options = [];
        foreach ($entry['options'] as $o) {
            $options[] = new DecisionOption(
                $o['id'],
                $fill($o['label']),
                array_map($fill, $o['consequences']),
                array_map(static fn (array $action) => array_map($fill, $action), $o['actions']),
            );
        }

        return new Decision($id, $fill($entry['title']), $fill($entry['problem']), $options, $entry['recommended'], $entry['why']);
    }

    /**
     * A package with no release for the new major (or abandoned without a successor).
     *
     * @param list<string> $usages app files that use it
     * @param array{string, string}|null $successor the replacement its authors suggest, and its constraint for the new major
     * @param bool $loadsItself Laravel discovers its provider: no mention in the code does not mean no use
     */
    public function blockedPackage(string $package, string $note, int $laravel, bool $installed, array $usages, ?int $reachable, ?array $successor = null, bool $loadsItself = false, ?string $through = null): Decision
    {
        $used = $usages === [] ? 'Nothing in the app\'s code refers to it' . ($loadsItself ? ', but Laravel loads it by itself: it may still add routes, middleware or macros.' : '.') : 'Used in ' . count($usages) . ' file(s): ' . implode(', ', array_slice($usages, 0, 6)) . (count($usages) > 6 ? ', …' : '') . '.';
        $options = [];
        if ($installed) {
            $options[] = new DecisionOption('fork', $through === null ? "Keep it as a local fork in packages/{$package}, its Laravel constraint widened" : "Keep it and {$through} as local forks in packages/, their Laravel constraints widened", [
                'The app keeps working as today if its code runs on Laravel ' . $laravel . ' (the tests and the baseline check it)',
                'The fork gets no fixes from its authors: the app maintains it from now on',
            ], $through === null ? [['fork', $package]] : [['fork', $package], ['fork', $through]]);
        }
        if ($successor !== null && $usages !== []) {
            [$name, $constraint] = $successor;
            $options[] = new DecisionOption('replace', "Replace it with {$name} {$constraint}, the successor its authors suggest, and rewrite the code that uses it", [
                'The coding agent rewrites the ' . count($usages) . ' file(s) that use it for the new package\'s API (the tests and the baseline verify it)',
                'A maintained package instead of a fork; the bigger change of the options',
            ], [['remove', $package], ['require', $name, $constraint], ['agent', "{$package} was replaced by {$name} {$constraint}: rewrite every use of {$package} in the app for {$name}'s API, keeping the rendered output identical."]]);
        }
        $options[] = new DecisionOption('remove', 'Remove it', $usages === [] ? [$loadsItself ? 'No code to adapt; what it adds by itself goes' : 'Nothing to adapt: the app does not use it'] : [
            'The code that uses it is rewritten without it by the coding agent, or reported failing',
            'What the package did (a feature, a page) may change or go: the baseline shows it',
        ], [['remove', $package]]);
        [$recommended, $why] = $usages === [] && !($loadsItself && $installed)
            ? ['remove', 'the app does not use it, so removing it changes nothing and leaves less code to maintain.']
            : ($installed
                ? ['fork', 'it keeps what users see unchanged, and the tests and baseline verify the fork; replace it later at your pace.']
                : ['remove', 'it is not installed, so there is no code to fork.']);

        return new Decision("package-{$package}", "{$package} has no release for Laravel {$laravel}",
            "{$package}: {$note} {$used}" . ($reachable !== null ? " It still supports Laravel {$reachable}: upgrade --target={$reachable} stops there instead." : ''),
            $options, $recommended, $why);
    }

    /**
     * One of the app's requirements only works with an older major of a package the step moves (laravel-adorable
     * needs intervention/image 2, the step requires 4).
     *
     * @param list<string> $usages
     * @param list<string> $advisories what is known against every release of the other package it accepts
     */
    public function holdsBack(string $package, string $other, string $oldConstraint, string $newConstraint, bool $installed, array $usages, ?string $through = null, array $advisories = [], bool $loadsItself = false): Decision
    {
        $via = $through !== null ? " (through {$through})" : '';
        $options = [];
        if ($installed) {
            $options[] = new DecisionOption('fork', "Keep it as a local fork, ported by the coding agent to {$other} {$newConstraint}", [
                'Its features stay; the agent adapts the fork\'s code, the tests and the baseline verify it',
                'The app maintains the fork from now on',
            ], [['fork', $package, $other, $newConstraint], ['agent', "packages/{$package} is now a local fork that must work with {$other} {$newConstraint}: adapt its code to that version's API, keeping its behavior."]]);
        }
        // Laravel loads it by itself (a provider it registers): not naming it does not mean not using it.
        $unused = $usages === [] && !$loadsItself;
        $options[] = new DecisionOption('remove', 'Remove it', $unused ? ['Nothing to adapt: the app does not use it'] : [
            $usages === [] ? 'Its features go: the app never names it, but Laravel loads it by itself' : 'Its features go: the code using it (' . implode(', ', array_slice($usages, 0, 4)) . ') is rewritten without it, or reported failing',
            'What users see may change (the baseline shows it)',
        ], [['remove', $package]]);
        [$recommended, $why] = $unused || !$installed
            ? ['remove', 'nothing in the app depends on it.']
            : ['fork', 'it keeps the feature users have; a fork ported and verified now can be replaced later.'];

        if ($through !== null) {
            // An indirect dependency: forking the app's package does not change what it pulls in.
            $options = array_values(array_filter($options, static fn (DecisionOption $o) => $o->id !== 'fork'));
            [$recommended, $why] = ['remove', "the conflict comes from {$through}, which {$package} pulls in: only removing or replacing {$package} solves it."];
        }

        if ($advisories !== [] && $installed && $usages !== []) {
            $options[] = new DecisionOption('accept', "Keep it with the {$other} it accepts, telling Composer that these advisories are known (policy.advisories.ignore-id in composer.json)", [
                'The app runs code with a known vulnerability that has gone unfixed for weeks: read the advisories, and check whether your app exposes them',
                'Only these advisories are accepted: a new one blocks Composer again',
            ], [['accept-advisories', $other, implode(' ', $advisories)]]);
        }

        return new Decision("package-{$package}", "{$package} needs {$other} {$oldConstraint}{$via}, the upgrade moves it to {$newConstraint}",
            "{$package}{$via} requires {$other} {$oldConstraint}, and no release of it supports {$other} {$newConstraint}. " . ($advisories !== [] ? "Every {$other} it accepts has known vulnerabilities (" . implode(', ', $advisories) . '; look them up on https://packagist.org/security-advisories/), so Composer refuses to install them. ' : '')
            . ($usages === [] ? 'Nothing in the app\'s code refers to it' . ($loadsItself ? ', but Laravel loads it by itself.' : '.') : 'Used in: ' . implode(', ', array_slice($usages, 0, 6)) . '.'),
            $options, $recommended, $why);
    }

    /**
     * Every release of a package has known vulnerabilities (an abandoned admin panel): Composer installs none of them,
     * and the app already runs one.
     *
     * @param list<string> $ids the advisories
     * @param list<string> $usages
     */
    public function noSecureRelease(string $package, string $installed, array $ids, array $usages, bool $loadsItself = false): Decision
    {
        $used = $usages !== [] || $loadsItself;

        return new Decision("advisories-{$package}", "{$package} has no release without known vulnerabilities",
            "{$package}: every release the app could move to has known vulnerabilities (" . implode(', ', $ids) . '; look them up on https://packagist.org/security-advisories/), so Composer refuses to install it. The app runs ' . $installed . ' today. '
            . ($usages === [] ? 'Nothing in the app\'s code refers to it.' : 'Used in ' . count($usages) . ' file(s): ' . implode(', ', array_slice($usages, 0, 6)) . (count($usages) > 6 ? ', …' : '') . '.'),
            [
                new DecisionOption('accept', 'Keep it, and tell Composer that these advisories are known (policy.advisories.ignore-id in composer.json)', [
                    'The vulnerability the app has today stays: the upgrade neither adds it nor fixes it',
                    'Only these advisories are accepted: a new one blocks Composer again',
                ], [['accept-advisories', $package, implode(' ', $ids)]]),
                new DecisionOption('remove', 'Remove it', $usages === [] ? ['Nothing in the app\'s code to adapt'] : [
                    'The code that uses it is rewritten without it by the coding agent, or reported failing',
                    'What the package did (an admin panel, a page) goes',
                ], [['remove', $package]]),
            ], $used ? 'accept' : 'remove', $used
                ? 'the app already runs it with the same vulnerability, and replacing it is a project of its own. Read the advisories first: if they can be reached in your app, remove it.'
                : 'the app does not use it, so the vulnerability can simply go.');
    }

    /**
     * What Composer refuses is refused for advisories published in the last weeks only: a fixed release is likely on its
     * way, so nothing the app uses is removed for it. The owner waits, or accepts the risk knowing what it is.
     *
     * @param array{advisories: array<string, array{title: string, link: string, reported: string, days: int, affected: string}>, fixedIn: ?string} $recent
     * @param string|null $neededBy the package that asks for it; null when the app does
     * @param string|null $installed the version the app runs today
     */
    public function recentAdvisory(string $package, string $constraint, array $recent, ?string $neededBy, ?string $installed): Decision
    {
        $has = $installed !== null && array_filter($recent['advisories'], static function (array $a) use ($installed): bool {
            try {
                return \Composer\Semver\Semver::satisfies(ltrim($installed, 'v'), $a['affected']);
            } catch (\UnexpectedValueException) {
                return false;
            }
        }) !== [];
        $days = min(array_column($recent['advisories'], 'days'));
        $age = $days === 0 ? 'today' : ($days === 1 ? 'yesterday' : "{$days} days ago");
        $list = implode('; ', array_map(static fn (string $id, array $a) => "{$id}, reported on {$a['reported']}: {$a['title']}" . ($a['link'] !== '' ? " ({$a['link']})" : ''), array_keys($recent['advisories']), $recent['advisories']));
        $ids = implode(' ', array_keys($recent['advisories']));

        return new Decision("advisories-{$package}", "{$package} has a security advisory published {$age}, with no fixed release this step can use yet",
            "{$package} {$constraint}" . ($neededBy !== null ? " (needed by {$neededBy})" : '') . ": Composer refuses every release for {$list}. "
            . ($recent['fixedIn'] !== null ? "{$recent['fixedIn']} fixes it, and " . ($neededBy !== null ? "{$neededBy} does not accept it yet. " : 'does not fit this step. ') : '')
            . ($has ? "The app runs {$installed} today, with the same vulnerability." : 'The app does not have this vulnerability today.')
            . ' After an advisory this recent, a release that fixes it (or that accepts the fixed one) usually follows: no reason to remove a package for it.',
            [
                new DecisionOption('wait', 'Wait for the fixed release', [
                    'The upgrade stops here, with every finished step on its branch; the app in production is not touched',
                    'Run upgrade --resume in some days: once Composer finds a fixed release, it goes on by itself',
                ], [['wait', $package]]),
                new DecisionOption('accept', "Go on now, accepting the risk (policy.advisories.ignore-id in composer.json: {$ids})", [
                    $has ? 'The vulnerability the app has today stays: read the advisory, and check whether your app exposes it' : 'The upgraded app gets a known vulnerability it does not have today: read the advisory, and check whether your app exposes it',
                    'Only what is listed here is accepted: a new advisory blocks Composer again',
                    'To take out of composer.json, with an update of the package, as soon as the fixed release is out',
                ], [['accept-advisories', $package, $ids, 'recent']]),
            ], 'wait', 'the advisory is only ' . ($days <= 1 ? 'hours old' : "{$days} days old") . ', and a fixed release is the clean way out. If you cannot wait, read it and accept it knowingly.');
    }

    /**
     * A plugin whose only secure releases are made for a later major of the package it extends (filament-lockscreen 3 wants
     * Filament 4, the step goes to 3): following it takes everything else along, so it is the owner's choice.
     *
     * @param list<string> $ids the advisories
     * @param list<string> $usages
     * @param Decision|null $recent the choice for advisories just published (recentAdvisory), when they are the only ones
     */
    public function secureNeedsNewerHost(string $package, string $installed, array $ids, string $secure, string $host, string $hostNow, string $hostNeeded, array $usages, ?Decision $recent = null): Decision
    {
        $base = $recent ?? $this->noSecureRelease($package, $installed, $ids, $usages);

        return new Decision($base->id, "{$package}: the secure releases need {$host} {$hostNeeded}, this step moves it to {$hostNow}",
            "{$package}: the releases made for {$host} {$hostNow} have known vulnerabilities (" . implode(', ', $ids) . '; look them up on https://packagist.org/security-advisories/), so Composer refuses to install them. '
            . "{$secure} is secure, and needs {$host} {$hostNeeded}. The app runs {$installed} today. " . ($usages === [] ? 'Nothing in the app\'s code refers to it.' : 'Used in: ' . implode(', ', array_slice($usages, 0, 6)) . '.'),
            [...$base->options, new DecisionOption('follow', "Move {$host} to {$hostNeeded} now", [
                "{$package} becomes secure",
                "Every other package that extends {$host} must have a release for it too, and the app's own code skips a major: more to adapt in one step",
            ], [])],
            $base->recommended, $base->why);
    }

    /**
     * The only secure (or compatible) release of a dependency needs a newer PHP than the one this step runs on.
     *
     * @param array<string, string> $packages name => why it needs the newer PHP
     */
    public function raisePhp(string $stepLabel, string $from, string $to, array $packages, bool $withinTarget): Decision
    {
        $list = implode(', ', array_map(static fn ($n, $c) => "{$n} {$c}", array_keys($packages), $packages));
        $options = [
            new DecisionOption('raise', "Run {$stepLabel} on PHP {$to}", [
                "The servers switch to PHP {$to} with this deploy (instead of {$from})",
                'Nothing else changes: the dependencies stay the secure ones',
            ], [['raise-php', $to]]),
        ];
        foreach (array_keys($packages) as $package) {
            $options[] = new DecisionOption('remove-' . str_replace('/', '-', $package), "Stay on PHP {$from} and remove {$package}", [
                "{$package} goes: the code using it is rewritten without it by the coding agent, or reported failing",
            ], [['remove', $package]]);
        }

        return new Decision("php-{$to}", "{$stepLabel} needs PHP {$to}",
            "On PHP {$from}, no secure release of these installs: {$list}."
            . ($withinTarget ? '' : " PHP {$to} is newer than the upgrade's target PHP."),
            $options, $withinTarget ? 'raise' : $options[1]->id,
            $withinTarget ? "the upgrade reaches PHP {$to} anyway; switching one step earlier keeps every dependency secure." : "PHP {$to} is beyond the target you chose.");
    }

    /**
     * A decision the coding agent found while fixing a step (data the app depends on that nothing installed provides,
     * a feature that is gone): its options, as the agent wrote them. The answer goes back to the agent.
     *
     * @param array{title: string, problem: string, options: list<string>, recommended: int, why: string} $found
     */
    public function fromAgent(array $found, string $agent): Decision
    {
        $options = [];
        foreach ($found['options'] as $i => $text) {
            $n = $i + 1;
            [$label, $effect] = array_map('trim', preg_split('/\s+[—–]\s+/u', $text, 2) + [1 => '']);
            // Packages an option adds are installed by Gradus (the agent cannot run Composer).
            $actions = [];
            if (preg_match_all('/\brequire\s+`?([a-z0-9_.-]+\/[a-z0-9_.-]+)`?/i', $text, $req)) {
                foreach (array_unique($req[1]) as $package) {
                    $actions[] = ['require', strtolower($package), '{latest}'];
                }
            }
            $actions[] = ['agent', "The owner decided \"{$found['title']}\": {$text}. Implement this choice" . ($actions !== [] && count($actions) > 0 ? self::INSTALLED : '.')];
            $options[] = new DecisionOption((string) $n, $label, $effect !== '' ? [$effect] : [], $actions);
        }

        return new Decision('agent-' . substr(sha1(strtolower($found['title'])), 0, 8), $found['title'],
            "{$agent} found this while fixing the step: {$found['problem']}", $options, (string) $found['recommended'],
            $found['why'] !== '' ? $found['why'] : "{$agent}'s recommendation.");
    }
}
