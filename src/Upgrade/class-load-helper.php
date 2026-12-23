<?php

/*
 * gradus class load helper. Loads the app's own classes, one after the other, with the app's autoloader and PHP, to find
 * the ones that no longer load after an upgrade (a method that does not match its new parent, a parent that is gone).
 * Loading a class runs none of its code. Plain PHP 7.3 syntax: it runs on the app's PHP.
 *
 *   php class-load-helper.php <app path> <file with a JSON list of classes> <index to start from>
 *
 * Prints one line per event: "@@GR@@" and JSON {"at": index} before each class, {"failed": message} when it does not
 * load. PHP itself stops at some of them: the caller starts again from the next.
 */

declare(strict_types=1);

error_reporting(E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR);
ini_set('display_errors', 'stderr');
ini_set('memory_limit', '1G');
chdir($argv[1]);
require 'vendor/autoload.php';
$classes = json_decode((string) file_get_contents($argv[2]), true);
register_shutdown_function(static function () {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo '@@GR@@', json_encode(['failed' => (string) strtok($e['message'], "\n")], JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
    }
});
for ($i = (int) $argv[3]; $i < count($classes); $i++) {
    echo '@@GR@@', json_encode(['at' => $i]), "\n";
    try {
        class_exists($classes[$i]) || interface_exists($classes[$i], false) || trait_exists($classes[$i], false);
    } catch (Throwable $e) {
        echo '@@GR@@', json_encode(['failed' => (string) strtok($e->getMessage(), "\n")], JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
    }
}
echo '@@GR@@', json_encode(['done' => true]), "\n";
