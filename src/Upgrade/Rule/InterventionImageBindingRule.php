<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Laravel 13 has an image service of its own, registered as 'image': the name Intervention Image 2, and the Laravel
 * package of Intervention Image 3, have always used. The framework's is deferred, so it is loaded when 'image' is first
 * asked for and takes the package's place: Image::make() ends in "undefined method", and an injected ImageManager is
 * the framework's. No page shows it until one handles an image. Later releases of the package use another name.
 */
final class InterventionImageBindingRule implements CodeRule
{
    private const LINE = "\$this->app->removeDeferredServices(['image']);";
    private const COMMENT = "'image' stays Intervention Image's: Laravel 13 has a service of its own with that name.";

    public function id(): string
    {
        return 'laravel13-intervention-image';
    }

    public function title(): string
    {
        return "Laravel 13: 'image' stays Intervention Image's, not the framework's new image service";
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(13) && (isset($step->lockedAfter['intervention/image']) || isset($step->lockedAfter['intervention/image-laravel']));
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        if (!self::takesTheName($projectPath, $step)) {
            return new RuleOutcome();
        }
        if (ProviderBoot::prepend($projectPath, self::COMMENT, self::LINE)) {
            return new RuleOutcome([ProviderBoot::file($projectPath)]);
        }

        return new RuleOutcome([], ["Laravel 13 has its own 'image' service, which takes the place of Intervention Image's: Image::make() and an injected ImageManager fail. Put this in the boot() of a service provider: " . self::LINE]);
    }

    private static function takesTheName(string $projectPath, StepContext $step): bool
    {
        if (preg_match('/^v?2\./', $step->lockedAfter['intervention/image'] ?? '')) {
            return true;
        }

        return preg_match('/\bBINDING\s*=\s*[\'"]image[\'"]/', (string) @file_get_contents("{$projectPath}/vendor/intervention/image-laravel/src/Facades/Image.php")) === 1;
    }
}
