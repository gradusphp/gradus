<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Livewire 3 refuses a component whose view has more than one element at its top (MultipleRootElementsDetectedException
 * in debug mode); Livewire 2 rendered the page and only complained in the browser's console. Such a view is wrapped in one
 * <div style="display: contents">, which takes no part in the layout. A view that cannot be read with certainty (tags that
 * do not match, @extends) is left as it is. The same for a view that is only a <script>, where Livewire 3 finds no element, and for an
 * empty one.
 */
final class LivewireRootRule implements CodeRule
{
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    public function id(): string
    {
        return 'livewire3-single-root';
    }

    public function title(): string
    {
        return 'Livewire 3: views of components with several top elements get one around them';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $views = [];
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_ends_with($relative, '.blade.php') || !preg_match('/\bextends\b/', $code)) {
                continue;
            }
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
                if ($node instanceof Stmt\Class_ && LivewireEventsRule::isComponent($node, $index)) {
                    $views += array_fill_keys(self::viewsOf($node, $relative), true);
                }
            }
        }
        $changed = [];
        foreach (array_keys($views) as $view) {
            $relative = 'resources/views/' . str_replace('.', '/', (string) $view) . '.blade.php';
            if (!is_file("{$projectPath}/{$relative}")) {
                continue;
            }
            $code = (string) file_get_contents("{$projectPath}/{$relative}");
            $new = self::wrap($code, "{$projectPath}/resources/views");
            if ($new !== $code) {
                file_put_contents("{$projectPath}/{$relative}", $new);
                $changed[] = $relative;
            }
        }
        sort($changed);

        return new RuleOutcome($changed);
    }

    /** @return list<string> the views its render() names; without a render(), the one Livewire looks for */
    public static function viewsOf(Stmt\Class_ $class, string $relative): array
    {
        $render = $class->getMethod('render');
        if ($render === null) {
            if (!preg_match('#^app/(?:Http/)?Livewire/(.+)\.php$#', $relative, $m)) {
                return [];
            }

            return ['livewire.' . implode('.', array_map(
                static fn (string $part): string => strtolower((string) preg_replace('/(?<!^)(?=[A-Z])/', '-', $part)),
                explode('/', $m[1]),
            ))];
        }
        // view($view): the names that variable gets.
        $views = $inVariables = [];
        foreach (SourceEdits::walk($render->stmts ?? []) as $node) {
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->getLast()) === 'view'
                && ($node->args[0] ?? null) instanceof Node\Arg && $node->args[0]->value instanceof Node\Expr\Variable && is_string($node->args[0]->value->name)) {
                $inVariables[$node->args[0]->value->name] = true;
            }
        }
        foreach (SourceEdits::walk($render->stmts ?? []) as $node) {
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && strtolower($node->name->getLast()) === 'view'
                && ($node->args[0] ?? null) instanceof Node\Arg && $node->args[0]->value instanceof String_) {
                $views[] = str_replace('/', '.', $node->args[0]->value->value);
            } elseif ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\Variable && is_string($node->var->name) && $node->expr instanceof String_ && isset($inVariables[$node->var->name])) {
                $views[] = str_replace('/', '.', $node->expr->value);
            }
        }

        return $views;
    }

    public static function wrap(string $code, ?string $viewsFolder = null): string
    {
        $roots = self::roots($code, $viewsFolder);
        // Only a <script>, or nothing but comments: Livewire 3 finds no element at all ("childNodes" on null, "missing root tag").
        $empty = trim((string) preg_replace('/\{\{--.*?--\}\}|<!--.*?-->/s', '', $code)) === '';
        if ($roots === null || $roots === 1 || ($roots === 0 && !$empty && !str_contains($code, '<script'))) {
            return $code;
        }

        return "<div style=\"display: contents\">\n" . rtrim($code) . "\n</div>\n";
    }

    /**
     * What the app's own view or component puts at the top: nothing, when it only fills a slot of the layout. One when it
     * is not a file of the app or cannot be read.
     */
    private static function rootsOf(?string $viewsFolder, string $view, int $depth): int
    {
        $file = "{$viewsFolder}/" . str_replace('.', '/', $view);
        foreach ($viewsFolder !== null && $depth < 5 ? ["{$file}.blade.php", "{$file}/index.blade.php"] : [] as $candidate) {
            if (is_file($candidate)) {
                return self::roots((string) file_get_contents($candidate), $viewsFolder, $depth + 1) ?? 1;
            }
        }

        return 1;
    }

    /** How many elements the view can have at its top (of the branches of an @if, the one with most), or null when it cannot be told. */
    public static function roots(string $code, ?string $viewsFolder = null, int $depth = 0): ?int
    {
        // Same length, so nothing inside comments, echoes, PHP or scripts reads as a tag. A script counts for nothing in Livewire either.
        $blank = static fn (array $m): string => str_repeat(' ', strlen($m[0]));
        $code = (string) preg_replace_callback('/\{\{--.*?--\}\}|<!--.*?-->|@verbatim\b.*?@endverbatim\b|@php\b(?!\s*\().*?@endphp\b|<\?(?:php|=).*?\?>|\{!!.*?!!\}|\{\{.*?\}\}|<script\b.*?<\/script\s*>/si', $blank, $code);
        $code = (string) preg_replace_callback('/(<(style|textarea|svg)\b[^>]*>)(.*?)(?=<\/\2\s*>)/si', static fn (array $m): string => $m[1] . str_repeat(' ', strlen($m[3])), $code);
        if (preg_match('/@extends\b|<(?:html|body)\b/i', $code)) {
            return null;
        }
        // A tag with its attributes (quoted values and a directive's arguments may hold a ">"), or a directive.
        $found = preg_match_all('/<(\/?)([a-zA-Z][\w:.-]*)((?:"[^"]*"|\'[^\']*\'|(\((?:[^()]++|(?4))*+\))|[^"\'>(])*+)>|(?<![\w@])@(\w+)(\s*\((?:\s*[\'"]([\w.\/-]+)[\'"])?)?/', $code, $matches, PREG_SET_ORDER);
        if ($found === false) {
            return null;
        }
        $open = [];
        /** @var list<array{kind: string, before: int, most: int}> $blocks the directives open at the top */
        $blocks = [];
        $count = 0;
        foreach ($matches as $m) {
            if (($m[5] ?? '') !== '') {
                if ($open !== []) {
                    continue;
                }
                $name = strtolower($m[5]);
                if (in_array($name, ['livewire', 'include', 'includeif', 'includewhen', 'includeunless', 'includefirst', 'each'], true)) {
                    $count += $name === 'include' && ($m[7] ?? '') !== '' ? self::rootsOf($viewsFolder, $m[7], $depth) : 1;
                } elseif (in_array($name, ['if', 'unless', 'isset', 'auth', 'guest', 'can', 'cannot', 'canany', 'switch', 'env', 'production', 'error', 'role', 'hasrole'], true) || ($name === 'empty' && ($m[6] ?? '') !== '')) {
                    $blocks[] = ['kind' => 'choice', 'before' => $count, 'most' => 0];
                    $count = 0;
                } elseif (in_array($name, ['foreach', 'forelse', 'for', 'while'], true)) {
                    $blocks[] = ['kind' => 'loop', 'before' => $count, 'most' => 0];
                    $count = 0;
                } elseif (in_array($name, ['push', 'prepend', 'pushonce', 'prependonce'], true)) {
                    $blocks[] = ['kind' => 'elsewhere', 'before' => $count, 'most' => 0];
                    $count = 0;
                } elseif (preg_match('/^(?:else\w*|case|default|empty)$/', $name)) {
                    if ($blocks === []) {
                        return null;
                    }
                    $last = array_key_last($blocks);
                    $blocks[$last]['most'] = max($blocks[$last]['most'], $count);
                    $count = 0;
                } elseif (preg_match('/^end(?:if|unless|isset|empty|auth|guest|can|cannot|canany|switch|env|production|error|role|hasrole|foreach|forelse|for|while|push|prepend|pushonce|prependonce)$/', $name)) {
                    $block = array_pop($blocks);
                    if ($block === null) {
                        return null;
                    }
                    $most = max($block['most'], $count);
                    $count = $block['before'] + match ($block['kind']) {
                        'elsewhere' => 0,
                        'loop' => $most * 2,
                        default => $most,
                    };
                }
                continue;
            }
            $tag = strtolower($m[2]);
            $component = str_starts_with($tag, 'x-') || str_starts_with($tag, 'livewire:');
            if ($m[1] === '/') {
                $last = array_pop($open);
                // Blade closes a component whatever name its closing tag has.
                if ($last !== $tag && !($component && $last !== null && str_starts_with($last, 'x-'))) {
                    return null;
                }
                continue;
            }
            if ($open === [] && $tag !== 'x-slot' && !str_starts_with($tag, 'x-slot:')) {
                $count += str_starts_with($tag, 'x-') ? self::rootsOf($viewsFolder, 'components.' . substr($tag, 2), $depth) : 1;
            }
            if (!in_array($tag, self::VOID, true) && !str_ends_with(rtrim($m[3]), '/')) {
                $open[] = $tag;
            }
        }

        return $open === [] && $blocks === [] ? $count : null;
    }
}
