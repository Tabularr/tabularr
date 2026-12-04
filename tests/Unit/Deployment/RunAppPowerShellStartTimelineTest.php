<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` records where a start spends its time, and keeps the previous launch's
 * server output.
 *
 * A cold start on 2026-11-07 failed its first launch and the relaunch five seconds later
 * truncated the only record of why. The behavioral half runs the script's own functions under
 * Windows PowerShell, cut out of the file. The wiring half reads which steps are timed.
 */
final class RunAppPowerShellStartTimelineTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    public function testThePreviousLaunchsServerOutputIsKept(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-server-logs');
        file_put_contents($dir . '/tabularr.server.err.log', "the first launch failed\n");
        file_put_contents($dir . '/tabularr.server.err.log.1', "an older launch\n");
        file_put_contents($dir . '/tabularr.server.out.log', '');

        $this->runProbe($dir, [
            '$script:ServerOutLog = Join-Path $PSScriptRoot "tabularr.server.out.log"',
            '$script:ServerErrLog = Join-Path $PSScriptRoot "tabularr.server.err.log"',
            'Move-ServerLogsAside',
        ]);

        self::assertFileDoesNotExist($dir . '/tabularr.server.err.log', 'The next launch writes a fresh file.');
        self::assertSame("the first launch failed\n", file_get_contents($dir . '/tabularr.server.err.log.1'));
        self::assertSame('', file_get_contents($dir . '/tabularr.server.out.log.1'), 'Both `.1` files come from the same launch.');
        self::assertFileDoesNotExist($dir . '/log.txt', 'Keeping the output is not worth a log line.');
    }

    public function testAFirstLaunchHasNothingToKeep(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-no-server-logs');

        $this->runProbe($dir, [
            '$script:ServerOutLog = Join-Path $PSScriptRoot "tabularr.server.out.log"',
            '$script:ServerErrLog = Join-Path $PSScriptRoot "tabularr.server.err.log"',
            'Move-ServerLogsAside',
        ]);

        self::assertFileDoesNotExist($dir . '/tabularr.server.err.log.1');
        self::assertFileDoesNotExist($dir . '/log.txt');
    }

    public function testAListeningPortIsSeenAndAFreeOneIsNot(): void
    {
        $dir = $this->windowsDirectory('run-app-ps1-listening');

        $this->runProbe($dir, [
            '$listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 0)',
            '$listener.Start()',
            '$port = ([System.Net.IPEndPoint] $listener.LocalEndpoint).Port',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "bound.txt") -Value (Test-PortListening $port)',
            '$listener.Stop()',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "freed.txt") -Value (Test-PortListening $port)',
        ]);

        self::assertSame("True\r\n", file_get_contents($dir . '/bound.txt'));
        self::assertSame("False\r\n", file_get_contents($dir . '/freed.txt'));
    }

    public function testTheFullPortCheckRunsBeforeALaunchOnlyWhenTheListenerTableShowsAListener(): void
    {
        $source = $this->source();

        self::assertStringContainsString(
            "if ((Test-PortListening \$webPortForIssue) -and (Wait-HeldPort 'another program uses the port Tabularr needs' \$portSettleSeconds)) {",
            $source,
            'The full check reads netstat -q, which takes seconds on a busy machine, so a clean start skips it.',
        );
        self::assertSame(2, preg_match_all('/^[^#\n]*\(Wait-HeldPort /m', $source), 'The full check runs before a launch and after one that failed fast, and nowhere else.');
    }

    public function testALaunchThatFailedFastIsFollowedByTheFullPortCheck(): void
    {
        self::assertMatchesRegularExpression(
            '/\n\s*Stop-DetachedChildren\n\s*if \(Wait-HeldPort "server \$how [^\n]+\n\s*\$consecutiveFailedStarts = 0\n\s*\$intent = \'relaunch\'\n\s*break\n/',
            $this->source(),
            'A socket that is bound and not listening shows only in the full check, and it shows itself as a fast failure.',
        );
    }

    public function testTheDataRootCheckDoesNotWaitASecondForAFastChild(): void
    {
        $body = $this->functionBody('Assert-DataRootIsUsable');

        self::assertDoesNotMatchRegularExpression(
            '/-Wait\b/',
            $body,
            'Windows PowerShell 5.1\'s Start-Process -Wait checks once a second, which added a second to every start.',
        );
        self::assertMatchesRegularExpression(
            '/-RedirectStandardError \$stderrPath\n    \} catch \{\n(?:        [^\n]+\n)+    \}\n    \$null = \$probe\.Handle\n    \$probe\.WaitForExit\(\)/',
            $body,
            'Without the handle read while provision runs, its exit status comes back empty.',
        );
    }

    public function testTheServersExitStatusSurvivesAFastFailure(): void
    {
        self::assertMatchesRegularExpression(
            '/\$server = Start-Process @launchArguments\n(?:\s*#[^\n]*\n)*\s*\$null = \$server\.Handle\n/',
            $this->source(),
            'Without the handle read while it runs, a launch that fails within a second reports an empty status.',
        );
    }

    public function testEveryLogLineCarriesMilliseconds(): void
    {
        self::assertStringContainsString(
            "(Get-Date).ToString('yyyy-MM-dd HH:mm:ss.fff')",
            $this->functionBody('Write-Log'),
            'A start-up step takes a fraction of a second, and whole seconds hide which one is slow.',
        );
    }

    public function testEveryStartUpStepIsTimedInOrder(): void
    {
        $source = $this->source();

        $steps = [
            "\nWrite-SupervisorStarted\n",
            "Write-StageTime 'preparing the supervisor'",
            "Write-StageTime 'clearing what a previous run left'",
            'Initialize-PhpIni $FrankenPhp',
            "Write-StageTime 'rendering php.ini'",
            'Assert-DataRootIsUsable $FrankenPhp',
            "Write-StageTime 'checking the data root'",
            'Prepare-Caddyfile',
            "Write-StageTime 'rendering the Caddyfile'",
            'Wait-HeldPort ',
            "Write-StageTime 'checking the ports'",
            'Move-ServerLogsAside',
            '$server = Start-Process @launchArguments',
            '$script:stageClock.Restart()',
            'Write-StageTime "binding port $webPortForIssue"',
        ];

        $at = (int) strpos($source, '$script:stageClock = [System.Diagnostics.Stopwatch]::StartNew()');
        self::assertGreaterThan(0, $at, 'The clock starts before anything else runs.');
        self::assertLessThan(
            (int) strpos($source, 'Add-Type -TypeDefinition $consoleHider'),
            $at,
            'The console hider compiles C#, which is part of what a start costs.',
        );
        foreach ($steps as $step) {
            $next = $this->executableOffset($source, $step, $at);
            self::assertIsInt($next, "run-app.ps1 no longer runs `{$step}` after the step before it.");
            $at = $next;
        }
    }

    public function testTheBindWatchDoesNotDelayAnIntentOrAnExit(): void
    {
        $source = $this->source();
        $watch = (int) strpos($source, 'if (-not $listening -and -not $server.HasExited) {');
        self::assertGreaterThan(0, $watch);
        $loopEnd = (int) strpos($source, "\n    # Both paths clear the detached children", $watch);
        $loop = substr($source, $watch, $loopEnd - $watch);

        self::assertStringNotContainsString(
            'continue',
            $loop,
            'The finer bind poll must run the whole loop, so a shutdown intent written during a slow start is still read.',
        );
        self::assertStringContainsString('Start-Sleep -Milliseconds $bindPollMilliseconds', $loop);
        self::assertStringContainsString('Start-Sleep -Milliseconds $pollMilliseconds', $loop);
    }

    /**
     * @param list<string> $lines
     */
    private function runProbe(string $dir, array $lines): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        file_put_contents($dir . '/functions.ps1', implode("\n\n", [
            $this->functionSource('Test-PortListening'),
            $this->functionSource('Move-ServerLogsAside'),
        ]) . "\n");
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            'function Write-Log([string] $message) { Add-Content -LiteralPath (Join-Path $PSScriptRoot "log.txt") -Value $message }',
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

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }

    private function windowsDirectory(string $prefix): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        return $this->createTemporaryDirectory($prefix);
    }

    /** Where `$needle` first appears after `$from` on a line that is not a comment. */
    private function executableOffset(string $source, string $needle, int $from): ?int
    {
        $offset = $from;
        while (($found = strpos($source, $needle, $offset + 1)) !== false) {
            $lineStart = (int) strrpos(substr($source, 0, $found), "\n");
            if (!str_starts_with(ltrim(substr($source, $lineStart, $found - $lineStart)), '#')) {
                return $found;
            }
            $offset = $found;
        }

        return null;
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

    /** The same, with comment lines dropped. */
    private function functionBody(string $name): string
    {
        $code = [];
        foreach (explode("\n", $this->functionSource($name)) as $line) {
            if (!str_starts_with(ltrim($line), '#')) {
                $code[] = $line;
            }
        }

        return implode("\n", $code);
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }
}
