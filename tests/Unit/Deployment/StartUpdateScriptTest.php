<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * `deploy/windows/start-update.ps1`, which starts the update's Setup through Windows' administrator
 * prompt on the Desktop shape.
 *
 * A person's No to the prompt is Windows error 1223, and the script turns it into its own sentence.
 * Windows PowerShell 5.1's Start-Process reports the No as an InvalidOperationException that carries
 * no error code, which a lab guest showed as "This command cannot be run due to the error: The
 * operation was canceled by the user.", so the script starts Setup with Process.Start, whose
 * Win32Exception carries 1223.
 *
 * Setup ends TabularrRun.exe, whose job object ends every process in it, and an elevated Setup
 * started from inside the job is in it, which on a lab guest left Setup ended halfway with the
 * Desktop task removed. So the copy the server starts hands Setup's start to a one-time task of
 * the signed-in person, which Task Scheduler starts outside the job.
 */
final class StartUpdateScriptTest extends TestCase
{
    private static function script(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/start-update.ps1');
    }

    public function testSetupStartsThroughProcessStartSoANoCarriesItsCode(): void
    {
        $script = self::script();

        self::assertStringContainsString('[System.Diagnostics.Process]::Start($info)', $script);
        self::assertStringContainsString("\$info.Verb = 'runas'", $script);
        self::assertStringContainsString('$info.UseShellExecute = $true', $script);
        self::assertStringNotContainsString('Start-Process -FilePath $Setup', $script);
    }

    public function testTheServersCopyHandsSetupToATaskOutsideTheJobAndWaitsForAnOutcome(): void
    {
        $script = self::script();

        self::assertStringContainsString("New-ScheduledTaskPrincipal -UserId \$self -LogonType Interactive -RunLevel Limited", $script);
        self::assertStringContainsString("Register-ScheduledTask -TaskName \$taskName -TaskPath '\\'", $script);
        self::assertStringContainsString('-FromTask', $script);
        self::assertStringContainsString("while (-not (Test-Path -LiteralPath \$Outcome)", $script);

        $fromTask = substr($script, (int) strpos($script, '# The task has done its part'));
        self::assertStringStartsWith('# The task has done its part once it started this copy', $fromTask);
        self::assertLessThan(
            (int) strpos($fromTask, '[System.Diagnostics.Process]::Start($info)'),
            (int) strpos($fromTask, 'Unregister-ScheduledTask -TaskName $taskName'),
            'The task removes itself before it starts Setup, so nothing of it stays behind.',
        );
    }

    /**
     * The task starts its copy through a copy of TabularrRun.exe beside Setup, which opens no console
     * where powershell.exe opens one before it hides it. A copy, because Setup replaces the one in
     * the program folder and ends every TabularrRun.exe there, whose job would end Setup with it.
     */
    public function testTheTaskStartsItsCopyThroughACopyOfTabularrRunThatOpensNoConsole(): void
    {
        $script = self::script();

        self::assertStringContainsString("Join-Path \$PSScriptRoot 'shell\\TabularrRun.exe'", $script);
        self::assertStringContainsString("Join-Path (Split-Path -Parent \$Setup) 'TabularrRun.exe'", $script);
        self::assertMatchesRegularExpression('/New-ScheduledTaskAction -Execute \$launcher -Argument \$argument/', $script);
        self::assertStringNotContainsString("New-ScheduledTaskAction -Execute 'powershell.exe'", $script);
    }

    public function testANoIsTheSentenceThatSaysSo(): void
    {
        $script = self::script();

        self::assertMatchesRegularExpression('/if \(\$code -eq 1223\) \{\s+Write-TabularrUpdateRefusal \'You answered No when Windows asked to allow the installer, so nothing was installed.\'/', $script);
    }
}
