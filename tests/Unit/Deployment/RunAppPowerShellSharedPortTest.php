<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` neither starts a server into a port another program holds nor keeps one
 * that came up beside another program's listener.
 *
 * The behavioral half runs the script's own functions under Windows PowerShell, cut out of the
 * file, with the listener table and the port checker stubbed. The wiring half reads where the
 * loop calls them.
 */
final class RunAppPowerShellSharedPortTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    public function testAListenerOfAnotherProcessOnThePortIsASharer(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-sharers');

        $this->runProbe($dir, ['Get-PortListeners', 'Get-PortSharers'], [
            'function Get-NetTCPConnection { [CmdletBinding()] param($LocalPort, $State) $script:asked += "$LocalPort $State"; return $script:table }',
            'function Test-PortListening([int] $portNumber) { return $true }',
            'function netstat.exe { throw "netstat is not asked while WMI answers" }',
            'function Get-Process { param($Id, $ErrorAction) if ($Id -eq 6872) { return [pscustomobject]@{ ProcessName = "powershell" } } throw "gone" }',
            '$script:asked = @()',
            '$answers = @()',
            '$script:table = @([pscustomobject]@{ OwningProcess = 2968; LocalAddress = "::" })',
            '$sharers = Get-PortSharers 7676 2968; $answers += "alone: " + ($sharers -join "; ") + " (" + $sharers.Count + ")"',
            '$script:table = @([pscustomobject]@{ OwningProcess = 2968; LocalAddress = "::" }, [pscustomobject]@{ OwningProcess = 6872; LocalAddress = "127.0.0.1" }, [pscustomobject]@{ OwningProcess = 6872; LocalAddress = "::1" })',
            '$sharers = Get-PortSharers 7676 2968; $answers += "beside: " + ($sharers -join "; ")',
            '$script:table = @([pscustomobject]@{ OwningProcess = 9999; LocalAddress = "127.0.0.1" })',
            '$sharers = Get-PortSharers 7676 2968; $answers += "in its place: " + ($sharers -join "; ")',
            '$answers += "asked: " + ($script:asked | Select-Object -Unique)',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "answers.txt") -Value $answers',
        ]);

        self::assertSame(
            "alone:  (0)\r\n"
            . "beside: powershell (pid 6872) on 127.0.0.1; powershell (pid 6872) on ::1\r\n"
            . "in its place: unknown (pid 9999) on 127.0.0.1\r\n"
            . "asked: 7676 Listen\r\n",
            file_get_contents($dir . '/answers.txt'),
        );
    }

    public function testWhenWmiCannotAnswerTheListenersAreReadFromNetstat(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-netstat');
        $header = '@("", "Active Connections", "", "  Proto  Local Address          Foreign Address        State           PID")';

        $this->runProbe($dir, ['Get-PortListeners', 'Get-PortSharers'], [
            'function Get-NetTCPConnection { [CmdletBinding()] param($LocalPort, $State) Write-Error -Message "Cannot connect to CIM server." -Category ResourceUnavailable }',
            'function Test-PortListening([int] $portNumber) { return $true }',
            'function Get-Process { param($Id, $ErrorAction) if ($Id -eq 6872) { return [pscustomobject]@{ ProcessName = "powershell" } } throw "gone" }',
            'function netstat.exe { $script:netstatAsked += "$args"; $global:LASTEXITCODE = 0; $script:netstat }',
            '$script:netstatAsked = @()',
            '$answers = @()',
            '$script:netstat = ' . $header . ' + @(',
            '    "  TCP    0.0.0.0:135            0.0.0.0:0              LISTENING       1936",',
            '    "  TCP    0.0.0.0:7676           0.0.0.0:0              LISTENING       2968",',
            '    "  TCP    127.0.0.1:7676         0.0.0.0:0              WARTEND         6872",',
            '    "  TCP    0.0.0.0:17676          0.0.0.0:0              LISTENING       5555",',
            '    "  TCP    127.0.0.1:7676         127.0.0.1:51000        ESTABLISHED     2968",',
            '    "  TCP    [::]:7676              [::]:0                 EN ESCUCHA      2968",',
            '    "  TCP    [::1]:7676             [::]:0                 LISTENING       6872",',
            '    "  UDP    0.0.0.0:7676           *:*                                    7777")',
            '$listeners = Get-PortListeners 7676',
            '$answers += "listeners: " + (($listeners | ForEach-Object { "$($_.OwningProcess) on $($_.LocalAddress)" }) -join "; ")',
            '$sharers = Get-PortSharers 7676 2968; $answers += "beside: " + ($sharers -join "; ")',
            '$script:netstat = ' . $header . ' + @("  TCP    0.0.0.0:7676           0.0.0.0:0              LISTENING       2968")',
            '$sharers = Get-PortSharers 7676 2968; $answers += "alone: " + ($sharers -join "; ") + " (" + $sharers.Count + ")"',
            '$answers += "asked: " + ($script:netstatAsked | Select-Object -Unique)',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "answers.txt") -Value $answers',
        ]);

        self::assertSame(
            "listeners: 2968 on 0.0.0.0; 6872 on 127.0.0.1; 2968 on ::; 6872 on ::1\r\n"
            . "beside: powershell (pid 6872) on 127.0.0.1; powershell (pid 6872) on ::1\r\n"
            . "alone:  (0)\r\n"
            . "asked: -ano\r\n",
            file_get_contents($dir . '/answers.txt'),
        );
    }

    public function testNoAnswerFromWmiOrNetstatIsNoListOfListeners(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-no-reader');

        $this->runProbe($dir, ['Get-PortListeners', 'Get-PortSharers'], [
            'function Get-NetTCPConnection { [CmdletBinding()] param($LocalPort, $State) if ($script:cim -eq "fails") { Write-Error -Message "Cannot connect to CIM server." -Category ResourceUnavailable } elseif ($script:cim -eq "throws") { throw "The CIM session broke." } else { Write-Error -Message "No MSFT_NetTCPConnection objects found" -Category ObjectNotFound } }',
            'function Test-PortListening([int] $portNumber) { return $script:listening }',
            'function netstat.exe { $script:netstatAsked++; $global:LASTEXITCODE = $script:netstatExit; if ($script:netstatThrows) { throw "netstat is gone" }; "  TCP    0.0.0.0:135            0.0.0.0:0              LISTENING       1936" }',
            'function Get-Process { param($Id, $ErrorAction) throw "gone" }',
            '$script:answers = @()',
            'function Show([string] $case) { $script:netstatAsked = 0; $sharers = Get-PortSharers 7676 2968; $what = if ($null -eq $sharers) { "unknown" } else { "$($sharers.Count) sharers" }; $script:answers += "${case}: $what, netstat asked $script:netstatAsked" }',
            '$script:cim = "none"; $script:listening = $false; $script:netstatExit = 0; $script:netstatThrows = $false; Show "port free"',
            '$script:listening = $true; Show "WMI lists nothing while the port listens, netstat neither"',
            '$script:cim = "fails"; $script:netstatExit = 1; Show "WMI fails, netstat fails"',
            '$script:cim = "throws"; $script:netstatExit = 0; $script:netstatThrows = $true; Show "WMI throws, netstat is missing"',
            '$script:netstatThrows = $false; $script:listening = $false; Show "WMI throws, the port is free"',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "answers.txt") -Value $script:answers',
        ]);

        self::assertSame(
            "port free: 0 sharers, netstat asked 0\r\n"
            . "WMI lists nothing while the port listens, netstat neither: unknown, netstat asked 1\r\n"
            . "WMI fails, netstat fails: unknown, netstat asked 1\r\n"
            . "WMI throws, netstat is missing: unknown, netstat asked 1\r\n"
            . "WMI throws, the port is free: 0 sharers, netstat asked 1\r\n",
            file_get_contents($dir . '/answers.txt'),
        );
    }

    public function testThePortCheckReturnsTheCheckersAnswerAndReport(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-port-check');
        mkdir($dir . '/bin');
        file_put_contents($dir . '/bin/check-port.php', '<?php');

        $this->runProbe($dir, ['Invoke-PortCheck'], [
            '$appRoot = $PSScriptRoot',
            '$FrankenPhp = ""',
            '$usesBuiltInServer = $false',
            'function php { $script:asked = "$args"; "port 7676 is held by powershell (pid 6872)"; $global:LASTEXITCODE = $script:status }',
            '$answers = @()',
            'foreach ($status in @(0, 2, 3)) { $script:status = $status; $check = Invoke-PortCheck @("--wait-seconds=5"); $answers += "exit ${status}: $($check.Status), $($check.Report)" }',
            '$answers += "asked: " + $script:asked.Replace($PSScriptRoot, "")',
            'function php { throw "php is not recognized" }',
            '$check = Invoke-PortCheck @(); $answers += "no php: $($check.Status)"',
            '$appRoot = Join-Path $PSScriptRoot "elsewhere"',
            '$check = Invoke-PortCheck @(); $answers += "no checker: $($check.Status)"',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "answers.txt") -Value $answers',
        ]);

        self::assertSame(
            "exit 0: 0, port 7676 is held by powershell (pid 6872)\r\n"
            . "exit 2: 2, port 7676 is held by powershell (pid 6872)\r\n"
            . "exit 3: 3, port 7676 is held by powershell (pid 6872)\r\n"
            . "asked: \\bin\\check-port.php --wait-seconds=5\r\n"
            . "no php: 2\r\n"
            . "no checker: 2\r\n",
            file_get_contents($dir . '/answers.txt'),
        );
    }

    public function testAHeldPortIsWaitedOutWithNoLaunch(): void
    {
        $source = $this->source();
        $wait = (int) strpos($source, "\n    if ((Test-PortListening \$webPortForIssue) -and (Wait-HeldPort ");
        $launch = (int) strpos($source, '$server = Start-Process @launchArguments');

        self::assertGreaterThan(0, $wait, 'A held port no longer has its own branch.');
        self::assertLessThan($launch, $wait, 'The held port must be judged before the launch.');
        $branch = substr($source, $wait, (int) strpos($source, "\n    }\n", $wait) - $wait);
        self::assertStringNotContainsString('$consecutiveFailedStarts++', $branch, 'A held port does not count toward the five starts.');
        self::assertStringNotContainsString('exit ', $branch, 'A held port never ends the supervisor.');
        self::assertStringEndsWith('continue', rtrim($branch), 'After a wait the Caddyfile is rendered again before anything is launched.');
    }

    public function testAServerBesideAnotherProgramIsStoppedOnceItBinds(): void
    {
        $source = $this->source();
        $bound = (int) strpos($source, 'Write-StageTime "binding port $webPortForIssue"');
        $exited = (int) strpos($source, 'if ($server.HasExited) {', $bound);
        self::assertGreaterThan(0, $bound);
        $afterBind = substr($source, $bound, $exited - $bound);

        self::assertStringContainsString('$sharers = Get-PortSharers $webPortForIssue $server.Id', $afterBind);
        $shared = (int) strpos($afterBind, '} elseif ($sharers.Count -gt 0) {');
        self::assertGreaterThan(0, $shared);
        $sharing = substr($afterBind, $shared);
        $stop = strpos($sharing, 'Stop-Server $server');
        self::assertIsInt($stop, 'A server beside another program must be stopped.');
        self::assertLessThan($stop, (int) strpos($sharing, 'Write-StartupIssue $DataDir'), 'The tray says why before the server goes.');
        self::assertStringContainsString('$stoppedForSharing = $true', $sharing);
        self::assertStringContainsString(
            "\$how = if (\$stoppedForSharing) { 'was stopped because another program listens on its port' }",
            $source,
            'The exit that follows is logged as the stop it was.',
        );
        self::assertStringContainsString('$StartupIssueWaitingLine', $sharing, 'The reason says that the Server starts by itself.');
        // A reason that said "so it stopped" beside the line that says Tabularr Server is waiting read
        // as two states at once, so the reason says only that Tabularr waits for the port.
        if (preg_match('/Write-StartupIssue \$DataDir "(Another program is using port [^"]*)"/', $sharing, $issue) !== 1) {
            self::fail('run-app.ps1 writes no startup issue for another program on the port.');
        }
        self::assertStringNotContainsString('stopped', $issue[1], 'A reason that ends with the waiting line says only that Tabularr waits for the port.');
        self::assertStringContainsString('Tabularr does not share its port. Close that program.$([Environment]::NewLine)$([Environment]::NewLine)$StartupIssueWaitingLine', $issue[1]);
        self::assertMatchesRegularExpression(
            '/if \(-not \$stoppedForSharing\) \{\n\s*\$consecutiveFailedStarts\+\+\n/',
            $source,
            'A server stopped beside another program is not a crash, so it does not count toward the five starts.',
        );
    }

    public function testAServerWhoseListenersNoReaderCanListIsStoppedWithTheReason(): void
    {
        $source = $this->source();
        $bound = (int) strpos($source, 'Write-StageTime "binding port $webPortForIssue"');
        $unknown = (int) strpos($source, 'if ($null -eq $sharers) {', $bound);
        $shared = (int) strpos($source, '} elseif ($sharers.Count -gt 0) {', $bound);
        self::assertGreaterThan($bound, $unknown, 'A list no reader could make has its own branch after the bind.');
        self::assertGreaterThan($unknown, $shared);
        $branch = substr($source, $unknown, $shared - $unknown);

        self::assertStringContainsString('$stoppedUnchecked = $true', $branch);
        $issue = strpos($branch, 'Write-StartupIssue $DataDir "Tabularr could not check whether another program is using port $webPortForIssue');
        self::assertIsInt($issue, 'The tray and the window say why the server stopped.');
        self::assertGreaterThan($issue, (int) strpos($branch, 'Stop-Server $server'), 'The reason is written before the server goes.');
        self::assertStringContainsString(
            "elseif (\$stoppedUnchecked) { 'was stopped because the programs listening on its port could not be listed' }",
            $source,
            'The exit that follows is counted as a fast failure and logged as the stop it was.',
        );
        self::assertStringContainsString(
            '$listeners = Get-PortListeners $webPortForIssue',
            $source,
            'The startup issue clears through the same reader once the server holds its port.',
        );
    }

    /**
     * @param list<string> $functions
     * @param list<string> $lines
     */
    private function runProbe(string $dir, array $functions, array $lines): void
    {
        file_put_contents($dir . '/functions.ps1', implode("\n\n", array_map($this->functionSource(...), $functions)) . "\n");
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            'function Write-Log([string] $message) { Add-Content -LiteralPath (Join-Path $PSScriptRoot "log.txt") -Value $message }',
            'function Test-WmiSilent { return $false }',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            ...$lines,
            '',
        ]));

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $dir . '/probe.ps1',
        ]);
        $process->setTimeout(null);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
    }

    private function windowsDirectory(string $prefix): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        return $this->createTemporaryDirectory($prefix);
    }

    /** A function's code from its declaration to the closing brace in column 0. */
    private function functionSource(string $name): string
    {
        $source = $this->source();
        $start = strpos($source, "\nfunction " . $name);
        self::assertIsInt($start, 'run-app.ps1 has no ' . $name . ' function.');
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start + 1, $end + 2 - $start - 1);
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        self::assertIsString($source);

        return $source;
    }
}
