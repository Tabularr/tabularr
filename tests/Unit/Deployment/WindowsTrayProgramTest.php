<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Deployment\BuildsTrayProgram;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `TabularrTray.exe` as built: what Windows calls it, what it asks for, and what it reads and writes.
 */
#[ReadsFolders('deploy/windows/shell/tray')]
final class WindowsTrayProgramTest extends TestCase
{
    use BuildsTrayProgram;
    use CreatesTemporaryDirectories;

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /** Startup apps, Task Manager, the taskbar's list of icons, and a notification take these names. */
    public function testWindowsCallsTheProgramTabularr(): void
    {
        self::assertSame(
            'Tabularr|Tabularr|' . AppVersion::AUTHOR . '|0.1.0.4321|0.1.0.4321-beta',
            $this->trayCode('$v = (Get-Item $env:TRAY_PROGRAM).VersionInfo; $v.FileDescription, $v.ProductName, $v.CompanyName, $v.FileVersion, $v.ProductVersion -join "|"'),
        );
    }

    /** The program behind the sign-in shortcut of a Desktop install is in the same lists. */
    public function testWindowsCallsTheLauncherTabularrServer(): void
    {
        self::assertSame(
            'Tabularr Server|Tabularr|' . AppVersion::AUTHOR . '|0.1.0.4321|0.1.0.4321-beta',
            $this->trayCode('$v = (Get-Item ($env:TRAY_PROGRAM -replace "TabularrTray", "TabularrRun")).VersionInfo; $v.FileDescription, $v.ProductName, $v.CompanyName, $v.FileVersion, $v.ProductVersion -join "|"'),
        );
    }

    /**
     * The launcher is built for any processor, because ESET's real-time protection removed every
     * x64 build of it from 2026-12-02 and has removed none built for any processor.
     */
    public function testTheLauncherIsBuiltForAnyProcessor(): void
    {
        self::assertSame('MSIL', $this->trayCode(
            '[System.Reflection.AssemblyName]::GetAssemblyName(($env:TRAY_PROGRAM -replace "TabularrTray", "TabularrRun")).ProcessorArchitecture',
        ));
    }

    /**
     * The launcher runs the 64-bit PowerShell on a 64-bit Windows, which run-app.ps1 needs to see
     * the 64-bit registry and Program Files, and hands back its exit code, which Task Scheduler
     * records as the task's last result.
     */
    public function testTheLauncherRunsTheSixtyFourBitPowerShellAndReturnsItsExitCode(): void
    {
        $launcher = dirname($this->trayProgram()) . '\\TabularrRun.exe';
        $process = new Process([$launcher, '-NoProfile', '-NonInteractive', '-Command', 'exit (40 + [int][Environment]::Is64BitProcess)']);
        $process->setTimeout(120);
        $process->run();

        self::assertSame(41, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Ending the launcher, as Task Manager's End task does, ends the supervisor and every program it
     * started, so no server is left running with nothing to restart it. Here the supervisor is a
     * PowerShell that starts a long `ping`, as run-app.ps1 starts the server.
     */
    public function testEndingTheLauncherEndsTheSupervisorAndWhatItStarted(): void
    {
        $launcher = dirname($this->trayProgram()) . '\\TabularrRun.exe';
        $pids = $this->createTemporaryDirectory('launcher-job') . '\\pids.txt';
        // The pids are written under another name and renamed, so pids.txt appears only once it is
        // whole and closed. Read while Set-Content still wrote it, the file was refused with
        // "Resource temporarily unavailable" or held fewer than three lines, which a busy machine
        // made likely enough to fail landings.
        $process = new Process(
            [$launcher, '-NoProfile', '-NonInteractive', '-Command',
                '$c = Start-Process -FilePath ping.exe -ArgumentList "-n 120 127.0.0.1" -WindowStyle Hidden -PassThru; '
                . '$l = (Get-CimInstance Win32_Process -Filter "ProcessId=$PID").ParentProcessId; '
                . 'Set-Content -LiteralPath "$env:LAUNCHER_PIDS.tmp" -Value @($l, $PID, $c.Id); '
                . 'Move-Item -LiteralPath "$env:LAUNCHER_PIDS.tmp" -Destination $env:LAUNCHER_PIDS; Start-Sleep -Seconds 120'],
            null,
            ['LAUNCHER_PIDS' => $pids],
        );
        $process->start();
        $started = [];
        try {
            for ($wait = 0; $wait < 300 && count($started) < 3; $wait++) {
                usleep(100_000);
                $started = is_file($pids) ? array_values(array_filter(array_map('intval', file($pids) ?: []))) : [];
            }
            self::assertCount(3, $started, 'The supervisor never started its child.');
            $launcherPid = (int) array_shift($started);
            self::assertTrue(self::isRunning($launcherPid) && self::isRunning($started[0]) && self::isRunning($started[1]));

            // Only the launcher, as Task Manager ends it, and not its tree.
            exec('taskkill /F /PID ' . $launcherPid . ' 2>&1');
            $left = $started;
            for ($wait = 0; $wait < 100 && $left !== []; $wait++) {
                usleep(100_000);
                $left = array_values(array_filter($left, static fn(int $pid): bool => self::isRunning($pid)));
            }

            self::assertSame([], $left, 'A process the launcher started outlived it.');
        } finally {
            foreach ($started as $pid) {
                exec('taskkill /F /PID ' . $pid . ' 2>&1');
            }
            $process->stop(0);
        }
    }

    /**
     * A supervisor that exits by itself has stopped the server already, so what is left, such as a
     * player a person chose in Open With, stays open after the launcher ends.
     */
    public function testAProgramTheSupervisorLeftWhenItExitedByItselfStaysOpen(): void
    {
        $launcher = dirname($this->trayProgram()) . '\\TabularrRun.exe';
        $process = new Process([$launcher, '-NoProfile', '-NonInteractive', '-Command',
            '$c = Start-Process -FilePath ping.exe -ArgumentList "-n 60 127.0.0.1" -WindowStyle Hidden -PassThru; '
            . 'Write-Output $c.Id; exit 7']);
        $process->setTimeout(120);
        $process->run();
        $left = (int) trim($process->getOutput());

        try {
            self::assertSame(7, $process->getExitCode(), $process->getErrorOutput());
            self::assertGreaterThan(0, $left, $process->getOutput());
            usleep(500_000);
            self::assertTrue(self::isRunning($left), 'The launcher ended a program the supervisor left when it exited.');
        } finally {
            exec('taskkill /F /PID ' . $left . ' 2>&1');
        }
    }

    private static function isRunning(int $pid): bool
    {
        exec('tasklist /FI "PID eq ' . $pid . '" /NH /FO CSV 2>&1', $lines);

        return str_contains(implode("\n", $lines), '"' . $pid . '"');
    }

    /** The app id is the one the Start menu's shortcut declares, or Windows shows another program's name. */
    public function testItsAppIdIsTheWindows(): void
    {
        $config = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/desktop/tauri.conf.json'), true);
        self::assertIsArray($config);

        self::assertSame($config['identifier'], $this->trayCode(
            '$tray.GetType("Tabularr.Tray.Program").GetField("AppId", [System.Reflection.BindingFlags]"Static, NonPublic").GetRawConstantValue()',
        ));
    }

    /** The window starts a stopped server in both shapes, and a reboot or a sign-in only where that is set. */
    public function testAStopSaysEveryWayTheServerComesBack(): void
    {
        self::assertSame(
            "from this menu, by opening Tabularr, or at the next reboot\nfrom this menu, or by opening Tabularr",
            $this->trayCode('foreach ($byItself in $true, $false) { Invoke-Internal TrayIcon ComingBackText @([bool] $byItself, "at the next reboot") }'),
        );
    }

    /** It asks for no more rights than its user has, hosts no PowerShell, and reads no icon file. */
    public function testItAsksForNothingAndCarriesWhatItDraws(): void
    {
        $binary = (string) file_get_contents($this->trayProgram());
        self::assertStringContainsString('<requestedExecutionLevel level="asInvoker" uiAccess="false" />', $binary);
        self::assertStringContainsString('>true</dpiAware>', $binary);
        self::assertStringContainsString('Microsoft.Windows.Common-Controls', $binary);
        $subsystemVersion = (int) strpos($binary, "PE\0\0") + 24 + 48;
        self::assertSame(pack('v2', 6, 2), substr($binary, $subsystemVersion, 4), 'Windows draws an older frame for an older subsystem version.');

        self::assertSame(
            'mscorlib, System, System.Drawing, System.Runtime.Serialization, System.ServiceProcess, System.Windows.Forms, System.Xml',
            $this->trayCode('($tray.GetReferencedAssemblies() | ForEach-Object { $_.Name } | Sort-Object) -join ", "'),
        );

        $icons = array_map('basename', glob(dirname(__DIR__, 3) . '/deploy/windows/tray-icons/*.ico') ?: []);
        sort($icons);
        self::assertCount(26, $icons);
        self::assertSame($icons, explode("\n", $this->trayCode('$tray.GetManifestResourceNames() | Sort-Object')));
        self::assertSame('26', $this->trayCode(
            '@($tray.GetManifestResourceNames() | Where-Object { $name = $_ -replace "^tabularr-tray-|\.ico$"; '
            . '$icon = Invoke-Internal TrayIcon LoadIcon @($name); $icon.Handle -ne [System.Drawing.SystemIcons]::Application.Handle }).Count',
        ), 'Every icon that ships is one the program finds.');
    }

    public function testTheCommandLineIsReadAndAnythingElseRefused(): void
    {
        $root = $this->createTemporaryDirectory('tray-options');
        $lines = '';
        foreach (['', '--port=8080', '--port=8080 --log', '--data-dir=' . $root, '--port=', '--port=0', '--port=65536', '--port=+1', '--data-dir=', '-Port', '--focus'] as $line) {
            $arguments = $line === '' ? '@()' : "@('" . implode("','", explode(' ', $line)) . "')";
            $lines .= "\$a = @([string[]] {$arguments}, \$null); \$ok = Invoke-Internal Options TryParse \$a; \"{$line} \$ok\" + \$(if (\$ok) { ' ' + (Get-Port \$a[1]) })\n";
        }
        $result = $this->trayCode(
            'function Get-Port($options) { $flags = [System.Reflection.BindingFlags]"Instance, NonPublic"; "$($options.GetType().GetField("Port", $flags).GetValue($options)) $($options.GetType().GetField("Log", $flags).GetValue($options))" }' . "\n" . $lines,
        );

        $answers = explode("\n", $result);
        self::assertStringStartsWith('True ', $answers[0], 'With no arguments the icon starts.');
        self::assertSame([
            '--port=8080 True 8080 False',
            '--port=8080 --log True 8080 True',
            "--data-dir={$root} True 7676 False",
            '--port= False',
            '--port=0 False',
            '--port=65536 False',
            '--port=+1 False',
            '--data-dir= False',
            '-Port False',
            '--focus False',
        ], array_slice($answers, 1));
    }

    /** @return iterable<string, array{string|null, string}> */
    public static function configurations(): iterable
    {
        yield 'no file' => [null, '7676 False'];
        yield 'a port' => ['{"server.port": 1, "global_config": {"a": {"server.port": 2}, "server.port": 8080}}', '8080 True'];
        yield 'a port in quotes' => ['{"global_config": {"server.port": "8080"}}', '8080 True'];
        yield 'a byte order mark' => ["\xEF\xBB\xBF" . '{"global_config": {"server.port": 8080}}', '8080 True'];
        yield 'no port' => ['{"global_config": {"x y": 1}}', '7676 True'];
        yield 'not a port' => ['{"global_config": {"server.port": 65536}}', '7676 True'];
        yield 'a port that is an object' => ['{"global_config": {"server.port": {"a": 1}}}', '7676 True'];
        yield 'broken' => ['{"global_config": {"server.port": ', '7676 False'];
        yield 'longer than the limit' => ['{"global_config": {"server.port": 8080}}' . str_repeat(' ', 4 * 1024 * 1024), '7676 False'];
    }

    #[DataProvider('configurations')]
    public function testThePortIsTheConfiguredOneOrTheDefault(?string $config, string $port): void
    {
        $root = $this->createTemporaryDirectory('tray-port');
        if ($config !== null) {
            file_put_contents($root . '/config.json', $config);
        }

        self::assertSame($port, $this->trayCode('$known = $true; $port = [Tabularr.Tray.AppFiles]::ReadPort($env:ROOT, [ref] $known); "$port $known"', ['ROOT' => $root]));
    }

    /**
     * A person who reads that another program holds the port sets server.port to a free one while
     * the icon runs, and the Server starts there. The icon asks that port and moves to it once
     * Tabularr answers there, and only then, because a setting saved before a restart names a port
     * nothing serves yet.
     */
    public function testAPortSetWhileTheIconRunsIsFollowedOnceTabularrAnswersThere(): void
    {
        $this->trayProgram();
        $root = $this->createTemporaryDirectory('tray-port-setting');
        $old = $this->unusedPort();
        $setting = static fn(int $port) => file_put_contents($root . '/config.json', '{"global_config": {"server.port": ' . $port . '}}');
        $follow = "([Tabularr.Tray.AppProbe]::Follow([Tabularr.Tray.AppProbe]::new({$old}), \$env:ROOT)).Port";

        $setting($this->unusedPort());
        self::assertSame((string) $old, $this->trayCode($follow, ['ROOT' => $root]), 'A port nothing serves is not moved to.');

        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $new = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $setting($new);
        $process = $this->trayProcess($follow, ['ROOT' => $root]);
        $process->start();
        $client = stream_socket_accept($server, 30);
        self::assertIsResource($client);
        stream_set_timeout($client, 5);
        while (($line = fgets($client)) !== false && $line !== "\r\n") {
        }
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n\r\n{\"service\":\"tabularr\"}");
        stream_socket_shutdown($client, STREAM_SHUT_WR);
        $process->wait();
        fclose($client);
        fclose($server);

        self::assertSame((string) $new, trim($process->getOutput()), $process->getErrorOutput());
    }

    private function unusedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    /** A report is read while another program holds it, and the read keeps nobody from replacing it. */
    public function testTheStartupReportIsReadUnlessTheServerServedSince(): void
    {
        $root = $this->createTemporaryDirectory('tray-issue');
        mkdir($root . '/runtime/startup', recursive: true);
        $result = $this->trayCode(<<<'PS1'
            function Read-It([string] $what) { "${what}: [$([Tabularr.Tray.AppFiles]::ReadIssue($env:ROOT))]" }
            $report = "$env:ROOT\runtime\startup\startup-issue.txt"
            $served = "$env:ROOT\runtime\startup\served"
            Read-It 'none'
            Set-Content -LiteralPath $report -Encoding utf8 -Value 'Port 7676 is held.'
            Read-It 'a report'
            $held = [System.IO.File]::Open($report, 'Open', 'Read', 'ReadWrite, Delete')
            Read-It 'a report another program reads'
            $held.Dispose()
            $held = [System.IO.File]::Open($report, 'Open', 'Read', 'None')
            Read-It 'a report another program keeps'
            $held.Dispose()
            Set-Content -LiteralPath $served -Value 'now'
            (Get-Item $served).LastWriteTimeUtc = (Get-Item $report).LastWriteTimeUtc.AddSeconds(1)
            Read-It 'served since'
            (Get-Item $served).LastWriteTimeUtc = (Get-Item $report).LastWriteTimeUtc.AddSeconds(-1)
            Read-It 'served before'
            Set-Content -LiteralPath $report -Value ('x' * 8193)
            Read-It 'too long'
            PS1, ['ROOT' => $root]);

        self::assertSame(<<<'TEXT'
            none: []
            a report: [Port 7676 is held.]
            a report another program reads: [Port 7676 is held.]
            a report another program keeps: []
            served since: []
            served before: [Port 7676 is held.]
            too long: []
            TEXT, $result);
    }

    /** The intent is written beside its name and renamed, never through a file that is there. */
    public function testThePowerIntentIsTheSupervisorsFile(): void
    {
        $root = $this->createTemporaryDirectory('tray-intent');
        $result = $this->trayCode(<<<'PS1'
            function Write-It([string] $root, [string] $action) {
                try { [Tabularr.Tray.AppFiles]::WritePowerIntent($root, $action); 'written' } catch { "refused: $($_.Exception.InnerException.GetType().Name)" }
            }
            $intent = "$env:ROOT\runtime\power-intent"
            Write-It $env:ROOT 'shutdown'
            $lines = [System.IO.File]::ReadAllText($intent) -split "`n"
            "$($lines[0])|$($lines[1] -match '^\d{4}-\d\d-\d\dT.*Z$')|$($lines.Count)|$([System.IO.File]::ReadAllBytes($intent)[0])"
            $outside = "$env:ROOT\outside.txt"
            Set-Content -LiteralPath $outside -Value 'untouched'
            $temporary = "$intent.tray-$PID.tmp"
            cmd /c mklink /h "$temporary" "$outside" | Out-Null
            Write-It $env:ROOT 'restart'
            "$([System.IO.File]::ReadAllLines($intent)[0])|$(Get-Content $outside)|$(Test-Path $temporary)"
            $held = [System.IO.File]::Open($intent, 'Open', 'Read', 'Read')
            Write-It $env:ROOT 'shutdown'
            $held.Dispose()
            "$([System.IO.File]::ReadAllLines($intent)[0])|$(Test-Path $temporary)"
            Write-It "$env:ROOT\nowhere" 'shutdown'
            Test-Path "$env:ROOT\nowhere"
            PS1, ['ROOT' => $root]);

        self::assertSame(<<<'TEXT'
            written
            shutdown|True|3|115
            written
            restart|untouched|False
            refused: Win32Exception
            restart|False
            refused: DirectoryNotFoundException
            False
            TEXT, $result);
    }

    /** A shortcut Windows switched off is off, whatever the file says. */
    public function testAShortcutWindowsSwitchedOffReadsAsOff(): void
    {
        $result = $this->trayCode(<<<'PS1'
            $key = 'Software\TabularrTrayTest-' + $PID
            function Ask([string] $name) { Invoke-Internal SignIn SwitchedOff @($key, $name) }
            $answers = @("none: $(Ask 'Tabularr.lnk')")
            try {
                New-Item -Path "HKCU:\$key" -Force | Out-Null
                foreach ($first in 2, 3, 6, 7) {
                    New-ItemProperty -Path "HKCU:\$key" -Name 'Tabularr.lnk' -PropertyType Binary -Force -Value ([byte[]] ($first, 0, 0, 0, 1, 2, 3, 4, 5, 6, 7, 8)) | Out-Null
                    $answers += "${first}: $(Ask 'Tabularr.lnk')"
                }
                $answers += "another: $(Ask 'Tabularr Server.lnk')"
            } finally {
                Remove-Item -Path "HKCU:\$key" -Recurse -Force -ErrorAction SilentlyContinue
            }
            $answers -join ', '
            'desktop', 'service', 'none' | ForEach-Object { "[$(Invoke-Internal SignIn ShortcutName @([string] $_))]" }
            PS1);

        self::assertSame("none: False, 2: False, 3: True, 6: False, 7: True, another: False\n[Tabularr Server.lnk]\n[Tabularr.lnk]\n[]", $result);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function answers(): iterable
    {
        $page = static fn(string $status, string $body, string $headers = ''): string => "HTTP/1.1 {$status}\r\nContent-Length: " . strlen($body) . "\r\n{$headers}Connection: close\r\n\r\n{$body}";
        yield 'the app' => ['Answers', $page('200 OK', '{"status":"ok","service":"tabularr"}'), 'True'];
        yield 'the app waiting for a person' => ['Answers', $page('503 Service Unavailable', '{"service":"tabularr"}'), 'True'];
        yield 'another server' => ['Answers', $page('200 OK', '{"service":"other"}'), 'False'];
        yield 'another server that names it further in' => ['Answers', $page('200 OK', '{"a":{"service":"tabularr"}}'), 'False'];
        yield 'another server that names it inside' => ['Answers', $page('200 OK', '{"service":{"a":"tabularr"}}'), 'False'];
        yield 'no JSON' => ['Answers', $page('200 OK', '<html>tabularr</html>'), 'False'];
        yield 'another failure' => ['Answers', $page('500 Oops', '{"service":"tabularr"}'), 'False'];
        yield 'more than the app ever says' => ['Answers', $page('200 OK', '{"service":"tabularr"}' . str_repeat(' ', 70000)), 'False'];
        yield 'a server that accepts and says nothing' => ['Answers', '', 'False'];
        yield 'a task runs' => ['IsBusy', $page('200 OK', '{"task_running":true}'), 'True'];
        yield 'no task runs' => ['IsBusy', $page('200 OK', '{"task_running":false}'), 'False'];
        yield 'a sign-in page' => ['IsBusy', $page('302 Found', '', "Location: /login\r\n"), 'False'];
        yield 'an unavailable server cannot say' => ['IsBusy', $page('503 Service Unavailable', '{"task_running":true}'), 'False'];
    }

    #[DataProvider('answers')]
    public function testTheAppIsAskedAndAnythingElseIsNot(string $method, string $response, string $answer): void
    {
        $this->trayProgram();
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        $process = $this->trayProcess("([Tabularr.Tray.AppProbe]::new({$port})).{$method}()");
        $process->start();
        $client = stream_socket_accept($server, 200);
        self::assertIsResource($client);
        stream_set_timeout($client, 5);
        $request = '';
        while (!str_contains($request, "\r\n\r\n") && ($line = fgets($client)) !== false) {
            $request .= $line;
        }
        if ($response !== '') {
            @fwrite($client, $response);
            stream_socket_shutdown($client, STREAM_SHUT_WR);
        }
        $process->wait();
        fclose($client);
        fclose($server);

        self::assertStringStartsWith($method === 'Answers' ? 'GET /api/health ' : 'GET /ui/system/tray-activity ', $request);
        self::assertSame($answer, trim($process->getOutput()), $process->getErrorOutput());
    }

    /**
     * The sweep finds this install's icons alone, the program by its path and the script an earlier
     * version ran by the path behind -File.
     */
    public function testOnlyThisInstallsIconsAreClosed(): void
    {
        $result = $this->sweep(<<<'PS1'
            function Get-CimInstance { param($Class, $Filter, $ErrorAction)
                $tray = 'C:\App\deploy\windows\shell\TabularrTray.exe'
                $script = 'C:\App\deploy\windows\tabularr-tray.ps1'
                @{ ProcessId = 1; Name = 'TabularrTray.exe'; ExecutablePath = $tray.ToLower() }
                @{ ProcessId = 2; Name = 'TabularrTray.exe'; ExecutablePath = 'C:\Other\deploy\windows\shell\TabularrTray.exe' }
                @{ ProcessId = 3; Name = 'TabularrTray.exe'; ExecutablePath = $null }
                @{ ProcessId = 4; Name = 'powershell.exe'; CommandLine = "powershell.exe -NoProfile -WindowStyle Hidden -File `"$script`"" }
                @{ ProcessId = 5; Name = 'powershell.exe'; CommandLine = "powershell.exe -File $($script.Replace('\', '/'))" }
                @{ ProcessId = 6; Name = 'powershell.exe'; CommandLine = "powershell.exe -Command Get-Content $script" }
                @{ ProcessId = 7; Name = 'powershell.exe'; CommandLine = 'powershell.exe -File C:\Other\deploy\windows\tabularr-tray.ps1' }
                @{ ProcessId = 8; Name = 'powershell.exe'; CommandLine = $null }
            }
            Get-TabularrTrayIcons -AppRoot 'C:\App' | ForEach-Object { "$($_.Id) $($_.ExitEvent)" }
            PS1);

        self::assertSame(<<<'TEXT'
            1 Global\TabularrTrayIconExit-1
            4 Local\TabularrTrayIconExit-4
            5 Local\TabularrTrayIconExit-5
            TEXT, $result);
    }

    /** An icon is asked to close and given time, one without an event is ended, and neither takes a child. */
    public function testAnIconIsAskedBeforeItIsEnded(): void
    {
        $result = $this->sweep(<<<'PS1'
            $waits = '$e = [System.Threading.EventWaitHandle]::new($false, 1, "Global\TabularrTrayIconExit-$PID"); Write-Output ready; if ($e.WaitOne(300000)) { exit 7 }'
            function Start-Stand([string] $code) {
                $info = New-Object System.Diagnostics.ProcessStartInfo 'powershell.exe', ('-NoProfile -NonInteractive -EncodedCommand ' + [Convert]::ToBase64String([Text.Encoding]::Unicode.GetBytes($code)))
                $info.UseShellExecute = $false
                $info.RedirectStandardOutput = $true
                $info.CreateNoWindow = $true
                return [System.Diagnostics.Process]::Start($info)
            }
            $asked = Start-Stand $waits
            $deaf = Start-Stand 'Write-Output ready; $c = Start-Process ping.exe -ArgumentList "-n","600","127.0.0.1" -WindowStyle Hidden -PassThru; Write-Output $c.Id; Start-Sleep 600'
            $null = $asked.StandardOutput.ReadLine()
            $null = $deaf.StandardOutput.ReadLine()
            $child = [int] $deaf.StandardOutput.ReadLine()
            function Get-CimInstance { param($Class, $Filter, $ErrorAction)
                foreach ($process in $asked, $deaf) {
                    @{ ProcessId = $process.Id; Name = 'TabularrTray.exe'; ExecutablePath = 'C:\App\deploy\windows\shell\TabularrTray.exe' }
                }
            }
            $count = Stop-TabularrTrayIcons -AppRoot 'C:\App' 6>$null
            $null = $asked.WaitForExit(5000), $deaf.WaitForExit(5000)
            "closed $count, asked $($asked.ExitCode), ended $($deaf.HasExited -and $deaf.ExitCode -ne 7), child there $($null -ne (Get-Process -Id $child -ErrorAction SilentlyContinue))"
            Stop-Process -Id $child -Force -ErrorAction SilentlyContinue
            PS1);

        self::assertSame('closed 2, asked 7, ended True, child there True', $result);
    }

    /** Setup runs the sweep as a file, whose folder and install can have an apostrophe. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testTheSweepRunsAsAFileWhateverTheFoldersAreCalled(): void
    {
        $folder = $this->createTemporaryDirectory("tray O'Brien \u{2019}s");
        $install = $folder . "\\Bob's \u{2019}Tabularr";
        mkdir($install . '\\deploy\\windows\\shell', recursive: true);
        $program = $install . '\\deploy\\windows\\shell\\TabularrTray.exe';
        copy(getenv('SystemRoot') . '\\System32\\ping.exe', $program);
        copy(dirname(__DIR__, 3) . '/deploy/windows/stop-install-processes.ps1', $folder . '\\sweep.ps1');

        foreach ([['-IconsAlone'], []] as $flags) {
            $icon = proc_open([$program, '-n', '300', '127.0.0.1'], [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']], $pipes);
            self::assertIsResource($icon);
            $sweep = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $folder . '\\sweep.ps1', '-StopIn', $install, ...$flags]);
            $sweep->setTimeout(null);
            $sweep->run();
            $running = proc_get_status($icon)['running'];
            proc_terminate($icon);
            proc_close($icon);

            self::assertSame(0, $sweep->getExitCode(), $sweep->getErrorOutput());
            self::assertStringContainsString('tray icon (pid ', $sweep->getOutput());
            self::assertFalse($running, $sweep->getOutput() . $sweep->getErrorOutput());
        }
        unlink($program);
        unlink($folder . '\\sweep.ps1');

        $iss = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss');
        self::assertDoesNotMatchRegularExpression("/-Command[^\\n]*(?:\\n\\s+\\+[^\\n]*)*'{3}\\s*\\+/", $iss, 'No path stands in a text inside -Command.');
    }

    /** A window that was still opening starts its icon after the first pass closed the others. */
    public function testAnIconAWindowStartsMeanwhileIsClosedToo(): void
    {
        self::assertSame('tray 1, window 2, tray 3,', $this->sweep(<<<'PS1'
            $script:stopped = ''
            $script:window = $true
            $script:icon = 1
            function Start-Sleep { }
            function Get-Process { param($Id, $ErrorAction) return $null }
            function Stop-OneTabularrProcess { param($ProcessId, [switch] $Alone) $script:stopped += "window $ProcessId, "; $script:window = $false; $script:icon = 3 }
            function Get-TabularrTrayIcons { param($AppRoot, $LogPrefix) if ($script:icon) { @{ Id = $script:icon; ExitEvent = 'Local\none' }; $script:stopped += "tray $script:icon, "; $script:icon = 0 } }
            function Get-TabularrInstallProcesses { param($AppRoot, $LogPrefix) return @{ Supervisors = @(); Others = @(if ($script:window) { @{ ProcessId = 2 } }) } }
            Stop-TabularrInstallProcesses -AppRoot 'C:\App' 6>$null
            $script:stopped
            PS1));
    }

    /** An ask that takes longer than the icon can wait leaves the icon working, and so does one that fails. */
    public function testASlowAskHoldsUpNoClick(): void
    {
        $result = $this->trayCode(<<<'PS1'
            Add-Type -TypeDefinition @"
            using System; using System.Reflection; using System.Threading;
            public static class Ask {
                static MethodInfo within;
                static string Within(int milliseconds, string otherwise, Func<string> ask) {
                    return (string)within.Invoke(null, new object[] { milliseconds, otherwise, ask });
                }
                public static string All(Assembly tray) {
                    within = tray.GetType("Tabularr.Tray.Patience").GetMethod("Within").MakeGenericMethod(typeof(string));
                    System.Diagnostics.Stopwatch clock = System.Diagnostics.Stopwatch.StartNew();
                    string slow = Within(200, "late", delegate { Thread.Sleep(60000); return "slow"; });
                    string waited = clock.ElapsedMilliseconds < 30000 ? "soon" : "held up";
                    return slow + " " + waited + ", " + Within(30000, "late", delegate { return "at once"; })
                        + ", " + Within(30000, "refused", delegate { throw new InvalidOperationException(); });
                }
            }
            "@
            [Ask]::All($tray)
            PS1);
        self::assertSame('late soon, at once, refused', $result);

        $sources = dirname(__DIR__, 3) . '/deploy/windows/shell/tray/';
        $supervisor = (string) file_get_contents($sources . 'Supervisor.cs');
        self::assertMatchesRegularExpression('/Patience\.Within<Exception>\(ControlMilliseconds, null, delegate\s+\{\s+try\s+\{\s+using \(ServiceController/', $supervisor);
        self::assertSame(1, substr_count($supervisor, 'controller.Stop()') + substr_count($supervisor, 'controller.Start()') - 1);
        // A click never opens the report, which another account may hold open. The looking thread does.
        $icon = (string) file_get_contents($sources . 'TrayIcon.cs');
        self::assertSame(1, substr_count($icon, 'AppFiles.ReadIssue('));
        self::assertSame(1, substr_count($icon, 'Look(true)'));
        self::assertMatchesRegularExpression('/if \(whole\)\s+\{\s+latest\.Issue = AppFiles\.ReadIssue/', $icon);
    }

    /** A request for where the service is already going is as good as made, and any other refusal is told. */
    public function testARefusedRequestIsToldUnlessTheServiceIsOnItsWay(): void
    {
        $result = $this->trayCode(<<<'PS1'
            foreach ($case in @($false, 1062, 'Stopped'), @($false, 1061, 'StopPending'), @($false, 1061, 'StartPending'), @($false, 1053, 'Running'), @($false, 5, 'Running'), @($true, 1056, 'Running'), @($true, 1061, 'StopPending'), @($true, 1058, 'Stopped')) {
                $failure = [InvalidOperationException]::new('no', [ComponentModel.Win32Exception]::new($case[1]))
                "$(Invoke-Internal Supervisor Outcome @([bool] $case[0], [Exception] $failure, [string] $case[2]))"
            }
            Invoke-Internal TrayIcon FailureHeading @(,'stopped')
            PS1);

        self::assertSame(
            "Requested\nRequested\nFailed\nFailed\nDenied\nRequested\nFailed\nFailed\nTabularr Server could not be stopped",
            $result,
        );
    }

    /**
     * The tray's dialog wraps a paragraph itself, so a paragraph whose last line would hold one word
     * alone takes a word down from the line above when the two fit, and keeps a line of its own for
     * each path or command, which the report indents by four spaces.
     */
    public function testTheTraysDialogEndsNoParagraphWithAWordAlone(): void
    {
        $result = $this->trayCode(<<<'PS1'
            $measure = [Func[string, int]] { param([string] $text) $text.Length }
            function Wrap([string] $text, [int] $width) { (Invoke-Internal TrayDialog Wrap @($text, $width, $measure)) -join '|' }
            Wrap 'aaa bbb' 15
            Wrap 'aaa bbb ccc ddd eee' 15
            Wrap 'aaaaaa bbbbbb ccc' 13
            Wrap 'aa bb ccccccccccccc dddddd' 19
            Wrap 'aaaaaaaaaaaaaaaaaaaa bb' 10
            Wrap '  1. aaa bbb ccc ddd' 13
            $body = "Another program is using port 7676, so Tabularr cannot start:`r`n    C:\Tools\a & b\python.exe (pid 4242)`r`n`r`nTo start Tabularr, do one of these:`n- Close that program.`n  1. Restore the file."
            Invoke-Internal TrayDialog Parts @(,$body) | ForEach-Object { $_[0] + ':' + $_[1] }
            PS1);

        self::assertSame(<<<'TEXT'
            aaa bbb
            aaa bbb ccc|ddd eee
            aaaaaa bbbbbb|ccc
            aa bb ccccccccccccc|dddddd
            aaaaaaaaaaaaaaaaaaaa|bb
              1. aaa bbb|  ccc ddd
            text:Another program is using port 7676, so Tabularr cannot start:
            code:C:\Tools\a & b\python.exe (pid 4242)
            gap:
            text:To start Tabularr, do one of these:
            item:Close that program.
            text:  1. Restore the file.
            TEXT, $result);

        $sources = dirname(__DIR__, 3) . '/deploy/windows/shell/tray/';
        foreach ((array) glob($sources . '*.cs') as $source) {
            self::assertStringNotContainsString('MessageBox.Show(', (string) file_get_contents((string) $source), basename((string) $source) . ' draws a message box of its own.');
        }
        $icon = (string) file_get_contents($sources . 'TrayIcon.cs');
        self::assertSame(6, substr_count($icon, 'TrayDialog.Tell('), 'Every message of the tray is drawn by its own dialog.');
    }

    /** An account that has no part in an install is told so, and not that the install stopped partway. */
    public function testAnInstallOfAnotherAccountIsNotUnfinished(): void
    {
        $result = $this->trayCode(<<<'PS1'
            foreach ($shape in 'service', 'desktop', 'none', 'other') {
                $o = New-Object Tabularr.Tray.Observation
                $o.Shape = $shape
                "$shape $($o.CanControl) $($o.SetupIsUnfinished($true, 'stopped')) $($o.SetupIsUnfinished($true, 'running')) $($o.SetupIsUnfinished($false, 'stopped'))"
            }
            'SECURITY', 'SOFTWARE', 'SOFTWARE\no-such-key' | ForEach-Object { "$_ $(Invoke-Internal Supervisor KeyIsRefused @([string] $_))" }
            . $env:APP_PORT
            "$(Test-TabularrOfAnotherAccount -Key 'SECURITY' -TaskName '') $(Test-TabularrOfAnotherAccount -Key 'SOFTWARE' -TaskName 'Microsoft') $(Test-TabularrOfAnotherAccount -TaskName 'no-such-task')"
            PS1, ['APP_PORT' => dirname(__DIR__, 3) . '/deploy/windows/app-port.ps1']);

        self::assertSame(<<<'TEXT'
            service True False False False
            desktop True False False False
            none False True False False
            other False False False False
            SECURITY True
            SOFTWARE False
            SOFTWARE\no-such-key False
            True False False
            TEXT, $result);
    }

    /** Silence on a guessed port is no stopped server, where this account sees neither what runs it nor its port. */
    public function testAPortThisAccountCannotSeeIsNotAStoppedServer(): void
    {
        $root = $this->createTemporaryDirectory('start-port');
        $result = $this->trayCode(<<<'PS1'
            function Hidden([string] $name, [hashtable] $seen) {
                $o = New-Object Tabularr.Tray.Observation
                foreach ($key in $seen.Keys) { $o.$key = $seen[$key] }
                "${name}: $($o.PortIsHidden)"
            }
            $guess = @{ PortIsKnown = $false }
            Hidden 'another account' ($guess + @{ Shape = 'other' })
            Hidden 'another account, and it answers' ($guess + @{ Shape = 'other'; Answers = $true })
            Hidden 'another account, and the port is read' @{ Shape = 'other' }
            Hidden 'a service this account may not read' ($guess + @{ Shape = 'service' })
            Hidden 'a stopped service' ($guess + @{ Shape = 'service'; Service = 'Stopped' })
            Hidden 'its own task' ($guess + @{ Shape = 'desktop'; HasTask = $true })
            Hidden 'nothing registered' $guess
            . $env:APP_PORT
            function Ports { "$(Get-TabularrPort -DataDir $env:ROOT) $(Read-TabularrPort -DataDir $env:ROOT)" }
            Ports
            foreach ($json in '{', '{"global_config":{}}', '{"global_config":{"server.port":"8080"}}') {
                [System.IO.File]::WriteAllText("$env:ROOT\config.json", $json)
                Ports
            }
            PS1, ['APP_PORT' => dirname(__DIR__, 3) . '/deploy/windows/app-port.ps1', 'ROOT' => $root]);

        self::assertSame(<<<'TEXT'
            another account: True
            another account, and it answers: False
            another account, and the port is read: False
            a service this account may not read: True
            a stopped service: False
            its own task: False
            nothing registered: False
            7676 0
            7676 0
            7676 7676
            8080 8080
            TEXT, $result);

        $icon = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/shell/tray/TrayIcon.cs');
        self::assertMatchesRegularExpression('/if \(portIsHidden\)\s+\{\s+Draw\(stoppedIcon, "port unknown", "Port unknown"\);\s+return;\s+\}\s+switch \(now\)/', $icon);
    }

    private function sweep(string $lines): string
    {
        $sweep = dirname(__DIR__, 3) . '/deploy/windows/stop-install-processes.ps1';

        return $this->trayCode(". '{$sweep}'\n" . $lines);
    }
}
