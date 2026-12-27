<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Filament 2 gave every resource its buttons by itself: Create on the list, Edit and View on each row, Delete in bulk
 * and on the edit page. Filament 3 shows only those the code declares, so they vanish without any error. The ones an
 * app relied on are written where Filament 3 reads them; who may use them is still decided by the resource's policy.
 */
final class FilamentDefaultActionsRule implements CodeRule
{
    private const PAGES = ['listrecords' => 'List', 'editrecord' => 'Edit', 'viewrecord' => 'View'];

    public function id(): string
    {
        return 'filament3-default-actions';
    }

    public function title(): string
    {
        return 'Filament 3: the Create, Edit, View and Delete buttons Filament 2 added by itself, declared';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('filament/filament', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'Filament') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || $class->extends === null || $class->name === null) {
                    continue;
                }
                $parent = strtolower(ClassIndex::resolved($class->extends));
                $kind = str_starts_with($parent, 'filament\\resources\\pages\\') ? self::PAGES[substr($parent, 25)] ?? null : null;
                if ($kind !== null) {
                    $this->page($code, $class, $kind, $index, $edits);
                } elseif ($parent === 'filament\\resources\\resource') {
                    $this->table($code, $class, $index, $edits);
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** The buttons at the top of a list, edit or view page: those of a page that says nothing, and parent::getActions(). */
    private function page(string $code, Stmt\Class_ $class, string $kind, ClassIndex $index, SourceEdits $edits): void
    {
        $resource = self::property($class, 'resource');
        $pages = $resource instanceof Node\Expr\ClassConstFetch && $resource->class instanceof Node\Name
            ? self::pagesOf($index->declaration(ClassIndex::resolved($resource->class))['node'] ?? null) : null;
        if ($pages === null) {
            return;
        }
        $actions = array_map(static fn (string $a) => "\\Filament\\Actions\\{$a}Action::make()", match ($kind) {
            'List' => in_array('create', $pages, true) ? ['Create'] : [],
            'Edit' => [...(in_array('view', $pages, true) ? ['View'] : []), 'Delete'],
            default => in_array('edit', $pages, true) ? ['Edit'] : [],
        });
        foreach (['getActions', 'getHeaderActions'] as $name) {
            if (($method = $class->getMethod($name)) !== null) {
                foreach (SourceEdits::walk($method->stmts ?? []) as $node) {
                    if ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->class->toLowerString() === 'parent'
                        && $node->name instanceof Node\Identifier && in_array($node->name->toString(), ['getActions', 'getHeaderActions'], true)) {
                        $start = $node->getStartFilePos();
                        $spread = $actions !== [] && substr($code, $start - 3, 3) === '...';
                        $edits->replace($spread ? $start - 3 : $start, $node->getEndFilePos() + 1, $spread ? implode(', ', $actions) : '[' . implode(', ', $actions) . ']');
                    }
                }

                return;
            }
        }
        // A trait may bring them.
        if ($actions === [] || $class->getTraitUses() !== []) {
            return;
        }
        $edits->insert($class->getEndFilePos(), "\n    protected function getHeaderActions(): array\n    {\n        return [\n            " . implode(",\n            ", $actions) . ",\n        ];\n    }\n");
    }

    /** The buttons of each row and the bulk ones, in the resource's table(), unless it (or its list page) names its own. */
    private function table(string $code, Stmt\Class_ $class, ClassIndex $index, SourceEdits $edits): void
    {
        $method = $class->getMethod('table');
        $pages = self::pagesOf($class);
        if ($method === null || $pages === null || !isset($method->params[0]) || !$method->params[0]->var instanceof Node\Expr\Variable) {
            return;
        }
        $returns = array_values(array_filter([...SourceEdits::walk($method->stmts ?? [])], static fn ($n) => $n instanceof Stmt\Return_ && self::root($n->expr) === $method->params[0]->var->name));
        if (count($returns) !== 1) {
            return;
        }
        $said = [];
        foreach (SourceEdits::walk($method->stmts ?? []) as $node) {
            if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && self::root($node) === $method->params[0]->var->name) {
                $said[] = $node->name->toString();
            }
        }
        $list = $index->declaration(self::listPage($class) ?? '')['node'] ?? null;
        $overrides = static fn (string $name): bool => !$list instanceof Stmt\Class_ || $list->getMethod($name) !== null || $list->getTraitUses() !== [];
        $rows = array_map(static fn (string $a) => "\\Filament\\Tables\\Actions\\{$a}Action::make()", array_values(array_filter(['View', 'Edit'], static fn (string $a) => in_array(strtolower($a), $pages, true))));
        $new = '';
        if ($rows !== [] && array_intersect($said, ['actions', 'pushActions', 'prependActions']) === [] && !$overrides('getTableActions')) {
            $new .= '->actions([' . implode(', ', $rows) . '])';
        }
        if (array_intersect($said, ['bulkActions', 'pushBulkActions', 'prependBulkActions', 'groupedBulkActions']) === [] && !$overrides('getTableBulkActions')) {
            $new .= '->bulkActions([\\Filament\\Tables\\Actions\\DeleteBulkAction::make()])';
        }
        if ($new !== '') {
            // On lines of their own when the chain is written that way.
            $last = $returns[0]->expr;
            $between = $last instanceof Node\Expr\MethodCall ? substr($code, $last->var->getEndFilePos() + 1, $last->name->getStartFilePos() - $last->var->getEndFilePos() - 1) : '';
            $before = preg_match('/\n([ \t]*)\??->/', $between, $m) ? "\n{$m[1]}" : '';
            $edits->insert($returns[0]->expr->getEndFilePos() + 1, $before === '' ? $new : (string) preg_replace('/->(?=actions|bulkActions)/', "{$before}->", $new));
        }
    }

    /** The class behind 'index' in getPages(). */
    private static function listPage(Stmt\Class_ $resource): ?string
    {
        foreach (self::pageItems($resource) ?? [] as $item) {
            if ($item->key instanceof Node\Scalar\String_ && $item->key->value === 'index' && $item->value instanceof Node\Expr\StaticCall && $item->value->class instanceof Node\Name) {
                return ClassIndex::resolved($item->value->class);
            }
        }

        return null;
    }

    /** @return list<string>|null the names in getPages(); null when they cannot be read */
    private static function pagesOf(?Node $resource): ?array
    {
        $items = $resource instanceof Stmt\Class_ ? self::pageItems($resource) : null;
        if ($items === null) {
            return null;
        }
        $names = [];
        foreach ($items as $item) {
            if (!$item->key instanceof Node\Scalar\String_) {
                return null;
            }
            $names[] = $item->key->value;
        }

        return $names;
    }

    /** @return list<Node\ArrayItem>|null */
    private static function pageItems(Stmt\Class_ $resource): ?array
    {
        $body = $resource->getMethod('getPages')?->stmts ?? [];
        if (count($body) !== 1 || !$body[0] instanceof Stmt\Return_ || !$body[0]->expr instanceof Node\Expr\Array_) {
            return null;
        }

        return array_values(array_filter($body[0]->expr->items));
    }

    private static function property(Stmt\Class_ $class, string $name): ?Node\Expr
    {
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() === $name) {
                    return $prop->default;
                }
            }
        }

        return null;
    }

    /** The variable a chain of calls starts from. */
    private static function root(?Node\Expr $expr): ?string
    {
        while ($expr instanceof Node\Expr\MethodCall) {
            $expr = $expr->var;
        }

        return $expr instanceof Node\Expr\Variable && is_string($expr->name) ? $expr->name : null;
    }
}
