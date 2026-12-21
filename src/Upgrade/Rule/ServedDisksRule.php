<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Laravel 13 refuses two disks served at the same address ("The [temp] disk conflicts with the [local] disk at
 * [/storage]"), a local disk copied with Laravel 12's 'serve' => true. Laravel 12 registered both routes, and the last
 * one replaced the first: only the last disk was served. The others stop asking to be, as they already were not.
 */
final class ServedDisksRule implements CodeRule
{
    public function id(): string
    {
        return 'laravel13-served-disks';
    }

    public function title(): string
    {
        return 'Laravel 13: of the disks served at one address, the one Laravel 12 served keeps it';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $file = "{$projectPath}/config/filesystems.php";
        $code = (string) @file_get_contents($file);
        if (!str_contains($code, "'serve'") || ($stmts = SourceEdits::parse($code)) === null) {
            return new RuleOutcome();
        }
        $byAddress = [];
        foreach (SourceEdits::walk($stmts) as $node) {
            if (!$node instanceof Expr\ArrayItem || !$node->key instanceof Node\Scalar\String_ || $node->key->value !== 'disks' || !$node->value instanceof Expr\Array_) {
                continue;
            }
            foreach ($node->value->items as $disk) {
                if (!$disk instanceof Expr\ArrayItem || !$disk->value instanceof Expr\Array_) {
                    continue;
                }
                $serve = null;
                $address = '/storage';
                foreach ($disk->value->items as $option) {
                    $key = $option instanceof Expr\ArrayItem && $option->key instanceof Node\Scalar\String_ ? $option->key->value : null;
                    if ($key === 'serve' && $option->value instanceof Expr\ConstFetch && strtolower($option->value->name->toString()) === 'true') {
                        $serve = $option->value;
                    } elseif ($key === 'url') {
                        $address = $option->value instanceof Node\Scalar\String_ ? rtrim((string) parse_url($option->value->value, PHP_URL_PATH), '/') : null;
                    }
                }
                if ($serve !== null && $address !== null) {
                    $byAddress[$address][] = $serve;
                }
            }
        }
        $edits = new SourceEdits();
        foreach ($byAddress as $served) {
            foreach (array_slice($served, 0, -1) as $value) {
                $edits->replace($value->getStartFilePos(), $value->getEndFilePos() + 1, 'false /* Laravel 12 served another disk at this address in its place */');
            }
        }
        if ($edits->isEmpty()) {
            return new RuleOutcome();
        }
        file_put_contents($file, $edits->applyTo($code));

        return new RuleOutcome(['config/filesystems.php']);
    }
}
