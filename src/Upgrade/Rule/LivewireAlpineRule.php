<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * Livewire 3 brings its own Alpine and starts it. An app that also starts one ends up with two on the same page: every
 * x-for shows its rows twice, and when the app's one is older Livewire's updates stop in the browser
 * ("window.Alpine.cloneNode is not a function"), while the server answers 200. The app's Alpine is now started only on the
 * pages without Livewire, where it works as before; on the others its code (data, plugins) uses Livewire's.
 *
 * Script tags: removed where the same file has @livewireScripts, otherwise loaded once the page is read and Livewire is
 * not in it (Livewire adds itself to a page with components even without the directive). Scripts of the app
 * (resources/js): the same choice in the code; they work once the assets are built again.
 */
final class LivewireAlpineRule implements CodeRule
{
    private const TAG = '/[ \t]*<script\b((?:\{\{.*?\}\}|"[^"]*"|\'[^\']*\'|[^>"\'{])*)>\s*<\/script\s*>/s';
    /** Alpine itself, not one of its plugins (@alpinejs/focus). */
    private const ALPINE = '~(?<!@)alpinejs(?:@[\w.^\~-]+)?(?:/(?:dist/)?[\w.-]*)*(?:\.js)?(?=["\'\s?)]|$)|gh/alpinejs/alpine@|/alpine(?:-ie11)?(?:\.min)?\.js~i';

    public function id(): string
    {
        return 'livewire3-one-alpine';
    }

    public function title(): string
    {
        return 'Livewire 3: the app\'s own Alpine starts only on the pages without Livewire, which brings one';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('livewire/livewire', 3);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = $notes = $scripts = [];
        foreach (BladeFiles::in($projectPath) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (($new = self::inView($code)) !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }
        $folder = "{$projectPath}/resources/js";
        foreach (is_dir($folder) ? \Gradus\Project\AppFolders::files($folder) : [] as $file) {
            if (!in_array($file->getExtension(), ['js', 'ts', 'mjs'], true) || str_ends_with($file->getFilename(), '.min.js')) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (!str_contains($code, 'alpinejs')) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($projectPath) + 1);
            $new = self::inScript($code);
            if ($new !== $code) {
                file_put_contents($file->getPathname(), $new);
                $changed[] = $scripts[] = $relative;
            } elseif (!str_contains($code, 'window.Livewire') && preg_match('/^(?!\s*(?:\/\/|\*)).*[\'"]alpinejs[\'"]/m', $code)) {
                $notes[] = "{$relative}: it loads Alpine in a way Gradus does not know, and Livewire 3 brings its own. Two on a page break menus and Livewire's updates: start the app's one only where window.Livewire is missing.";
            }
        }
        if ($scripts !== []) {
            $notes[] = 'Build the assets again (npm install, npm run build) before you try the app or deploy it: until then ' . implode(', ', $scripts)
                . ' still start(s) a second Alpine beside Livewire 3\'s, and menus and Livewire updates can stop working in the browser.';
        }
        sort($changed);

        return new RuleOutcome($changed, $notes);
    }

    public static function inView(string $blade): string
    {
        $comments = [];
        $hidden = (string) preg_replace_callback('/\{\{--.*?--\}\}|<!--.*?-->/s', static function (array $m) use (&$comments): string {
            $comments[] = $m[0];

            return "\x01" . (count($comments) - 1) . "\x01";
        }, $blade);
        $here = preg_match('/@livewireScripts\b|<livewire:scripts\b/', $hidden) === 1;
        $new = (string) preg_replace_callback(self::TAG, static function (array $m) use ($here): string {
            if (!preg_match('/\bsrc\s*=\s*("[^"]*"|\'[^\']*\')/', $m[1], $src) || !preg_match(self::ALPINE, trim($src[1], '"\''))) {
                return $m[0];
            }
            if ($here) {
                return "\x02";
            }
            $set = '';
            foreach (['integrity' => 'integrity', 'crossorigin' => 'crossOrigin'] as $attribute => $property) {
                if (preg_match('/\b' . $attribute . '\s*=\s*("[^"]*"|\'[^\']*\')/', $m[1], $value)) {
                    $set .= " s.{$property} = {$value[1]};";
                }
            }
            $nonce = preg_match('/\snonce\s*=\s*("[^"]*"|\'[^\']*\')/', $m[1], $value) ? " nonce={$value[1]}" : '';
            $indent = substr($m[0], 0, strspn($m[0], " \t"));

            return "{$indent}{{-- Livewire 3 brings its own Alpine: this one is for the pages without Livewire. --}}\n{$indent}<script{$nonce}>document.addEventListener('DOMContentLoaded', function () { if (!window.Livewire) { var s = document.createElement('script');{$set} s.src = {$src[1]}; document.head.appendChild(s); } });</script>";
        }, $hidden);
        $new = (string) preg_replace('/^[ \t]*\x02[ \t]*(?:\r?\n|$)|\x02/m', '', $new);

        return (string) preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $comments[(int) $m[1]], $new);
    }

    public static function inScript(string $code): string
    {
        if (str_contains($code, 'window.Livewire ')) {
            return $code; // done, or the app chooses already
        }
        $when = static fn (string $start): string => "document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', () => window.Livewire || {$start}) : window.Livewire || {$start};";
        // Alpine 2 starts by itself when it is loaded.
        $new = (string) preg_replace_callback('/^([ \t]*)(import\s+|require\(\s*)([\'"]alpinejs[\'"])\s*\)?[ \t]*;?[ \t]*$/m',
            static fn (array $m): string => "{$m[1]}// Livewire 3 brings its own Alpine: this one is for the pages without Livewire.\n{$m[1]}" . $when((str_starts_with($m[2], 'import') ? 'import(' : 'require(') . $m[3] . ')'), $code);
        if (preg_match('/^[ \t]*import\s+(\w+)\s+from\s+([\'"]alpinejs[\'"])[ \t]*;?/m', $new, $m) && preg_match('/(?<![\w.])(?:window\.)?' . $m[1] . '\.start\(\s*\)/', $new)) {
            $new = str_replace($m[0], "import Own{$m[1]} from {$m[2]};\n\n// Livewire 3 brings its own Alpine: the app's one is for the pages without Livewire.\nconst {$m[1]} = window.Livewire ? window.Alpine : Own{$m[1]};", $new);
            $new = (string) preg_replace_callback('/^([ \t]*)(?:window\.)?' . $m[1] . '\.start\(\s*\)[ \t]*;?/m', static fn (array $s): string => $s[1] . $when("{$m[1]}.start()"), $new);
        }

        return $new;
    }
}
