<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use PhpParser\Node\Stmt;

/** Adds lines at the start of AppServiceProvider::boot(), where Laravel apps configure the framework and its packages. */
final class ProviderBoot
{
    public const FILE = 'app/Providers/AppServiceProvider.php';

    /** @return bool false when the app has no such method: nothing is written */
    public static function prepend(string $projectPath, string $comment, string $line): bool
    {
        $code = (string) @file_get_contents("{$projectPath}/" . self::FILE);
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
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

            return file_put_contents("{$projectPath}/" . self::FILE, $edits->applyTo($code)) !== false;
        }

        return false;
    }
}
