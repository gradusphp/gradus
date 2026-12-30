<?php

declare(strict_types=1);

namespace Gradus\Setup;

/** What PhpInstaller would run: commands with the reason for each, and what must be installed by hand. */
final class InstallPlan
{
    /** @var list<array{string, list<string>}> reason, command */
    public array $steps = [];

    /** @var list<string> */
    public array $manual = [];

    /** @var list<string> what the commands change besides installing */
    public array $warnings = [];

    /** @var array<string, list<string>> PHP binary already installed => extensions it must load once the plan ran */
    public array $expect = [];

    /** @return list<string> "imagick on PHP /…/php": what the PHP still does not load after the plan ran */
    public function notLoaded(): array
    {
        $missing = [];
        foreach ($this->expect as $binary => $extensions) {
            $process = new \Symfony\Component\Process\Process([$binary, '-m']);
            $process->run();
            $loaded = array_map('strtolower', array_map('trim', preg_split('/(?>\r\n|\n|\r)/', $process->getOutput()) ?: []));
            foreach ($extensions as $ext) {
                if (!in_array(strtolower($ext), $loaded, true)) {
                    $missing[] = "{$ext} on {$binary}";
                }
            }
        }

        return $missing;
    }

    /** @param list<string> $command */
    public function add(string $why, array $command): void
    {
        $this->steps[] = [$why, $command];
    }

    public function isEmpty(): bool
    {
        return $this->steps === [] && $this->manual === [];
    }

    /** The same command twice (a repository set up for two versions) runs once. */
    public function dedupe(): void
    {
        $seen = [];
        $this->steps = array_values(array_filter($this->steps, static function (array $step) use (&$seen): bool {
            $key = implode("\0", $step[1]);
            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));
        $this->manual = array_values(array_unique($this->manual));
    }

    /** @return list<string> */
    public function commands(): array
    {
        return array_map(static fn (array $s) => PhpInstaller::display($s[1]), $this->steps);
    }
}
