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
    private const PAGES = ['listrecords' => 'List', 'managerecords' => 'Manage', 'editrecord' => 'Edit', 'viewrecord' => 'View'];
    private const LIBRARY = 'Filament\\';

    /** @var array<string, string> resources and pages whose buttons are for a person to check => why */
    private array $check = [];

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
        $this->check = [];
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if ((!str_contains($code, 'Filament') && !str_contains($code, 'getPages')) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || $class->extends === null || $class->name === null) {
                    continue;
                }
                $parent = strtolower((string) $index->libraryParent($class, self::LIBRARY));
                $kind = str_starts_with($parent, 'filament\\resources\\pages\\') ? self::PAGES[substr($parent, 25)] ?? null : null;
                if ($kind !== null) {
                    $this->page($class, $kind, $code, $index, $edits);
                } elseif ($parent === 'filament\\resources\\resource') {
                    $this->table($code, $class, $index, $edits);
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }
        $notes = $this->check === [] ? [] : ['Filament 2 showed the Create, Edit, View and Delete buttons by itself, Filament 3 only those the code declares. Gradus declared them where the code says which they were; look at the buttons of '
            . implode(', ', array_map(static fn (string $class, string $why) => "{$class} ({$why})", array_keys(array_slice($this->check, 0, 10)), array_slice($this->check, 0, 10))) . (count($this->check) > 10 ? ' and ' . (count($this->check) - 10) . ' more' : '') . '.'];

        return new RuleOutcome($changed, $notes);
    }

    /** The buttons at the top of a list, edit or view page: those of a page that says nothing, and parent::getActions(). */
    private function page(Stmt\Class_ $class, string $kind, string $code, ClassIndex $index, SourceEdits $edits): void
    {
        $name = (string) $class->name;
        $resource = self::property($class, 'resource');
        if ($resource === null) {
            // A parent of the app's pages: they say it, except for the buttons it asks Filament for on behalf of them all.
            foreach (['getActions', 'getHeaderActions'] as $method) {
                foreach (SourceEdits::walk($class->getMethod($method)?->stmts ?? []) as $call) {
                    if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toLowerString() === 'parent') {
                        $this->check[$name] = 'the pages that extend it had them from parent::getActions(), empty in Filament 3';
                    }
                }
            }

            return;
        }
        $node = $resource instanceof Node\Expr\ClassConstFetch && $resource->class instanceof Node\Name ? $index->declaration(ClassIndex::resolved($resource->class))['node'] ?? null : null;
        $pages = self::pagesOf($node, $index);
        if ($pages === null) {
            $this->check[$name] = 'its resource\'s pages could not be read';

            return;
        }
        $actions = $this->without($class, $index, match ($kind) {
            'List' => in_array('create', $pages, true) ? ['Create'] : [],
            'Manage' => ['Create'],
            'Edit' => [...(in_array('view', $pages, true) ? ['View'] : []), 'Delete'],
            default => in_array('edit', $pages, true) ? ['Edit'] : [],
        });
        $actions = array_map(static fn (string $a) => "\\Filament\\Actions\\{$a}Action::make()", $actions);
        foreach (['getActions', 'getHeaderActions'] as $method) {
            foreach (SourceEdits::walk($class->getMethod($method)?->stmts ?? []) as $call) {
                if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toLowerString() === 'parent'
                    && $call->name instanceof Node\Identifier && in_array($call->name->toString(), ['getActions', 'getHeaderActions'], true) && $index->libraryParent($class, self::LIBRARY) === ClassIndex::resolved($class->extends)) {
                    $start = $call->getStartFilePos();
                    $spread = $actions !== [] && substr($code, $start - 3, 3) === '...';
                    $edits->replace($spread ? $start - 3 : $start, $call->getEndFilePos() + 1, $spread ? implode(', ', $actions) : '[' . implode(', ', $actions) . ']');
                }
            }
        }
        if ($actions === [] || $index->appGives($class, ['getActions', 'getHeaderActions'], self::LIBRARY)) {
            return;
        }
        $edits->insert($class->getEndFilePos(), "\n    protected function getHeaderActions(): array\n    {\n        return [\n            " . implode(",\n            ", $actions) . ",\n        ];\n    }\n");
    }

    /**
     * Without those the page had its own word on: hasEditAction() returning false hid the button, getEditAction() made another.
     *
     * @param list<string> $actions
     * @return list<string>
     */
    private function without(Stmt\Class_ $page, ClassIndex $index, array $actions, string $suffix = 'Action'): array
    {
        return array_values(array_filter($actions, function (string $action) use ($page, $index, $suffix): bool {
            if (!$index->appGives($page, ["has{$action}{$suffix}", "get{$action}{$suffix}"], self::LIBRARY)) {
                return true;
            }
            $this->check[(string) $page->name] = "it has its own has{$action}{$suffix}() or get{$action}{$suffix}(), which Filament 3 does not call";

            return false;
        }));
    }

    /** The buttons of each row and the bulk ones, in the resource's table(), unless it (or its list page) names its own. */
    private function table(string $code, Stmt\Class_ $class, ClassIndex $index, SourceEdits $edits): void
    {
        $name = (string) $class->name;
        if ($class->isAbstract() || !$index->appGives($class, ['getPages'], self::LIBRARY)) {
            return; // a parent of the app's resources, or one with no pages
        }
        $pages = self::pagesOf($class, $index);
        $list = $index->declaration(self::listPage($class, $index) ?? '')['node'] ?? null;
        if ($pages === null || !$list instanceof Stmt\Class_) {
            $this->check[$name] = 'its pages could not be read';

            return;
        }
        $simple = strcasecmp((string) $index->libraryParent($list, self::LIBRARY), 'Filament\\Resources\\Pages\\ManageRecords') === 0;
        $rows = $index->appGives($list, ['getTableActions'], self::LIBRARY) ? [] : array_values(array_filter(['View', 'Edit', 'Delete'], static fn (string $a) => match ($a) {
            'Delete' => $simple,
            'Edit' => $simple || in_array('edit', $pages, true),
            default => in_array('view', $pages, true),
        }));
        $bulk = $index->appGives($list, ['getTableBulkActions'], self::LIBRARY) ? [] : ['Delete'];
        $method = $class->getMethod('table');
        $table = $method !== null && isset($method->params[0]) && $method->params[0]->var instanceof Node\Expr\Variable ? $method->params[0]->var->name : null;
        $returns = $said = [];
        foreach ($table === null ? [] : SourceEdits::walk($method->stmts ?? []) as $node) {
            if ($node instanceof Stmt\Return_ && self::root($node->expr) === $table) {
                $returns[] = $node;
            }
            if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && self::root($node) === $table) {
                $said[] = $node->name->toString();
            }
        }
        $rows = array_intersect($said, ['actions', 'pushActions', 'prependActions']) !== [] ? [] : $this->without($list, $index, $rows);
        $bulk = array_intersect($said, ['bulkActions', 'pushBulkActions', 'prependBulkActions', 'groupedBulkActions']) !== [] ? [] : $this->without($list, $index, $bulk, 'BulkAction');
        if ($rows === [] && $bulk === []) {
            return;
        }
        if (count($returns) !== 1) {
            $this->check[$name] = 'its table is not written in one place in table()';

            return;
        }
        $new = ($rows === [] ? '' : '->actions([' . implode(', ', array_map(static fn (string $a) => "\\Filament\\Tables\\Actions\\{$a}Action::make()", $rows)) . '])')
            . ($bulk === [] ? '' : '->bulkActions([\\Filament\\Tables\\Actions\\DeleteBulkAction::make()])');
        // On lines of their own when the chain is written that way.
        $last = $returns[0]->expr;
        $between = $last instanceof Node\Expr\MethodCall ? substr($code, $last->var->getEndFilePos() + 1, $last->name->getStartFilePos() - $last->var->getEndFilePos() - 1) : '';
        $before = preg_match('/\n([ \t]*)\??->/', $between, $m) ? "\n{$m[1]}" : '';
        $edits->insert($last->getEndFilePos() + 1, $before === '' ? $new : (string) preg_replace('/->(?=actions|bulkActions)/', "{$before}->", $new));
    }

    /** The class behind 'index' in getPages(). */
    private static function listPage(Stmt\Class_ $resource, ClassIndex $index): ?string
    {
        foreach (self::pageItems($resource, $index) ?? [] as $item) {
            if ($item->key instanceof Node\Scalar\String_ && $item->key->value === 'index' && $item->value instanceof Node\Expr\StaticCall && $item->value->class instanceof Node\Name) {
                return ClassIndex::resolved($item->value->class);
            }
        }

        return null;
    }

    /** @return list<string>|null the names in getPages(); null when they cannot be read */
    private static function pagesOf(?Node $resource, ClassIndex $index): ?array
    {
        $items = $resource instanceof Stmt\Class_ ? self::pageItems($resource, $index) : null;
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
    private static function pageItems(Stmt\Class_ $resource, ClassIndex $index): ?array
    {
        for ($depth = 0; $depth < 15 && $resource->getMethod('getPages') === null && $resource->extends !== null; $depth++) {
            $parent = $index->declaration(ClassIndex::resolved($resource->extends))['node'] ?? null;
            if (!$parent instanceof Stmt\Class_) {
                return null;
            }
            $resource = $parent;
        }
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
