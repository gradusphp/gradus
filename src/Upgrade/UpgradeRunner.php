<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Gradus\Audit\PackageCompatibility;
use Gradus\Audit\PackageVerdict;
use Gradus\Audit\SecureReleaseChecker;
use Gradus\Audit\UpgradePlanner;
use Gradus\Audit\UpgradeStep;
use Gradus\Baseline\Baseline;
use Gradus\Baseline\Difference;
use Gradus\Baseline\LoginFailed;
use Gradus\Baseline\TestUser;
use Gradus\Baseline\TestUserManager;
use Gradus\Data\VersionCatalog;
use Gradus\Project\LocalModules;
use Gradus\Project\Dependency;
use Gradus\Project\Project;
use Gradus\Project\PackageUsages;
use Gradus\Project\ProjectInspector;
use Gradus\Upgrade\Decision\Decision;
use Gradus\Upgrade\Decision\DecisionCatalog;
use Gradus\Upgrade\Decision\DecisionOption;
use Gradus\Upgrade\Decision\NeedsDecision;
use Gradus\Upgrade\Rule\DoctrineSchemaRule;
use Gradus\Upgrade\Rule\EagerLimitRule;
use Gradus\Upgrade\Rule\EmptyRouteParameterRule;
use Gradus\Upgrade\Rule\FirstPartyMigrationsRule;
use Gradus\Upgrade\Rule\ActivitylogFiveRule;
use Gradus\Upgrade\Rule\ArrayFirstLastRule;
use Gradus\Upgrade\Rule\AuthenticationRedirectRule;
use Gradus\Upgrade\Rule\BackupConfigRule;
use Gradus\Upgrade\Rule\BladeVueEventsRule;
use Gradus\Upgrade\Rule\CurrentPasswordValidationRule;
use Gradus\Upgrade\Rule\JetstreamComponentsRule;
use Gradus\Upgrade\Rule\JetstreamViewsRule;
use Gradus\Upgrade\Rule\FilamentAppCodeRule;
use Gradus\Upgrade\Rule\FilamentAssetsRule;
use Gradus\Upgrade\Rule\FilamentDefaultActionsRule;
use Gradus\Upgrade\Rule\FilamentPanelRule;
use Gradus\Upgrade\Rule\LivewireAlpineRule;
use Gradus\Upgrade\Rule\LivewireConfigRule;
use Gradus\Upgrade\Rule\LivewireEventsRule;
use Gradus\Upgrade\Rule\LivewireMethodNamesRule;
use Gradus\Upgrade\Rule\LivewireModelRule;
use Gradus\Upgrade\Rule\BackpackSixRule;
use Gradus\Upgrade\Rule\FlasherConfigRule;
use Gradus\Upgrade\Rule\LarapexChartsRule;
use Gradus\Upgrade\Rule\LivewireIdRule;
use Gradus\Upgrade\Rule\LivewirePropertiesRule;
use Gradus\Upgrade\Rule\LivewireRootRule;
use Gradus\Upgrade\Rule\LivewireSortableRule;
use Gradus\Upgrade\Rule\LocalDiskRootRule;
use Gradus\Upgrade\Rule\LogoutOtherDevicesRule;
use Gradus\Upgrade\Rule\LoopLineBreaksRule;
use Gradus\Upgrade\Rule\ModelBootObserversRule;
use Gradus\Upgrade\Rule\MonologRecordRule;
use Gradus\Upgrade\Rule\OrderedUuidsRule;
use Gradus\Upgrade\Rule\PaginationViewNamesRule;
use Gradus\Upgrade\Rule\PostgresSearchPathRule;
use Gradus\Upgrade\Rule\PublicPathBindingRule;
use Gradus\Upgrade\Rule\UlidAndRedirectHomeRule;
use Gradus\Upgrade\Rule\UnsignedFloatColumnsRule;
use Gradus\Upgrade\Rule\CarbonDiffInRule;
use Gradus\Upgrade\Rule\CashierColumnsRule;
use Gradus\Upgrade\Rule\CarbonFormatLocalizedRule;
use Gradus\Upgrade\Rule\CarbonNumericStringsRule;
use Gradus\Upgrade\Rule\CarbonWeekRule;
use Gradus\Upgrade\Rule\CodeRule;
use Gradus\Upgrade\Rule\ConfigConstantsRule;
use Gradus\Upgrade\Rule\ContractMethodsRule;
use Gradus\Upgrade\Rule\DispatchNowRule;
use Gradus\Upgrade\Rule\DuplicateRouteNamesRule;
use Gradus\Upgrade\Rule\LaravelExcel4Rule;
use Gradus\Upgrade\Rule\GuestRedirectRule;
use Gradus\Upgrade\Rule\InterventionImageBindingRule;
use Gradus\Upgrade\Rule\InterventionImageCacheRule;
use Gradus\Upgrade\Rule\LaravelNineBuiltinMiddlewareRule;
use Gradus\Upgrade\Rule\PackageMigrationsRule;
use Gradus\Upgrade\Rule\PackageNamespaceRule;
use Gradus\Upgrade\Rule\PassportMiddlewareResponsesRule;
use Gradus\Upgrade\Rule\PassportMigrationsRule;
use Gradus\Upgrade\Rule\PassportGuardRule;
use Gradus\Upgrade\Rule\PassportKeyPermissionsRule;
use Gradus\Upgrade\Rule\PassportRoutesRule;
use Gradus\Upgrade\Rule\PassportThirteenRule;
use Gradus\Upgrade\Rule\PasswordRehashRule;
use Gradus\Upgrade\Rule\RawExpressionQueriesRule;
use Gradus\Upgrade\Rule\RemovedProvidersRule;
use Gradus\Upgrade\Rule\ServedDisksRule;
use Gradus\Upgrade\Rule\PdoMysqlConstantsRule;
use Gradus\Upgrade\Rule\PhpEightSixRule;
use Gradus\Upgrade\Rule\PhpUnitAttributesRule;
use Gradus\Upgrade\Rule\SourceEdits;
use Gradus\Upgrade\Rule\TranslationKeysRule;
use Gradus\Upgrade\Rule\VendorMethodParametersRule;
use Gradus\Upgrade\Rule\FlysystemThreeRule;
use Gradus\Upgrade\Rule\TranslationLoadPathsRule;
use Gradus\Upgrade\Rule\DomCrawlerBooleanAttributesRule;
use Gradus\Upgrade\Rule\FormsInTableRowsRule;
use Gradus\Upgrade\Rule\RouteFragmentRule;
use Gradus\Upgrade\Rule\VendorMethodVisibilityRule;
use Gradus\Upgrade\Rule\VendorPropertyTypesRule;
use Gradus\Upgrade\Rule\VendorReturnTypesRule;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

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
    private int $ruleProposals = 0;
    /** @var list<string> */
    private array $toReview = [];
    /** @var array<string, true> "major package" of the abandoned packages whose stand-in was tried */
    private array $standInsTried = [];
    /** @var list<string> pages whose body changed by itself before any upgrade step */
    private array $unstable = [];

    private readonly Shell $shell;
    private readonly array $skeleton;

    // The run's working set, set up by execute().
    private string $path = '';
    private UpgradeOptions $options;
    /** @var list<string> local forks made in this step, removed again when the step's dependencies are rolled back */
    private array $forks = [];
    /** @var array<string, string> the owner's answers: decision id => option id (--decide, the prompt, a previous run) */
    private array $answers = [];
    /** @var list<string> what the owner chose, for the commits and the report */
    private array $decided = [];
    /** @var list<string> guidance for the coding agent that comes with the owner's choices */
    private array $agentHints = [];
    /** PHP the current Laravel step runs on by the owner's choice (a secure dependency needs it), null otherwise. */
    private ?string $raisedPhp = null;
    /** @var array<string, array<string, mixed>> decisions the agent found that wait for the owner's answer */
    private array $agentDecisions = [];
    /** @var list<string> files the agent changed that no commit has yet: after a stop they are still its work, not a manual fix */
    private array $agentFiles = [];
    /** @var array{attempts?: int, seconds?: int, output?: int, context?: int} what the agent used in this run */
    private array $agentUsage = [];
    /** @var array<int, string> step index => the PHP the owner chose for it (kept in the state, for --resume) */
    private array $raisedSteps = [];
    private DecisionCatalog $decisions;
    /** The packages' own upgrade notes for the majors the current step crossed, for the agent. */
    private string $upgradeNotes = '';
    /** @var list<string> files the last agent attempt changed (taken back when it made no progress) */
    private array $lastAttemptFiles = [];
    private ProjectInspector $inspector;
    private GitWorkspace $git;
    private PhpBinaries $binaries;
    private Composer $composer;
    private ?TestSuite $tests = null;
    private ?TestRun $before = null;
    private BaselineVerifier $verifier;
    /** @var array<string, string> packages this step keeps at a middle major, for the plugins that stop there => constraint */
    private array $settledHosts = [];
    /** A PHP step merged into the Laravel step that follows (MergePhpStep): the PHP the app ran on before it. */
    private ?string $mergedFromPhp = null;
    private AppLog $log;
    private ?AgentFixer $fixer = null;
    private ?UpgradeState $state = null;
    private int $target = 0;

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
            $path = rtrim((string) (realpath($options->path) ?: $options->path), '/');
            if ($this->state !== null) {
                $this->saveState();
                if (!$e instanceof NeedsDecision && !$e->fixable) { // for what code can fix, UpgradeCommand ends with the commands
                    $this->notes[] = 'Fix what is reported (by hand, committed or not), then continue with: gradus upgrade --resume';
                }
            }
            if (($testUser = TestUser::load($path)) !== null) {
                $this->notes[] = "The test user {$testUser->email}" . ' is kept so the upgrade can be verified again; remove it with: gradus test-user:remove';
            }
            if (($this->agentUsage['attempts'] ?? 0) > 0) {
                $this->notes[] = $this->agentUsageNote();
            }
            // What was done and found so far matters most when the run stops.
            if ($this->commits !== []) {
                $this->io->section('Commits made');
                $this->io->listing($this->commits);
            }
            $this->dropSettledNotes();
            if ($this->notes !== []) {
                $this->io->note(array_values(array_unique($this->notes)));
            }
            throw $e;
        }
    }

    private function execute(UpgradeOptions $options): int
    {
        $path = rtrim((string) (realpath($options->path) ?: $options->path), '/');
        $this->path = $path;
        $this->options = $options;
        $this->decisions = new DecisionCatalog();
        $this->inspector = new ProjectInspector();
        $project = $this->inspector->inspect($path);
        $planner = new UpgradePlanner($this->catalog);
        $previous = UpgradeState::load($path);

        if ($options->resume) {
            if ($previous === null) {
                throw new UpgradeFailed('Nothing to resume: no stopped upgrade in ' . UpgradeState::file($path) . '.');
            }
            $steps = $previous->steps;
            $currentPhp = $previous->currentPhp;
            $target = $previous->target;
        } else {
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
        }
        $this->target = $target;

        $this->io->title('Gradus — upgrade' . ($options->resume ? ' (resumed)' : ''));
        $this->io->definitionList(
            ['Project' => $path],
            ['From' => $options->resume ? "Laravel " . ($previous->startedFromLaravel() ?? $project->laravelInstalled) . " on PHP {$currentPhp} (now Laravel {$project->laravelInstalled})" : "Laravel {$project->laravelInstalled} on PHP {$currentPhp}"],
            ['To' => "Laravel {$target} on PHP " . array_reduce($steps, static fn (string $php, UpgradeStep $s) => $s->kind === UpgradeStep::PHP ? $s->to : $php, $currentPhp)],
            ['Agent' => $options->agent?->label() ?? 'none (stops at what rules cannot fix)'],
        );
        $this->io->listing(array_map(static fn (UpgradeStep $s, int $i) => ($options->resume && $i < $previous->done ? '✔ ' : '') . $s->label(), $steps, array_keys($steps)));
        if ($steps === []) {
            $this->io->success('Nothing to upgrade.');

            return 0;
        }
        if ($options->dryRun) {
            $this->io->note('Dry run: nothing was changed. Run without --dry-run to apply the plan on a new branch.');

            return 0;
        }

        // Preflight: everything that can stop the run is checked before the first change.
        $this->git = new GitWorkspace($path, $this->shell);
        if ($options->resume) {
            if ($this->git->currentBranch() !== $previous->branch) {
                throw new UpgradeFailed("The stopped upgrade is on branch {$previous->branch}: check it out to resume (now on " . $this->git->currentBranch() . ').');
            }
            if ($previous->stoppedIn !== UpgradeState::VERIFY) {
                // The step starts again from its dependencies: only committed changes count.
                $this->git->assertReady();
            }
        } else {
            $this->git->assertReady();
            if ($previous !== null) {
                $this->io->writeln('<comment>A stopped upgrade exists for this project; starting over (use --resume to continue it instead).</comment>');
            }
        }
        if (!$project->hasLockFile) {
            throw new UpgradeFailed('composer.lock is missing: run `composer install` on the current version first, so the starting point is reproducible.');
        }
        $this->binaries = new PhpBinaries($this->shell, $options->phpBinaries);
        $phpBinary = $this->binaries->for($currentPhp);
        foreach ($steps as $step) {
            if ($step->kind === UpgradeStep::PHP) {
                $this->binaries->for($step->to);
            }
        }
        $this->composer = new Composer($path, $this->shell, $options->composer);
        $tests = new TestSuite($path, $this->shell);
        $runTests = !$options->skipTests && $tests->exists();
        if ($runTests && ($reason = $tests->unsafeReason($options->testDbIsDisposable)) !== null) {
            throw new UpgradeFailed($reason);
        }
        $this->tests = $runTests ? $tests : null;
        $this->verifier = new BaselineVerifier($path, $options->baselineDir ?? "{$path}/.gradus/baseline", $options->loginPassword);
        if (!$options->dryRun && ($email = $this->verifier->ensureTestUser($this->binaries->for($options->resume ? $previous->phpAfterDone() : $currentPhp))) !== null) {
            $this->io->writeln("Test user {$email} created again, so the baseline can sign in (it is removed when the upgrade completes).");
        }
        $this->log = new AppLog($path);
        $this->fixer = $options->agent !== null ? new AgentFixer($options->agent, $path, $this->shell, $options->agentTimeout) : null;

        if ($options->resume) {
            $this->state = $previous;
            ['commits' => $this->commits, 'toReview' => $this->toReview, 'notes' => $this->notes, 'answers' => $this->answers, 'decided' => $this->decided, 'hints' => $this->agentHints, 'raised' => $this->raisedSteps, 'usage' => $this->agentUsage, 'agentDecisions' => $this->agentDecisions, 'agentFiles' => $this->agentFiles]
                = $previous->log + ['commits' => [], 'toReview' => [], 'notes' => [], 'answers' => [], 'decided' => [], 'hints' => [], 'raised' => [], 'usage' => [], 'agentDecisions' => [], 'agentFiles' => []];
            $this->mergedFromPhp = $previous->log['mergedFrom'] ?? null;
            $this->notes = array_values(array_filter($this->notes, static fn (string $n) => !str_contains($n, 'upgrade --resume')));
            $this->before = $previous->testsBefore !== null ? new TestRun($previous->testsBefore['names'], $previous->testsBefore['failed']) : null;
            if ($this->tests !== null && $this->before === null) {
                $this->tests = null;
            }
            $this->unstable = $previous->unstable;
            $this->io->writeln("Resuming on branch <info>{$previous->branch}</info> at " . $steps[$previous->done]->label() . ($previous->stoppedIn === UpgradeState::VERIFY ? ' (verification)' : '') . '.');

            return $this->runSteps($previous->stoppedIn === UpgradeState::VERIFY);
        }

        $branch = $options->branch ?? 'gradus/laravel-' . $target;
        if ($this->git->branchExists($branch)) {
            throw new UpgradeFailed("Branch {$branch} already exists: delete it or pass --branch.");
        }
        // Classes that do not load today (dead code, a package that was never installed) are not the upgrade's.
        $classesBefore = ClassLoading::failures($path, $phpBinary);

        // The current version first, before the branch exists: if the starting point is not sound, nothing is left behind.
        if ($runTests) {
            $this->io->section("Tests on the current version (PHP {$currentPhp})");
            $this->before = $tests->run($phpBinary);
            $this->io->writeln(sprintf('%d tests, %d failing before any change (not blamed on the upgrade).', $this->before->count(), count($this->before->failed)));
            if (($little = self::testsVerifyLittle($this->before->count(), $this->before->failed)) !== null) {
                $this->io->warning($little);
                $this->notes[] = $little;
            }
        } else {
            $this->notes[] = $options->skipTests ? 'Tests skipped (--skip-tests).' : 'No PHPUnit suite found: only the baseline verifies the upgrade.';
        }
        if ($this->verifier->available()) {
            $this->io->section('Baseline on the current version');
            // Recorded again now, on the code about to change: what moved since it was recorded (the date, the data)
            // is not the upgrade's, and comparing with it would only make noise.
            $fresh = false;
            if (!$options->recordedBaseline) {
                $pages = $this->verifier->refresh($phpBinary);
                $fresh = true;
                $this->io->writeln("Baseline recorded again on the current version ({$pages} pages; the earlier recording is kept beside it).");
            }
            // Nothing changed yet, so any difference is noise (a clock, a random value). Ask twice: only what differs
            // both times means the baseline is out of date; one-off differences are remembered as unstable pages.
            $first = self::significant($this->inScope($this->verifier->verify($phpBinary)));
            $second = $first === [] ? [] : self::significant($this->inScope($this->verifier->verify($phpBinary)));
            $persistent = array_intersect_key($second, $first);
            // A list in another order says nothing about the baseline's age: such a page is unstable, not stale.
            $persistent = array_filter($persistent, static fn (Difference $d) => $d->kind !== 'body_reordered');
            // A page whose two new answers differ from each other changes on every request (a random reference code,
            // a render time): it says nothing about the baseline's age. Only identical differences mean it is stale.
            foreach ($persistent as $subject => $d) {
                if ($d->kind === 'body_changed' && $first[$subject]->kind === 'body_changed' && ($d->diff !== $first[$subject]->diff || $d->newBodyHash !== $first[$subject]->newBodyHash)) {
                    unset($persistent[$subject]);
                }
            }
            // A baseline recorded a minute ago cannot be out of date: what still differs changes on its own.
            if ($fresh) {
                $persistent = [];
            }
            if ($persistent !== []) {
                // The whole diff of each page, where the person deciding (re-record, exclude, or fix) can read it.
                @mkdir("{$path}/.gradus", 0700, true);
                @file_put_contents("{$path}/.gradus/preflight-differences.md", "# Pages that differ from the baseline before any change\n\n" . implode("\n\n", array_map(
                    static fn (Difference $d) => "## {$d->subject}\n\n{$d->message}\n\n```diff\n" . implode("\n", array_slice($d->diff, 0, 200)) . "\n```", $persistent)));
                throw new UpgradeFailed("Before any change, these pages already differ from the baseline (twice in a row):\n- "
                    . implode("\n- ", array_slice(array_map(static fn (Difference $d) => "{$d->subject}: {$d->message}" . ($d->diff !== [] ? ' e.g. ' . trim((string) current(array_filter($d->diff, static fn (string $l) => $l !== '' && ($l[0] === '-' || $l[0] === '+')))) : ''), $persistent), 0, 10))
                    . "\nThe full differences are in .gradus/preflight-differences.md. Re-record the baseline with baseline:record (or exclude pages that change on their own), so that differences after each step mean something.");
            }
            $this->unstable = array_keys($first);
            if ($this->unstable !== []) {
                $this->notes[] = 'Pages that change on their own (a clock, a random code), so their content is not compared: ' . implode(', ', $this->unstable) . '. Their status code and redirects still are.';
                $this->io->writeln(count($this->unstable) . ' page(s) change on every request: their content is not compared, their status still is.');
            }
            $this->io->writeln('The app behaves as recorded.');
        } else {
            $this->notes[] = 'No baseline: run baseline:record before upgrading to verify pages, not only tests.';
        }


        $startBranch = $this->git->currentBranch();
        $this->git->createBranch($branch);
        $this->io->writeln("Working on branch <info>{$branch}</info> (from {$startBranch}). Nothing is pushed.");
        $this->state = new UpgradeState($branch, $startBranch, $currentPhp, $target, $options->allowInsecureIntermediate, $steps,
            testsBefore: $this->before !== null ? ['names' => $this->before->names, 'failed' => $this->before->failed] : null, unstable: $this->unstable, classesBefore: $classesBefore);
        $this->state->save($path);

        if (!$this->git->isTracked('composer.lock')) {
            $this->commit('Track composer.lock (the upgrade needs a reproducible starting point)', ['composer.lock']);
        }

        return $this->runSteps(false);
    }

    /** Applies and verifies the steps from the state's position; $verifyFirst: the current step is applied, only its verification is left. */
    private function runSteps(bool $verifyFirst): int
    {
        $state = $this->state;
        $php = $state->phpAfterDone();
        // Only the step the run stopped in is already applied; the ones after it are prepared as usual
        // ($state->done moves on while the loop runs, so it cannot tell which step that was).
        $resumedAt = $state->done;
        for ($i = $state->done; $i < count($state->steps); $i++) {
            $step = $state->steps[$i];
            // A step the owner chose to run on a newer PHP runs (and is verified) there, also after --resume.
            if (isset($this->raisedSteps[$i])) {
                // The lock's floor rises; the PHP running the step never goes down (it may already be newer).
                $this->raisedPhp = $this->raisedSteps[$i];
                $php = version_compare($this->raisedSteps[$i], $php, '>') ? $this->raisedSteps[$i] : $php;
            }
            $this->io->section($step->label());
            \Gradus\Console\Activity::context(sprintf('Step %d/%d', $i + 1, count($state->steps)));
            $applied = $verifyFirst && $i === $resumedAt;
            if ($applied && $step->kind === UpgradeStep::LARAVEL) {
                // A newer tool may know rules the stopped run did not: they apply before the step is verified again.
                $resumedContext = new StepContext($step, [...$step->via, (int) $step->to], $php, $php, $state->stepLockBefore, self::locked($this->path), $this->binaries->for($php));
                $this->applyRules(self::laravelRules(), $resumedContext);
                $this->reviewGuide($resumedContext);
            }
            if (!$applied) {
                $state->stoppedIn = UpgradeState::PREPARE;
                $state->stepLockBefore = self::locked($this->path);
                $this->saveState();
                $this->allowLockedPlugins($this->binaries->for($php));
                if ($step->kind === UpgradeStep::LARAVEL) {
                    try {
                        $this->laravelStep($step, $this->binaries->for($php), $php, $this->options->allowInsecureIntermediate && $step->insecureTarget);
                        $this->raisedPhp = null;
                        $this->mergedFromPhp = null;
                    } catch (RaiseStepPhp $raise) {
                        $this->raiseStepPhp($i, $raise->php);
                        $php = version_compare($raise->php, $php, '>') ? $raise->php : $php;
                        $i--;
                        continue;
                    }
                } else {
                    try {
                        $this->phpStep($step, $this->binaries->for($step->from), $this->binaries->for($step->to));
                    } catch (MergePhpStep $merge) {
                        $next = $state->steps[$i + 1] ?? null;
                        if ($next === null || $next->kind !== UpgradeStep::LARAVEL) {
                            throw new UpgradeFailed($merge->getMessage());
                        }
                        $this->io->writeln("{$step->label()} on its own would need releases Composer blocks for known vulnerabilities: it goes together with {$next->label()}.");
                        $this->toReview[] = "{$step->label()} and {$next->label()} are one step (no secure set of dependencies runs the current major on PHP {$step->to}): deploy them together, switching the servers to PHP {$step->to} with that deploy.";
                        $this->mergedFromPhp = $step->from;
                        $php = $step->to;
                        $state->done = $i + 1;
                        $state->stoppedIn = null;
                        $this->saveState();
                        continue;
                    } catch (SplitPhpStep $split) {
                        $this->io->writeln("No lock installs on both PHP {$step->from} and {$step->to}: going through PHP {$split->via} first.");
                        $this->toReview[] = "No dependencies install on both PHP {$step->from} and {$step->to}: the branch goes through PHP {$split->via}. On servers that cannot switch PHP and code at the same moment, deploy the commit for PHP {$split->via} first, switch to it, then deploy the rest.";
                        array_splice($state->steps, $i, 1, [
                            new UpgradeStep(UpgradeStep::PHP, $step->from, $split->via, $step->reason),
                            new UpgradeStep(UpgradeStep::PHP, $split->via, $step->to, $step->reason),
                        ]);
                        $this->binaries->for($split->via);
                        $i--;
                        continue;
                    }
                }
            }
            if ($step->kind === UpgradeStep::PHP) {
                $php = $step->to;
            }
            $state->stoppedIn = UpgradeState::VERIFY;
            $this->saveState();
            $this->verifyAndFix($step, $this->binaries->for($php), $applied);
            $state->done = $i + 1;
            $state->stoppedIn = null;
            $this->saveState();
        }

        $this->summary($state->branch, $state->startBranch);
        \Gradus\Setup\WorkingCopies::recordPhp($this->path, $php);
        UpgradeState::forget($this->path);
        $this->state = null;

        if ($this->options->removeTestUser && ($testUser = TestUser::load($this->path)) !== null) {
            $deleted = (new TestUserManager($this->path, $this->binaries->for($php)))->remove();
            $this->io->writeln("Test user {$testUser->email}" . ' removed (' . implode(', ', array_map(static fn ($t, $n) => "{$t}: {$n}", array_keys($deleted), $deleted)) . ').');
        }

        return 0;
    }

    /**
     * Runs the pending migrations that are new in this upgrade (not in the starting branch's code) on the copy's
     * database, and lists them to run in production with the deploy. Migrations pending before the upgrade are the
     * owner's to run (init and doctor offer it): left alone. Returns the error, or null.
     */
    private function migrateCopy(string $bin): ?string
    {
        $migrations = new \Gradus\Setup\Migrations($this->path, $bin, $this->shell);
        $pending = $migrations->pendingNames();
        if ($pending === []) {
            return null;
        }
        $start = $this->state?->startBranch;
        $known = $start !== null ? explode("\n", $this->shell->run(['git', 'ls-tree', '-r', '--name-only', $start], $this->path, 60)->output) : []; // wherever the app keeps them (OpenDominion: app/database)
        $known = array_map(static fn (string $f) => basename($f, '.php'), array_filter($known));
        $new = array_values(array_diff($pending, $known));
        if ($new === []) {
            return null;
        }
        if (count($new) < count($pending)) {
            // migrate has no "only these": the ones from before the upgrade would run too. Leave them all to the owner.
            $this->notes[] = 'Migrations new in this upgrade were not run on the copy, because migrations from before it are still pending there (run them with gradus doctor): ' . implode(', ', $new) . '.';

            return null;
        }
        $result = $migrations->run();
        if (!$result->ok()) {
            // The database's own words first: the trace that follows them says where, not what.
            $why = preg_match('/SQLSTATE\[[^\n]*/', $result->output . "\n" . $result->errorOutput, $sql) ? mb_strimwidth($sql[0], 0, 400, '…') . "\n" : '';

            return trim($why . $result->tail(20));
        }
        $this->io->writeln('Migrations new in this step, run on the copy\'s database: ' . implode(', ', $new) . '.');
        foreach ($new as $name) {
            $this->toReview[] = "New migration {$name}: run php artisan migrate in production with the deploy (it already ran on the copy's database).";
        }

        return null;
    }

    private function saveState(): void
    {
        $this->state->log = ['commits' => $this->commits, 'toReview' => $this->toReview, 'notes' => $this->notes, 'answers' => $this->answers, 'decided' => $this->decided, 'hints' => $this->agentHints, 'raised' => $this->raisedSteps, 'usage' => $this->agentUsage, 'agentDecisions' => $this->agentDecisions, 'agentFiles' => $this->agentFiles, 'mergedFrom' => $this->mergedFromPhp];
        $this->state->save($this->path);
    }

    /**
     * Verifies the step; what breaks goes to the agent, when there is one, until it is fixed or the attempts run out.
     * Known migrations the step crosses go to the agent first, before anything is verified.
     */
    private function verifyAndFix(UpgradeStep $step, string $bin, bool $resumed): void
    {
        $migrations = Migration::active($this->state->stepLockBefore, self::locked($this->path));
        $context = $this->agentContext($step, $migrations);
        $this->upgradeNotes = UpgradeNotes::between($this->path, $this->state->stepLockBefore, self::locked($this->path));
        if ($this->fixer !== null && $this->tests !== null) {
            $this->fixer->allowTests([$bin, 'vendor/bin/phpunit']);
        }
        $this->fixer?->allowLint([$bin, '-l']);
        if ($this->fixer !== null && $this->verifier->available()) {
            $this->fixer->allowPages([PHP_BINARY, self::toolEntry(), 'page', "--php={$bin}"]);
        }
        // Decisions the agent asked for in the stopped run, answered now: applied before the first attempt.
        foreach ($this->agentDecisions as $id => $data) {
            if (isset($this->options->decisions[$id]) || isset($this->answers[$id])) {
                $this->applyAgentDecision($step, $this->decide(Decision::fromArray($data)));
                unset($this->agentDecisions[$id]);
                $this->saveState();
            }
        }
        $changed = $this->agentFiles = $resumed ? array_values(array_filter($this->agentFiles, fn (string $f) => trim($this->shell->run(['git', 'status', '--porcelain', '--', $f], $this->path, 30)->output) !== '')) : [];
        $attempts = 0;

        if ($resumed && $this->git->hasChanges()) {
            $this->io->writeln('Uncommitted changes found: verifying them as the fix for this step.');
        }
        if ($this->fixer !== null) {
            foreach ($migrations as $migration) {
                $left = $migration->residueIn($this->path);
                if ($resumed && $left === []) {
                    continue; // already migrated before the stop
                }
                $this->io->writeln("<info>{$migration->title}</info>: code migration by {$this->fixer->label()}" . ($left !== [] ? ' (' . count($left) . ' place(s) known to break)' : '') . '…');
                $attempts++;
                $changed = [...$changed, ...$this->askAgent($step, $migration->goal(), $left === [] ? '' : "## Code still using the removed API\n\n" . implode("\n", array_map(static fn ($l) => "- {$l}", $left)), $context)];
            }
        }

        // The agent works one cause at a time. An attempt that leaves fewer problems and no new one is kept (and
        // committed, so a later attempt cannot spoil it); one that does not is taken back. The run stops after
        // --agent-patience attempts in a row without progress, or --agent-attempts in all.
        $best = null;
        $stalled = 0;
        $triedWithoutProgress = [];
        $lastCause = null;
        $testCount = $this->before?->count() ?? 0;
        $lastFailure = null;
        while (true) {
            $this->refreshForks($bin);
            try {
                // After an attempt, a quick look first: when none of the tests that failed passes now, the attempt
                // made no progress, and the whole suite and baseline need not run to know it.
                if ($lastFailure !== null && $best !== null && $this->tests !== null && $this->quickCheckApplies($best)) {
                    $quick = $this->tests->runOnly($bin, array_keys($best->failures));
                    if (array_diff_key($best->failures, $quick->failed) === [] && $quick->count() > 0) {
                        $this->io->writeln('  Quick check: none of the ' . count($best->failures) . ' failing test(s) passes yet.');
                        throw new UpgradeFailed($lastFailure->getMessage(), $lastFailure->details, true, $best);
                    }
                }
                $this->verify($step, $bin, $migrations);
                break;
            } catch (UpgradeFailed $e) {
                $lastFailure = $e;
                $now = $e->breakage;
                if ($best !== null && $now !== null && $this->fixer !== null) {
                    if ($now->isProgressSince($best, $testCount)) {
                        $this->io->writeln(sprintf('  Progress: %d → %d problem(s) left; kept.', $best->size($testCount), $now->size($testCount)));
                        $this->commitProgress($step, $changed, $best->size($testCount), $now->size($testCount));
                        $changed = [];
                        $best = $now;
                        $stalled = 0;
                    } elseif ($now->newSince($best) === [] && $now->size($testCount) === $best->size($testCount) && ($moved = $now->movedSince($best)) !== []) {
                        // Past the first error, onto the next: kept (the next attempt starts from there), but it is
                        // not fewer problems, so it counts toward the patience. Except a suite that stops on a new
                        // error, or a sign-in that does: the one before is fixed, and each such error hides all the rest.
                        $stalled = isset($moved['suite:the whole suite']) || self::signInMoved($moved) ? 0 : $stalled + 1;
                        foreach (array_slice($moved, 0, 3, true) as $key => [$was, $is]) {
                            $this->io->writeln('  ' . substr($key, (int) strpos($key, ':') + 1) . ': now ' . mb_strimwidth(trim((string) strtok($is, "\n")), 0, 150, '…'));
                        }
                        $this->io->writeln(sprintf('  The error moved on for %d problem(s): kept, %d left.', count($moved), $now->size($testCount)));
                        $this->commitProgress($step, $changed, $best->size($testCount), $now->size($testCount));
                        $changed = [];
                        $best = $now;
                    } else {
                        $stalled++;
                        if ($lastCause !== null) {
                            $triedWithoutProgress[$lastCause] = ($triedWithoutProgress[$lastCause] ?? 0) + 1;
                        }
                        $new = $now->newSince($best);
                        foreach (array_slice($new, 0, 3) as $key) {
                            $this->io->writeln("  New: {$key}");
                        }
                        $this->io->writeln(sprintf('  No progress (%d problem(s), %d new): attempt taken back.', $now->size($testCount), count($new)));
                        $this->discard($this->lastAttemptFiles);
                        $changed = array_values(array_diff($changed, $this->lastAttemptFiles));
                        $this->refreshForks($bin);
                        $now = $best;
                    }
                } elseif ($now !== null && $this->fixer !== null) {
                    $best = $now;
                    if ($changed !== []) {
                        // What the migration attempts did so far is the starting point the next attempts build on.
                        $this->commitProgress($step, $changed, null, $now->size($testCount));
                        $changed = [];
                    }
                }
                $outOfBudget = $attempts >= $this->options->agentAttempts || $stalled >= $this->options->agentPatience;
                if (!$e->fixable || $this->fixer === null || $outOfBudget) {
                    if ($changed !== [] && $this->fixer !== null) {
                        $this->notes[] = "Changes by {$this->fixer->label()} are left uncommitted in the working tree (" . count(array_unique($changed)) . ' file(s)): review them, fix the rest, then run upgrade --resume.';
                    }
                    if ($e->fixable && $this->fixer !== null) {
                        $why = $stalled >= $this->options->agentPatience ? "{$stalled} attempt(s) in a row without progress" : "{$attempts} attempt(s), the limit (--agent-attempts)";
                        $left = $now !== null ? "\n\nWhat is left, by cause:\n" . implode("\n", array_map(static fn (array $c) => '- ' . $c['cause'] . ' (' . count($c['items']) . ')', array_slice($now->causes(), 0, 10))) : '';
                        throw new UpgradeFailed("{$e->getMessage()}\n\n{$this->fixer->label()} stopped after {$why}: see .gradus/agent/ for its tasks and answers.{$left}\n\nThe progress it made is committed; run upgrade --resume to continue (--agent-attempts, --agent-patience give it more room).", $e->details, true, $now);
                    }
                    throw $e;
                }
                $attempts++;
                [$focus, $problem, $files] = $this->focusedProblem($e, $now, $triedWithoutProgress);
                $lastCause = $focus;
                $shown = array_slice(explode("\n", $focus ?? $e->getMessage()), 0, 3);
                // A cause is the first line of the error, which can be a bare heading ("Unable to find JSON:"): where
                // it shows up says what it is about.
                foreach ($focus !== null ? ($now?->causes() ?? []) : [] as $cause) {
                    if ($cause['cause'] === $focus && $cause['items'] !== []) {
                        $shown[count($shown) - 1] .= ' (' . (count($cause['items']) > 1 ? count($cause['items']) . ' problems, first: ' : 'in ') . mb_strimwidth((string) $cause['items'][0], 0, 90, '…') . ')';
                        break;
                    }
                }
                foreach ($shown as $line) {
                    $this->io->writeln("  {$line}");
                }
                $this->io->writeln("<comment>{$step->label()} broke something</comment>: asking {$this->fixer->label()} to fix " . ($focus !== null ? 'one cause' : 'it') . " (attempt {$attempts}/{$this->options->agentAttempts})…");
                $files = $this->askAgent($step, 'After this upgrade step the app no longer behaves as before. Find the cause and fix it, so that it behaves exactly as recorded before the upgrade.', $problem, $context, $files);
                $this->lastAttemptFiles = $files;
                $changed = [...$changed, ...$files];
            }
        }

        $changed = array_values(array_unique($changed));
        if ($changed !== []) {
            $agent = $this->fixer?->label() ?? 'in the run before';
            $sha = $this->commit("{$step->label()}: agent fix, verified by Gradus\n\nWritten by your AI agent ({$agent}), verified by Gradus (" . self::verifiedWith($this->tests !== null, $this->verifier->available()) . "). Files:\n- " . implode("\n- ", $changed), $changed);
            $this->toReview[] = "Commit {$sha}: code written by " . ($this->fixer?->label() ?? 'your AI agent') . ' — verified, but read it like any other change.';
            $this->agentFiles = [];
        }
        if ($this->git->hasChanges()) {
            $this->commit("{$step->label()}: manual fix\n\nChanges found in the working tree on upgrade --resume, verified by Gradus.");
        }
    }

    /**
     * The task for the next attempt: the biggest cause not yet tried in vain, its items, the other causes for
     * context, then the full report.
     *
     * @param array<string, int> $triedWithoutProgress
     * @return array{?string, string, array<string, string>} the cause, the short task, and the reference files
     */
    private function focusedProblem(UpgradeFailed $e, ?Breakage $now, array $triedWithoutProgress): array
    {
        $report = ['report.md' => "# What broke\n\n{$e->getMessage()}\n\n{$e->details}"];
        $causes = $now?->causes() ?? [];
        if ($causes === []) {
            return [null, "## What broke\n\n" . mb_strimwidth($e->getMessage(), 0, 4000, '…') . "\n\nThe details (diffs, logged errors, every failing test) are in the reference file report.md.", $report];
        }
        usort($causes, static fn (array $a, array $b) => [($triedWithoutProgress[$a['cause']] ?? 0), -count($a['items'])] <=> [($triedWithoutProgress[$b['cause']] ?? 0), -count($b['items'])]);
        [$focus, $others] = [$causes[0], array_slice($causes, 1)];
        $items = array_slice($focus['items'], 0, 25);

        return [$focus['cause'], "## Fix this cause now (" . count($focus['items']) . " problem(s))\n\n{$focus['cause']}\n\nAffected:\n"
            . implode("\n", array_map(static fn (string $i) => "- {$i}", $items)) . (count($focus['items']) > 25 ? "\n- … (" . (count($focus['items']) - 25) . ' more, in report.md)' : '')
            . "\n\nFind the one cause behind them and fix it." . ($others !== [] ? ' The other problems come later, in separate attempts: change them only if the same fix solves them.' : '')
            . ($others !== [] ? "\n\n## Other problems still open\n\n" . implode("\n", array_map(static fn (array $c) => '- ' . mb_strimwidth($c['cause'], 0, 160, '…') . ' (' . count($c['items']) . ')', array_slice($others, 0, 8))) : '')
            . "\n\nThe full report (page diffs, the errors the app logged, every failing test) is in report.md: look up only what this cause needs.", $report];
    }

    /** The sign-in still fails, on another error: no page behind it could be seen. @param array<string, array{string, string}> $moved */
    private static function signInMoved(array $moved): bool
    {
        return array_filter($moved, static fn (array $m) => str_contains($m[0], 'Signing in no longer works') && str_contains($m[1], 'Signing in no longer works')) !== [];
    }

    /** The command that runs this tool: the .phar, or bin/gradus from a checkout. */
    private static function toolEntry(): string
    {
        $phar = \Phar::running(false);

        return $phar !== '' ? $phar : dirname(__DIR__, 2) . '/bin/gradus';
    }

    /** The quick check covers it all: only test failures, not too many to filter on. */
    private function quickCheckApplies(Breakage $b): bool
    {
        return $b->failures !== [] && count($b->failures) <= 300 && $b->pages === [] && $b->residue === [] && $b->missing === [] && $b->classes === [] && $b->suiteError === null;
    }

    /** @param list<string> $files */
    private function commitProgress(UpgradeStep $step, array $files, ?int $from, int $to): void
    {
        $files = array_values(array_unique(array_filter($files, fn (string $f) => file_exists("{$this->path}/{$f}") || $this->shell->run(['git', 'ls-files', '--error-unmatch', $f], $this->path, 30)->ok())));
        if ($files === [] || $this->fixer === null) {
            return;
        }
        $this->commit("{$step->label()}: agent progress, verified by Gradus (" . ($from !== null ? "{$from} → " : '') . "{$to} problem(s) left)\n\nWritten by your AI agent ({$this->fixer->label()}). Not the end of the step: verified only as fewer problems and none new. Files:\n- " . implode("\n- ", $files), $files);
        $this->agentFiles = array_values(array_diff($this->agentFiles, $files));
    }

    /** Takes an attempt's files back to the last commit (new files go). @param list<string> $files */
    private function discard(array $files): void
    {
        $this->agentFiles = array_values(array_diff($this->agentFiles, $files));
        foreach (array_unique($files) as $file) {
            if ($this->shell->run(['git', 'cat-file', '-e', "HEAD:{$file}"], $this->path, 30)->ok()) {
                $this->shell->run(['git', 'checkout', 'HEAD', '--', $file], $this->path, 30);
            } elseif (is_file("{$this->path}/{$file}")) {
                @unlink("{$this->path}/{$file}");
            }
        }
    }

    /**
     * @param list<string> $context
     * @return list<string> files changed
     */
    /** @param array<string, string> $files reference files beside the task (the full report…) */
    private function askAgent(UpgradeStep $step, string $goal, string $problem, array $context, array $files = [], bool $again = false): array
    {
        if ($this->upgradeNotes !== '') {
            $files['upgrade-notes.md'] = $this->upgradeNotes;
        }
        $result = $this->fixer->fix($step->label(), $goal, $problem, [...$context, ...array_map(static fn (string $h) => "The owner decided: {$h}", self::currentHints($this->agentHints, self::locked($this->path)))], $files);
        $usage = $result['usage'] ?? null;
        $this->agentUsage['attempts'] = ($this->agentUsage['attempts'] ?? 0) + 1;
        $this->agentUsage['seconds'] = ($this->agentUsage['seconds'] ?? 0) + (int) ($result['seconds'] ?? 0);
        if ($usage !== null) {
            $this->agentUsage['output'] = ($this->agentUsage['output'] ?? 0) + $usage['output'];
            $this->agentUsage['context'] = ($this->agentUsage['context'] ?? 0) + $usage['context'];
        }
        $this->io->writeln(sprintf('  %d file(s) changed%s (%s).', count($result['changed']),
            $result['restored'] !== [] ? ', put back (not the agent\'s to change): ' . implode(', ', $result['restored']) : '',
            self::usageText((int) ($result['seconds'] ?? 0), $usage)));
        $this->agentFiles = array_values(array_unique([...$this->agentFiles, ...$result['changed']]));
        $this->saveState();
        foreach ($result['sensitive'] as $file) {
            $this->toReview[] = "{$file} was changed by {$this->fixer->label()}: make sure it does not hide a regression.";
        }
        // A fix every app on these versions would need: kept in the copy for the owner to read and send, never sent here.
        $proposed = RuleProposals::save($this->path, $result['proposals'] ?? [], $step->label(), $this->fixer->label(), \Gradus\Console\Application::VERSION);
        foreach ($proposed as $file) {
            $this->io->writeln("  {$this->fixer->label()} proposed a rule for Gradus, kept in {$file}.");
            $this->ruleProposals++;
        }
        // The agent found a choice for the owner: asked like any decision; the answer is its next instruction.
        if (($found = $result['decision'] ?? null) !== null) {
            $decision = $this->decisions->fromAgent($found, $this->fixer->label());
            $this->io->writeln("  {$this->fixer->label()} needs a decision: {$decision->title}");
            // Kept, so an answer given with --resume --decide applies before the next attempt.
            $this->agentDecisions[$decision->id] = $decision->toArray();
            $this->saveState();
            $option = $this->decide($decision);
            $this->applyAgentDecision($step, $option);
            unset($this->agentDecisions[$decision->id]);
            $this->saveState();
        }
        // A file that is no longer PHP may be one no recorded page loads: told to the agent now, once.
        $broken = $again ? [] : self::notPhp($this->path, $result['changed']);
        if ($broken !== []) {
            $this->io->writeln('  Syntax error in ' . implode(', ', array_keys($broken)) . ": back to {$this->fixer->label()}…");

            return array_values(array_unique([...$result['changed'], ...$this->askAgent($step, 'Files you just changed are no longer valid PHP. Fix their syntax, and nothing else.',
                "## Syntax errors\n\n" . implode("\n", array_map(static fn (string $f, string $why) => "- {$f}: {$why}", array_keys($broken), $broken)), $context, [], true)]));
        }

        return $result['changed'];
    }

    /**
     * The files among these that PHP cannot read, with the reason.
     *
     * @param list<string> $files
     * @return array<string, string>
     */
    public static function notPhp(string $path, array $files): array
    {
        $broken = [];
        foreach ($files as $file) {
            if (!str_ends_with($file, '.php') || str_ends_with($file, '.blade.php') || !is_file("{$path}/{$file}")) {
                continue;
            }
            try {
                Rule\SourceEdits::parser()->parse((string) file_get_contents("{$path}/{$file}"));
            } catch (\PhpParser\Error $e) {
                $broken[$file] = $e->getMessage();
            }
        }

        return $broken;
    }

    /** What stood behind "verified": a run with --skip-tests, or without a baseline, must not claim both. */
    public static function verifiedWith(bool $tests, bool $baseline): string
    {
        return match (true) {
            $tests && $baseline => 'tests and baseline',
            $tests => 'tests only: no baseline recorded',
            $baseline => 'baseline only: the tests were not run',
            default => 'neither tests nor baseline: only that the app starts',
        };
    }

    /**
     * Most of the suite failing before anything changed: "no new failures" would then say nothing, and the cause is often
     * a setting of the copy (the tests' database), not the app.
     *
     * @param array<string, string> $failed test => message
     */
    public static function testsVerifyLittle(int $count, array $failed): ?string
    {
        if (count($failed) * 2 <= $count) {
            return null;
        }
        $errors = array_count_values(array_map(static fn (string $m) => mb_strimwidth(trim((string) strtok(trim($m), "\n")), 0, 200, '…'), $failed));
        arsort($errors);
        $first = (string) array_key_first($errors);

        return sprintf('%d of %d tests already fail before the upgrade, so the tests verify little of it.', count($failed), $count)
            . ($first !== '' ? " Most common error ({$errors[$first]} test(s)): {$first}" : '')
            . ' If they pass in your project, a setting of this copy is missing (.env, .env.testing, the database of the tests): fix it and start again.';
    }

    private function agentUsageNote(): string
    {
        $u = $this->agentUsage;
        $tokens = isset($u['output']) ? ['output' => $u['output'], 'context' => $u['context'] ?? 0] : null;

        return sprintf('%s worked %d time(s) in this run: %s. It runs on your own plan or API key.', $this->fixer?->label() ?? 'The agent', $u['attempts'], self::usageText($u['seconds'] ?? 0, $tokens));
    }

    /** Runs the owner's answer to a decision the agent found: packages it names are installed here, the rest is the agent's. */
    private function applyAgentDecision(UpgradeStep $step, DecisionOption $option): void
    {
        $php = $this->raisedPhp ?? $this->state->phpAfterDone();
        $bin = $this->binaries->for($php);
        [$installed, $refused] = [[], []];
        foreach ($option->actions as $action) {
            if ($action[0] !== 'require' || isset(self::locked($this->path)[$action[1]])) {
                continue;
            }
            try {
                $found = $this->compatibility->check([$action[1] => new Dependency($action[1], '*', null, false)], (int) $step->to, $php)[$action[1]] ?? null;
            } catch (TransportExceptionInterface $e) {
                throw $this->packagistSilent($e);
            }
            if ($found?->bestVersion === null) {
                $this->notes[] = "{$action[1]}: no release for Laravel {$step->to} on PHP {$php}; the agent was told, install a replacement by hand.";
                $refused[$action[1]] = "it has no release for Laravel {$step->to} on PHP {$php}";
                continue;
            }
            $constraint = PackageCompatibility::caret($found->bestVersion);
            $this->composer->require($bin, [$action[1] => $constraint], false);
            $result = $this->composer->update($bin, false, [$action[1]]);
            if (!$result->ok()) {
                $this->restoreComposerFiles();
                if (self::isNetworkFailure($result->output . "\n" . $result->errorOutput)) {
                    throw new UpgradeFailed("Composer could not download {$action[1]}, which you chose to install (composer.json restored): nothing is wrong with the app.\n" . $result->tail(6) . "\n\nCheck the connection, then run upgrade --resume.");
                }
                $this->notes[] = "{$action[1]} {$constraint} could not be installed with the step's dependencies; install it by hand.";
                $this->io->writeln("  {$action[1]} {$constraint} does not install with the step's dependencies: the agent is told to do without it.");
                $refused[$action[1]] = self::composerReason($action[1], $result->output . "\n" . $result->errorOutput);
                continue;
            }
            $installed[] = "{$action[1]} {$constraint}";
        }
        foreach ($option->actions as $action) {
            if ($action[0] === 'agent' && !in_array($hint = self::decisionHint($action[1], $refused, $step->label()), $this->agentHints, true)) {
                $this->agentHints[] = $hint;
            }
        }
        if ($installed !== []) {
            $this->io->writeln('  Installed by your decision: ' . implode(', ', $installed) . '.');
            $this->commit("{$step->label()}: " . implode(', ', $installed) . " (decided by the owner)", ['composer.json', 'composer.lock']);
        }
    }

    /**
     * What the agent reads of an answer: when Gradus could not install a package it names, that, instead of "installed".
     * Without it, it asks for the same package again.
     *
     * @param array<string, string> $refused package => why
     */
    public static function decisionHint(string $hint, array $refused, string $step): string
    {
        if ($refused === []) {
            return $hint;
        }
        $hint = str_replace(DecisionCatalog::INSTALLED, '', $hint);
        foreach ($refused as $package => $why) {
            $hint .= " [But {$package} could not be installed in the step {$step}: {$why}. In that step do not ask for it again: reach the same result without it.]";
        }

        return $hint;
    }

    /**
     * The hints as they stand now: a package that could not be installed may have been, by hand or by a later step.
     *
     * @param list<string> $hints
     * @param array<string, string> $locked
     * @return list<string>
     */
    public static function currentHints(array $hints, array $locked): array
    {
        return array_map(static fn (string $hint) => (string) preg_replace_callback('/ \[But (\S+) could not be installed in the step .*? without it\.\]/s',
            static fn (array $m) => isset($locked[$m[1]]) ? " ({$m[1]} is installed now.)" : $m[0], $hint), $hints);
    }

    private static function isNetworkFailure(string $output): bool
    {
        return preg_match('/Could not authenticate against \S+|API rate limit|curl error (?:6|7|28|35|56)\b|Could not resolve host/i', $output) === 1;
    }

    /** The line of Composer's refusal that says what the package needs. */
    public static function composerReason(string $package, string $output): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $output);

        return preg_match('/- (' . preg_quote($package, '/') . '\S* \S+ requires .+?)(?: -> .*?(?:(conflicts with your root composer\.json require \([^)]*\))|$)| - |$)/', $text, $m) === 1
            ? mb_strimwidth($m[1], 0, 240, '…') . (isset($m[2]) ? "; it {$m[2]}" : '')
            : 'Composer finds no set of packages with it';
    }

    /** @param array{output: int, context: int, turns?: int}|null $usage */
    private static function usageText(int $seconds, ?array $usage): string
    {
        $k = static fn (int $n) => $n >= 1_000_000 ? round($n / 1_000_000, 1) . 'M' : ($n >= 1000 ? round($n / 1000) . 'k' : (string) $n);
        $time = $seconds >= 60 ? round($seconds / 60) . ' min' : "{$seconds} s";

        return $usage === null ? $time : "{$time}, {$k($usage['output'])} tokens written, {$k($usage['context'])} read as context" . (isset($usage['turns']) ? " over {$usage['turns']} turns" : '');
    }

    /** @param list<Migration> $migrations @return list<string> */
    private function agentContext(UpgradeStep $step, array $migrations): array
    {
        $lines = [];
        if ($step->kind === UpgradeStep::LARAVEL) {
            foreach ([...$step->via, (int) $step->to] as $major) {
                $lines[] = "Laravel upgrade guide for {$major}.x: https://laravel.com/docs/{$major}.x/upgrade";
            }
        } else {
            $lines[] = "PHP {$step->from} → {$step->to}: the code must run on both versions (servers switch PHP after the deploy).";
        }
        $now = self::locked($this->path);
        $project = $this->inspector->inspect($this->path);
        foreach ($project->dependencies as $name => $dependency) {
            $from = $this->state->stepLockBefore[$name] ?? null;
            $to = $now[$name] ?? null;
            if ($from !== null && $to !== null && (int) $from !== (int) $to) {
                $lines[] = "{$name} moved from {$from} to {$to} in this step.";
            }
        }
        foreach ($migrations as $migration) {
            $lines[] = "{$migration->title}: {$migration->guide}";
        }
        $lines[] = 'Commits of the upgrade so far: git log ' . $this->state->startBranch . '..HEAD';

        return $lines;
    }

    private function laravelStep(UpgradeStep $step, string $bin, string $php, bool $allowInsecure): void
    {
        $path = $this->path;
        $inspector = $this->inspector;
        $composer = $this->composer;
        $next = (int) $step->to;
        $reached = [...$step->via, $next];
        $lockedBefore = self::locked($path);
        $this->settledHosts = [];
        $this->standInsTried = [];
        $indirectBefore = PackageUsages::indirect($path);
        // Rules that must read the app while it still runs on the old version (and its PHP, when this step also
        // brings a new PHP: an old major may not even boot on it).
        // Known from the plan too, so a resumed run knows it: the old major does not run the step's PHP.
        if ($this->mergedFromPhp === null && !in_array($php, $this->catalog->phpSupportedBy((int) $step->from), true)) {
            // The newest PHP the old major runs on, among those the app has been on during this upgrade (a step run
            // on a newer PHP by the owner's choice included).
            $supported = $this->catalog->phpSupportedBy((int) $step->from);
            $candidates = [$this->state->currentPhp];
            foreach (array_slice($this->state->steps, 0, $this->state->done) as $done) {
                if ($done->kind === UpgradeStep::PHP) {
                    array_push($candidates, $done->from, $done->to);
                }
            }
            usort($candidates, 'version_compare');
            foreach (array_reverse($candidates) as $candidate) {
                if (in_array($candidate, $supported, true)) {
                    $this->mergedFromPhp = $candidate;
                    break;
                }
            }
        }
        // Raised to a newer PHP for its dependencies: the code as it is now was last seen working on the one before
        // (an older Carbon does not boot on PHP 8.2).
        $lastPhp = $this->state->phpAfterDone();
        if ($this->mergedFromPhp === null && version_compare($lastPhp, $php, '<') && in_array($lastPhp, $this->catalog->phpSupportedBy((int) $step->from), true)) {
            $this->mergedFromPhp = $lastPhp;
        }
        $oldBin = $this->mergedFromPhp !== null ? $this->binaries->for($this->mergedFromPhp) : $bin;
        $context = new StepContext($step, $reached, $php, $php, $lockedBefore, [], $oldBin);
        $this->applyRules([new DuplicateRouteNamesRule($this->shell)], $context);

        JetstreamComponentsRule::setAside($path);
        FilamentAppCodeRule::setAside($path);
        ConfigConstantsRule::setAside($path);
        PackageNamespaceRule::setAside($path);
        PackageMigrationsRule::setAside($path);

        $this->widenLocalForks($next);
        $project = $inspector->inspect($path);
        $decidedBefore = count($this->decided);
        try {
            [$replacing, $replacementConstraints] = $this->replacementsFor($project, $next, $php, $bin);
            if ($replacing !== []) {
                $project = $inspector->inspect($path);
            }
            [$require, $requireDev] = $this->constraintsFor($project, $next, $php, $bin);
        } catch (UpgradeFailed $e) {
            // Replacements already edited composer.json: leave the tree as the last commit, so --resume can start.
            $this->restoreComposerFiles();
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw $this->packagistSilent($e);
        }
        $this->extensionsFollowPhp($this->mergedFromPhp ?? $this->state->phpAfterDone(), $php, $bin);
        $require += $replacementConstraints['require'];
        $requireDev += $replacementConstraints['dev'];
        $this->io->writeln('Constraints: ' . implode(', ', array_map(static fn ($n, $c) => "{$n} {$c}", array_keys($require + $requireDev), $require + $requireDev)));
        $composer->require($bin, $require, false);
        $composer->require($bin, $requireDev, true);
        // Keep the lowest PHP the lock must still install on: a PHP step before this one left servers able to run
        // anything from its lower end, and a Laravel step must not take that away (unless the new major needs more).
        $floor = $php;
        foreach (array_slice($this->state->steps, 0, $this->state->done) as $done) {
            if ($done->kind === UpgradeStep::PHP) {
                $floor = $done->from;
            }
        }
        $minPhp = $this->catalog->phpSupportedBy($next)[0];
        $floor = version_compare($floor, $minPhp, '<') ? $minPhp : $floor;
        // The owner chose to run this step on a newer PHP (a secure dependency needs it): that is its floor.
        if ($this->raisedPhp !== null && version_compare($floor, $this->raisedPhp, '<')) {
            $floor = $this->raisedPhp;
        }
        $composer->setPlatformPhp($bin, $this->platformVersion($floor));

        $result = $composer->update($bin, $allowInsecure);
        // The smallest compatible major of a package can depend on releases Composer blocks for known vulnerabilities
        // (barryvdh/laravel-dompdf 2.x needs dompdf 2.x, all affected): move that package to its newest compatible
        // major, which usually depends on fixed releases, and try again.
        $phpunitHeldBy = null;
        $skeletonPhpunit = null;
        $decidedHere = [];
        $standingIn = [];
        try {
        for ($attempt = 0; !$result->ok() && !$allowInsecure && $attempt < 12; $attempt++) {
            // The skeleton's PHPUnit is a preference, not a need: a dev package that only runs an older PHPUnit the
            // framework also accepts (dms/phpunit-arraysubset-asserts: PHPUnit 10.5 under Laravel 12) keeps that one.
            $output = LocalModules::asRequiredByTheApp($path, $result->output . "\n" . $result->errorOutput);
            $flat = (string) preg_replace('/\s+/', ' ', $output);
            // Before anything is moved, forked or removed for it: an advisory just published is likely to be fixed soon.
            if ($this->acceptsRecentAdvisories($flat, $bin, $decidedHere, $next)) {
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            // Before the packages that need it are moved to another major: an abandoned one with an exact stand-in.
            if (($standIns = $this->standInsFor($flat, $lockedBefore, $project, $next, $floor)) !== []) {
                foreach ($standIns as $name => [$constraint, $dev, $for]) {
                    $standingIn[$name] = $for;
                    $dev ? $requireDev[$name] = $constraint : $require[$name] = $constraint;
                    $composer->require($bin, [$name => $constraint], $dev);
                }
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            // A local fork asks for the major of a sister package that this step leaves behind, or for a package of its own
            // that only accepts the old Laravel (nativephp/electron 0.6 → laravel/prompts 0.1): its next major, where one exists.
            $through = [];
            foreach (self::heldToOldLaravel($flat, $next, array_keys($project->dependencies)) as $owner => $held) {
                if (is_dir("{$path}/packages/{$owner}") && !isset($require[$held]) && ($latest = $this->compatibility->check([$held => new Dependency($held, '*', null, false)], $next, $floor)[$held]->latestCompatible ?? null) !== null) {
                    $through[$held] = PackageCompatibility::caret($latest);
                }
            }
            $localForks = array_map(static fn (string $f) => basename(dirname($f)) . '/' . basename($f), glob("{$path}/packages/*/*", GLOB_ONLYDIR) ?: []);
            $through += self::newerForForks($flat, $localForks);
            foreach (self::unsafeForForks($flat, $localForks) + array_diff_key(self::behindForks($flat, $localForks), $require + $requireDev) as $asked => $old) {
                $latest = isset($through[$asked]) ? null : ($this->compatibility->check([$asked => new Dependency($asked, '*', null, false)], $next, $floor)[$asked]->latestCompatible ?? null);
                if ($latest !== null && ($newMajor = self::newerMajor($old, $latest)) !== null) {
                    $through[$asked] = $newMajor;
                }
            }
            // What a fork asks for can itself stop at the old Laravel: its next major where there is one (dcat/laravel-admin
            // → spatie/eloquent-sortable 5), else a fork too (arcanedev/laravel-markdown → arcanedev/support).
            [$newer, $alike] = self::partsOfForks($this->compatibility, $path, $next, $floor, $require + $requireDev);
            foreach ($alike as $part => $owner) {
                if (($relative = $this->forkLocally($path, $part, $next, $bin)) !== null) {
                    $this->io->writeln("  {$part}: kept as a local fork in {$relative} too ({$owner} needs it, and it has no release for Laravel {$next}).");
                    $this->toReview[] = "{$part} is a local fork too: {$owner}, which you keep as one, needs it, and it has no release for Laravel {$next}.";
                    $forkedParts = true;
                }
            }
            $forks = self::widenForksFor($path, $require + $requireDev + $through + $newer);
            if ($forks === [] && ($forkedParts ?? false)) {
                $forkedParts = false;
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            if ($forks !== []) {
                $forkedParts = false;
                $this->io->writeln('  ' . implode(', ', $forks) . ': local fork now accepts the versions this step moves to.');
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            // Keeping the older PHPUnit does not resolve either (Collision 8, needed from Laravel 11, needs PHPUnit 11):
            // the dev package that holds PHPUnit back goes, and the tests that used it are fixed like any failing test.
            if ($phpunitHeldBy !== null && $skeletonPhpunit !== null && str_contains($flat, 'phpunit/phpunit')) {
                $composer->remove($bin, [$phpunitHeldBy], true);
                unset($requireDev[$phpunitHeldBy]);
                $requireDev['phpunit/phpunit'] = $skeletonPhpunit;
                $composer->require($bin, ['phpunit/phpunit' => $skeletonPhpunit], true);
                $this->io->writeln("  {$phpunitHeldBy} removed: no release runs the PHPUnit Laravel {$next} needs ({$skeletonPhpunit}).");
                $this->toReview = array_values(array_filter($this->toReview, static fn (string $r) => !str_starts_with($r, 'phpunit/phpunit kept at ')));
                $this->toReview[] = "{$phpunitHeldBy} was removed: it has no release for PHPUnit {$skeletonPhpunit}, which Laravel {$next}'s dev tools need. Tests that used it are rewritten (or reported failing).";
                $phpunitHeldBy = null;
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            if (isset($requireDev['phpunit/phpunit']) && $phpunitHeldBy === null && preg_match('/([a-z0-9_.-]+\/[a-z0-9_.-]+)(?: v?[^ ]+)? requires phpunit\/phpunit [^\n]*?-> found phpunit\/phpunit\[([^\]]+)\] but it conflicts with your root composer\.json require/', $flat, $pm)
                && ($project->dependencies[$pm[1]]->dev ?? false)) {
                $phpunitHeldBy = $pm[1];
                $skeletonPhpunit = $requireDev['phpunit/phpunit'];
                $found = array_map('trim', explode(',', $pm[2]));
                $highest = ltrim((string) end($found), 'v');
                if (preg_match('/^(\d+)\.(\d+)/', $highest, $v) && "^{$v[1]}.{$v[2]}" !== $requireDev['phpunit/phpunit']) {
                    $requireDev['phpunit/phpunit'] = "^{$v[1]}.{$v[2]}";
                    $composer->require($bin, ['phpunit/phpunit' => $requireDev['phpunit/phpunit']], true);
                    $this->io->writeln("  phpunit/phpunit {$requireDev['phpunit/phpunit']}: a dev package does not run the skeleton's PHPUnit yet.");
                    $this->toReview[] = "phpunit/phpunit kept at {$requireDev['phpunit/phpunit']} instead of the Laravel {$next} skeleton's version: a dev package needs it. Replace that package to move on.";
                    $result = $composer->update($bin, $allowInsecure);
                    continue;
                }
            }
            $bumps = $this->securityBumps($project, $output, $next, $php, $require + $requireDev);
            // A bump across a known choice (intervention/image 2 → 4) goes through it: what it brings along comes too.
            foreach ($bumps as $name => $constraint) {
                $byFailure = $this->decisions->known($output, $require + $requireDev + [$name => $constraint], self::locked($path));
                $known = $this->decisions->forBump($name, $lockedBefore[$name] ?? (string) PHP_INT_MAX, $constraint);
                if ($known === null) {
                    continue;
                }
                [$known, $dependents] = $byFailure !== null && $byFailure[0]->id === $known->id ? $byFailure : [$known, []];
                if (!in_array($known->id, $decidedHere, true)) {
                    $decidedHere[] = $known->id;
                    foreach ($this->decide($known)->actions as $action) {
                        $this->runAction($action, $project, $next, $bin, $require, $requireDev, $dependents);
                    }
                }
                $actions = $known->option($this->answers[$known->id] ?? '')?->actions ?? [];
                if (array_filter($actions, static fn (array $a) => $a[0] === 'require' && ($a[1] ?? '') === $name) === []) {
                    unset($bumps[$name]); // the owner chose to stay
                    if ($bumps === []) {
                        $result = $composer->update($bin, $allowInsecure);
                        continue 2;
                    }
                }
            }
            if ($bumps === []) {
                // Nothing Gradus can choose alone: a choice for the owner, or the failure as it is.
                // The PHP the lock is resolved for (the lowest the servers may still run), not the binary running Composer.
                $decision = $this->decisionAfterFailure($project, $output, $next, $floor, $require + $requireDev, $decidedHere);
                if ($decision === null) {
                    break;
                }
                [$option, $dependents] = $decision;
                foreach ($option->actions as $action) {
                    $this->runAction($action, $project, $next, $bin, $require, $requireDev, $dependents);
                }
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            if (($decision = $this->secureNeedsNewerHost($project, $flat, $bumps, $require + $requireDev, $next, $php, $decidedHere)) !== null) {
                foreach ($decision->actions as $action) {
                    $this->runAction($action, $project, $next, $bin, $require, $requireDev);
                }
                $result = $composer->update($bin, $allowInsecure);
                continue;
            }
            foreach ($bumps as $name => $constraint) {
                $dev = $project->dependencies[$name]->dev ?? false;
                $dev ? $requireDev[$name] = $constraint : $require[$name] = $constraint;
                $composer->require($bin, [$name => $constraint], $dev);
                $this->io->writeln("  {$name} {$constraint}: the older one does not resolve with Laravel {$next} (a conflict, or only releases blocked for vulnerabilities).");
                $this->toReview[] = "{$name} moved to {$constraint}: the older constraint did not resolve with Laravel {$next} (conflicting dependencies, or only releases Composer blocks for vulnerabilities). Read its upgrade notes.";
            }
            $result = $composer->update($bin, $allowInsecure);
        }
        } catch (UpgradeFailed | RaiseStepPhp $e) {
            // A decision to make, or the owner's choice to run the step on another PHP: back to the last commit.
            $this->restoreComposerFiles();
            throw $e;
        } catch (TransportExceptionInterface $e) {
            throw $this->packagistSilent($e);
        }
        if ($allowInsecure) {
            $this->toReview[] = "Laravel {$next} was installed with --no-security-blocking (--allow-insecure-intermediate): never deploy this commit.";
        }
        if (!$result->ok()) {
            $vulnerable = self::vulnerableForks($result->output . ' ' . $result->errorOutput, $this->forks);
            $this->restoreComposerFiles();
            if ($vulnerable !== []) {
                throw new UpgradeFailed('Composer refuses a package kept as a local fork (composer.json restored), because its version has known vulnerabilities: '
                    . implode('; ', array_map(static fn (string $p, string $ids) => "{$p} ({$ids})", array_keys($vulnerable), $vulnerable))
                    . ".\nLook them up on https://packagist.org/security-advisories/. The safe way is another option for that package: start over with --decide=package-" . array_key_first($vulnerable)
                    . "=remove (or replace it). If they do not touch your app, or you fix them in the fork, tell Composer so with policy.advisories.ignore-id in composer.json, commit, and run upgrade --resume.");
            }
            if (preg_match('/Could not authenticate against (\S+)|(API rate limit|curl error (?:6|7|28|35|56)\b|Could not resolve host)/i', $result->output . "\n" . $result->errorOutput, $m)) {
                throw new UpgradeFailed("Composer could not download what it needs (composer.json restored): nothing is wrong with the app.\n" . $result->tail(6)
                    . "\n\n" . (($m[1] ?? '') !== '' || stripos($m[2] ?? '', 'rate limit') !== false
                        ? 'GitHub refused the request: without a valid token it allows few requests per hour, and composer.json takes packages from a repository there. Check with `composer diagnose`, set a token with `composer config --global --auth github-oauth.github.com <token>` (or wait an hour), then run upgrade --resume.'
                        : 'Check the connection, then run upgrade --resume.'));
            }
            if (preg_match('/requires PHP extension ext-([a-z0-9_]+) \S+ but it is missing from your system/', (string) preg_replace('/\s+/', ' ', $result->output . ' ' . $result->errorOutput), $ext)) {
                throw new PhpMissing("PHP {$php} on this machine lacks the {$ext[1]} extension the app requires (composer.json restored): nothing is wrong with the app.\nInstall it (gradus php:install --for={$this->path}), then run upgrade --resume.", [], [$php => [$ext[1]]]);
            }
            if (preg_match('#from composer repo \((https?://(?!repo\.packagist\.org)[^)\s]+)\) has higher repository priority#', (string) preg_replace('/\s+/', ' ', $result->output . ' ' . $result->errorOutput), $m)) {
                throw new UpgradeFailed("composer.json takes its packages from {$m[1]} before Packagist, and that mirror lacks releases this step needs (composer.json restored): nothing is wrong with the app.\n"
                    . "Take that repository out of \"repositories\" (or use a mirror that is up to date), run composer update --lock, commit, then run upgrade --resume.");
            }
            throw new UpgradeFailed("Composer could not resolve Laravel {$next} (composer.json restored):\n" . $result->tail(30)
                . "\n\nThis needs a decision: a package without a compatible release, or two packages that exclude each other.");
        }
        foreach ($standingIn as $name => $for) {
            if ($this->dropIdleStandIn($name, $for, $bin, $allowInsecure)) {
                unset($require[$name], $requireDev[$name]);
            }
        }
        $used = $this->keepUsedPackages($indirectBefore, $bin, $allowInsecure);
        $kept = $used + $this->addCompanions(new StepContext($step, $reached, $php, $php, $lockedBefore, self::locked($path), $bin), $bin, $allowInsecure);
        $this->reviewDevelopmentBranches($lockedBefore, self::locked($path));
        $newDecisions = array_slice($this->decided, $decidedBefore);
        $this->commit("{$step->label()}: dependencies (" . self::describe($require + $requireDev + $kept) . ')'
            . ($newDecisions !== [] ? "\n\nDecided by the owner:\n" . implode("\n", array_map(static fn (string $d) => "- {$d}", $newDecisions)) : '')
            . ($replacing !== [] ? "\n\nReplaced or removed:\n" . implode("\n", array_map(static fn (PackageReplacement $r) => '- ' . $r->describe(), $replacing)) : ''));

        $context = new StepContext($step, $reached, $php, $php, $lockedBefore, self::locked($path), $bin);
        $this->applyRules(self::laravelRules(), $context);
        $this->dropNoLongerUsed(array_keys($used), $bin, $allowInsecure);
        $this->applyFilamentUpgrade($context);
        $this->fixForks($context, $bin);
        $this->resetPermissionCache($context, $bin);
        $this->backupSender($context);
        $this->reviewGuide($context);
        $this->applyRectorLaravel($step, $bin, $php);
    }

    /**
     * PHP deprecations fixed by Rector (data/rector.json): the rules safe to apply go in one commit, verified with the
     * step; the ones that can change behavior are only proposed, their diff kept for review.
     */
    private function applyRector(UpgradeStep $step, string $bin): void
    {
        $rector = new RectorRunner($this->shell, null, $this->options->composer);
        try {
            $applied = $rector->run($this->path, $rector->rulesFor($step->to, true, $step->from), false, $step->to);
            $proposed = $rector->run($this->path, $rector->rulesFor($step->to, false, $step->from), true, $step->to);
        } catch (UpgradeFailed $e) {
            $this->notes[] = 'Rector did not run, so deprecated code PHP ' . $step->to . ' still compiles is not fixed: ' . self::briefly($e->getMessage());

            return;
        }
        if ($applied['files'] !== []) {
            $summary = implode(', ', array_map(static fn ($r, $n) => "{$r} ×{$n}", array_keys($applied['rules']), $applied['rules']));
            $this->io->writeln(sprintf('  <info>rector</info>: %d file(s) (%s)', count($applied['files']), $summary));
            $this->commit("{$step->label()}: deprecated code fixed by Rector\n\nCompatibility rules only (data/rector.json): {$summary}\nFiles:\n- " . implode("\n- ", $applied['files']), $applied['files']);
        }
        if ($proposed['files'] !== []) {
            @mkdir("{$this->path}/.gradus", 0700, true);
            $file = '.gradus/rector-proposed-php' . $step->to . '.diff';
            file_put_contents("{$this->path}/{$file}", implode("\n", $proposed['diffs']));
            $this->toReview[] = sprintf('Rector proposes %d more change(s) for PHP %s deprecations that can change behavior (%s), not applied: review %s and apply what fits.',
                count($proposed['files']), $step->to, implode(', ', array_keys($proposed['rules'])), $file);
        }
    }

    /**
     * Packages that print deprecation warnings on the new PHP as soon as Composer loads them (thecodingmachine/safe
     * 1.x on PHP 8.4): the app's own requirements move to their newest compatible major when that resolves; the
     * others, and those held back by another package, are listed.
     */
    private function vendorDeprecations(UpgradeStep $step, string $bin): void
    {
        $found = (new DeprecationScan($this->shell))->vendorAtLoad($this->path, $bin);
        if ($found === []) {
            return;
        }
        $project = $this->inspector->inspect($this->path);
        $moved = [];
        foreach ($found as $package => $warning) {
            $dependency = $project->dependencies[$package] ?? null;
            $verdict = $dependency !== null ? ($this->compatibility->check([$package => $dependency], $this->laravelMajorNow(), $step->to)[$package] ?? null) : null;
            $latest = $verdict?->latestCompatible;
            if ($dependency !== null && $latest !== null && ($constraint = self::newerMajor($dependency->constraint, $latest)) !== null) {
                $this->composer->require($bin, [$package => $constraint], $dependency->dev);
                $result = $this->composer->update($bin, false, [$package]);
                if ($result->ok()) {
                    $moved[] = "{$package} {$constraint}";
                    continue;
                }
                $this->restoreComposerFiles();
                $holder = preg_match('/([a-z0-9_.-]+\/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*)? requires? ' . preg_quote($package, '/') . ' /', (string) preg_replace('/\s+/', ' ', $result->output . ' ' . $result->errorOutput), $h) ? $h[1] : null;
                $this->toReview[] = "{$package} prints deprecation warnings on PHP {$step->to} as soon as it loads ({$warning}); its {$constraint} does not install" . ($holder !== null ? " because {$holder} requires the old one" : '') . '. Where errors are displayed, they break the response headers: replace or update ' . ($holder ?? $package) . '.';
                continue;
            }
            $this->toReview[] = "{$package} prints deprecation warnings on PHP {$step->to} as soon as it loads ({$warning}), and no newer major fixes it here. Where errors are displayed (APP_DEBUG), they break the response headers.";
        }
        if ($moved !== []) {
            $this->io->writeln('  Moved for PHP ' . $step->to . ' (deprecation warnings when loaded): ' . implode(', ', $moved) . '.');
            $this->commit("{$step->label()}: " . implode(', ', $moved) . " (they printed deprecation warnings when loaded on PHP {$step->to})", ['composer.json', 'composer.lock']);
        }
    }

    /**
     * The caret constraint for $latest when it is a newer major than $constraint allows, in semver terms: below 1.0
     * the minor is the major (^0.4 does not reach 0.5).
     */
    /** A component released with Symfony's own version number; contracts, polyfills and Flex have theirs. */
    private function followsSymfony(string $package): bool
    {
        if (!str_starts_with($package, 'symfony/')) {
            return false;
        }
        foreach ($this->skeleton['_symfony']['_own_versions'] ?? [] as $pattern) {
            if (fnmatch($pattern, $package)) {
                return false;
            }
        }

        return true;
    }

    private static function newerMajor(string $constraint, string $latest): ?string
    {
        if (!preg_match('/(\d+)(?:\.(\d+))?/', $constraint, $c) || !preg_match('/^v?(\d+)\.(\d+)/', $latest, $l)) {
            return null;
        }
        [$cMajor, $cMinor, $lMajor, $lMinor] = [(int) $c[1], (int) ($c[2] ?? 0), (int) $l[1], (int) $l[2]];
        if ($lMajor > $cMajor) {
            return "^{$lMajor}.0";
        }
        // Held on one minor ("~7.4.1", "3.5.*", "1.18.0", "1.24") while a later one of the same major fits: let it move on.
        if ($lMajor === $cMajor && $cMajor > 0 && $lMinor > $cMinor && preg_match('/^(?:~\s*v?\d+\.\d+\.\d+|v?\d+\.\d+(?:\.(?:\*|x|\d+))?)$/', trim($constraint))) {
            return "^{$cMajor}.{$cMinor}";
        }

        // One exact release, with a later patch of the same minor ("v3.3.0" and 3.3.4).
        if ($lMajor === $cMajor && $cMajor > 0 && $lMinor === $cMinor && preg_match('/^v?\d+\.\d+\.\d+$/', trim($constraint)) && version_compare(ltrim($latest, 'v'), ltrim(trim($constraint), 'v'), '>')) {
            return "^{$cMajor}.{$cMinor}";
        }

        return $lMajor === 0 && $cMajor === 0 && $lMinor > $cMinor ? "^0.{$lMinor}" : null;
    }

    private function laravelMajorNow(): int
    {
        return (int) explode('.', ltrim(self::locked($this->path)['laravel/framework'] ?? '0', 'v'))[0];
    }

    /**
     * The local forks are code of others kept in the app, and Composer installs them as they are: what PHP demands of a
     * class that extends a moved library (Filament 4's property types) and Filament's own rules apply to them too, then
     * they are copied into vendor/ again.
     */
    private function fixForks(StepContext $context, string $bin): void
    {
        $forks = LocalModules::forks($this->path);
        if ($forks === []) {
            return;
        }
        $head = $this->git->head();
        foreach (FilamentUpgrade::majorsFor($context->lockedBefore, $context->lockedAfter) as $major) {
            try {
                $files = (new FilamentUpgrade($this->shell, $this->options->composer))->run($this->path, $major, $forks);
            } catch (UpgradeFailed) {
                continue;
            }
            if ($files !== []) {
                $this->commit("Filament {$major}: its own rules on the local forks\n\nFiles:\n- " . implode("\n- ", $files), $files);
            }
        }
        $this->applyRules([new VendorReturnTypesRule($forks), new VendorMethodVisibilityRule($forks), new VendorPropertyTypesRule($forks), new VendorMethodParametersRule($forks)], $context);
        if ($this->git->head() !== $head) {
            $names = array_map(static fn (string $f) => (string) (json_decode((string) file_get_contents("{$f}/composer.json"), true)['name'] ?? ''), array_map(fn (string $f) => "{$this->path}/{$f}", $forks));
            $this->composer->reinstall($bin, array_values(array_filter($names)));
        }
    }

    /**
     * The app runs the copy of a local fork in vendor/, and the fixes (the agent's, or by hand before a --resume) are made
     * in packages/: copied over when the two differ, or no fix there would ever count.
     */
    private function refreshForks(string $bin): void
    {
        $behind = LocalModules::changedForks($this->path);
        if ($behind !== []) {
            $this->composer->reinstall($bin, $behind);
        }
    }

    /** Filament's own rules for the majors the step crosses, then what PHP still demands of the classes that extend it. */
    private function applyFilamentUpgrade(StepContext $context): void
    {
        foreach (FilamentUpgrade::majorsFor($context->lockedBefore, $context->lockedAfter) as $major) {
            try {
                $files = (new FilamentUpgrade($this->shell, $this->options->composer))->run($this->path, $major);
            } catch (UpgradeFailed $e) {
                $this->notes[] = "Filament {$major}: its own upgrade rules did not run, so the code it changed is left to the tests and the agent: " . self::briefly($e->getMessage());

                return;
            }
            if ($files === []) {
                continue;
            }
            $this->io->writeln(sprintf("  <info>filament/upgrade</info> (Filament %d's own rules): %d file(s)", $major, count($files)));
            $this->commit("Filament {$major}: the changes of Filament's own upgrade script (filament/upgrade)\n\nFiles:\n- " . implode("\n- ", $files), $files);
            $this->toReview[] = match ($major) {
                3 => 'Filament 3 changed its themes and plugins: a theme of your own, colors and render hooks need its guide, https://filamentphp.com/docs/3.x/panels/upgrade-guide.',
                4 => 'Filament 4 changed some defaults, which its rules do not turn back: files uploaded to a disk that is not local are private, table filters wait for a button, Section, Grid and Fieldset take one column, unique() ignores the current record. Its guide gives a configureUsing() line for each: https://filamentphp.com/docs/4.x/upgrade-guide. A theme of your own needs Tailwind 4.',
                default => 'Filament 5 comes with Livewire 4: read https://filamentphp.com/docs/5.x/upgrade-guide for the components you wrote yourself.',
            };
        }
        if (isset($files)) {
            $this->applyRules([new VendorReturnTypesRule(), new VendorMethodVisibilityRule(), new VendorPropertyTypesRule(), new VendorMethodParametersRule()], $context);
        }
    }

    /** rector-laravel's removals and renames for the majors the step crosses (data/rector.json, "laravel"). */
    private function applyRectorLaravel(UpgradeStep $step, string $bin, string $php): void
    {
        $rector = new RectorRunner($this->shell, null, $this->options->composer);
        $locked = self::locked($this->path);
        $auto = [...$rector->laravelRulesFor((int) $step->from, (int) $step->to, true), ...$rector->packageRulesFor($this->state->stepLockBefore, $locked, true)];
        $propose = [...$rector->laravelRulesFor((int) $step->from, (int) $step->to, false), ...$rector->packageRulesFor($this->state->stepLockBefore, $locked, false)];
        if ($auto === [] && $propose === []) {
            return;
        }
        try {
            $applied = $rector->run($this->path, $auto, false, $php);
            $proposed = $rector->run($this->path, $propose, true, $php);
        } catch (UpgradeFailed $e) {
            $this->notes[] = "Rector did not run, so code Laravel {$step->to} renamed or removed is left to the tests and the agent: " . self::briefly($e->getMessage());

            return;
        }
        if ($applied['files'] !== []) {
            $summary = implode(', ', array_map(static fn ($r, $n) => "{$r} ×{$n}", array_keys($applied['rules']), $applied['rules']));
            $this->io->writeln(sprintf('  <info>rector-laravel</info>: %d file(s) (%s)', count($applied['files']), $summary));
            $this->commit("{$step->label()}: renamed and removed Laravel APIs, by rector-laravel\n\nRemovals and renames only (data/rector.json): {$summary}\nFiles:\n- " . implode("\n- ", $applied['files']), $applied['files']);
        }
        if ($proposed['files'] !== []) {
            @mkdir("{$this->path}/.gradus", 0700, true);
            $file = '.gradus/rector-proposed-laravel' . $step->to . '.diff';
            file_put_contents("{$this->path}/{$file}", implode("\n", $proposed['diffs']));
            $this->toReview[] = sprintf('rector-laravel proposes %d change(s) for Laravel %s that can change behavior (%s), not applied: review %s.',
                count($proposed['files']), $step->to, implode(', ', array_keys($proposed['rules'])), $file);
        }
    }

    /**
     * Packages kept because the app used them (keepUsedPackages), when a rule has just taken out the code that did: only
     * a line of Backpack's config used package-versions-deprecated, and the next step would ask what to do with it.
     *
     * @param list<string> $packages
     */
    private function dropNoLongerUsed(array $packages, string $bin, bool $allowInsecure): void
    {
        foreach ($packages as $name) {
            if ($this->usagesOf($name) !== []) {
                continue;
            }
            $this->composer->remove($bin, [$name], false);
            $this->composer->remove($bin, [$name], true);
            if (!$this->composer->update($bin, $allowInsecure, [$name])->ok() || isset(self::locked($this->path)[$name])) {
                $this->restoreComposerFiles();
                continue;
            }
            $this->io->writeln("  {$name} removed again: nothing in the app uses it any more.");
            $this->toReview = array_values(array_filter($this->toReview, static fn (string $n) => !str_starts_with($n, "{$name} ")));
            $this->commit("{$name} removed: nothing in the app uses it any more");
        }
    }

    /**
     * What a package leaves to another one from this major on (data/companions.json): Backpack 6 has no layout, login or
     * menu without a theme package.
     *
     * @return array<string, string> package => constraint
     */
    private function addCompanions(StepContext $context, string $bin, bool $allowInsecure): array
    {
        $added = [];
        foreach (json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/data/companions.json'), true) ?: [] as $package => $majors) {
            foreach (is_array($majors) ? $majors : [] as $major => ['require' => $name, 'unless' => $unless, 'why' => $why]) {
                $locked = self::locked($this->path);
                if (!$context->packageReachesMajor((string) $package, (int) $major) || array_intersect_key($locked, array_flip([$name, ...$unless])) !== []) {
                    continue;
                }
                $json = (string) file_get_contents("{$this->path}/composer.json");
                $this->composer->require($bin, [$name => '*'], false);
                if (!$this->composer->update($bin, $allowInsecure, [$name])->ok() || ($now = self::locked($this->path)[$name] ?? null) === null) {
                    file_put_contents("{$this->path}/composer.json", $json);
                    $this->toReview[] = "{$name} is missing and does not install: {$why}.";
                    continue;
                }
                $added[$name] = PackageCompatibility::caret($now);
                $this->composer->require($bin, [$name => $added[$name]], false);
                $this->composer->updateLockHash($bin);
                $this->io->writeln("  {$name} {$added[$name]}: {$why}.");
            }
        }

        return $added;
    }

    /** The code rules of a Laravel step, after its dependencies (idempotent: a resumed run applies them again). @return list<CodeRule> */
    private static function laravelRules(): array
    {
        return [new CarbonDiffInRule(), new CarbonFormatLocalizedRule(), new CarbonNumericStringsRule(), new CarbonWeekRule(), new DoctrineSchemaRule(), new PhpUnitAttributesRule(), new LaravelExcel4Rule(), new TranslationKeysRule(), new LaravelNineBuiltinMiddlewareRule(),
            new InterventionImageCacheRule(), new InterventionImageBindingRule(), new RawExpressionQueriesRule(), new PassportRoutesRule(), new PassportKeyPermissionsRule(), new PassportThirteenRule(), new PassportMiddlewareResponsesRule(), new PassportMigrationsRule(), new PassportGuardRule(), new FirstPartyMigrationsRule(), new CashierColumnsRule(), new DispatchNowRule(), new PackageNamespaceRule(), new ContractMethodsRule(),
            new BladeVueEventsRule(), new LoopLineBreaksRule(), new EmptyRouteParameterRule(), new RouteFragmentRule(), new JetstreamComponentsRule(), new JetstreamViewsRule(), new FilamentPanelRule(), new FilamentDefaultActionsRule(), new FilamentAppCodeRule(), new LivewireConfigRule(), new LivewireModelRule(), new LivewireAlpineRule(), new FilamentAssetsRule(), new LivewireSortableRule(), new LivewireRootRule(), new LivewireMethodNamesRule(), new LivewireIdRule(), new LivewirePropertiesRule(), new LarapexChartsRule(), new FlasherConfigRule(), new BackpackSixRule(), new LivewireEventsRule(), new CurrentPasswordValidationRule(), new PostgresSearchPathRule(), new ActivitylogFiveRule(), new PackageMigrationsRule(), new PublicPathBindingRule(), new UlidAndRedirectHomeRule(),
            new UnsignedFloatColumnsRule(), new OrderedUuidsRule(), new EagerLimitRule(), new PasswordRehashRule(), new LogoutOtherDevicesRule(), new BackupConfigRule(), new ArrayFirstLastRule(), new PaginationViewNamesRule(), new GuestRedirectRule(), new FlysystemThreeRule(), new TranslationLoadPathsRule(),
            new DomCrawlerBooleanAttributesRule(), new FormsInTableRowsRule(), new VendorReturnTypesRule(), new VendorMethodVisibilityRule(), new VendorPropertyTypesRule(), new VendorMethodParametersRule(), new RemovedProvidersRule(), new ConfigConstantsRule(), new MonologRecordRule(), new ModelBootObserversRule(), new AuthenticationRedirectRule(), new LocalDiskRootRule(), new ServedDisksRule()];
    }

    /**
     * The locked packages that require these, directly or through others, without the framework.
     *
     * @param list<string> $packages
     * @return list<string>
     */
    private static function requirersOf(string $path, array $packages): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $found = $packages;
        do {
            $count = count($found);
            foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
                if ($package['name'] !== 'laravel/framework' && !in_array($package['name'], $found, true) && array_intersect(array_keys($package['require'] ?? []), $found) !== []) {
                    $found[] = (string) $package['name'];
                }
            }
        } while (count($found) > $count);

        return array_values(array_diff($found, $packages));
    }

    /** What to do when a package has no release for a step's PHP: the older PHP the target Laravel also runs on, if any. */
    private function olderPhpToEndOn(UpgradeStep $step): string
    {
        $laravel = $this->laravelMajorNow();
        foreach ($this->state->steps as $planned) {
            $laravel = $planned->kind === UpgradeStep::LARAVEL ? max($laravel, (int) $planned->to) : $laravel;
        }
        foreach (array_reverse($this->catalog->phpSupportedBy($laravel)) as $php) {
            if (version_compare($php, $step->to, '<') && version_compare($php, $step->from, '>=') && ($this->catalog->php($php)['security_until'] ?? '9') > date('Y-m-d')) {
                return "End on PHP {$php}, which Laravel {$laravel} runs on and still gets security fixes: start again with --target-php={$php}.";
            }
        }

        return "Laravel {$laravel} needs a newer PHP than {$step->from}: replace or update the package that holds it back first.";
    }

    /** The first PHP after $from and before $to that the app's current Laravel supports, or null. */
    private function phpBetween(string $from, string $to): ?string
    {
        $supported = $this->catalog->phpSupportedBy($this->laravelMajorNow());
        usort($supported, 'version_compare');
        foreach ($supported as $php) {
            if (version_compare($php, $from, '>') && version_compare($php, $to, '<')) {
                return $php;
            }
        }

        return null;
    }

    private function phpStep(UpgradeStep $step, string $oldBin, string $newBin): void
    {
        $path = $this->path;
        $inspector = $this->inspector;
        $composer = $this->composer;
        $laravel = $this->target;
        $lockedBefore = self::locked($path);
        $this->settledHosts = [];
        $indirectBefore = PackageUsages::indirect($path);
        // The lock must install on both versions: deploy the code first, then switch PHP. Change as little as possible:
        // when the current lock already installs on the new PHP, no package moves at all.
        $this->extensionsFollowPhp($step->from, $step->to, $newBin);
        $this->appPhpFollows($step->to, $newBin);
        $composer->setPlatformPhp($newBin, $this->platformVersion($step->from));
        $hash = $composer->updateLockHash($newBin);
        // roave/security-advisories conflicts with every PHP patch that has known vulnerabilities, the old PHP included:
        // no lock that keeps it installs on both ends (or on a catalog patch older than its list). Composer itself
        // blocks vulnerable packages, so it leaves for the upgrade and is required again at the end.
        if (!$hash->ok() && preg_match('/roave\/security-advisories(?: \S+)? conflicts with php/', preg_replace('/\s+/', ' ', $hash->output . ' ' . $hash->errorOutput))) {
            $roave = self::requiredIn($path, 'roave/security-advisories');
            if ($roave !== null) {
                $composer->remove($newBin, ['roave/security-advisories'], $roave['dev']);
                // A partial update of the removed package takes it out of the lock; --lock alone keeps it as locked.
                $hash = $composer->update($newBin, false, ['roave/security-advisories']);
                $this->toReview[] = "roave/security-advisories was removed: it refuses PHP {$step->from} (known vulnerabilities), so no lock with it installs on both versions. Composer blocks vulnerable releases itself; once servers run a patched PHP {$step->to}, require it again: composer require --dev roave/security-advisories:{$roave['constraint']}.";
            }
        }
        if (!$hash->ok()) {
            $this->restoreComposerFiles();
            throw new UpgradeFailed("composer update --lock failed (composer.json restored):\n" . $hash->tail());
        }
        // A major gains support for newer PHP versions in its later releases (Laravel 8.25 turns PHP 8.1's deprecations
        // into exceptions; later 8.x releases do not): first the newest release of the framework's current major.
        $frameworkBefore = $lockedBefore['laravel/framework'] ?? null;
        $only = [];
        if ($frameworkBefore !== null) {
            $latest = $composer->update($newBin, false, ['laravel/framework']);
            $frameworkNow = self::locked($path)['laravel/framework'] ?? null;
            // Only releases Composer blocks for vulnerabilities would run on the new PHP: the step joins the next major.
            if (!$latest->ok() && $this->acceptsInLastStep($latest->output . ' ' . $latest->errorOutput, $newBin)) {
                $latest = $composer->update($newBin, false, ['laravel/framework']);
                $frameworkNow = self::locked($path)['laravel/framework'] ?? null;
            }
            if (!$latest->ok() && str_contains($latest->output . $latest->errorOutput, 'affected by security advisories')) {
                $this->restoreComposerFiles();
                throw new MergePhpStep("The newest Laravel {$frameworkBefore} release for PHP {$step->to} needs dependencies blocked for vulnerabilities:\n" . $latest->tail(15));
            }
            // A development branch is no release: with minimum-stability dev, Composer 2.9 falls back on 8.x-dev when every
            // 8.x release is blocked for vulnerabilities (seen on BookStack). Treated like the block itself.
            if ($latest->ok() && $frameworkNow !== null && self::isDevelopment($frameworkNow) && !self::isDevelopment((string) $frameworkBefore)) {
                $this->restoreComposerFiles();
                throw new MergePhpStep("The newest Laravel {$frameworkBefore} for PHP {$step->to} would be the development branch {$frameworkNow}: its releases are blocked for vulnerabilities.");
            }
            // A failed update writes nothing: the step goes on with the lock as it is.
            if ($latest->ok() && $frameworkNow !== $frameworkBefore) {
                $this->io->writeln("  laravel/framework {$frameworkBefore} → {$frameworkNow}: the newest release of its major, for PHP {$step->to} support.");
                $only[] = 'laravel/framework';
            }
        }
        $moved = [];
        $withRequirers = false;
        for ($attempt = 0; ; $attempt++) {
            $failing = self::platformFailures($composer->checkPlatformReqs($newBin));
            if ($failing === []) {
                break;
            }
            if ($attempt === 0) {
                // First try newer releases of just the blocking packages, within the current constraints.
                $only = array_values(array_filter($failing, static fn (string $p) => str_contains($p, '/')));
            } elseif (!$withRequirers && ($requirers = array_values(array_diff(self::requirersOf($path, $failing), $only))) !== []) {
                // Then with what holds them back, still within the constraints: a newer patch of a package the app does not
                // require itself accepts the next major (php-svg-lib 1.0.1: php-css-parser 9, the first for PHP 8.5).
                $withRequirers = true;
                $only = [...$only, ...$requirers];
                $attempt = 0;
            } elseif ($attempt === 1 || ($attempt < 6 && array_diff($failing, $moved) !== [] && $this->bumpsUnblocking($inspector->inspect($path), array_values(array_diff($failing, $moved)), $laravel, $step->to) !== [])) {
                // Composer names the next package only once the one before is out of the way.
                $bumps = $this->bumpsUnblocking($inspector->inspect($path), array_values(array_diff($failing, $moved)), $laravel, $step->to);
                $moved = [...$moved, ...$failing];
                if ($bumps === []) {
                    // Each release of some packages runs on two or three PHP versions only (lcobucci/clock, openspout):
                    // none covers both ends, but one does for each half of the way.
                    if (($middle = $this->phpBetween($step->from, $step->to)) !== null) {
                        $this->restoreComposerFiles();
                        throw new SplitPhpStep($middle);
                    }
                    $this->restoreComposerFiles();
                    throw new UpgradeFailed("These packages do not allow PHP {$step->to} and no newer release of the package requiring them fixes it: " . implode(', ', $failing)
                        . ".\n" . $this->olderPhpToEndOn($step));
                }
                $this->io->writeln('Not ready for PHP ' . $step->to . ': ' . implode(', ', $failing) . '. Moving ' . self::describe($bumps) . '.');
                foreach (self::splitByDev($inspector->inspect($path), $bumps) as $dev => $constraints) {
                    $composer->require($newBin, $constraints, (bool) $dev);
                }
                $forks = self::widenForksFor($path, $bumps);
                foreach ($forks as $fork) {
                    $this->io->writeln("  {$fork}: local fork now accepts " . self::describe($bumps) . '.');
                }
                $only = [...$only, ...array_keys($bumps), ...$forks];
            } else {
                if (($middle = $this->phpBetween($step->from, $step->to)) !== null) {
                    $this->restoreComposerFiles();
                    throw new SplitPhpStep($middle);
                }
                $owners = [];
                $indirect = $inspector->inspect($path)->indirectPhpConstraints;
                foreach ($failing as $package) {
                    $by = $indirect[$package]['requiredBy'] ?? [];
                    $owners[] = $package . ($by !== [] ? ' (required by ' . implode(', ', $by) . ')' : '');
                }
                $this->restoreComposerFiles();
                throw new UpgradeFailed("These packages have no release for PHP {$step->to} that the app's other packages accept: " . implode(', ', $owners)
                    . ".\nGo on with the PHP you have, if the target Laravel runs on it: start again with --target-php={$step->from}. Or move the package that requires them to a newer major first.");
            }
            $result = $composer->update($newBin, false, $only);
            if (!$result->ok() && $this->acceptsInLastStep($result->output . ' ' . $result->errorOutput, $newBin)) {
                $result = $composer->update($newBin, false, $only);
            }
            if (!$result->ok()) {
                $this->restoreComposerFiles();
                // A release that works on the new PHP may need more than the old one (Laravel Excel 4 needs 8.3,
                // PhpSpreadsheet 1.x refuses 8.5): no lock installs on both ends, so the step goes through that PHP.
                if (str_contains($result->output . $result->errorOutput, 'affected by security advisories')) {
                    throw new MergePhpStep("No secure set of dependencies runs Laravel on PHP {$step->to} before the next Laravel major:\n" . $result->tail(20));
                }
                $needed = self::phpNeededBy($result->output . $result->errorOutput);
                if ($needed !== null && version_compare($needed, $step->from, '>') && version_compare($needed, $step->to, '<')) {
                    throw new SplitPhpStep($needed);
                }
                // The newer major that runs on the new PHP does not fit yet (Filament 5 under Laravel 12): half of the way
                // may need none (openspout 4.2x up to PHP 8.4, 4.32 from 8.3).
                if (str_contains($result->output . $result->errorOutput, 'could not be resolved to an installable set') && ($middle = $this->phpBetween($step->from, $step->to)) !== null) {
                    throw new SplitPhpStep($middle);
                }
                throw new UpgradeFailed("Composer could not resolve the dependencies for PHP {$step->from}–{$step->to}:\n" . $result->tail(30));
            }
        }
        $old = self::platformFailures($composer->checkPlatformReqs($oldBin));
        if ($old !== []) {
            $this->restoreComposerFiles();
            throw new UpgradeFailed("The lock no longer installs on PHP {$step->from}: " . implode(', ', $old));
        }
        $this->keepUsedPackages($indirectBefore, $newBin, false);
        $this->reviewDevelopmentBranches($lockedBefore, self::locked($path));
        $this->commit("{$step->label()}: dependencies valid on PHP {$step->from} to {$step->to}");
        $this->notes = array_values(array_filter($this->notes, static fn (string $n) => !str_starts_with($n, 'composer.json config.platform.php is ')));
        $this->notes[] = 'composer.json config.platform.php is ' . $this->platformVersion($step->from) . ", so the lock installs on PHP {$step->from} to {$step->to}. Raise it once every server runs PHP {$step->to}.";

        $context = new StepContext($step, [], $step->from, $step->to, $lockedBefore, self::locked($path), $newBin);
        $this->applyRules([new PdoMysqlConstantsRule(), new PhpEightSixRule(), new ArrayFirstLastRule(), new LaravelExcel4Rule(), new PhpUnitAttributesRule(), new FormsInTableRowsRule(), new VendorReturnTypesRule(), new VendorMethodVisibilityRule(), new VendorMethodParametersRule()], $context);
        $this->applyRector($step, $newBin);
        $this->vendorDeprecations($step, $newBin);
    }

    /**
     * Extensions that come with PHP have its version: a constraint on them like "^7.4" names the old PHP, and would stop
     * every install on the new one. The app's own "php" constraint says which versions it runs on.
     */
    private function extensionsFollowPhp(string $from, string $to, string $bin): void
    {
        $json = json_decode((string) @file_get_contents("{$this->path}/composer.json"), true) ?: [];
        foreach (['require' => false, 'require-dev' => true] as $section => $dev) {
            $held = self::extensionsHeldTo($json[$section] ?? [], $from, $to);
            if ($held === []) {
                continue;
            }
            $this->composer->require($bin, array_fill_keys($held, '*'), $dev);
            $this->io->writeln('  ' . implode(', ', $held) . ": any version (they come with PHP, and asked for PHP {$from}'s).");
        }
    }

    /**
     * The app's own "php" that names one minor only ("8.3.*", "~8.3.0") refuses the PHP the owner asked for: it accepts
     * that one too, keeping what it said.
     */
    private function appPhpFollows(string $to, string $bin): void
    {
        $constraint = (string) (json_decode((string) @file_get_contents("{$this->path}/composer.json"), true)['require']['php'] ?? '');
        try {
            if ($constraint === '' || \Composer\Semver\Semver::satisfies("{$to}.0", $constraint)) {
                return;
            }
        } catch (\UnexpectedValueException) {
            return;
        }
        $this->composer->require($bin, ['php' => "{$constraint} || ~{$to}.0"], false);
        $this->io->writeln("  php {$constraint} || ~{$to}.0: the app's own constraint now accepts PHP {$to}.");
    }

    /**
     * @param array<string, string> $require
     * @return list<string> the extensions whose constraint accepts the old PHP's version and not the new one's
     */
    private static function extensionsHeldTo(array $require, string $from, string $to): array
    {
        $parser = new \Composer\Semver\VersionParser();
        $held = [];
        foreach ($require as $name => $constraint) {
            if (!str_starts_with((string) $name, 'ext-') || version_compare($from, $to, '>=')) {
                continue;
            }
            try {
                $wanted = $parser->parseConstraints((string) $constraint);
                if (\Composer\Semver\Intervals::haveIntersections($wanted, $parser->parseConstraints("{$from}.*"))
                    && !\Composer\Semver\Intervals::isSubsetOf($parser->parseConstraints("{$to}.*"), $wanted)) {
                    $held[] = (string) $name;
                }
            } catch (\UnexpectedValueException) {
                continue;
            }
        }

        return $held;
    }

    /**
     * A package the app uses without requiring it, because another one brought it, and that this update took away: the app
     * requires it itself from now on, in the major it had when that one still installs.
     *
     * @param array<string, array{version: string, dev: bool, namespaces: list<string>}> $before
     * @return array<string, string> package => constraint
     */
    private function keepUsedPackages(array $before, string $bin, bool $allowInsecure): array
    {
        $kept = [];
        foreach (PackageUsages::lost($this->path, $before) as $name => $files) {
            $where = implode(', ', array_slice($files, 0, 4)) . (count($files) > 4 ? ', …' : '');
            $json = (string) file_get_contents("{$this->path}/composer.json");
            foreach (['^' . implode('.', array_slice(explode('.', $before[$name]['version']), 0, 2)), '*'] as $constraint) {
                if (!preg_match('/^(?:\^\d+(?:\.\d+)?|\*)$/', $constraint)) {
                    continue; // a development branch
                }
                $this->composer->require($bin, [$name => $constraint], $before[$name]['dev']);
                if ($this->composer->update($bin, $allowInsecure, [$name])->ok() && ($now = self::locked($this->path)[$name] ?? null) !== null) {
                    $kept[$name] = $constraint === '*' ? PackageCompatibility::caret($now) : $constraint;
                    break;
                }
                file_put_contents("{$this->path}/composer.json", $json);
            }
            if (!isset($kept[$name])) {
                $this->toReview[] = "{$name} is no longer installed: it came with another package, whose new version does not need it, and no release of it installs now. The app uses it in {$where}.";
                continue;
            }
            if ($kept[$name] !== $constraint) {
                $this->composer->require($bin, [$name => $kept[$name]], $before[$name]['dev']);
                $this->composer->updateLockHash($bin);
            }
            $this->io->writeln("  {$name} {$kept[$name]}: the app uses it, and the package that brought it no longer does.");
            $this->toReview[] = "{$name} {$kept[$name]} is now required by the app itself: it came with another package, whose new version does not need it, and the app uses it in {$where}. Remove it if those files are leftovers.";
        }

        return $kept;
    }

    /**
     * Renamed, abandoned or merged-into-the-framework packages (data/replacements.json): removed from composer.json,
     * their successor required at its newest major compatible with the target.
     *
     * @return array{list<PackageReplacement>, array{require: array<string, string>, dev: array<string, string>}}
     */
    private function replacementsFor(Project $project, int $major, string $php, string $bin): array
    {
        $replacing = PackageReplacement::forStep(array_keys($project->dependencies), $major, own: $project->localPackages);
        $constraints = ['require' => [], 'dev' => []];
        foreach ($replacing as $r) {
            $dev = $project->dependencies[$r->package]->dev;
            $this->composer->remove($bin, [$r->package], $dev);
            $this->io->writeln('  ' . $r->describe());
            if ($r->replacement === null || isset($project->dependencies[$r->replacement])) {
                continue;
            }
            $verdict = $this->compatibility->check([$r->replacement => new Dependency($r->replacement, '*', null, $dev)], $major, $php)[$r->replacement] ?? null;
            if ($verdict === null || $verdict->bestVersion === null) {
                throw new UpgradeFailed("{$r->package} must be replaced by {$r->replacement}, which has no release for Laravel {$major} on PHP {$php}: {$verdict?->note}");
            }
            $constraints[$dev ? 'dev' : 'require'][$r->replacement] = PackageCompatibility::caret($verdict->bestVersion);
        }

        return [$replacing, $constraints];
    }

    /**
     * Stand-ins (data/replacements.json, dropIn) for abandoned packages the app has only through others, where Composer
     * stops at them. Each is tried once: when it does not help, the loop goes on as without it.
     *
     * @param array<string, string> $lockedBefore
     * @return array<string, array{string, bool, string}> package => [constraint, for development only, the package it stands in for]
     */
    private function standInsFor(string $flat, array $lockedBefore, Project $project, int $major, string $php): array
    {
        $found = [];
        foreach (PackageReplacement::dropInsFor($flat, $lockedBefore, array_keys($project->dependencies), $major) as $r) {
            if (isset($this->standInsTried["{$major} {$r->package}"])) {
                continue;
            }
            $this->standInsTried["{$major} {$r->package}"] = true;
            $dev = PackageUsages::indirect($this->path)[$r->package]['dev'] ?? false;
            $release = $this->compatibility->check([$r->replacement => new Dependency($r->replacement, '*', null, $dev)], $major, $php)[$r->replacement]->latestCompatible ?? null;
            if ($release === null) {
                continue;
            }
            $constraint = PackageCompatibility::caret($release);
            $found[$r->replacement] = [$constraint, $dev, $r->package];
            $this->io->writeln("  {$r->replacement} {$constraint}: stands in for {$r->package}, which other packages need and Laravel {$major} does not install.");
            $note = "{$r->replacement} is now required by the app, in place of {$r->package}, which came through another package: {$r->why}.";
            if (!in_array($note, $this->toReview, true)) {
                $this->toReview[] = $note;
            }
        }

        return $found;
    }

    /** A stand-in nobody needs in the end (the package that asked for the old one moved on after all) goes again. */
    private function dropIdleStandIn(string $name, string $for, string $bin, bool $allowInsecure): bool
    {
        if (self::requirersOf($this->path, [$name, $for]) !== [] || $this->usagesOf($name) !== []) {
            return false;
        }
        $before = array_map(fn (string $f) => (string) file_get_contents("{$this->path}/{$f}"), ['composer.json' => 'composer.json', 'composer.lock' => 'composer.lock']);
        $this->composer->remove($bin, [$name], false);
        $this->composer->remove($bin, [$name], true);
        if (!$this->composer->update($bin, $allowInsecure, [$name])->ok()) {
            foreach ($before as $file => $content) {
                file_put_contents("{$this->path}/{$file}", $content);
            }

            return false;
        }
        $this->io->writeln("  {$name} removed again: nothing needs it any more.");
        $this->toReview = array_values(array_filter($this->toReview, static fn (string $n) => !str_starts_with($n, "{$name} is now required")));

        return true;
    }

    /** Notes about something a person, or the agent, has fixed since they were written. */
    private function dropSettledNotes(): void
    {
        $this->notes = array_values(array_filter($this->notes, fn (string $n) => !preg_match('/^\[forms-in-table-rows\] (\S+\.blade\.php):\d+: /', $n, $m)
            || FormsInTableRowsRule::misplaced((string) @file_get_contents("{$this->path}/{$m[1]}")) !== []));
    }

    /**
     * Direct requirements whose chosen major only pulls in releases blocked for security advisories ("Root
     * composer.json requires X ^2.2 -> … these were not loaded, because they are affected by security advisories"),
     * with the newest compatible major to move them to.
     *
     * @param array<string, string> $chosen constraints set for this step
     * @return array<string, string>
     */
    private function securityBumps(Project $project, string $output, int $laravel, string $php, array $chosen): array
    {
        $candidates = [];
        $asked = [];
        foreach (preg_split('/^\s*Problem \d+\s*$/m', $output) ?: [] as $problem) {
            // Any direct requirement in a problem: its chosen major does not fit (only releases blocked for
            // vulnerabilities, or a conflict with the new major's dependencies, like doctrine/dbal 2 under Laravel 12).
            preg_match_all('/Root composer\.json requires (\S+) ([^\s,]+)/', $problem, $all, PREG_SET_ORDER);
            // A new dependency needs a newer major of one of the app's own requirements (Cashier 16 needs
            // moneyphp/money 4, the app requires ^3.1): "found moneyphp/money[…] but it conflicts with your root composer.json require".
            preg_match_all('/found (\S+?)\[[^\]]*\] but it conflicts with your root composer\.json require/', (string) preg_replace('/\s+/', ' ', $problem), $conflicting, PREG_SET_ORDER);
            foreach ([...$all, ...$conflicting] as $m) {
                // Symfony components follow the framework's Symfony major (constraintsFor), not their newest one. A package
                // kept as a local fork stays at the version that was forked: no other one can install beside it.
                if (isset($project->dependencies[$m[1]]) && !is_dir("{$project->path}/packages/{$m[1]}") && !in_array($m[1], ['laravel/framework', 'phpunit/phpunit'], true) && !str_starts_with($m[1], 'ext-') && !$this->followsSymfony($m[1])) {
                    $candidates[$m[1]] = $project->dependencies[$m[1]];
                    $asked[$m[1]] = [...$asked[$m[1]] ?? [], ...self::constraintsAsked((string) preg_replace('/\s+/', ' ', $problem), $m[1])];
                }
            }
        }
        $bumps = [];
        foreach ($candidates === [] ? [] : $this->compatibility->check($candidates, $laravel, $php) as $name => $verdict) {
            $latest = $verdict->latestCompatible;
            $current = $chosen[$name] ?? $verdict->dependency->constraint;
            // Its newest major may be too new for the package that asks for it (Cashier 16 takes stripe-php up to 21, not 24).
            $latest = $latest === null ? null : self::noNewerThanAsked($latest, $asked[$name] ?? []);
            if ($latest !== null && ($bump = self::newerMajor($current, $latest)) !== null) {
                $bumps[$name] = $bump;
            }
        }
        // The newest major of one package is no reason to move the others: a lower one may leave them where they are.
        $constraints = array_map(static fn (Dependency $d) => $d->constraint, $project->dependencies);
        foreach ($bumps as $name => $bump) {
            $current = $chosen[$name] ?? $project->dependencies[$name]->constraint;
            $nearer = $this->compatibility->nearerMajor($name, $current, ltrim($bump, '^'), $laravel, $php, $bumps + $chosen + $constraints);
            if ($nearer !== null && ($bump = self::newerMajor($current, $nearer)) !== null) {
                $bumps[$name] = $bump;
            }
        }
        if ($bumps === []) {
            return [];
        }
        // The major a package was kept at has only vulnerable releases, or needs some: it goes on to the next ones after all.
        $flat = (string) preg_replace('/\s+/', ' ', $output);
        $this->settledHosts = array_diff_key($this->settledHosts, array_flip(self::settledButVulnerable($flat, $this->settledHosts)));
        // Nor may it leave behind a plugin that stops one major before (Filament 4 when a plugin has nothing for Filament 5).
        [$bumps, $settled] = $this->compatibility->withinReach($bumps, $project->upgradablePackages(), $chosen + $constraints, $this->settledHosts, $laravel, $php);
        foreach (array_diff_key($settled, $this->settledHosts) as $host => $constraint) {
            $this->toReview[] = "{$host} goes to {$constraint}, not to its newest major: a package of the app has no release for that one yet.";
        }
        $this->settledHosts = $settled;

        return $bumps;
    }

    /**
     * The packages kept at a major that Composer refuses for vulnerabilities: their own at that major, or those of what they
     * require there. An advisory on another major of theirs, asked for by someone else, is no reason to move them.
     *
     * @param array<string, string> $settled package => constraint
     * @return list<string>
     */
    private static function settledButVulnerable(string $flat, array $settled): array
    {
        $refused = 'found [^ \[]+\[[^\]]*\] but these were not loaded, because they are affected by security advisories';
        $found = [];
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            foreach ($settled as $host => $constraint) {
                $asked = 'Root composer\.json requires ' . preg_quote("{$host} {$constraint}", '#');
                if (preg_match("#{$asked}, {$refused}#", $problem)
                    || (preg_match("#{$asked}[ ,]#", $problem) && preg_match('#- ' . preg_quote($host, '#') . "(?:\\[[^\\]]*\\]| v?[0-9][^ ]*) requires? (?:(?! -> ).)+ -> {$refused}#", $problem))) {
                    $found[] = $host;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** @return array{array<string, string>, array<string, string>} constraints for require and require-dev */
    private function constraintsFor(Project $project, int $major, string $php, string $bin): array
    {
        $composerJson = json_decode((string) file_get_contents("{$project->path}/composer.json"), true);
        $composerJson = ['require' => LocalModules::requirements($project->path), 'require-dev' => LocalModules::requirements($project->path, dev: true)] + $composerJson;
        $require = ['laravel/framework' => "^{$major}.0"];
        $dev = [];

        // composer.json must not claim support for a PHP the new major refuses.
        $minPhp = $this->catalog->phpSupportedBy($major)[0];
        $lowest = (new UpgradePlanner($this->catalog))->assumedPhp($project->phpConstraint);
        if ($lowest === null || version_compare($lowest, $minPhp, '<')) {
            $require['php'] = "^{$minPhp}";
        }

        foreach ($project->frameworkParts() as $name => $part) {
            if (!\Composer\Semver\Semver::satisfies("{$major}.999.0", $part->constraint)) {
                $part->dev ? $dev[$name] = "^{$major}.0" : $require[$name] = "^{$major}.0";
            }
        }

        // Named so nothing below reuses the variable: it must hold for every package of the loop.
        $replacements = PackageReplacement::all();
        $undecided = [];
        foreach ($this->compatibility->check($project->upgradablePackages(), $major, $php) as $name => $verdict) {
            // Abandoned, and its authors name the successor on Packagist: take it, as for data/replacements.json —
            // unless the data says that successor is not a drop-in (laravelcollective/html → spatie/laravel-html), or the app
            // uses the package and the successor has other namespaces: its code would look for classes that are gone.
            $ownReplacement = $replacements[$name] ?? null; // decided in the data: kept, or replaced from a later major on
            $abandonedButWorks = $verdict->status === PackageVerdict::ABANDONED && !$verdict->hasNoRelease();
            $noted = false;
            if (in_array($verdict->status, [PackageVerdict::ABANDONED, PackageVerdict::BLOCKED], true) && $ownReplacement === null && preg_match('/suggested replacement: ([a-z0-9_-]+(?:\.[a-z0-9_-]+)*\/[a-z0-9_-]+(?:\.[a-z0-9_-]+)*)/', $verdict->note, $m)
                && !isset($project->dependencies[$m[1]])) {
                $successor = $m[1];
                $isDev = $verdict->dependency->dev;
                $found = $this->compatibility->check([$successor => new Dependency($successor, '*', null, $isDev)], $major, $php)[$successor] ?? null;
                if ($found !== null && $found->bestVersion !== null && ($uses = $this->usagesOf($name)) !== [] && !$this->sameApi($name, $successor)) {
                    // Abandoned is not broken: with a release for this Laravel the package stays. Without one, it is a decision.
                    if ($noted = $abandonedButWorks) {
                        $this->toReview[] = "{$name} is abandoned but still has a release for Laravel {$major}, so it stays. Its authors name {$successor}, which has another API: moving to it means rewriting " . count($uses) . ' file(s) (' . implode(', ', array_slice($uses, 0, 3)) . (count($uses) > 3 ? '…' : '') . ').';
                    }
                } elseif ($found !== null && $found->bestVersion !== null) {
                    $this->composer->remove($bin, [$name], $isDev);
                    $constraint = PackageCompatibility::caret($found->bestVersion);
                    $isDev ? $dev[$successor] = $constraint : $require[$successor] = $constraint;
                    $this->io->writeln("  {$name} → {$successor} {$constraint} (abandoned; its authors name it as the successor)");
                    $this->toReview[] = "{$name} was abandoned and replaced by {$successor} {$constraint}, the successor named on Packagist: check what the app uses from it (namespaces, configuration).";
                    continue;
                }
            }
            if ($abandonedButWorks && !$noted) {
                $this->toReview[] = "{$name} is abandoned but still has a release for Laravel {$major}, so it stays" . ($ownReplacement?->keep ? " ({$ownReplacement->why})." : '. Plan to replace it: a later Laravel may have none.');
            }
            if ($verdict->hasNoRelease()) {
                // How far the app can go with it: a target the package supports is part of the choice.
                $reachable = null;
                // Majors the plan skips have no secure release: stopping there is no way out.
                $insecure = array_map('intval', $this->state?->steps[$this->state->done]->via ?? []);
                foreach (range($major - 1, max(5, $project->laravelMajor + 1)) as $lower) {
                    if ($lower <= $project->laravelMajor || in_array($lower, $insecure, true)) {
                        continue;
                    }
                    $atLower = $this->compatibility->check([$name => $verdict->dependency], $lower, $php)[$name] ?? null;
                    if ($atLower !== null && !$atLower->hasNoRelease()) {
                        $reachable = $lower;
                        break;
                    }
                }
                $installed = isset(self::locked($project->path)[$name]) && is_dir("{$project->path}/vendor/{$name}");
                $successor = null;
                if (preg_match('/suggested replacement: ([a-z0-9_.-]+\/[a-z0-9_.-]+)/', $verdict->note, $sm)) {
                    $candidate = rtrim($sm[1], '.');
                    $found = $this->compatibility->check([$candidate => new Dependency($candidate, '*', null, $verdict->dependency->dev)], $major, $php)[$candidate] ?? null;
                    if ($found !== null && $found->bestVersion !== null) {
                        $successor = [$candidate, PackageCompatibility::caret($found->bestVersion)];
                    }
                }
                // Every package decision of the step is shown at once, not one per run.
                try {
                    $option = $this->decide($this->decisions->forBlocked($name) ?? $this->decisions->blockedPackage($name, $verdict->note, $major, $installed, $this->usagesOf($name), $reachable, $successor, PackageUsages::loadsItself($this->path, $name)));
                } catch (NeedsDecision $pending) {
                    $undecided = [...$undecided, ...$pending->decisions];
                    continue;
                }
                foreach ($option->actions as $action) {
                    $this->runAction($action, $project, $major, $bin, $require, $dev);
                }
                continue;
            }
            if ($verdict->status === PackageVerdict::UNKNOWN) {
                $this->notes[] = "{$name}: {$verdict->note}";
            }
            if ($verdict->suggestedConstraint !== null) {
                // A known choice (data/decisions.json) the bump would make on the owner's behalf: ask it.
                if ($verdict->dependency->installed !== null && ($bumpDecision = $this->decisions->forBump($name, $verdict->dependency->installed, $verdict->suggestedConstraint)) !== null) {
                    try {
                        $option = $this->decide($bumpDecision);
                    } catch (NeedsDecision $pending) {
                        $undecided = [...$undecided, ...$pending->decisions];
                        continue;
                    }
                    $hasRequire = false;
                    foreach ($option->actions as $action) {
                        if ($action[0] === 'agent') {
                            $this->agentHints[] = $action[1];
                        }
                        $hasRequire = $hasRequire || $action[0] === 'require';
                    }
                    if (!$hasRequire) {
                        continue; // staying on the installed major: its constraint is left as it is
                    }
                }
                $verdict->dependency->dev ? $dev[$name] = $verdict->suggestedConstraint : $require[$name] = $verdict->suggestedConstraint;
            }
        }
        if ($undecided !== []) {
            throw new NeedsDecision(...$undecided);
        }
        // Symfony components the app requires itself follow the framework's Symfony major (Packagist cannot tell:
        // they do not depend on Laravel). Laravel 12 runs on Symfony 7, so symfony/translation ^5 becomes ^7.0.
        if (($symfony = $this->skeleton['_symfony'][(string) $major] ?? null) !== null) {
            $lowest = '^' . ltrim(explode('||', $symfony)[0], " ^");
            foreach (['require' => false, 'require-dev' => true] as $section => $isDev) {
                foreach ($composerJson[$section] ?? [] as $name => $constraint) {
                    if ($this->followsSymfony($name) && !preg_match('/\^' . preg_quote(ltrim(explode('.', $lowest)[0], '^'), '/') . '\b/', (string) $constraint)) {
                        $isDev ? $dev[$name] = $lowest : $require[$name] = $lowest;
                    }
                }
            }
        }
        // Symfony Flex limits every Symfony component by itself ("extra.symfony.require": "^6.0"), in silence.
        $flex = $composerJson['extra']['symfony']['require'] ?? null;
        if ($symfony !== null && is_string($flex) && $flex !== $symfony) {
            $this->composer->setSymfonyRequire($bin, $symfony);
            $this->io->writeln("  extra.symfony.require {$flex} → {$symfony} (Symfony Flex: the components Laravel {$major} runs on)");
        }
        // The skeleton's tool versions win: they also agree with each other (collision ↔ phpunit).
        foreach ($this->skeleton[(string) $major] ?? [] as $name => $constraint) {
            if (isset($composerJson['require'][$name])) {
                $require[$name] = $constraint;
            } elseif (isset($composerJson['require-dev'][$name])) {
                $dev[$name] = $constraint;
            }
        }
        $this->followHosts($project, $composerJson, $major, $php, $require, $dev);
        if (($helpers = LegacyHelpers::neededBy($project->path, $composerJson, self::locked($project->path))) !== [] && !isset($require['laravel/helpers'])) {
            $found = $this->compatibility->check(['laravel/helpers' => new Dependency('laravel/helpers', '*', null, false)], $major, $php)['laravel/helpers'] ?? null;
            if ($found !== null && $found->bestVersion !== null) {
                $require['laravel/helpers'] = PackageCompatibility::caret($found->bestVersion);
                $this->io->writeln("  laravel/helpers {$require['laravel/helpers']}: the app calls " . implode(', ', array_slice($helpers, 0, 3)) . ' and had it only through another package.');
                $this->toReview[] = 'laravel/helpers is now required by the app itself: its code calls ' . implode(', ', $helpers) . ', and it was installed only because another package asked for it.';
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
     * A bump taken only because the older releases are vulnerable, to one that wants another major of a package this step
     * has just placed. The option chosen, or null when there is no such bump (or the owner wants to follow it).
     *
     * @param array<string, string> $bumps
     * @param array<string, string> $chosen
     * @param list<string> $decidedHere
     */
    private function secureNeedsNewerHost(Project $project, string $flat, array $bumps, array $chosen, int $next, string $php, array &$decidedHere): ?DecisionOption
    {
        $parser = new \Composer\Semver\VersionParser();
        foreach ($bumps as $name => $constraint) {
            $installed = self::locked($this->path)[$name] ?? null;
            if ($installed === null || in_array("advisories-{$name}", $decidedHere, true)
                || !preg_match('#Root composer\.json requires ' . preg_quote($name, '#') . ' [^\[]*?found ' . preg_quote($name, '#') . '\[[^\]]*\] but these were not loaded, because they are affected by security advisories \(([^)]*)\)#', $flat, $m)
                || !preg_match_all('/"([A-Z0-9][\w-]+)"/', $m[1], $ids)) {
                continue;
            }
            $release = $this->compatibility->check([$name => new Dependency($name, $constraint, null, false)], $next, $php)[$name]->bestVersion ?? null;
            foreach ($release === null ? [] : $this->compatibility->requiresOf($name, $release) as $host => $needed) {
                if (!isset($chosen[$host], $project->dependencies[$host]) || $host === 'laravel/framework') {
                    continue;
                }
                try {
                    if (\Composer\Semver\Intervals::haveIntersections($parser->parseConstraints($needed), $parser->parseConstraints($chosen[$host]))) {
                        continue;
                    }
                } catch (\UnexpectedValueException) {
                    continue;
                }
                $decidedHere[] = "advisories-{$name}";
                $recent = $this->compatibility->onlyRecentAdvisories($name, $chosen[$name] ?? $project->dependencies[$name]->constraint, $ids[1]);
                $option = $this->decide($this->decisions->secureNeedsNewerHost($name, $installed, $ids[1], $release, $host, $chosen[$host], $needed, $this->usagesOf($name),
                    $recent === null ? null : $this->decisions->recentAdvisory($name, $chosen[$name] ?? $project->dependencies[$name]->constraint, $recent, null, $installed)));
                if ($option->actions !== []) {
                    return $option;
                }
            }
        }

        return null;
    }

    /**
     * The plugins of the packages this step takes to another major go along, to the major made for it.
     *
     * @param array<string, mixed> $composerJson
     * @param array<string, string> $require
     * @param array<string, string> $dev
     */
    private function followHosts(Project $project, array $composerJson, int $major, string $php, array &$require, array &$dev): void
    {
        $own = $this->skeleton[(string) $major] ?? [];
        $now = ($composerJson['require'] ?? []) + ($composerJson['require-dev'] ?? []);
        // Twice: a plugin that moved may have plugins of its own (filament → shield → …).
        for ($round = 0; $round < 2; ++$round) {
            $next = $require + $dev + $now;
            $moved = [];
            foreach ($require + $dev as $name => $constraint) {
                if (isset($now[$name]) && $name !== 'php' && $name !== 'laravel/framework' && !isset($own[$name]) && !str_starts_with($name, 'symfony/')
                    && preg_match('/^\^(\d+)/', $constraint, $new) && preg_match('/(\d+)/', (string) $now[$name], $old) && $new[1] !== $old[1]) {
                    $moved[$name] = $constraint;
                }
            }
            $changed = false;
            foreach ($this->compatibility->followers(array_diff_key($project->upgradablePackages(), $own), $next, $moved, $major, $php) as $name => $constraint) {
                $dependency = $project->dependencies[$name];
                if ($this->decisions->forBump($name, (string) $dependency->installed, $constraint) !== null) {
                    continue; // a known choice: asked when Composer needs it
                }
                $dependency->dev ? $dev[$name] = $constraint : $require[$name] = $constraint;
                $this->toReview[] = "{$name} moved to {$constraint}, its release for the new major of a package it extends. Read its upgrade notes.";
                $changed = true;
            }
            if (!$changed) {
                return;
            }
        }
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
            if (is_dir("{$project->path}/packages/{$name}")) {
                continue; // kept as a local fork: the copy in the app is the only release there is
            }
            if ($latest !== null && (int) $latest > (int) ltrim((string) $verdict->dependency->installed, 'v')) {
                $bumps[$name] = PackageCompatibility::caret($latest);
                $this->toReview[] = "{$name} moved to " . (int) $latest . '.x for PHP ' . $php . ': read its upgrade notes and check what the app uses from it.';
            } elseif ($latest !== null && in_array($name, $failing, true) && self::heldBelow((string) $verdict->dependency->constraint, $latest)) {
                // Held to one release ("4.6.0") or to a few, while a later one of the same major runs on this PHP.
                $bumps[$name] = PackageCompatibility::caret($latest);
                $this->toReview[] = "{$name} was held to {$verdict->dependency->constraint}, which does not run on PHP {$php}: now {$bumps[$name]}. If it was held for a reason, check it.";
            }
        }
        // What goes with them goes along: Pest's plugins ask for Pest's own major, and Psalm 7 for its Laravel plugin's next one.
        $companions = array_intersect_key($project->dependencies, array_flip(self::heldTo($project->path, $bumps)));
        foreach ($bumps as $name => $constraint) {
            $latest = $this->compatibility->check([$name => $project->dependencies[$name]], $laravel, $php)[$name]->latestCompatible ?? null;
            foreach ($latest === null ? [] : $this->compatibility->requiresOf($name, $latest) as $other => $wanted) {
                $mine = $project->dependencies[$other] ?? null;
                if ($mine !== null && !isset($bumps[$other]) && $mine->installed !== null && self::heldBelow($wanted, ltrim($mine->installed, 'v'))) {
                    $companions[$other] = $mine;
                }
            }
        }
        foreach ($companions === [] ? [] : $this->compatibility->check($companions, $laravel, $php) as $name => $verdict) {
            $latest = $verdict->latestCompatible;
            if (!isset($bumps[$name]) && $latest !== null && (int) $latest > (int) ltrim((string) $verdict->dependency->installed, 'v')) {
                $bumps[$name] = PackageCompatibility::caret($latest);
                $this->toReview[] = "{$name} moved to " . (int) $latest . '.x, with the package it belongs to.';
            }
        }

        return $bumps;
    }

    private static function heldBelow(string $constraint, string $version): bool
    {
        try {
            return !\Composer\Semver\Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /**
     * Locked packages that require one of these at an older major than it moves to.
     *
     * @param array<string, string> $bumps package => new constraint
     * @return list<string>
     */
    private static function heldTo(string $path, array $bumps): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $held = [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            foreach (array_intersect_key($bumps, (array) ($package['require'] ?? [])) as $name => $constraint) {
                try {
                    $parser = new \Composer\Semver\VersionParser();
                    if (!\Composer\Semver\Intervals::haveIntersections($parser->parseConstraints($constraint), $parser->parseConstraints((string) $package['require'][$name]))) {
                        $held[] = (string) $package['name'];
                    }
                } catch (\UnexpectedValueException) {
                    $held[] = (string) $package['name']; // "self.version": released together, so they move together
                }
            }
        }

        return array_values(array_unique($held));
    }

    /**
     * laravel-permission keeps the roles and permissions in the app's cache, in a shape of its own that changes with its
     * majors ("Undefined array key "alias"" on every page that checks one): emptied on the copy, and to empty on the servers.
     */
    private function resetPermissionCache(StepContext $context, string $bin): void
    {
        foreach ([5, 6, 7] as $major) {
            if ($context->packageReachesMajor('spatie/laravel-permission', $major)) {
                $this->shell->run([$bin, 'artisan', 'permission:cache-reset', '--no-interaction'], $this->path, 120);
                $this->toReview[] = 'Run php artisan permission:cache-reset on every server with this deploy: laravel-permission cached its permissions in the old version\'s shape, and reading them fails.';

                return;
            }
        }
    }

    /**
     * laravel-backup 9 checks its configuration when the app starts, every artisan command included: without a sender
     * for its notification mails (MAIL_FROM_ADDRESS, null in Laravel 8's .env.example) nothing starts.
     */
    private function backupSender(StepContext $context): void
    {
        if ($context->packageReachesMajor('spatie/laravel-backup', 9)) {
            $this->toReview[] = 'laravel-backup 9 refuses to start without a sender for its mails: make sure MAIL_FROM_ADDRESS (or backup.notifications.mail.from.address) is set on every server, or no artisan command and no page works there.';
        }
    }

    /** What the official guides of the majors reached say to check, found in the app: listed for review, never blocking. */
    private function reviewGuide(StepContext $context): void
    {
        foreach ((new UpgradeGuide())->reviewIn($this->path, $context->majorsReached) as $line) {
            $this->toReview[] = $line;
        }
    }

    /**
     * A file that was PHP before a rule changed it and is not after it goes back as it was, and is listed for review.
     *
     * @param list<string> $files
     * @return list<string> the files the change stays in
     */
    private function withoutBrokenFiles(CodeRule $rule, array $files): array
    {
        $kept = [];
        foreach ($files as $file) {
            $absolute = "{$this->path}/{$file}";
            if (str_ends_with($file, '.php') && !str_ends_with($file, '.blade.php') && is_file($absolute) && SourceEdits::parse((string) file_get_contents($absolute)) === null) {
                $before = $this->shell->run(['git', 'show', "HEAD:./{$file}"], $this->path, 30);
                if ($before->ok() && SourceEdits::parse($before->output) !== null) {
                    file_put_contents($absolute, $before->output);
                    $this->toReview[] = "{$file}: the rule {$rule->id()} could not change it without breaking it, so it was left as it was. Make the change by hand: {$rule->title()}.";
                    continue;
                }
            }
            $kept[] = $file;
        }

        return $kept;
    }

    /** @param list<CodeRule> $rules */
    private function applyRules(array $rules, StepContext $context): void
    {
        foreach ($rules as $rule) {
            if (!$rule->appliesTo($context)) {
                continue;
            }
            $outcome = $rule->apply($this->path, $context);
            foreach ($outcome->notes as $note) {
                $this->notes[] = "[{$rule->id()}] {$note}";
            }
            $changed = $this->withoutBrokenFiles($rule, $outcome->changedFiles);
            if ($changed !== []) {
                $this->io->writeln(sprintf('  <info>%s</info>: %d file(s)', $rule->id(), count($changed)));
                // The files a rule made are new to git: without this they would stay in the copy and out of the branch.
                $this->git->add(array_values(array_filter($changed, fn (string $f) => is_file("{$this->path}/{$f}"))));
                $this->commit($rule->title() . "\n\nRule {$rule->id()}, files:\n- " . implode("\n- ", $changed));
            }
        }
    }

    /**
     * @param list<Difference> $differences
     * @return array<string, Difference> errors and warnings by subject
     */
    /**
     * --baseline=status: only status codes, redirects and errors count, not what pages show. Less noise for apps
     * full of content that moves on its own, at the price of the silent changes (a number, a text) going unseen.
     *
     * @param list<Difference> $differences
     * @return list<Difference>
     */
    private function inScope(array $differences): array
    {
        return $this->options->baselineScope === 'status'
            ? array_values(array_filter($differences, static fn (Difference $d) => !in_array($d->kind, ['body_changed', 'body_reordered'], true)))
            : $differences;
    }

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

    /**
     * New failures that pass when run again on their own are not the upgrade's: a deadlock or a lock timeout on the
     * test database (another process using it), a timing-dependent test. They are noted, not blamed, and an agent
     * attempt is not taken back for them. Only a few are run again, to keep it quick.
     *
     * @param array<string, string> $new test => failure
     * @return array<string, string>
     */
    private function withoutFlaky(string $bin, array $new): array
    {
        if ($new === [] || count($new) > 30 || $this->tests === null) {
            return $new;
        }
        try {
            $again = $this->tests->runOnly($bin, array_keys($new));
        } catch (UpgradeFailed) {
            return $new;
        }
        $passed = array_values(array_filter(array_keys($new), static fn (string $t) => in_array($t, $again->names, true) && !isset($again->failed[$t])));
        if ($passed !== []) {
            $this->io->writeln(sprintf('  %d new failure(s) passed when run again (flaky, not blamed on the upgrade): %s', count($passed), implode(', ', array_slice($passed, 0, 3)) . (count($passed) > 3 ? '…' : '')));
            $this->notes[] = count($passed) . ' test(s) failed once and passed when run again, so they were not blamed on the upgrade (a deadlock on the test database, or a test that depends on timing): ' . implode(', ', array_slice($passed, 0, 10)) . '.';
        }

        return array_diff_key($new, array_flip($passed));
    }

    /**
     * Blade compiles a page again only when its template changes, not when a package does: what @livewireStyles became
     * with Livewire 2 would be run on Livewire 3, and a healthy page would look broken. Laravel makes the files again.
     */
    public static function forgetCompiledViews(string $path): void
    {
        foreach (glob("{$path}/storage/framework/views/*.php") ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * Tests (by name), the baseline, and code left on an API the step removed. Everything broken is reported at once,
     * with what is needed to fix it: diffs, the app's log, the places to migrate.
     *
     * @param list<Migration> $migrations
     */
    private function verify(UpgradeStep $step, string $bin, array $migrations): void
    {
        $problems = [];
        $details = [];
        $this->log->mark();
        self::forgetCompiledViews($this->path);
        [$failures, $missingTests, $pages, $residue, $suiteError, $classes] = [[], [], [], [], null, []];

        // An app that was already on that major worked with what is left in it: something to clean up, not what broke.
        $already = array_map(static fn (Migration $m) => $m->title, Migration::installed($this->lockedAtStart()));
        foreach (Migration::installed(self::locked($this->path)) as $migration) {
            $left = $migration->residueIn($this->path);
            if ($left !== [] && in_array($migration->title, $already, true)) {
                $this->toReview[] = "{$migration->title}: the app was already on it before the upgrade, and " . count($left) . ' place(s) look like the older version (' . strtok($left[0], ' ') . (count($left) > 1 ? ' …' : '') . '). Nobody may run them, or they still work.';
            } elseif ($left !== []) {
                $residue[$migration->title] = $left;
                $problems[] = "{$migration->title}: " . count($left) . " place(s) still use what the new major removed (guide: {$migration->guide}):\n  - "
                    . implode("\n  - ", array_slice($left, 0, 8)) . (count($left) > 8 ? "\n  - … and " . (count($left) - 8) . ' more' : '');
                $details[] = "### {$migration->title}: code still using the removed API\n\n" . implode("\n", array_map(static fn ($l) => "- {$l}", $left))
                    . "\n\nHow to migrate:\n" . implode("\n", array_map(static fn ($l) => "- {$l}", $migration->instructions));
            }
        }

        // Removed by a decision, with code that still calls it: broken, whether a page shows it or not.
        $routes = AffectedRoutes::fromBaseline($this->path, $this->options->baselineDir ?? "{$this->path}/.gradus/baseline");
        foreach (PackageUsages::stillUsingRemoved($this->path) as $package => $files) {
            $residue["{$package} removed"] = $files;
            $lines = array_map(fn (string $f) => implode("\n    ", [$f, ...$routes?->describe($f, fn (string $code) => PackageUsages::usesRemoved($this->path, $package, $code)) ?? []]), $files);
            $problems[] = "{$package} was removed, and the app still uses its classes in:\n  - " . implode("\n  - ", array_slice($lines, 0, 8)) . (count($lines) > 8 ? "\n  - … and " . (count($lines) - 8) . ' more' : '');
            $details[] = "### {$package} was removed\n\nIts classes are gone, and these files still use them. Rewrite them without it, keeping what they do where possible:\n- " . implode("\n- ", $lines);
        }

        // Pages and tests show only the classes they reach.
        if ($this->state->classesBefore !== null) {
            $classes = array_diff_key(ClassLoading::failures($this->path, $bin) ?? [], $this->state->classesBefore);
            $tests = array_filter($classes, ClassLoading::isTest(...), ARRAY_FILTER_USE_KEY);
            if ($tests !== []) {
                $this->toReview[] = count($tests) . " test class(es) no longer load after {$step->label()}; the app itself does not use them: "
                    . implode('; ', array_map(static fn (string $file, string $why) => "{$file}: {$why}", array_keys(array_slice($tests, 0, 5)), array_slice($tests, 0, 5))) . (count($tests) > 5 ? '; …' : '');
                $classes = array_diff_key($classes, $tests);
            }
            if ($classes !== []) {
                $lines = array_map(static fn (string $file, string $why) => implode("\n    ", ["{$file}: {$why}", ...$routes?->describe($file) ?? []]), array_keys($classes), $classes);
                $problems[] = count($classes) . " class(es) of the app no longer load after {$step->label()}:\n  - " . implode("\n  - ", array_slice($lines, 0, 8)) . (count($lines) > 8 ? "\n  - … and " . (count($lines) - 8) . ' more' : '');
                $details[] = "### Classes that no longer load\n\nThey loaded before the upgrade; what uses them now fails, even where no recorded page or test shows it:\n" . implode("\n", array_map(static fn (string $l) => "- {$l}", $lines));
            }
        }

        if ($this->tests !== null && $this->before !== null) {
            try {
                $after = $this->tests->run($bin);
            } catch (UpgradeFailed $e) {
                // It ran before the step: a suite that no longer starts (a TestCase signature the new major changed)
                // is breakage like any other, for the agent to fix.
                $suiteError = trim($e->getMessage());
                $problems[] = "The test suite no longer runs after {$step->label()}:\n  " . str_replace("\n", "\n  ", trim($e->getMessage()));
                $details[] = "### Tests\n\nThe suite does not start. Run it with: {$bin} vendor/bin/phpunit\n\n```\n" . trim($e->getMessage()) . "\n```";
                $after = null;
            }
        }
        if ($this->tests !== null && $this->before !== null && $after !== null) {
            $new = $after->newFailuresSince($this->before);
            $missing = $after->missingSince($this->before);
            $new = $this->withoutFlaky($bin, $new);
            [$failures, $missingTests] = [$new, $missing];
            if ($new !== [] || $missing !== []) {
                // One line each: a failure can quote a whole SQL statement or response.
                $lines = array_map(static fn ($n, $m) => mb_strimwidth("{$n}: " . trim((string) strtok(trim($m), "\n")), 0, 300, '…'), array_keys($new), $new);
                if ($missing !== []) {
                    $lines[] = count($missing) . ' test(s) no longer run, e.g. ' . implode(', ', array_slice($missing, 0, 3));
                }
                $problems[] = "Tests broke after {$step->label()}:\n  - " . implode("\n  - ", array_slice($lines, 0, 15));
                $details[] = "### Tests\n\nRun them with: {$bin} vendor/bin/phpunit\n\n" . implode("\n", array_map(static fn ($l) => "- {$l}", $lines));
            } else {
                $this->io->writeln(sprintf('Tests: %d run, no new failures%s.', $after->count(), $this->before->failed === [] ? '' : ' (' . count($this->before->failed) . ' failed before the upgrade)'));
            }
        }
        if ($this->verifier->available()) {
            // Migrations the step brought (a package's, or one the agent wrote) run on the copy's database before its
            // pages are opened: otherwise they fail for a missing table, not for the upgrade.
            $failed = $this->migrateCopy($bin);
            if ($failed !== null) {
                $problems[] = "Migrations added by {$step->label()} fail on the copy's database:\n  " . str_replace("\n", "\n  ", $failed);
                $details[] = "### Migrations\n\nThey fail on the copy's database (php artisan migrate):\n\n```\n{$failed}\n```";
            }
            try {
                $verified = $this->verifier->verify($bin);
            } catch (LoginFailed $e) {
                // The sign-in worked before the step: a login page that no longer shows its form is the app breaking.
                $verified = [new Difference(Difference::ERROR, 'login_failed', $this->verifierLoginPath(), 'Signing in no longer works: ' . $e->getMessage(), self::pageHint($e->getMessage()))];
            }
            $differences = array_values(array_filter($this->inScope($verified), fn (Difference $d) => !(in_array($d->kind, ['body_changed', 'body_reordered'], true) && in_array($d->subject, $this->unstable, true))));
            $errors = array_values(array_filter($differences, static fn (Difference $d) => $d->severity === Difference::ERROR));
            foreach ($errors as $d) {
                $pages[$d->subject] = $d->message . ($d->diff !== [] ? ' ' . trim((string) current($d->diff)) : '');
            }
            if ($errors !== []) {
                $problems[] = "Behavior broke after {$step->label()}:\n  - " . implode("\n  - ", array_map(static fn (Difference $d) => "{$d->subject}: {$d->message}", array_slice($errors, 0, 15)));
                $details[] = "### Pages that changed (baseline recorded before the upgrade)\n\n" . implode("\n\n", array_map(
                    static fn (Difference $d) => "- {$d->subject}: {$d->message}" . ($d->diff !== [] ? "\n```diff\n" . implode("\n", array_slice($d->diff, 0, 40)) . "\n```" : ''),
                    array_slice($errors, 0, 15),
                ));
            } else {
                $changes = $this->assertBaselineClean($differences, "after {$step->label()}", $step->label());
                $this->io->writeln($changes === 0 ? 'Baseline: same behavior.' : "Baseline: no breakage, <comment>{$changes} change(s) to review</comment>.");
            }
        }

        if ($problems !== []) {
            $logged = $this->log->errorsSinceMark();
            if ($logged !== []) {
                $details[] = "### Errors the app logged meanwhile (storage/logs)\n\n" . implode("\n", array_map(static fn ($l) => "- {$l}", $logged));
                if (preg_match('/server error after the upgrade|Signing in no longer works/', implode("\n", $problems))) {
                    $problems[] = "The app logged meanwhile (some may be older; one page at a time: gradus page <address>):\n  - " . implode("\n  - ", array_map(static fn (string $l) => mb_strimwidth((string) strtok($l, "\n"), 0, 200, '…'), array_slice($logged, 0, 5)));
                }
            }
            // The environment, not the code: no agent can fix the PHP the app is served or tested with.
            $all = implode("\n", $problems) . "\n" . implode("\n", $details);
            if (preg_match('/Composer detected issues in your platform: ([^\n]*?)(?: in \/|\n|$)/', $all, $env)) {
                throw new UpgradeFailed("The app does not run on PHP {$bin}: {$env[1]}\nThis is the environment, not the code: run the step with the PHP its lock needs (--php-binary), then upgrade --resume.", $all, false);
            }
            throw new UpgradeFailed(implode("\n", $problems), implode("\n\n", $details), true, new Breakage($failures, $missingTests, $pages, $residue, $suiteError, $classes));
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
        // Each changed page is listed once, at the step where it first changed; its diffs, step by step, are kept
        // in .gradus/review/ so they can be read after the run (the test user may be gone by then).
        $diffs = '';
        foreach ($warnings as $d) {
            $diffs .= "## {$d->subject}: {$d->message}\n\n```diff\n" . implode("\n", array_slice($d->diff, 0, 200)) . "\n```\n\n";
            $seen = array_filter($this->toReview, static fn (string $r) => str_contains($r, "] {$d->subject}: "));
            if ($seen === []) {
                $this->toReview[] = "[{$stepLabel}] {$d->subject}: {$d->message} (diff in .gradus/review/)";
            }
        }
        if ($diffs !== '') {
            @mkdir("{$this->path}/.gradus/review", 0700, true);
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($stepLabel)), '-');
            file_put_contents("{$this->path}/.gradus/review/{$slug}.md", "# Pages that changed after {$stepLabel} (compared with the baseline)\n\n{$diffs}");
        }
        if ($errors !== []) {
            throw new UpgradeFailed("Behavior broke {$when}:\n- " . implode("\n- ", array_map(static fn (Difference $d) => "{$d->subject}: {$d->message}", array_slice($errors, 0, 15))));
        }

        return count($warnings);
    }

    /** @param list<string> $paths */
    private function commit(string $message, array $paths = []): ?string
    {
        $this->git->add($this->forks);
        if ($paths !== []) {
            $paths = [...$paths, ...LocalModules::files($this->path)];
        }
        $sha = $this->git->commit($message, $paths !== [] ? [...$paths, ...array_map(fn (string $f) => substr($f, strlen($this->path) + 1), $this->forks)] : []);
        $this->forks = [];
        if ($sha !== null) {
            $this->commits[] = "{$sha} " . strtok($message, "\n");
        }

        return $sha;
    }

    /** "No problem found" means little when little was looked at: says so, or null when the checks cover the app. */
    private function weakVerification(): ?string
    {
        $coverage = $this->verifier->coverage();
        if ($coverage !== null && !$coverage->isWeak()) {
            return null;
        }
        $pages = $coverage === null
            ? 'no baseline was recorded, so no page was compared. Record one on the next copy (gradus init does it).'
            : "{$coverage->describe()}: the others were compared only by their answer. {$coverage->advice()}";

        return $this->tests === null
            ? "This upgrade is barely verified: the app's tests did not run, and {$pages}\nTry the app by hand before merging."
            : "The app's tests ran, but the pages say little: {$pages}\nTry by hand what the tests do not cover.";
    }

    private function summary(string $branch, string $startBranch): void
    {
        $new = $this->git->newFiles();
        if ($new !== []) {
            $this->toReview[] = count($new) . ' new file(s) in the copy are in no commit (published by a package, or made while fixing): ' . implode(', ', array_slice($new, 0, 8)) . (count($new) > 8 ? ', …' : '')
                . '. Add those the app needs with git add, or they will not reach your project.';
        }
        if (($elsewhere = $this->verifier->onOtherDomains()) !== []) {
            $this->toReview[] = count($elsewhere) . ' page(s) were never opened, because of the domain they answer on. Try them by hand: ' . implode('; ', array_slice($elsewhere, 0, 5)) . (count($elsewhere) > 5 ? '; …' : '') . '.';
        }
        \Gradus\Console\Activity::context('');
        $this->io->section('Done');
        $this->io->listing($this->commits);
        if (($this->agentUsage['attempts'] ?? 0) > 0) {
            $this->notes[] = $this->agentUsageNote();
            $this->notes[] = $this->ruleProposals > 0
                ? "{$this->fixer?->label()} proposed {$this->ruleProposals} rule(s) for Gradus: fixes every app on these versions would need. Read them and, if you want, send them to Gradus (nothing is sent on its own): gradus propose-rule {$this->path}"
                : "{$this->fixer?->label()} fixed code Gradus has no rule for. If one of its fixes is something every app on these versions would need, propose it as a rule (nothing is sent on its own): gradus propose-rule {$this->path} --new";
        }
        // Code the final PHP still compiles with deprecation warnings: it works today, it breaks on the next major.
        $finalPhp = $this->state?->phpAfterDone();
        if ($finalPhp !== null) {
            $left = (new DeprecationScan($this->shell))->scan($this->path, $this->binaries->for($finalPhp));
            $this->notes[] = $left === []
                ? "No deprecated code left for PHP {$finalPhp} (php -l on the app's code)."
                : count($left) . " deprecation(s) left for PHP {$finalPhp} (they break on the next major PHP), e.g.:\n- " . implode("\n- ", array_slice($left, 0, 8));
        }
        if (is_file("{$this->path}/.gradus/vendor-untracked")) {
            $this->toReview[] = 'vendor/ was in git and is not on this branch: after the merge, every server must run composer install, or the app has no packages.';
        }
        if ($this->decided !== []) {
            $this->io->section('Your decisions');
            $this->io->listing($this->decided);
        }
        if ($this->toReview !== []) {
            $this->io->warning("Review before merging:\n- " . implode("\n- ", array_unique($this->toReview)));
        }
        if ($this->verifier->lostElements !== []) {
            $lost = $this->verifier->lostElements;
            $this->notes[] = 'Most pages had these before the upgrade, and none has them now: ' . implode(', ', array_slice($lost, 0, 8)) . (count($lost) > 8 ? ' and ' . (count($lost) - 8) . ' more' : '')
                . '. A new version of a package may just show them another way, or a view of it the app had customized may no longer be used: look at the app in a browser.';
        }
        $this->dropSettledNotes();
        if ($this->notes !== []) {
            // Information, not problems: what Gradus did on its own, and what to keep in mind later.
            $this->io->section('Good to know');
            $this->io->listing(array_values(array_unique($this->notes)));
        }
        if (($weak = $this->weakVerification()) !== null) {
            $this->io->warning($weak);
        }
        $projectGit = \Gradus\Setup\WorkingCopies::projectHasGit($this->path);
        $this->io->success("Upgrade applied on branch {$branch}. Review the commits, then " . ($projectGit ? "merge into {$startBranch}" : 'export it (the project has no git)') . ". Deploy the code before switching the server's PHP, and run php artisan view:clear with it.");
        if ($finalPhp !== null) {
            $this->io->section('1. Try it');
            $appUrl = (string) ((\Gradus\Doctor\Doctor::readEnv("{$this->path}/.env") ?? [])['APP_URL'] ?? '');
            $this->io->writeln(\Gradus\Setup\TryInBrowser::lines($this->path, $finalPhp, $this->binaries->for($finalPhp), $appUrl));
        }
        // The upgrade lives only in this folder until its branch is in the project: say how, before any cleanup.
        $source = (string) (\Gradus\Setup\WorkingCopies::entry($this->path)['source'] ?? '');
        if (!$projectGit) {
            $this->io->section('2. Keep it: export the upgraded app');
            $this->io->writeln([
                'The project has no git, so the upgrade exists only in this copy. This writes it into a new folder next to the',
                'project, with the list of changed and deleted files and the full diff; the project is not touched:',
                "  <info>gradus export</info>   <fg=gray># {$branch} → " . ($source !== '' ? "{$source}-upgraded" : '<project>-upgraded') . '</>',
                'Worth doing now too: put the project in git (git init, then commit), so the next upgrade is a branch you merge.',
            ]);
            $this->io->section('3. Clean up');
            $this->io->writeln([
                'Once exported, remove the copy (and the database init created for it):',
                '  <info>gradus cleanup</info>   <fg=gray># refuses while the copy holds commits not exported</>',
            ]);

            return;
        }
        $this->io->section('2. Keep it: bring the branch into your project');
        $this->io->writeln([
            'Until then the upgrade exists only in this copy. This adds the branch to the project; your files and ' . $startBranch . ' are not touched:',
            '  <info>cd ' . ($source !== '' ? $source : '<your project>') . '</info>',
            "  <info>git fetch {$this->path} {$branch}:{$branch}</info>",
            "  <info>git log --oneline {$startBranch}..{$branch}</info>   <fg=gray># review it, then merge it (or push it and open a pull request)</>",
        ]);
        $this->io->section('3. Clean up');
        $this->io->writeln([
            'Once the branch is in the project, remove the copy (and the database init created for it):',
            '  <info>gradus cleanup</info>   <fg=gray># refuses while the copy holds commits or changes the project does not have</>',
        ]);
    }

    /** A failure in one note: its first line and the line that says why (the last one, when the first ends with ":"). */
    private static function briefly(string $message): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/(?>\r\n|\n|\r)/', $message) ?: []), static fn (string $l) => $l !== '' && !str_starts_with($l, 'Installation failed')));
        $first = $lines[0] ?? '';
        if (count($lines) < 2 || !str_ends_with($first, ':')) {
            return $first;
        }
        // Composer's own explanation ("- x require php >=8.3 -> your php version (8.2) does not satisfy…") when there is one.
        $why = '';
        foreach (array_slice($lines, 1) as $line) {
            if (str_starts_with($line, '- ')) {
                $why = $line;
            }
        }

        return $first . ' ' . mb_strimwidth($why !== '' ? $why : end($lines), 0, 240, '…');
    }

    /**
     * Composer 2.2+ refuses to run plugins that composer.json does not list in config.allow-plugins, and apps from
     * before 2022 list none ("dealerdirect/phpcodesniffer-composer-installer contains a Composer plugin which is
     * blocked"). The plugins the lock already installs ran with every Composer before: they are allowed, as their own
     * commit, and listed for review (a plugin runs code during installs).
     */
    private function allowLockedPlugins(string $bin): void
    {
        $composerJson = json_decode((string) file_get_contents("{$this->path}/composer.json"), true) ?: [];
        $allowed = $composerJson['config']['allow-plugins'] ?? [];
        if ($allowed === true) {
            return;
        }
        $lock = json_decode((string) @file_get_contents("{$this->path}/composer.lock"), true) ?: [];
        $plugins = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            if (($package['type'] ?? '') === 'composer-plugin' && !array_key_exists($package['name'], (array) $allowed)) {
                $plugins[] = (string) $package['name'];
            }
        }
        if ($plugins === []) {
            return;
        }
        foreach ($plugins as $plugin) {
            $this->composer->allowPlugin($bin, $plugin);
        }
        $this->composer->updateLockHash($bin);
        $this->commit('Composer: allow the plugins the lock already uses (' . implode(', ', $plugins) . ')', ['composer.json', 'composer.lock']);
        $this->io->writeln('  Composer plugins allowed (they ran before Composer 2.2 asked): ' . implode(', ', $plugins));
        $this->toReview[] = 'Composer plugins allowed in composer.json: ' . implode(', ', $plugins) . '. They already ran before Composer 2.2; keep only those you trust.';
    }

    /**
     * Copies the installed package into packages/<name>, widens its illuminate/* and laravel/framework constraints to
     * the new major and adds a path repository for it. The installed version stays its version, so the app's own
     * constraint still matches. Returns the fork's folder, or null when the package is not installed.
     */
    /** @param array<string, string> $widen other requirements of the fork to accept too (package => constraint) */
    private function forkLocally(string $path, string $name, int $major, string $bin, array $widen = []): ?string
    {
        $source = "{$path}/vendor/{$name}";
        $json = is_file("{$source}/composer.json") ? json_decode((string) file_get_contents("{$source}/composer.json"), true) : null;
        $version = self::locked($path)[$name] ?? null;
        if (!is_array($json) || $version === null) {
            return null;
        }
        $relative = "packages/{$name}";
        $target = "{$path}/{$relative}";
        if (!is_dir($target)) {
            $this->shell->mustRun(['mkdir', '-p', dirname($target)], $path, 30);
            $this->shell->mustRun(['cp', '-R', $source, $target], $path, 120);
            $this->shell->run(['rm', '-rf', "{$target}/.git"], $path, 30);
        }
        // The parts released together with a package it must accept (filament/notifications with filament/filament) too.
        $widen += self::releasedTogether($widen, array_keys($json['require'] ?? []), self::locked($path));
        foreach (['require', 'require-dev'] as $section) {
            foreach ($json[$section] ?? [] as $package => $constraint) {
                $constraint = $json[$section][$package] = self::forkConstraint((string) $constraint, $version);
                if ($package === 'laravel/framework' || str_starts_with($package, 'illuminate/')) {
                    $json[$section][$package] = $section === 'require-dev' ? '*' : "{$constraint} || ^{$major}.0";
                } elseif ($package === 'nesbot/carbon' && $major >= 11 && !str_contains((string) $constraint, '3')) {
                    // Laravel 12 needs Carbon 3, whose API is Carbon 2's (diffIn* signs aside, which a rule handles).
                    $json[$section][$package] = "{$constraint} || ^3.0";
                } elseif ($this->followsSymfony($package) && isset($this->skeleton['_symfony'][(string) $major])) {
                    // The new major brings newer Symfony components: a fork capped at older ones would not install.
                    $json[$section][$package] = "{$constraint} || {$this->skeleton['_symfony'][(string) $major]}";
                } elseif (isset($widen[$package])) {
                    $json[$section][$package] = "{$constraint} || {$widen[$package]}";
                } elseif ($package === 'psr/log' && !self::implementsLogger($target)) {
                    // Laravel 10's Monolog needs psr/log 2 or 3: they only add types, which matter to who implements the interface.
                    $json[$section][$package] = "{$constraint} || ^2.0 || ^3.0";
                }
            }
        }
        // Packagist's name, not the one in its file: renamed there (acidjazz/humble says fumeapp/humble), the fork would
        // provide a package nobody asks for.
        $json['name'] = $name;
        $json['version'] = ltrim($version, 'v');
        file_put_contents("{$target}/composer.json", json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->forks[] = $target;
        $this->composer->addPathRepository($bin, $relative);

        return $relative;
    }

    /**
     * Of these packages, the ones of the same vendor installed at the same version as one that moves: they move with it.
     *
     * @param array<string, string> $moving package => new constraint
     * @param list<string> $packages
     * @param array<string, string> $installed
     * @return array<string, string>
     */
    private static function releasedTogether(array $moving, array $packages, array $installed): array
    {
        $with = [];
        foreach ($moving as $host => $constraint) {
            foreach ($packages as $package) {
                if (!isset($moving[$package]) && isset($installed[$host], $installed[$package]) && $installed[$package] === $installed[$host]
                    && strstr($package, '/', true) === strstr($host, '/', true)) {
                    $with[$package] = $constraint;
                }
            }
        }

        return $with;
    }

    /**
     * What a fork asks for, in a form that can be widened: "self.version" (released together with its family) is the
     * version forked, and one exact release (simple-qrcode 3 wants bacon-qr-code 2.0.0, which refuses PHP 8) also takes
     * the later ones of its major.
     */
    private static function forkConstraint(string $constraint, string $version): string
    {
        $constraint = str_replace('self.version', ltrim($version, 'v'), trim($constraint));

        return preg_match('/^=?\s*v?(\d+\.\d+\.\d+)$/', $constraint, $m) ? "^{$m[1]}" : $constraint;
    }

    /**
     * Packages the local forks ask for whose allowed releases all stop before this Laravel.
     *
     * @param array<string, string> $asked the app's own requirements: decided on their own
     * @return array{array<string, string>, array<string, string>} package => constraint of its next major that fits;
     *                                                             package without one => the fork that asks for it
     */
    private static function partsOfForks(PackageCompatibility $compatibility, string $path, int $laravel, string $php, array $asked): array
    {
        $installed = self::locked($path);
        $laravelBound = self::laravelBound($path);
        $parts = $owners = [];
        foreach (LocalModules::forks($path) as $fork) {
            $json = json_decode((string) @file_get_contents("{$path}/{$fork}/composer.json"), true);
            foreach ((array) ($json['require'] ?? []) as $package => $constraint) {
                if (isset($installed[$package], $laravelBound[$package]) && !isset($asked[$package]) && !is_dir("{$path}/packages/{$package}")) {
                    $parts[$package] = new Dependency($package, (string) $constraint, $installed[$package], false);
                    $owners[$package] = substr($fork, strlen('packages/'));
                }
            }
        }
        $newer = $alike = [];
        foreach ($parts === [] ? [] : $compatibility->check($parts, $laravel, $php) as $package => $verdict) {
            if ($verdict->status === PackageVerdict::BLOCKED) {
                $alike[$package] = $owners[$package];
            } elseif ($verdict->suggestedConstraint !== null && $verdict->bestVersion !== null && !\Composer\Semver\Semver::satisfies($verdict->bestVersion, $verdict->dependency->constraint)) {
                $newer[$package] = PackageCompatibility::caret($verdict->bestVersion);
            }
        }

        return [$newer, $alike];
    }

    /** @return array<string, true> locked packages that require Laravel or its components */
    private static function laravelBound(string $path): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $bound = [];
        foreach ([...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] as $package) {
            if (preg_grep('#^(?:laravel/framework|illuminate/[a-z-]+)$#', array_keys((array) ($package['require'] ?? []))) !== []) {
                $bound[(string) $package['name']] = true;
            }
        }

        return $bound;
    }

    /** Whether a package has a logger of its own (psr/log 3 gives its methods types that older implementations lack). */
    private static function implementsLogger(string $folder): bool
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php'
                && preg_match('/\\b(?:(?:implements|extends)\\b[^{;()]*\\bLoggerInterface\\b|extends\\s+\\\\?(?:[\\w\\\\]*\\\\)?AbstractLogger\\b|use\\s+\\\\?(?:[\\w\\\\]*\\\\)?LoggerTrait\\s*;)/', (string) file_get_contents($file->getPathname()))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A local fork and a package of the app ask for two majors of a third one (simple-qrcode 4 wants bacon-qr-code 2,
     * Fortify 1.45 wants 3): what the other asks for, so that the fork accepts it too. The baseline checks the fork with it.
     *
     * @param list<string> $forks
     * @return array<string, string> package => constraint
     */
    private static function newerForForks(string $flat, array $forks): array
    {
        $newer = [];
        foreach (self::majorsApart($flat) as [$holds, $shared, , $new, $other]) {
            if (in_array($holds, $forks, true) && !in_array($shared, $forks, true) && !in_array($other, $forks, true)) {
                $newer[$shared] = $new;
            }
        }

        return $newer;
    }

    /**
     * What a local fork asks for in releases that all have known vulnerabilities (tus-php 2.3 → Carbon 1 or 2): nobody
     * will release that fork again, so its own requirement has to move.
     *
     * @param list<string> $forks
     * @return array<string, string> package => the constraint the fork has now
     */
    private static function unsafeForForks(string $flat, array $forks): array
    {
        preg_match_all('#- ([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| (?:v?[0-9]|dev-)[^ ]*) requires? ([a-z0-9_.-]+/[a-z0-9_.-]+) ((?:(?! -> ).)+?) -> found [^ ]+?\[[^\]]*\] but these were not loaded, because they are affected by security advisories#', $flat, $m, PREG_SET_ORDER);
        $unsafe = [];
        foreach ($m as [, $holds, $asked, $constraint]) {
            if (in_array($holds, $forks, true) && !in_array($asked, $forks, true)) {
                $unsafe[$asked] = $constraint;
            }
        }

        return $unsafe;
    }

    /**
     * What a local fork asks for that itself holds another package at an older major than the app's packages need
     * (enlightn → phpstan-deprecation-rules 1 → PHPStan 1, Larastan 3 → PHPStan 2): the fork takes its next major.
     *
     * @param list<string> $forks
     * @return array<string, string> package => the constraint the fork has now
     */
    private static function behindForks(string $flat, array $forks): array
    {
        $behind = [];
        foreach (self::majorsApart($flat) as [$holds, , , , $other]) {
            if (in_array($holds, $forks, true) || in_array($other, $forks, true)) {
                continue;
            }
            preg_match_all('#- ([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| (?:v?[0-9]|dev-)[^ ]*) requires? ' . preg_quote($holds, '#') . ' ([^>]+?) -> satisfiable by#', $flat, $m, PREG_SET_ORDER);
            foreach ($m as [, $fork, $constraint]) {
                if (in_array($fork, $forks, true)) {
                    $behind[$holds] = $constraint;
                }
            }
        }

        return $behind;
    }

    /**
     * Two packages of a Composer failure that ask for two majors of a third one.
     *
     * @return list<array{string, string, string, string, string}> who asks for the older, the third package, the older
     *                                                             constraint, the newer one, who asks for the newer
     */
    private static function majorsApart(string $flat): array
    {
        $apart = [];
        $parser = new \Composer\Semver\VersionParser();
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            preg_match_all('#- ([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? ([a-z0-9_.-]+/[a-z0-9_.-]+) ([^>]+?) -> satisfiable by#', $problem, $m, PREG_SET_ORDER);
            foreach ($m as [, $holds, $shared, $old]) {
                foreach ($shared === 'laravel/framework' ? [] : $m as [, $other, $same, $new]) {
                    if ($same !== $shared || $other === $holds) {
                        continue;
                    }
                    try {
                        [$ours, $theirs] = [$parser->parseConstraints($old), $parser->parseConstraints($new)];
                    } catch (\UnexpectedValueException) {
                        continue;
                    }
                    if (!\Composer\Semver\Intervals::haveIntersections($theirs, $ours) && version_compare($theirs->getLowerBound()->getVersion(), $ours->getLowerBound()->getVersion(), '>')) {
                        $apart["{$holds} {$shared}"] = [$holds, $shared, $old, $new, $other];
                    }
                }
            }
        }

        return array_values($apart);
    }

    /**
     * The app's requirements of a Composer failure that ask for a package nobody else is shown asking for.
     *
     * @param list<string> $direct the app's requirements
     * @return list<array{string, string, string, list<string>}> who asks, for what, the constraint, the other requirements named
     */
    private static function askedAlone(string $flat, array $direct): array
    {
        $alone = [];
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            preg_match_all('#Root composer\.json requires ([a-z0-9_.-]+/[a-z0-9_.-]+)#', $problem, $roots);
            preg_match_all('#- ([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? ([a-z0-9_.-]+/[a-z0-9_.-]+) ([^>]+?) -> satisfiable by#', $problem, $m, PREG_SET_ORDER);
            foreach ($m as [, $holds, $shared, $old]) {
                $others = array_values(array_diff(array_intersect($roots[1], $direct), [$holds, $shared, 'laravel/framework']));
                if ($others !== [] && in_array($holds, $direct, true) && !in_array($shared, $direct, true) && $shared !== 'laravel/framework' && !str_starts_with($shared, 'illuminate/')) {
                    $alone["{$holds} {$shared}"] = [$holds, $shared, $old, $others];
                }
            }
        }

        return array_values($alone);
    }

    private static function asksForNewer(string $old, string $new): bool
    {
        $parser = new \Composer\Semver\VersionParser();
        try {
            [$ours, $theirs] = [$parser->parseConstraints($old), $parser->parseConstraints($new)];
        } catch (\UnexpectedValueException) {
            return false;
        }

        return !\Composer\Semver\Intervals::haveIntersections($theirs, $ours) && version_compare($theirs->getLowerBound()->getVersion(), $ours->getLowerBound()->getVersion(), '>');
    }

    /**
     * The local forks that ask for an older major of a package this step moves accept the new one too.
     *
     * @param array<string, string> $bumps package => new constraint
     * @return list<string> the forks changed
     */
    private static function widenForksFor(string $path, array $bumps): array
    {
        $changed = [];
        foreach (array_intersect(self::heldTo($path, $bumps), array_map(static fn (string $f) => basename(dirname($f, 2)) . '/' . basename(dirname($f)), glob("{$path}/packages/*/*/composer.json") ?: [])) as $fork) {
            $file = "{$path}/packages/{$fork}/composer.json";
            $json = json_decode((string) file_get_contents($file), true);
            if (!is_array($json) || !isset($json['version'])) {
                continue; // not a fork Gradus made (those carry the version they were copied at)
            }
            $before = $json['require'] ?? [];
            foreach (array_intersect_key($bumps, $before) as $package => $constraint) {
                if (!in_array($constraint, array_map('trim', explode('||', $json['require'][$package])), true)) {
                    $json['require'][$package] .= " || {$constraint}";
                }
            }
            if ($json['require'] === $before) {
                continue;
            }
            file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $changed[] = $fork;
        }

        return $changed;
    }

    /**
     * The owner's choice for a decision: given with --decide (or in a previous run), asked in a terminal, or else the
     * run stops with the options (NeedsDecision). --fork-unmaintained answers "fork" for packages without a release.
     */
    private function decide(Decision $decision): DecisionOption
    {
        $answer = $this->options->decisions[$decision->id] ?? $this->answers[$decision->id] ?? null;
        // An answer of an earlier run that this decision no longer offers (the package turned out not to be forkable).
        if ($answer !== null && !isset($this->options->decisions[$decision->id]) && $decision->option($answer) === null) {
            $answer = null;
        }
        if ($answer === null && $this->options->forkUnmaintained && str_starts_with($decision->id, 'package-') && $decision->option('fork') !== null) {
            $answer = 'fork';
        }
        if ($answer === null && $this->options->interactive) {
            $this->io->newLine();
            $this->io->writeln($decision->describe());
            $choices = [];
            foreach ($decision->options as $option) {
                $choices[$option->id] = $option->label;
            }
            $answer = (string) $this->io->choice($decision->title, $choices, $decision->recommended);
        }
        if ($answer === null) {
            @mkdir("{$this->path}/.gradus", 0700, true);
            throw new NeedsDecision($decision);
        }
        $option = $decision->option($answer);
        if ($option === null) {
            throw new UpgradeFailed("--decide={$decision->id}={$answer}: there is no option \"{$answer}\".\n\n" . $decision->describe());
        }
        if (($this->answers[$decision->id] ?? null) !== $answer) {
            $this->answers[$decision->id] = $answer;
            $line = "{$decision->title}: you chose \"{$option->label}\"" . ($answer === $decision->recommended ? ' (the recommended option)' : " (recommended: {$decision->recommended})");
            $this->decided[] = $line;
            $this->toReview[] = "Decision — {$line}. " . implode(' ', array_map(static fn (string $c) => "{$c}.", $option->consequences));
        }
        $this->io->writeln("  Decision {$decision->id}: {$answer}.");
        return $option;
    }

    /**
     * Runs one action of a chosen option (see DecisionOption).
     *
     * @param list<string> $action
     * @param array<string, string> $require
     * @param array<string, string> $requireDev
     * @param list<string> $dependents packages a known decision is about (for fork-dependents)
     */
    private function runAction(array $action, Project $project, int $major, string $bin, array &$require, array &$requireDev, array $dependents = []): void
    {
        $dev = static fn (string $package) => $project->dependencies[$package]->dev ?? false;
        $fork = function (string $package, array $widen = []) use ($project, $major, $bin, $dev, &$require, &$requireDev): void {
            $relative = $this->forkLocally($this->path, $package, $major, $bin, $widen);
            if ($relative === null) {
                throw new UpgradeFailed("{$package} cannot be forked: it is not installed in vendor/. Choose another option.");
            }
            // The fork is the installed version: the app's own constraint for it still matches.
            $original = $project->dependencies[$package]->constraint ?? '*';
            $dev($package) ? $requireDev[$package] = $original : $require[$package] = $original;
            $this->composer->require($bin, [$package => $original], $dev($package));
            $this->io->writeln("  {$package}: kept as a local fork in {$relative}" . ($widen !== [] ? ', also accepting ' . implode(', ', array_map(static fn ($p, $c) => "{$p} {$c}", array_keys($widen), $widen)) : '') . '.');
        };
        switch ($action[0]) {
            case 'fork':
                $fork($action[1], isset($action[2], $action[3]) ? [$action[2] => $action[3]] : []);
                break;
            case 'fork-dependents':
                foreach ($dependents as $package) {
                    $fork($package);
                }
                break;
            case 'remove':
                PackageUsages::rememberRemoved($this->path, $action[1]);
                $this->composer->remove($bin, [$action[1]], $dev($action[1]));
                unset($require[$action[1]], $requireDev[$action[1]]);
                $this->io->writeln("  {$action[1]} removed.");
                break;
            case 'require':
                $constraint = $action[2];
                if ($constraint === '{latest}') {
                    // The newest major compatible with the step (a companion package whose majors follow another's).
                    $php = $this->raisedPhp ?? $this->state->phpAfterDone();
                    $found = $this->compatibility->check([$action[1] => new Dependency($action[1], '*', null, $dev($action[1]))], $major, $php)[$action[1]] ?? null;
                    if ($found?->bestVersion === null) {
                        $this->notes[] = "{$action[1]}: no release found for Laravel {$major} on PHP {$php}; not added.";
                        break;
                    }
                    $constraint = PackageCompatibility::caret($found->bestVersion);
                }
                $dev($action[1]) ? $requireDev[$action[1]] = $constraint : $require[$action[1]] = $constraint;
                $this->composer->require($bin, [$action[1] => $constraint], $dev($action[1]));
                $this->io->writeln("  {$action[1]} {$constraint}.");
                break;
            case 'accept-advisories':
                $this->acceptAdvisories($action, $bin);
                break;
            case 'wait':
                $this->stopToWait($action[1]);
            case 'raise-php':
                throw new RaiseStepPhp($action[1]);
            case 'agent':
                $this->agentHints[] = $action[1];
                break;
            default:
                throw new UpgradeFailed("Unknown decision action: {$action[0]}");
        }
    }

    /**
     * Composer refuses a package only for advisories of the last weeks: the owner waits for the fix (the run stops), or
     * accepts them.
     *
     * @param list<string> $decidedHere decisions already applied in this step
     * @return bool true when something was accepted: Composer can try again
     */
    private function acceptsRecentAdvisories(string $flat, string $bin, array &$decidedHere, ?int $laravel = null): bool
    {
        $direct = LocalModules::requirements($this->path) + LocalModules::requirements($this->path, dev: true);
        $accepted = false;
        foreach (self::blockedByAdvisories($flat) as [$by, $package, $constraint, $ids]) {
            if ($package === 'laravel/framework' || in_array("advisories-{$package}", $decidedHere, true)) {
                continue;
            }
            // The app's own requirement can move to another major: only when no release at all is free of them.
            $recent = $this->compatibility->onlyRecentAdvisories($package, isset($direct[$package]) ? '*' : $constraint, $ids, $by, $laravel);
            // A local fork can take the fixed major at once (unsafeForForks): nobody else will release it.
            if ($recent === null || ($recent['fixedIn'] !== null && $by !== null && is_dir("{$this->path}/packages/{$by}"))) {
                continue;
            }
            $decidedHere[] = "advisories-{$package}";
            $option = $this->decide($this->decisions->recentAdvisory($package, $constraint, $recent, $by, self::locked($this->path)[$package] ?? null));
            foreach ($option->actions as $action) {
                if ($action[0] === 'wait') {
                    $this->stopToWait($package);
                }
                $this->acceptAdvisories($action, $bin);
                $accepted = true;
            }
        }

        return $accepted;
    }

    /**
     * The same for a PHP step no Laravel step follows. Another one joins the Laravel step after it (MergePhpStep), which
     * may bring the fixed release, or asks then.
     */
    private function acceptsInLastStep(string $output, string $bin): bool
    {
        $next = $this->state->steps[$this->state->done + 1] ?? null;
        if ($next !== null && $next->kind === UpgradeStep::LARAVEL) {
            return false;
        }
        $decidedHere = [];
        try {
            return $this->acceptsRecentAdvisories((string) preg_replace('/\s+/', ' ', $output), $bin, $decidedHere);
        } catch (UpgradeFailed $e) {
            $this->restoreComposerFiles();
            throw $e;
        }
    }

    /** @param list<string> $action accept-advisories (see DecisionOption) */
    private function acceptAdvisories(array $action, string $bin): void
    {
        $this->composer->acceptAdvisories($bin, explode(' ', $action[2]));
        if (($action[3] ?? '') === 'recent') {
            $this->io->writeln("  {$action[1]}: its recent advisory is accepted for now ({$action[2]}).");
            $this->toReview[] = "composer.json accepts a recent security advisory of {$action[1]} (policy.advisories.ignore-id: {$action[2]}): as soon as a fixed release is out, take it out of there and run composer update {$action[1]} -W.";

            return;
        }
        $this->io->writeln("  {$action[1]} stays, with the known vulnerabilities it has today ({$action[2]}).");
        $this->toReview[] = "{$action[1]} stays with known vulnerabilities, accepted in composer.json (policy.advisories.ignore-id: {$action[2]}): no release fixes them. Plan its replacement.";
    }

    private function stopToWait(string $package): never
    {
        throw new UpgradeFailed("Waiting for a release of {$package} without its recent security advisory (composer.json restored): nothing is wrong with the app.\n"
            . "Run upgrade --resume in some days. To go on now, accepting the risk: upgrade --resume --decide=advisories-{$package}=accept.");
    }

    /**
     * What Composer did not load for security advisories, and who asks for it.
     *
     * @return list<array{?string, string, string, list<string>}> the package that asks (null: the app), the package, the constraint, the advisories
     */
    private static function blockedByAdvisories(string $flat): array
    {
        preg_match_all('#(Root composer\.json|[a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| (?:v?[0-9]|dev-)[^ ]*)? requires? ([a-z0-9_.-]+/[a-z0-9_.-]+) ((?:(?! -> ).)+?) -> found \2\[[^\]]*\] but these were not loaded, because they are affected by security advisories \(([^)]*)\)#', $flat, $m, PREG_SET_ORDER);

        return array_map(static fn (array $f) => [$f[1] === 'Root composer.json' ? null : $f[1], $f[2], $f[3], self::advisoryIds($f[4])], $m);
    }

    /** @return list<string> */
    private static function advisoryIds(string $list): array
    {
        preg_match_all('/"([A-Z0-9][\w-]+)"/', $list, $ids);

        return $ids[1];
    }

    /**
     * After Composer failed and no bump helps: the choice the failure calls for, if Gradus recognizes one.
     *
     * @param array<string, string> $chosen
     * @param list<string> $decidedHere decisions already applied in this step (each one is asked once)
     * @return array{DecisionOption, list<string>}|null
     */
    private function decisionAfterFailure(Project $project, string $output, int $next, string $php, array $chosen, array &$decidedHere): ?array
    {
        $flat = (string) preg_replace('/\s+/', ' ', $output);
        $direct = LocalModules::requirements($this->path) + LocalModules::requirements($this->path, dev: true);
        $once = function (Decision $d, array $dependents = []) use (&$decidedHere): ?array {
            if (in_array($d->id, $decidedHere, true)) {
                return null;
            }
            $decidedHere[] = $d->id;

            return [$this->decide($d), $dependents];
        };

        // 1. A known choice (data/decisions.json).
        if (($known = $this->decisions->known($output, $direct, self::locked($this->path))) !== null && ($found = $once($known[0], $known[1])) !== null) {
            return $found;
        }

        // Every release of a package the app runs has known vulnerabilities, and no newer major is clean on this PHP (that
        // would have been taken already): laravel-admin, abandoned with an open advisory.
        preg_match_all('#Root composer\.json requires ([a-z0-9_.-]+/[a-z0-9_.-]+) [^\[]*?found \1\[[^\]]*\] but these were not loaded, because they are affected by security advisories \(([^)]*)\)#', $flat, $blocked, PREG_SET_ORDER);
        foreach ($blocked as [, $package, $list]) {
            $installed = self::locked($this->path)[$package] ?? null;
            preg_match_all('/"([A-Z0-9][\w-]+)"/', $list, $ids);
            if ($installed === null || $ids[1] === [] || $package === 'laravel/framework' || !isset($direct[$package])) {
                continue;
            }
            // Unless a secure one only waits for a newer PHP: then that is the choice, not living with the vulnerability.
            $target = $this->targetPhp();
            $newer = array_values(array_filter($this->catalog->phpSupportedBy($next), static fn (string $v) => version_compare($v, $php, '>') && version_compare($v, $target, '<=')));
            if (($secure = $this->compatibility->secureWithNewerPhp($package, $next, $newer)) !== null
                && ($found = $once($this->decisions->raisePhp("Laravel {$next}", $php, $secure[1], [$package => "(only {$secure[0]} is secure, and it needs PHP {$secure[1]})"], true))) !== null) {
                return $found;
            }
            if (($found = $once($this->decisions->noSecureRelease($package, $installed, $ids[1], $this->usagesOf($package), PackageUsages::loadsItself($this->path, $package)))) !== null) {
                return $found;
            }
        }

        // A package from the app's own repository (its fork on GitHub, a private one): Packagist says nothing about it,
        // Composer just did — its newest code there still asks for the old Laravel.
        preg_match_all('#([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| (?:v?[0-9]|dev-)[^ ]*) requires? (?:illuminate/[a-z-]+|laravel/framework) (.+?) ->#', $flat, $own, PREG_SET_ORDER);
        foreach ($own as [, $package, $wants]) {
            if (in_array($package, $project->localPackages, true) && isset($direct[$package]) && !is_dir("{$this->path}/packages/{$package}")) {
                $installed = isset(self::locked($this->path)[$package]) && is_dir("{$this->path}/vendor/{$package}");
                if (($found = $once($this->decisions->blockedPackage($package, "The repository composer.json takes it from still asks for Laravel {$wants}.", $next, $installed, $this->usagesOf($package), null, null, PackageUsages::loadsItself($this->path, $package)))) !== null) {
                    return $found;
                }
            }
        }

        // 2. A secure release needs a newer PHP than this step runs on.
        $maxPhp = $this->targetPhp();
        $raiseTo = null;
        $needing = [];
        // The app's own requirements whose releases for this step need a newer PHP (wnx/laravel-stats 2.18+: ^8.4).
        // Other lines of the failure (an old illuminate/support needing PHP 7.3) say nothing about raising it.
        preg_match_all('/([a-z0-9_.-]+\/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*)? requires? php (?:\^|>=|~)\s*(\d+\.\d+)\S* -> your php version/', $flat, $m, PREG_SET_ORDER);
        $needs = [];
        foreach ($m as [, $package, $minor]) {
            if (isset($direct[$package]) && version_compare($minor, $php, '>') && version_compare($minor, $maxPhp, '<=')) {
                $needs[$package] = isset($needs[$package]) && version_compare($needs[$package], $minor, '<') ? $needs[$package] : $minor;
            }
        }
        if ($needs !== []) {
            $minors = array_values($needs);
            usort($minors, 'version_compare');
            $raiseTo = $minors[0];
            foreach ($needs as $package => $minor) {
                $needing[$package] = "(its releases for this step need PHP {$minor})";
            }
        } else {
            foreach ($this->catalog->phpSupportedBy($next) as $minor) {
                if (version_compare($minor, $php, '<=') || version_compare($minor, $maxPhp, '>')) {
                    continue;
                }
                if (($bumps = $this->securityBumps($project, $output, $next, $minor, $chosen)) !== []) {
                    $raiseTo = $minor;
                    $needing = array_map(static fn (string $c) => "(only {$c} is secure, and it needs PHP {$minor})", $bumps);
                    break;
                }
            }
        }
        if ($raiseTo === null) {
            foreach (self::indirectPhpNeeds($flat, array_keys($direct), $php, $maxPhp) as $owner => [$package, $minor]) {
                if ($raiseTo === null || version_compare($minor, $raiseTo, '<')) {
                    $raiseTo = $minor;
                }
                $needing[$owner] = "(through {$package}, whose usable releases need PHP {$minor})";
            }
        }
        if ($raiseTo !== null && $needing !== []) {
            $label = "Laravel {$next}";
            if (($found = $once($this->decisions->raisePhp($label, $php, $raiseTo, $needing, version_compare($raiseTo, $maxPhp, '<=')))) !== null) {
                return $found;
            }
        }

        // A package of one of them still asks for the old Laravel's components ("arcanedev/support 11.0.0 requires
        // illuminate/contracts ^11.0 … laravel/framework replaces illuminate/contracts"): the same choice as for a package
        // without a release, for the two of them.
        foreach (self::heldToOldLaravel($flat, $next, array_keys($project->dependencies)) as $owner => $through) {
            if (is_dir("{$this->path}/packages/{$owner}")) {
                // Kept as a local fork already, and what it needs has no release for this Laravel either (Splade under
                // splade-jetstream): the same choice for that package.
                $installed = isset(self::locked($this->path)[$through]) && is_dir("{$this->path}/vendor/{$through}") && !is_dir("{$this->path}/packages/{$through}");
                if ($installed && ($found = $once($this->decisions->blockedPackage($through, "The local fork of {$owner} needs it, and it has no release for Laravel {$next}.", $next, true, $this->usagesOf($through), null, null, PackageUsages::loadsItself($this->path, $through)))) !== null) {
                    return $found;
                }
                continue;
            }
            $installed = isset(self::locked($this->path)[$owner]) && is_dir("{$this->path}/vendor/{$owner}") && is_dir("{$this->path}/vendor/{$through}");
            if (($found = $once($this->decisions->blockedPackage($owner, "It requires {$through}, which has no release for Laravel {$next}.", $next, $installed, $this->usagesOf($owner), null, null, PackageUsages::loadsItself($this->path, $owner), $through))) !== null) {
                return $found;
            }
        }

        // 3. One of the app's requirements only works with an older major of a package the step moves — itself, or
        // through its own dependencies (pragmarx/countries-laravel → ia-collection → carbon 2 → symfony/translation ≤6).
        $locked = self::locked($this->path);
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            if (!preg_match_all('/([a-z0-9_.-]+\/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*)? requires? ([a-z0-9_.-]+\/[a-z0-9_.-]+) ((?:(?! -> ).)+?) -> found [^ ]+?\[[^\]]*\] but (?:it|these) conflicts? with your root composer\.json require \(([^)]+)\)/', $problem, $m, PREG_SET_ORDER)) {
                continue;
            }
            preg_match_all('/Root composer\.json requires ([a-z0-9_.-]+\/[a-z0-9_.-]+)/', $problem, $roots);
            foreach ($m as [, $package, $other, $old, $new]) {
                if ($other === 'phpunit/phpunit') {
                    continue;
                }
                $through = null;
                if (!isset($project->dependencies[$package]) || $package === 'laravel/framework') {
                    // An indirect package: the app's requirement this problem starts from is the one to decide on.
                    $owner = null;
                    foreach ($roots[1] as $root) {
                        if (!in_array($root, ['laravel/framework', $other], true) && isset($project->dependencies[$root])) {
                            $owner = $root;
                            break;
                        }
                    }
                    if ($owner === null) {
                        continue;
                    }
                    [$through, $package] = [$package, $owner];
                }
                if ($package === $other) {
                    continue;
                }
                // Composer names the releases it tried last: when one for this Laravel exists, something else holds it back.
                if ($through === null && ($other === 'laravel/framework' || str_starts_with($other, 'illuminate/'))
                    && ($this->compatibility->check([$package => $project->dependencies[$package]], $next, $php)[$package]->latestCompatible ?? null) !== null) {
                    continue;
                }
                $installed = isset($locked[$package]) && is_dir("{$this->path}/vendor/{$package}");
                if (($found = $once($this->decisions->holdsBack($package, $other, $old, $new, $installed, $this->usagesOf($package), $through))) !== null) {
                    return $found;
                }
            }
        }

        // A requirement with no Laravel constraint of its own, held by a package of its family that has one
        // (arcanedev/log-viewer → arcanedev/support: illuminate/support ^11.0).
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            if (!preg_match_all('#Root composer\.json requires ([a-z0-9_.-]+/[a-z0-9_.-]+)#', $problem, $roots) || !str_contains($problem, 'Only one of these can be installed: ')) {
                continue;
            }
            $owners = array_values(array_filter($roots[1], static fn (string $r) => isset($direct[$r]) && $r !== 'laravel/framework'));
            $owner = $owners[0] ?? null;
            if (count($owners) !== 1 || !preg_match('#' . preg_quote($owner, '#') . '(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? ([a-z0-9_.-]+/[a-z0-9_.-]+) #', $problem, $via)
                || !preg_match('#' . preg_quote($via[1], '#') . '(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? (?:illuminate/[a-z-]+|laravel/framework) (\S+)#', $problem, $wants)
                || !isset($locked[$owner], $locked[$via[1]])) {
                continue;
            }
            $decision = $this->decisions->blockedPackage($owner, "It needs {$via[1]}, whose newest release still asks for Laravel {$wants[1]}.", $next, true, $this->usagesOf($owner), null, null, PackageUsages::loadsItself($this->path, $owner), $via[1]);
            if (($found = $once($decision)) !== null) {
                return $found;
            }
        }

        // A requirement that only asks for an older psr/log than Laravel's Monolog: a fork takes the newer one, whose only
        // change is types that matter to who writes a logger.
        preg_match_all('#([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| (?:v?[0-9]|dev-)[^ ]*) requires? psr/log ((?:(?! -> ).)+?) -> satisfiable#', $flat, $m, PREG_SET_ORDER);
        foreach (preg_match('/only one of these can be installed: psr\/log\[|don\'t install psr\/log /', $flat) ? [...$m, ...self::silentlyOnOldLog($this->path, $flat)] : [] as [, $package, $wants]) {
            if (!isset($direct[$package], $locked[$package]) || is_dir("{$this->path}/packages/{$package}") || !is_dir("{$this->path}/vendor/{$package}")
                || \Composer\Semver\Semver::satisfies('3.0.0', $wants)
                // The release installed now is the one a fork keeps: it must be the one asking, not another package under it.
                || !str_contains((string) @file_get_contents("{$this->path}/vendor/{$package}/composer.json"), '"psr/log"')) {
                continue;
            }
            // A logger of its own has to follow psr/log 3's types: its fork needs work, not only a wider constraint.
            $decision = self::implementsLogger("{$this->path}/vendor/{$package}")
                ? $this->decisions->holdsBack($package, 'psr/log', $wants, '^3.0', true, $this->usagesOf($package), loadsItself: PackageUsages::loadsItself($this->path, $package))
                : $this->decisions->blockedPackage($package, "It asks for psr/log {$wants}, and Laravel {$next} needs a newer one.", $next, true, $this->usagesOf($package), null, null, PackageUsages::loadsItself($this->path, $package));
            if (($found = $once($decision)) !== null) {
                return $found;
            }
        }

        // Two of the app's requirements ask for two majors of a package it does not require itself (scottlaurent/accounting
        // wants moneyphp/money 3, Cashier 16 wants 4), and the newest release of the first still asks for the older one.
        foreach (self::majorsApart($flat) as [$holds, $shared, $old, $new]) {
            if (!isset($direct[$holds], $project->dependencies[$holds]) || $shared === 'phpunit/phpunit' || is_dir("{$this->path}/packages/{$holds}")
                || ($latest = $this->compatibility->check([$holds => $project->dependencies[$holds]], $next, $php)[$holds]->latestCompatible ?? null) === null
                || ($this->compatibility->requiresOf($holds, $latest)[$shared] ?? null) !== $old) {
                continue;
            }
            $installed = isset($locked[$holds]) && is_dir("{$this->path}/vendor/{$holds}");
            if (($found = $once($this->decisions->holdsBack($holds, $shared, $old, $new, $installed, $this->usagesOf($holds)))) !== null) {
                return $found;
            }
        }

        // The same when Composer names only the first of the two (jenssegers/agent wants mobiledetectlib 2, Jetstream 5
        // wants 4 and is just listed as required): what the other one asks for is read from its newest release.
        foreach (self::askedAlone($flat, array_keys($direct)) as [$holds, $shared, $old, $others]) {
            if (!isset($project->dependencies[$holds]) || $shared === 'phpunit/phpunit' || is_dir("{$this->path}/packages/{$holds}")
                || ($latest = $this->compatibility->check([$holds => $project->dependencies[$holds]], $next, $php)[$holds]->latestCompatible ?? null) === null
                || ($this->compatibility->requiresOf($holds, $latest)[$shared] ?? null) !== $old) {
                continue;
            }
            foreach ($others as $other) {
                $newest = isset($project->dependencies[$other]) ? $this->compatibility->check([$other => $project->dependencies[$other]], $next, $php)[$other]->latestCompatible ?? null : null;
                $new = $newest !== null ? $this->compatibility->requiresOf($other, $newest)[$shared] ?? null : null;
                if ($new === null || !self::asksForNewer($old, $new)) {
                    continue;
                }
                $installed = isset($locked[$holds]) && is_dir("{$this->path}/vendor/{$holds}");
                // Only its provider and alias listed in config/app.php, and a provider that adds nothing to the app: not used.
                $usages = PackageUsages::loadsItself($this->path, $holds) ? $this->usagesOf($holds) : array_values(array_diff($this->usagesOf($holds), ['config/app.php']));
                if (($found = $once($this->decisions->holdsBack($holds, $shared, $old, $new, $installed, $usages))) !== null) {
                    return $found;
                }
            }
        }

        // 4. One of the app's requirements, in every release, asks for a dependency whose releases are all vulnerable.
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            preg_match_all('#([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| (?:v?[0-9]|dev-)[^ ]*) requires? ([a-z0-9_.-]+/[a-z0-9_.-]+) ((?:(?! -> ).)+?) -> found [^ ]+?\[[^\]]*\] but these were not loaded, because they are affected by security advisories \(([^)]*)\)#', $problem, $m, PREG_SET_ORDER);
            preg_match_all('#Root composer\.json requires ([a-z0-9_.-]+/[a-z0-9_.-]+)#', $problem, $roots);
            $owners = array_values(array_unique(array_filter($roots[1], static fn (string $r) => isset($direct[$r]) && $r !== 'laravel/framework')));
            foreach (array_reverse($m) as [, $package, $other, $old, $list]) { // the newest releases come last
                $through = null;
                // Further down (Monica: countries-laravel → coollection → ia-collection → Carbon 2): the requirement of the app it starts from.
                if (!isset($direct[$package]) && count($owners) === 1) {
                    [$through, $package] = [$package, $owners[0]];
                }
                if (!isset($direct[$package]) || $package === 'laravel/framework' || isset($direct[$other])) {
                    continue;
                }
                $latest = $this->compatibility->check([$other => new Dependency($other, '*', null, false)], $next, $php)[$other]->latestCompatible ?? null;
                $new = $latest !== null ? self::newerMajor($old, $latest) : null;
                if ($new === null) {
                    continue;
                }
                $installed = isset($locked[$package]) && is_dir("{$this->path}/vendor/{$package}");
                if (($found = $once($this->decisions->holdsBack($package, $other, $old, $new, $installed, $this->usagesOf($package), $through, self::advisoryIds($list)))) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * The same requirement when Composer only names it, and says "don't install psr/log 3" without who asks for the older
     * one (paypal/rest-api-sdk-php, whose one release left wants psr/log 1): read from the installed package.
     *
     * @return list<array{string, string, string}> as the lines of the message: all of it, the package, what it asks for
     */
    private static function silentlyOnOldLog(string $path, string $flat): array
    {
        $found = [];
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            if (!str_contains($problem, "don't install psr/log ")) {
                continue;
            }
            preg_match_all('#Root composer\.json requires ([a-z0-9_.-]+/[a-z0-9_.-]+) [^\[]*?-> satisfiable by \1\[([^\]]*)\]#', $problem, $roots, PREG_SET_ORDER);
            foreach ($roots as [$line, $package, $versions]) {
                $json = json_decode((string) @file_get_contents("{$path}/vendor/{$package}/composer.json"), true);
                $wants = $json['require']['psr/log'] ?? null;
                // Only while the release installed is the one Composer would take: a newer one may ask for something else.
                if ($package !== 'laravel/framework' && is_string($wants) && ltrim(trim($versions), 'v') === ltrim((string) (self::locked($path)[$package] ?? ''), 'v')) {
                    $found[] = [$line, $package, $wants];
                }
            }
        }

        return $found;
    }

    /**
     * The app's requirements held by a package of theirs: its older releases are blocked for vulnerabilities and the
     * newer ones need a newer PHP (koel → saloonphp/xml-wrangler → veewee/xml 3.4+: ~8.3.0), or they all need one
     * (Lychee → phpstan-lychee → slam/phpstan-extensions: ~8.3.0 at least).
     *
     * @param list<string> $direct
     * @return array<string, array{string, string}> requirement => [the package, the lowest PHP it needs]
     */
    private static function indirectPhpNeeds(string $flat, array $direct, string $php, string $maxPhp): array
    {
        $needs = [];
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            // Without blocked releases, PHP must be the only obstacle: any other conflict would still be there after it.
            $onlyPhp = !preg_match('/but (?:it|these|they) (?:conflicts?|were not loaded|does not match|do not match)|could not be found|conflicts? with/', $problem);
            if ((!str_contains($problem, 'affected by security advisories') && !$onlyPhp) || !preg_match('#Root composer\.json requires ([a-z0-9_.-]+/[a-z0-9_.-]+)#', $problem, $root)
                || !in_array($root[1], $direct, true) || $root[1] === 'laravel/framework') {
                continue;
            }
            preg_match_all('#([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? php (?:\^|>=|~)\s*(\d+\.\d+)[^>]*?-> your php version#', $problem, $m, PREG_SET_ORDER);
            foreach ($m as [, $package, $minor]) {
                if (!str_starts_with($package, 'illuminate/') && version_compare($minor, $php, '>') && version_compare($minor, $maxPhp, '<=')
                    && (!isset($needs[$root[1]]) || version_compare($minor, $needs[$root[1]][1], '<'))) {
                    $needs[$root[1]] = [$package, $minor];
                }
            }
        }

        return $needs;
    }

    /**
     * @param list<string> $direct the app's requirements
     * @return array<string, string> requirement => the package of its that accepts only older Laravel components
     */
    private static function heldToOldLaravel(string $flat, int $laravel, array $direct): array
    {
        $held = [];
        foreach (preg_split('/Problem \d+/', $flat) ?: [] as $problem) {
            if (!preg_match('#laravel/framework replaces illuminate/#', $problem)) {
                continue;
            }
            preg_match_all('#- ([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? illuminate/[a-z-]+ ([^>]+?) ->#', $problem, $m, PREG_SET_ORDER);
            foreach ($m as [, $package, $wants]) {
                try {
                    if (in_array($package, $direct, true) || \Composer\Semver\Semver::satisfies("{$laravel}.99.0", $wants)) {
                        continue;
                    }
                } catch (\UnexpectedValueException) {
                    continue;
                }
                if (preg_match('#- ([a-z0-9_.-]+/[a-z0-9_.-]+)(?:\[[^\]]*\]| v?[0-9][^ ]*) requires? ' . preg_quote($package, '#') . ' #', $problem, $owner) && in_array($owner[1], $direct, true)) {
                    $held[$owner[1]] = $package;
                }
            }
        }

        return $held;
    }

    /** @return list<string> the constraints other packages put on this one in a Composer problem ("cashier v16.0 requires stripe/stripe-php ^17.4|^18.0 -> …") */
    private static function constraintsAsked(string $problem, string $package): array
    {
        preg_match_all('/(?<!composer\.json) requires? ' . preg_quote($package, '/') . ' ([^>]+?) ->/', $problem, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * @param string $latest the newest release compatible with the step
     * @param list<string> $asked constraints of the packages that need it
     * @return string $latest, or the newest version those packages accept when none accepts $latest
     */
    private static function noNewerThanAsked(string $latest, array $asked): string
    {
        $newest = null;
        foreach ($asked as $constraint) {
            try {
                if (\Composer\Semver\Semver::satisfies($latest, $constraint)) {
                    return $latest;
                }
            } catch (\UnexpectedValueException) {
                return $latest;
            }
            preg_match_all('/(\d+)(?:\.(\d+))?/', (string) preg_replace('/<\s*[\d.]+|(\d+\.\d+)\.\d+/', '$1', $constraint), $versions, PREG_SET_ORDER);
            foreach ($versions as $v) {
                $version = $v[1] . '.' . ($v[2] ?? '0');
                $newest = $newest === null || version_compare($version, $newest, '>') ? $version : $newest;
            }
        }

        return $newest !== null && version_compare($newest, $latest, '<') ? "{$newest}.0" : $latest;
    }

    /**
     * Local forks Composer does not install because the version forked has security advisories.
     *
     * @param list<string> $forks their folders
     * @return array<string, string> package => advisories
     */
    private static function vulnerableForks(string $output, array $forks): array
    {
        preg_match_all('/found ([a-z0-9_.-]+\/[a-z0-9_.-]+)\[[^\]]*\] but these were not loaded, because they are affected by security advisories \(([^)]*)\)/', (string) preg_replace('/\s+/', ' ', $output), $m, PREG_SET_ORDER);
        $found = [];
        foreach ($m as [, $package, $ids]) {
            if (array_filter($forks, static fn (string $f) => str_ends_with($f, "packages/{$package}")) !== []) {
                $found[$package] = str_replace('"', '', $ids);
            }
        }

        return $found;
    }

    /** @return array<string, string> the versions of the project as it was before the upgrade */
    private function lockedAtStart(): array
    {
        $lock = $this->state === null ? null : json_decode($this->shell->run(['git', 'show', "{$this->state->startBranch}:composer.lock"], $this->path, 30)->output, true);
        $versions = [];
        foreach (is_array($lock) ? [...$lock['packages'] ?? [], ...$lock['packages-dev'] ?? []] : [] as $package) {
            $versions[(string) $package['name']] = ltrim((string) $package['version'], 'v');
        }

        return $versions;
    }

    /** The newest PHP the plan reaches. */
    private function targetPhp(): string
    {
        $php = $this->state->currentPhp;
        foreach ($this->state->steps as $step) {
            if ($step->kind === UpgradeStep::PHP && version_compare($step->to, $php, '>')) {
                $php = $step->to;
            }
        }

        return $php;
    }

    /**
     * The owner chose to run the Laravel step at $i on PHP $to: the next PHP step starts there (or goes, when it
     * ended there), and the step is prepared again on that PHP.
     */
    private function raiseStepPhp(int $i, string $to): void
    {
        $steps = $this->state->steps;
        for ($j = $i + 1; $j < count($steps); $j++) {
            if ($steps[$j]->kind !== UpgradeStep::PHP) {
                continue;
            }
            if (version_compare($steps[$j]->to, $to, '<=')) {
                array_splice($steps, $j, 1);
            } else {
                $steps[$j] = new UpgradeStep(UpgradeStep::PHP, $to, $steps[$j]->to, $steps[$j]->reason, $steps[$j]->via, $steps[$j]->insecureTarget);
            }
            break;
        }
        $this->state->steps = array_values($steps);
        // No binary for $to is needed when the step already runs on a newer PHP: only the lock's floor rises.
        $this->raisedPhp = $to;
        $this->raisedSteps[$i] = $to;
        $label = $steps[$i]->label();
        $this->io->writeln("{$label} runs on PHP {$to}, by your choice.");
        $note = "{$label} runs on PHP {$to}: switch the servers to PHP {$to} with this deploy.";
        if (!in_array($note, $this->toReview, true)) {
            $this->toReview[] = $note;
        }
        $this->saveState();
    }

    /** @return list<string> app files that use the package */
    private function usagesOf(string $package): array
    {
        return PackageUsages::find($this->path, $package);
    }

    /** True when the app's code finds the same classes in the package's successor. */
    private function sameApi(string $package, string $successor): bool
    {
        $json = json_decode((string) @file_get_contents("{$this->path}/vendor/{$package}/composer.json"), true);
        $own = array_map('strval', array_keys(($json['autoload']['psr-4'] ?? []) + ($json['autoload']['psr-0'] ?? [])));

        return PackageCompatibility::sameNamespaces($own, $this->compatibility->namespaces($successor));
    }

    /**
     * The local forks of earlier steps (packages/, made with --fork-unmaintained or a decision) accept this major too:
     * their Laravel and Symfony constraints were widened for the major they were made for only.
     */
    private function widenLocalForks(int $major): void
    {
        $symfony = $this->skeleton['_symfony'][(string) $major] ?? null;
        foreach (glob("{$this->path}/packages/*/*/composer.json") ?: [] as $file) {
            $json = json_decode((string) file_get_contents($file), true);
            if (!is_array($json) || !isset($json['version'])) {
                continue; // not a fork Gradus made (those carry the version they were copied at)
            }
            $changed = false;
            foreach (['require', 'require-dev'] as $section) {
                foreach ($json[$section] ?? [] as $package => $constraint) {
                    $wanted = ($package === 'laravel/framework' || str_starts_with($package, 'illuminate/')) ? "^{$major}.0"
                        : ($package === 'nesbot/carbon' && $major >= 11 ? '^3.0' : ($this->followsSymfony($package) ? $symfony : null));
                    if ($wanted === null || $section === 'require-dev' || str_contains((string) $constraint, explode(' ', $wanted)[0])) {
                        continue;
                    }
                    $json[$section][$package] = "{$constraint} || {$wanted}";
                    $changed = true;
                }
            }
            if ($changed) {
                file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $this->io->writeln('  ' . ($json['name'] ?? basename(dirname($file))) . ": local fork now accepts Laravel {$major}.");
            }
        }
    }

    /**
     * Back to the last commit's composer.json and lock, without the local forks this step made. An install that did run
     * also published files again (Filament's assets): left there, --resume would refuse the tree as changed.
     */
    private function restoreComposerFiles(): void
    {
        $this->shell->run(['git', 'checkout', '--', 'composer.json', 'composer.lock', ...LocalModules::files($this->path)], $this->path, 60);
        if (is_dir("{$this->path}/packages")) {
            $this->shell->run(['git', 'checkout', '--', 'packages'], $this->path, 60);
        }
        foreach ($this->forks as $fork) {
            $this->shell->run(['rm', '-rf', $fork], $this->path, 60);
        }
        $this->forks = [];
        $this->git->restorePublishedAssets();
    }

    /** The network, not the app: the tree goes back to the last commit, so the upgrade can go on from here later. */
    private function packagistSilent(TransportExceptionInterface $e): UpgradeFailed
    {
        $this->restoreComposerFiles();

        return new UpgradeFailed("Packagist did not answer, also when asked again ({$e->getMessage()}). Nothing is wrong with the app: check the connection, then run upgrade --resume.");
    }

    /** @return array{dev: bool, constraint: string}|null how composer.json requires a package */
    private static function requiredIn(string $path, string $package): ?array
    {
        foreach ([false, true] as $dev) {
            if (($constraint = LocalModules::requirements($path, $dev)[$package] ?? null) !== null) {
                return ['dev' => $dev, 'constraint' => $constraint];
            }
        }

        return null;
    }

    /** The newest patch of a PHP minor (8.1 → 8.1.34): packages such as roave/security-advisories refuse old patches. */
    private function platformVersion(string $minor): string
    {
        $latest = (string) ($this->catalog->php($minor)['latest'] ?? '');

        return preg_match('/^\d+\.\d+\.\d+$/', $latest) ? $latest : $minor;
    }

    private function verifierLoginPath(): string
    {
        $dir = $this->options->baselineDir ?? "{$this->path}/.gradus/baseline";

        return is_file("{$dir}/baseline.json") ? (Baseline::load($dir)->login?->loginPath ?? '/login') : '/login';
    }

    /** @return list<string> */
    private static function pageHint(string $message): array
    {
        return ["  {$message}", '  Open the login page on this step to see the error (a fatal error often comes first in the page or in storage/logs).'];
    }

    /** @return array<string, string> locked package versions, without the leading v */
    /** A version from a branch, not a release: dev-main, 8.x-dev, 2.1.x-dev. */
    public static function isDevelopment(string $version): bool
    {
        return str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');
    }

    /**
     * Packages the step moved from a release onto a development branch (an app with minimum-stability dev, whose
     * releases are blocked or missing): it installs today, but changes under you. Listed for review.
     *
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    private function reviewDevelopmentBranches(array $before, array $after): void
    {
        foreach (array_unique($this->composer->pluginsTurnedOff) as $plugin) {
            $this->toReview[] = "{$plugin} came with an update and contains a Composer plugin, which composer.json said nothing about: left off (config.allow-plugins). Turn it on if you want it.";
        }
        $this->composer->pluginsTurnedOff = [];
        $moved = [];
        foreach ($after as $package => $version) {
            if (self::isDevelopment($version) && !self::isDevelopment($before[$package] ?? '')) {
                $moved[] = "{$package} {$version}";
            }
        }
        if ($moved !== []) {
            $this->toReview[] = 'Now on a development branch, not a release (composer.json allows minimum-stability dev): ' . implode(', ', $moved)
                . '. It changes whenever its branch does: require a release instead once there is one Composer allows.';
        }
    }

    public static function locked(string $path): array
    {
        $lock = json_decode((string) @file_get_contents("{$path}/composer.lock"), true) ?: [];
        $versions = [];
        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            $versions[(string) $package['name']] = ltrim((string) $package['version'], 'v');
        }

        return $versions;
    }

    /** The lowest PHP a release Composer wanted requires ("… require php ^8.3 -> your php version (8.2.0 …"), if any. */
    private static function phpNeededBy(string $output): ?string
    {
        preg_match_all('/requires? php (?:\^|>=|~)\s*(\d+\.\d+)[^\n]*your php version/', $output, $m);
        if ($m[1] === []) {
            return null;
        }
        usort($m[1], 'version_compare');

        return $m[1][0];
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
