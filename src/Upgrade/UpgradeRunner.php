<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade;

use LaravelUpgrader\Audit\PackageCompatibility;
use LaravelUpgrader\Audit\PackageVerdict;
use LaravelUpgrader\Audit\SecureReleaseChecker;
use LaravelUpgrader\Audit\UpgradePlanner;
use LaravelUpgrader\Audit\UpgradeStep;
use LaravelUpgrader\Baseline\Difference;
use LaravelUpgrader\Baseline\TestUser;
use LaravelUpgrader\Baseline\TestUserManager;
use LaravelUpgrader\Data\VersionCatalog;
use LaravelUpgrader\Project\Project;
use LaravelUpgrader\Project\ProjectInspector;
use LaravelUpgrader\Upgrade\Rule\CarbonDiffInRule;
use LaravelUpgrader\Upgrade\Rule\CodeRule;
use LaravelUpgrader\Upgrade\Rule\DuplicateRouteNamesRule;
use LaravelUpgrader\Upgrade\Rule\LaravelExcel4Rule;
use LaravelUpgrader\Upgrade\Rule\PdoMysqlConstantsRule;
use LaravelUpgrader\Upgrade\Rule\PhpUnitAttributesRule;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Applies the audit's plan on a new git branch, one commit per concern:
 *   Laravel step: rules that read the old version → composer constraints + update → code rules → verify
 *   PHP step:     lock resolved for the lowest PHP of the step, valid on the new one → code rules → verify
 * Verification after every step: the app's tests (by name, including tests that stopped running) and the
 * behavioral baseline. The run stops at the first regression and leaves the branch for review.
 */
final class UpgradeRunner
{
    /** @var list<string> */
    private array $notes = [];
    /** @var list<string> */
    private array $commits = [];
    /** @var list<string> */
    private array $toReview = [];
    /** @var list<string> pages whose body changed by itself before any upgrade step */
    private array $unstable = [];

    private readonly Shell $shell;
    private readonly array $skeleton;

    public function __construct(
        private readonly VersionCatalog $catalog,
        private readonly PackageCompatibility $compatibility,
        private readonly ?SecureReleaseChecker $secureReleases,
        private readonly SymfonyStyle $io,
        ?string $skeletonFile = null,
    ) {
        $this->shell = new Shell();
        $data = json_decode((string) file_get_contents($skeletonFile ?? dirname(__DIR__, 2) . '/data/skeleton.json'), true);
        unset($data['_comment']);
        $this->skeleton = $data;
    }

    public function run(UpgradeOptions $options): int
    {
        try {
            return $this->execute($options);
        } catch (UpgradeFailed $e) {
            if (TestUser::load(rtrim((string) (realpath($options->path) ?: $options->path), '/')) !== null) {
                $this->notes[] = 'The test user ' . TestUser::EMAIL . ' is kept so the upgrade can be verified again; remove it with: laravel-upgrader test-user:remove';
            }
            // What was done and found so far matters most when the run stops.
            if ($this->commits !== []) {
                $this->io->section('Commits made');
                $this->io->listing($this->commits);
            }
            if ($this->notes !== []) {
                $this->io->note(array_values(array_unique($this->notes)));
            }
            throw $e;
        }
    }

    private function execute(UpgradeOptions $options): int
    {
        $path = rtrim((string) (realpath($options->path) ?: $options->path), '/');
        $inspector = new ProjectInspector();
        $project = $inspector->inspect($path);
        $planner = new UpgradePlanner($this->catalog);

        $currentPhp = $options->currentPhp ?? $planner->assumedPhp($project->phpConstraint)
            ?? throw new UpgradeFailed("Cannot infer the current PHP from '{$project->phpConstraint}'; pass --php.");
        $target = $options->targetLaravel ?? $this->catalog->latestLaravelMajor();
        if ($options->targetPhp !== null) {
            $planner->validateTargetPhp($target, $options->targetPhp, new \DateTimeImmutable('today'));
        }
        $insecure = [];
        if ($this->secureReleases !== null && $target > $project->laravelMajor + 1) {
            $insecure = $this->secureReleases->majorsWithoutSecureRelease(range($project->laravelMajor + 1, $target - 1));
        }
        $steps = $planner->plan($project->laravelMajor, $currentPhp, $target, $insecure, $options->allowInsecureIntermediate, $options->targetPhp);

        $this->io->title('Laravel Upgrader — upgrade');
        $this->io->definitionList(
            ['Project' => $path],
            ['From' => "Laravel {$project->laravelInstalled} on PHP {$currentPhp}"],
            ['To' => "Laravel {$target} on PHP " . array_reduce($steps, static fn (string $php, UpgradeStep $s) => $s->kind === UpgradeStep::PHP ? $s->to : $php, $currentPhp)],
        );
        $this->io->listing(array_map(static fn (UpgradeStep $s) => $s->label(), $steps));
        if ($steps === []) {
            $this->io->success('Nothing to upgrade.');

            return 0;
        }
        if ($options->dryRun) {
            $this->io->note('Dry run: nothing was changed. Run without --dry-run to apply the plan on a new branch.');

            return 0;
        }

        // Preflight: everything that can stop the run is checked before the first change.
        $git = new GitWorkspace($path, $this->shell);
        $git->assertReady();
        if (!$project->hasLockFile) {
            throw new UpgradeFailed('composer.lock is missing: run `composer install` on the current version first, so the starting point is reproducible.');
        }
        $binaries = new PhpBinaries($this->shell, $options->phpBinaries);
        $phpBinary = $binaries->for($currentPhp);
        foreach ($steps as $step) {
            if ($step->kind === UpgradeStep::PHP) {
                $binaries->for($step->to);
            }
        }
        $composer = new Composer($path, $this->shell, $options->composer);
        $tests = new TestSuite($path, $this->shell);
        $runTests = !$options->skipTests && $tests->exists();
        if ($runTests && ($reason = $tests->unsafeReason($options->testDbIsDisposable)) !== null) {
            throw new UpgradeFailed($reason);
        }
        $verifier = new BaselineVerifier($path, $options->baselineDir ?? "{$path}/.laravel-upgrader/baseline", $options->loginPassword);

        $branch = $options->branch ?? 'laravel-upgrader/laravel-' . $target;
        if ($git->branchExists($branch)) {
            throw new UpgradeFailed("Branch {$branch} already exists: delete it or pass --branch.");
        }
        $startBranch = $git->currentBranch();
        $git->createBranch($branch);
        $this->io->writeln("Working on branch <info>{$branch}</info> (from {$startBranch}). Nothing is pushed.");

        if (!$git->isTracked('composer.lock')) {
            $this->commit($git, 'Track composer.lock (the upgrade needs a reproducible starting point)', ['composer.lock']);
        }

        $before = null;
        if ($runTests) {
            $this->io->section("Tests on the current version (PHP {$currentPhp})");
            $before = $tests->run($phpBinary);
            $this->io->writeln(sprintf('%d tests, %d failing before any change (not blamed on the upgrade).', $before->count(), count($before->failed)));
        } else {
            $this->notes[] = $options->skipTests ? 'Tests skipped (--skip-tests).' : 'No PHPUnit suite found: only the baseline verifies the upgrade.';
        }
        if ($verifier->available()) {
            $this->io->section('Baseline on the current version');
            // Nothing changed yet, so any difference is noise (a clock, a random value). Ask twice: only what differs
            // both times means the baseline is out of date; one-off differences are remembered as unstable pages.
            $first = self::significant($verifier->verify($phpBinary));
            $persistent = $first === [] ? [] : array_intersect_key(self::significant($verifier->verify($phpBinary)), $first);
            if ($persistent !== []) {
                throw new UpgradeFailed("Before any change, these pages already differ from the baseline (twice in a row):\n- "
                    . implode("\n- ", array_slice(array_map(static fn (Difference $d) => "{$d->subject}: {$d->message}" . ($d->diff !== [] ? ' e.g. ' . trim((string) current(array_filter($d->diff, static fn (string $l) => $l !== '' && ($l[0] === '-' || $l[0] === '+')))) : ''), $persistent), 0, 10))
                    . "\nRe-record the baseline with baseline:record (or exclude pages that change on their own), so that differences after each step mean something.");
            }
            $this->unstable = array_keys($first);
            if ($this->unstable !== []) {
                $this->notes[] = 'Pages that changed on their own before any upgrade (time-dependent content?), not blamed on the upgrade: ' . implode(', ', $this->unstable) . '.';
            }
            $this->io->writeln('The app behaves as recorded.');
        } else {
            $this->notes[] = 'No baseline: run baseline:record before upgrading to verify pages, not only tests.';
        }

        $php = $currentPhp;
        foreach ($steps as $step) {
            $this->io->section($step->label());
            if ($step->kind === UpgradeStep::LARAVEL) {
                $this->laravelStep($step, $path, $inspector, $composer, $git, $binaries->for($php), $php, $options->allowInsecureIntermediate && $step->insecureTarget);
                $bin = $binaries->for($php);
            } else {
                $this->phpStep($step, $path, $inspector, $composer, $git, $binaries->for($step->from), $binaries->for($step->to), $target);
                $php = $step->to;
                $bin = $binaries->for($php);
            }
            $this->verify($step, $runTests ? $tests : null, $before, $verifier, $bin);
        }

        $this->summary($branch, $startBranch);

        if ($options->removeTestUser && TestUser::load($path) !== null) {
            $deleted = (new TestUserManager($path, $binaries->for($php)))->remove();
            $this->io->writeln('Test user ' . TestUser::EMAIL . ' removed (' . implode(', ', array_map(static fn ($t, $n) => "{$t}: {$n}", array_keys($deleted), $deleted)) . ').');
        }

        return 0;
    }

    private function laravelStep(UpgradeStep $step, string $path, ProjectInspector $inspector, Composer $composer, GitWorkspace $git, string $bin, string $php, bool $allowInsecure): void
    {
        $next = (int) $step->to;
        $reached = [...$step->via, $next];
        $lockedBefore = self::locked($path);
        $context = new StepContext($step, $reached, $php, $php, $lockedBefore, [], $bin);

        // Rules that must read the app while it still runs on the old version.
        $this->applyRules([new DuplicateRouteNamesRule($this->shell)], $path, $context, $git);

        $project = $inspector->inspect($path);
        [$require, $requireDev] = $this->constraintsFor($project, $next, $php);
        $this->io->writeln('Constraints: ' . implode(', ', array_map(static fn ($n, $c) => "{$n} {$c}", array_keys($require + $requireDev), $require + $requireDev)));
        $composer->require($bin, $require, false);
        $composer->require($bin, $requireDev, true);
        $composer->setPlatformPhp($bin, $php);

        $result = $composer->update($bin, $allowInsecure);
        if ($allowInsecure) {
            $this->toReview[] = "Laravel {$next} was installed with --no-security-blocking (--allow-insecure-intermediate): never deploy this commit.";
        }
        if (!$result->ok()) {
            $this->shell->run(['git', 'checkout', '--', 'composer.json', 'composer.lock'], $path, 60);
            throw new UpgradeFailed("Composer could not resolve Laravel {$next} (composer.json restored):\n" . $result->tail(30)
                . "\n\nThis needs a decision: a package without a compatible release, or two packages that exclude each other.");
        }
        $this->commit($git, "{$step->label()}: dependencies (" . self::describe($require + $requireDev) . ')');

        $context = new StepContext($step, $reached, $php, $php, $lockedBefore, self::locked($path), $bin);
        $this->applyRules([new CarbonDiffInRule(), new PhpUnitAttributesRule(), new LaravelExcel4Rule()], $path, $context, $git);
    }

    private function phpStep(UpgradeStep $step, string $path, ProjectInspector $inspector, Composer $composer, GitWorkspace $git, string $oldBin, string $newBin, int $laravel): void
    {
        $lockedBefore = self::locked($path);
        // The lock must install on both versions: deploy the code first, then switch PHP. Change as little as possible:
        // when the current lock already installs on the new PHP, no package moves at all.
        $composer->setPlatformPhp($newBin, $step->from);
        $hash = $composer->updateLockHash($newBin);
        if (!$hash->ok()) {
            throw new UpgradeFailed("composer update --lock failed:\n" . $hash->tail());
        }
        $only = [];
        for ($attempt = 0; ; $attempt++) {
            $failing = self::platformFailures($composer->checkPlatformReqs($newBin));
            if ($failing === []) {
                break;
            }
            if ($attempt === 0) {
                // First try newer releases of just the blocking packages, within the current constraints.
                $only = array_values(array_filter($failing, static fn (string $p) => str_contains($p, '/')));
            } elseif ($attempt === 1) {
                $bumps = $this->bumpsUnblocking($inspector->inspect($path), $failing, $laravel, $step->to);
                if ($bumps === []) {
                    throw new UpgradeFailed("These packages do not allow PHP {$step->to} and no newer release of the package requiring them fixes it: " . implode(', ', $failing)
                        . ".\nConsider --target-php with an older PHP that is still supported.");
                }
                $this->io->writeln('Not ready for PHP ' . $step->to . ': ' . implode(', ', $failing) . '. Moving ' . self::describe($bumps) . '.');
                foreach (self::splitByDev($inspector->inspect($path), $bumps) as $dev => $constraints) {
                    $composer->require($newBin, $constraints, (bool) $dev);
                }
                $only = [...$only, ...array_keys($bumps)];
            } else {
                throw new UpgradeFailed('Still not installable on PHP ' . $step->to . ': ' . implode(', ', $failing));
            }
            $result = $composer->update($newBin, false, $only);
            if (!$result->ok()) {
                $this->shell->run(['git', 'checkout', '--', 'composer.json', 'composer.lock'], $path, 60);
                throw new UpgradeFailed("Composer could not resolve the dependencies for PHP {$step->from}–{$step->to}:\n" . $result->tail(30));
            }
        }
        $old = self::platformFailures($composer->checkPlatformReqs($oldBin));
        if ($old !== []) {
            throw new UpgradeFailed("The lock no longer installs on PHP {$step->from}: " . implode(', ', $old));
        }
        $this->commit($git, "{$step->label()}: dependencies valid on PHP {$step->from} to {$step->to}");
        $this->notes[] = "composer.json config.platform.php is {$step->from}.0, so the lock installs on PHP {$step->from} to {$step->to}. Raise it once every server runs PHP {$step->to}.";

        $context = new StepContext($step, [], $step->from, $step->to, $lockedBefore, self::locked($path), $newBin);
        $this->applyRules([new PdoMysqlConstantsRule(), new LaravelExcel4Rule(), new PhpUnitAttributesRule()], $path, $context, $git);
    }

    /** @return array{array<string, string>, array<string, string>} constraints for require and require-dev */
    private function constraintsFor(Project $project, int $major, string $php): array
    {
        $composerJson = json_decode((string) file_get_contents("{$project->path}/composer.json"), true);
        $require = ['laravel/framework' => "^{$major}.0"];
        $dev = [];

        // composer.json must not claim support for a PHP the new major refuses.
        $minPhp = $this->catalog->phpSupportedBy($major)[0];
        $lowest = (new UpgradePlanner($this->catalog))->assumedPhp($project->phpConstraint);
        if ($lowest === null || version_compare($lowest, $minPhp, '<')) {
            $require['php'] = "^{$minPhp}";
        }

        foreach ($this->compatibility->check($project->upgradablePackages(), $major, $php) as $name => $verdict) {
            if (in_array($verdict->status, [PackageVerdict::BLOCKED, PackageVerdict::ABANDONED], true)) {
                throw new UpgradeFailed("{$name}: {$verdict->note} This needs a decision (replace or remove the package) before upgrading.");
            }
            if ($verdict->status === PackageVerdict::UNKNOWN) {
                $this->notes[] = "{$name}: {$verdict->note}";
            }
            if ($verdict->suggestedConstraint !== null) {
                $verdict->dependency->dev ? $dev[$name] = $verdict->suggestedConstraint : $require[$name] = $verdict->suggestedConstraint;
            }
        }
        // The skeleton's tool versions win: they also agree with each other (collision ↔ phpunit).
        foreach ($this->skeleton[(string) $major] ?? [] as $name => $constraint) {
            if (isset($composerJson['require'][$name])) {
                $require[$name] = $constraint;
            } elseif (isset($composerJson['require-dev'][$name])) {
                $dev[$name] = $constraint;
            }
        }
        foreach ([&$require, &$dev] as &$section) {
            foreach ($section as $name => $constraint) {
                $current = $composerJson['require'][$name] ?? $composerJson['require-dev'][$name] ?? null;
                if ($current === $constraint) {
                    unset($section[$name]);
                }
            }
        }

        return [$require, $dev];
    }

    /**
     * For each locked package that refuses the new PHP, the direct requirement pulling it in moves to its newest
     * compatible major (phpspreadsheet 1.x refuses PHP 8.5 → maatwebsite/excel 3 → 4).
     *
     * @param list<string> $failing package names
     * @return array<string, string>
     */
    private function bumpsUnblocking(Project $project, array $failing, int $laravel, string $php): array
    {
        $direct = [];
        foreach ($failing as $package) {
            if (isset($project->dependencies[$package])) {
                $direct[$package] = $project->dependencies[$package];
            }
            foreach ($project->indirectPhpConstraints[$package]['requiredBy'] ?? [] as $owner) {
                if (isset($project->dependencies[$owner])) {
                    $direct[$owner] = $project->dependencies[$owner];
                }
            }
        }
        $bumps = [];
        foreach ($this->compatibility->check($direct, $laravel, $php) as $name => $verdict) {
            $latest = $verdict->latestCompatible;
            if ($latest !== null && (int) $latest > (int) ltrim((string) $verdict->dependency->installed, 'v')) {
                $bumps[$name] = '^' . (int) $latest . '.0';
                $this->toReview[] = "{$name} moved to " . (int) $latest . '.x for PHP ' . $php . ': read its upgrade notes and check what the app uses from it.';
            }
        }

        return $bumps;
    }

    /** @param list<CodeRule> $rules */
    private function applyRules(array $rules, string $path, StepContext $context, GitWorkspace $git): void
    {
        foreach ($rules as $rule) {
            if (!$rule->appliesTo($context)) {
                continue;
            }
            $outcome = $rule->apply($path, $context);
            foreach ($outcome->notes as $note) {
                $this->notes[] = "[{$rule->id()}] {$note}";
            }
            if ($outcome->changedFiles !== []) {
                $this->io->writeln(sprintf('  <info>%s</info>: %d file(s)', $rule->id(), count($outcome->changedFiles)));
                $this->commit($git, $rule->title() . "\n\nRule {$rule->id()}, files:\n- " . implode("\n- ", $outcome->changedFiles));
            }
        }
    }

    /**
     * @param list<Difference> $differences
     * @return array<string, Difference> errors and warnings by subject
     */
    private static function significant(array $differences): array
    {
        $out = [];
        foreach ($differences as $d) {
            if ($d->severity !== Difference::INFO) {
                $out[$d->subject] = $d;
            }
        }

        return $out;
    }

    private function verify(UpgradeStep $step, ?TestSuite $tests, ?TestRun $before, BaselineVerifier $verifier, string $bin): void
    {
        if ($tests !== null && $before !== null) {
            $after = $tests->run($bin);
            $new = $after->newFailuresSince($before);
            $missing = $after->missingSince($before);
            if ($new !== [] || $missing !== []) {
                $lines = array_map(static fn ($n, $m) => "{$n}: {$m}", array_keys($new), $new);
                if ($missing !== []) {
                    $lines[] = count($missing) . ' test(s) no longer run, e.g. ' . implode(', ', array_slice($missing, 0, 3));
                }
                throw new UpgradeFailed("Tests broke after {$step->label()}:\n- " . implode("\n- ", array_slice($lines, 0, 15)));
            }
            $this->io->writeln(sprintf('Tests: %d run, no new failures.', $after->count()));
        }
        if ($verifier->available()) {
            $differences = array_values(array_filter($verifier->verify($bin), fn (Difference $d) => !($d->kind === 'body_changed' && in_array($d->subject, $this->unstable, true))));
            $changes = $this->assertBaselineClean($differences, "after {$step->label()}", $step->label());
            $this->io->writeln($changes === 0 ? 'Baseline: same behavior.' : "Baseline: no breakage, <comment>{$changes} change(s) to review</comment>.");
        }
    }

    /**
     * @param list<Difference> $differences
     * @return int changes to review (warnings); errors stop the run
     */
    private function assertBaselineClean(array $differences, string $when, string $stepLabel): int
    {
        $errors = array_filter($differences, static fn (Difference $d) => $d->severity === Difference::ERROR);
        $warnings = array_filter($differences, static fn (Difference $d) => $d->severity === Difference::WARNING);
        foreach ($warnings as $d) {
            $this->toReview[] = "[{$stepLabel}] {$d->subject}: {$d->message} (baseline:compare --show-info shows the diff)";
        }
        if ($errors !== []) {
            throw new UpgradeFailed("Behavior broke {$when}:\n- " . implode("\n- ", array_map(static fn (Difference $d) => "{$d->subject}: {$d->message}", array_slice($errors, 0, 15))));
        }

        return count($warnings);
    }

    /** @param list<string> $paths */
    private function commit(GitWorkspace $git, string $message, array $paths = []): void
    {
        $sha = $git->commit($message, $paths);
        if ($sha !== null) {
            $this->commits[] = "{$sha} " . strtok($message, "\n");
        }
    }

    private function summary(string $branch, string $startBranch): void
    {
        $this->io->section('Done');
        $this->io->listing($this->commits);
        if ($this->toReview !== []) {
            $this->io->warning("Review before merging:\n- " . implode("\n- ", array_unique($this->toReview)));
        }
        if ($this->notes !== []) {
            $this->io->note(array_values(array_unique($this->notes)));
        }
        $this->io->success("Upgrade applied on branch {$branch}. Review the commits, then merge into {$startBranch}. Deploy the code before switching the server's PHP.");
    }

    /** @return array<string, string> */
    private static function locked(string $path): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $versions = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            $versions[(string) $package['name']] = ltrim((string) $package['version'], 'v');
        }

        return $versions;
    }

    /** @return list<string> package names whose PHP requirement fails (from check-platform-reqs) */
    private static function platformFailures(ShellResult $result): array
    {
        if ($result->ok()) {
            return [];
        }
        preg_match_all('#\b([a-z0-9_.-]+/[a-z0-9_.-]+) requires php\b#i', $result->output . $result->errorOutput, $m);

        return array_values(array_unique($m[1])) ?: ['(see composer check-platform-reqs)'];
    }

    /** @param array<string, string> $constraints @return array<int, array<string, string>> 0 => require, 1 => require-dev */
    private static function splitByDev(Project $project, array $constraints): array
    {
        $split = [];
        foreach ($constraints as $name => $constraint) {
            $split[(int) ($project->dependencies[$name]->dev ?? false)][$name] = $constraint;
        }

        return $split;
    }

    /** @param array<string, string> $constraints */
    private static function describe(array $constraints): string
    {
        return implode(', ', array_map(static fn ($n, $c) => "{$n} {$c}", array_keys($constraints), $constraints));
    }
}
