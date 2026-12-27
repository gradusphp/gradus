<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Finds class, interface and trait declarations of the app and of vendor/ through Composer's generated maps (plain
 * arrays of paths, read without loading or running any class), and answers what rules need about them: does a class
 * have a method (itself, its traits, its parents), and how does an interface declare one.
 */
final class ClassIndex
{
    /** @var array<string, string> */
    private array $classmap = [];
    /** @var array<string, list<string>> */
    private array $psr4 = [];
    /** @var array<string, array{node: Stmt\ClassLike, file: string, code: string}|null> */
    private array $declarations = [];

    public function __construct(private readonly string $projectPath)
    {
        $dir = "{$projectPath}/vendor/composer";
        $read = static function (string $file): array {
            if (!is_file($file)) {
                return [];
            }
            $result = (static fn () => require $file)();

            return is_array($result) ? $result : [];
        };
        $this->classmap = $read("{$dir}/autoload_classmap.php");
        $psr4 = $read("{$dir}/autoload_psr4.php");
        uksort($psr4, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $this->psr4 = array_map(static fn ($dirs) => array_values((array) $dirs), $psr4);
    }

    public static function resolved(Node\Name $name): string
    {
        return ltrim((string) ($name->getAttribute('resolvedName') ?? $name)->toString(), '\\');
    }

    /** @return array{node: Stmt\ClassLike, file: string, code: string}|null */
    public function declaration(string $class): ?array
    {
        $key = strtolower(ltrim($class, '\\'));
        if (array_key_exists($key, $this->declarations)) {
            return $this->declarations[$key];
        }
        $this->declarations[$key] = null;
        $file = $this->fileOf(ltrim($class, '\\'));
        if ($file === null || ($stmts = SourceEdits::parse($code = (string) file_get_contents($file))) === null) {
            return null;
        }
        foreach (SourceEdits::walk($stmts) as $node) {
            if ($node instanceof Stmt\ClassLike && $node->namespacedName !== null && strcasecmp($node->namespacedName->toString(), ltrim($class, '\\')) === 0) {
                return $this->declarations[$key] = ['node' => $node, 'file' => $file, 'code' => $code];
            }
        }

        return null;
    }

    /**
     * True when the class (as parsed from the app's file) has the method: declared, from a trait, or inherited.
     * Unknown ancestors (not found on disk) count as having it: a rule never adds a method it is not sure is missing.
     */
    public function classHasMethod(Stmt\Class_ $class, string $method, int $depth = 0): bool
    {
        if ($depth > 15 || $class->getMethod($method) !== null) {
            return true;
        }
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                if ($this->traitHasMethod(self::resolved($trait), $method, $depth + 1)) {
                    return true;
                }
            }
        }
        if ($class->extends === null) {
            return false;
        }
        $parent = $this->declaration(self::resolved($class->extends));

        return $parent === null || ($parent['node'] instanceof Stmt\Class_ && $this->classHasMethod($parent['node'], $method, $depth + 1));
    }

    /**
     * True when the app itself gives the class one of the methods: in it, in a trait, or in a parent of the app's, up to
     * the library's class. What cannot be read counts as having it.
     *
     * @param list<string> $methods
     */
    public function appGives(Stmt\Class_ $class, array $methods, string $library, int $depth = 0): bool
    {
        foreach ($methods as $method) {
            if ($class->getMethod($method) !== null) {
                return true;
            }
            foreach ($class->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    if (stripos(self::resolved($trait), $library) !== 0 && $this->traitHasMethod(self::resolved($trait), $method, 0)) {
                        return true;
                    }
                }
            }
        }
        if ($class->extends === null || stripos(self::resolved($class->extends), $library) === 0) {
            return false;
        }
        $parent = $this->declaration(self::resolved($class->extends))['node'] ?? null;

        return $depth > 15 || !$parent instanceof Stmt\Class_ || $this->appGives($parent, $methods, $library, $depth + 1);
    }

    /** The library's class the class comes from, through the app's own parents; null when it does not, or cannot be read. */
    public function libraryParent(Stmt\Class_ $class, string $library, int $depth = 0): ?string
    {
        if ($class->extends === null || $depth > 15) {
            return null;
        }
        $name = self::resolved($class->extends);
        if (stripos($name, $library) === 0) {
            return $name;
        }
        $parent = $this->declaration($name)['node'] ?? null;

        return $parent instanceof Stmt\Class_ ? $this->libraryParent($parent, $library, $depth + 1) : null;
    }

    private function traitHasMethod(string $trait, string $method, int $depth): bool
    {
        $declaration = $this->declaration($trait);
        if ($declaration === null || $depth > 15) {
            return true;
        }
        $node = $declaration['node'];
        if ($node->getMethod($method) !== null) {
            return true;
        }
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $inner) {
                if ($this->traitHasMethod(self::resolved($inner), $method, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** True when the interface is $contract or extends it (through interfaces found on disk). */
    public function interfaceIs(string $interface, string $contract, int $depth = 0): bool
    {
        if (strcasecmp(ltrim($interface, '\\'), ltrim($contract, '\\')) === 0) {
            return true;
        }
        $declaration = $depth > 10 ? null : $this->declaration($interface);
        if ($declaration === null || !$declaration['node'] instanceof Stmt\Interface_) {
            return false;
        }
        foreach ($declaration['node']->extends as $parent) {
            if ($this->interfaceIs(self::resolved($parent), $contract, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The method's signature as declared by the interface, ready to write in any file: every class name fully
     * qualified, attributes kept (#[\SensitiveParameter]). Null when the interface or the method is not found.
     */
    public function signature(string $interface, string $method): ?string
    {
        $declaration = $this->declaration($interface);
        $node = $declaration['node'] ?? null;
        $m = $node?->getMethod($method);
        if ($declaration === null || $m === null) {
            return null;
        }
        $params = [];
        foreach ($m->params as $param) {
            $text = '';
            foreach ($param->attrGroups as $group) {
                $text .= '#[' . implode(', ', array_map(static fn (Node\Attribute $a) => '\\' . self::resolved($a->name), $group->attrs)) . '] ';
            }
            $text .= $param->type !== null ? self::type($param->type) . ' ' : '';
            $text .= ($param->byRef ? '&' : '') . ($param->variadic ? '...' : '') . '$' . $param->var->name;
            if ($param->default !== null) {
                $text .= ' = ' . (self::portable($param->default, ltrim($interface, '\\')) ?? SourceEdits::text($declaration['code'], $param->default));
            }
            $params[] = $text;
        }

        return 'public ' . ($m->isStatic() ? 'static ' : '') . "function {$m->name->toString()}(" . implode(', ', $params) . ')' . ($m->returnType !== null ? ': ' . self::type($m->returnType) : '');
    }

    /**
     * The nearest declaration of the method above the class, in library code (vendor/): its parents, the traits they
     * use, the interfaces. An app class in between is passed over (rules fix it too, as one more override).
     *
     * @return array{method: Stmt\ClassMethod, owner: string}|null the method and the class, trait or interface declaring it
     */
    public function libraryMethod(Stmt\Class_ $class, string $method): ?array
    {
        $above = array_map(self::resolved(...), array_filter([$class->extends, ...$class->implements]));
        foreach ($above as $name) {
            if (($found = $this->libraryMethodIn($name, $method, 0)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The nearest declaration of a property above the class, in library code: its parents and the traits they use.
     *
     * @return array{property: Stmt\Property, owner: string}|null
     */
    public function libraryProperty(Stmt\Class_ $class, string $property): ?array
    {
        $name = $class->extends === null ? null : self::resolved($class->extends);
        for ($depth = 0; $name !== null && $depth < 15; $depth++) {
            $declaration = $this->declaration($name);
            if ($declaration === null || !$declaration['node'] instanceof Stmt\Class_) {
                return null;
            }
            $library = str_contains(str_replace('\\', '/', $declaration['file']), '/vendor/');
            $found = $this->propertyIn($declaration['node'], $property, 0);
            if ($found !== null && !$found->isPrivate() && $library) {
                return ['property' => $found, 'owner' => $name];
            }
            $name = $declaration['node']->extends === null ? null : self::resolved($declaration['node']->extends);
        }

        return null;
    }

    private function propertyIn(Stmt\ClassLike $node, string $property, int $depth): ?Stmt\Property
    {
        if (($own = $node->getProperty($property)) !== null) {
            return $own;
        }
        foreach ($depth > 8 ? [] : $node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $declaration = $this->declaration(self::resolved($trait));
                if ($declaration !== null && ($found = $this->propertyIn($declaration['node'], $property, $depth + 1)) !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** @return array{method: Stmt\ClassMethod, owner: string}|null */
    private function libraryMethodIn(string $name, string $method, int $depth): ?array
    {
        $declaration = $depth > 15 ? null : $this->declaration($name);
        if ($declaration === null) {
            return null;
        }
        $node = $declaration['node'];
        $library = str_contains(str_replace('\\', '/', $declaration['file']), '/vendor/');
        if (($m = $node->getMethod($method)) !== null) {
            if ($library) {
                return $m->isPrivate() ? null : ['method' => $m, 'owner' => $node->namespacedName?->toString() ?? $name];
            }
            if ($m->isPrivate()) {
                return null;
            }
        }
        $above = [];
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $above[] = self::resolved($trait);
            }
        }
        $above = [...$above, ...array_map(self::resolved(...), match (true) {
            $node instanceof Stmt\Class_ => array_filter([$node->extends, ...$node->implements]),
            $node instanceof Stmt\Interface_ => $node->extends,
            default => [],
        })];
        foreach ($above as $parent) {
            if (($found = $this->libraryMethodIn($parent, $method, $depth + 1)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * A parameter's default value as any file can write it: class names fully qualified, `self` and `static` as the
     * class that declares it. Null for an expression that cannot be moved safely (`parent::`, a closure…).
     */
    public static function portable(Node\Expr $expr, string $owner): ?string
    {
        $visitor = new class ($owner) extends \PhpParser\NodeVisitorAbstract {
            public bool $unsafe = false;

            public function __construct(private readonly string $owner)
            {
            }

            public function leaveNode(Node $node): ?Node
            {
                if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction || $node instanceof Node\Expr\Variable) {
                    $this->unsafe = true;
                }
                if (($node instanceof Node\Expr\ClassConstFetch || $node instanceof Node\Expr\New_ || $node instanceof Node\Expr\StaticCall) && $node->class instanceof Node\Name) {
                    $lower = strtolower($node->class->toString());
                    if ($lower === 'parent') {
                        $this->unsafe = true;
                    }
                    $node->class = new Node\Name\FullyQualified(in_array($lower, ['self', 'static'], true) ? $this->owner : ClassIndex::resolved($node->class));
                }
                if ($node instanceof Node\Expr\ConstFetch && !in_array(strtolower($node->name->toString()), ['null', 'true', 'false'], true)
                    && ($resolved = $node->name->getAttribute('resolvedName')) instanceof Node\Name) {
                    $node->name = new Node\Name\FullyQualified($resolved->toString());
                }

                return $node;
            }
        };
        $traverser = new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\CloningVisitor(), $visitor);
        [$copy] = $traverser->traverse([$expr]);

        return $visitor->unsafe ? null : (new \PhpParser\PrettyPrinter\Standard())->prettyPrintExpr($copy);
    }

    public static function type(Node $type): string
    {
        return match (true) {
            $type instanceof Node\NullableType => '?' . self::type($type->type),
            $type instanceof Node\UnionType => implode('|', array_map(static fn (Node $t) => self::type($t), $type->types)),
            $type instanceof Node\IntersectionType => implode('&', array_map(static fn (Node $t) => self::type($t), $type->types)),
            $type instanceof Node\Identifier => $type->toString(),
            $type instanceof Node\Name && in_array(strtolower($type->toString()), ['self', 'static', 'parent'], true) => $type->toString(),
            $type instanceof Node\Name => '\\' . self::resolved($type),
            default => 'mixed',
        };
    }

    private function fileOf(string $class): ?string
    {
        if (isset($this->classmap[$class])) {
            return $this->classmap[$class];
        }
        foreach ($this->psr4 as $prefix => $dirs) {
            if (str_starts_with($class, $prefix)) {
                foreach ($dirs as $dir) {
                    $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                    if (is_file($file)) {
                        return $file;
                    }
                }
            }
        }

        return null;
    }
}
