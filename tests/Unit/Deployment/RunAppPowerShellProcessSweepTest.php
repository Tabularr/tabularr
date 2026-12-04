<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` stops this install's leftover processes with WMI stopped.
 *
 * It runs the two sweeps, the detached children's from `deploy/windows/app-processes.ps1` and the
 * orphaned server's cut out of the supervisor, under Windows PowerShell with `Get-CimInstance`
 * failing as it does without WMI. The processes
 * are copies of cmd.exe named as the app's, each waiting with the command line a sweep matches
 * or one it must leave alone.
 */
final class RunAppPowerShellProcessSweepTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    public function testWithoutWmiTheSweepsStillStopThisInstallsProcessesAndNoOthers(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $root = str_replace('/', '\\', $this->createTemporaryDirectory('run-app-ps1-sweep'));
        mkdir($root . '\\tools');
        $system = (string) getenv('SystemRoot') . '\\System32\\cmd.exe';
        copy($system, $root . '\\tools\\php.exe');
        copy($system, $root . '\\tools\\frankenphp.exe');
        copy(dirname(__DIR__, 3) . '/deploy/windows/app-processes.ps1', $root . '\\app-processes.ps1');
        $functions = ['Format-CommandArgument', 'Stop-OrphanedServer'];
        file_put_contents($root . '\\functions.ps1', implode("\n\n", array_map($this->functionSource(...), $functions)) . "\n");

        file_put_contents($root . '\\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            'function Write-Log([string] $message) { Add-Content -LiteralPath (Join-Path $PSScriptRoot "log.txt") -Value $message }',
            'function Get-CimInstance { throw "The RPC server is unavailable." }',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            '. (Join-Path $PSScriptRoot "app-processes.ps1")',
            '$appRoot = Join-Path $PSScriptRoot "app"',
            '$FrankenPhp = Join-Path $PSScriptRoot "tools\frankenphp.exe"',
            '$Caddyfile = Join-Path $PSScriptRoot "data root\runtime\Caddyfile"',
            'function Start-Waiting([string] $image, [string] $names) {',
            '    $arguments = "/d /c ping -n 60 127.0.0.1 >nul & rem $names"',
            '    return Start-Process -FilePath (Join-Path $PSScriptRoot "tools\$image") -ArgumentList $arguments -WindowStyle Hidden -PassThru',
            '}',
            '$runner = Start-Waiting "php.exe" ($appRoot + "/bin/background-runner.php")',
            '$otherPhp = Start-Waiting "php.exe" ((Join-Path $PSScriptRoot "other\bin") + "\background-runner.php")',
            '$server = Start-Waiting "frankenphp.exe" ("run --config " + (Format-CommandArgument $Caddyfile))',
            '$otherServer = Start-Waiting "frankenphp.exe" ("run --config " + (Format-CommandArgument (Join-Path $PSScriptRoot "other\Caddyfile")))',
            '[System.Threading.Thread]::Sleep(500)',
            'try {',
            '    Stop-OrphanedServer',
            '    Stop-DetachedChildren',
            '    $answers = @()',
            '    $runnerStopped = $runner.WaitForExit(5000)',
            '    $serverStopped = $server.WaitForExit(5000)',
            '    foreach ($watched in @(@("runner", $runnerStopped), @("other php", $otherPhp.HasExited), @("server", $serverStopped), @("other server", $otherServer.HasExited))) {',
            '        $answers += "$($watched[0]): " + $(if ($watched[1]) { "stopped" } else { "running" })',
            '    }',
            '    $answers += "pids: $($runner.Id) $($server.Id)"',
            '    Set-Content -LiteralPath (Join-Path $PSScriptRoot "answers.txt") -Value $answers',
            '} finally {',
            '    foreach ($process in @($runner, $otherPhp, $server, $otherServer)) { try { & (Join-Path $env:SystemRoot "System32\taskkill.exe") /PID $process.Id /T /F | Out-Null } catch { }; $null = $process.WaitForExit(5000) }',
            '}',
            '',
        ]));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $root . '\\probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        $answers = explode("\r\n", trim((string) file_get_contents($root . '\\answers.txt')));
        [$runnerPid, $serverPid] = explode(' ', substr((string) array_pop($answers), strlen('pids: ')));
        self::assertSame(['runner: stopped', 'other php: running', 'server: stopped', 'other server: running'], $answers);
        self::assertSame(
            "WMI did not list the processes, so they are read through the process API\r\n"
            . "clearing orphaned server from a previous run (pid {$serverPid})\r\n"
            . "stopping detached child (pid {$runnerPid})\r\n",
            file_get_contents($root . '\\log.txt'),
        );
    }

    /** A function's code from its declaration to the closing brace in column 0. */
    private function functionSource(string $name): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        self::assertIsString($source);
        $start = strpos($source, "\nfunction " . $name);
        self::assertIsInt($start, 'run-app.ps1 has no ' . $name . ' function.');
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start + 1, $end + 2 - $start - 1);
    }
}
