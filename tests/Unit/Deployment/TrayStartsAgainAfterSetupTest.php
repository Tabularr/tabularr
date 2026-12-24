<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Setup closes the Tabularr tray icon of every signed-in person before it replaces the files, and
 * `deploy/windows/start-tray-again.ps1` starts each again afterwards where nothing else of Setup does.
 *
 * A Setup in session 0, which is where the Windows service on Local System runs its own update and
 * where a management tool runs a silent install, cannot start a program in a person's session, so on
 * a Windows 11 lab guest every icon stayed closed until its person signed in again. Setup's sweep now
 * writes the session and the account of each icon it closes, and the script registers a one-time
 * scheduled task of each such account, which Task Scheduler runs in that person's session, opens the
 * tray's Startup shortcut there, and removes the task.
 */
final class TrayStartsAgainAfterSetupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SWEEP = __DIR__ . '/../../../deploy/windows/stop-install-processes.ps1';

    private const string SCRIPT = __DIR__ . '/../../../deploy/windows/start-tray-again.ps1';

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /** Setup's own sweep is told where to write the icons it closes, a file in Setup's temporary folder. */
    public function testSetupsSweepWritesTheIconsItCloses(): void
    {
        $iss = self::read('deploy/windows/installer/tabularr.iss');
        $sweep = substr($iss, (int) strpos($iss, "SweepScript := ExpandConstant('{tmp}\\sweep-install-processes.ps1');"), 500);

        self::assertStringContainsString("-IconsAlone -ClosedList \"' + ClosedTrayIconsList()", $sweep);
        self::assertStringContainsString("Result := ExpandConstant('{tmp}\\closed-tray-icons.txt');", $iss);

        $script = self::read('deploy/windows/stop-install-processes.ps1');
        self::assertStringContainsString("Stop-TabularrTrayIcons -AppRoot \$StopIn -ClosedList \$ClosedList | Out-Null", $script);
        self::assertStringContainsString("-MethodName GetOwnerSid", $script);
    }

    /** One line for each icon, its session and its account, and none for an icon whose account is not known. */
    public function testTheListNamesTheSessionAndTheAccountOfEachIcon(): void
    {
        $answer = $this->probe(self::SWEEP, <<<'PS'
            $lines = @(Format-TabularrSessionLines -Closed @(
                @{ Id = 10; SessionId = 1; Sid = 'S-1-5-21-1-2-3-1001' },
                @{ Id = 11; SessionId = 2; Sid = 'S-1-12-1-4-5-6-7' },
                @{ Id = 12; SessionId = 3; Sid = '' }
            ))
            @{ lines = $lines }
            PS);

        self::assertSame(["1\tS-1-5-21-1-2-3-1001", "2\tS-1-12-1-4-5-6-7"], $answer['lines']);
    }

    /**
     * Each account is started once, outside Setup's own session when Setup starts that one itself, and
     * never in session 0 or for a line that is not a session and an account.
     */
    public function testEachAccountIsStartedOnceOutsideTheSessionSetupStartsItself(): void
    {
        $dir = $this->createTemporaryDirectory('tray-again');
        file_put_contents($dir . '/closed.txt', implode("\n", [
            "1\tS-1-5-21-1-2-3-1001",
            "2\tS-1-5-21-1-2-3-1002",
            "3\tS-1-5-21-1-2-3-1002",
            "0\tS-1-5-18",
            "4\tS-1-5-21-1-2-3-1003; calc.exe",
            "five\tS-1-5-21-1-2-3-1004",
            '',
        ]));
        $list = str_replace("'", "''", $dir . '/closed.txt');
        $answer = $this->probe(self::SCRIPT, <<<PS
            @{
                all     = @(Get-TabularrAccountsInList -List '{$list}' -ExceptSession -1)
                notOwn  = @(Get-TabularrAccountsInList -List '{$list}' -ExceptSession 2)
                missing = @(Get-TabularrAccountsInList -List '{$list}.gone' -ExceptSession -1)
            }
            PS);

        self::assertSame(['S-1-5-21-1-2-3-1001', 'S-1-5-21-1-2-3-1002'], $answer['all']);
        self::assertSame(['S-1-5-21-1-2-3-1001', 'S-1-5-21-1-2-3-1002'], $answer['notOwn'], 'The account has another session Setup does not start.');
        self::assertSame([], $answer['missing']);
    }

    /**
     * A person who signed out while Setup ran gets no task, because Windows never runs one of theirs and
     * Setup would wait the whole time for it, with every other person waiting behind. A session that still
     * runs programs is a signed-in one, and so is an account whose desktop runs in another session now.
     */
    public function testAPersonWhoSignedOutIsPassedOver(): void
    {
        $dir = $this->createTemporaryDirectory('signed-out');
        $list = str_replace("'", "''", $dir . '/closed.txt');
        $answer = $this->probe(self::SCRIPT, <<<PS
            \$own = [string](Get-Process -Id \$PID).SessionId
            \$others = @(Get-CimInstance Win32_Process -Filter "Name='explorer.exe'" | ForEach-Object { Get-TabularrProcessSid -Process \$_ } | Where-Object { \$_ -ne '' })
            \$desktop = if (\$others.Count -gt 0) { \$others[0] } else { '' }
            [System.IO.File]::WriteAllLines('{$list}', [string[]] @("99999`tS-1-5-21-1-2-3-1001", "\$own`tS-1-5-21-1-2-3-1002", "99999`t\$desktop"))
            @{
                gone     = Test-TabularrSignedOut -List '{$list}' -Sid 'S-1-5-21-1-2-3-1001'
                there    = Test-TabularrSignedOut -List '{$list}' -Sid 'S-1-5-21-1-2-3-1002'
                returned = \$desktop -ne '' -and (Test-TabularrSignedOut -List '{$list}' -Sid \$desktop)
            }
            PS);

        self::assertSame([true, false, false], [$answer['gone'], $answer['there'], $answer['returned']]);

        foreach (['deploy/windows/start-tray-again.ps1' => 'signed out after Setup closed the tray icon, so it was not started again.',
            'deploy/windows/open-windows-again.ps1' => 'signed out after Setup closed the window, so it was not opened again.'] as $script => $line) {
            file_put_contents($dir . '/closed.txt', "99999\tS-1-5-21-1-2-3-1001\n");
            file_put_contents($dir . '/tray.lnk', '');
            $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', (string) realpath($script), '-List', $dir . '\closed.txt',
                ...str_contains($script, 'tray') ? ['-Shortcut', $dir . '\tray.lnk'] : []]);
            $process->setTimeout(120);
            $process->run();
            self::assertSame('S-1-5-21-1-2-3-1001 ' . $line, trim($process->getOutput()));
        }
    }

    /**
     * The task runs as the person, in their session and without administrator rights, opens the tray's
     * Startup shortcut through explorer.exe as the finish page's entry does, so no console shows, and is
     * one Windows deletes itself once its one run time has passed, should Setup not remove it.
     */
    public function testTheTaskRunsAsThePersonInTheirSessionAndRemovesItself(): void
    {
        $answer = $this->probe(self::SCRIPT, <<<'PS'
            $sid = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
            $task = New-TabularrPersonTask -Sid $sid -Shortcut 'C:\ProgramData\Microsoft\Windows\Start Menu\Programs\StartUp\Tabularr Tray.lnk'
            @{
                name      = Get-TabularrTrayTaskName -Sid 'S-1-5-21-1-2-3-1001'
                execute   = $task.Action.Execute
                argument  = $task.Action.Arguments
                logonType = [string]$task.Principal.LogonType
                runLevel  = [string]$task.Principal.RunLevel
                userId    = $task.Principal.UserId
                me        = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
                delete    = $task.Settings.DeleteExpiredTaskAfter
                ends      = [bool]$task.Trigger.EndBoundary
            }
            PS);

        self::assertSame('Tabularr Tray Icon S-1-5-21-1-2-3-1001', $answer['name']);
        self::assertSame('explorer.exe', $answer['execute']);
        self::assertSame('"C:\ProgramData\Microsoft\Windows\Start Menu\Programs\StartUp\Tabularr Tray.lnk"', $answer['argument']);
        self::assertSame('Interactive', $answer['logonType']);
        self::assertSame('Limited', $answer['runLevel']);
        self::assertSame($answer['me'], $answer['userId']);
        self::assertSame('PT0S', $answer['delete']);
        self::assertTrue($answer['ends']);

        $script = self::read('deploy/windows/person-task.ps1');
        self::assertStringContainsString('Start-ScheduledTask -TaskName $Name -TaskPath', $script);
        self::assertStringContainsString('Unregister-ScheduledTask -TaskName $Name -TaskPath', $script);
        self::assertStringNotContainsString('Add-MpPreference', $script);
    }

    /**
     * Setup runs the script once the install finished, where the person kept the tray icon, and leaves
     * out its own session only when another of its entries starts the icon there: the finish page, or
     * an update Tabularr started in the person's session.
     */
    public function testSetupStartsTheIconsAgainOnceTheInstallFinished(): void
    {
        $iss = self::read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString("  if ResultCode = 0 then\n  begin\n    StartDesktopAgainAfterInAppUpdate();\n    StartTrayAgainAfterTrayUpdate();\n    StartTrayAgainInOtherSessions();\n  end;", $iss);
        $procedure = substr($iss, (int) strpos($iss, 'procedure StartTrayAgainInOtherSessions();'), 1800);
        self::assertStringContainsString("if not WizardIsTaskSelected('trayicon') or not FileExists(ClosedTrayIconsList()) then", $procedure);
        self::assertStringContainsString("deploy\\windows\\start-tray-again.ps1", $procedure);
        self::assertStringContainsString("if RunsInAPersonsSession() and (not WizardSilent or (ExpandConstant('{param:UPDATEOUTCOME|}') <> '')) then", $procedure);
        self::assertStringContainsString('ewWaitUntilTerminated', $procedure);
    }

    /**
     * Dot-sources a script into a probe and returns what the code gives back.
     *
     * @return array<string, mixed>
     */
    private function probe(string $script, string $code): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Setup and its PowerShell run on Windows.');
        }
        $dir = $this->createTemporaryDirectory('tray-again-probe');
        file_put_contents($dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. ' . "'" . str_replace("'", "''", (string) realpath($script)) . "'",
            '$answer = & {',
            $code,
            '}',
            'ConvertTo-Json -InputObject $answer -Depth 6 -Compress',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $dir . '\probe.ps1']);
        $process->setTimeout(120);
        $process->run();
        $output = trim($process->getOutput());
        self::assertSame(0, $process->getExitCode(), $output . $process->getErrorOutput());
        $lines = preg_split('/\R/', $output) ?: [];
        $answer = json_decode((string) end($lines), true);
        self::assertIsArray($answer, $output . $process->getErrorOutput());

        /** @var array<string, mixed> $answer */
        return $answer;
    }
}
