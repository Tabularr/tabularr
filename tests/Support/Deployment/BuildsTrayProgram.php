<?php

declare(strict_types=1);

namespace Tests\Support\Deployment;

use Symfony\Component\Process\Process;

/**
 * `TabularrTray.exe`, built by the shipped build script and loaded into Windows PowerShell, so a
 * test asks the program's own classes. The program itself is never started, because its icon would
 * show on the desktop of whoever runs the tests. It builds into a folder {@see TrayBuildFolders}
 * names, after it removes the ones a killed test process left.
 */
trait BuildsTrayProgram
{
    private static string $trayFolder = '';

    /** The built program's path. */
    private function trayProgram(): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The tray is a Windows program.');
        }
        if (self::$trayFolder === '') {
            // A killed test process never reaches tearDownAfterClass(), so its folder stays.
            TrayBuildFolders::removeStale(sys_get_temp_dir(), time());
            self::$trayFolder = TrayBuildFolders::newPath(sys_get_temp_dir());
            $process = new Process([
                'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
                '-File', dirname(__DIR__, 3) . '/deploy/windows/shell/build-shell.ps1',
                '-SkipWindow', '-Version', '0.1.0.4321-beta', '-OutputDir', self::$trayFolder,
            ]);
            $process->setTimeout(240);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        }

        return self::$trayFolder . '\\TabularrTray.exe';
    }

    /**
     * Runs PowerShell lines with the program loaded, and returns what they printed.
     *
     * `Invoke-Internal` calls a static method of a class the program keeps to itself.
     *
     * @param array<string, string> $environment
     */
    private function trayCode(string $lines, array $environment = []): string
    {
        $process = $this->trayProcess($lines, $environment);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return trim(str_replace("\r", '', $process->getOutput()));
    }

    /** @param array<string, string> $environment */
    private function trayProcess(string $lines, array $environment = []): Process
    {
        $script = self::$trayFolder === '' ? dirname($this->trayProgram()) : self::$trayFolder;
        $script .= '\\probe-' . bin2hex(random_bytes(4)) . '.ps1';
        file_put_contents($script, implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$tray = [System.Reflection.Assembly]::LoadFrom($env:TRAY_PROGRAM)',
            'function Invoke-Internal([string] $Class, [string] $Method, [object[]] $Arguments) {',
            '    $type = $tray.GetType("Tabularr.Tray.$Class", $true)',
            '    return $type.GetMethod($Method, [System.Reflection.BindingFlags]"Static, NonPublic, Public").Invoke($null, $Arguments)',
            '}',
            $lines,
        ]));
        $process = new Process(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script],
            null,
            ['TRAY_PROGRAM' => $this->trayProgram()] + $environment,
        );
        $process->setTimeout(240);

        return $process;
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$trayFolder === '' ? [] : (glob(self::$trayFolder . '\\*') ?: []) as $file) {
            unlink($file);
        }
        if (self::$trayFolder !== '') {
            rmdir(self::$trayFolder);
            self::$trayFolder = '';
        }
        parent::tearDownAfterClass();
    }
}
