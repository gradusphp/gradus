<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Laravel 12's HasUuids makes UUIDv7 keys; up to Laravel 11 it made ordered UUIDv4 ones. New records would get keys of
 * another kind than the existing ones. The upgrade guide keeps them the same by importing HasVersion4Uuids under the
 * old name, so the models do not change:
 *
 *     use Illuminate\Database\Eloquent\Concerns\HasUuids;   →   use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
 *
 * HasVersion7Uuids, removed, becomes HasUuids, which now does the same.
 */
final class OrderedUuidsRule implements CodeRule
{
    private const NS = 'Illuminate\\Database\\Eloquent\\Concerns\\';

    public function id(): string
    {
        return 'laravel12-ordered-uuids';
    }

    public function title(): string
    {
        return 'Laravel 12: models keep ordered UUIDv4 keys (HasVersion4Uuids as HasUuids)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $renames = ['hasuuids' => 'HasVersion4Uuids', 'hasversion7uuids' => 'HasUuids'];
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/HasUuids|HasVersion7Uuids/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if ($node instanceof Stmt\UseUse && $node->getAttribute('parent') instanceof Stmt\Use_) {
                    $short = self::short($node->name);
                    if ($short === null) {
                        continue;
                    }
                    // Imported under the name the class body already uses.
                    $alias = $node->alias?->toString() ?? $node->name->getLast();
                    if ($short === 'hasuuids' && strcasecmp($alias, 'HasVersion7Uuids') === 0) {
                        continue; // what this rule made of HasVersion7Uuids: already done
                    }
                    $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, self::NS . $renames[$short] . " as {$alias}");
                } elseif ($node instanceof Stmt\TraitUse) {
                    foreach ($node->traits as $trait) {
                        $short = $trait->isFullyQualified() || str_contains($trait->toString(), '\\') ? self::short(new Name(ClassIndex::resolved($trait))) : null;
                        if ($short !== null) {
                            $edits->replace($trait->getStartFilePos(), $trait->getEndFilePos() + 1, '\\' . self::NS . $renames[$short]);
                        }
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** 'hasuuids' or 'hasversion7uuids' when the name is one of the two traits, else null. */
    private static function short(Name $name): ?string
    {
        $full = strtolower(ltrim($name->toString(), '\\'));

        return in_array($full, [strtolower(self::NS) . 'hasuuids', strtolower(self::NS) . 'hasversion7uuids'], true) ? substr($full, strlen(self::NS)) : null;
    }
}
