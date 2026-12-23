<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Libraries add native return types in new majors (Symfony 6 under Laravel 9, Laravel 10's own contracts, Laravel
 * Excel 4…). An app class that overrides such a method without the type no longer loads: "Declaration of
 * App\Http\Request::getSchemeAndHttpHost() must be compatible with Symfony\…\Request::getSchemeAndHttpHost(): string".
 * The override gets the parent's return type, read from the installed vendor code. That is what PHP demands,
 * so the app's behavior does not change; the class just loads again. A method that returned nothing somewhere
 * (`return;`, or no return at its end) gave null: with a type PHP wants it written, `return null;`.
 */
final class VendorReturnTypesRule implements CodeRule
{
    /** @param list<string>|null $folders where to look, relative to the app: the local forks, for one run over them */
    public function __construct(private readonly ?array $folders = null)
    {
    }

    /** @var array<string, string>|null class => file, from Composer's autoloader */
    private ?array $classmap = null;
    /** @var array<string, list<string>> */
    private array $psr4 = [];
    /** @var array<string, array{node: Stmt\ClassLike, file: string, vendor: bool}|null> */
    private array $declarations = [];

    public function id(): string
    {
        return 'vendor-return-types';
    }

    public function title(): string
    {
        return 'Return types: methods overriding a library method get the native return type it now declares';
    }

    public function appliesTo(StepContext $step): bool
    {
        return true;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $this->loadAutoloader($projectPath);
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, $this->folders ?? ['app', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/\b(extends|implements)\b/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $parser = SourceEdits::parser();
            $parser->parse($code);
            $tokens = $parser->getTokens();
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_) {
                    continue;
                }
                $parents = array_filter([$class->extends, ...$class->implements]);
                foreach ($class->getMethods() as $method) {
                    $name = $method->name->toString();
                    if ($method->returnType !== null || str_starts_with($name, '__')) {
                        continue;
                    }
                    foreach ($parents as $parent) {
                        $found = $this->vendorMethod(self::resolved($parent), $name);
                        if ($found === null) {
                            continue;
                        }
                        [$parentMethod, $owner] = $found;
                        $close = self::closingParenOfParams($tokens, $method);
                        if ($close !== null) {
                            $edits->insert($close + 1, ': ' . self::typeToString($parentMethod->returnType, $owner));
                            if (!self::writeReturns($method, $parentMethod->returnType, $code, $edits)) {
                                $notes[] = "{$relative}: {$name}() must now return " . self::typeToString($parentMethod->returnType, $owner) . ", as {$owner} declares, and what it returns does not fit: fix it by hand.";
                            }
                        }
                        break;
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** What the method returns, written as its new type asks. @return bool false when it cannot be */
    private static function writeReturns(Stmt\ClassMethod $method, Node $type, string $code, SourceEdits $edits): bool
    {
        if ($method->stmts === null) {
            return true;
        }
        $returns = [];
        if (!self::ownReturns($method->stmts, $returns)) {
            return true; // a generator
        }
        $plain = $type instanceof Node\Identifier ? strtolower($type->toString()) : null;
        if ($plain === 'void') {
            $fits = true;
            foreach ($returns as $return) {
                if ($return->expr instanceof Node\Expr\ConstFetch && strtolower($return->expr->name->toString()) === 'null') {
                    $edits->replace($return->getStartFilePos(), $return->getEndFilePos() + 1, 'return;');
                } elseif ($return->expr !== null) {
                    $fits = false;
                }
            }

            return $fits;
        }
        $null = $type instanceof Node\NullableType || in_array($plain, ['mixed', 'null'], true)
            || ($type instanceof Node\UnionType && array_filter($type->types, static fn (Node $t) => $t instanceof Node\Identifier && strtolower($t->toString()) === 'null') !== []);
        $empty = array_filter($returns, static fn (Stmt\Return_ $r) => $r->expr === null);
        if (!$null) {
            return $empty === [];
        }
        foreach ($empty as $return) {
            $edits->replace($return->getStartFilePos(), $return->getEndFilePos() + 1, 'return null;');
        }
        if (!self::leaves($method->stmts)) {
            $last = $method->stmts === [] ? null : $method->stmts[count($method->stmts) - 1];
            if ($last === null) {
                $edits->insert($method->getEndFilePos(), ' return null; ');
            } else {
                $start = (int) strrpos(substr($code, 0, $last->getStartFilePos()), "\n") + 1;
                $indent = substr($code, $start, $last->getStartFilePos() - $start);
                $edits->insert($last->getEndFilePos() + 1, trim($indent) === '' ? "\n\n{$indent}return null;" : ' return null;');
            }
        }

        return true;
    }

    /** The return statements of this body, not of the functions and classes in it. @param list<Stmt\Return_> $returns @return bool false for a generator */
    private static function ownReturns(array $nodes, array &$returns): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node\Expr\Yield_ || $node instanceof Node\Expr\YieldFrom) {
                return false;
            }
            if (!$node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Stmt\Return_) {
                $returns[] = $node;
            }
            foreach ($node->getSubNodeNames() as $name) {
                if (!self::ownReturns(is_array($node->$name) ? $node->$name : [$node->$name], $returns)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** The body never reaches its end: it returns or throws before. @param list<Node> $stmts */
    private static function leaves(array $stmts): bool
    {
        $last = $stmts === [] ? null : $stmts[count($stmts) - 1];

        return match (true) {
            $last instanceof Stmt\Return_, $last instanceof Stmt\Expression && ($last->expr instanceof Node\Expr\Throw_ || $last->expr instanceof Node\Expr\Exit_) => true,
            $last instanceof Stmt\If_ => $last->else !== null && self::leaves($last->stmts) && self::leaves($last->else->stmts)
                && array_filter($last->elseifs, static fn (Stmt\ElseIf_ $e) => !self::leaves($e->stmts)) === [],
            $last instanceof Stmt\TryCatch => ($last->finally !== null && self::leaves($last->finally->stmts))
                || (self::leaves($last->stmts) && array_filter($last->catches, static fn (Stmt\Catch_ $c) => !self::leaves($c->stmts)) === []),
            default => false,
        };
    }

    /**
     * The method as declared in the vendor class or interface (or their ancestors), when it has a return type.
     *
     * @return array{Stmt\ClassMethod, string}|null the method and the class that declares it
     */
    private function vendorMethod(string $class, string $method, int $depth = 0): ?array
    {
        $declaration = $depth > 12 ? null : $this->declaration($class);
        if ($declaration === null) {
            return null;
        }
        $node = $declaration['node'];
        foreach ($node->getMethods() as $m) {
            if (strcasecmp($m->name->toString(), $method) !== 0) {
                continue;
            }
            if ($m->returnType !== null && !$m->isPrivate()) {
                return [$m, $class];
            }
            // An app class in between gets the same fix from this rule: keep looking above it.
            if ($declaration['vendor'] || $m->isPrivate()) {
                return null;
            }
            break;
        }
        $ancestors = match (true) {
            $node instanceof Stmt\Class_ => array_filter([$node->extends, ...$node->implements]),
            $node instanceof Stmt\Interface_ => $node->extends,
            default => [],
        };
        foreach ($ancestors as $ancestor) {
            if (($found = $this->vendorMethod(self::resolved($ancestor), $method, $depth + 1)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array{node: Stmt\ClassLike, file: string, vendor: bool}|null */
    private function declaration(string $class): ?array
    {
        if (array_key_exists($class, $this->declarations)) {
            return $this->declarations[$class];
        }
        $file = $this->fileOf($class);
        $this->declarations[$class] = null;
        if ($file === null || ($stmts = SourceEdits::parse((string) file_get_contents($file))) === null) {
            return null;
        }
        foreach (SourceEdits::walk($stmts) as $node) {
            if ($node instanceof Stmt\ClassLike && $node->namespacedName !== null && strcasecmp($node->namespacedName->toString(), $class) === 0) {
                return $this->declarations[$class] = ['node' => $node, 'file' => $file, 'vendor' => str_contains($file, '/vendor/')];
            }
        }

        return null;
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

    /** Composer's generated maps: plain arrays of paths, read without loading any class. */
    private function loadAutoloader(string $projectPath): void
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
        $this->declarations = [];
    }

    private static function resolved(Node\Name $name): string
    {
        return ltrim(($name->getAttribute('resolvedName') ?? $name)->toString(), '\\');
    }

    /** The type as the app must write it: names fully qualified, `self` as the class that declares it. */
    private static function typeToString(Node $type, string $owner): string
    {
        return match (true) {
            $type instanceof Node\NullableType => '?' . self::typeToString($type->type, $owner),
            $type instanceof Node\UnionType => implode('|', array_map(static fn (Node $t) => self::typeToString($t, $owner), $type->types)),
            $type instanceof Node\IntersectionType => implode('&', array_map(static fn (Node $t) => self::typeToString($t, $owner), $type->types)),
            $type instanceof Node\Identifier => $type->toString(),
            $type instanceof Node\Name && strtolower($type->toString()) === 'self' => '\\' . $owner,
            $type instanceof Node\Name && strtolower($type->toString()) === 'static' => 'static',
            $type instanceof Node\Name => '\\' . self::resolved($type),
            default => 'mixed',
        };
    }

    /** @param list<\PhpParser\Token> $tokens */
    private static function closingParenOfParams(array $tokens, Stmt\ClassMethod $method): ?int
    {
        $nameEnd = $method->name->getEndFilePos();
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token->pos <= $nameEnd) {
                continue;
            }
            if ($token->text === '(') {
                $depth++;
            } elseif ($token->text === ')' && --$depth === 0) {
                return $token->pos;
            }
        }

        return null;
    }
}
