<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Laravel 9 moved to Flysystem 3, which dropped Flysystem 1's API (found by your agent on BookStack):
 * - Storage disks passed unknown methods through to Flysystem 1: getMimetype(), getTimestamp() and getSize() are
 *   gone ("Call to undefined method League\Flysystem\Filesystem::getMimetype()"). Laravel's own mimeType(),
 *   lastModified() and size() did exactly that in Laravel 8 (one-line wrappers), and still return the same in
 *   Laravel 9. Renamed only where the call is known to be on a disk: the Storage facade, ->disk()/->drive(), or a
 *   variable, parameter, property or method typed as a filesystem. getMimeType() and getSize() also exist on
 *   uploaded files, which are left alone.
 * - League\Flysystem\Util is gone ("Class "League\Flysystem\Util" not found"): Util::normalizePath() becomes
 *   WhitespacePathNormalizer::normalizePath(), the same code (same separators, same refusal of control characters
 *   and of paths above the root). Only the exception for a path above the root changed (LogicException →
 *   PathTraversalDetected), so a call inside a catch (LogicException …) is listed instead.
 */
final class FlysystemThreeRule implements CodeRule
{
    private const METHODS = ['getmimetype' => 'mimeType', 'gettimestamp' => 'lastModified', 'getsize' => 'size'];

    /** Flysystem 1 adapter => its Flysystem 3 class: code that only asks "is it a local disk?" keeps asking it. */
    private const ADAPTERS = [
        'League\Flysystem\Adapter\Local' => 'League\Flysystem\Local\LocalFilesystemAdapter',
        'League\Flysystem\AwsS3v3\AwsS3Adapter' => 'League\Flysystem\AwsS3V3\AwsS3V3Adapter',
    ];

    private const FILESYSTEMS = [
        'illuminate\contracts\filesystem\filesystem', 'illuminate\contracts\filesystem\cloud', 'illuminate\filesystem\filesystemadapter',
        'illuminate\filesystem\awss3v3adapter', 'illuminate\support\facades\storage', 'storage',
    ];

    public function id(): string
    {
        return 'laravel9-flysystem3';
    }

    public function title(): string
    {
        return 'Laravel 9 (Flysystem 3): disk getMimetype()/getTimestamp()/getSize() → mimeType()/lastModified()/size(), getDriver()->getAdapter() → getAdapter(), Util::normalizePath() → WhitespacePathNormalizer (same behavior)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'modules', 'Modules', 'routes', 'database', 'tests', 'config']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/getMimetype|getTimestamp|getSize|getAdapter|Flysystem\\\\(?:Util\b|Adapter\\\\Local|AwsS3v3\\\\)|Util::/i', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            $unknown = 0;
            $utilLeft = false;
            $prefixLeft = false;
            foreach (SourceEdits::walk($stmts) as $node) {
                if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && strtolower($node->name->toString()) === 'getpathprefix') {
                    $prefixLeft = true;
                }
                if (($call = self::throughTheDriver($node)) !== null) {
                    [$disk, $end, $method] = $call;
                    $edits->replace($disk->getEndFilePos() + 1, $end, $method);
                    continue;
                }
                if ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && isset(self::METHODS[$lower = strtolower($node->name->toString())])) {
                    if ($this->isDisk($node->var, $node)) {
                        $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, self::METHODS[$lower]);
                    } elseif ($node->name->toString() === 'getMimetype') {
                        // Flysystem's spelling (uploaded files have getMimeType()); getTimestamp() is every date's too.
                        $unknown++;
                    }
                } elseif ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
                    $class = strtolower(ClassIndex::resolved($node->class));
                    $method = strtolower($node->name->toString());
                    if (in_array($class, ['illuminate\support\facades\storage', 'storage'], true) && isset(self::METHODS[$method])) {
                        $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, self::METHODS[$method]);
                    } elseif ($class === 'league\flysystem\util') {
                        if (!in_array($method, ['normalizepath', 'normalizerelativepath'], true) || $node->isFirstClassCallable()) {
                            $utilLeft = true;
                        } elseif (self::caughtAsLogicException($node)) {
                            $utilLeft = true;
                            $notes[] = "{$relative}:{$node->getStartLine()}: Util::{$node->name}() is inside a catch of LogicException, which Flysystem 3 no longer throws for a path above the root (PathTraversalDetected): use (new \\League\\Flysystem\\WhitespacePathNormalizer())->normalizePath() and catch that.";
                        } else {
                            $args = substr($code, $node->args[0]->getStartFilePos(), end($node->args)->getEndFilePos() - $node->args[0]->getStartFilePos() + 1);
                            $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, "(new \\League\\Flysystem\\WhitespacePathNormalizer())->normalizePath({$args})");
                        }
                    }
                }
            }
            foreach (self::ADAPTERS as $old => $new) {
                if (!preg_match('/^use\s+' . preg_quote($old, '/') . '\s*;/mi', $code)) {
                    continue;
                }
                $short = substr((string) strrchr($old, '\\'), 1);
                if (preg_match("/new\s+{$short}\b/", $code)) {
                    $notes[] = "{$relative}: {$old} is {$new} since Laravel 9 (Flysystem 3), and its constructor takes other arguments.";
                    continue;
                }
                $at = (int) strpos($code, $old);
                $edits->replace($at, $at + strlen($old), "{$new} as {$short}");
            }
            if ($utilLeft && !self::caughtNoteOnly($notes, $relative)) {
                $notes[] = "{$relative}: League\\Flysystem\\Util is gone in Flysystem 3 (Laravel 9); the calls left use methods it has no direct replacement for.";
            }
            if ($unknown > 0) {
                $notes[] = "{$relative}: {$unknown} getMimetype() call(s) on an object Gradus could not tie to a Storage disk: on a disk it is mimeType() since Laravel 9.";
            }
            if ($edits->isEmpty()) {
                continue;
            }
            $new = $edits->applyTo($code);
            if ($prefixLeft && stripos($new, 'getPathPrefix') !== false) {
                $notes[] = "{$relative}: getPathPrefix() is gone in Flysystem 3 (Laravel 9): on a disk, path('') gives the same folder.";
            }
            if (!$utilLeft && !preg_match('/\bUtil::/', $new)) {
                $new = (string) preg_replace('/^use\s+League\\\\Flysystem\\\\Util\s*;[ \t]*\r?\n/m', '', $new);
            }
            file_put_contents($absolute, $new);
            $changed[] = $relative;
        }

        return new RuleOutcome($changed, $notes);
    }

    /**
     * The adapter was reached through the driver (found on a backup manager page copied from app to app); Laravel 9's
     * disks give it themselves: getDriver()->getAdapter() → getAdapter(), …->getPathPrefix() → path(''), …->getClient() → getClient().
     *
     * @return array{Expr, int, string}|null the disk, where the calls end, what replaces them
     */
    private static function throughTheDriver(Node $node): ?array
    {
        $is = static fn (?Node $n, string $name): bool => $n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier
            && strtolower($n->name->toString()) === $name && $n->args === [];
        $adapter = $is($node, 'getadapter') ? $node : null;
        if ($adapter === null || !$is($adapter->var, 'getdriver')) {
            return null;
        }
        $parent = $adapter->getAttribute('parent');
        if ($parent instanceof Expr\MethodCall && $parent->var === $adapter) {
            if ($is($parent, 'getpathprefix')) {
                return [$adapter->var->var, $parent->getEndFilePos() + 1, "->path('')"];
            }
            if ($is($parent, 'getclient')) {
                return [$adapter->var->var, $parent->getEndFilePos() + 1, '->getClient()'];
            }
        }

        return [$adapter->var->var, $adapter->getEndFilePos() + 1, '->getAdapter()'];
    }

    /** True when the expression is a Storage disk, as far as the code says so. */
    private function isDisk(Expr $expr, Node $at): bool
    {
        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name) {
            return in_array(strtolower(ClassIndex::resolved($expr->class)), ['illuminate\support\facades\storage', 'storage'], true);
        }
        if (($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && $expr->name instanceof Node\Identifier) {
            $name = strtolower($expr->name->toString());
            if (in_array($name, ['disk', 'drive', 'cloud'], true)) {
                return true;
            }
            // $this->method() whose declared return type is a filesystem.
            $method = $expr->var instanceof Expr\Variable && $expr->var->name === 'this' ? self::enclosing($at, Stmt\ClassLike::class)?->getMethod($name) : null;

            return $method !== null && self::isFilesystemType($method->returnType, $method->getDocComment()?->getText(), 'return');
        }
        if ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->name instanceof Node\Identifier) {
            $class = self::enclosing($at, Stmt\ClassLike::class);
            foreach ($class?->getProperties() ?? [] as $property) {
                foreach ($property->props as $prop) {
                    if ($prop->name->toString() === $expr->name->toString()) {
                        return self::isFilesystemType($property->type, $property->getDocComment()?->getText(), 'var');
                    }
                }
            }
            foreach ($class?->getMethod('__construct')?->params ?? [] as $param) {
                if ($param->flags !== 0 && $param->var instanceof Expr\Variable && $param->var->name === $expr->name->toString()) {
                    return self::isFilesystemType($param->type, null, 'var');
                }
            }

            return false;
        }
        if (!$expr instanceof Expr\Variable || !is_string($expr->name)) {
            return false;
        }
        $function = self::enclosing($at, Node\FunctionLike::class);
        if ($function === null) {
            return false;
        }
        foreach ($function->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && $param->var->name === $expr->name) {
                return self::isFilesystemType($param->type, null, 'var');
            }
        }
        foreach (SourceEdits::walk($function->getStmts() ?? []) as $node) {
            if ($node->getStartFilePos() >= $at->getStartFilePos()) {
                break;
            }
            // /** @var FilesystemAdapter $disk */ above a statement, or $disk = <a disk>.
            $doc = $node instanceof Stmt ? $node->getDocComment()?->getText() : null;
            if ($doc !== null && preg_match('/@var\s+\\\\?([\w\\\\]+)\s+\$' . preg_quote($expr->name, '/') . '\b/', $doc, $m) && self::isFilesystemName($m[1], $node)) {
                return true;
            }
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && $node->var->name === $expr->name && $this->isDisk($node->expr, $node)) {
                return true;
            }
        }

        return false;
    }

    private static function isFilesystemType(?Node $type, ?string $doc, string $tag): bool
    {
        $names = [];
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }
        if ($type instanceof Node\Name) {
            $names[] = strtolower(ClassIndex::resolved($type));
        } elseif ($type instanceof Node\UnionType) {
            foreach ($type->types as $t) {
                if ($t instanceof Node\Name) {
                    $names[] = strtolower(ClassIndex::resolved($t));
                }
            }
        }
        if ($names !== []) {
            return array_diff($names, self::FILESYSTEMS) === [];
        }
        // Only a docblock: @return / @var naming one of them, fully qualified (names in docblocks are not resolved).
        return $doc !== null && preg_match('/@' . $tag . '\s+\\\\(Illuminate\\\\(Contracts\\\\Filesystem\\\\(Filesystem|Cloud)|Filesystem\\\\(FilesystemAdapter|AwsS3V3Adapter)))\b/', $doc) === 1;
    }

    /** A short name from a docblock, resolved through the file's imports. */
    private static function isFilesystemName(string $name, Node $at): bool
    {
        if (str_contains($name, '\\')) {
            return in_array(strtolower(ltrim($name, '\\')), self::FILESYSTEMS, true);
        }
        $root = $at;
        while (($parent = $root->getAttribute('parent')) instanceof Node) {
            $root = $parent;
        }
        $namespace = $root instanceof Stmt\Namespace_ ? $root : null;
        foreach ($namespace?->stmts ?? [] as $stmt) {
            if ($stmt instanceof Stmt\Use_) {
                foreach ($stmt->uses as $use) {
                    if (strcasecmp($use->getAlias()->toString(), $name) === 0) {
                        return in_array(strtolower($use->name->toString()), self::FILESYSTEMS, true);
                    }
                }
            }
        }

        return false;
    }

    private static function caughtAsLogicException(Node $node): bool
    {
        $child = $node;
        while (($parent = $child->getAttribute('parent')) instanceof Node) {
            if ($parent instanceof Stmt\TryCatch && in_array($child, $parent->stmts, true)) {
                foreach ($parent->catches as $catch) {
                    foreach ($catch->types as $type) {
                        if (in_array(strtolower(ClassIndex::resolved($type)), ['logicexception', 'league\flysystem\exception'], true)) {
                            return true;
                        }
                    }
                }
            }
            if ($parent instanceof Node\FunctionLike) {
                return false;
            }
            $child = $parent;
        }

        return false;
    }

    /** @param list<string> $notes */
    private static function caughtNoteOnly(array $notes, string $relative): bool
    {
        foreach ($notes as $note) {
            if (str_starts_with($note, "{$relative}:") && str_contains($note, 'catch of LogicException')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T of Node
     * @param class-string<T> $type
     * @return T|null
     */
    private static function enclosing(Node $node, string $type): ?Node
    {
        while (($node = $node->getAttribute('parent')) instanceof Node) {
            if ($node instanceof $type) {
                return $node;
            }
        }

        return null;
    }
}
