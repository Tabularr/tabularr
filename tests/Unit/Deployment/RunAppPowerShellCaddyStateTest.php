<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Each FrankenPHP that `deploy/run-app.ps1` starts keeps Caddy's data and config under its own
 * data root, so Mercure's transport file is not shared with another instance of the same account.
 *
 * The behavioral half runs the script's own `Set-CaddyStateDirectory` under Windows PowerShell.
 * The wiring half reads the script, because the call has to come before the server starts.
 */
final class RunAppPowerShellCaddyStateTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/run-app.ps1';

    public function testCaddyStateFoldersAreTheDataRootsRuntimeFolder(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('run-app.ps1 runs under Windows PowerShell.');
        }

        $dir = $this->createTemporaryDirectory('run-app-ps1-caddy-state');
        $runtime = $dir . '\\data root\\runtime';
        file_put_contents($dir . '/functions.ps1', $this->function());
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$env:XDG_DATA_HOME = $null',
            '$env:XDG_CONFIG_HOME = $null',
            '. (Join-Path $PSScriptRoot "functions.ps1")',
            'Set-CaddyStateDirectory ' . "'" . str_replace("'", "''", $runtime) . "'",
            '[Console]::Out.Write($env:XDG_DATA_HOME + "|" + $env:XDG_CONFIG_HOME)',
            '',
        ]));

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $dir . '/probe.ps1',
        ]);
        $process->setTimeout(null);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertSame($runtime . '|' . $runtime, $process->getOutput());
    }

    public function testTheSupervisorSetsTheFoldersForItsOwnRuntimeBeforeTheServerStarts(): void
    {
        $source = $this->source();

        $runtimeAt = strpos($source, "\$runtimeDir = Join-Path \$DataDir 'runtime'");
        $callAt = strpos($source, "\nSet-CaddyStateDirectory \$runtimeDir\n");
        $serverAt = strpos($source, "\$Command = @(\$FrankenPhp, 'run', '--config', \$Caddyfile)");
        self::assertIsInt($runtimeAt, 'run-app.ps1 no longer derives the runtime folder from the data root.');
        self::assertIsInt($callAt, 'run-app.ps1 must point Caddy at the runtime folder.');
        self::assertIsInt($serverAt, 'run-app.ps1 no longer builds the FrankenPHP command this test reads.');
        self::assertLessThan($callAt, $runtimeAt);
        self::assertLessThan($serverAt, $callAt, 'The folders have to be set before FrankenPHP starts.');
    }

    private function source(): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        self::assertIsString($source);

        return $source;
    }

    private function function(): string
    {
        $source = $this->source();
        $start = strpos($source, 'function Set-CaddyStateDirectory');
        self::assertIsInt($start, 'run-app.ps1 no longer defines Set-CaddyStateDirectory.');
        $end = strpos($source, "\n}\n", $start);
        self::assertIsInt($end);

        return substr($source, $start, $end - $start + 3);
    }
}
