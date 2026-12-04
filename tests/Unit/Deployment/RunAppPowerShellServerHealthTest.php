<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `deploy/run-app.ps1` asks the server it supervises for /api/health once a minute while the
 * server serves, as `deploy/run-app.sh` does.
 *
 * The server starts its background runner again only when it boots and when it serves a
 * request, so on the Windows service and the Desktop shape a runner that stopped while nobody
 * opened a page stayed down, and no schedule fired. The behavioral half runs the script's own
 * function under Windows PowerShell against a listener in the same script, and the wiring half
 * reads where the watch loop calls it.
 */
final class RunAppPowerShellServerHealthTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    public function testTheHealthRequestReachesTheServersPortAndGivesUpOnASilentServer(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }
        $dir = $this->createTemporaryDirectory('run-app-ps1-health');
        file_put_contents($dir . '/functions.ps1', $this->functionSource('Request-ServerHealth') . "\n");
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            '$runnerCheckWaitMilliseconds = 500',
            '$listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 0)',
            '$listener.Start()',
            '$port = ([System.Net.IPEndPoint] $listener.LocalEndpoint).Port',
            '$clock = [System.Diagnostics.Stopwatch]::StartNew()',
            'Request-ServerHealth $port',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "waited.txt") -Value ([int] $clock.ElapsedMilliseconds)',
            '$client = $listener.AcceptTcpClient()',
            '$reader = [System.IO.StreamReader]::new($client.GetStream(), [System.Text.Encoding]::ASCII)',
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "request.txt") -Value $reader.ReadLine()',
            '$client.Close()',
            '$listener.Stop()',
            'Request-ServerHealth $port',
            '',
        ]));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '/probe.ps1']);
        $process->setTimeout(60);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        self::assertSame("GET /api/health HTTP/1.0\r\n", file_get_contents($dir . '/request.txt'));
        self::assertLessThan(5000, (int) file_get_contents($dir . '/waited.txt'), 'A server that does not answer holds the loop only for the wait.');
    }

    public function testTheWatchLoopAsksOnceAMinuteOnlyWhileTheServerServes(): void
    {
        $source = $this->source();

        self::assertMatchesRegularExpression('/\n\$runnerCheckSeconds = 60\n/', $source);
        self::assertMatchesRegularExpression(
            '/\n\s*if \(\$null -ne \$servingSince -and \$healthAskedAt\.Elapsed\.TotalSeconds -ge \$runnerCheckSeconds\) \{\n\s*\$healthAskedAt\.Restart\(\)\n\s*Request-ServerHealth \$webPortForIssue\n\s*\}\n/',
            $source,
        );
        $intent = (int) strpos($source, '$intent = Read-AndClearIntent' . "\n" . '        if ($null -ne $intent) {');
        $ask = (int) strpos($source, 'Request-ServerHealth $webPortForIssue');
        self::assertGreaterThan($intent, $ask, 'An intent is read before the server is asked, so a stop never waits on the answer.');
    }

    private function source(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT));
    }

    /** A function's code from its declaration to the closing brace in column 0. */
    private function functionSource(string $name): string
    {
        $source = $this->source();
        $start = strpos($source, "\nfunction {$name}");
        self::assertNotFalse($start, "run-app.ps1 declares {$name}.");
        $end = strpos($source, "\n}\n", $start);
        self::assertNotFalse($end);

        return substr($source, $start + 1, $end - $start + 2);
    }
}
