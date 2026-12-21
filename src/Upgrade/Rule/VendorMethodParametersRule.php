<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Libraries add parameters to methods in new majors (Laravel 11's TestCase::createTestResponse($response, $request),
 * new optional arguments on Symfony and Laravel classes…). An app class that overrides such a method with the old
 * parameters no longer loads: "Declaration of Tests\TestCase::createTestResponse($response) must be compatible with
 * Illuminate\Foundation\Testing\TestCase::createTestResponse($response, $request)". The whole test suite stops.
 *
 * The override gets the missing parameters, read from the installed vendor/ declaration, after its own: optional,
 * with the library's default, or null where the library requires them (a child may accept more than its parent).
 * The method's code does not change and ignores them, so it does what it did before the upgrade, when nothing
 * passed them; every existing call keeps working. A parameter the app already requires where the library made it
 * optional gets the library's default. Only what PHP demands for the class to load.
 */
final class VendorMethodParametersRule implements CodeRule
{
    /** @param list<string>|null $folders where to look, relative to the app: the local forks, for one run over them */
    public function __construct(private readonly ?array $folders = null)
    {
    }

    public function id(): string
    {
        return 'vendor-method-parameters';
    }

    public function title(): string
    {
        return 'Parameters: methods overriding a library method get the parameters it now declares (ignored, same behavior)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return true;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, $this->folders ?? ['app', 'src', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/\b(extends|implements)\b/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $tokens = null;
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || ($class->extends === null && $class->implements === [])) {
                    continue;
                }
                foreach ($class->getMethods() as $method) {
                    $name = $method->name->toString();
                    if (str_starts_with($name, '__') || $method->isPrivate()) {
                        continue;
                    }
                    $found = $index->libraryMethod($class, $name);
                    if ($found === null) {
                        continue;
                    }
                    $tokens ??= self::tokens($code);
                    $where = $relative . ': ' . ($class->namespacedName?->toString() ?? 'class') . "::{$name}()";
                    $result = self::fix($method, $found['method'], $found['owner'], $code, $tokens, $edits);
                    if ($result['added'] !== []) {
                        $notes[] = "{$where} got " . implode(', ', $result['added']) . ", which {$found['owner']} now declares; the method ignores "
                            . (count($result['added']) > 1 ? 'them' : 'it') . ', as before.';
                    }
                    if (($result['widened'] ?? []) !== []) {
                        $notes[] = "{$where} accepts the types {$found['owner']} now declares: " . implode(', ', $result['widened']) . '. Its code does not change.';
                    }
                    if ($result['skipped'] !== null) {
                        $notes[] = "{$where} no longer matches {$found['owner']}::{$name}(): {$result['skipped']} Fix the parameters by hand.";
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

    /**
     * Queues the edits that make $override accept what $library declares.
     *
     * @param list<\PhpParser\Token> $tokens
     * @return array{added: list<string>, skipped: string|null, widened?: list<string>}
     */
    private static function fix(Stmt\ClassMethod $override, Stmt\ClassMethod $library, string $owner, string $code, array $tokens, SourceEdits $edits): array
    {
        $mine = $override->params;
        $theirs = $library->params;
        foreach ($mine as $param) {
            if ($param->variadic) {
                return ['added' => [], 'skipped' => null]; // accepts any number of arguments already
            }
        }
        $planned = [];
        // Parameters that accept more types in the library (laravel-permission 6: findById(int|string $id)).
        $widened = [];
        foreach ($mine as $i => $param) {
            $missing = isset($theirs[$i]) ? self::missingTypes($param, $theirs[$i]) : [];
            if ($missing !== []) {
                $optional = strtolower(($theirs[$i]->default ?? null) instanceof Node\Expr\ConstFetch ? $theirs[$i]->default->name->toString() : '') === 'null';
                $own = $param->type instanceof Node\NullableType ? [$param->type->type, 'null'] : [$param->type, ...($optional && !self::acceptsNull($param->type) ? ['null'] : [])];
                $type = implode('|', array_unique([SourceEdits::text($code, $own[0]), ...$missing, ...array_slice($own, 1)]));
                // A class among them (string|UnitEnum $action): the library's type as it is, which covers the app's.
                if ($theirs[$i]->type instanceof Node\UnionType && array_filter($theirs[$i]->type->types, static fn (Node $t) => $t instanceof Node\Name) !== []) {
                    $type = ClassIndex::type($theirs[$i]->type) . (in_array('null', $own, true) || ($param->default instanceof Node\Expr\ConstFetch && strtolower($param->default->name->toString()) === 'null') ? (str_contains(ClassIndex::type($theirs[$i]->type), 'null') ? '' : '|null') : '');
                }
                $widened[$i] = "\${$param->var->name} ({$type})";
                $planned[] = static fn () => $edits->replace($param->type->getStartFilePos(), $param->type->getEndFilePos() + 1, $type);
            }
        }
        // Parameters the library made optional where the override still requires them.
        foreach ($mine as $i => $param) {
            $parent = $theirs[$i] ?? null;
            if ($parent === null || $param->default !== null || ($parent->default === null && !$parent->variadic)) {
                continue;
            }
            if ($parent->variadic) {
                return ['added' => [], 'skipped' => "\${$param->var->name} is required where the library takes any number of arguments."];
            }
            $default = ClassIndex::portable($parent->default, $owner);
            if ($default === null) {
                return ['added' => [], 'skipped' => "\${$param->var->name} is optional in the library, with a default that cannot be copied."];
            }
            $nullable = null;
            if (!isset($widened[$i]) && strtolower($default) === 'null' && $param->type !== null && !self::acceptsNull($param->type)) {
                if (!$param->type instanceof Node\Identifier && !$param->type instanceof Node\Name) {
                    return ['added' => [], 'skipped' => "\${$param->var->name} is optional (null) in the library, and its type cannot simply be made nullable."];
                }
                $nullable = $param->type->getStartFilePos();
            }
            $planned[] = static function () use ($edits, $param, $default, $nullable): void {
                if ($nullable !== null) {
                    $edits->insert($nullable, '?');
                }
                $edits->insert($param->var->getEndFilePos() + 1, " = {$default}");
            };
        }
        // Parameters the library added after the override's own.
        $added = [];
        $texts = [];
        $names = array_map(static fn (Node\Param $p) => strtolower((string) $p->var->name), $mine);
        foreach (array_slice($theirs, count($mine)) as $parent) {
            $name = (string) $parent->var->name;
            if (in_array(strtolower($name), $names, true)) {
                return ['added' => [], 'skipped' => "the library's new parameter \${$name} has the name of one of its own."];
            }
            $text = self::parameter($parent, $owner);
            if ($text === null) {
                return ['added' => [], 'skipped' => "the library's new parameter \${$name} cannot be copied safely."];
            }
            $texts[] = $text;
            $added[] = "\${$name}";
            if ($parent->variadic) {
                break;
            }
        }
        if ($texts !== []) {
            $close = self::closingParenOfParams($tokens, $override);
            if ($close === null) {
                return ['added' => [], 'skipped' => 'its parameter list could not be read.'];
            }
            $planned[] = static function () use ($edits, $mine, $texts, $close): void {
                $mine === []
                    ? $edits->insert($close, implode(', ', $texts))
                    : $edits->insert(end($mine)->getEndFilePos() + 1, ', ' . implode(', ', $texts));
            };
        }
        foreach ($planned as $apply) {
            $apply();
        }

        return ['added' => $added, 'skipped' => null, 'widened' => array_values($widened)];
    }

    /**
     * The built-in types the library's parameter accepts and the override's does not. Classes are left alone: whether one
     * covers the other is not for the names to say.
     *
     * @return list<string>
     */
    private static function missingTypes(Node\Param $mine, Node\Param $theirs): array
    {
        $parts = static function (?Node $type) use (&$parts): array {
            return match (true) {
                $type instanceof Node\NullableType => [...$parts($type->type), 'null'],
                $type instanceof Node\UnionType => array_merge(...array_map($parts, $type->types)),
                $type instanceof Node\Identifier => [strtolower($type->toString())],
                default => [],
            };
        };
        $own = $parts($mine->type);
        $builtin = ['int', 'string', 'float', 'bool', 'array', 'null'];
        // Only plain types on the app's side, with one of them in common: anything else is a change to look at.
        if ($mine->type === null || $own === [] || array_diff($own, $builtin) !== [] || array_intersect($own, $parts($theirs->type)) === []) {
            return [];
        }
        if ($mine->default instanceof Node\Expr\ConstFetch && strtolower($mine->default->name->toString()) === 'null') {
            $own[] = 'null';
        }

        $missing = array_values(array_diff(array_intersect($parts($theirs->type), $builtin), $own));
        $classes = $theirs->type instanceof Node\UnionType ? array_filter($theirs->type->types, static fn (Node $t) => $t instanceof Node\Name && !in_array(strtolower($t->toString()), ['self', 'static'], true)) : [];

        return $missing === [] && $classes !== [] && array_diff(array_diff($own, ['null']), $parts($theirs->type)) === [] ? ['class'] : $missing;
    }

    /** The library's parameter as the override writes it: optional (its default, else null), names fully qualified. */
    private static function parameter(Node\Param $param, string $owner): ?string
    {
        $text = '';
        foreach ($param->attrGroups as $group) {
            $text .= '#[' . implode(', ', array_map(static fn (Node\Attribute $a) => '\\' . ClassIndex::resolved($a->name), $group->attrs)) . '] ';
        }
        $type = $param->type;
        if ($type !== null) {
            $written = ClassIndex::type($type);
            if ($param->default === null && !$param->variadic && !self::acceptsNull($type)) {
                $written = match (true) {
                    $type instanceof Node\Identifier, $type instanceof Node\Name => "?{$written}",
                    $type instanceof Node\UnionType && !array_filter($type->types, static fn ($t) => $t instanceof Node\IntersectionType) => "{$written}|null",
                    default => null,
                };
                if ($written === null) {
                    return null;
                }
            }
            $text .= "{$written} ";
        }
        $text .= ($param->byRef ? '&' : '') . ($param->variadic ? '...' : '') . '$' . $param->var->name;
        if ($param->variadic) {
            return $text;
        }
        $default = $param->default === null ? 'null' : ClassIndex::portable($param->default, $owner);

        return $default === null ? null : "{$text} = {$default}";
    }

    private static function acceptsNull(Node $type): bool
    {
        return match (true) {
            $type instanceof Node\NullableType => true,
            $type instanceof Node\Identifier => in_array(strtolower($type->toString()), ['mixed', 'null'], true),
            $type instanceof Node\UnionType => array_filter($type->types, self::acceptsNull(...)) !== [],
            default => false,
        };
    }

    /** @return list<\PhpParser\Token> */
    private static function tokens(string $code): array
    {
        $parser = SourceEdits::parser();
        $parser->parse($code);

        return $parser->getTokens();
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
