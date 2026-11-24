<?php

declare(strict_types=1);

namespace Lockstep\Setup;

/**
 * How to look at a working copy in a browser, printed at the end of init and upgrade. The way the user runs the app
 * every day comes first: the address Lockstep serves the copy on (http://127.0.0.1:<port>) can differ from it in ways
 * that are not the upgrade's (http, blanked keys, settings that read another host from .env).
 */
final class TryInBrowser
{
    /** @return list<string> console lines */
    public static function lines(string $copy, string $php, string $phpBinary, string $appUrl): array
    {
        $port = (int) (parse_url($appUrl, PHP_URL_PORT) ?: 0);
        $lines = [
            "Try the copy in a browser the way you usually run the app (Valet, Herd, Docker…): it is in <info>{$copy}</info>, on PHP {$php}.",
            'Set APP_URL in its .env (and any other host setting the app reads) for that address, and put it back before running Lockstep again: the baseline was recorded with it.',
        ];
        if ($port > 0) {
            $lines[] = 'Or with PHP\'s own server, on the address Lockstep uses:';
            $lines[] = "  <info>cd {$copy}</info>";
            $lines[] = "  <info>{$phpBinary} artisan serve --port={$port}</info>   <fg=gray># then {$appUrl}; stop it before running Lockstep again</>";
        }
        $lines[] = '<fg=gray>Some pages can differ for reasons that are not the upgrade. On any address: the outside service keys init blanked (maps, payments…) and mail going to the log. On 127.0.0.1 also: http instead of https (services that require https are blocked), and settings of the app that read a domain from .env other than APP_URL. Check those before blaming the upgrade.</>';

        return $lines;
    }
}
