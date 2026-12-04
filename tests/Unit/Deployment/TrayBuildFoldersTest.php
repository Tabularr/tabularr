<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Deployment\TrayBuildFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A tray build removes the tray tests' own folders that a killed test process left in the temp
 * folder more than a day ago, and nothing else.
 */
final class TrayBuildFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_800_000_000;

    public function testItRemovesOnlyTheTrayTestsOwnFoldersOlderThanADay(): void
    {
        $temp = $this->createTemporaryDirectory('tray-sweep');
        $old = self::NOW - TrayBuildFolders::STALE_SECONDS - 60;
        $young = self::NOW - TrayBuildFolders::STALE_SECONDS + 60;

        $left = $this->folder($temp, 'tabularr-tray-4120-0a1b2c3d', $old, ['TabularrRun.exe', 'TabularrTray.exe', 'probe-1234abcd.ps1']);
        $nested = $this->folder($temp, 'tabularr-tray-77-ffffffff', $old, []);
        $this->folder($nested, 'obj', $old, ['TabularrTray.pdb']);
        touch($nested, $old);
        $running = $this->folder($temp, 'tabularr-tray-4121-0a1b2c3e', $young, ['TabularrTray.exe']);
        $others = [
            $this->folder($temp, 'tabularr-tray-other', $old, ['a.txt']),
            $this->folder($temp, 'tabularr-tray-4123-ABCDEF01', $old, ['a.txt']),
            $this->folder($temp, 'tabularr-tray-4120-0a1b2c3d-copy', $old, ['a.txt']),
            $this->folder($temp, 'xtabularr-tray-4120-0a1b2c3d', $old, ['a.txt']),
            $this->folder($temp, 'tabularr-build', $old, ['a.txt']),
        ];
        $file = $temp . '/tabularr-tray-4122-0a1b2c3f';
        file_put_contents($file, 'a file, not a folder');
        touch($file, $old);

        self::assertSame(
            ['tabularr-tray-4120-0a1b2c3d', 'tabularr-tray-77-ffffffff'],
            TrayBuildFolders::removeStale($temp, self::NOW),
        );
        self::assertDirectoryDoesNotExist($left);
        self::assertDirectoryDoesNotExist($nested);
        self::assertFileExists($running . '/TabularrTray.exe');
        foreach ($others as $other) {
            self::assertFileExists($other . '/a.txt');
        }
        self::assertFileExists($file);
    }

    /** A temp folder that cannot be read removes nothing and fails nothing. */
    public function testAMissingTempFolderRemovesNothing(): void
    {
        self::assertSame([], TrayBuildFolders::removeStale($this->createTemporaryDirectory('tray-sweep') . '/missing', self::NOW));
    }

    /** A new folder has the name the removal looks for, so a build's own folder is one it would find. */
    public function testANewFolderHasTheNameTheRemovalLooksFor(): void
    {
        self::assertMatchesRegularExpression(TrayBuildFolders::NAME_PATTERN, basename(TrayBuildFolders::newPath('C:\Temp')));
    }

    /** The trait that builds the tray removes the stale folders before its build and names new ones by the class. */
    public function testEachTrayBuildRemovesStaleFoldersFirst(): void
    {
        $trait = (string) file_get_contents(dirname(__DIR__, 3) . '/tests/Support/Deployment/BuildsTrayProgram.php');

        self::assertStringContainsString('TrayBuildFolders::removeStale(sys_get_temp_dir(), time());', $trait);
        self::assertStringContainsString('self::$trayFolder = TrayBuildFolders::newPath(sys_get_temp_dir());', $trait);
        self::assertLessThan(
            strpos($trait, 'self::$trayFolder = TrayBuildFolders::newPath('),
            strpos($trait, 'TrayBuildFolders::removeStale('),
        );
    }

    /** @param list<string> $files */
    private function folder(string $parent, string $name, int $changed, array $files): string
    {
        $path = $parent . '/' . $name;
        mkdir($path);
        foreach ($files as $file) {
            file_put_contents($path . '/' . $file, 'x');
        }
        touch($path, $changed);

        return $path;
    }
}
