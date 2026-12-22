<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Livewire 3 has one kind of event where Livewire 2 had two. emit() and dispatchBrowserEvent() are gone, dispatch()
 * does both, and a few things change without any error:
 * - between components the arguments still arrive one by one; a JavaScript listener (Livewire.on) gets them in one list;
 * - a browser event's data is now dispatch()'s named arguments: event.detail stays the same only for an array;
 * - livewire:load is never fired: livewire:initialized is the event at the same moment.
 * What cannot be told from the code is left as it is, and the migration's check reports it (data/migrations.json):
 * data that may not be an array, calls on objects that may not be components, and a browser event with the name of a
 * Livewire one, which would now reach the listeners of both.
 */
final class LivewireEventsRule implements CodeRule
{
    private const EMITS = ['emit', 'emitup', 'emitself', 'emitto'];
    private const FOLDERS = ['app', 'tests'];
    /** What has Livewire's methods in JavaScript. Livewire 2 also answered to "livewire". */
    private const OBJECT = '(?<![\w.$@])(?:(?:window\.)?[Ll]ivewire|@this|(?:this\.)?\$wire)';

    public function id(): string
    {
        return 'livewire3-events';
    }

    public function title(): string
    {
        return 'Livewire 3: emit() and dispatchBrowserEvent() → dispatch(), and the JavaScript that listens';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $php = [];
        $traits = [];
        foreach (PhpFiles::in($projectPath, self::FOLDERS) as $relative => $absolute) {
            if (str_ends_with($relative, '.blade.php')) {
                continue;
            }
            $code = (string) file_get_contents($absolute);
            if (preg_match('/emit|dispatchBrowserEvent|assert\w*Emitted|BrowserEvent|listeners|extends|[Ll]ivewire/', $code)) {
                $php[$relative] = $code;
            }
            if (preg_match('/\bextends\b/', $code) && preg_match('/^\s+use\s+[\w\\\\]/m', $code)) {
                foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
                    if ($node instanceof Stmt\Class_ && ($chain = self::component($node, $index)) !== null) {
                        $traits += array_fill_keys($chain, true);
                    }
                }
            }
        }
        $scripts = [];
        foreach ([...iterator_to_array(BladeFiles::in($projectPath)), ...self::scripts($projectPath)] as $relative => $absolute) {
            $scripts[$relative] = (string) file_get_contents($absolute);
        }

        $taken = self::livewireEvents([...array_values($php), ...array_values($scripts)]);
        $withArguments = self::listenersWithArguments([...array_values($php), ...array_values($scripts)]);
        $changed = [];
        $notes = [];
        foreach ($php as $relative => $code) {
            $new = str_starts_with($relative, 'tests/') ? self::convertTest($code) : self::convertPhp($code, $index, $traits, $taken);
            // HTML and JavaScript written in PHP strings (table columns, buttons): only when the file is still PHP after it.
            $inStrings = self::convertScript($new, $withArguments);
            if ($inStrings !== $new && SourceEdits::parse($inStrings) !== null) {
                $new = $inStrings;
            }
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$relative}", $new);
                $changed[] = $relative;
            }
        }
        foreach ($scripts as $relative => $code) {
            $new = self::convertScript($code, $withArguments);
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$relative}", $new);
                $changed[] = $relative;
            }
            if (preg_match_all('/[Ll]ivewire\.hook\(\s*[\'"]((?:message|element|component)\.\w+)[\'"]|[\'"](livewire:update)[\'"]/', $new, $m) && $m[0] !== []) {
                $names = implode(', ', array_unique(array_filter([...$m[1], ...$m[2]], static fn (string $n) => $n !== '' && $n !== 'component.init')));
                if ($names !== '') {
                    $notes[] = "{$relative}: Livewire 3 no longer fires {$names}, without any error: see \"JavaScript hooks\" in https://livewire.laravel.com/docs/upgrading.";
                }
            }
        }
        sort($changed);

        return new RuleOutcome($changed, $notes);
    }

    /**
     * @param array<string, true> $traits traits that components use
     * @param list<string> $taken names of Livewire's own events in the app
     */
    public static function convertPhp(string $code, ClassIndex $index, array $traits = [], array $taken = []): string
    {
        if (!preg_match('/->\s*(?:emit|dispatchBrowserEvent)/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
            return $code;
        }
        $edits = new SourceEdits();
        // A component handed over to other code: function run(Spotlight $spotlight) { $spotlight->emit(…); }
        foreach (SourceEdits::walk($stmts) as $function) {
            if (!$function instanceof Node\FunctionLike) {
                continue;
            }
            $given = [];
            foreach ($function->getParams() as $param) {
                $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
                if ($type instanceof Node\Name && is_string($param->var->name ?? null) && (strcasecmp(ClassIndex::resolved($type), 'Livewire\\Component') === 0
                    || (($declaration = $index->declaration(ClassIndex::resolved($type))) !== null && self::component($declaration['node'], $index) !== null))) {
                    $given[$param->var->name] = true;
                }
            }
            foreach ($given !== [] ? SourceEdits::walk($function->getStmts() ?? []) : [] as $call) {
                if ($call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && is_string($call->var->name) && isset($given[$call->var->name])
                    && $call->name instanceof Node\Identifier && !$call->isFirstClassCallable() && in_array($method = strtolower($call->name->toString()), ['emit', 'emitto', 'emitself'], true)) {
                    self::emit($edits, $code, $call, $method, []);
                }
            }
        }
        foreach (SourceEdits::walk($stmts) as $class) {
            $isComponent = ($class instanceof Stmt\Class_ && self::component($class, $index) !== null)
                || ($class instanceof Stmt\Trait_ && isset($traits[strtolower((string) $class->namespacedName)]));
            if (!$isComponent) {
                continue;
            }
            $own = self::listenerNames($class);
            foreach (SourceEdits::walk($class->stmts) as $call) {
                if (!$call instanceof Expr\MethodCall || !$call->var instanceof Expr\Variable || $call->var->name !== 'this' || !$call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                    continue;
                }
                $method = strtolower($call->name->toString());
                if (in_array($method, self::EMITS, true)) {
                    self::emit($edits, $code, $call, $method, $own);
                } elseif ($method === 'dispatchbrowserevent') {
                    $name = $call->getArgs()[0]->value ?? null;
                    if (!$name instanceof String_ || !in_array($name->value, $taken, true)) {
                        self::browserEvent($edits, $code, $call, 'dispatch');
                    }
                }
            }
        }

        return $edits->isEmpty() ? $code : $edits->applyTo($code);
    }

    /** @param list<string> $own events the component listens to */
    private static function emit(SourceEdits $edits, string $code, Expr\MethodCall $call, string $method, array $own): void
    {
        $args = $call->getArgs();
        $end = $call->getEndFilePos() + 1;
        // up() on the event has no equivalent, as emitUp() for an event the component itself listens to: it would now hear it.
        $next = $call->getAttribute('parent');
        if ($args === [] || ($next instanceof Expr\MethodCall && $next->var === $call && $next->name instanceof Node\Identifier && strtolower($next->name->toString()) === 'up')) {
            return;
        }
        if ($method === 'emitup' && (!$args[0]->value instanceof String_ || in_array($args[0]->value->value, $own, true))) {
            return;
        }
        if ($method === 'emitto') {
            if (count($args) < 2 || $args[0]->unpack || $args[1]->unpack) {
                return;
            }
            $edits->replace($args[0]->getStartFilePos(), $args[1]->getStartFilePos(), '');
            $edits->insert($end, '->to(' . SourceEdits::text($code, $args[0]) . ')');
        } elseif ($method === 'emitself') {
            $edits->insert($end, '->self()');
        }
        $edits->replace($call->name->getStartFilePos(), $call->name->getEndFilePos() + 1, 'dispatch');
    }

    /** The data as dispatch()'s own arguments: ['id' => 1] → id: 1. Anything that may not be an array is left. */
    private static function browserEvent(SourceEdits $edits, string $code, Expr\MethodCall $call, string $as): void
    {
        $args = $call->getArgs();
        if ($args === [] || count($args) > 2 || $args[0]->unpack || ($args[1]->unpack ?? false) || $args[0]->name !== null || isset($args[1]->name)) {
            return;
        }
        $data = $args[1]->value ?? null;
        $from = $args[0]->getEndFilePos() + 1;
        if ($data instanceof Expr\Array_ && $data->items !== []) {
            $named = [];
            foreach ($data->items as $item) {
                if ($item->unpack || $item->byRef || ($item->key !== null && !$item->key instanceof String_)) {
                    return;
                }
                $named[] = $item->key?->value;
            }
            $list = array_filter($named, static fn (?string $k) => $k !== null) === [];
            if (!$list && (in_array(null, $named, true) || in_array('event', $named, true))) {
                return;
            }
            if ($list || array_filter($named, static fn (string $k) => !preg_match('/^[a-zA-Z_]\w*$/', $k)) === []) {
                $text = SourceEdits::text($code, $data);
                $open = $text[0] === '[' ? 1 : (int) strpos($text, '(') + 1;
                $gap = strlen(substr($code, 0, $data->getStartFilePos())) - strlen(rtrim(substr($code, 0, $data->getStartFilePos()), ' '));
                $edits->replace($data->getStartFilePos() - ($text[$open] === "\n" ? $gap : 0), $data->getStartFilePos() + $open, '');
                // A comma after the last item and one after the array would be two.
                $inside = substr($text, $open, -1);
                $after = ltrim(substr($code, $args[1]->getEndFilePos() + 1, 50));
                $last = end($data->items);
                $tail = substr($code, $last->getEndFilePos() + 1, $data->getEndFilePos() - $last->getEndFilePos() - 1);
                $edits->replace($last->getEndFilePos() + 1, $data->getEndFilePos() + 1, str_starts_with($after, ',') || !str_contains($inside, "\n") ? rtrim(preg_replace('/,/', '', $tail, 1) ?? $tail) : $tail);
                foreach ($data->items as $item) {
                    if ($item->key instanceof String_) {
                        $edits->replace($item->key->getStartFilePos(), $item->value->getStartFilePos(), "{$item->key->value}: ");
                    }
                }
            } else {
                $edits->insert($data->getStartFilePos(), '...');
            }
        } elseif ($data instanceof Expr\FuncCall && $data->name instanceof Node\Name && strtolower($data->name->toString()) === 'compact') {
            $edits->insert($data->getStartFilePos(), '...');
        } elseif ($data instanceof Expr\Variable && is_string($data->name) && (self::isArrayParameter($call, $data->name) || self::isAlwaysANamedArray($call, $data->name))) {
            $edits->insert($data->getStartFilePos(), '...');
        } elseif (($data instanceof Expr\Array_) || ($data instanceof Expr\ConstFetch && strtolower($data->name->toString()) === 'null')) {
            $edits->replace($from, $data->getEndFilePos() + 1, '');
        } elseif ($data !== null) {
            return;
        }
        $edits->replace($call->name->getStartFilePos(), $call->name->getEndFilePos() + 1, $as);
    }

    /** A variable of this method that only ever holds arrays written there, with names as keys: $msg = ['type' => …]. */
    private static function isAlwaysANamedArray(Node $node, string $name): bool
    {
        do {
            $node = $node->getAttribute('parent');
        } while ($node instanceof Node && !$node instanceof Node\FunctionLike);
        if (!$node instanceof Node\FunctionLike || array_filter($node->getParams(), static fn (Node\Param $p) => $p->var instanceof Expr\Variable && $p->var->name === $name) !== []) {
            return false;
        }
        $assigned = false;
        foreach (SourceEdits::walk($node->getStmts() ?? []) as $variable) {
            if (!$variable instanceof Expr\Variable || $variable->name !== $name) {
                continue;
            }
            $parent = $variable->getAttribute('parent');
            if ($parent instanceof Expr\Assign && $parent->var === $variable) {
                $keys = $parent->expr instanceof Expr\Array_ ? array_map(static fn (?Node\ArrayItem $i) => $i !== null && !$i->unpack && $i->key instanceof String_ ? $i->key->value : null, $parent->expr->items) : [null];
                if ($keys === [] || in_array(null, $keys, true) || in_array('event', $keys, true)) {
                    return false;
                }
                $assigned = true;
            } elseif (!$parent instanceof Node\Arg || !$parent->getAttribute('parent') instanceof Expr\MethodCall || $parent->getAttribute('parent')->name->name !== 'dispatchBrowserEvent') {
                return false; // changed or handed over somewhere: what it holds is no longer certain
            }
        }

        return $assigned;
    }

    private static function isArrayParameter(Node $node, string $name): bool
    {
        while (($node = $node->getAttribute('parent')) instanceof Node) {
            if (!$node instanceof Node\FunctionLike) {
                continue;
            }
            foreach ($node->getParams() as $param) {
                if ($param->var instanceof Expr\Variable && $param->var->name === $name) {
                    $isArray = $param->type instanceof Node\Identifier && strtolower($param->type->toString()) === 'array';
                    foreach ($isArray ? SourceEdits::walk($node->getStmts() ?? []) : [] as $inner) {
                        if ($inner instanceof Expr\Assign && $inner->var instanceof Expr\Variable && $inner->var->name === $name) {
                            return false;
                        }
                    }

                    return $isArray;
                }
            }
            if (!$node instanceof Expr\ArrowFunction) {
                return false;
            }
        }

        return false;
    }

    /** Tests of components: the same events, asserted under their new names. */
    public static function convertTest(string $code): string
    {
        if (!preg_match('/[Ll]ivewire/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
            return $code;
        }
        $names = ['assertemitted' => 'assertDispatched', 'assertnotemitted' => 'assertNotDispatched', 'assertemittedto' => 'assertDispatchedTo'];
        $edits = new SourceEdits();
        foreach (SourceEdits::walk($stmts) as $call) {
            if (!$call instanceof Expr\MethodCall || !$call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                continue;
            }
            $method = strtolower($call->name->toString());
            if (isset($names[$method]) || ($method === 'emit' && self::startsFromLivewireTest($call))) {
                $edits->replace($call->name->getStartFilePos(), $call->name->getEndFilePos() + 1, $names[$method] ?? 'dispatch');
            } elseif (in_array($method, ['assertdispatchedbrowserevent', 'assertnotdispatchedbrowserevent'], true)) {
                self::browserEvent($edits, $code, $call, $method === 'assertdispatchedbrowserevent' ? 'assertDispatched' : 'assertNotDispatched');
            }
        }

        return $edits->isEmpty() ? $code : $edits->applyTo($code);
    }

    private static function startsFromLivewireTest(Expr $call): bool
    {
        while ($call instanceof Expr\MethodCall) {
            $call = $call->var;
        }

        return ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && str_ends_with(ClassIndex::resolved($call->class), 'Livewire'))
            || ($call instanceof Expr\FuncCall && $call->name instanceof Node\Name && str_ends_with(strtolower($call->name->toString()), 'livewire'));
    }

    /** @param list<string> $withArguments events whose JavaScript listeners read arguments */
    public static function convertScript(string $code, array $withArguments = []): string
    {
        if (!preg_match('/emit|[Ll]ivewire|@this|\$wire/', $code)) {
            return $code;
        }
        $code = (string) preg_replace('/\blivewire:load\b(?![\w-])/', 'livewire:initialized', $code);

        $edits = new SourceEdits();
        preg_match_all('/(' . self::OBJECT . ')\.(emit|emitUp|emitSelf|emitTo|on|find)\s*\(|(?<![\w.$])(\$emit(?:Up|Self|To)?)\s*\(/', $code, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($calls as $call) {
            $start = $call[0][1];
            $open = $start + strlen($call[0][0]);
            $args = self::arguments($code, $open);
            if ($args === null || $args === []) {
                continue;
            }
            $inMarkup = ($call[3][0] ?? null) !== null;
            $object = $inMarkup ? '' : (string) $call[1][0];
            $name = preg_replace('/^(window\.)?livewire$/', '$1Livewire', $object);
            $method = $inMarkup ? (string) $call[3][0] : (string) $call[2][0];
            if ($inMarkup && !self::inWireAttribute($code, $start)) {
                continue;
            }
            if ($method === 'on' || $method === 'find') {
                if ($name !== $object) {
                    $edits->replace($start, $start + strlen($object), (string) $name);
                }
                if ($method === 'on' && isset($args[1]) && ($listener = self::listener($args[1][1])) !== null) {
                    foreach ($listener as [$at, $text]) {
                        $edits->insert($args[1][0] + $at, $text);
                    }
                }
                continue;
            }
            $to = str_ends_with($method, 'To');
            if ($to && count($args) < 2) {
                continue;
            }
            $event = $args[$to ? 1 : 0][1];
            $rest = array_slice($args, $to ? 2 : 1);
            $last = end($args);
            if ($rest !== []) {
                $edits->insert($rest[0][0], '[');
                $edits->insert($last[0] + strlen($last[1]), ']');
            } elseif (in_array(trim($event, '\'"`\\'), $withArguments, true)) {
                $edits->insert($last[0] + strlen($last[1]), ', []');
            }
            $edits->replace($start, $open, ($inMarkup ? '$' : "{$name}.") . 'dispatch' . match (true) {
                $to => 'To',
                str_ends_with($method, 'Self') => 'Self',
                default => '',
            } . '(');
        }

        return $edits->isEmpty() ? $code : $edits->applyTo($code);
    }

    /**
     * What to write where, so that a listener takes its arguments from one list (inserted, never replaced: its body may
     * hold other calls to change). Null when it takes none, already does, or cannot be told.
     *
     * @return list<array{int, string}>|null offset in the callback and text
     */
    private static function listener(string $callback): ?array
    {
        if (preg_match('/\barguments\b/', $callback)) {
            return null;
        }
        if (preg_match('/^[A-Za-z_$][\w$.]*$/', $callback)) {
            return [[0, '([...args]) => '], [strlen($callback), '(...args)']];
        }
        if (preg_match('/^((?:async\s+)?)([A-Za-z_$][\w$]*)\s*=>/', $callback, $m)) {
            return [[strlen($m[1]), '(['], [strlen($m[1]) + strlen($m[2]), '])']];
        }
        if (!preg_match('/^(?:async\s+)?(?:function\b\s*[\w$]*\s*)?\(/', $callback, $m)) {
            return null;
        }
        $params = self::arguments($callback, strlen($m[0]));
        if ($params === null || $params === [] || (count($params) === 1 && str_starts_with($params[0][1], '['))) {
            return null;
        }
        $last = end($params);

        return [[$params[0][0], '['], [$last[0] + strlen($last[1]), ']']];
    }

    /**
     * The arguments of a call in JavaScript (Blade's echoes and PHP's joined strings inside them included).
     *
     * @param int $from offset after the opening parenthesis
     * @return list<array{int, string}>|null offset and text of each; null when the call does not end
     */
    private static function arguments(string $code, int $from): ?array
    {
        $args = [];
        $depth = 0;
        $quote = null;
        $start = $from;
        $add = static function (int $start, int $end) use ($code, &$args): void {
            $text = substr($code, $start, $end - $start);
            if (trim($text) !== '') {
                $args[] = [$start + strlen($text) - strlen(ltrim($text)), trim($text)];
            }
        };
        for ($i = $from, $n = min(strlen($code), $from + 20000); $i < $n; $i++) {
            $c = $code[$i];
            if ($quote !== null) {
                if ($c === '\\' && ($code[$i + 1] ?? '') !== $quote) {
                    $i++;
                } elseif ($c === $quote && $code[$i - 1] !== '\\') {
                    $quote = null;
                }
                continue;
            }
            $two = substr($code, $i, 2);
            if ($two === '//' || $two === '/*') {
                $end = strpos($code, $two === '//' ? "\n" : '*/', $i);
                if ($end === false) {
                    return null;
                }
                $i = $two === '//' ? $end : $end + 1;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                // In a PHP string the quotes are written \' : an opening one like any other, closed by the next \'.
                if ($code[$i - 1] === '\\') {
                    $end = strpos($code, "\\{$c}", $i + 1);
                    if ($end === false) {
                        return null;
                    }
                    $i = $end + 1;
                    continue;
                }
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' && $depth === 0) {
                $add($start, $i);

                return $args;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth < 0) {
                    return null;
                }
            } elseif ($c === ',' && $depth === 0) {
                $add($start, $i);
                $start = $i + 1;
            }
        }

        return null;
    }

    /** $emit() is Livewire's in a wire:… attribute only: elsewhere it is a Vue component's. */
    private static function inWireAttribute(string $code, int $offset): bool
    {
        $before = substr($code, max(0, $offset - 600), min(600, $offset));

        return preg_match('/\bwire:[\w:.-]+\s*=\s*\\\\?["\'](?!.*\bwire:)([^<]*)$/s', $before, $m) === 1 && !preg_match('/["\']\s+[@:\w.-]+\s*=\s*\\\\?["\']/', $m[1]);
    }

    /** A Livewire component, directly or through a class of the app. */
    public static function isComponent(Stmt\Class_ $class, ClassIndex $index): bool
    {
        return self::component($class, $index) !== null;
    }

    /**
     * The class names above a component (its traits included), in lower case, or null when it is not one or when the
     * app gives emit() or dispatch() a meaning of its own.
     *
     * @return list<string>|null
     */
    private static function component(Stmt\ClassLike $class, ClassIndex $index, int $depth = 0): ?array
    {
        $names = [];
        foreach ($class->getMethods() as $method) {
            if (in_array(strtolower($method->name->toString()), [...self::EMITS, 'dispatch', 'dispatchbrowserevent'], true)) {
                return null;
            }
        }
        $isComponent = $class instanceof Stmt\Trait_;
        if ($class instanceof Stmt\Class_ && $class->extends !== null && $depth < 15) {
            $parent = ClassIndex::resolved($class->extends);
            if (strcasecmp($parent, 'Livewire\\Component') === 0) {
                $isComponent = true;
            } elseif (($declaration = $index->declaration($parent)) !== null && ($above = self::component($declaration['node'], $index, $depth + 1)) !== null) {
                $isComponent = true;
                $names = $above;
            }
        }
        if (!$isComponent) {
            return null;
        }
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $name = ClassIndex::resolved($trait);
                $declaration = $depth < 15 ? $index->declaration($name) : null;
                $above = $declaration !== null ? self::component($declaration['node'], $index, $depth + 1) : [];
                if ($above === null) {
                    return null;
                }
                $names = [...$names, strtolower($name), ...$above];
            }
        }

        return $names;
    }

    /** @return list<string> every text in $listeners and getListeners() */
    private static function listenerNames(Stmt\ClassLike $class): array
    {
        $names = [];
        foreach ($class->stmts as $stmt) {
            $listens = ($stmt instanceof Stmt\Property && $stmt->props[0]->name->toString() === 'listeners')
                || ($stmt instanceof Stmt\ClassMethod && strtolower($stmt->name->toString()) === 'getlisteners');
            foreach ($listens ? SourceEdits::walk([$stmt]) : [] as $node) {
                if ($node instanceof String_) {
                    $names[] = $node->value;
                }
            }
        }

        return $names;
    }

    /**
     * Names of the events Livewire 2 kept apart from the browser's: emitted, or listened to by a component or script.
     *
     * @param list<string> $sources
     * @return list<string>
     */
    private static function livewireEvents(array $sources): array
    {
        $names = [];
        foreach ($sources as $code) {
            if (preg_match('/\$listeners|getListeners/', $code)) {
                foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
                    if ($node instanceof Stmt\ClassLike) {
                        array_push($names, ...self::listenerNames($node));
                    }
                }
            }
            preg_match_all('/(?:->|\.|\$)emit(?:Up|Self|To\s*\([^,()]+,|)\s*\(?\s*\\\\?[\'"]([^\'"\\\\]+)|' . self::OBJECT . '\.on\(\s*[\'"]([^\'"]+)/', $code, $m);
            array_push($names, ...array_filter([...$m[1], ...$m[2]]));
            // After an interrupted run some are already converted: the same answer as the first time.
            preg_match_all('/\$this->dispatch\(\s*[\'"]([^\'"]+)/', $code, $m);
            array_push($names, ...$m[1]);
        }

        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $sources
     * @return list<string>
     */
    private static function listenersWithArguments(array $sources): array
    {
        $names = [];
        foreach ($sources as $code) {
            preg_match_all('/' . self::OBJECT . '\.on\s*\(/', $code, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$text, $offset]) {
                $args = self::arguments($code, $offset + strlen($text)) ?? [];
                if (isset($args[1]) && (self::listener($args[1][1]) !== null || preg_match('/^(?:async\s*)?(?:function\s*)?\(\s*\[/', $args[1][1]))) {
                    $names[] = trim($args[0][1], '\'"`');
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** The app's own scripts: not the ones a build or a package wrote. @return array<string, string> */
    private static function scripts(string $projectPath): array
    {
        $found = [];
        foreach (['resources', 'public'] as $folder) {
            if (!is_dir("{$projectPath}/{$folder}")) {
                continue;
            }
            foreach (\Gradus\Project\AppFolders::files("{$projectPath}/{$folder}") as $file) {
                $relative = substr($file->getPathname(), strlen($projectPath) + 1);
                if (!preg_match('/(?<!\.min)\.(js|ts|vue)$/', $relative) || str_starts_with($relative, 'public/vendor/') || str_starts_with($relative, 'public/build/') || !$file->isFile() || $file->getSize() > 500_000) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (preg_match('/[Ll]ivewire|\$wire/', $code) && max(array_map('strlen', explode("\n", $code))) < 1000) {
                    $found[$relative] = $file->getPathname();
                }
            }
        }
        ksort($found);

        return $found;
    }
}
