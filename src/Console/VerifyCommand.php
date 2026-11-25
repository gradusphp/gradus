<?php

declare(strict_types=1);

namespace Gradus\Console;

use Gradus\Audit\UpgradePlanner;
use Gradus\Baseline\Baseline;
use Gradus\Baseline\TestUser;
use Gradus\Data\VersionCatalog;
use Gradus\Project\ProjectInspector;
use Gradus\Upgrade\CopyLock;
use Gradus\Upgrade\Shell;
use Gradus\Upgrade\UpgradeFailed;
use Gradus\Verify\ChangeVerifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'verify', description: 'Verify a change made elsewhere (a Laravel Shift pull request, a colleague\'s upgrade branch) against its base: tests, baseline, code left on removed APIs')]
final class VerifyCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::OPTIONAL, 'Path to a copy of the project (a git working copy, never production)', '.')
            ->addOption('base', null, InputOption::VALUE_REQUIRED, 'Branch or commit the change starts from (where the baseline was recorded), e.g. main')
            ->addOption('head', null, InputOption::VALUE_REQUIRED, 'Branch or commit with the change. Default: the current branch')
            ->addOption('php', null, InputOption::VALUE_REQUIRED, 'PHP the base runs on. Default: the lowest allowed by its composer.json')
            ->addOption('php-after', null, InputOption::VALUE_REQUIRED, 'PHP the change runs on. Default: the lowest allowed by its composer.json')
            ->addOption('php-binary', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'PHP binary for a version: --php-binary=8.5=/usr/bin/php8.5')
            ->addOption('composer', null, InputOption::VALUE_REQUIRED, 'Another Composer instead of Gradus\'s own (the version it was tested with, downloaded on first use): for a network without access to getcomposer.org')
            ->addOption('baseline-dir', null, InputOption::VALUE_REQUIRED, 'Baseline recorded on the base. Default: <path>/.gradus/baseline')
            ->addOption('skip-tests', null, InputOption::VALUE_NONE, 'Do not run the app\'s test suite')
            ->addOption('test-db-is-disposable', null, InputOption::VALUE_NONE, 'Allow tests that wipe the database (RefreshDatabase) to run against the database in .env')
            ->addOption('keep-test-user', null, InputOption::VALUE_NONE, 'Keep Gradus\'s test user if verify had to create it again')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Also write the report as Markdown (e.g. to paste into the pull request)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        \Gradus\Setup\WorkingCopies::redirect($input, $output);
        $io = new SymfonyStyle($input, $output);
        $path = realpath((string) $input->getArgument('path'));
        $base = $input->getOption('base');
        if ($path === false || !is_file("{$path}/composer.json")) {
            $io->error("{$input->getArgument('path')} is not a PHP project (no composer.json).");

            return self::INVALID;
        }
        if ($base === null) {
            $io->error('Pass --base, the branch the change starts from (e.g. --base=main). Check out the change, or pass --head.');

            return self::INVALID;
        }
        $binaries = [];
        foreach ((array) $input->getOption('php-binary') as $pair) {
            if (!preg_match('/^(\d+\.\d+)=(.+)$/', (string) $pair, $m)) {
                $io->error("--php-binary expects version=path, e.g. 8.5=/usr/bin/php8.5; got '{$pair}'.");

                return self::INVALID;
            }
            $binaries[$m[1]] = $m[2];
        }
        $baselineDir = $input->getOption('baseline-dir') ?? "{$path}/.gradus/baseline";

        $lock = new CopyLock($path);
        try {
            if (is_dir($path)) {
                $lock->acquire();
            }
            $shell = new Shell();
            $head = $input->getOption('head');
            $phpBefore = $input->getOption('php') ?? $this->assumedPhp($path, $shell, (string) $base);
            $phpAfter = $input->getOption('php-after') ?? $this->assumedPhp($path, $shell, $head ?? 'HEAD');
            foreach ([$phpBefore, $phpAfter] as $php) {
                if (!preg_match('/^\d+\.\d+$/', $php)) {
                    throw new \InvalidArgumentException("A PHP version is a minor version such as 8.3, got '{$php}'.");
                }
            }
            if (!is_file("{$baselineDir}/baseline.json")) {
                $io->note('No baseline: only tests and code checks are compared. Record one on the base first (baseline:record) to compare behavior too.');
            }

            $result = (new ChangeVerifier($path, $shell, $binaries, $input->getOption('composer'), static fn (string $m) => $io->writeln("<comment>›</comment> {$m}")))
                ->verify((string) $base, $head, $phpBefore, $phpAfter, $baselineDir, $this->loginPassword($baselineDir, $path, $input, $io),
                    !$input->getOption('skip-tests'), (bool) $input->getOption('test-db-is-disposable'), (bool) $input->getOption('keep-test-user'));
        } catch (UpgradeFailed | \InvalidArgumentException | \RuntimeException $e) {
            $io->error(['Verification could not run.', $e->getMessage()]);

            return self::FAILURE;
        }

        $markdown = $result->markdown();
        $io->newLine();
        $output->write($markdown, false, OutputInterface::OUTPUT_RAW);
        if ($file = $input->getOption('output')) {
            file_put_contents((string) $file, $markdown);
            $io->writeln("Report written to {$file}");
        }
        if ($result->broke()) {
            $io->error('The change breaks something (see above).');

            return self::FAILURE;
        }
        $io->success(count($result->toReview()) > 0 ? 'Nothing broke; ' . count($result->toReview()) . ' changed page(s) to review.' : 'Nothing broke.');

        return self::SUCCESS;
    }

    /** The lowest PHP the ref's composer.json allows, read from git without checking it out. */
    private function assumedPhp(string $path, Shell $shell, string $ref): string
    {
        $json = $shell->run(['git', 'show', "{$ref}:composer.json"], $path, 30);
        $constraint = $json->ok() ? (string) (json_decode($json->output, true)['require']['php'] ?? '') : (new ProjectInspector())->inspect($path)->phpConstraint;

        return (new UpgradePlanner(VersionCatalog::default()))->assumedPhp($constraint)
            ?? throw new \InvalidArgumentException("Cannot infer the PHP of {$ref} from '{$constraint}': pass --php / --php-after.");
    }

    private function loginPassword(string $baselineDir, string $path, InputInterface $input, SymfonyStyle $io): ?string
    {
        if (!is_file("{$baselineDir}/baseline.json") || ($login = Baseline::load($baselineDir)->login) === null) {
            return null;
        }
        $password = getenv(BaselineCommand::PASSWORD_ENV);
        if (is_string($password) && $password !== '') {
            return $password;
        }
        $testUser = TestUser::load($path);
        if ($testUser !== null && $testUser->email === $login->username) {
            return $testUser->password;
        }
        if ($login->username === TestUser::EMAIL) {
            return null; // created again during the run
        }
        if (!$input->isInteractive()) {
            throw new UpgradeFailed('The baseline signs in as ' . $login->username . ': set $' . BaselineCommand::PASSWORD_ENV . ' when running non-interactively.');
        }

        return (string) $io->askHidden("Password for test user '{$login->username}' (not saved)");
    }
}
