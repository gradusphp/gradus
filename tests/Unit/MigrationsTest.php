<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Setup\Migrations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class MigrationsTest extends TestCase
{
    public function testCountsPendingMigrationsInBothStatusFormats(): void
    {
        $laravel10 = "  2014_10_12_000000_create_users_table ........ [1] Ran\n  2024_01_01_000000_create_trips_table ........ Pending\n";
        $laravel8 = "+------+------------------------------+-------+\n| Ran? | Migration                    | Batch |\n+------+------------------------------+-------+\n| Yes  | 2014_10_12_create_users      | 1     |\n| No   | 2024_01_01_create_trips      |       |\n| No   | 2024_01_02_create_stops      |       |\n";

        self::assertSame(1, Migrations::count($laravel10, 'Pending', 'No'));
        self::assertSame(1, Migrations::count($laravel10, 'Ran', 'Yes'));
        self::assertSame(2, Migrations::count($laravel8, 'Pending', 'No'));
        self::assertSame(1, Migrations::count($laravel8, 'Ran', 'Yes'));
        $two = str_replace('| No   | 2024_01_01', '| Yes  | 2024_01_01', $laravel8);
        self::assertSame(2, Migrations::count($two, 'Ran', 'Yes'), 'the header "Ran?" is not a migration');
    }

    public function testReadsThePendingNames(): void
    {
        $laravel10 = "  2014_10_12_000000_create_users_table ........ [1] Ran\n  2024_01_01_000000_create_trips_table ........ Pending\n";
        $laravel8 = "| Yes  | 2014_10_12_000000_create_users_table | 1     |\n| No   | 2024_01_02_000000_create_stops_table |       |\n";

        self::assertSame(['2024_01_01_000000_create_trips_table'], Migrations::names($laravel10));
        self::assertSame(['2024_01_02_000000_create_stops_table'], Migrations::names($laravel8));
    }

    public function testNeverRunsWithoutATerminalToAskUnlessTold(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        // A PHP binary that does not exist: offer() must return before running anything.
        $ran = (new Migrations(sys_get_temp_dir(), '/nonexistent/php'))->offer(new SymfonyStyle($input, $output), $input, 2, 'shop_upgrade', false);

        self::assertFalse($ran);
        self::assertSame('', $output->fetch());
    }
}
