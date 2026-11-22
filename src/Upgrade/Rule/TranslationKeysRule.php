<?php

declare(strict_types=1);

namespace LaravelUpgrader\Upgrade\Rule;

use LaravelUpgrader\Upgrade\StepContext;

/**
 * Framework strings are their own translation keys: when Laravel rewords one ("Reset Password Notification" became
 * "Reset your password" in Laravel 13), an app's translation no longer matches and its users get English mail.
 * Renamed keys get the app's existing translation (data/translation-keys.json); new strings are listed to translate.
 * Only JSON translation files (lang/*.json, resources/lang/*.json) hold these keys.
 */
final class TranslationKeysRule implements CodeRule
{
    /** @param array<string, array{renamed: array<string, string>, added: array<string, string>}>|null $data by Laravel major */
    public function __construct(private ?array $data = null)
    {
        if ($this->data === null) {
            $json = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/data/translation-keys.json'), true);
            unset($json['_comment']);
            $this->data = $json;
        }
    }

    public function id(): string
    {
        return 'translation-keys';
    }

    public function title(): string
    {
        return 'Translations: framework strings reworded by the new Laravel major keep the app\'s translation';
    }

    public function appliesTo(StepContext $step): bool
    {
        foreach (array_keys($this->data ?? []) as $major) {
            if ($step->reachesLaravel((int) $major)) {
                return true;
            }
        }

        return false;
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $renamed = [];
        $added = [];
        foreach ($this->data ?? [] as $major => $changes) {
            if ($step->reachesLaravel((int) $major)) {
                $renamed += $changes['renamed'];
                $added += $changes['added'];
            }
        }

        $changed = [];
        $notes = [];
        foreach ([...(glob("{$projectPath}/lang/*.json") ?: []), ...(glob("{$projectPath}/resources/lang/*.json") ?: [])] as $file) {
            $relative = substr($file, strlen($projectPath) + 1);
            $code = (string) file_get_contents($file);
            $keys = json_decode($code, true);
            if (!is_array($keys)) {
                $notes[] = "{$relative}: not valid JSON; translations not checked.";
                continue;
            }
            $updated = $code;
            foreach ($renamed as $old => $new) {
                if (isset($keys[$old]) && !isset($keys[$new])) {
                    $updated = self::insertAfter($updated, $old, $new, (string) $keys[$old]) ?? $updated;
                }
            }
            if ($updated !== $code && is_array(json_decode($updated, true))) {
                file_put_contents($file, $updated);
                $changed[] = $relative;
            }
            $missing = array_keys(array_diff_key($added, $keys));
            if ($missing !== [] && count($keys) > 10) {
                $notes[] = "{$relative}: new framework strings to translate: " . implode(', ', array_map(static fn (string $k) => "\"{$k}\" ({$added[$k]})", $missing)) . '.';
            }
        }

        return new RuleOutcome($changed, $notes);
    }

    /** Adds "new": "translation" on the line after the old key, keeping the file's own formatting. */
    private static function insertAfter(string $json, string $oldKey, string $newKey, string $translation): ?string
    {
        $encodedOld = substr(json_encode($oldKey, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0);
        if (!preg_match('/^([ \t]*)' . preg_quote($encodedOld, '/') . '\s*:\s*(?:"(?:[^"\\\\]|\\\\.)*")(,?)[ \t]*$/m', $json, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        [$line, $offset] = $m[0];
        $indent = $m[1][0];
        $hadComma = $m[2][0] === ',';
        $entry = $indent . json_encode($newKey, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ': '
            . json_encode($translation, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $replacement = ($hadComma ? $line : $line . ',') . "\n" . $entry . ($hadComma ? ',' : '');

        return substr($json, 0, $offset) . $replacement . substr($json, $offset + strlen($line));
    }
}
