<?php

declare(strict_types=1);

namespace Gradus\Console;

use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends SymfonyApplication
{
    // The next release, with -dev. The phar build replaces it (bin/build-phar); bump it right after each release.
    public const VERSION = '0.1.1-dev';

    public function __construct()
    {
        parent::__construct('gradus', self::VERSION);
        \Gradus\Setup\WorkingCopies::migrateLegacyConfig();

        $this->addCommands([
            new AuditCommand(),
            new BaselineRecordCommand(),
            new BaselineCompareCommand(),
            new UpgradeCommand(),
            new DoctorCommand(),
            new VerifyCommand(),
            new PageCommand(),
            new InitCommand(),
            new PhpInstallCommand(),
            new TestUserCreateCommand(),
            new TestUserRemoveCommand(),
            new AgentsCommand(),
            new DataSyncCommand(),
            new ExportCommand(),
            new ProposeRuleCommand(),
            new CleanupCommand(),
            new SelfUpdateCommand(),
        ]);
    }

    protected function doRunCommand(Command $command, InputInterface $input, OutputInterface $output): int
    {
        Activity::configure($output);
        try {
            return parent::doRunCommand($command, $input, $output);
        } finally {
            Activity::done();
        }
    }
}
