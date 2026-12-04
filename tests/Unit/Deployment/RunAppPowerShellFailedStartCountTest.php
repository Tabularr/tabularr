<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` gives a start after an in-app restart all five of its attempts again, as
 * `deploy/run-app.sh` does.
 *
 * It runs the whole supervisor from a temporary app root against a stand-in server, with the
 * port checker and the waits stubbed from the calling scope, which the script's own commands
 * resolve through.
 */
final class RunAppPowerShellFailedStartCountTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Four failed starts, a server that serves until it is asked to restart, and then a server
     * that fails every start. The restart resets the count, so the supervisor gives up after the
     * fifth start that follows it, and not after the first.
     */
    public function testARestartGivesTheNextStartsAllTheirAttempts(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $root = str_replace('/', '\\', $this->createTemporaryDirectory('run-app-ps1-restart-count'));
        $repository = dirname(__DIR__, 3);
        foreach (['deploy/run-app.ps1', 'deploy/render-php-ini.ps1', 'deploy/windows/startup-issue.ps1', 'deploy/windows/app-processes.ps1'] as $file) {
            $target = $root . '\\' . str_replace('/', '\\', $file);
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }
            copy($repository . '/' . $file, $target);
        }
        mkdir($root . '\\bin');
        file_put_contents($root . '\\bin\\check-port.php', "<?php\n");
        mkdir($root . '\\data\\runtime', 0777, true);

        // The stand-in server fails at once, except on its fifth launch, where it serves until
        // the supervisor stops it after asking for a restart.
        file_put_contents($root . '\\server.ps1', implode("\n", [
            'param([string] $Root)',
            '$count = Join-Path $Root "launches.txt"',
            '$launch = 1 + [int] (Get-Content -LiteralPath $count -ErrorAction SilentlyContinue)',
            'Set-Content -LiteralPath $count -Value $launch',
            'if ($launch -eq 5) {',
            // Renamed into place, as the app does, so the supervisor never reads half of it.
            '    Set-Content -LiteralPath (Join-Path $Root "data\runtime\power-intent.tmp") -Value "restart"',
            '    Move-Item -LiteralPath (Join-Path $Root "data\runtime\power-intent.tmp") -Destination (Join-Path $Root "data\runtime\power-intent")',
            '    Start-Sleep -Seconds 60',
            '}',
            'exit 1',
            '',
        ]));

        // The port checker finds the port free, so every failure is a crash.
        file_put_contents($root . '\\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            'function Start-Sleep { param([int] $Seconds, [int] $Milliseconds) if ($Milliseconds -gt 0) { [System.Threading.Thread]::Sleep($Milliseconds) } }',
            'function php { $global:LASTEXITCODE = 0 }',
            '& (Join-Path $PSScriptRoot "deploy\run-app.ps1") -Port ' . $this->freePort() . ' -DataDir (Join-Path $PSScriptRoot "data") -Command @("powershell.exe", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", (Join-Path $PSScriptRoot "server.ps1"), $PSScriptRoot)',
            '"supervisor exit $LASTEXITCODE"',
            '',
        ]));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $root . '\\probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        $output = str_replace("\r\n", "\n", $process->getOutput());

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $output);
        self::assertSame('10', trim((string) file_get_contents($root . '\\launches.txt')), $output);
        $restart = strpos($output, "[run-app] intent 'restart' received\n");
        self::assertIsInt($restart, 'The restart never happened: ' . $output);
        self::assertStringContainsString('(failed start 4 of 5)', substr($output, 0, $restart), 'Four failed starts come before the restart.');

        preg_match_all('/failed start (\d) of 5|(\d) times in a row/', substr($output, $restart), $counts);
        self::assertSame(
            ['failed start 1 of 5', 'failed start 2 of 5', 'failed start 3 of 5', 'failed start 4 of 5', '5 times in a row'],
            $counts[0],
            'After a restart the count starts again at one: ' . $output,
        );
        self::assertStringEndsWith("supervisor exit 1\n", $output);
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
