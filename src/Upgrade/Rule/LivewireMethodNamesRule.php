<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * In Livewire 3 wire:click="upload" is the browser's own $wire.upload(), not the component's upload() method: the button
 * does nothing, without any error on the server. The method gets another name (upload → runUpload), in its class and in
 * its views. The same for a name that is now a method of Livewire's own component class (getId($favorite)): PHP does not
 * load the component, and the pages that show it fail. Where something else may call it by name, it is left: the migration's check (data/migrations.json) reports it.
 */
final class LivewireMethodNamesRule implements CodeRule
{
    private const TAKEN = ['on', 'el', 'js', 'get', 'set', 'call', 'hook', 'commit', 'watch', 'entangle', 'dispatch', 'dispatchTo', 'dispatchSelf', 'upload', 'uploadMultiple', 'removeUpload', 'cancelUpload'];
    /** Methods Livewire 3 added to its component class, and calls itself. */
    private const ITS_OWN = ['id', 'getId', 'setId', 'setName', 'js', 'pull', 'stream', 'tap', 'getAttributes', 'getFormObjects', 'skipMount', 'skipHydrate'];

    public function id(): string
    {
        return 'livewire3-method-names';
    }

    public function title(): string
    {
        return 'Livewire 3: component methods named like its own browser functions (upload, call, set…) or like a method of its component class (getId…) get another name';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $components = $users = $parents = [];
        foreach (PhpFiles::in($projectPath, ['app']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (str_ends_with($relative, '.blade.php') || !preg_match('/\bextends\b/', $code)) {
                continue;
            }
            foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $class) {
                if (!$class instanceof Stmt\Class_ || $class->extends === null) {
                    continue;
                }
                $parents[strtolower(ClassIndex::resolved($class->extends))] = true;
                if (LivewireEventsRule::isComponent($class, $index)) {
                    $views = LivewireRootRule::viewsOf($class, $relative);
                    $components[] = [$relative, $class, $views];
                    foreach ($views as $view) {
                        $users[$view][$relative] = true;
                    }
                }
            }
        }
        $tests = '';
        foreach (PhpFiles::in($projectPath, ['tests']) as $absolute) {
            $tests .= file_get_contents($absolute);
        }

        $changed = [];
        foreach ($components as [$relative, $class, $views]) {
            if (isset($parents[strtolower((string) $class->namespacedName)])) {
                continue; // a class below may call it, or have its own
            }
            foreach (array_unique([...self::ITS_OWN, ...self::TAKEN]) as $name) {
                $its = in_array($name, self::ITS_OWN, true);
                $new = ($its ? 'own' : 'run') . ucfirst($name);
                if ($class->getMethod($name) === null || $class->getMethod($new) !== null || preg_match('/call\(\s*[\'"]' . $name . '[\'"]/', $tests) || self::namedInAString($class, $name)) {
                    continue;
                }
                $files = [];
                foreach ($views as $view) {
                    $file = 'resources/views/' . str_replace('.', '/', $view) . '.blade.php';
                    if (is_file("{$projectPath}/{$file}") && ($blade = (string) file_get_contents("{$projectPath}/{$file}")) !== ($renamed = self::inView($blade, $name, $new))) {
                        if (count($users[$view]) > 1) {
                            continue 2;
                        }
                        $files[$file] = $renamed;
                    }
                }
                if ($files === [] && !$its) {
                    continue; // never called from the browser
                }
                $code = (string) file_get_contents("{$projectPath}/{$relative}");
                $files[$relative] = self::inClass($code, (string) $class->namespacedName, $name, $new);
                foreach ($files as $file => $content) {
                    file_put_contents("{$projectPath}/{$file}", $content);
                    $changed[] = $file;
                }
            }
        }
        $changed = array_values(array_unique($changed));
        sort($changed);

        return new RuleOutcome($changed);
    }

    /** The actions (wire:click="upload", wire:submit.prevent="upload(1)") and what waits for them (wire:target). */
    public static function inView(string $blade, string $name, string $new): string
    {
        $blade = (string) preg_replace('/(\$this->)' . $name . '(?=\s*\()/', '${1}' . $new, $before = $blade);
        $renamed = (string) preg_replace('/(\bwire:(?!model|target|key|loading|ignore|id\b)[\w.:-]+=["\']\s*)' . $name . '\b(?!\s*[-.])/', '${1}' . $new, $blade);
        if ($renamed === $before) {
            return $before;
        }

        return (string) preg_replace_callback('/\bwire:target=(["\'])([^"\']*)\1/', static fn (array $m) => 'wire:target=' . $m[1]
            . preg_replace('/(?<![\w.-])' . $name . '(?![\w.-])/', $new, $m[2]) . $m[1], $renamed);
    }

    /** Its name in a string: a listener, a callable. */
    private static function namedInAString(Stmt\Class_ $class, string $name): bool
    {
        foreach (SourceEdits::walk($class->stmts) as $node) {
            if ($node instanceof String_ && $node->value === $name) {
                return true;
            }
        }

        return false;
    }

    private static function inClass(string $code, string $name, string $method, string $new): string
    {
        $edits = new SourceEdits();
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $class) {
            if (!$class instanceof Stmt\Class_ || (string) $class->namespacedName !== $name) {
                continue;
            }
            foreach (SourceEdits::walk($class->stmts) as $node) {
                $its = $node instanceof Stmt\ClassMethod
                    || ($node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->var->name === 'this');
                if ($its && $node->name instanceof Node\Identifier && strcasecmp($node->name->toString(), $method) === 0) {
                    $edits->replace($node->name->getStartFilePos(), $node->name->getEndFilePos() + 1, $new);
                }
            }
        }

        return $edits->applyTo($code);
    }
}
