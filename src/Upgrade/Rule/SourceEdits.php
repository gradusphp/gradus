<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Rules locate code with the PHP AST and change it by inserting or replacing text at exact offsets,
 * so a diff shows only what the rule meant to change (no reformatting, no regex over code).
 */
final class SourceEdits
{
    /** @var list<array{int, int, string}> [start, end (exclusive), replacement] */
    private array $edits = [];

    public static function parser(): Parser
    {
        return (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Parses code and returns statements with resolved names and parent links ("parent" attribute).
     *
     * @return list<Node\Stmt>|null null when the code does not parse
     */
    public static function parse(string $code): ?array
    {
        try {
            $stmts = self::parser()->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return null;
        }
        $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]), new ParentConnectingVisitor());

        return $traverser->traverse($stmts);
    }

    public function insert(int $offset, string $text): void
    {
        $this->edits[] = [$offset, $offset, $text];
    }

    public function replace(int $start, int $endExclusive, string $text): void
    {
        $this->edits[] = [$start, $endExclusive, $text];
    }

    public function isEmpty(): bool
    {
        return $this->edits === [];
    }

    /** Applies the edits from the end of the file backwards; overlapping edits are skipped. */
    public function applyTo(string $code): string
    {
        // The same edit found twice (e.g. through two overlapping Blade fragments) is applied once.
        $edits = array_values(array_unique($this->edits, SORT_REGULAR));
        usort($edits, static fn (array $a, array $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $limit = PHP_INT_MAX;
        foreach ($edits as [$start, $end, $text]) {
            if ($end > $limit) {
                continue;
            }
            $code = substr($code, 0, $start) . $text . substr($code, $end);
            $limit = $start;
        }

        return $code;
    }

    /** Source text of a node. */
    public static function text(string $code, Node $node): string
    {
        return substr($code, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
    }

    /** @return iterable<Node> every node, depth first */
    public static function walk(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            yield $node;
            foreach ($node->getSubNodeNames() as $name) {
                $child = $node->{$name};
                if ($child instanceof Node) {
                    yield from self::walk([$child]);
                } elseif (is_array($child)) {
                    yield from self::walk($child);
                }
            }
        }
    }
}
