<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * PHP wants a property declared again in a child class to have exactly the parent's type. A library that widens one
 * (Filament 4: ?string $navigationIcon → string|BackedEnum|null) stops every app class that sets it: "Type of
 * App\…\PostResource::$navigationIcon must be BackedEnum|string|null (as in class Filament\Resources\Resource)".
 * The app's property gets the type the library now declares, read from vendor/; its value does not change.
 */
final class VendorPropertyTypesRule implements CodeRule
{
    /** @param list<string>|null $folders where to look, relative to the app: the local forks, for one run over them */
    public function __construct(private readonly ?array $folders = null)
    {
    }

    public function id(): string
    {
        return 'vendor-property-types';
    }

    public function title(): string
    {
        return 'Properties: those a class sets again get the type the library now declares (same value)';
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
            if (!preg_match('/\bextends\b/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || $class->extends === null) {
                    continue;
                }
                foreach ($class->getProperties() as $property) {
                    $found = $index->libraryProperty($class, $property->props[0]->name->toString());
                    if ($found === null || self::parts($found['property']->type, $found['owner']) === self::parts($property->type, '')) {
                        continue;
                    }
                    $mine = self::parts($property->type, '');
                    $theirs = self::parts($found['property']->type, $found['owner']);
                    $null = $property->props[0]->default === null ? false : strtolower(SourceEdits::text($code, $property->props[0]->default)) === 'null';
                    $fits = $theirs === [] || in_array('mixed', $theirs, true) || (array_diff($mine, $theirs) === [] && (!$null || in_array('null', $theirs, true)) && ($mine !== [] || self::fits($property->props[0]->default, $theirs)));
                    if (!$fits) {
                        $notes[] = "{$relative}: {$property->props[0]->name}'s type no longer matches {$found['owner']}'s (" . implode('|', $theirs) . '), and its value may not fit it: fix it by hand.';
                        continue;
                    }
                    $name = $property->props[0]->getStartFilePos();
                    $type = implode('|', self::ordered($found['property']->type, $found['owner']));
                    $start = $property->type?->getStartFilePos() ?? $name;
                    $edits->replace($start, $name, $type === '' ? '' : "{$type} ");
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** An untyped property's default, when it says what it is. @param list<string> $types */
    private static function fits(?Node\Expr $default, array $types): bool
    {
        $is = match (true) {
            $default instanceof Node\Scalar\String_ => 'string',
            $default instanceof Node\Scalar\Int_ => 'int',
            $default instanceof Node\Expr\Array_ => 'array',
            $default instanceof Node\Expr\ConstFetch => in_array(strtolower($default->name->toString()), ['true', 'false'], true) ? 'bool' : 'null',
            default => null,
        };

        return $is !== null && in_array($is, $types, true);
    }

    /** @return list<string> the type's members, sorted, so that ?string and null|string are the same */
    private static function parts(?Node $type, string $owner): array
    {
        $parts = array_map(static fn (string $t) => str_contains($t, '\\') ? strtolower($t) : $t, self::ordered($type, $owner));
        sort($parts);

        return $parts;
    }

    /** @return list<string> */
    private static function ordered(?Node $type, string $owner): array
    {
        return match (true) {
            $type === null => [],
            $type instanceof Node\NullableType => [...self::ordered($type->type, $owner), 'null'],
            $type instanceof Node\UnionType => array_merge(...array_map(static fn (Node $t) => self::ordered($t, $owner), $type->types)),
            $type instanceof Node\Name && strtolower($type->toString()) === 'self' && $owner !== '' => ["\\{$owner}"],
            $type instanceof Node\Name => [ClassIndex::type($type)], // with its leading backslash
            default => [strtolower(ClassIndex::type($type))],
        };
    }
}
