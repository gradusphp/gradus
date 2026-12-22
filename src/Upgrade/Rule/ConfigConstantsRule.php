<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * Config files published from a package name its constants ('on_duplicate' => MediaUploader::ON_DUPLICATE_INCREMENT).
 * When a new major drops one (it became an enum, or its class is gone), every page fails while the config is read.
 * The constant's own value takes its place: the config says what it said before. Values are read before the update.
 */
final class ConfigConstantsRule implements CodeRule
{
    private const ASIDE = '.gradus/config-constants.json';
    /** Methods published configs call on a class a later major dropped => what they returned. */
    private const RETURNED = [
        // opcodesio/log-viewer 1 and 2, in 'patterns' (which 3 does not read)
        'Opcodes\\LogViewer\\Level::caseValues' => "['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'processing', 'processed', 'failed', '']",
    ];

    public function id(): string
    {
        return 'config-constants';
    }

    public function title(): string
    {
        return 'Config: constants a package no longer has are replaced by the value they had';
    }

    public function appliesTo(StepContext $step): bool
    {
        return true;
    }

    /** Before the update: the plain value of every package constant that config/ names. */
    public static function setAside(string $projectPath): void
    {
        $index = new ClassIndex($projectPath);
        $values = [];
        foreach (self::uses($projectPath) as [, , $class, $constant]) {
            $value = self::value($index, $class, $constant);
            if ($value !== null) {
                $values["{$class}::{$constant}"] = $value;
            }
        }
        if ($values !== []) {
            @mkdir("{$projectPath}/.gradus", 0700, true);
            file_put_contents("{$projectPath}/" . self::ASIDE, json_encode($values, JSON_PRETTY_PRINT));
        }
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $values = json_decode((string) @file_get_contents("{$projectPath}/" . self::ASIDE), true) ?: [];
        $index = new ClassIndex($projectPath);
        $edits = [];
        foreach (self::uses($projectPath) as [$file, $node, $class, $constant]) {
            $value = $values["{$class}::{$constant}"] ?? null;
            if ($value !== null && !self::exists($index, $class, $constant)) {
                $edits[$file] ??= new SourceEdits();
                $edits[$file]->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, $value);
            }
        }
        foreach (glob("{$projectPath}/config/*.php") ?: [] as $file) {
            $code = (string) file_get_contents($file);
            foreach (str_contains($code, '::caseValues(') ? SourceEdits::walk(SourceEdits::parse($code) ?? []) : [] as $node) {
                if ($node instanceof Expr\StaticCall && $node->class instanceof Name && $node->name instanceof Node\Identifier && $node->args === []
                    && ($value = self::RETURNED[ClassIndex::resolved($node->class) . '::' . $node->name->toString()] ?? null) !== null && $index->declaration(ClassIndex::resolved($node->class)) === null) {
                    $edits['config/' . basename($file)] ??= new SourceEdits();
                    $edits['config/' . basename($file)]->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, $value);
                }
            }
        }
        foreach ($edits as $file => $edit) {
            file_put_contents("{$projectPath}/{$file}", $edit->applyTo((string) file_get_contents("{$projectPath}/{$file}")));
        }

        return new RuleOutcome(array_keys($edits));
    }

    /** @return iterable<array{string, Expr\ClassConstFetch, string, string}> file, node, class, constant */
    private static function uses(string $projectPath): iterable
    {
        foreach (glob("{$projectPath}/config/*.php") ?: [] as $file) {
            $code = (string) file_get_contents($file);
            foreach (str_contains($code, '::') ? SourceEdits::walk(SourceEdits::parse($code) ?? []) : [] as $node) {
                if ($node instanceof Expr\ClassConstFetch && $node->class instanceof Name && $node->name instanceof Node\Identifier && strtolower($node->name->toString()) !== 'class') {
                    yield ['config/' . basename($file), $node, ClassIndex::resolved($node->class), $node->name->toString()];
                }
            }
        }
    }

    /** The constant's value as code, when it is a plain one. */
    private static function value(ClassIndex $index, string $class, string $constant): ?string
    {
        $found = self::find($index, $class, $constant);
        $value = $found === null ? null : $found['value'];

        return $value instanceof Scalar\String_ || $value instanceof Scalar\Int_ || $value instanceof Scalar\Float_ || $value instanceof Expr\ConstFetch
            ? SourceEdits::text($found['code'], $value)
            : null;
    }

    /** A class that cannot be found by name (made while the app runs, an extension's) is not called missing. */
    private static function exists(ClassIndex $index, string $class, string $constant): bool
    {
        return class_exists($class, false) || self::find($index, $class, $constant) !== null;
    }

    /** @return array{value: ?Expr, code: string}|null */
    private static function find(ClassIndex $index, string $class, string $constant, int $depth = 0): ?array
    {
        $declaration = $depth > 10 ? null : $index->declaration($class);
        if ($declaration === null) {
            return null;
        }
        $node = $declaration['node'];
        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\EnumCase && $stmt->name->toString() === $constant) {
                return ['value' => null, 'code' => $declaration['code']];
            }
            foreach ($stmt instanceof Node\Stmt\ClassConst ? $stmt->consts : [] as $const) {
                if ($const->name->toString() === $constant) {
                    return ['value' => $const->value, 'code' => $declaration['code']];
                }
            }
        }
        $above = match (true) {
            $node instanceof Node\Stmt\Class_ => [...array_filter([$node->extends]), ...$node->implements],
            $node instanceof Node\Stmt\Interface_ => $node->extends,
            default => [],
        };
        foreach ($above as $parent) {
            if (($found = self::find($index, ClassIndex::resolved($parent), $constant, $depth + 1)) !== null) {
                return $found;
            }
            // An ancestor PHP or an extension declares (\Redis): what it has cannot be read here.
            if ($index->declaration(ClassIndex::resolved($parent)) === null) {
                return ['value' => null, 'code' => ''];
            }
        }

        return null;
    }
}
