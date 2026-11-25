<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;

/**
 * Laravel 9 renamed the `password` validation rule (the input matches the signed-in user's password) to
 * `current_password`: the old name is no longer a rule, so the form fails. Only rule lists are changed: a pipe string
 * ('required|password') or an array of rules (['required', 'password:api']) next to at least one other validation
 * rule, as the value of a field. A field named password, or ['type' => 'password'], is not a rule and stays.
 */
final class CurrentPasswordValidationRule implements CodeRule
{
    /** Rules that, next to 'password', show the string is a list of validation rules. */
    private const COMPANIONS = ['required', 'string', 'nullable', 'sometimes', 'bail', 'filled', 'present', 'confirmed', 'min', 'max', 'required_with', 'required_if', 'different', 'same'];

    public function id(): string
    {
        return 'laravel9-current-password-rule';
    }

    public function title(): string
    {
        return 'Laravel 9: the `password` validation rule is `current_password`';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(9);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['app', 'routes', 'src']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (!preg_match('/[\'"|]password[\'":|]/', $code) || ($stmts = SourceEdits::parse($code)) === null) {
                continue;
            }
            $edits = new SourceEdits();
            foreach (SourceEdits::walk($stmts) as $node) {
                if (!$node instanceof String_ || !preg_match('/(^|\|)password(:[\w-]+)?($|\|)/', $node->value)) {
                    continue;
                }
                $item = $node->getAttribute('parent');
                if (!$item instanceof Expr\ArrayItem || $item->value !== $node) {
                    continue;
                }
                if (str_contains($node->value, '|')) {
                    // A pipe string, the value of a field: 'old_password' => 'required|password'.
                    $tokens = explode('|', $node->value);
                    if (!$item->key instanceof String_ || !self::hasCompanion($tokens)) {
                        continue;
                    }
                } else {
                    // An array of rules, the value of a field: 'old_password' => ['required', 'password'].
                    $list = $item->getAttribute('parent');
                    $field = $list?->getAttribute('parent');
                    if ($item->key !== null || !$list instanceof Expr\Array_ || !$field instanceof Expr\ArrayItem || !$field->key instanceof String_) {
                        continue;
                    }
                    $tokens = array_map(static fn ($i) => $i?->value instanceof String_ ? $i->value->value : '', $list->items);
                    if (!self::hasCompanion($tokens)) {
                        continue;
                    }
                }
                $new = (string) preg_replace('/(^|\|)password(?=:|$|\|)/', '$1current_password', $node->value);
                $raw = SourceEdits::text($code, $node);
                if (!in_array($raw[0], ["'", '"'], true)) {
                    continue;
                }
                $edits->replace($node->getStartFilePos(), $node->getEndFilePos() + 1, $raw[0] . $new . $raw[0]);
            }
            if (!$edits->isEmpty()) {
                file_put_contents($absolute, $edits->applyTo($code));
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed);
    }

    /** @param list<string> $tokens */
    private static function hasCompanion(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (in_array(strtolower(explode(':', $token)[0]), self::COMPANIONS, true)) {
                return true;
            }
        }

        return false;
    }
}
