<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Laravel 11 no longer has getDoctrineSchemaManager(): the Schema facade reads the database itself. What has one exact
 * answer there is rewritten, whether the calls are one chain or go through variables ($sm, $platform, $table):
 *
 * - registerDoctrineTypeMapping('enum', 'string') and markDoctrineTypeCommented() go: columns are changed without Doctrine, enum is known;
 * - listTableDetails('t')->hasIndex('i') / ->hasColumn('c') → Schema::hasIndex('t', 'i') / Schema::hasColumn('t', 'c');
 * - tablesExist('t') → Schema::hasTable('t');
 * - listTableIndexes('t'), when only its keys (the names) are read → array_flip(Schema::getIndexListing('t'));
 * - array_map(fn ($key) => $key->getName(), listTableForeignKeys('t')) → array_column(Schema::getForeignKeys('t'), 'name');
 * - listTableNames() → Schema::getTableListing(Schema::getCurrentSchemaName(), false), on Laravel 12: with no
 *   arguments it would list the tables of every database the user can see.
 *
 * Code that uses Doctrine's own objects (columns, types, foreign keys) stays as it is, for the migration's check to list.
 */
final class DoctrineSchemaRule implements CodeRule
{
    private const FACADE = 'illuminate\support\facades\schema';

    private string $code = '';
    private string $schema = '';
    private bool $laravel12 = false;
    private SourceEdits $edits;
    /** @var array<string, array{string, string, string}|null> variable => what it holds in this function: [kind, Schema facade, table]; null when it is not one thing */
    private array $held = [];
    /** @var array<int, true> variables (object ids) the edits no longer need */
    private array $consumed = [];

    public function id(): string
    {
        return 'laravel11-doctrine-schema';
    }

    public function title(): string
    {
        return 'Laravel 11: getDoctrineSchemaManager() removed → Schema facade (or nothing, for the enum mapping)';
    }

    public function appliesTo(StepContext $step): bool
    {
        // Also for an app already on 11: calls nobody ran may still be there, and the check of every later step lists them.
        return array_filter([11, 12, 13], $step->reachesLaravel(...)) !== [];
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $this->laravel12 = $step->reachesLaravel(12);
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'database', 'src', 'tests']) as $relative => $absolute) {
            $this->code = (string) file_get_contents($absolute);
            if (str_ends_with($relative, '.blade.php') || !str_contains($this->code, 'getDoctrineSchemaManager') || ($stmts = SourceEdits::parse($this->code)) === null) {
                continue;
            }
            $this->edits = new SourceEdits();
            $this->schema = self::facadeName($stmts);
            $this->scope($stmts);
            foreach (SourceEdits::walk($stmts) as $node) {
                if ($node instanceof Node\FunctionLike && !$node instanceof Expr\ArrowFunction) {
                    $this->scope($node->getStmts() ?? []);
                }
            }
            if (!$this->edits->isEmpty()) {
                file_put_contents($absolute, $this->edits->applyTo($this->code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** One function's own code: variables mean the same thing all through it. */
    private function scope(array $stmts): void
    {
        $nodes = iterator_to_array(self::own($stmts), false);
        $this->held = [];
        $this->consumed = [];
        $assignments = $reads = [];
        foreach ($nodes as $node) {
            // A closure that captures the variable reads it out of this function's sight.
            $captured = $node instanceof Node\ClosureUse ? $node->var : null;
            if ($node instanceof Expr\Variable || $captured !== null) {
                $variable = $captured ?? $node;
                if (!is_string($variable->name)) {
                    continue;
                }
                $parent = $variable->getAttribute('parent');
                if ($parent instanceof Expr\Assign && $parent->var === $variable && $parent->getAttribute('parent') instanceof Stmt\Expression) {
                    $assignments[$variable->name][] = $parent;
                } else {
                    $reads[$variable->name][spl_object_id($variable)] = $variable;
                }
            }
        }
        // In the order they are written: $table = $sm->listTableDetails() needs to know $sm.
        foreach ($nodes as $node) {
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $name = $node->var->name;
                $value = $this->meaning($node->expr);
                $this->held[$name] = array_key_exists($name, $this->held) && $this->held[$name] !== $value ? null : $value;
            }
        }
        foreach ($nodes as $node) {
            $this->rewrite($node, $reads);
        }
        // Variables nobody reads any more go with their assignment, which may free the ones it read.
        do {
            $again = false;
            foreach ($assignments as $name => $list) {
                if (!in_array($this->held[$name][0] ?? null, ['manager', 'platform', 'details'], true) || array_diff_key($reads[$name] ?? [], $this->consumed) !== []) {
                    continue;
                }
                if (($reads[$name] ?? []) === []) {
                    continue; // never read, also before: not what this rule is for, but the check will list it
                }
                foreach ($list as $assign) {
                    $this->remove($assign->getAttribute('parent'));
                    $this->consume($assign->expr);
                }
                unset($assignments[$name]);
                $again = true;
            }
        } while ($again);
    }

    /** @param array<string, array<int, Expr\Variable>> $reads */
    private function rewrite(Node $node, array $reads): void
    {
        if (!$node instanceof Expr\MethodCall || !$node->name instanceof Identifier) {
            return;
        }
        [$kind, $schema, $table] = $this->meaning($node->var) ?? [null, '', ''];
        $method = strtolower($node->name->toString());
        $argument = count($node->args) === 1 && $node->args[0] instanceof Node\Arg ? $node->args[0]->value : null;

        if ($kind === 'platform' && in_array($method, ['registerdoctrinetypemapping', 'markdoctrinetypecommented'], true) && $node->getAttribute('parent') instanceof Stmt\Expression) {
            $this->remove($node->getAttribute('parent'));
            $this->consume($node);
        } elseif ($kind === 'details' && $method === 'hasindex' && $argument !== null) {
            $this->replace($node, "{$schema}hasIndex({$table}, {$this->lowercase($argument)})", $node->var);
        } elseif ($kind === 'details' && $method === 'hascolumn' && $argument !== null) {
            $this->replace($node, "{$schema}hasColumn({$table}, " . SourceEdits::text($this->code, $argument) . ')', $node->var);
        } elseif ($kind === 'manager' && $method === 'tablesexist' && $argument !== null) {
            $one = $argument instanceof Expr\Array_ && count($argument->items) === 1 ? $argument->items[0]?->value : $argument;
            if (($name = $this->table($one, true)) !== null) {
                $this->replace($node, "{$schema}hasTable({$name})", $node->var);
            }
        } elseif ($kind === 'manager' && $method === 'listtablenames' && $node->args === [] && $this->laravel12) {
            $this->replace($node, "{$schema}getTableListing({$schema}getCurrentSchemaName(), false)", $node->var);
        } elseif ($kind === 'manager' && $method === 'listtableforeignkeys' && $argument !== null && ($name = $this->table($argument)) !== null && ($map = self::namesOnly($node)) !== null) {
            $this->replace($map, "array_column({$schema}getForeignKeys({$name}), 'name')", $node->var);
        } elseif ($kind === 'manager' && $method === 'listtableindexes' && $argument !== null && ($name = $this->table($argument)) !== null && $this->onlyKeysRead($node, $reads)) {
            $this->replace($node, "array_flip({$schema}getIndexListing({$name}))", $node->var);
        }
    }

    /** array_map(function ($key) { return $key->getName(); }, <list>), when that is what the list is for: the whole call. */
    private static function namesOnly(Expr $list): ?Expr\FuncCall
    {
        $call = $list->getAttribute('parent')?->getAttribute('parent');
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Name || strtolower($call->name->toString()) !== 'array_map' || count($call->args) !== 2 || $call->args[1]->value !== $list) {
            return null;
        }
        $callback = $call->args[0]->value;
        $returned = match (true) {
            $callback instanceof Expr\ArrowFunction => $callback->expr,
            $callback instanceof Expr\Closure && count($callback->stmts) === 1 && $callback->stmts[0] instanceof Stmt\Return_ => $callback->stmts[0]->expr,
            default => null,
        };

        return $returned instanceof Expr\MethodCall && $returned->args === [] && $returned->name instanceof Identifier && strtolower($returned->name->toString()) === 'getname'
            && $returned->var instanceof Expr\Variable && count($callback->params) === 1 && $callback->params[0]->var->name === $returned->var->name ? $call : null;
    }

    /** What an expression gives: the schema manager, its platform, a table's details. @return array{string, string, string}|null */
    private function meaning(Expr $expr): ?array
    {
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name) ? ($this->held[$expr->name] ?? null) : null;
        }
        if (!($expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall) || !$expr->name instanceof Identifier) {
            return null;
        }
        $method = strtolower($expr->name->toString());
        if ($expr instanceof Expr\StaticCall) {
            $class = $expr->class instanceof Name ? strtolower(ClassIndex::resolved($expr->class)) : '';
            $db = in_array($class, ['db', 'illuminate\support\facades\db'], true);
            if (!$db && !in_array($class, ['schema', self::FACADE], true)) {
                return null;
            }
            if ($db && $method === 'getdoctrineschemamanager') {
                return ['manager', "{$this->schema}::", ''];
            }
            $argument = $expr->args[0] ?? null;

            return match (true) {
                $method === ($db ? 'connection' : 'getconnection') && $argument === null => ['connection', "{$this->schema}::", ''],
                $db && $method === 'connection' && $argument instanceof Node\Arg && ($argument->value instanceof String_ || ($argument->value instanceof Expr\PropertyFetch && $argument->value->var instanceof Expr\Variable)) => ['connection', "{$this->schema}::connection(" . SourceEdits::text($this->code, $argument->value) . ')->', ''],
                default => null,
            };
        }
        [$kind, $schema] = $this->meaning($expr->var) ?? [null, ''];
        if ($kind === 'connection' && $method === 'getdoctrineschemamanager') {
            return ['manager', $schema, ''];
        }
        if ($kind === 'manager' && $method === 'getdatabaseplatform') {
            return ['platform', $schema, ''];
        }
        if ($kind === 'manager' && in_array($method, ['listtabledetails', 'introspecttable'], true) && ($expr->args[0] ?? null) instanceof Node\Arg) {
            $table = $this->table($expr->args[0]->value);

            return $table === null ? null : ['details', $schema, $table];
        }

        return null;
    }

    /**
     * The table's name as the Schema facade wants it, which adds the connection's prefix itself: getTablePrefix() . 'items'
     * is 'items'. A name that may already carry a prefix is left alone (null).
     */
    private function table(?Expr $name, bool $literalOnly = false): ?string
    {
        if ($name instanceof Expr\BinaryOp\Concat && ($name->left instanceof Expr\MethodCall || $name->left instanceof Expr\StaticCall)
            && $name->left->name instanceof Identifier && in_array(strtolower($name->left->name->toString()), ['gettableprefix', 'getprefix'], true)) {
            return $this->table($name->right, $literalOnly);
        }
        if ($name instanceof String_) {
            return SourceEdits::text($this->code, $name);
        }
        $simple = $name instanceof Expr\Variable || $name instanceof Expr\PropertyFetch || $name instanceof Expr\StaticPropertyFetch || $name instanceof Expr\ClassConstFetch;

        return !$literalOnly && $simple && stripos($this->code, 'prefix') === false ? SourceEdits::text($this->code, $name) : null;
    }

    /** Doctrine compared index names without case; Laravel gives them in lower case. */
    private function lowercase(Expr $name): string
    {
        $text = SourceEdits::text($this->code, $name);

        return $name instanceof String_ ? ($name->value === strtolower($name->value) ? $text : strtolower($text)) : "strtolower({$text})";
    }

    /** True when the list of indexes is only asked for its keys: array_key_exists(), isset($list['x']), array_keys(). @param array<string, array<int, Expr\Variable>> $reads */
    private function onlyKeysRead(Expr $list, array $reads): bool
    {
        $parent = $list->getAttribute('parent');
        if (!$parent instanceof Expr\Assign) {
            return self::readsKeys($list);
        }
        if (!$parent->var instanceof Expr\Variable || !is_string($parent->var->name) || !$parent->getAttribute('parent') instanceof Stmt\Expression) {
            return false;
        }
        $uses = $reads[$parent->var->name] ?? [];

        return $uses !== [] && array_filter($uses, static fn (Expr\Variable $use) => !self::readsKeys($use)) === [];
    }

    private static function readsKeys(Expr $list): bool
    {
        $parent = $list->getAttribute('parent');
        if ($parent instanceof Expr\ArrayDimFetch && $parent->var === $list && $parent->dim !== null) {
            return $parent->getAttribute('parent') instanceof Expr\Isset_;
        }
        $call = $parent instanceof Node\Arg ? $parent->getAttribute('parent') : null;
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Name) {
            return false;
        }

        return match (strtolower($call->name->toString())) {
            'array_key_exists' => ($call->args[1] ?? null) === $parent,
            'array_keys' => count($call->args) === 1,
            default => false,
        };
    }

    private function replace(Expr $node, string $text, Expr $receiver): void
    {
        $this->edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, $text);
        $this->consume($receiver);
    }

    private function consume(Node $node): void
    {
        foreach (SourceEdits::walk([$node]) as $inner) {
            if ($inner instanceof Expr\Variable) {
                $this->consumed[spl_object_id($inner)] = true;
            }
        }
    }

    /** Removes a statement, with its whole line when it is alone on it. */
    private function remove(Stmt $statement): void
    {
        $start = $statement->getStartFilePos();
        $end = $statement->getEndFilePos() + 1;
        $before = strrpos(substr($this->code, 0, $start), "\n");
        $lineStart = $before === false ? 0 : $before + 1;
        if (trim(substr($this->code, $lineStart, $start - $lineStart)) === '' && preg_match('/\G[ \t]*(?>\r\n|\n|\r)/', $this->code, $m, 0, $end)) {
            [$start, $end] = [$lineStart, $end + strlen($m[0])];
        }
        $this->edits->replace($start, $end, '');
    }

    /** The nodes of one function, without those of the functions inside it. */
    private static function own(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            yield $node;
            foreach ($node->getSubNodeNames() as $name) {
                // Its parameters are its own too: function (Blueprint $table) does not read this function's $table.
                if (($name === 'stmts' || $name === 'params') && $node instanceof Node\FunctionLike) {
                    continue;
                }
                $child = $node->{$name};
                yield from self::own(is_array($child) ? $child : [$child]);
            }
        }
    }

    /** Schema as this file already calls it, or the full name. */
    private static function facadeName(array $stmts): string
    {
        foreach (SourceEdits::walk($stmts) as $node) {
            if ($node instanceof Expr\StaticCall && $node->class instanceof Name && in_array(strtolower(ClassIndex::resolved($node->class)), ['schema', self::FACADE], true)) {
                return $node->class->toCodeString();
            }
        }

        return '\Illuminate\Support\Facades\Schema';
    }
}
