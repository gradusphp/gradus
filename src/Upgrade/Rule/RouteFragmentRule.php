<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/**
 * route() puts the parameters that are not in the route's path in the query string, and those without a key went there as
 * they were: many apps passed an anchor that way, route('jobs.show', [$job, '#tasks']), or a whole query ('page=2').
 * Since November 2026 Laravel 12 and 13 encode them (laravel/framework #62401, a security fix): the link becomes
 * ?%23tasks and opens the page at its top, without an error anywhere.
 *
 *     route('jobs.show', [$job, '#tasks'])                →   route('jobs.show', [$job]).'#tasks'
 *     redirect()->route('jobs.show', [$job, '#tasks'])    →   redirect()->route('jobs.show', [$job])->withFragment('#tasks')
 *     link_to_route('jobs.show', $title, [$job, '#t'])    →   link_to(route('jobs.show', [$job]).'#t', $title)
 *     route('jobs.index', ['page=2'])                     →   route('jobs.index', ['page' => '2'])
 *     route('invoice.download', 'id=' . $invoice->id)     →   route('invoice.download', ['id' => $invoice->id])
 *
 * In PHP files and in the PHP of Blade templates. What it is not sure about is listed.
 */
final class RouteFragmentRule implements CodeRule
{
    public function id(): string
    {
        return 'route-fragment';
    }

    public function title(): string
    {
        return 'Laravel 12 / 13: anchors passed to route() as a parameter go after the address (Laravel now encodes them)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(12) || $step->reachesLaravel(13);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = $notes = [];
        foreach ([...iterator_to_array(PhpFiles::in($projectPath, ['app', 'routes', 'src', 'tests'])), ...iterator_to_array(BladeFiles::in($projectPath))] as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            [$new, $unsure] = self::convert($code, str_ends_with($relative, '.blade.php'));
            foreach ($unsure as $line) {
                $notes[] = "{$relative}:{$line}: a # or a query string is passed to a route as a parameter without a key: Laravel now encodes it. Put it after the address, or give it a key.";
            }
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** @return array{string, list<int>} the code, and the lines left to a person */
    public static function convert(string $code, bool $blade): array
    {
        if (!preg_match('/route\w*\s*\(/i', $code)) {
            return [$code, []];
        }
        $edits = new SourceEdits();
        $lines = [];
        foreach ($blade ? [...BladeSegments::of($code), ...self::componentAttributes($code)] : [[0, $code, 0]] as [$offset, $php, $prefix]) {
            foreach (SourceEdits::walk(SourceEdits::parse($php) ?? []) as $node) {
                if (!$node instanceof Expr\CallLike || ($new = self::rewrite($node, $php)) === null) {
                    continue;
                }
                $at = $node->getStartFilePos() + $offset - $prefix;
                if ($new === '') {
                    $lines[] = substr_count($code, "\n", 0, $at) + 1;
                } else {
                    $edits->replace($at, $node->getEndFilePos() + 1 + $offset - $prefix, $new);
                }
            }
        }

        return [$edits->isEmpty() ? $code : $edits->applyTo($code), array_values(array_unique($lines))];
    }

    /** @return string|null the call written again; '' when it needs a person; null when there is nothing to do */
    private static function rewrite(Expr\CallLike $call, string $code): ?string
    {
        $name = match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => strtolower($call->name->getLast()),
            ($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall) && $call->name instanceof Node\Identifier => strtolower($call->name->toString()),
            default => '',
        };
        if (!in_array($name, ['route', 'to_route', 'link_to_route', 'linkroute', 'redirectroute', 'signedroute', 'temporarysignedroute'], true)) {
            return null;
        }
        $kind = self::kindOf($call, $name);
        $args = $call->isFirstClassCallable() ? [] : $call->getArgs();
        $position = in_array($name, ['link_to_route', 'linkroute'], true) ? 2 : ($name === 'temporarysignedroute' ? 2 : 1);
        $parameters = $args[$position] ?? null;
        if ($parameters === null) {
            return null;
        }
        // The parameters without a key that hold an anchor or a query, and whether anything without a key follows.
        $items = $parameters->value instanceof Expr\Array_ ? array_values(array_filter($parameters->value->items)) : [];
        $found = [];
        $lastPlain = null;
        foreach ($items as $i => $item) {
            if ($item->key === null && !$item->unpack) {
                $lastPlain = $i;
                if (self::isFragment($item->value) || self::isQuery($item->value)) {
                    $found[] = $i;
                }
            } elseif ($item->unpack) {
                $lastPlain = $i;
            }
        }
        $alone = $items === [] && (self::isFragment($parameters->value) || self::isQuery($parameters->value));
        if ($found === [] && !$alone) {
            return null;
        }
        $value = $alone ? $parameters->value : $items[$found[0]]->value;
        $named = array_filter($args, static fn (Node\Arg $a) => $a->name !== null || $a->unpack) !== [];
        if ($kind === null || $named || count($found) > 1 || (!$alone && $found[0] !== $lastPlain)) {
            return '';
        }
        // With nothing else before it, a route that needs a parameter would take the value for it (tags.show, '#php').
        $first = $args[0]->value;
        $plainBefore = $alone ? 0 : count(array_filter(array_slice($items, 0, $found[0]), static fn (Node\ArrayItem $i) => $i->key === null));
        if ($plainBefore === 0 && (!$first instanceof Scalar\String_ || preg_match('/(?:^|\.)(?:show|edit|update|destroy|delete)$/', $first->value))) {
            return '';
        }

        $text = SourceEdits::text(...);
        $start = $call->getStartFilePos();
        if (self::isQuery($value)) {
            $quote = $text($code, $value)[0];
            if ($value instanceof Scalar\String_ && preg_match('/^(\w+)=([\w.,-]*)$/', $value->value, $m)) {
                $pair = "{$quote}{$m[1]}{$quote} => {$quote}{$m[2]}{$quote}";
            } elseif ($value instanceof Expr\BinaryOp\Concat && $value->left instanceof Scalar\String_ && preg_match('/^(\w+)=$/', $value->left->value, $m)) {
                $pair = "{$quote}{$m[1]}{$quote} => " . $text($code, $value->right); // 'id=' . $invoice->id
            } else {
                return '';
            }
            $from = $value->getStartFilePos() - $start;

            return substr_replace($text($code, $call), $alone ? "[{$pair}]" : $pair, $from, strlen($text($code, $value)));
        }
        $fragment = $text($code, $value);
        $left = $alone ? '' : self::without($code, $parameters->value, $items, $found[0]);
        $target = $text($code, $args[0]);

        if ($kind === 'link') {
            // link_to_route(name, title, parameters, attributes…) builds link_to(address, title, attributes…).
            $rest = array_map(static fn (Node\Arg $a) => $text($code, $a), [$args[1], ...array_slice($args, 3)]);
            $link = $call instanceof Expr\FuncCall ? 'link_to' : $text($code, $call->class) . '::link';

            return "{$link}(route({$target}" . ($left !== '' ? ", {$left}" : '') . ").{$fragment}, " . implode(', ', $rest) . ')';
        }
        $end = $args[$position]->getEndFilePos() + 1 - $start;
        $after = $args[0]->getEndFilePos() + 1 - $start;
        $keep = $left !== '' ? $left : (isset($args[$position + 1]) ? '[]' : '');
        $whole = substr_replace($text($code, $call), $keep !== '' ? ", {$keep}" : '', $after, $end - $after);

        return $kind === 'redirect' ? "{$whole}->withFragment({$fragment})" : "{$whole}.{$fragment}";
    }

    /** What the call gives back: an address, a redirect or a link. Null for those that need a person. */
    private static function kindOf(Expr\CallLike $call, string $name): ?string
    {
        $class = $call instanceof Expr\StaticCall && $call->class instanceof Node\Name ? $call->class->getLast() : null;
        $on = $call instanceof Expr\MethodCall && $call->var instanceof Expr\FuncCall && $call->var->name instanceof Node\Name ? strtolower($call->var->name->getLast()) : null;

        return match (true) {
            $name === 'to_route' && $call instanceof Expr\FuncCall => 'redirect',
            $name === 'route' && ($on === 'redirect' || $class === 'Redirect') => 'redirect',
            $name === 'route' && ($call instanceof Expr\FuncCall || $on === 'url' || $class === 'URL') => 'address',
            $name === 'link_to_route' && $call instanceof Expr\FuncCall, $name === 'linkroute' && in_array($class, ['Html', 'HTML'], true) => 'link',
            default => null,
        };
    }

    private static function isFragment(Expr $value): bool
    {
        return str_starts_with(self::literalStart($value), '#');
    }

    private static function isQuery(Expr $value): bool
    {
        return preg_match('/^[?&]?\w[\w.\[\]-]*=/', self::literalStart($value)) === 1;
    }

    /** The text a string expression certainly starts with. */
    private static function literalStart(Expr $value): string
    {
        while ($value instanceof Expr\BinaryOp\Concat) {
            $value = $value->left;
        }
        if ($value instanceof Scalar\InterpolatedString) {
            $value = $value->parts[0] ?? null;
        }

        return $value instanceof Scalar\String_ || $value instanceof Node\InterpolatedStringPart ? $value->value : '';
    }

    /**
     * The array's source without one of its items; '' when nothing is left.
     *
     * @param list<Node\ArrayItem> $items
     */
    private static function without(string $code, Expr\Array_ $array, array $items, int $i): string
    {
        if (count($items) === 1) {
            return '';
        }
        [$from, $to] = isset($items[$i + 1])
            ? [$items[$i]->getStartFilePos(), $items[$i + 1]->getStartFilePos()]
            : [$items[$i - 1]->getEndFilePos() + 1, $items[$i]->getEndFilePos() + 1];
        $start = $array->getStartFilePos();

        return substr_replace(SourceEdits::text($code, $array), '', $from - $start, $to - $from);
    }

    /**
     * PHP in the attributes of Blade components (<x-button :href="route(…)">). Elsewhere a ":href" is Vue's, and its
     * route() is JavaScript.
     *
     * @return list<array{int, string, int}> as BladeSegments::of()
     */
    private static function componentAttributes(string $template): array
    {
        $segments = [];
        preg_match_all('/<(?:x-|livewire:)[\w.:-]+(?:\s+|"[^"]*"|\'[^\']*\'|[^"\'>\s])*+>/', $template, $tags, PREG_OFFSET_CAPTURE);
        foreach ($tags[0] as [$tag, $at]) {
            preg_match_all('/\s:(?!:)[\w.:-]+\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $tag, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
            foreach ($attributes as $attribute) {
                [$php, $offset] = $attribute[1][0] !== null ? $attribute[1] : $attribute[2];
                $segments[] = [$at + $offset, "<?php return {$php};", 13];
            }
        }

        return $segments;
    }
}
