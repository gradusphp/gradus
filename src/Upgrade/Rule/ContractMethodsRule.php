<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Laravel adds methods to its contracts in new majors (data/contract-methods.json, from the upgrade guides): Laravel 11
 * added rehashPasswordIfRequired() to UserProvider, Laravel 13 touch() to the cache Store… An app class implementing
 * such a contract itself no longer loads: "Class … contains 1 abstract method and must therefore be declared abstract
 * or implement the remaining methods". The whole app stops (seen on BookStack's ExternalBaseUserProvider).
 *
 * The method is added to the class that names the contract, with the signature of the installed vendor/ interface.
 * Its body keeps the app's behavior: empty where doing nothing is what happened before (no provider rehashed
 * passwords before Laravel 11), a BadMethodCallException where nothing could call the method before either. Classes
 * that already have it (declared, from a trait, or inherited from a framework class) are left alone.
 */
final class ContractMethodsRule implements CodeRule
{
    /** @var array<int, list<array{contract: string, method: string, body: string, why?: string}>> */
    private array $byMajor;

    public function __construct(?string $dataFile = null)
    {
        $data = json_decode((string) file_get_contents($dataFile ?? dirname(__DIR__, 3) . '/data/contract-methods.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->byMajor = [];
        foreach ($data as $major => $methods) {
            if (!str_starts_with((string) $major, '_')) {
                $this->byMajor[(int) $major] = $methods;
            }
        }
    }

    public function id(): string
    {
        return 'contract-methods';
    }

    public function title(): string
    {
        return 'Contracts: methods Laravel added to its interfaces, added to the app\'s own implementations (same behavior)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $this->methodsFor($step) !== [];
    }

    /** @return list<array{contract: string, method: string, body: string, why?: string, major: int}> */
    private function methodsFor(StepContext $step): array
    {
        $methods = [];
        foreach ($this->byMajor as $major => $list) {
            if ($step->reachesLaravel($major)) {
                foreach ($list as $m) {
                    $methods[] = [...$m, 'major' => $major];
                }
            }
        }

        return $methods;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $wanted = $this->methodsFor($step);
        $index = new ClassIndex($projectPath);
        $changed = [];
        $notes = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!str_contains($code, 'implements') || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $class) {
                if (!$class instanceof Stmt\Class_ || $class->implements === []) {
                    continue;
                }
                $added = [];
                foreach ($wanted as $m) {
                    if (!$this->namesContract($index, $class, $m['contract']) || isset($added[strtolower($m['method'])]) || $index->classHasMethod($class, $m['method'])) {
                        continue;
                    }
                    $signature = $index->signature($m['contract'], $m['method']);
                    if ($signature === null) {
                        $notes[] = "{$relative}: implements {$m['contract']}, which Laravel {$m['major']} gave a method {$m['method']}(); its declaration was not found in vendor/, so add it by hand.";
                        continue;
                    }
                    $added[strtolower($m['method'])] = true;
                    $edits->insert($class->getEndFilePos(), self::method(self::indentOf($code, $class), $signature, $m, $class));
                }
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }
        if ($changed !== [] && array_filter($wanted, static fn (array $m) => $m['method'] === 'rehashPasswordIfRequired') !== []) {
            $notes[] = 'Laravel 11 rehashes passwords on login (config hashing.rehash_on_login). Your own user providers got an empty rehashPasswordIfRequired(), so they keep never rehashing, as before. If one stores passwords itself, it can rehash them there.';
        }

        return new RuleOutcome($changed, $notes);
    }

    /** The class lists the contract in its implements, or an interface that extends it. */
    private function namesContract(ClassIndex $index, Stmt\Class_ $class, string $contract): bool
    {
        foreach ($class->implements as $name) {
            if ($index->interfaceIs(ClassIndex::resolved($name), $contract)) {
                return true;
            }
        }

        return false;
    }

    /** @param array{contract: string, method: string, body: string, why?: string, major: int} $m */
    private static function method(string $i, string $signature, array $m, Stmt\Class_ $class): string
    {
        $short = substr(strrchr('\\' . $m['contract'], '\\') ?: $m['contract'], 1);
        $why = isset($m['why']) ? ": {$m['why']}" : '';
        $doc = match ($m['body']) {
            'empty' => "Laravel {$m['major']} added this method to {$short}{$why}. It does nothing here, as before.",
            'auth-password-name' => "Laravel {$m['major']} added this method to {$short}{$why}.",
            default => "Laravel {$m['major']} added this method to {$short}. This class never implemented it, so nothing could call it before: it says so if something does now.",
        };
        $body = match ($m['body']) {
            'empty' => '',
            'auth-password-name' => "{$i}    return " . var_export(self::passwordColumn($class), true) . ";\n",
            default => "{$i}    throw new \\BadMethodCallException(static::class . '::{$m['method']}() is not implemented (Laravel {$m['major']} added it to {$short}).');\n",
        };

        return "\n{$i}/**\n{$i} * " . wordwrap($doc, 110, "\n{$i} * ") . "\n{$i} */\n{$i}{$signature}\n{$i}{\n{$body}{$i}}\n";
    }

    /** The column getAuthPassword() returns ($this->x or $this->attributes['x']), else Laravel's default. */
    private static function passwordColumn(Stmt\Class_ $class): string
    {
        $method = $class->getMethod('getAuthPassword');
        foreach ($method?->stmts ?? [] as $stmt) {
            if (!$stmt instanceof Stmt\Return_) {
                continue;
            }
            $expr = $stmt->expr;
            if ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && $expr->var->name === 'this' && $expr->name instanceof \PhpParser\Node\Identifier) {
                return $expr->name->toString();
            }
            if ($expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\PropertyFetch && $expr->dim instanceof \PhpParser\Node\Scalar\String_) {
                return $expr->dim->value;
            }
        }

        return 'password';
    }

    /** The indentation of the class's members: that of its first statement, else four spaces more than the class. */
    private static function indentOf(string $code, Stmt\Class_ $class): string
    {
        $at = $class->stmts !== [] ? $class->stmts[0]->getStartFilePos() : $class->getStartFilePos();
        $lineStart = strrpos(substr($code, 0, $at), "\n");
        $from = $lineStart === false ? 0 : $lineStart + 1;
        $indent = preg_match('/^[ \t]*/', substr($code, $from, $at - $from), $m) ? $m[0] : '';

        return $class->stmts !== [] ? $indent : $indent . '    ';
    }
}
