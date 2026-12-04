<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A startup report older than the supervisor's served marker reads as no problem, also while
 * another account holds the report, or the marker, open.
 *
 * It runs `deploy/windows/startup-issue.ps1` under Windows PowerShell on a folder it makes, and
 * reads where the supervisor and the installer use the marker.
 */
final class WindowsStartupServedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SCRIPT = 'deploy/windows/startup-issue.ps1';

    public function testAReportOlderThanTheServedMarkerIsNoProblem(): void
    {
        $root = $this->windowsDirectory('startup-served');

        $answers = $this->ps($root, [
            '$answers = @()',
            '$null = Write-StartupIssue $root "Port 7676 is held by standin.exe (pid 4242)."',
            '$answers += "reported: " + (Read-StartupIssue $root)',
            '[System.Threading.Thread]::Sleep(50)',
            '$answers += "served: " + (Write-StartupServed $root)',
            '$answers += "after serving: [" + (Read-StartupIssue $root) + "] [" + (Read-StartupIssueAfter $root ([DateTime]::UtcNow.AddMinutes(-1))) + "]"',
            '[System.Threading.Thread]::Sleep(50)',
            '$null = Write-StartupIssue $root "A newer problem."',
            '$answers += "newer: " + (Read-StartupIssue $root) + ", marker " + (Test-Path -LiteralPath (Get-StartupServedPath $root))',
        ]);

        self::assertSame([
            'reported: Port 7676 is held by standin.exe (pid 4242).',
            'served: True',
            'after serving: [] []',
            'newer: A newer problem., marker False',
        ], $answers);
    }

    /**
     * Another account holds the old report open, so it can be neither replaced nor removed, and
     * holds the marker open too. The supervisor still marks the report as served.
     */
    public function testAReportAndMarkerHeldOpenStillReadAsServed(): void
    {
        $root = $this->windowsDirectory('startup-served-held');

        $answers = $this->ps($root, [
            '$answers = @()',
            '$null = Write-StartupServed $root',
            '[System.Threading.Thread]::Sleep(50)',
            '$null = Write-StartupIssue $root "Port 7676 is held by standin.exe (pid 4242)."',
            '$null = Write-StartupServed $root',
            '[System.Threading.Thread]::Sleep(50)',
            '$null = Write-StartupIssue $root "The problem another account holds open."',
            '$report = [System.IO.File]::Open((Get-StartupIssuePath $root), "Open", "Read", "Read")',
            '$marker = $null',
            'try {',
            '    $answers += "pinned: " + (Read-StartupIssue $root)',
            '    Clear-StartupIssue $root',
            '    $answers += "after a clear: " + (Read-StartupIssue $root)',
            '    $null = Write-StartupServed $root',
            '    $marker = [System.IO.File]::Open((Get-StartupServedPath $root), "Open", "Read", "Read")',
            '    [System.Threading.Thread]::Sleep(50)',
            '    $null = Write-StartupIssue $root "A problem written while both are held." 2>$null',
            '    $answers += "served while held: " + (Write-StartupServed $root)',
            '    $answers += "after serving: [" + (Read-StartupIssue $root) + "]"',
            '} finally {',
            '    $report.Dispose()',
            '    if ($marker) { $marker.Dispose() }',
            '}',
        ]);

        self::assertSame([
            'pinned: The problem another account holds open.',
            'after a clear: The problem another account holds open.',
            'served while held: True',
            'after serving: []',
        ], $answers);
    }

    /**
     * A rename holds a file open with delete access for a moment after its new name is there. A
     * reader that does not share deletion is refused in that moment, as Get-Content is here, and
     * one that does reads the report and the supervisor's other renamed files.
     */
    public function testAFileARenameStillHoldsIsRead(): void
    {
        $root = $this->windowsDirectory('startup-served-renamed');

        $answers = $this->ps($root, [
            '$null = Write-StartupIssue $root "Port 7676 is held."',
            '$path = Get-StartupIssuePath $root',
            'Add-Type -TypeDefinition \'using System; using System.Runtime.InteropServices; using Microsoft.Win32.SafeHandles; public static class Renaming { [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] public static extern SafeFileHandle CreateFileW(string path, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template); }\'',
            // DELETE, SYNCHRONIZE, and FILE_READ_ATTRIBUTES, every sharing mode, OPEN_EXISTING, as MoveFileEx opens its source.
            '$held = [Renaming]::CreateFileW($path, 0x110080, 7, [IntPtr]::Zero, 3, 0, [IntPtr]::Zero)',
            '$answers = @("held: " + (-not $held.IsInvalid))',
            'try { $answers += "Get-Content: " + (Get-Content -LiteralPath $path -Raw -ErrorAction Stop) } catch { $answers += "Get-Content: " + $_.Exception.GetType().Name }',
            '$answers += "shared: " + (Read-SharedText $path).Trim()',
            '$answers += "report: " + (Read-StartupIssue $root)',
            '$held.Dispose()',
        ]);

        self::assertSame(['held: True', 'Get-Content: IOException', 'shared: Port 7676 is held.', 'report: Port 7676 is held.'], $answers);

        $supervisor = $this->read('deploy/run-app.ps1');
        self::assertSame(2, substr_count($supervisor, 'Read-SharedText $intentFile'), 'The power intent is renamed into place too.');
        self::assertDoesNotMatchRegularExpression('/Get-Content\b[^\n]*\$intentFile/', $supervisor);
    }

    /** The supervisor marks the report as served once its server binds the port alone. */
    public function testTheSupervisorMarksTheReportServedOnceItsServerBindsAlone(): void
    {
        $supervisor = $this->read('deploy/run-app.ps1');
        $bound = (int) strpos($supervisor, 'Write-StageTime "binding port $webPortForIssue"');
        $exited = (int) strpos($supervisor, 'if ($server.HasExited) {', $bound);
        self::assertGreaterThan(0, $bound);
        $afterBind = substr($supervisor, $bound, $exited - $bound);

        $alone = strpos($afterBind, '} elseif (-not $script:keepStartupIssueWhileServing) {');
        self::assertIsInt($alone, 'A server alone on its port marks nothing, unless a render problem stays shown while it serves.');
        self::assertGreaterThan((int) strpos($afterBind, '} elseif ($sharers.Count -gt 0) {'), $alone);
        self::assertStringContainsString('Publish-Served', substr($afterBind, $alone));

        $publish = (int) strpos($supervisor, "\nfunction Publish-Served {");
        self::assertGreaterThan(0, $publish);
        $body = substr($supervisor, $publish, (int) strpos($supervisor, "\n}\n", $publish) - $publish);
        self::assertLessThan(
            (int) strpos($body, 'Clear-StartupIssue $DataDir'),
            (int) strpos($body, 'Write-StartupServed $DataDir'),
            'The marker comes first, because a report held open cannot be cleared.',
        );
    }

    /** A report from before the supervisor started is not its answer, and only its own marker says that it serves. */
    public function testSetupWaitsForTheStartedSupervisorsOwnAnswer(): void
    {
        $root = $this->windowsDirectory('startup-answer');

        $answers = $this->ps($root, [
            '$answers = @()',
            '$null = Write-StartupIssue $root "Port 7676 is held, from before the start."',
            '[System.Threading.Thread]::Sleep(50)',
            '$after = [DateTime]::UtcNow',
            '[System.Threading.Thread]::Sleep(50)',
            '$answers += "a stale report: [" + (Wait-StartupAnswer $root $after 1) + "]"',
            'Clear-StartupIssue $root',
            '$answers += "no report: [" + (Wait-StartupAnswer $root $after 1) + "]"',
            '$null = Write-StartupIssue $root "Port 7676 is held."',
            '$answers += "its report: [" + (Wait-StartupAnswer $root $after 1) + "]"',
            '[System.Threading.Thread]::Sleep(50)',
            '$null = Write-StartupServed $root',
            '$answers += "its marker: [" + (Wait-StartupAnswer $root $after 1) + "]"',
        ]);

        self::assertSame(['a stale report: []', 'no report: []', 'its report: [issue]', 'its marker: [served]'], $answers);
    }

    /** The installer reads the report as startup-issue.ps1 does, after the marker. */
    public function testTheInstallerReadsAReportOnlyWhenItIsNewerThanTheMarker(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        $reader = (int) strpos($iss, "\nfunction StartupIssueText(): String;");
        self::assertGreaterThan(0, $reader);
        $body = substr($iss, $reader, (int) strpos($iss, "\nend;\n", $reader) - $reader);
        self::assertStringContainsString(
            "if LastWriteTime(DataRootPath() + '\\runtime\\startup\\served') > LastWriteTime(StartupIssuePath()) then\n    Exit;",
            $body,
        );
        self::assertSame(1, substr_count($iss, 'LoadStringsFromFile(StartupIssuePath()'), 'Every report the installer shows comes through StartupIssueText.');
        self::assertSame(2, substr_count($iss, 'IssueText := StartupIssueText();'));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function ps(string $root, array $lines): array
    {
        file_put_contents($root . '\\probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '. "' . dirname(__DIR__, 3) . '/' . self::SCRIPT . '"',
            '$root = Join-Path $PSScriptRoot "data"',
            ...$lines,
            'Set-Content -LiteralPath (Join-Path $PSScriptRoot "answers.txt") -Value $answers',
            '',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $root . '\\probe.ps1']);
        $process->setTimeout(null);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return explode("\r\n", trim((string) file_get_contents($root . '\\answers.txt')));
    }

    private function windowsDirectory(string $prefix): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The script runs under Windows PowerShell.');
        }

        $root = str_replace('/', '\\', $this->createTemporaryDirectory($prefix));
        mkdir($root . '\\data\\runtime\\startup', 0777, true);

        return $root;
    }

    private function read(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }
}
