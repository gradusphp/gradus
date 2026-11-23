<?php

declare(strict_types=1);

namespace Lockstep\Console;

use Symfony\Component\Console\Application as SymfonyApplication;

final class Application extends SymfonyApplication
{
    public const VERSION = '0.1.0-dev';

    public function __construct()
    {
        parent::__construct('lockstep', self::VERSION);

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
        ]);
    }
}
