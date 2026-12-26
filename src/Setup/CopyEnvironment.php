<?php

declare(strict_types=1);

namespace Gradus\Setup;

use Gradus\Doctor\Doctor;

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
    /** Settings named after a secret (PASSWORD_CONFIRM_TIMEOUT=10800): kept when the value is a plain number. */
    private const SETTING = '/(TIMEOUT|TTL|LIFETIME|LENGTH|EXPIR(E|ES|Y|ATION)|YEARS|DAYS|HOURS|MINUTES|SECONDS|ATTEMPTS|PER_MIN(UTE)?)$/i';
    /** What the copy needs to keep: its own key and the database it connects to. */
    private const KEEP = ['APP_KEY', 'DB_PASSWORD', 'REDIS_PASSWORD'];
    /** The password of a separate database for the tests (DB_TEST_PASSWORD): blank, every test that needs it fails. Kept when that database is on this machine. */
    private const TEST_DATABASE = '/^(DB_TEST(ING)?_PASSWORD|TEST(ING)?_DB_PASSWORD|DB_PASSWORD_TEST(ING)?)$/';
    /** What the app signs its own tokens with: no service behind it, and empty the whole API fails. The copy gets a new one. */
    private const OWN_SIGNING = '/^JWT_(?:\w+_)?SECRET$/';

    /**
     * @param array<string, string> $overrides set as given (DB_DATABASE for the copy's database, APP_URL…)
     * @return list<string> the variables blanked, by name, for the report
     */
    public static function write(string $sourceEnv, string $targetEnv, array $overrides): array
    {
        $lines = is_file($sourceEnv) ? (preg_split('/(?>\r\n|\n|\r)/', (string) file_get_contents($sourceEnv)) ?: []) : [];
        $vars = self::read($sourceEnv);
        $blanked = [];
        $seen = [];
        $out = [];
        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $line = $lines[$i];
            if (!preg_match('/^\s*(export\s+)?([A-Z0-9_]+)\s*=(.*)$/', $line, $m)) {
                $out[] = $line;
                continue;
            }
            $name = $m[2];
            $seen[$name] = true;
            // A quoted value over several lines (a private key) is one value: blanked or kept whole.
            $end = self::lastLineOfValue($lines, $i, $m[3]);
            $line = implode("\n", array_slice($lines, $i, $end - $i + 1));
            $i = $end;
            if (array_key_exists($name, $overrides)) {
                $out[] = "{$name}=" . self::quote($overrides[$name]);
                continue;
            }
            // Named after the app's own (${DB_DATABASE}_test): the copy's has another name, and nobody made a database for that.
            if (preg_match(self::TEST_DATABASE, str_replace('DATABASE', 'PASSWORD', $name)) && str_contains($m[3], '${')) {
                $out[] = "{$name}=" . self::quote(self::expand($vars[$name] ?? '', $vars));
                continue;
            }
            if (preg_match(self::OWN_SIGNING, $name) && trim($m[3], " \"'") !== '') {
                $out[] = "{$name}=" . bin2hex(random_bytes(32));
                continue;
            }
            if (!in_array($name, self::KEEP, true) && preg_match(self::SERVICE_SECRET, $name) && ($line !== $m[0] || trim($m[3], " \"'") !== '') && !self::isSetting($name, $m[3]) && !self::isLocalTestDatabase($name, $vars)) {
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
        file_put_contents($targetEnv, "# Written by Gradus init for a working copy: mail, queues and external services are off.\n" . rtrim(implode("\n", $out)) . "\n");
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

    /** @return array<string, string> the variables of a .env, for Gradus's own use (never printed) */
    public static function read(string $file): array
    {
        $vars = [];
        foreach (preg_split('/(?>\r\n|\n|\r)/', (string) @file_get_contents($file)) ?: [] as $line) {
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

    /**
     * The database the tests keep using with the password left in the copy: the one of the project's tests.
     *
     * @param array<string, string> $vars the copy's .env
     * @return array<string, string> variable => database name ('' when .env does not say)
     */
    public static function testDatabases(array $vars): array
    {
        $kept = array_filter($vars, static fn (string $value, string $name) => $value !== '' && preg_match(self::TEST_DATABASE, $name) === 1, ARRAY_FILTER_USE_BOTH);

        return array_combine(array_keys($kept), array_map(static fn (string $name) => $vars[str_replace('PASSWORD', 'DATABASE', $name)] ?? '', array_keys($kept)));
    }

    /** @param array<string, string> $vars the project's .env */
    private static function isLocalTestDatabase(string $name, array $vars): bool
    {
        if (!preg_match(self::TEST_DATABASE, $name)) {
            return false;
        }
        // Every host or URL .env gives for a tests' database; without one, the app's. Any on another server: blanked.
        // Not Firebase's or MongoDB's, which have a DATABASE_URL or a DB_HOST in their names too.
        $servers = array_filter($vars, static fn (string $value, string $key) => trim($value) !== '' && preg_match('/^(DB|DATABASE|TEST(ING)?)_(\w+_)?(HOST|URL)(_\w+)?$/', $key) === 1, ARRAY_FILTER_USE_BOTH);
        $tests = array_filter($servers, static fn (string $key) => preg_match('/TEST.*(DB|DATABASE)|(DB|DATABASE).*TEST/', $key) === 1, ARRAY_FILTER_USE_KEY);
        $servers = array_filter($servers, static fn (string $key) => !str_contains($key, 'TEST'), ARRAY_FILTER_USE_KEY);
        foreach ($tests !== [] ? $tests : $servers as $value) {
            $value = self::expand($value, $vars);
            $host = str_contains($value, '://') ? (string) parse_url($value, PHP_URL_HOST) : $value;
            if (!preg_match(Doctor::LOCAL_HOSTS, $host)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, string> $vars */
    private static function expand(string $value, array $vars): string
    {
        return (string) preg_replace_callback('/\$\{(\w+)\}/', static fn (array $m) => $vars[$m[1]] ?? '', $value);
    }

    /** A plain number under a name that only looks like a secret's (API_TOKEN_EXPIRATION_YEARS=15). */
    public static function isSetting(string $name, string $value): bool
    {
        return preg_match(self::SETTING, $name) === 1 && preg_match('/^\s*(["\']?)\d{1,9}\1\s*(#.*)?$/', $value) === 1;
    }

    /**
     * The line where the value that starts at $start ends: the same one, unless a quote opened there closes later.
     *
     * @param list<string> $lines
     */
    private static function lastLineOfValue(array $lines, int $start, string $value): int
    {
        $value = ltrim($value);
        $quote = $value[0] ?? '';
        if ($quote !== '"' && $quote !== "'") {
            return $start;
        }
        $closes = '/(?<!\\\\)' . $quote . '/';
        if (preg_match($closes, substr($value, 1))) {
            return $start;
        }
        for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
            if (preg_match($closes, $lines[$i])) {
                return $i;
            }
        }

        // Never closed: a typo, not a value that swallows the rest of the file.
        return $start;
    }

    private static function quote(string $value): string
    {
        return $value === '' || preg_match('/^[A-Za-z0-9_.:\/@+-]+$/', $value) ? $value : '"' . addcslashes($value, '"\\') . '"';
    }
}
