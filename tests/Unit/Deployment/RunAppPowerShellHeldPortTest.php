<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` waits out a port another program holds and starts the server once it is
 * free, as `deploy/run-app.sh` does. Only a crash counts toward its five starts.
 *
 * It runs the whole supervisor from a temporary app root against a stand-in server. The port
 * checker is a `php` function in the calling scope, which the script's own commands resolve
 * through, and the waits between looks are shortened in the copy that runs. A held port is a
 * socket bound to it that refuses the server's bind. A server has served there from the first
 * moment it listens, and a stand-in that never listens has not served, however long it ran.
 */
final class RunAppPowerShellHeldPortTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string WAITING_LINE = 'Tabularr Server is waiting, and starts by itself once the port is free.';

    /** Binds every address of the port, refuses any other bind, and never listens. */
    private const string REFUSING_SOCKET = '$global:refusing = [System.Net.Sockets.Socket]::new([System.Net.Sockets.AddressFamily]::InterNetworkV6, [System.Net.Sockets.SocketType]::Stream, [System.Net.Sockets.ProtocolType]::Tcp); $global:refusing.DualMode = $true; $global:refusing.ExclusiveAddressUse = $true; $global:refusing.Bind([System.Net.IPEndPoint]::new([System.Net.IPAddress]::IPv6Any, $global:port))';

    private const string RELEASED = 'if ($global:refusing) { $global:refusing.Dispose(); $global:refusing = $null }';

    private const array SERVES_UNTIL_SHUTDOWN = ['Request-Intent "shutdown"', '[System.Threading.Thread]::Sleep(60000)'];

    /**
     * The first launch cannot bind and the port then stays held for eight looks, which is past
     * the five starts. Nothing is launched meanwhile, and the report names the holder of each look.
     */
    #[TestWith([true], 'WMI running')]
    #[TestWith([false], 'WMI stopped')]
    public function testAPortHeldPastFiveLooksIsWaitedOutAndTheServerStartsOnceItIsFree(bool $wmi): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: ['if ($launch -eq 1) { exit 1 }', ...self::SERVES_UNTIL_SHUTDOWN],
            portAnswers: [3, 3, 3, 3, 3, 3, 3, 3, 0],
            probeLines: [
                'function Get-CimInstance { ' . ($wmi ? '' : 'throw "Cannot connect to CIM server."') . ' }',
                'function Get-NetTCPConnection { throw "Cannot connect to CIM server." }',
                self::REFUSING_SOCKET,
            ],
            whenFree: self::RELEASED,
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->launches($root), 'The server is launched once into the held port and once when it is free: ' . $output);
        self::assertStringNotContainsString('failed start', $output, 'A held port counted toward the five starts.');
        self::assertMatchesRegularExpression('/server exited on its own \(status 1\) after \d+s, and another program uses its port; no server is started while the port is held/', $output);
        self::assertStringContainsString('the port is free after', $output);
        self::assertSame(
            array_map(static fn(int $look): string => "held, look {$look}\n\n" . self::WAITING_LINE, range(1, 8)),
            $this->issuesSeen($root),
            'The startup issue names the holder of the latest look and says the supervisor waits.',
        );
    }

    /** A port already held when the supervisor starts is waited out with nothing launched into it. */
    public function testAPortHeldAtTheStartIsWaitedOutBeforeAnyLaunch(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: self::SERVES_UNTIL_SHUTDOWN,
            portAnswers: [3, 3, 3, 3, 3, 3, 3, 0],
            probeLines: [
                '$global:listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $global:port)',
                '$global:listener.Start()',
            ],
            whenFree: '$global:listener.Stop()',
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->launches($root), $output);
        self::assertStringNotContainsString('failed start', $output);
        $wait = strpos($output, 'another program uses the port Tabularr needs; no server is started while the port is held');
        self::assertIsInt($wait, $output);
        self::assertLessThan((int) strpos($output, '[run-app] starting: '), $wait, 'The wait comes before the launch: ' . $output);
    }

    /** Four crashes and then a held port is not a fifth crash, and the count starts over after it. */
    public function testAHeldPortAfterFourCrashesIsWaitedOutToo(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: ['if ($launch -le 6) { exit 1 }', ...self::SERVES_UNTIL_SHUTDOWN],
            portAnswers: [0, 0, 0, 0, 3, 3, 0, 0],
            atLook: 'if ($answer -eq 3 -and -not $global:refusing) { ' . self::REFUSING_SOCKET . ' }',
            whenFree: self::RELEASED,
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(7, $this->launches($root), $output);
        preg_match_all('/failed start \d of 5|no server is started while the port is held|the port is free after/', $output, $events);
        self::assertSame(
            [
                'failed start 1 of 5', 'failed start 2 of 5', 'failed start 3 of 5', 'failed start 4 of 5',
                'no server is started while the port is held', 'the port is free after',
                'failed start 1 of 5',
            ],
            $events[0],
            $output,
        );
    }

    /** A socket that only binds and refuses the server is waited out, and a start is the last word. */
    public function testASocketThatOnlyBindsIsWaitedOutNoLongerThanFiveMinutesAtATime(): void
    {
        self::assertStringContainsString("
\$boundPortLaunchSeconds = 300
", $this->source());

        [$exit, $output, $root] = $this->supervise(
            serverLines: ['if ($launch -le 2) { exit 1 }', ...self::SERVES_UNTIL_SHUTDOWN],
            portAnswers: [3],
            probeLines: [self::REFUSING_SOCKET],
            boundPortLaunchSeconds: '1',
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(3, $this->launches($root), $output);
        self::assertStringNotContainsString('failed start', $output);
        self::assertSame(2, substr_count($output, 'starting the server to see whether it binds'), $output);
    }

    /**
     * A socket that is bound to the port and does not refuse the server has nothing to do with a
     * crash, so the crash counts and the next start is not delayed.
     */
    public function testASocketThatDoesNotRefuseTheServerDelaysNothing(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: ['if ($launch -eq 1) { exit 1 }', ...self::SERVES_UNTIL_SHUTDOWN],
            portAnswers: [3],
            probeLines: [
                '$global:beside = [System.Net.Sockets.Socket]::new([System.Net.Sockets.AddressFamily]::InterNetwork, [System.Net.Sockets.SocketType]::Stream, [System.Net.Sockets.ProtocolType]::Tcp)',
                '$global:beside.Bind([System.Net.IPEndPoint]::new([System.Net.IPAddress]::Parse("127.0.0.2"), $global:port))',
            ],
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->launches($root), $output);
        self::assertStringContainsString('does not refuse the server, so nothing waits for the port', $output);
        self::assertStringContainsString('(failed start 1 of 5)', $output);
        self::assertStringNotContainsString('no server is started while the port is held', $output);
    }

    /** A socket that stops refusing the server is the end of the wait, before the next look. */
    public function testTheServerStartsOnceASocketNoLongerRefusesIt(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: ['if ($launch -eq 1) { exit 1 }', ...self::SERVES_UNTIL_SHUTDOWN],
            portAnswers: [3],
            probeLines: [self::REFUSING_SOCKET],
            atLook: 'if ($global:looks -eq 3) { ' . self::RELEASED . ' }',
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->launches($root), $output);
        self::assertStringContainsString('the server may bind the port after', $output);
        self::assertStringNotContainsString('failed start', $output);
    }

    public function testACrashWithThePortFreeStillCountsAndEndsTheSupervisorAfterFive(): void
    {
        [$exit, $output, $root] = $this->supervise(serverLines: ['exit 1'], portAnswers: [0]);

        self::assertSame(1, $exit, $output);
        self::assertSame(5, $this->launches($root), $output);
        self::assertStringContainsString('(failed start 4 of 5)', $output);
        self::assertStringContainsString('5 times in a row; supervisor exiting', $output);
        self::assertStringNotContainsString('no server is started while the port is held', $output);
    }

    /**
     * A server that listened on its port has shown it can start, so its crashes are never five
     * in a row. Its port is first bound after the watch for it, as on a busy PC, and is seen.
     */
    public function testAServerThatServedIsRestartedHoweverOftenItCrashes(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: [
                'function Wait-Mark([string] $mark) { while (-not (Test-Path -LiteralPath (Join-Path $PSScriptRoot "data\runtime\$mark-$launch"))) { [System.Threading.Thread]::Sleep(20) } }',
                'if ($launch -le 6) {',
                '    Wait-Mark "waited"',
                '    $listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, [int] $env:HELD_PORT)',
                '    $listener.Start()',
                '    Wait-Mark "bound"',
                '    $listener.Stop()',
                '    exit 1',
                '}',
                ...self::SERVES_UNTIL_SHUTDOWN,
            ],
            portAnswers: [0],
            probeLines: [
                '$env:HELD_PORT = "$global:port"',
                '$global:launch = 0',
                'function Set-Mark([string] $mark) { Set-Content -LiteralPath (Join-Path $global:root "data\runtime\$mark-$global:launch") -Value 1 }',
                'function Write-Host { param($Object) [Console]::Out.WriteLine("$Object"); if ("$Object" -like "*starting: *") { $global:launch++ }; if ("$Object" -like "*still waiting for it") { Set-Mark "waited" }; if ("$Object" -like "*binding port * took*") { Set-Mark "bound" } }',
            ],
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(7, $this->launches($root), $output);
        self::assertSame(6, substr_count($output, '(failed start 1 of 5)'), $output);
        self::assertSame(6, preg_match_all('/binding port \d+ took \d+ ms/', $output), $output);
    }

    /** A port that cannot be read is not a held one, so the crash counts. */
    public function testACrashWhosePortCannotBeReadStillCounts(): void
    {
        [$exit, $output, $root] = $this->supervise(serverLines: ['exit 1'], portAnswers: [2]);

        self::assertSame(1, $exit, $output);
        self::assertSame(5, $this->launches($root), $output);
        self::assertStringContainsString('port check could not complete (exit 2)', $output);
    }

    public function testAShutdownAskedForDuringTheWaitEndsTheSupervisor(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: ['exit 1'],
            portAnswers: [3],
            probeLines: [self::REFUSING_SOCKET],
            atLook: 'if ($global:looks -eq 2) { Request-Intent "shutdown" }',
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(1, $this->launches($root), $output);
        self::assertStringContainsString('a shutdown was requested while no server was running', $output);
        self::assertFileDoesNotExist($root . '\\data\\runtime\\startup\\startup-issue.txt', 'A stopped supervisor leaves no reason it is waiting.');
    }

    /**
     * A restart asked for in a file another program holds alone is read once that program lets
     * go. Taken for an unreadable request, it would end the supervisor instead.
     */
    public function testARequestAnotherProgramHoldsAloneWaitsAndIsThenFollowed(): void
    {
        [$exit, $output, $root] = $this->supervise(
            serverLines: [
                'if ($launch -eq 1) {',
                '    $path = Join-Path $PSScriptRoot "data\runtime\power-intent"',
                '    Set-Content -LiteralPath "$path.tmp" -Value "restart"',
                '    $held = [System.IO.File]::Open("$path.tmp", "Open", "Read", "Delete")',
                '    Move-Item -LiteralPath "$path.tmp" -Destination $path',
                // The supervisor says once that it cannot read the request, which is the signal to let go.
                '    $seen = Join-Path $PSScriptRoot "data\runtime\request-seen"',
                '    while (-not (Test-Path -LiteralPath $seen)) { [System.Threading.Thread]::Sleep(50) }',
                '    $held.Dispose()',
                '    [System.Threading.Thread]::Sleep(60000)',
                '}',
                ...self::SERVES_UNTIL_SHUTDOWN,
            ],
            portAnswers: [0],
            probeLines: ['function Write-Host { param($Object) [Console]::Out.WriteLine("$Object"); if ("$Object" -like "*could not read*so the request waits*") { Set-Content -LiteralPath (Join-Path $global:root "data\runtime\request-seen") -Value 1 } }'],
        );

        self::assertSame(0, $exit, $output);
        self::assertSame(1, substr_count($output, 'so the request waits'), $output);
        self::assertStringContainsString("intent 'restart' received", $output);
        self::assertSame(2, $this->launches($root), $output);
    }

    /** A window reads only a report newer than its own start, so the report is written again between looks. */
    public function testTheReportIsWrittenAgainWhileThePortStaysHeld(): void
    {
        $source = $this->source();

        self::assertMatchesRegularExpression('/\n\$heldPortPublishSeconds = [1-9]\n/', $source, 'A window opened during the wait names the port within seconds.');
        self::assertMatchesRegularExpression(
            '/if \(\$published\.Elapsed\.TotalSeconds -ge \$heldPortPublishSeconds\) \{\n\s*Publish-HeldPort \$report\n/',
            $source,
        );
        $posix = file_get_contents(dirname(__DIR__, 3) . '/deploy/run-app.sh');
        self::assertIsString($posix);
        self::assertStringContainsString("\$PORT_REPORT\n\n" . self::WAITING_LINE, $posix, 'Every platform says the wait in the same words, as a paragraph of its own.');
    }

    /**
     * Runs the supervisor, and returns its exit code, its output and its app root.
     *
     * @param list<string> $serverLines the stand-in server, which knows its `$launch` number
     * @param list<int> $portAnswers the port checker's exit codes in order, the last one repeated
     * @param list<string> $probeLines run before the supervisor
     * @param string $atLook run at every look at the port
     * @param string $whenFree run at a look that finds the port free
     * @param string $boundPortLaunchSeconds how long a socket that only binds is waited out
     * @return array{int, string, string}
     */
    private function supervise(array $serverLines, array $portAnswers, array $probeLines = [], string $atLook = '', string $whenFree = '', string $boundPortLaunchSeconds = '300'): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $root = str_replace('/', '\\', $this->createTemporaryDirectory('run-app-ps1-held-port'));
        $repository = dirname(__DIR__, 3);
        foreach (['deploy/render-php-ini.ps1', 'deploy/windows/startup-issue.ps1', 'deploy/windows/app-processes.ps1'] as $file) {
            $target = $root . '\\' . str_replace('/', '\\', $file);
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            copy($repository . '/' . $file, $target);
        }
        file_put_contents($root . '\\deploy\\run-app.ps1', (string) preg_replace(
            ['/^\$heldPortPollMilliseconds = \d+$/m', '/^\$heldPortCheckSeconds = \d+$/m', '/^\$boundPortCheckSeconds = \d+$/m', '/^\$boundPortLaunchSeconds = \d+$/m', '/^\$startedSecondsThreshold = \d+$/m', '/^\$bindWatchMilliseconds = \d+$/m'],
            ['\$heldPortPollMilliseconds = 50', '\$heldPortCheckSeconds = 0.2', '\$boundPortCheckSeconds = 0.2', '\$boundPortLaunchSeconds = ' . $boundPortLaunchSeconds, '\$startedSecondsThreshold = 0', '\$bindWatchMilliseconds = 1'],
            $this->source(),
            count: $shortened,
        ));
        self::assertSame(6, $shortened, 'Every wait is shortened.');
        mkdir($root . '\\bin');
        file_put_contents($root . '\\bin\\check-port.php', "<?php\n");
        mkdir($root . '\\data\\runtime', 0777, true);

        // Renamed into place, as the app does, so the supervisor never reads half of it.
        $requestIntent = 'function Request-Intent([string] $intent) { $path = Join-Path $PSScriptRoot "data\runtime\power-intent"; Set-Content -LiteralPath "$path.tmp" -Value $intent; Move-Item -LiteralPath "$path.tmp" -Destination $path -Force }';
        file_put_contents($root . '\\server.ps1', implode("\n", [
            '$count = Join-Path $PSScriptRoot "launches.txt"',
            '$launch = 1 + [int] (Get-Content -LiteralPath $count -ErrorAction SilentlyContinue)',
            'Set-Content -LiteralPath $count -Value $launch',
            $requestIntent,
            ...$serverLines,
            '',
        ]));

        // Each look records the report the look before it left, then answers.
        file_put_contents($root . '\\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$global:root = $PSScriptRoot',
            '$global:port = ' . $this->freePort(),
            '$global:looks = 0',
            '$global:answers = @(' . implode(', ', $portAnswers) . ')',
            $requestIntent,
            'function Start-Sleep { param([int] $Seconds, [int] $Milliseconds) if ($Milliseconds -gt 0) { [System.Threading.Thread]::Sleep($Milliseconds) } }',
            'function php {',
            '    $issue = Join-Path $global:root "data\runtime\startup\startup-issue.txt"',
            '    if (Test-Path -LiteralPath $issue) { [System.IO.File]::AppendAllText((Join-Path $global:root "issues-seen.txt"), [System.IO.File]::ReadAllText($issue).TrimEnd() + "`n--`n") }',
            '    $answer = $global:answers[[Math]::Min($global:looks, $global:answers.Count - 1)]',
            '    $global:looks++',
            '    ' . $atLook,
            '    if ($answer -eq 3) { "held, look $global:looks" }',
            $whenFree === '' ? '' : '    if ($answer -eq 0) { ' . $whenFree . ' }',
            '    $global:LASTEXITCODE = $answer',
            '}',
            // No process of this app root runs, so the sweeps find none.
            'function Get-CimInstance { }',
            ...$probeLines,
            '& (Join-Path $PSScriptRoot "deploy\run-app.ps1") -Port $global:port -DataDir (Join-Path $PSScriptRoot "data") -Command @("powershell.exe", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", (Join-Path $PSScriptRoot "server.ps1"))',
            'exit $LASTEXITCODE',
            '',
        ]));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $root . '\\probe.ps1']);
        $process->setTimeout(null);
        $process->run();

        return [(int) $process->getExitCode(), str_replace("\r\n", "\n", $process->getOutput() . $process->getErrorOutput()), $root];
    }

    private function launches(string $root): int
    {
        return (int) trim((string) file_get_contents($root . '\\launches.txt'));
    }

    /** @return list<string> */
    private function issuesSeen(string $root): array
    {
        $seen = str_replace("\r\n", "\n", (string) file_get_contents($root . '\\issues-seen.txt'));

        return array_values(array_filter(explode("\n--\n", $seen), static fn(string $issue): bool => $issue !== ''));
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/deploy/run-app.ps1');
        self::assertIsString($source);

        return $source;
    }
}
