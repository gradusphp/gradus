<?php

declare(strict_types=1);

namespace Gradus\Tests\Unit;

use Gradus\Project\PackageUsages;
use PHPUnit\Framework\TestCase;

final class LostPackagesTest extends TestCase
{
    public function testAPackageTheAppUsesAndAnotherOneBroughtIsFoundWhenItGoes(): void
    {
        $dir = sys_get_temp_dir() . '/lu-lost-' . bin2hex(random_bytes(4));
        mkdir("{$dir}/config", 0777, true);
        mkdir("{$dir}/app", 0777, true);
        $package = static fn (string $name, string $ns, array $more = []) => ['name' => $name, 'version' => 'v3.1.2', 'autoload' => ['psr-4' => [$ns => 'src/']]] + $more;
        $lock = static fn (array $packages) => file_put_contents("{$dir}/composer.lock", json_encode(['packages' => $packages]));
        file_put_contents("{$dir}/composer.json", json_encode(['require' => ['yajra/buttons' => '^4.0']]));
        file_put_contents("{$dir}/config/excel.php", "<?php\nuse Maatwebsite\\Excel\\Excel;\nreturn ['a' => Excel::XLSX];\n");
        file_put_contents("{$dir}/app/A.php", "<?php\n// Old\\Comment\\Thing is gone\nclass A { public \$x = 'Swift\\\\Mail\\\\B'; public \$y = \\My\\Excelsior\\B::class; }\n");
        $lock([
            $package('yajra/buttons', 'Yajra\\Buttons\\'), $package('maatwebsite/excel', 'Maatwebsite\\Excel\\'),
            $package('old/comment', 'Old\\Comment\\'), $package('swift/mail', 'Swift\\Mail\\'), $package('other/excelsior', 'Excelsior\\'),
            $package('still/here', 'Still\\Here\\'), $package('moved/name', 'Moved\\Name\\'),
        ]);

        $before = PackageUsages::indirect($dir);
        self::assertArrayNotHasKey('yajra/buttons', $before, 'the app requires it itself');
        self::assertSame('3.1.2', $before['maatwebsite/excel']['version']);

        file_put_contents("{$dir}/app/B.php", "<?php\nuse Moved\\Name\\X;\nuse Still\\Here\\Y;\n");
        $lock([$package('yajra/buttons', 'Yajra\\Buttons\\'), $package('still/here', 'Still\\Here\\'), $package('new/name', 'Moved\\Name\\')]);
        $lost = PackageUsages::lost($dir, $before);
        exec('rm -rf ' . escapeshellarg($dir));

        self::assertSame(['maatwebsite/excel' => ['config/excel.php'], 'swift/mail' => ['app/A.php']], array_replace(array_flip(['maatwebsite/excel', 'swift/mail']), $lost));
    }
}
