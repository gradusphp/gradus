<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Laravel 13 renamed the Bootstrap 3 pagination views: pagination::default is pagination::bootstrap-3, and
 * pagination::simple-default is pagination::simple-bootstrap-3. References to the old names are renamed (PHP and
 * Blade). An app that published and customized the old views (resources/views/vendor/pagination/default.blade.php)
 * gets a copy under the new name, or Laravel 13 would show its own instead of the app's.
 */
final class PaginationViewNamesRule implements CodeRule
{
    private const NAMES = ['default' => 'bootstrap-3', 'simple-default' => 'simple-bootstrap-3'];

    public function id(): string
    {
        return 'laravel13-pagination-views';
    }

    public function title(): string
    {
        return 'Laravel 13: pagination::default and simple-default are bootstrap-3 and simple-bootstrap-3 (published views kept)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $files = [...PhpFiles::in($projectPath, ['app', 'config', 'routes', 'src']), ...BladeFiles::in($projectPath)];
        foreach ($files as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace_callback('/([\'"])pagination::(simple-default|default)\1/', static fn (array $m) => $m[1] . 'pagination::' . self::NAMES[$m[2]] . $m[1], $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        $published = "{$projectPath}/resources/views/vendor/pagination";
        foreach (self::NAMES as $old => $new) {
            if (is_file("{$published}/{$old}.blade.php") && !is_file("{$published}/{$new}.blade.php")) {
                copy("{$published}/{$old}.blade.php", "{$published}/{$new}.blade.php");
                $changed[] = "resources/views/vendor/pagination/{$new}.blade.php";
            }
        }

        return new RuleOutcome($changed);
    }
}
