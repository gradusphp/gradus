<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * intervention/imagecache is abandoned without a successor and does not install with newer Laravel majors
 * (data/replacements.json removes it). Its Image::cache() only stored the result of an intervention/image chain; the
 * chain itself runs the same without it:
 *
 *     Image::cache(function ($image) use ($path) { $image->make($path)->resize(64, 64)->encode(); })
 *     (function () use ($path) { $image = app('image'); return (string) $image->make($path)->resize(64, 64)->encode(); })()
 *
 * Same image data, computed on each call instead of read from the cache. A callback of another shape is listed.
 */
final class InterventionImageCacheRule implements CodeRule
{
    public function id(): string
    {
        return 'intervention-imagecache';
    }

    public function title(): string
    {
        return 'intervention/imagecache removed: Image::cache() callbacks run their intervention/image chain directly';
    }

    public function appliesTo(StepContext $step): bool
    {
        return isset($step->lockedBefore['intervention/imagecache']) && !isset($step->lockedAfter['intervention/imagecache']);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'modules', 'routes']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'cache(') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof Expr\StaticCall || !$node->class instanceof \PhpParser\Node\Name || !$node->name instanceof \PhpParser\Node\Identifier
                    || strcasecmp($node->name->toString(), 'cache') !== 0
                    || !in_array(ltrim(strtolower(($node->class->getAttribute('resolvedName') ?? $node->class)->toString()), '\\'), ['image', 'intervention\image\facades\image'], true)) {
                    continue;
                }
                $line = $node->getStartLine();
                $closure = $node->args[0]->value ?? null;
                $body = $closure instanceof Expr\Closure ? $closure->stmts : [];
                $last = end($body);
                if (!$closure instanceof Expr\Closure || count($closure->params) !== 1 || !$closure->params[0]->var instanceof Expr\Variable
                    || !is_string($closure->params[0]->var->name) || !$last instanceof Stmt\Expression || !self::rootedAt($last->expr, $closure->params[0]->var->name)) {
                    $notes[] = "{$relative}:{$line}: Image::cache() from intervention/imagecache, removed: call the intervention/image chain directly.";
                    continue;
                }
                $var = $closure->params[0]->var->name;
                $returnsObject = isset($node->args[2]) && $node->args[2]->value instanceof Expr\ConstFetch && strtolower($node->args[2]->value->name->toString()) === 'true';
                $first = $body[0];
                $indent = self::indentOf($code, $first->getStartFilePos());

                // "Image::cache(" → "(", the callback's parameter goes, the image manager takes its name.
                $edits->replace($node->getStartFilePos(), $closure->getStartFilePos(), '(');
                $param = $closure->params[0];
                $edits->replace($param->getStartFilePos(), $param->getEndFilePos() + 1, '');
                $return = $returnsObject ? 'return ' : 'return (string) ';
                // A body on one line stays on one line.
                $manager = "\${$var} = app('image');" . ($indent === '' ? ' ' : "\n{$indent}");
                if ($first === $last) {
                    $edits->insert($first->getStartFilePos(), $manager . $return);
                } else {
                    $edits->insert($first->getStartFilePos(), $manager);
                    $edits->insert($last->getStartFilePos(), $return);
                }
                // ", 10, true)" (lifetime, return object) → ")()": the closure is called right away.
                $edits->replace($closure->getEndFilePos() + 1, $node->getEndFilePos() + 1, ')()');
            }
            if (!$edits->isEmpty()) {
                $new = $edits->applyTo($code);
                if (SourceEdits::parse($new) !== null) {
                    file_put_contents($absolute, $new);
                    $changed[] = $relative;
                }
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** The expression is a method chain on $var: $image->make(...)->resize(...)->encode(). */
    private static function rootedAt(Expr $expr, string $var): bool
    {
        while ($expr instanceof Expr\MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\Variable && $expr->name === $var;
    }

    private static function indentOf(string $code, int $offset): string
    {
        $lineStart = strrpos(substr($code, 0, $offset), "\n");
        $prefix = substr($code, $lineStart === false ? 0 : $lineStart + 1, $offset - ($lineStart === false ? 0 : $lineStart + 1));

        return preg_match('/^[ \t]*$/', $prefix) ? $prefix : '';
    }
}
