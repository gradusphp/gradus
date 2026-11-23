<?php

declare(strict_types=1);

namespace LaravelUpgrader\Setup;

/**
 * The copy's .env, written from the project's: the same app (APP_KEY, so encrypted data still reads; the database
 * driver and server), with everything that reaches the outside world switched off. Mail goes to the log, queues run
 * in the process, keys and tokens of external services are blank, Redis uses its own databases and prefix. No value
 * is ever printed.
 */
final class CopyEnvironment
{
    /** Values that would let the copy act on real services: blanked. */
    private const SERVICE_SECRET = '/(SECRET|TOKEN|API_KEY|_KEY$|_KEY_ID$|PASSWORD|PASSPHRASE|DSN$|WEBHOOK)/i';
    /** What the copy needs to keep: its own key and the database it connects to. */
    private const KEEP = ['APP_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD'];

    /**
     * @param array<string, string> $overrides set as given (DB_DATABASE for the copy's database, APP_URL…)
     * @return list<string> the variables blanked, by name, for the report
     */
    public static function write(string $sourceEnv, string $targetEnv, array $overrides): array
    {
        $lines = is_file($sourceEnv) ? (preg_split('/\R/', (string) file_get_contents($sourceEnv)) ?: []) : [];
        $blanked = [];
        $seen = [];
        $out = [];
        foreach ($lines as $line) {
            if (!preg_match('/^\s*(export\s+)?([A-Z0-9_]+)\s*=(.*)$/', $line, $m)) {
                $out[] = $line;
                continue;
            }
            $name = $m[2];
            $seen[$name] = true;
            if (array_key_exists($name, $overrides)) {
                $out[] = "{$name}=" . self::quote($overrides[$name]);
                continue;
            }
            if (!in_array($name, self::KEEP, true) && preg_match(self::SERVICE_SECRET, $name) && trim($m[3], " \"'") !== '') {
                $out[] = "{$name}=";
                $blanked[] = $name;
                continue;
            }
            $out[] = $line;
        }
        foreach ($overrides as $name => $value) {
            if (!isset($seen[$name])) {
                $out[] = "{$name}=" . self::quote($value);
            }
        }
        file_put_contents($targetEnv, "# Written by laravel-upgrader init for a working copy: mail, queues and external services are off.\n" . rtrim(implode("\n", $out)) . "\n");
        @chmod($targetEnv, 0600);

        return $blanked;
    }

    /**
     * What the copy changes, whatever the project had: no mail out, queues in the process, its own Redis space.
     *
     * @return array<string, string>
     */
    public static function safeOverrides(string $appUrl, string $prefix): array
    {
        return [
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'true',
            'APP_URL' => $appUrl,
            'MAIL_MAILER' => 'log',
            'MAIL_DRIVER' => 'log',
            'MAIL_HOST' => 'sandbox.invalid',
            'QUEUE_CONNECTION' => 'sync',
            'QUEUE_DRIVER' => 'sync',
            'BROADCAST_DRIVER' => 'log',
            'BROADCAST_CONNECTION' => 'log',
            'SESSION_DOMAIN' => '',
            'REDIS_PREFIX' => "{$prefix}_",
            'CACHE_PREFIX' => "{$prefix}_",
            'REDIS_DB' => '14',
            'REDIS_CACHE_DB' => '15',
        ];
    }

    /** @return array<string, string> the variables of a .env, for the tool's own use (never printed) */
    public static function read(string $file): array
    {
        $vars = [];
        foreach (preg_split('/\R/', (string) @file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
                $value = trim($m[2]);
                if (preg_match('/^"(.*)"$/s', $value, $q) || preg_match("/^'(.*)'$/s", $value, $q)) {
                    $value = $q[1];
                } else {
                    $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
                }
                $vars[$m[1]] = $value;
            }
        }

        return $vars;
    }

    private static function quote(string $value): string
    {
        return $value === '' || preg_match('/^[A-Za-z0-9_.:\/@+-]+$/', $value) ? $value : '"' . addcslashes($value, '"\\') . '"';
    }
}
