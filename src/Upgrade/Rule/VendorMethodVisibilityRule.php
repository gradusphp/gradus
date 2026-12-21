<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Modifiers;
use PhpParser\Node\Stmt;

/**
 * A library that opens one of its methods (Livewire 3 made getRules() public) leaves the app's own version of it, still
 * protected, unable to load: "Access level to App\…::getRules() must be public". The override gets the visibility the
 * library now declares, read from vendor/. PHP demands it, and nothing that could call the method before stops doing so.
 */
final class VendorMethodVisibilityRule implements CodeRule
{
    /** @param list<string>|null $folders where to look, relative to the app: the local forks, for one run over them */
    public function __construct(private readonly ?array $folders = null)
    {
    }

    public function id(): string
    {
        return 'vendor-method-visibility';
    }

    public function title(): string
    {
        return 'Visibility: methods overriding a library method are as open as it now declares';
    }

    public function appliesTo(StepContext $step): bool
    {
        return true;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $index = new ClassIndex($projectPath);
        $changed = [];
        foreach (PhpFiles::in($projectPath, $this->folders ?? ['app', 'src', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/\b(?:extends|implements)\b/', $code) || !preg_match('/\b(?:protected|private)\s+(?:static\s+|final\s+)*function\b/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_) {
                    continue;
                }
                foreach ($class->getMethods() as $method) {
                    if ($method->isPublic()) {
                        continue;
                    }
                    $library = $index->libraryMethod($class, $method->name->toString())['method'] ?? null;
                    $needed = $library === null ? null : ($library->isPublic() ? 'public' : ($library->isProtected() && $method->isPrivate() ? 'protected' : null));
                    $start = $method->getStartFilePos();
                    $head = substr($code, $start, $method->name->getStartFilePos() - $start);
                    if ($needed !== null && ($method->flags & Modifiers::VISIBILITY_MASK) !== 0 && preg_match('/\b(?:protected|private)\b(?=\s+(?:(?:static|final|abstract)\s+)*function\b)/', $head, $m, PREG_OFFSET_CAPTURE)) {
                        $edits->replace($start + $m[0][1], $start + $m[0][1] + strlen($m[0][0]), $needed);
                    }
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }
}
