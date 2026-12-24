<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use PhpParser\Node\Stmt;

/** Adds lines at the start of AppServiceProvider::boot() (written when missing), where Laravel apps configure the framework and its packages. */
final class ProviderBoot
{
    private const FILE = 'app/Providers/AppServiceProvider.php';

    /** Laravel's place for it, or where an app that arranges its folders its own way registers one (App\Base\Providers). */
    public static function file(string $projectPath): string
    {
        if (is_file("{$projectPath}/" . self::FILE)) {
            return self::FILE;
        }
        $registered = @file_get_contents("{$projectPath}/config/app.php") . @file_get_contents("{$projectPath}/bootstrap/providers.php");
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            if (basename($relative) === 'AppServiceProvider.php' && preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', (string) file_get_contents($absolute), $m)
                && str_contains($registered, "{$m[1]}\\AppServiceProvider::class")) {
                return $relative;
            }
        }

        return self::FILE;
    }

    /** @return bool false when the app has no such provider: nothing is written */
    public static function prepend(string $projectPath, string $comment, string $line): bool
    {
        $file = "{$projectPath}/" . self::file($projectPath);
        $code = (string) @file_get_contents($file);
        $provider = null;
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
            // Laravel's own ServiceProvider has no boot(): one of another parent may, and would no longer run.
            if ($node instanceof Stmt\Class_ && $node->extends?->getLast() === 'ServiceProvider' && preg_match('/^use\s+Illuminate\\\\Support\\\\ServiceProvider\s*;/m', $code)) {
                $provider = $node;
            }
            if (!$node instanceof Stmt\ClassMethod || $node->name->toLowerString() !== 'boot' || $node->stmts === null) {
                continue;
            }
            $after = $node->returnType ?? ($node->params !== [] ? $node->params[array_key_last($node->params)] : $node->name);
            $brace = strpos($code, '{', $after->getEndFilePos() + 1);
            if ($brace === false) {
                return false;
            }
            $edits = new SourceEdits();
            $edits->insert($brace + 1, "\n        // {$comment}\n        {$line}" . ($node->stmts === [] ? '' : "\n"));

            return file_put_contents($file, $edits->applyTo($code)) !== false;
        }
        if ($provider !== null) {
            $edits = new SourceEdits();
            $edits->insert($provider->getEndFilePos(), "\n    public function boot()\n    {\n        // {$comment}\n        {$line}\n    }\n");

            return file_put_contents($file, $edits->applyTo($code)) !== false;
        }

        return false;
    }
}
