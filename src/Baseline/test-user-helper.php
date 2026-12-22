<?php

/*
 * gradus test user helper. Runs INSIDE the app (its PHP binary, config and database), so it works with
 * whatever driver, hasher and user model the app has, from Laravel 8 to 13. Plain PHP 7.3 syntax: it runs on the app's PHP.
 *
 *   php test-user-helper.php <app path> <input.json>
 *   input: {"action": "candidates"|"create"|"remove", "email", "username", "password", "template", "login"}
 *
 * Prints "@@LU@@" followed by a JSON result. Never prints the password.
 */

declare(strict_types=1);

$input = json_decode((string) file_get_contents($argv[2]), true);
chdir($argv[1]);
// The class loader the app itself starts with: usually vendor/autoload.php, but artisan may name its own (Juzaweb).
require preg_match('/^\s*require(?:_once)?\b[\s(]*__DIR__\s*\.\s*[\'"]\/([\w.\/-]*autoload\.php)[\'"]/m', (string) @file_get_contents('artisan'), $autoload) && is_file($autoload[1]) ? $autoload[1] : 'vendor/autoload.php';
if (!function_exists('str_contains')) { // PHP 7, in an app without Symfony's polyfill (Laravel 6)
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$out = static function (array $data) { // no `never`: Laravel 9 apps may run PHP 8.0
    echo "\n@@LU@@" . json_encode($data);
    exit(0);
};

if ($app->environment('production')) {
    $out(['error' => 'APP_ENV is production: test users are only created on working copies.']);
}

// Apps with several kinds of users (a shop's customers and admins) have a guard for each: the one the login page names
// ("admin/login"), then the default, then the others; the first whose table holds someone.
$login = strtolower((string) ($input['login'] ?? ''));
$default = (string) config('auth.defaults.guard');
$guards = array_filter((array) config('auth.guards'), static function ($g) { return ($g['driver'] ?? null) !== 'token'; });
uksort($guards, static function ($a, $b) use ($login, $default) {
    $rank = static function (string $g) use ($login, $default): int {
        // "admin_web", "web-admin": what is left of the name without the kind of guard.
        $of = (string) preg_replace('/^(web|session|guard)[_-]|[_-](web|session|guard)$/', '', strtolower($g));

        return $login !== '' && preg_match('#(^|/)' . preg_quote(rtrim($of, 's'), '#') . 's?(/|$)#', $login) ? 0 : ($g === $default ? 1 : 2);
    };

    return $rank((string) $a) <=> $rank((string) $b);
});
$modelClass = null;
$firstClass = null;
foreach ($guards as $g) {
    $class = config('auth.providers.' . ($g['provider'] ?? '') . '.model');
    if (!is_string($class) || !is_subclass_of($class, 'Illuminate\Database\Eloquent\Model')) {
        continue;
    }
    $firstClass = $firstClass ?? $class;
    try {
        $m = new $class();
        if ($m->getConnection()->table($m->getTable())->exists()) {
            $modelClass = $class;
            break;
        }
    } catch (Throwable $ignored) {
        // a guard whose table was never created
    }
}
$modelClass = $modelClass ?? $firstClass;
if ($modelClass === null) {
    $out(['error' => 'The app has no Eloquent user model in config/auth.php: create the test user by hand.']);
}
$model = new $modelClass();
$table = $model->getTable();
$pk = $model->getKeyName();
$db = $model->getConnection();
$schema = $db->getSchemaBuilder();
$columns = $schema->getColumnListing($table);
$has = static function (string $c) use ($columns) { return in_array($c, $columns, true); };
if ($columns === []) { // Laravel's own User model, in an app that never made the table: it signs nobody in, or not with users
    $out(['no_table' => $table, 'candidates' => [], 'deleted' => []]);
}
/** A key like the app's own: the next number, or a new UUID or ULID where the others are. */
$newKey = static function ($max) {
    if (is_numeric($max)) {
        return (int) $max + 1;
    }
    $hex = bin2hex(random_bytes(16));
    if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', (string) $max)) {
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
    }
    if (preg_match('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/i', (string) $max)) {
        return ctype_lower((string) preg_replace('/[0-9]/', '', (string) $max)) ? '01' . substr($hex, 0, 24) : strtoupper('01' . substr($hex, 0, 24));
    }

    return uniqid('lu');
};
try {
    $morphTypes = array_values(array_unique([$modelClass, $model->getMorphClass()]));
} catch (Throwable $e) { // the app enforces a morph map, and its users are not in it
    $morphTypes = [$modelClass];
}
$passwordColumn = method_exists($model, 'getAuthPasswordName') ? $model->getAuthPasswordName() : 'password';
// Users who only sign in through another service (Discord, Google, SSO) have no password: Gradus's does without one too.
if (!$has($passwordColumn)) {
    $passwordColumn = null;
}

$allTables = static function () use ($schema, $db): array {
    $names = [];
    if (method_exists($schema, 'getTables')) {            // Laravel 11+
        $names = array_map(static function ($t) { return is_array($t) ? $t['name'] : $t->name; }, $schema->getTables());
    } elseif (method_exists($schema, 'getAllTables')) {    // Laravel 8-10 (MySQL, SQLite, Postgres)
        $names = array_map(static function ($t) { return (string) array_values((array) $t)[0]; }, $schema->getAllTables());
    }
    // The database lists prefixed names (ak_user_roles); the query builder adds the prefix itself.
    $prefix = $db->getTablePrefix();

    return array_map(static function (string $n) use ($prefix) {
        return $prefix !== '' && strpos($n, $prefix) === 0 ? substr($n, strlen($prefix)) : $n;
    }, $names);
};

/** Tables that point to a user: [table => [column, morph?]] */
$references = static function () use ($allTables, $schema, $table): array {
    $refs = [];
    foreach ($allTables() as $other) {
        if ($other === $table || $other === 'migrations') {
            continue;
        }
        $cols = $schema->getColumnListing($other);
        $morphKey = (string) config('permission.column_names.model_morph_key', 'model_id');
        $morphKey = in_array($morphKey, $cols, true) ? $morphKey : 'model_id';
        if (in_array($morphKey, $cols, true) && in_array('model_type', $cols, true)) {
            $refs[$other] = [$morphKey, true, $cols];
        } elseif (in_array('user_id', $cols, true)) {
            $refs[$other] = ['user_id', false, $cols];
        }
    }

    return $refs;
};

// The test user is found by its standard email, or its standard username when the table has no email column.
$identity = $has('email') ? ['email', (string) ($input['email'] ?? '')] : [array_values(array_filter(['username', 'user_name', 'login', 'nickname', 'name'], $has))[0] ?? null, (string) ($input['username'] ?? '')];
$remove = static function () use ($db, $table, $pk, $identity, $references, $morphTypes): array {
    if ($identity[0] === null || $identity[1] === '') {
        return [];
    }
    $email = $identity[1];
    $ids = $db->table($table)->where($identity[0], $identity[1])->pluck($pk)->all();
    $deleted = [];
    if ($ids === []) {
        return $deleted;
    }
    foreach ($references() as $other => [$column, $morph]) {
        $query = $db->table($other)->whereIn($column, $ids);
        if ($morph) {
            $query->whereIn('model_type', $morphTypes);
        }
        $count = $query->delete();
        if ($count > 0) {
            $deleted[$other] = $count;
        }
    }
    foreach (['password_resets', 'password_reset_tokens'] as $resets) {
        try {
            $db->table($resets)->where('email', $email)->delete();
        } catch (Throwable $ignored) {
        }
    }
    $deleted[$table] = $db->table($table)->whereIn($pk, $ids)->delete();

    return $deleted;
};

// $flags: also what may only look like "not active" (a status of 0 can be what every user has).
$isActive = static function (array $row, bool $flags = true): bool {
    foreach (['deleted_at', 'banned_at', 'blocked_at', 'disabled_at'] as $c) {
        if (array_key_exists($c, $row) && $row[$c] !== null) {
            return false;
        }
    }
    foreach (['banned', 'is_banned', 'blocked', 'is_blocked', 'suspended', 'is_suspended', 'disabled', 'user_deleted', 'is_deleted'] as $c) {
        if (array_key_exists($c, $row) && (string) $row[$c] !== '' && (string) $row[$c] !== '0') {
            return false;
        }
    }
    foreach (!$flags ? [] : ['is_active', 'active', 'enabled', 'is_enabled', 'email_active', 'status'] as $c) {
        if (array_key_exists($c, $row) && in_array((string) $row[$c], ['0', 'inactive', 'disabled', 'suspended'], true)) {
            return false;
        }
    }

    return true;
};

$action = $input['action'] ?? '';
$email = (string) ($input['email'] ?? '');

if ($action === 'borrow-look' || $action === 'borrow' || $action === 'give-back') {
    // Signing in as a user who exists, for apps where each person sees only their own records: the row keeps its id
    // and its data, and takes Gradus's email and password until it is given back. Never deleted.
    $as = (string) ($input['as'] ?? '');
    $names = array_values(array_filter(['email', 'username', 'user_name', 'login'], $has));
    $found = $db->table($table)->where($pk, $as)->first();
    if ($found === null || (string) ((array) $found)[$pk] !== $as) { // MySQL reads "12abc" as 12
        $found = null;
        foreach ($action === 'borrow-look' ? $names : [] as $c) {
            $found = $found ?? $db->table($table)->where($c, $as)->first();
        }
    }
    if ($found === null) {
        $out(['error' => "No user {$as} in {$table}."]);
    }
    $found = (array) $found;
    if ($action === 'give-back') {
        $db->table($table)->where($pk, $found[$pk])->update((array) $input['original']);
        $out(['id' => $found[$pk]]);
    }
    $values = $passwordColumn === null ? [] : [$passwordColumn => Illuminate\Support\Facades\Hash::make((string) ($input['password'] ?? ''))];
    if ($identity[0] !== null) {
        $values[$identity[0]] = $identity[1];
    }
    foreach ($found as $c => $value) {
        if ($value !== null && preg_match('/two_factor_(secret|recovery)|2fa_secret|google2fa|mfa_secret/i', (string) $c)) {
            $values[$c] = null;
        }
    }
    if ($action === 'borrow') {
        $db->table($table)->where($pk, $found[$pk])->update($values);
    }
    $usernameColumn = array_values(array_intersect(['username', 'user_name', 'login'], array_keys($found)))[0] ?? null;
    $out(['id' => $found[$pk], 'original' => array_intersect_key($found, $values), 'username' => $usernameColumn !== null && $usernameColumn !== $identity[0] ? $found[$usernameColumn] : null]);
}

if ($action === 'remove') {
    $out(['deleted' => $remove()]);
}

if ($action === 'candidates') {
    // Most privileged active users first: Spatie role permissions, then admin flags and levels.
    $all = $db->table($table)->get()->map(static function ($r) { return (array) $r; })->filter(static function ($r) use ($email) { return ($r['email'] ?? null) !== $email; });
    $rows = $all->filter(static function ($r) use ($isActive) { return $isActive($r); });
    if ($rows->isEmpty()) {
        $rows = $all->filter(static function ($r) use ($isActive) { return $isActive($r, false); }); // signing in tells
    }
    $score = [];
    foreach ($rows as $row) {
        $s = 0;
        foreach (['is_superadmin' => 100000, 'is_super_admin' => 100000, 'superadmin' => 100000, 'is_admin' => 10000, 'admin' => 10000] as $c => $w) {
            if (isset($row[$c]) && (string) $row[$c] === '1') {
                $s += $w;
            }
        }
        foreach (['role', 'user_role', 'role_name', 'user_type', 'usertype', 'type'] as $c) {
            if (is_string($row[$c] ?? null) && preg_match('/^(super[ _-]?)?admin(istrator)?$/i', $row[$c])) {
                $s += 10000;
                break;
            }
        }
        foreach (['auth_level', 'level', 'user_level', 'access_level'] as $c) {
            if (isset($row[$c]) && is_numeric($row[$c])) {
                $s += (int) $row[$c] * 100;
            }
        }
        $score[(string) $row[$pk]] = $s;
    }
    if ($schema->hasTable('model_has_roles') && $schema->hasTable('role_has_permissions')) {
        $perRole = $db->table('role_has_permissions')->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id')->all();
        $morphKey = (string) config('permission.column_names.model_morph_key', 'model_id'); // model_uuid, when users have UUIDs
        foreach ($db->table('model_has_roles')->whereIn('model_type', $morphTypes)->get() as $link) {
            $owner = (string) ($link->{$morphKey} ?? '');
            if (isset($score[$owner])) {
                $score[$owner] += 1000 + (int) ($perRole[$link->role_id ?? ''] ?? 0) * 10;
            }
        }
    }
    arsort($score);
    $out(['candidates' => array_slice(array_keys($score), 0, 8), 'table' => $table]);
}

if ($action !== 'create') {
    $out(['error' => "Unknown action {$action}"]);
}

// A stale test user from an interrupted run is removed first.
$remove();

$template = $db->table($table)->where($pk, $input['template'])->first();
if ($template === null) {
    $out(['error' => "Template user {$input['template']} not found in {$table}."]);
}
$template = (array) $template;
$row = $template;
unset($row[$pk]);
$changed = [];
$set = static function (string $column, $value) use (&$row, &$changed, $has): void {
    if ($has($column) || array_key_exists($column, $row)) {
        // A name kept as JSON ({"first": …, "last": …}) keeps its shape: plain text would not fit the column.
        $parts = is_string($value) && is_string($row[$column] ?? null) && preg_match('/^\s*[\[{]/', $row[$column]) ? json_decode($row[$column], true) : null;
        if (is_array($parts)) {
            array_walk_recursive($parts, static function (&$part) use ($value): void {
                $part = is_string($part) ? $value : $part;
            });
            $value = json_encode($parts);
        }
        $row[$column] = $value;
        $changed[$column] = true;
    }
};

$now = date('Y-m-d H:i:s');
foreach (array_keys($row) as $column) {
    $lc = strtolower($column);
    $value = $row[$column];
    if ($lc === 'email') {
        $set($column, $email);
    } elseif (in_array($lc, ['username', 'user_name', 'login', 'nickname', 'alias'], true)) {
        $set($column, $value === null ? null : (string) $input['username']);
    } elseif (in_array($lc, ['name', 'first_name', 'firstname', 'given_name'], true)) {
        $set($column, $value === null ? null : 'Laravel');
    } elseif (in_array($lc, ['last_name', 'lastname', 'surname', 'family_name'], true)) {
        $set($column, $value === null ? null : 'Upgrader');
    } elseif (in_array($lc, ['display_name', 'full_name', 'fullname'], true)) {
        $set($column, $value === null ? null : 'Gradus');
    } elseif (preg_match('/remember_token|api_token|two_factor|2fa|google2fa|activation|recovery|reset_token|confirmation_token|verification_token|social_(id|token)|provider_id/', $lc)) {
        $set($column, null);
    } elseif (str_contains($lc, 'mail') && is_string($value) && str_contains($value, '@')) {
        $set($column, null);
    } elseif (!preg_match('/(_active|_enabled|_verified|_confirmed|_id|_at|_count|_ext|_notification\w*)$/', $lc)
        && preg_match('/phone|mobile|tel$|telephone|cell|address|street|city|zip|postal|province|region|birth|avatar|photo|picture|^lat$|^lng$|^lon|latitude|longitude|actuallat|actuallng|fiscal|tax_?code|vat|iban|ssn|piva|codice/', $lc)
        && $value !== null && !is_int($value) && !is_float($value)) {
        $set($column, null);
    } elseif (in_array($lc, ['created_at', 'updated_at'], true)) {
        $set($column, $now);
    } elseif ($lc === 'email_verified_at') {
        $set($column, $now);
    } elseif (in_array($lc, ['deleted_at', 'last_login', 'last_login_at', 'last_seen_at'], true)) {
        $set($column, null);
    }
}
if (in_array($identity[0], ['nickname', 'name'], true)) { // no email and no username: known by its name
    $row[$identity[0]] = $identity[1];
}
if ($passwordColumn !== null) {
    $row[$passwordColumn] = Illuminate\Support\Facades\Hash::make((string) $input['password']);
}

// Insert, adapting to the table's constraints: NOT NULL columns get the template's value (or ''), a primary key
// without auto-increment gets the next free value, a unique column that still collides gets a suffix.
// The id the previous test user had, when it is free: pages that list users (or link to the test user) then
// look the same as when the baseline was recorded with that user.
if (isset($input['prefer_id']) && $input['prefer_id'] !== '' && !$db->table($table)->where($pk, $input['prefer_id'])->exists()) {
    $row[$pk] = is_numeric($input['prefer_id']) ? (int) $input['prefer_id'] : (string) $input['prefer_id'];
}
$id = null;
$before = $row;
$collisions = [];
$lastCollision = null;
$freed = [];
for ($attempt = 0; $attempt < 15; $attempt++) {
    try {
        if (array_key_exists($pk, $row)) {
            $db->table($table)->insert($row);
            $id = $row[$pk];
        } else {
            $id = $db->table($table)->insertGetId($row, $pk);
        }
        break;
    } catch (Illuminate\Database\QueryException $e) {
        $message = $e->getMessage();
        if (preg_match("/Column '(\\w+)' cannot be null|NOT NULL constraint failed: \\w+\\.(\\w+)|null value in column \"(\\w+)\"/", $message, $m)) {
            $column = $m[1] ?: ($m[2] ?? '') ?: ($m[3] ?? '');
            if (isset($freed[$column])) {
                // A unique number that may not be empty either: the next free one.
                $row[$column] = (int) $db->table($table)->max($column) + 1;
                continue;
            }
            // A personal column that may not be empty: an empty string, unless the column is numeric.
            $row[$column] = $template[$column] !== null && (!isset($changed[$column]) || is_numeric($template[$column])) ? $template[$column] : '';
            continue;
        }
        if (preg_match('/Incorrect \\w+ value: .* for column (\\S+)/', $message, $m)) {
            $parts = explode('.', str_replace(['`', '"', "'"], '', $m[1]));
            $column = end($parts);
            if (array_key_exists($column, $template)) {
                $row[$column] = $template[$column];
                continue;
            }
        }
        if (preg_match("/Field '(\\w+)' doesn't have a default value/", $message, $m) && $m[1] === $pk) {
            $row[$pk] = $newKey($db->table($table)->max($pk));
            continue;
        }
        // The suffix that made a value unique did not fit (a code of 16 characters): the same length, with another end.
        if ($collisions !== [] && preg_match('/Data too long for column|value too long for type/', $message)) {
            $column = (string) $lastCollision;
            $value = (string) $before[$column];
            $short = strlen($value) >= 9 ? substr($value, 0, -6) . substr(md5($value . $column . '#short'), 0, 6) : $value;
            if ($short !== $value && $row[$column] !== $short) {
                $row[$column] = $short;
                continue;
            }
        }
        // Duplicate: MySQL names the value, SQLite the columns ("UNIQUE constraint failed: users.alias"), Postgres the key.
        $colliding = [];
        if (preg_match("/Duplicate entry '([^']*)'/", $message, $m)) {
            $colliding = array_keys(array_filter($row, static function ($v, $c) use ($m) { return is_string($v) && $v !== '' && str_contains($m[1], $v); }, ARRAY_FILTER_USE_BOTH));
        } elseif (preg_match('/UNIQUE constraint failed: ([\w., ]+)/', $message, $m) || preg_match('/Key \(([\w, ]+)\)=/', $message, $m)) {
            $colliding = array_map(static function (string $c) { return trim(str_contains($c, '.') ? substr($c, strrpos($c, '.') + 1) : $c); }, explode(',', $m[1]));
        }
        // A unique number is a link to a row of the template's own (Pixelfed's users.profile_id): left empty.
        $numeric = array_values(array_filter(array_keys($row), static function ($c) use ($row, $m, $colliding, $message, $pk, $freed) {
            return $c !== $pk && !isset($freed[$c]) && is_numeric($row[$c])
                && (in_array($c, $colliding, true) || ((string) $row[$c] === ($m[1] ?? null) && preg_match('/for key \S*' . preg_quote((string) $c, '/') . '/', $message)));
        }));
        if ($numeric !== []) {
            $row[$numeric[0]] = null;
            $freed[$numeric[0]] = true;
            continue;
        }
        $colliding = array_values(array_filter($colliding, static function ($c) use ($pk, $passwordColumn, $row) { return $c !== $pk && $c !== $passwordColumn && is_string($row[$c] ?? null) && $row[$c] !== ''; }));
        if ($colliding !== []) {
            // Not random: a test user created again (after the last upgrade removed it) gets the same values, so
            // pages that show them (a profile slug in the menu) match the baseline.
            $collisions[$colliding[0]] = ($collisions[$colliding[0]] ?? 0) + 1;
            $lastCollision = $colliding[0];
            $value = (string) $before[$colliding[0]];
            $hash = md5($value . $colliding[0] . '#' . $collisions[$colliding[0]]);
            $row[$colliding[0]] = preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $value)
                ? substr($value, 0, 24) . substr($hash, 0, 12) // still a UUID, of the same version
                : substr($value, 0, 40) . '-lu' . substr($hash, 0, 6);
            if ($collisions[$colliding[0]] > 1 && strlen($value) >= 9) {
                // The column may be too short for a suffix: the same length, with another end.
                $row[$colliding[0]] = substr($value, 0, -6) . substr($hash, 0, 6);
            }
            continue;
        }
        $out(['error' => 'Could not insert the test user: ' . substr($message, 0, 300)]);
    }
}
if ($id === null) {
    $out(['error' => 'Could not insert the test user after several attempts.']);
}

// A link left empty is the app's to fill, the way it does for a new user: saving the model runs its observers
// (Pixelfed creates the profile there). An app that has none keeps the user as inserted.
if ($freed !== []) {
    try {
        $created = $modelClass::query()->withoutGlobalScopes()->find($id);
        if ($created !== null) {
            $created->save();
        }
    } catch (Throwable $ignored) {
    }
}

// Permissions usually live next to the user: copy the template's rows in link tables (roles, permissions, teams…).
$copied = [];
foreach ($references() as $other => [$column, $morph, $cols]) {
    // Link tables: ids, morph types, timestamps, and the request details some apps keep with an acceptance
    // (Monica's term_user: the terms the template accepted, from which IP), so the copy is not sent to accept them.
    $structural = array_filter($cols, static function (string $c) { return !preg_match('/^(id|.*_id|model_type|.*_type|.*_at|ip_address|ip|user_agent)$/', $c); });
    if (count($cols) > 7 || $structural !== []) {
        // A link to something else that also says who gave it, or how: role_users.assigned_by, team_user.role.
        $links = array_filter($cols, static function (string $c) use ($column) { return $c !== $column && preg_match('/_id$/', $c) === 1; });
        $extra = array_filter($structural, static function (string $c) { return !preg_match('/^(.*_by|role|is_\w+|status|active|default)$/', $c); });
        if ($links === [] || $extra !== [] || count($cols) > 10) {
            continue; // content, not a link table
        }
    }
    $query = $db->table($other)->where($column, $template[$pk]);
    if ($morph) {
        $query->whereIn('model_type', $morphTypes);
    }
    foreach ($query->get() as $link) {
        $link = (array) $link;
        unset($link['id']);
        $link[$column] = $id;
        try {
            $db->table($other)->insert($link);
            $copied[$other] = ($copied[$other] ?? 0) + 1;
        } catch (Throwable $ignored) {
        }
    }
}

$out(['id' => $id, 'table' => $table, 'copied' => $copied, 'username_column' => array_values(array_intersect(['username', 'user_name', 'login'], array_keys($row)))[0] ?? null]);
