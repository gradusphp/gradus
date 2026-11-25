<?php

declare(strict_types=1);

/*
 * End-to-end on a fresh Linux (Ubuntu or Debian, with sudo): sets up one public app from tests/e2e/public-apps.json
 * as a developer would have it (its old PHP from Ondřej Surý's packages, its database, vendor, migrations), then runs
 * the installed gradus on it: init, php:install, doctor, upgrade without an agent. Passes when the upgrade ends where
 * the spec expects, and the project was only read.
 *
 *   php tests/e2e/public-app.php <app>            (gradus on the PATH: install it first with install/install.sh)
 *
 * Throwaway machines only (CI, a container): it installs packages and creates databases. Never on a developer's box.
 */

$app = $argv[1] ?? '';
$specs = json_decode((string) file_get_contents(__DIR__ . '/public-apps.json'), true, flags: JSON_THROW_ON_ERROR);
if ($app === '' || str_starts_with($app, '_') || !isset($specs[$app])) {
    fwrite(STDERR, 'usage: php tests/e2e/public-app.php <' . implode('|', array_filter(array_keys($specs), static fn ($k) => !str_starts_with($k, '_'))) . ">\n");
    exit(2);
}
if (getenv('CI') !== 'true' && !is_file('/.dockerenv') && getenv('GRADUS_E2E_THROWAWAY') !== '1') {
    fwrite(STDERR, "Refused: this installs packages and creates databases. Run it in CI or a container (or set GRADUS_E2E_THROWAWAY=1 on a throwaway machine).\n");
    exit(2);
}
$spec = $specs[$app];
$home = rtrim((string) getenv('HOME'), '/');
$project = "{$home}/code/{$app}";
$copy = "{$project}-upgrade";
$php = "php{$spec['php']}";

function step(string $title): void
{
    echo "\n=================== {$title} ===================\n";
}

/** Runs a command (array arguments, no shell), streaming its output; returns [exit code, output]. */
function run(array $command, ?string $cwd = null, bool $mustPass = true): array
{
    echo '$ ' . implode(' ', array_map(static fn ($a) => preg_match('/^[\w.\/:=@+-]+$/', (string) $a) ? $a : escapeshellarg((string) $a), $command)) . "\n";
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    $output = '';
    while (($line = fgets($pipes[1])) !== false) {
        echo $line;
        $output .= $line;
    }
    $code = proc_close($process);
    if ($mustPass && $code !== 0) {
        fail(implode(' ', $command) . " exited with {$code}");
    }

    return [$code, $output];
}

function fail(string $why): never
{
    echo "\nE2E FAILED: {$why}\n";
    exit(1);
}

step("1. {$spec['php']} and the app's database, as on the developer's machine");
$apt = ['sudo', 'apt-get', '-o', 'Acquire::Retries=8', '-q', '-y'];
$os = (string) @file_get_contents('/etc/os-release');
run([...$apt, 'update']);
// Old PHP versions come from Ondřej Surý's packages, as on most developers' Ubuntu and Debian machines.
if (!preg_match('/Candidate: (?!\(none\))/', run(['apt-cache', 'policy', "{$php}-cli"])[1])) {
    if (str_contains($os, 'ID=ubuntu')) {
        run([...$apt, 'install', 'software-properties-common']);
        run(['sudo', 'add-apt-repository', '-y', 'ppa:ondrej/php']);
    } else {
        run([...$apt, 'install', 'lsb-release', 'ca-certificates', 'curl']);
        run(['sudo', 'curl', '-sSLo', '/usr/share/keyrings/deb.sury.org-php.gpg', 'https://packages.sury.org/php/apt.gpg']);
        $codename = trim(run(['lsb_release', '-sc'])[1]);
        run(['sudo', 'sh', '-c', "echo 'deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ {$codename} main' > /etc/apt/sources.list.d/php.list"]);
    }
    run([...$apt, 'update']);
}
$packages = ["{$php}-cli", ...array_map(static fn ($e) => "{$php}-{$e}", $spec['extensions'])];
if ($spec['database'] === 'mysql') {
    $packages[] = 'mariadb-server';
}
run([...$apt, 'install', ...$packages]);
if ($spec['database'] === 'mysql') {
    run(['sudo', 'service', 'mariadb', 'start']);
    $db = $spec['env']['DB_DATABASE'];
    $user = $spec['env']['DB_USERNAME'];
    // Like a developer's local user: it can create the copy's database too.
    run(['sudo', 'mysql', '-e', "CREATE DATABASE IF NOT EXISTS `{$db}`; CREATE USER IF NOT EXISTS '{$user}'@'localhost' IDENTIFIED BY '{$spec['env']['DB_PASSWORD']}'; GRANT ALL ON *.* TO '{$user}'@'localhost' WITH GRANT OPTION; FLUSH PRIVILEGES;"]);
}

step("2. {$app} {$spec['tag']}: clone, .env, vendor, migrations");
run(['git', 'config', '--global', 'user.email', 'dev@sandbox.invalid']);
run(['git', 'config', '--global', 'user.name', 'dev']);
@mkdir(dirname($project), 0755, true);
if (!is_dir($project)) {
    run(['git', '-c', 'advice.detachedHead=false', 'clone', '-q', '--depth', '1', '--branch', $spec['tag'], $spec['repo'], $project]);
    run(['git', 'checkout', '-q', '-b', 'main'], $project);
    run(['git', 'remote', 'remove', 'origin'], $project);
}
$env = (string) file_get_contents("{$project}/.env.example");
foreach ($spec['env'] as $key => $value) {
    $value = str_starts_with((string) $value, '@') ? "{$project}/" . substr((string) $value, 1) : (string) $value;
    $line = "{$key}={$value}";
    $env = preg_match("/^#?\\s*{$key}=.*$/m", $env) ? (string) preg_replace("/^#?\\s*{$key}=.*$/m", addcslashes($line, '\\$'), $env, 1) : rtrim($env) . "\n{$line}\n";
    if ($key === 'DB_DATABASE' && $spec['database'] === 'sqlite') {
        @mkdir(dirname($value), 0755, true);
        touch($value);
    }
}
file_put_contents("{$project}/.env", $env);
chmod("{$project}/.env", 0600);
// The developer's own Composer, for their setup: the same version Gradus runs (data/composer.json), checked.
$pin = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/data/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$composer = sys_get_temp_dir() . "/composer-{$pin['version']}.phar";
if (!is_file($composer) || hash_file('sha256', $composer) !== $pin['sha256']) {
    run(['curl', '-fsSL', '--retry', '3', '-o', $composer, $pin['url']]);
    hash_file('sha256', $composer) === $pin['sha256'] || fail("Composer {$pin['version']} does not match its SHA-256");
}
foreach ($spec['composer'] as $args) {
    run([$php, $composer, ...$args], $project);
}
run([$php, $composer, 'install', '-q', '--no-interaction'], $project);
run(['git', 'checkout', '-q', '--', 'composer.json'], $project, false);
foreach ($spec['setup'] as $args) {
    run([$php, ...$args], $project);
}
$before = trim(run(['git', 'status', '--porcelain'], $project)[1]);
$branchesBefore = trim(run(['git', 'branch', '--format=%(refname:short)'], $project)[1]);

step('3. gradus init');
run(['gradus', '--version']);
[$code] = run(['gradus', 'init', $project, '--copy-database', "--php={$spec['php']}", '-n', ...$spec['init']], $home, false);
if ($code !== 0 || !is_dir($copy)) {
    fail("init exited with {$code}");
}

step('4. gradus php:install for the upgrade path');
run(['gradus', 'php:install', "--for={$copy}", "--php={$spec['php']}", '-y'], $home, false);

step('5. gradus doctor');
run(['gradus', 'doctor', $copy, '-n'], $home, false);

step('6. gradus upgrade, without an agent');
[$code, $output] = run(['gradus', 'upgrade', $copy, "--php={$spec['php']}", '-n', '--no-ansi', ...$spec['upgrade']], $home, false);
run(['git', 'log', '--oneline', '-20'], $copy, false);

step('7. Verdict');
$head = strstr($output, "\nCommits made\n", true) ?: $output;
$stoppedAt = preg_match_all('/^(\S.*)\n-{3,}$/m', $head, $m) ? end($m[1]) : null;
$finished = $code === 0 && str_contains($output, 'Upgrade applied');
$problems = [];
if ($spec['expect'] === 'complete' ? !$finished : ($finished || $stoppedAt !== $spec['expect'])) {
    $problems[] = 'expected ' . ($spec['expect'] === 'complete' ? 'to finish' : "to stop at {$spec['expect']}") . ', ' . ($finished ? 'it finished' : 'it stopped at ' . ($stoppedAt ?? 'the start'));
}
// The project is only read: same files, same branches (the .env we wrote is ignored by its .gitignore).
if (trim(run(['git', 'status', '--porcelain'], $project)[1]) !== $before) {
    $problems[] = 'the project changed';
}
if (trim(run(['git', 'branch', '--format=%(refname:short)'], $project)[1]) !== $branchesBefore) {
    $problems[] = 'the project has new branches';
}
[$cleanup] = run(['gradus', 'cleanup', $project, '-n'], $home, false);
if ($cleanup === 0) {
    $problems[] = 'cleanup removed a copy whose upgrade is not in the project';
}
if ($problems !== []) {
    fail(implode('; ', $problems));
}
echo "\nE2E PASSED: {$app} " . ($finished ? 'finished' : "stopped at {$stoppedAt}, as expected") . "; the project was only read; cleanup refused.\n";
