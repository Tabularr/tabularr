<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\Lifecycle\StopRecord;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A Windows service stop records itself before it ends the supervisor's tree.
 *
 * WinSW runs `deploy/windows/stop-service.ps1` as its stop hook, with the service's arguments
 * appended. The behavioral half stands a PowerShell process in for WinSW: it starts a supervisor
 * with a child of its own, then runs the script the way WinSW does. The record has to be
 * readable by {@see StopRecord}, and both processes have to be gone while the stand-in survives.
 */
final class WindowsServiceStopTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/windows/stop-service.ps1';
    private const string MANIFEST = 'deploy/windows/tabularr.xml';

    /** With WMI running and with it stopped, the supervisor's tree ends and another program's does not. */
    #[TestWith([true], 'WMI running')]
    #[TestWith([false], 'WMI stopped')]
    public function testTheStopRecordsItselfAndEndsTheSupervisorAndItsChildren(bool $wmi): void
    {
        $this->requireWindows();

        $before = time();
        [$output, $dir] = $this->stop($wmi, [
            // Another program of the account, with a child, which the wrapper did not start.
            'Copy-Item (Join-Path $env:SystemRoot "System32\cmd.exe") (Join-Path $PSScriptRoot "php.exe")',
            '$other = Start-Detached "another program"',
        ], [
            '"other alive: $(-not $other.HasExited)"',
            'if (-not $other.HasExited) { & taskkill.exe /PID $other.Id /T /F | Out-Null }',
        ]);

        self::assertStringContainsString('stop exit 0', $output);
        self::assertStringContainsString('supervisor alive: False', $output, 'The stop leaves the supervisor running, and WinSW waits for it without a limit.');
        self::assertStringContainsString('child alive: False', $output, 'The stop leaves the supervisor\'s child running, holding the port.');
        self::assertStringContainsString('other alive: True', $output, 'The stop ended a process it did not start.');

        self::assertFileDoesNotExist($dir . '/runtime/startup/startup-issue.txt', 'A stopped service still says that it waits for its port.');

        $recorded = new StopRecord($dir . '/runtime/' . StopRecord::FILE_NAME)->requestedAt();
        self::assertNotNull($recorded, 'The stop wrote no record the orphan sweep can read.');
        self::assertGreaterThanOrEqual($before - 1, $recorded);
        self::assertLessThanOrEqual(time() + 1, $recorded);
    }

    /** With no list of the processes at all, the supervisor its lock names still ends. */
    public function testWithoutAnyProcessListTheSupervisorStillEnds(): void
    {
        $this->requireWindows();

        [$output] = $this->stop(false, [
            'Add-Content -LiteralPath (Join-Path $PSScriptRoot "app\deploy\windows\app-processes.ps1") -Value "function Get-ProcessParents { throw `"no list`" }"',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "runtime\supervisor.lock") -Value "$($supervisor.Id) $($supervisor.StartTime.ToUniversalTime().Ticks)" -NoNewline -Encoding ascii',
        ], []);

        self::assertStringContainsString('stop exit 0', $output);
        self::assertStringContainsString('supervisor alive: False', $output, 'WinSW waits for the supervisor without a limit.');
    }

    /** A WMI that hangs is given up on, and not asked again at every list of the same stop. */
    public function testEveryProcessListHasATimeLimit(): void
    {
        $script = $this->read('deploy/windows/app-processes.ps1');

        self::assertSame(1, substr_count($script, 'Get-CimInstance @arguments'));
        self::assertStringContainsString('OperationTimeoutSec = $wmiTimeoutSeconds', $script);
        self::assertStringNotContainsString('taskkill.exe', $script, 'taskkill asks WMI too, and goes by the process id alone.');
        self::assertStringNotContainsString('Get-CimInstance', $this->read(self::SCRIPT));
    }

    /** A process the supervisor started and whose own parent has ended is this install's by its script. */
    #[TestWith([true], 'WMI running')]
    #[TestWith([false], 'WMI stopped')]
    public function testADetachedProcessOfTheInstallEndsWithTheStopAndAnotherInstallsDoesNot(bool $wmi): void
    {
        $this->requireWindows();

        [$output] = $this->stop($wmi, [
            'Copy-Item (Join-Path $env:SystemRoot "System32\cmd.exe") (Join-Path $PSScriptRoot "php.exe")',
            '$worker = Start-Detached ($PSScriptRoot + "\app/bin/task-worker.php")',
            '$elsewhere = Start-Detached ($PSScriptRoot + "\app2/bin/task-worker.php")',
        ], [
            '"worker alive: $(-not $worker.WaitForExit(10000))"',
            '"elsewhere alive: $(-not $elsewhere.HasExited)"',
            'foreach ($process in $worker, $elsewhere) { if (-not $process.HasExited) { & taskkill.exe /PID $process.Id /T /F | Out-Null } }',
        ]);

        self::assertStringContainsString('worker alive: False', $output);
        self::assertStringContainsString('elsewhere alive: True', $output);
    }

    /**
     * A task worker of the install is asked to write the results its run holds before the stop
     * ends it, as SIGTERM asks a worker on Linux, with a Ctrl+Break of the hidden console it runs
     * in. Without the ask the worker was ended at once and the results it held were lost.
     */
    public function testATaskWorkerWritesWhatItHoldsBeforeTheStopEndsIt(): void
    {
        $this->requireWindows();
        $helper = explode("\n", $this->read('bin/windows/console-stop.php'));

        [$output] = $this->stop(true, [
            '$worker = Start-Process -FilePath "' . PHP_BINARY . '" -ArgumentList "`"$PSScriptRoot\app\bin\task-worker.php`" `"$PSScriptRoot\asked.txt`"" -WindowStyle Hidden -PassThru',
            '$null = $worker.Handle',
            'for ($i = 0; $i -lt 150 -and -not (Test-Path "$PSScriptRoot\asked.txt.ready"); $i++) { Start-Sleep -Milliseconds 100 }',
        ], [
            '"worker alive: $(-not $worker.WaitForExit(10000))"',
            '"asked: $(Test-Path "$PSScriptRoot\asked.txt")"',
            'if (-not $worker.HasExited) { $worker.Kill() }',
        ], [
            'app\bin\windows\console-stop.php' => $helper,
            'app\bin\task-worker.php' => [
                '<?php',
                'sapi_windows_set_ctrl_handler(static function (int $event) use ($argv): void { file_put_contents($argv[1], "asked"); exit(0); });',
                'file_put_contents($argv[1] . ".ready", "1");',
                'for ($i = 0; $i < 600; $i++) { usleep(100000); }',
            ],
        ]);

        self::assertStringContainsString('asked: True', $output, 'The stop ended the worker before it wrote what it held.');
        self::assertStringContainsString('worker alive: False', $output);
    }

    /**
     * A start finds no log of the stopped service open, because WinSW would crash on it. The stop
     * waits for the copy of the output to end, and not without a limit.
     */
    public function testTheStopWaitsUntilTheServicesLogsAreClosed(): void
    {
        $this->requireWindows();

        [$output] = $this->stop(true, [
            'New-Item -ItemType Directory -Path (Join-Path $PSScriptRoot "logs") -Force | Out-Null',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "logs\tabularr.out.log") -Value "a line"',
            '$copier = Start-Process powershell.exe -ArgumentList "-NoProfile", "-NonInteractive", "-File", "`"$PSScriptRoot\copier.ps1`"" -PassThru -WindowStyle Hidden',
            'for ($i = 0; $i -lt 300 -and -not (Test-Path (Join-Path $PSScriptRoot "copying")); $i++) { Start-Sleep -Milliseconds 200 }',
        ], [
            '$opened = try { [IO.File]::Open((Join-Path $PSScriptRoot "logs\tabularr.out.log"), "Append", "Write", "Read").Dispose(); $true } catch { $false }',
            '"opened: $opened"',
        ], [
            // Ends three seconds after the supervisor has, as the WinSW that reads its output does.
            'copier.ps1' => [
                '$log = [IO.File]::Open((Join-Path $PSScriptRoot "logs\tabularr.out.log"), "Append", "Write", "Read")',
                'Set-Content -LiteralPath (Join-Path $PSScriptRoot "copying") -Value 1',
                'for ($i = 0; $i -lt 300 -and -not (Test-Path (Join-Path $PSScriptRoot "runtime\stop-requested")); $i++) { Start-Sleep -Milliseconds 100 }',
                'Start-Sleep -Seconds 3',
                '$log.Dispose()',
            ],
        ]);

        self::assertStringContainsString('opened: True', $output);
        self::assertMatchesRegularExpression('/\n\$logReleaseSeconds = \d+\n/', $this->read(self::SCRIPT));
    }

    /** A supervisor that refused to start asked for this stop itself, and its reason is why the service is down. */
    public function testTheReasonOfARefusedStartStaysAndEveryOtherReportGoes(): void
    {
        $this->requireWindows();

        $reports = [
            'Tabularr cannot use its data folder, so it was not started.',
            "Another program is using port 7676, so Tabularr cannot start.\r\n  Tabularr Server is waiting, and starts by itself once the port is free.",
            'Tabularr could not start after 5 attempts. The reason is in C:\ProgramData\Tabularr\logs\tabularr.server.err.log.',
        ];
        $left = [];
        foreach ([true, false, false] as $at => $refused) {
            [, $dir] = $this->stop(true, [
                'Set-Content -LiteralPath (Join-Path $PSScriptRoot "runtime\startup\startup-issue.txt") -Value "' . str_replace("\r\n", '`r`n', $reports[$at]) . '"',
                $refused ? 'Set-Content -LiteralPath (Join-Path $PSScriptRoot "runtime\refused-start") -Value "refused"' : '',
            ], []);
            $left[] = is_file($dir . '/runtime/startup/startup-issue.txt');
            self::assertFileDoesNotExist($dir . '/runtime/refused-start', 'The record is for one stop.');
        }

        self::assertSame([true, false, false], $left);
        self::assertStringContainsString(
            "try { Set-Content -LiteralPath \$refusedStartFile -Value \$reason -Encoding utf8 -ErrorAction Stop } catch { }\n    Stop-DetachedChildren\n    Exit-StayingDown 78",
            $this->read('deploy/run-app.ps1'),
        );
        self::assertStringContainsString("\nRemove-Item -LiteralPath \$refusedStartFile -Force -ErrorAction SilentlyContinue\n", $this->read('deploy/run-app.ps1'), 'A start leaves no earlier refusal behind.');
    }

    /** A report another account holds open cannot be removed, so no reader shows it any more. */
    public function testAReportHeldOpenIsNoLongerRead(): void
    {
        $this->requireWindows();

        $dir = $this->createTemporaryDirectory('windows-service-stop-held');
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. "' . $this->path('deploy/windows/startup-issue.ps1') . '"',
            '$null = Write-StartupIssue $PSScriptRoot "Port 7676 is already in use."',
            '[System.Threading.Thread]::Sleep(50)',
            '$held = [System.IO.File]::Open((Get-StartupIssuePath $PSScriptRoot), "Open", "Read", "Read")',
            'try { Clear-StoppedStartupIssue $PSScriptRoot; "there: $(Test-Path -LiteralPath (Get-StartupIssuePath $PSScriptRoot)), read: [$(Read-StartupIssue $PSScriptRoot)]" } finally { $held.Dispose() }',
            'Clear-StoppedStartupIssue $PSScriptRoot',
            '"there: $(Test-Path -LiteralPath (Get-StartupIssuePath $PSScriptRoot))"',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '/probe.ps1']);
        $process->setTimeout(null);
        $process->run();

        self::assertSame("there: True, read: []\r\nthere: False\r\n", $process->getOutput(), $process->getErrorOutput());
    }

    /**
     * Runs a copy of the script the way WinSW does, under a stand-in wrapper that started a
     * supervisor with a child of its own.
     *
     * @param list<string> $before run in the wrapper before the stop
     * @param list<string> $after run in the wrapper after it
     * @param array<string, list<string>> $files more scripts beside the wrapper
     * @return array{string, string} the wrapper's output and its folder, which is the data root
     */
    private function stop(bool $wmi, array $before, array $after, array $files = []): array
    {
        $dir = str_replace('/', '\\', $this->createTemporaryDirectory('windows-service-stop'));
        mkdir($dir . '\\app\\deploy\\windows', 0777, true);
        foreach (['startup-issue.ps1', 'app-processes.ps1'] as $script) {
            $source = $this->read('deploy/windows/' . $script);
            if ($script === 'app-processes.ps1' && !$wmi) {
                $source = "function Get-CimInstance { throw 'Cannot connect to CIM server.' }\n" . $source;
            }
            file_put_contents($dir . '\\app\\deploy\\windows\\' . $script, $source);
        }
        copy($this->path(self::SCRIPT), $dir . '\\app\\deploy\\windows\\stop-service.ps1');

        // A PID file appears by rename, so the wrapper never opens it while it is being written.
        // The rename holds it open with delete access for a moment after, which Get-Content does
        // not share, so the wrapper reads it as the app reads a renamed file.
        // The wrapper holds a handle on each process and waits on it, because Get-Process still
        // lists a process that has exited while Windows tears it down, and a PID can be reused.
        file_put_contents($dir . '\\supervisor.ps1', implode("\n", [
            '$child = Start-Process powershell.exe -ArgumentList "-NoProfile", "-NonInteractive", "-Command", "Start-Sleep -Seconds 120" -PassThru -NoNewWindow',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "child.pid.tmp") -Value $child.Id',
            'Move-Item -LiteralPath (Join-Path $PSScriptRoot "child.pid.tmp") -Destination (Join-Path $PSScriptRoot "child.pid")',
            'Start-Sleep -Seconds 120',
            '',
        ]));
        foreach ($files as $name => $lines) {
            if (!is_dir(dirname($dir . '\\' . $name))) {
                mkdir(dirname($dir . '\\' . $name), 0777, true);
            }
            file_put_contents($dir . '\\' . $name, implode("\n", $lines) . "\n");
        }
        file_put_contents($dir . '\\launcher.ps1', implode("\n", [
            'param([string] $Names, [string] $PidFile)',
            '$p = Start-Process -FilePath (Join-Path $PSScriptRoot "php.exe") -ArgumentList "/d /c ping -n 90 127.0.0.1 >nul & rem $Names" -WindowStyle Hidden -PassThru',
            'Set-Content -LiteralPath $PidFile -Value $p.Id',
            '',
        ]));
        file_put_contents($dir . '\\wrapper.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. (Join-Path $PSScriptRoot "app\deploy\windows\startup-issue.ps1")',
            // Starts a process whose own parent has ended.
            'function Start-Detached([string] $names) {',
            '    $pidFile = Join-Path $PSScriptRoot ([guid]::NewGuid().ToString("N"))',
            '    & powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot "launcher.ps1") -Names $names -PidFile $pidFile',
            '    $process = Get-Process -Id ([int] (Read-SharedText $pidFile).Trim())',
            '    $null = $process.Handle',
            '    return $process',
            '}',
            '$supervisor = Start-Process powershell.exe -ArgumentList "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", "`"$PSScriptRoot\supervisor.ps1`"" -PassThru -WindowStyle Hidden',
            '$pidFile = Join-Path $PSScriptRoot "child.pid"',
            'for ($i = 0; $i -lt 300 -and -not (Test-Path $pidFile); $i++) { Start-Sleep -Milliseconds 200 }',
            '$child = Get-Process -Id ([int] (Read-SharedText $pidFile).Trim())',
            '$null = $child.Handle',
            ...$before,
            '$started = Get-Date',
            '& powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File (Join-Path $PSScriptRoot "app\deploy\windows\stop-service.ps1") -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "C:\Program Files\Tabularr\deploy\run-app.ps1" -FrankenPhp "C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe" -DataDir "$PSScriptRoot" -InstallShape service',
            '"stop exit $LASTEXITCODE after {0:N1} s" -f ((Get-Date) - $started).TotalSeconds',
            '"supervisor alive: $(-not $supervisor.WaitForExit(30000))"',
            '"child alive: $(-not $child.WaitForExit(30000))"',
            ...$after,
            'foreach ($process in $supervisor, $child) { if (-not $process.HasExited) { $process.Kill() } }',
            '',
        ]));

        mkdir($dir . '\\runtime\\startup', 0777, true);
        file_put_contents(
            $dir . '\\runtime\\startup\\startup-issue.txt',
            "Port 7676 is already in use, so this app cannot start.\r\n  Tabularr Server is waiting, and starts by itself once the port is free.\r\n",
        );

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $dir . '\\wrapper.ps1',
        ]);
        $process->setTimeout(null);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();
        self::assertSame(0, $process->getExitCode(), $output);

        return [$output, $dir];
    }

    private function requireWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('stop-service.ps1 runs under Windows PowerShell.');
        }
    }

    /** WinSW runs the script through the service's own executable, and nothing undoes the hook. */
    public function testTheServiceManifestRunsTheStopScript(): void
    {
        $manifest = $this->read(self::MANIFEST);

        self::assertStringContainsString(
            '<stoparguments>-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "{{APP_ROOT}}\deploy\windows\stop-service.ps1"</stoparguments>',
            $manifest,
        );
        self::assertStringContainsString('<executable>powershell.exe</executable>', $manifest);
        self::assertDoesNotMatchRegularExpression('/^\s*<stopexecutable>/m', $manifest, 'The hook runs through <executable>, which is powershell.exe.');
        self::assertDoesNotMatchRegularExpression('/^\s*<(?:stoptimeout|stopparentprocessfirst)>/m', $manifest, 'Neither applies while the hook is set, so either would mislead.');
    }

    /** The record comes first, because ending the tree ends the task workers the record speaks for. */
    public function testTheScriptWritesTheRecordBeforeItEndsAnything(): void
    {
        $script = $this->read(self::SCRIPT);

        self::assertDoesNotMatchRegularExpression('/^\s*(\[CmdletBinding\(\)\]\s*)?param\s*\(/mi', $script, 'A parameter block refuses the arguments WinSW appends, and the script never runs.');
        self::assertStringContainsString("(Join-Path \$runtime '" . StopRecord::FILE_NAME . "')", $script);
        self::assertStringContainsString("[DateTime]::UtcNow.ToString(\"yyyy-MM-dd'T'HH:mm:ss'Z'\", [Globalization.CultureInfo]::InvariantCulture)", $script);
        $record = strpos($script, "\nWrite-StopRecord \$dataRoot\n");
        $tree = strpos($script, '$tree = Get-SupervisorTree (Get-ProcessParents) $ended');
        self::assertIsInt($record);
        self::assertIsInt($tree);
        self::assertLessThan($tree, $record);
    }

    private function path(string $relative): string
    {
        return str_replace('/', '\\', dirname(__DIR__, 3) . '/' . $relative);
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
