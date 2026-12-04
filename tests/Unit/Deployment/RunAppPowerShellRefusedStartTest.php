<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` ends a refused start so that its supervisor leaves the app down.
 *
 * The service asks the service manager for its own stop and exits 0, because WinSW 2 restarts
 * every other status, and under an account that is not an administrator it cannot report a 0
 * exit as a stop. The desktop shape exits 78, as run-app.sh does. The behavioral half runs the
 * script's own functions under Windows PowerShell, cut out of the file, with the call to the
 * service manager stubbed. The wiring half reads which failures and shutdowns reach them.
 */
final class RunAppPowerShellRefusedStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    /**
     * @return iterable<string, array{string, int, int, bool}>
     */
    public static function shapes(): iterable
    {
        yield 'the service' => ['service', 0, 0, true];
        yield 'the service, when the stop is refused' => ['service', 5, 0, true];
        yield 'the desktop shape' => ['desktop', 0, 78, false];
        yield 'a development run' => ['', 0, 78, false];
    }

    #[DataProvider('shapes')]
    public function testARefusalLeavesTheAppDownUnderEachSupervisor(string $shape, int $stopStatus, int $expected, bool $asksForTheStop): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $dir = $this->createTemporaryDirectory('run-app-ps1-refusal');
        file_put_contents($dir . '/refusal.ps1', $this->refusalCode());
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$InstallShape = "' . $shape . '"',
            '$DataDir = $PSScriptRoot',
            'function Write-StartupIssue([string] $root, [string] $text) { Set-Content -LiteralPath (Join-Path $root "issue.txt") -Value $text; return $true }',
            'function Write-Log([string] $message) { Add-Content -LiteralPath (Join-Path $DataDir "log.txt") -Value $message }',
            'function Stop-DetachedChildren { Add-Content -LiteralPath (Join-Path $DataDir "swept.txt") -Value "swept" }',
            '. (Join-Path $PSScriptRoot "refusal.ps1")',
            '$ownServiceStopWaitSeconds = 0',
            '$outputDrainSeconds = 0',
            'function Request-OwnServiceStop { Add-Content -LiteralPath (Join-Path $DataDir "stop.txt") -Value "asked"; return ' . $stopStatus . ' }',
            'Exit-RefusedStart "Tabularr cannot use its data folder, so it was not started."',
            'Add-Content -LiteralPath (Join-Path $DataDir "after.txt") -Value "reached"',
            '',
        ]));

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $dir . '/probe.ps1',
        ]);
        $process->setTimeout(null);
        $process->run();

        self::assertSame($expected, $process->getExitCode(), $process->getErrorOutput());
        self::assertFileDoesNotExist($dir . '/after.txt', 'Nothing may run after a refusal.');
        self::assertSame("Tabularr cannot use its data folder, so it was not started.\r\n", file_get_contents($dir . '/issue.txt'));
        $log = "Tabularr cannot use its data folder, so it was not started.\r\n";
        if ($stopStatus !== 0) {
            $log .= "could not ask the service manager to stop the tabularr service (sc.exe exit {$stopStatus})\r\n";
        }
        self::assertSame($log, file_get_contents($dir . '/log.txt'), 'The reason is logged once.');
        self::assertFileExists($dir . '/swept.txt', 'A refusal leaves no detached child running.');
        self::assertSame($asksForTheStop, is_file($dir . '/stop.txt'), 'Only the service asks the service manager for its stop.');
    }

    public function testEveryWayOutThatMustStayDownGoesThroughTheServiceStop(): void
    {
        $source = $this->source();

        self::assertSame(3, substr_count($source, 'Exit-StayingDown 0'), 'A shutdown, a shutdown with no server and an unknown intent must each stay down.');
        $exit = $this->functionBody('Exit-StayingDown');
        self::assertLessThan(
            (int) strpos($exit, '$status = Request-OwnServiceStop'),
            (int) strpos($exit, 'Start-Sleep -Seconds $outputDrainSeconds'),
            'WinSW drops the lines it has not copied when the stop ends this process, so they get their moment first.',
        );
        self::assertStringContainsString("Write-Log 'shutting down; supervisor exiting'\n            Exit-StayingDown 0", $source);
        self::assertSame(
            2,
            preg_match_all('/^\s*exit \$code$/m', $source),
            'Only the desktop shape\'s exit and giving up after failed starts may exit with another status, which WinSW restarts.',
        );
    }

    public function testAProvisioningRefusalIsRefusedAndAnyOtherFailureIsRetried(): void
    {
        $body = $this->functionBody('Assert-DataRootIsUsable');

        $refuseAt = strpos($body, 'if ($provisionExit -eq 78) {');
        $exitAt = strpos($body, 'Exit-RefusedStart', (int) $refuseAt);
        $throwAt = strpos($body, 'throw $failure');
        self::assertIsInt($refuseAt, 'provision.php\'s refusal, exit 78, no longer has its own branch.');
        self::assertIsInt($exitAt);
        self::assertIsInt($throwAt, 'Another provisioning failure must still fail the launch, so WinSW retries it.');
        self::assertLessThan($throwAt, $exitAt, 'A refusal must be refused before the throw WinSW restarts.');
        self::assertStringContainsString('Write-StartupIssue $DataDir $failure', $body, 'A failure that is retried has no reason for the window and the tray to show.');
    }

    /** A runtime Windows cannot load is refused with a reason that names the cause, and so is one that is gone. */
    public function testARuntimeThatCannotStartIsRefusedWithItsReason(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $source = $this->source();
        $start = (int) strpos($source, 'function Assert-DataRootIsUsable');
        $function = substr($source, $start, (int) strpos($source, "\n}\n", $start) + 3 - $start);
        $dir = $this->createTemporaryDirectory('run-app-ps1-runtime');
        mkdir($dir . '/bin');
        file_put_contents($dir . '/bin/provision.php', '<?php');
        file_put_contents($dir . '/assert.ps1', $function);
        $issues = dirname(__DIR__, 3) . '/deploy/windows/startup-issue.ps1';
        $run = function (string $runtime) use ($dir, $issues): string {
            $process = new Process([
                'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command',
                '$ErrorActionPreference = "Stop"; $appRoot = "' . $dir . '"; $runtimeDir = "' . $dir . '"; $DataDir = "' . $dir . '";'
                . ' . "' . $issues . '"; . "' . $dir . '/assert.ps1";'
                . ' function Write-Log([string] $m) {}; function Format-CommandArgument([string] $a) { return $a };'
                . ' function Exit-RefusedStart([string] $reason) { [Console]::Out.Write($reason); exit 78 };'
                . ' Assert-DataRootIsUsable "' . $runtime . '"',
            ]);
            $process->setTimeout(300);
            $process->run();
            self::assertSame(78, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

            return $process->getOutput();
        };

        // cmd.exe ends with the code Windows ends a program with whose DLL is missing.
        file_put_contents($dir . '/runtime.cmd', "@exit -1073741515\r\n");
        self::assertStringContainsString('a file it needs is missing (0xC0000135)', $run($dir . '/runtime.cmd'));
        // One that ended before its handle was read has no exit status.
        file_put_contents($dir . '/assert.ps1', str_replace('$provisionExit = $probe.ExitCode', '$provisionExit = $null', $function));
        self::assertStringContainsString('a file it needs is missing (0xC0000135)', $run($dir . '/runtime.cmd'));
        self::assertStringContainsString('Exit-RefusedStart "The bundled PHP runtime $FrankenPhp is missing.', $source);
    }

    public function testARenderWithNothingOfThisInstallToFallBackOnIsRefused(): void
    {
        $body = $this->functionBody('Prepare-Caddyfile');

        $catchAt = strpos($body, '$renderError = $_.Exception.Message');
        $fallbackAt = strpos($body, 'Using the existing Caddyfile at $Caddyfile');
        self::assertIsInt($catchAt);
        self::assertIsInt($fallbackAt);
        $renderFailure = substr($body, $catchAt, $fallbackAt - $catchAt);

        self::assertStringNotContainsString('throw', $renderFailure, 'A thrown render failure exits 1, which WinSW restarts every 15 s.');
        self::assertMatchesRegularExpression(
            '/if \(-not \(Test-Path -LiteralPath \$Caddyfile\)\) \{\s*Exit-RefusedStart "Tabularr could not make its web server\'s settings, so it was not started: \$renderError Fix that/',
            $renderFailure,
        );
        self::assertStringContainsString('Exit-RefusedStart $refusal', $renderFailure);
    }

    private function refusalCode(): string
    {
        $source = $this->source();
        $start = strpos($source, '$ownServiceStopWaitSeconds = ');
        self::assertIsInt($start, 'run-app.ps1 no longer waits for its own service stop.');
        $function = strpos($source, 'function Exit-RefusedStart', $start);
        self::assertIsInt($function);
        $end = strpos($source, "\n}\n", $function);
        self::assertIsInt($end);

        return substr($source, $start, $end + 3 - $start);
    }

    /** A function's code from its declaration to the closing brace in column 0, comments dropped. */
    private function functionBody(string $name): string
    {
        $source = $this->source();
        $start = strpos($source, 'function ' . $name);
        self::assertIsInt($start, 'run-app.ps1 has no ' . $name . ' function.');
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        $code = [];
        foreach (explode("\n", substr($source, $start, $end - $start)) as $line) {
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

        return $source;
    }
}
