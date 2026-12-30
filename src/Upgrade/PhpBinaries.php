<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

use Symfony\Component\Process\ExecutableFinder;

/** Finds a PHP binary for each minor version the plan goes through. */
final class PhpBinaries
{
    /** @var array<string, string> */
    private array $resolved = [];

    /** @param array<string, string> $explicit minor => path, from --php-binary=8.3=/path */
    public function __construct(private readonly Shell $shell, private readonly array $explicit = [])
    {
    }

    public function for(string $minor): string
    {
        if (isset($this->resolved[$minor])) {
            return $this->resolved[$minor];
        }

        $finder = new ExecutableFinder();
        $candidates = array_filter([
            $this->explicit[$minor] ?? null,
            $finder->find("php{$minor}"),
            // Laravel Herd: php81, php82… in its bin folder, which it adds to PATH
            $finder->find('php' . str_replace('.', '', $minor)),
            (getenv('HOME') ?: '') . '/Library/Application Support/Herd/bin/php' . str_replace('.', '', $minor),
            "/opt/homebrew/opt/php@{$minor}/bin/php",
            "/usr/local/opt/php@{$minor}/bin/php",
            // Homebrew's main php (the newest version), also when another one is linked in its place
            '/opt/homebrew/opt/php/bin/php',
            '/usr/local/opt/php/bin/php',
            "/usr/bin/php{$minor}",
            // Fedora/RHEL with the Remi repository: php81, php83… installed side by side
            '/opt/remi/php' . str_replace('.', '', $minor) . '/root/usr/bin/php',
            $finder->find('php'),
        ]);
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && $this->versionOf($candidate) === $minor) {
                return $this->resolved[$minor] = $candidate;
            }
            if (isset($this->explicit[$minor]) && $candidate === $this->explicit[$minor]) {
                throw new UpgradeFailed("--php-binary={$minor}={$candidate} is not PHP {$minor}.");
            }
        }

        throw new PhpMissing("No PHP {$minor} binary found. Install it with `gradus php:install {$minor}` (it shows the commands for this system and asks first), or pass --php-binary={$minor}=/path/to/php.", [$minor]);
    }

    private function versionOf(string $binary): ?string
    {
        // A PHP that warns at startup (an extension in php.ini whose file is gone) is still that PHP: the warning is not
        // its version, and taking it for "not installed" would install a second one beside it.
        $result = $this->shell->run([$binary, '-d', 'display_startup_errors=0', '-r', 'echo "@@", PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;'], sys_get_temp_dir(), 30);

        return $result->ok() && preg_match('/@@(\d+\.\d+)\s*$/', $result->output, $m) ? $m[1] : null;
    }
}
