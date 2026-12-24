<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Upgrade\Decision\DecisionCatalog;
use Gradus\Upgrade\Decision\NeedsDecision;
use PHPUnit\Framework\TestCase;

final class DecisionTest extends TestCase
{
    private const MONICA_FAILURE = <<<'TXT'
          Problem 1
            - Root composer.json requires asbiin/laravel-adorable ^1.0 -> satisfiable by asbiin/laravel-adorable[1.1.1].
            - asbiin/laravel-adorable 1.1.1 requires intervention/image ^2.7 -> found intervention/image[2.7.0, 2.7.1, 2.7.2] but it conflicts with your root composer.json require (^4.0).
          Problem 2
            - Root composer.json requires laravolt/avatar ^6.5 -> satisfiable by laravolt/avatar[6.5.0, 6.5.1].
            - laravolt/avatar[6.5.0, 6.5.1] require intervention/image ^4.0 -> found intervention/image[4.0.0, 4.4.1] but it conflicts with your root composer.json require (^2.3).
        TXT;

    public function testAKnownChoiceIsRecognizedFromComposersFailure(): void
    {
        $found = (new DecisionCatalog())->known(self::MONICA_FAILURE,
            ['intervention/image' => '^2.3', 'laravolt/avatar' => '^6.5', 'asbiin/laravel-adorable' => '^1.0'],
            ['intervention/image' => '2.7.2']);

        self::assertNotNull($found);
        [$decision, $dependents] = $found;
        self::assertSame('intervention-image', $decision->id);
        self::assertSame(['laravolt/avatar'], $dependents, 'only the packages that need the new major');
        self::assertSame('upgrade', $decision->recommended);
        self::assertSame([['require', 'intervention/image', '^4.0']], array_slice($decision->option('upgrade')->actions, 0, 1));
        self::assertSame([['fork-dependents']], $decision->option('stay')->actions);
        self::assertStringContainsString('laravolt/avatar', $decision->problem);
        self::assertStringContainsString('--decide=intervention-image=upgrade', $decision->describe());
    }

    public function testAKnownChoiceIsAskedBeforeTheToolMovesThePackageAcrossThatMajor(): void
    {
        $catalog = new DecisionCatalog();
        $d = $catalog->forBump('intervention/image', '2.5.1', '^4.0');
        self::assertSame('intervention-image', $d?->id);
        self::assertNull($catalog->forBump('intervention/image', '2.5.1', '^2.7'), 'staying on the major needs no decision');
        self::assertNull($catalog->forBump('intervention/image', '3.1.0', '^4.0'), 'only from below the major the entry is about');
    }

    public function testAKnownChoiceDoesNotApplyOnceTheAppIsOnTheNewMajor(): void
    {
        self::assertNull((new DecisionCatalog())->known(self::MONICA_FAILURE, ['intervention/image' => '^4.0'], ['intervention/image' => '4.4.1']));
        self::assertNull((new DecisionCatalog())->known('nothing about it', ['intervention/image' => '^2.3'], ['intervention/image' => '2.7.2']));
    }

    public function testAnUnusedBlockedPackageIsBestRemovedAndAUsedOneForked(): void
    {
        $catalog = new DecisionCatalog();

        $unused = $catalog->blockedPackage('vendor/old', 'No stable release supports Laravel 12.', 12, true, [], 11);
        self::assertSame('remove', $unused->recommended);
        self::assertStringContainsString('--target=11', $unused->problem);

        $used = $catalog->blockedPackage('vendor/old', 'No stable release supports Laravel 12.', 12, true, ['app/Models/User.php'], null);
        self::assertSame('fork', $used->recommended);
        self::assertSame([['fork', 'vendor/old']], $used->option('fork')->actions);

        $notInstalled = $catalog->blockedPackage('vendor/old', 'x', 12, false, ['app/Models/User.php'], null);
        self::assertNull($notInstalled->option('fork'));
        self::assertSame('remove', $notInstalled->recommended);
    }

    public function testAPackageHoldingAnotherBackCanBeForkedAndPorted(): void
    {
        $d = (new DecisionCatalog())->holdsBack('asbiin/laravel-adorable', 'intervention/image', '^2.7', '^4.0', true, ['app/Models/Contact/Contact.php']);

        self::assertSame('package-asbiin/laravel-adorable', $d->id);
        self::assertSame('fork', $d->recommended);
        self::assertSame(['fork', 'asbiin/laravel-adorable', 'intervention/image', '^4.0'], $d->option('fork')->actions[0]);
        self::assertSame('agent', $d->option('fork')->actions[1][0]);
    }

    public function testAConflictThroughAnIndirectDependencyIsDecidedOnTheAppsPackage(): void
    {
        $d = (new DecisionCatalog())->holdsBack('pragmarx/countries-laravel', 'symfony/translation', '^3.4 || ^4.0 || ^5.0 || ^6.0', '^7.0', true, ['app/Helpers/CountriesHelper.php'], 'nesbot/carbon');

        self::assertStringContainsString('(through nesbot/carbon)', $d->title);
        self::assertNull($d->option('fork'), 'a fork of the app\'s package would still pull in the old dependency');
        self::assertSame('remove', $d->recommended);
    }

    public function testANewerPhpIsRecommendedOnlyWithinTheTarget(): void
    {
        $catalog = new DecisionCatalog();
        $open = $catalog->noSecureRelease('encore/laravel-admin', 'v1.8.19', ['PKSA-1', 'PKSA-2'], ['app/Admin/routes.php']);
        self::assertSame('accept', $open->recommended);
        self::assertSame([['accept-advisories', 'encore/laravel-admin', 'PKSA-1 PKSA-2']], $open->option('accept')->actions);
        self::assertSame('remove', $catalog->noSecureRelease('a/b', '1.0.0', ['PKSA-1'], [])->recommended);

        $within = $catalog->raisePhp('Laravel 12', '8.2', '8.3', ['plank/laravel-mediable' => '^7.0'], true);
        self::assertSame('raise', $within->recommended);
        self::assertSame([['raise-php', '8.3']], $within->option('raise')->actions);

        $beyond = $catalog->raisePhp('Laravel 12', '8.2', '8.4', ['plank/laravel-mediable' => '^7.0'], false);
        self::assertSame('remove-plank-laravel-mediable', $beyond->recommended);
    }

    public function testTheStopMessageIsTheDecision(): void
    {
        $d = (new DecisionCatalog())->blockedPackage('vendor/old', 'No release.', 12, true, ['app/A.php'], null);
        $e = new NeedsDecision($d);

        self::assertStringContainsString('Decision needed: vendor/old has no release for Laravel 12', $e->getMessage());
        self::assertStringContainsString('* fork:', $e->getMessage());
        self::assertStringContainsString('Recommended: fork', $e->getMessage());

        $other = (new DecisionCatalog())->blockedPackage('vendor/unused', 'No release.', 12, true, [], null);
        $both = new NeedsDecision($d, $other);
        self::assertCount(2, $both->decisions);
        self::assertStringContainsString('--decide=package-vendor/old=fork --decide=package-vendor/unused=remove', $both->getMessage());
    }

    public function testADecisionTheAgentFoundIsAskedAndItsAnswerGoesBackToTheAgent(): void
    {
        $reply = <<<'MD'
            I made no changes.

            ## Decision needed: Where the country data comes from now that pragmarx/countries-laravel is gone
            CountriesHelper uses its facade for localized names, cca2/cca3 codes and timezones.
            Nothing installed provides the same data.
            1. Keep pragmarx/countries-laravel as a local fork, its carbon constraint widened — names stay identical
            2. Rewrite CountriesHelper on symfony/intl — maintained, but some country names change
            **Recommended: 1** — users see the same names; replace it later.
            MD;
        $found = \Gradus\Upgrade\AgentFixer::decisionIn($reply);
        self::assertNotNull($found);
        self::assertCount(2, $found['options']);
        self::assertSame(1, $found['recommended']);
        self::assertSame('users see the same names; replace it later.', $found['why'], 'the dash is not cut in half (UTF-8)');
        self::assertNotFalse(json_encode($found));

        $d = (new DecisionCatalog())->fromAgent($found, 'Claude Code');
        self::assertStringStartsWith('agent-', $d->id);
        self::assertSame('1', $d->recommended);
        self::assertSame('Keep pragmarx/countries-laravel as a local fork, its carbon constraint widened', $d->option('1')->label);
        self::assertSame(['some country names change'], array_slice(explode(', but ', $d->option('2')->consequences[0]), 1));
        self::assertSame('agent', $d->option('2')->actions[0][0]);
        self::assertStringContainsString('Implement this choice', $d->option('2')->actions[0][1]);
        self::assertNull(\Gradus\Upgrade\AgentFixer::decisionIn('Fixed 3 files.'));
    }

    public function testAPackageHeldByOneOfItsOwnIsForkedWithIt(): void
    {
        $d = (new DecisionCatalog())->blockedPackage('arcanedev/log-viewer', 'It needs arcanedev/support.', 12, true, ['config/log-viewer.php'], null, null, true, 'arcanedev/support');

        self::assertSame('fork', $d->recommended);
        self::assertSame([['fork', 'arcanedev/log-viewer'], ['fork', 'arcanedev/support']], $d->option('fork')?->actions);
    }

    public function testASecureReleaseMadeForALaterHostIsTheOwnersChoice(): void
    {
        $decision = (new \Gradus\Upgrade\Decision\DecisionCatalog([]))->secureNeedsNewerHost('acme/lockscreen', '1.1.1', ['PKSA-1'], '3.6.0', 'filament/filament', '^3.3', '^4.0|^5.0', ['app/Panel.php']);

        self::assertSame('advisories-acme/lockscreen', $decision->id);
        self::assertSame(['accept', 'remove', 'follow'], array_map(static fn ($o) => $o->id, $decision->options));
        self::assertSame([], $decision->option('follow')->actions, 'the move Gradus would have made goes on');
        self::assertSame('accept', $decision->recommended);
    }

    public function testARecentAdvisoryIsWaitedForOrAcceptedAndNothingIsRemovedForIt(): void
    {
        $catalog = new DecisionCatalog();
        $recent = ['advisories' => ['PKSA-1' => ['title' => 'DoS', 'link' => 'https://example.test/a', 'reported' => '2026-12-23', 'days' => 1, 'affected' => '>=3.4.0,<5.16.0']], 'fixedIn' => '5.16.0'];
        $d = $catalog->recentAdvisory('openspout/openspout', '^4.23', $recent, 'filament/actions', 'v4.28.0');

        self::assertSame('advisories-openspout/openspout', $d->id);
        self::assertSame(['wait', 'accept'], array_map(static fn ($o) => $o->id, $d->options));
        self::assertSame('wait', $d->recommended);
        self::assertStringContainsString('5.16.0 fixes it, and filament/actions does not accept it yet', $d->problem);
        self::assertStringContainsString('with the same vulnerability', $d->problem);
        self::assertSame([['accept-advisories', 'openspout/openspout', 'PKSA-1', 'recent']], $d->option('accept')->actions);
        self::assertStringContainsString('does not have this vulnerability today', $catalog->recentAdvisory('openspout/openspout', '^4.23', $recent, null, null)->problem);

        $host = $catalog->secureNeedsNewerHost('acme/lockscreen', '1.1.1', ['PKSA-1'], '3.6.0', 'filament/filament', '^3.3', '^4.0', ['app/Panel.php'], $d);
        self::assertSame(['wait', 'accept', 'follow'], array_map(static fn ($o) => $o->id, $host->options));
        self::assertSame('wait', $host->recommended);
    }

    public function testAnOldAdvisoryCanBeAcceptedToo(): void
    {
        $d = (new DecisionCatalog())->holdsBack('acme/panel', 'acme/sheets', '^4.23', '^5.0', true, ['app/Panel.php'], 'acme/actions', ['PKSA-1']);

        self::assertSame(['remove', 'accept'], array_map(static fn ($o) => $o->id, $d->options));
        self::assertSame('remove', $d->recommended);
        self::assertSame([['accept-advisories', 'acme/sheets', 'PKSA-1']], $d->option('accept')->actions);
    }

    public function testWhatComposerBlocksForAdvisoriesIsReadFromItsMessage(): void
    {
        $read = new \ReflectionMethod(\Gradus\Upgrade\UpgradeRunner::class, 'blockedByAdvisories');
        $why = 'but these were not loaded, because they are affected by security advisories ("PKSA-fzw3-cjhk-3239")';

        self::assertSame([
            ['filament/actions', 'openspout/openspout', '^4.23', ['PKSA-fzw3-cjhk-3239']],
            [null, 'acme/sheets', '^4.0', ['PKSA-fzw3-cjhk-3239']],
        ], $read->invoke(null, "- Root composer.json requires filament/x ^5.0 -> satisfiable by filament/x[5.4.1]. - filament/actions[v5.12.1, ..., v5.12.7] require openspout/openspout ^4.23 -> found openspout/openspout[v4.23.0, ..., v4.33.0] {$why}. "
            . "Problem 2 - Root composer.json requires acme/sheets ^4.0 -> found acme/sheets[v4.0.0] {$why}."));
    }
}
