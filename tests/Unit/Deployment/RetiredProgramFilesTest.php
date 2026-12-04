<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An update removes each file an earlier Setup installed that the new version does not ship, and
 * nothing else in the program folder.
 *
 * The behavioral half runs `deploy/windows/installer/retired-program-files.ps1` under Windows
 * PowerShell on a folder with an uninstall log it writes, in the format Inno Setup writes. The
 * wiring half reads the scripts that use it.
 */
final class RetiredProgramFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use CreatesDirectoryLinks;
    use RunsPowerShell;

    private const string HELPER = 'deploy/windows/installer/retired-program-files.ps1';

    protected function tearDown(): void
    {
        $this->removeDirectoryLinks();
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    public function testAnUpdateRemovesWhatItDoesNotShipAndLeavesWhatSetupDidNotInstall(): void
    {
        $app = $this->app();
        // Two versions installed files here, and the newer one shipped bin\run.php again.
        $this->install($app, ['bin\\run.php', 'bin\\scheduler.php', 'App\\Old\\Class.php', 'App\\Old\\Kept.php', 'help\\gone.html'], ['bin\\run.php', 'bin\\new.php']);
        $this->put($app, 'bin\\my-notes.txt');
        $this->put($app, 'App\\Old\\mine.php');
        $this->put($app, 'Caddyfile');
        $this->ship($app, ['bin\\run.php', 'bin\\new.php', 'App\\Old\\Kept.php']);

        self::assertSame('removed 3 program files this version does not ship', $this->remove($app));

        self::assertSame([
            'App\\Old\\Kept.php', 'App\\Old\\mine.php', 'Caddyfile', 'bin\\my-notes.txt', 'bin\\new.php', 'bin\\run.php',
            'deploy\\windows\\program-files.txt', 'unins000.dat',
        ], $this->files($app));
        self::assertDirectoryDoesNotExist($app . '\\help', 'A folder the removal leaves empty goes with its files.');
        self::assertSame('removed 0 program files this version does not ship', $this->remove($app), 'A second run finds nothing.');
    }

    public function testNothingOutsideTheProgramFolderIsRemoved(): void
    {
        $app = $this->app();
        $outside = $this->windowsSpelling($this->createTemporaryDirectory('retired-outside'));
        file_put_contents($outside . '\\shortcut.lnk', 'x');
        $this->writeLog($app, [
            $outside . '\\shortcut.lnk',
            $app . '\\bin\\..\\..\\' . basename($outside) . '\\shortcut.lnk',
            $app . '-beside\\file.php',
            $app . '\\unins000.exe',
        ]);
        $this->put($app, 'unins000.exe');
        $this->ship($app, []);

        self::assertSame('removed 0 program files this version does not ship', $this->remove($app));
        self::assertFileExists($outside . '\\shortcut.lnk');
        self::assertFileExists($app . '\\unins000.exe');
    }

    /** A folder a person turned into a link leads to files that are not the program's. */
    public function testNothingIsRemovedThroughALink(): void
    {
        $app = $this->app();
        $elsewhere = $this->windowsSpelling($this->createTemporaryDirectory('retired-link'));
        file_put_contents($elsewhere . '\\old.php', 'x');
        $this->createDirectoryLink('junction', $elsewhere, $app . '\\src');
        $this->writeLog($app, [$app . '\\src\\old.php']);
        $this->ship($app, []);

        self::assertSame('removed 0 program files this version does not ship', $this->remove($app));
        self::assertFileExists($elsewhere . '\\old.php');
    }

    /** A list cut short, or a log of another shape, removes nothing. */
    public function testAnUnreadableListOrLogRemovesNothing(): void
    {
        $app = $this->app();
        $this->install($app, ['bin\\run.php', 'bin\\scheduler.php']);
        $list = $app . '\\deploy\\windows\\program-files.txt';

        self::assertStringContainsString('no retired file was removed', $this->remove($app), 'no list');
        file_put_contents($list, "3\r\nbin\\run.php\r\n");
        self::assertStringContainsString('no retired file was removed', $this->remove($app), 'a list cut short');

        $this->ship($app, ['bin\\run.php']);
        $log = (string) file_get_contents($app . '\\unins000.dat');
        foreach (['another program' => str_repeat('x', 2000), 'cut short' => substr($log, 0, -40), 'damaged block' => substr_replace($log, "\xFF\xFF", 448, 2)] as $case => $contents) {
            file_put_contents($app . '\\unins000.dat', $contents);
            self::assertSame(
                'warning: unins000.dat cannot be read, so the files it names were left|removed 0 program files this version does not ship',
                $this->remove($app),
                $case,
            );
        }
        self::assertFileExists($app . '\\bin\\scheduler.php');
    }

    /** A file another program holds open is reported, and the others still go. */
    public function testAFileThatCannotBeRemovedIsReportedAndTheRestGo(): void
    {
        $app = $this->app();
        $this->install($app, ['bin\\held.php', 'bin\\old.php']);
        $this->ship($app, ['bin\\run.php']);
        chmod($app . '\\bin\\held.php', 0444);

        $output = $this->call("\$held = [System.IO.File]::Open('{$app}\\bin\\held.php', 'Open', 'Read', 'None'); "
            . "try { (Remove-TabularrRetiredFiles '{$app}') -join '|' } finally { \$held.Dispose() }");

        self::assertStringContainsString('warning: bin\\held.php is not part of this version and could not be removed', $output);
        self::assertStringContainsString('removed 1 program files', $output);
        self::assertFileExists($app . '\\bin\\held.php');
        self::assertFileDoesNotExist($app . '\\bin\\old.php');
        $readOnly = $this->call("[System.IO.File]::GetAttributes('{$app}\\bin\\held.php').HasFlag([System.IO.FileAttributes]::ReadOnly)");
        chmod($app . '\bin\held.php', 0644);
        self::assertSame('True', $readOnly, 'A file that stays keeps its attributes.');
    }

    /** The build lists the finished payload right before it compiles Setup, the list itself included. */
    public function testTheBuildListsEveryFileItShips(): void
    {
        $build = $this->read('deploy/windows/installer/build-installer.ps1');
        $listed = strpos($build, "[System.IO.File]::WriteAllLines((Join-Path \$programFilesRoot \$programFilesList)");
        $compiled = strpos($build, '& $Iscc ');
        self::assertIsInt($listed);
        self::assertIsInt($compiled);
        self::assertLessThan($compiled, $listed);
        self::assertGreaterThan((int) strrpos(substr($build, 0, $compiled), 'Copy-Item'), $listed, 'Nothing joins the payload after the list.');
        self::assertStringContainsString("\$programFilesList = 'deploy\\windows\\program-files.txt'", $build);
        self::assertStringContainsString("'retired-program-files.ps1') }", $build, 'The helper is in the payload.');
    }

    /** The list the build writes is the list the helper reads. */
    public function testTheHelperReadsTheListTheBuildWrites(): void
    {
        $app = $this->app();
        $this->install($app, ['bin\\run.php', 'bin\\old.php', 'src\\Été.php']);
        unlink($app . '\\bin\\old.php');
        $build = $this->read('deploy/windows/installer/build-installer.ps1');
        $found = preg_match('/^\$programFilesRoot = .*?^\[System\.IO\.File\]::WriteAllLines[^\n]*/ms', $build, $written);
        self::assertSame(1, $found);

        $this->call("\$stageDir = '{$app}'; " . strtr(preg_replace('/\|\s*\n\s*/', '| ', $written[0]) ?? '', ["\r\n" => '; ', "\n" => '; ']) . "; 'ok'");
        $this->put($app, 'bin\\old.php');

        self::assertSame('removed 1 program files this version does not ship', $this->remove($app));
        self::assertFileExists($app . '\\src\\Été.php');
        self::assertFileDoesNotExist($app . '\\bin\\old.php');
    }

    /** Every Setup run removes them before the new runtime starts, and one that cannot goes on. */
    public function testPostInstallRemovesThemBeforeAnythingOfTheNewVersionRuns(): void
    {
        $script = $this->read('deploy/windows/installer/post-install.ps1');
        $removed = strpos($script, 'foreach ($note in @(Remove-TabularrRetiredFiles $AppDir)) { Write-Log $note }');
        self::assertIsInt($removed);
        self::assertLessThan((int) strpos($script, '& $frankenPhp version'), $removed);
        self::assertGreaterThan((int) strpos($script, 'Start-Transcript'), $removed, 'install.log says what went.');
        self::assertStringContainsString("} catch {\n    Write-Log \"warning: the program files of an earlier version were not removed", $script);
    }

    /** One list by hand would miss the next file, and would remove a folder with what a person keeps in it. */
    public function testSetupNamesNoProgramFileToDelete(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        $start = (int) strpos($iss, "\n[InstallDelete]");
        $section = substr($iss, $start, (int) strpos($iss, "\n[UninstallDelete]") - $start);

        self::assertStringContainsString('{commonstartup}', $section);
        self::assertStringNotContainsString('{app}', $section);
    }

    private function app(): string
    {
        $app = $this->windowsSpelling($this->createTemporaryDirectory('retired-files')) . '\\Tabularr';
        mkdir($app . '\\deploy\\windows', 0777, true);

        return $app;
    }

    /**
     * Puts each version's files in place and writes the log their Setup runs leave.
     *
     * @param list<string> ...$versions
     */
    private function install(string $app, array ...$versions): void
    {
        $logged = [];
        foreach ($versions as $files) {
            foreach ($files as $file) {
                $this->put($app, $file);
                $logged[] = $app . '\\' . $file;
            }
        }
        $this->writeLog($app, $logged);
    }

    private function put(string $app, string $file): void
    {
        if (!is_dir(dirname($app . '\\' . $file))) {
            mkdir(dirname($app . '\\' . $file), 0777, true);
        }
        file_put_contents($app . '\\' . $file, 'x');
    }

    /** @param list<string> $files */
    private function ship(string $app, array $files): void
    {
        $files[] = 'deploy\\windows\\program-files.txt';
        file_put_contents($app . '\\deploy\\windows\\program-files.txt', count($files) . "\r\n" . implode("\r\n", $files) . "\r\n");
    }

    /**
     * An uninstall log: the header, and the records in blocks of 4096 bytes, as Inno Setup 6 writes
     * them. A record of another type lies between the files, as a run's start does.
     *
     * @param list<string> $paths
     */
    private function writeLog(string $app, array $paths): void
    {
        $records = '';
        foreach ($paths as $path) {
            $text = mb_convert_encoding($path, 'UTF-16LE', 'UTF-8');
            $records .= self::record(0x10, "\xFE" . pack('l', 0) . "\xFF")
                . self::record(0x82, "\xFE" . pack('l', -strlen($text)) . $text . str_repeat("\xFE" . pack('l', 0), 4) . "\xFF");
        }
        $blocks = '';
        foreach (str_split($records, 4096) as $block) {
            $blocks .= pack('VVV', strlen($block), ~strlen($block) & 0xFFFFFFFF, crc32($block)) . $block;
        }
        $header = str_pad('Inno Setup Uninstall Log (b) 64-bit', 64, "\0") . str_pad('{861B5BB2-6984-4D7A-81D9-9DE43CBCCFAF}', 128, "\0") . str_pad('Tabularr', 128, "\0")
            . pack('VVVV', 1054, 2 * count($paths), 448 + strlen($blocks), 0);
        file_put_contents($app . '\\unins000.dat', str_pad($header, 448, "\0") . $blocks);
    }

    private static function record(int $type, string $fields): string
    {
        return pack('vVV', $type, 0, strlen($fields)) . $fields;
    }

    private function remove(string $app): string
    {
        return $this->call("(Remove-TabularrRetiredFiles '{$app}') -join '|'");
    }

    /** @return list<string> every file below the folder, sorted */
    private function files(string $app): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[] = substr($this->windowsSpelling($file->getPathname()), strlen($app) + 1);
        }
        sort($files);

        return $files;
    }

    private function windowsSpelling(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    private function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($contents);

        return str_replace("\r\n", "\n", $contents);
    }

    private function call(string $expression): string
    {
        return $this->powerShell(self::HELPER, $expression);
    }
}
