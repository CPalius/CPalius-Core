<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Extension;

use App\Core\Extension\PackageInspector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PackageInspector::class)]
final class PackageInspectorTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * @param array<string, string> $entries name => contents
     */
    private function zip(array $entries): string
    {
        $path = sys_get_temp_dir().'/cp-inspector-'.bin2hex(random_bytes(6)).'.zip';
        $this->files[] = $path;
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE));

        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();

        return $path;
    }

    public function testASingleFolderPackageHasNoStructuralProblems(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', 'Gallery/GalleryModule.php' => '<?php']);

        self::assertSame([], PackageInspector::zipProblems($path));
    }

    public function testFinderMetadataFolderIsIgnored(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', '__MACOSX/Gallery/._module.json' => 'x']);

        self::assertSame([], PackageInspector::zipProblems($path));
    }

    public function testTwoTopLevelFoldersAreRejected(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', 'Other/file.txt' => 'x']);

        self::assertNotSame([], PackageInspector::zipProblems($path));
    }

    public function testALooseFileOutsideTheFolderIsRejected(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', 'readme.txt' => 'x']);

        self::assertNotSame([], PackageInspector::zipProblems($path));
    }

    public function testPathTraversalIsRejected(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', 'Gallery/../../evil.php' => '<?php']);

        self::assertNotSame([], PackageInspector::zipProblems($path));
    }

    public function testCorePathsAreRejected(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', 'Gallery/cp-core/src/Kernel.php' => '<?php']);

        self::assertNotSame([], PackageInspector::zipProblems($path));
    }

    public function testNotAZipIsRejected(): void
    {
        $path = sys_get_temp_dir().'/cp-inspector-'.bin2hex(random_bytes(6)).'.zip';
        $this->files[] = $path;
        file_put_contents($path, 'this is not an archive');

        self::assertSame(['The file is not a ZIP archive.'], PackageInspector::zipProblems($path));
    }

    public function testAnEmptyFileIsRejected(): void
    {
        $path = sys_get_temp_dir().'/cp-inspector-'.bin2hex(random_bytes(6)).'.zip';
        $this->files[] = $path;
        file_put_contents($path, '');

        self::assertSame(['The package is empty.'], PackageInspector::zipProblems($path));
    }

    public function testAHighlyCompressedMemberIsTreatedAsAZipBomb(): void
    {
        $path = $this->zip(['Gallery/module.json' => '{}', 'Gallery/blob.txt' => str_repeat('0', 20 * 1048576)]);

        $problems = PackageInspector::zipProblems($path);

        self::assertNotSame([], $problems);
        self::assertStringContainsString('zip bomb', implode(' ', $problems));
    }

    /**
     * @return array<string, mixed>
     */
    private static function goodManifest(): array
    {
        return ['name' => 'Gallery', 'version' => '1.0.0', 'core_version' => '>=2.2 <3', 'description' => 'A photo gallery.', 'requires' => ['Media' => '^1.0']];
    }

    public function testAGoodModuleManifestPasses(): void
    {
        self::assertSame([], PackageInspector::manifestProblems(self::goodManifest(), 'modules', 'Gallery'));
    }

    public function testAGoodThemeManifestPasses(): void
    {
        self::assertSame([], PackageInspector::manifestProblems(['version' => '2.0.1', 'core_version' => '^2.0', 'description' => 'Dark.'], 'themes', 'night-shift'));
    }

    public function testModuleNamesMustBePascalCase(): void
    {
        foreach (['gallery', 'Ga', 'Gallery Pro', 'Gallery-Pro', '1Gallery'] as $name) {
            self::assertNotSame([], PackageInspector::manifestProblems(self::goodManifest(), 'modules', $name), $name);
        }
    }

    public function testThemeNamesMustBeKebabCase(): void
    {
        foreach (['NightShift', 'night_shift', '-night', 'night-'] as $name) {
            self::assertNotSame([], PackageInspector::manifestProblems(['version' => '1.0.0', 'core_version' => '^2.0', 'description' => 'x'], 'themes', $name), $name);
        }
    }

    public function testTheVersionMustBeThreePartNumeric(): void
    {
        foreach (['1.0', 'v1.0.0', '1.0.0-beta', '', 'latest'] as $version) {
            $manifest = ['version' => $version] + self::goodManifest();

            self::assertNotSame([], PackageInspector::manifestProblems($manifest, 'modules', 'Gallery'), $version);
        }
    }

    public function testCoreVersionIsRequiredAndMustParse(): void
    {
        $missing = self::goodManifest();
        unset($missing['core_version']);

        self::assertNotSame([], PackageInspector::manifestProblems($missing, 'modules', 'Gallery'));
        self::assertNotSame([], PackageInspector::manifestProblems(['core_version' => 'banana >> 2'] + self::goodManifest(), 'modules', 'Gallery'));
    }

    public function testADescriptionIsRequired(): void
    {
        self::assertNotSame([], PackageInspector::manifestProblems(['description' => ''] + self::goodManifest(), 'modules', 'Gallery'));
        self::assertNotSame([], PackageInspector::manifestProblems(['description' => str_repeat('a', 501)] + self::goodManifest(), 'modules', 'Gallery'));
    }

    public function testRequiresMustNameModules(): void
    {
        self::assertNotSame([], PackageInspector::manifestProblems(['requires' => ['../etc' => '*']] + self::goodManifest(), 'modules', 'Gallery'));
    }
}
