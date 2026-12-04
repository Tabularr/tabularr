<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Start menu and the tray see the service also for an account that may not read it, so
 * neither says that Tabularr is not installed.
 *
 * It runs `deploy/windows/app-port.ps1` under Windows PowerShell with a service controller that
 * refuses as Windows does.
 */
final class WindowsServiceRegistrationReadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    #[TestWith([0, true, 'service'], 'a service the account may read')]
    #[TestWith([5, true, 'service'], 'a service the account may not read')]
    #[TestWith([1060, false, 'none'], 'no service')]
    #[TestWith([5, false, 'none'], 'an account that may ask the service manager nothing')]
    public function testTheShapeIsReadWithAndWithoutTheRightToReadTheService(int $error, bool $registered, string $shape): void
    {
        $answers = $this->ask($error, $registered);

        self::assertSame(['shape: ' . $shape, 'task asked: ' . ($shape === 'service' ? 'False' : 'True')], $answers);
    }

    /** The service manager's refusal is read through the same helper the start uses. */
    public function testTheStarterTakesTheShapeFromTheOneHelper(): void
    {
        $root = dirname(__DIR__, 3) . '/deploy/windows/';
        self::assertStringContainsString('$installShape = Get-TabularrInstallShape', (string) file_get_contents($root . 'start-app.ps1'));
        self::assertMatchesRegularExpression(
            '/if \(HasError\(failure, ErrorAccessDenied\) && ServiceStartType\(\) >= 0\)\s*\{\s*seen\.Shape = "service";/',
            (string) file_get_contents($root . 'shell/tray/Supervisor.cs'),
            'The tray reads a refusal the same way.',
        );
        self::assertStringContainsString("\n. (Join-Path \$PSScriptRoot 'service-control.ps1')\n", str_replace("\r", '', (string) file_get_contents($root . 'app-port.ps1')));
    }

    /** @return list<string> */
    private function ask(int $error, bool $registered): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('app-port.ps1 runs under Windows PowerShell.');
        }

        $dir = $this->createTemporaryDirectory('service-registration');
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            ". '" . dirname(__DIR__, 3) . '/deploy/windows/app-port.ps1' . "'",
            '$script:asked = $false',
            'function New-Object([string] $TypeName, $ArgumentList) {',
            '    $controller = Microsoft.PowerShell.Utility\New-Object psobject',
            '    $controller | Add-Member ScriptMethod Dispose { }',
            '    $controller | Add-Member ScriptMethod get_Status { if (' . $error . ' -ne 0) { throw [System.InvalidOperationException]::new("Cannot open tabularr service.", [System.ComponentModel.Win32Exception]::new(' . $error . ')) }; "Running" }',
            '    return $controller',
            '}',
            'function Test-Path { param([string] $LiteralPath) return $LiteralPath -eq "HKLM:\SYSTEM\CurrentControlSet\Services\tabularr" -and $' . ($registered ? 'true' : 'false') . ' }',
            'function Get-ScheduledTask { $script:asked = $true; throw "no task" }',
            '$shape = Get-TabularrInstallShape',
            '"shape: $shape"',
            '"task asked: $script:asked"',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '/probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return explode("\n", trim(str_replace("\r", '', $process->getOutput())));
    }
}
