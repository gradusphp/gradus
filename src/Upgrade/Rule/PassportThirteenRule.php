<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Passport 13 (its upgrade guide): the model that has HasApiTokens also implements OAuthenticatable, and Passport no
 * longer brings the page where a user lets an app in. The page the app published is named as its own; an app that used
 * Passport's needs one, so it is said.
 */
final class PassportThirteenRule implements CodeRule
{
    private const CONTRACT = 'Laravel\Passport\Contracts\OAuthenticatable';
    /** What the trait gives for the contract. A model with its own version of one may not match it: a person looks. */
    private const METHODS = ['oauthapps', 'tokens', 'tokencan', 'tokencant', 'createtoken', 'currentaccesstoken', 'withaccesstoken', 'getprovidername'];

    public function id(): string
    {
        return 'passport13-contract-view';
    }

    public function title(): string
    {
        return 'Passport 13: the user model implements OAuthenticatable, the authorization page is named by the app';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('laravel/passport', 13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $named = false;
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $named = $named || preg_match('/Passport::(?:authorizationView|viewPrefix|ignoreRoutes)\s*\(/', $code) === 1;
            if (!str_contains($code, 'Laravel\Passport\HasApiTokens') || str_contains($code, 'OAuthenticatable') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if ($node instanceof Stmt\Class_ && $node->name !== null && self::hasApiTokens($node) && self::signsIn($node)
                    && array_filter($node->getMethods(), static fn (Stmt\ClassMethod $m) => in_array($m->name->toLowerString(), self::METHODS, true)) === []) {
                    $last = $node->implements !== [] ? $node->implements[array_key_last($node->implements)] : ($node->extends ?? $node->name);
                    $edits->insert($last->getEndFilePos() + 1, ($node->implements !== [] ? ', ' : ' implements ') . '\\' . self::CONTRACT);
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }
        if ($named) {
            return new RuleOutcome($changed);
        }
        $published = (glob("{$projectPath}/resources/views/vendor/passport/authorize.*") ?: []) !== [];
        if ($published && ProviderBoot::prepend($projectPath, 'Passport 13 no longer looks for this page by itself.', "\\Laravel\\Passport\\Passport::authorizationView('vendor.passport.authorize');")) {
            return new RuleOutcome([...$changed, ProviderBoot::FILE]);
        }

        return new RuleOutcome($changed, ["Passport 13 no longer brings the page where users let another app in (/oauth/authorize answers 500 without it). If the app signs users in to others, make the page and name it in the boot() of a service provider: Passport::authorizationView('auth.oauth.authorize')."]);
    }

    /** The contract is also Laravel's Authenticatable: the model must be one already. */
    private static function signsIn(Stmt\Class_ $class): bool
    {
        $names = $class->extends !== null ? [$class->extends, ...$class->implements] : $class->implements;

        return array_filter($names, static fn (Name $n) => in_array(strtolower(ClassIndex::resolved($n)), ['illuminate\foundation\auth\user', 'illuminate\contracts\auth\authenticatable'], true)) !== [];
    }

    private static function hasApiTokens(Stmt\Class_ $class): bool
    {
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                if ($trait instanceof Name && strcasecmp(ClassIndex::resolved($trait), 'Laravel\Passport\HasApiTokens') === 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
