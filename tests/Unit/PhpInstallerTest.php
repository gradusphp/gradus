<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Setup\PhpInstaller;
use PHPUnit\Framework\TestCase;

final class PhpInstallerTest extends TestCase
{
    public function testAPhpAlreadyHereIsNotInstalledAgainAndHomebrewsOwnGetsPeclExtensions(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-php-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/core/bin", 0777, true);
        mkdir("{$dir}/tap/bin", 0777, true);
        file_put_contents("{$dir}/core/INSTALL_RECEIPT.json", '{"source": {"tap": "homebrew/core"}}');
        file_put_contents("{$dir}/tap/INSTALL_RECEIPT.json", '{"source": {"tap": "shivammathur/php"}}');
        touch("{$dir}/core/bin/php");
        touch("{$dir}/tap/bin/php");

        $plan = (new PhpInstaller('brew', []))->plan(['8.3', '8.1'], ['8.3' => ['imagick'], '8.1' => ['imagick']], ['8.3' => "{$dir}/core/bin/php", '8.1' => "{$dir}/tap/bin/php"]);
        $commands = array_map(static fn (array $s) => PhpInstaller::display($s[1]), $plan->steps);

        self::assertStringEndsWith("pecl {$dir}/core/bin/pecl imagick", $commands[0]);
        self::assertStringContainsString('-d temp_dir=', $commands[0], 'a build folder of its own');
        self::assertSame('brew install shivammathur/extensions/imagick@8.1', $commands[1]);
        self::assertSame(["{$dir}/core/bin/php" => ['imagick'], "{$dir}/tap/bin/php" => ['imagick']], $plan->expect);
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testHomebrewInstallsPhpAndPeclExtensionsAndSkipsWhatItsBuildHas(): void
    {
        $plan = (new PhpInstaller('brew', []))->plan(['8.1'], ['8.1' => ['redis', 'gd'], '8.5' => ['imagick', 'intl']]);

        self::assertSame([
            'brew install shivammathur/php/php@8.1',
            'brew install shivammathur/extensions/redis@8.1',
            'brew install shivammathur/extensions/imagick@8.5',
        ], $plan->commands());
        // gd comes with the 8.1 being installed; intl missing on an existing 8.5 is a broken build: by hand.
        self::assertCount(1, $plan->manual);
        self::assertStringContainsString('intl', $plan->manual[0]);
    }

    public function testTheNewestPhpTakesTheMainOnesPlaceInHomebrewSoThatOneIsKept(): void
    {
        $dir = sys_get_temp_dir() . '/gradus-php-' . bin2hex(random_bytes(4));
        $newest = \Gradus\Data\VersionCatalog::default()->latestPhp();
        mkdir("{$dir}/Cellar/php/8.4.12/bin", 0777, true);
        mkdir("{$dir}/opt");
        touch("{$dir}/Cellar/php/8.4.12/bin/php");
        symlink("{$dir}/Cellar/php/8.4.12", "{$dir}/opt/php");
        file_put_contents("{$dir}/Cellar/php/8.4.12/INSTALL_RECEIPT.json", '{"source": {"tap": "homebrew/core"}}');

        $plan = (new PhpInstaller('brew', [], brewPrefix: $dir))->plan([$newest, '8.1']);
        self::assertSame(['brew install php@8.4', "brew install php@{$newest}", 'brew install shivammathur/php/php@8.1'], $plan->commands());
        self::assertStringContainsString("move from 8.4 to {$newest}", $plan->warnings[0]);

        // Homebrew links the main PHP under its alias too: that is not a copy of its own. Extensions follow the same PHP.
        symlink("{$dir}/Cellar/php/8.4.12", "{$dir}/opt/php@8.4");
        $commands = (new PhpInstaller('brew', [], brewPrefix: $dir))->plan([$newest], [$newest => ['redis']])->commands();
        self::assertSame(['brew install php@8.4', "brew install php@{$newest}"], array_slice($commands, 0, 2));
        self::assertStringEndsWith("pecl {$dir}/opt/php/bin/pecl redis", $commands[2]);
        unlink("{$dir}/opt/php@8.4");
        mkdir("{$dir}/Cellar/php@8.4/8.4.29/bin", 0777, true);
        touch("{$dir}/Cellar/php@8.4/8.4.29/bin/php");
        symlink("{$dir}/Cellar/php@8.4/8.4.29", "{$dir}/opt/php@8.4");
        self::assertSame(["brew install php@{$newest}"], (new PhpInstaller('brew', [], brewPrefix: $dir))->plan([$newest])->commands());

        // Without a main PHP nothing is replaced.
        unlink("{$dir}/opt/php");
        $plan = (new PhpInstaller('brew', [], brewPrefix: $dir))->plan([$newest]);
        self::assertSame(["brew install shivammathur/php/php@{$newest}"], $plan->commands());
        self::assertSame([], $plan->warnings);
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testUbuntuAddsTheRepositoryOnceWhenThePackageIsUnknown(): void
    {
        $probe = static fn (array $command): string => "php8.1-cli:\n  Installed: (none)\n  Candidate: (none)\n";
        $plan = (new PhpInstaller('apt-ubuntu', ['id' => 'ubuntu'], probe: \Closure::fromCallable($probe)))->plan(['8.1', '8.3'], ['8.1' => ['pdo_mysql', 'mysqli', 'redis', 'json']]);
        $commands = $plan->commands();

        self::assertSame('sudo apt-get -o Acquire::Retries=5 update', $commands[0]);
        self::assertContains('sudo add-apt-repository -y ppa:ondrej/php', $commands);
        self::assertSame(1, count(array_filter($commands, static fn ($c) => $c === 'sudo apt-get -o Acquire::Retries=5 update')), 'the repeated update runs once');
        self::assertContains('sudo apt-get -o Acquire::Retries=5 install -y php8.3-cli php8.3-common php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl php8.3-bcmath', $commands);
        // pdo_mysql and mysqli are one package; json is built in.
        self::assertContains('sudo apt-get -o Acquire::Retries=5 install -y php8.1-mysql', $commands);
        self::assertContains('sudo apt-get -o Acquire::Retries=5 install -y php8.1-redis', $commands);
        self::assertSame([], $plan->manual);
    }

    public function testUbuntuSkipsTheRepositoryWhenItIsThere(): void
    {
        $probe = static fn (array $command): string => "php8.1-cli:\n  Candidate: 8.1.34-1+ubuntu24.04.1+deb.sury.org+1\n";
        $plan = (new PhpInstaller('apt-ubuntu', ['id' => 'ubuntu'], probe: \Closure::fromCallable($probe)))->plan(['8.1']);

        self::assertCount(1, $plan->steps);
    }

    public function testRhelGetsEpelAndRemiForItsVersion(): void
    {
        $probe = static fn (array $command): string => 'package remi-release is not installed';
        $plan = (new PhpInstaller('dnf-remi', ['id' => 'rocky', 'like' => 'rhel centos fedora', 'version' => '9.4'], probe: \Closure::fromCallable($probe)))->plan(['8.1'], ['8.1' => ['pdo_mysql', 'redis']]);
        $commands = $plan->commands();

        self::assertSame('sudo dnf install -y https://dl.fedoraproject.org/pub/epel/epel-release-latest-9.noarch.rpm', $commands[0]);
        self::assertSame('sudo dnf install -y https://rpms.remirepo.net/enterprise/remi-release-9.rpm', $commands[1]);
        self::assertStringStartsWith('sudo dnf install -y php81-php-cli', $commands[2]);
        self::assertContains('sudo dnf install -y php81-php-mysqlnd', $commands);
        self::assertContains('sudo dnf install -y php81-php-pecl-redis6', $commands);
    }

    public function testWindowsHasNoPackageBeforePhp81AndExplainsExtensions(): void
    {
        $plan = (new PhpInstaller('winget', []))->plan(['7.4', '8.3'], ['8.3' => ['gd']]);

        self::assertSame(['winget install --id PHP.PHP.8.3 --exact --accept-source-agreements --accept-package-agreements'], $plan->commands());
        self::assertStringContainsString('PHP 7.4', $plan->manual[0]);
        self::assertStringContainsString('extension=gd', $plan->manual[1]);
    }

    public function testWithoutAPackageManagerEverythingIsByHand(): void
    {
        $installer = new PhpInstaller('none-detected', []);
        $reflection = new \ReflectionProperty(PhpInstaller::class, 'platform');
        $reflection->setValue($installer, null);
        $plan = $installer->plan(['8.1']);

        self::assertSame([], $plan->steps);
        self::assertStringContainsString('--php-binary=8.1=', $plan->manual[0]);
    }
}
