<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Setup closes the program folder to accounts that are not administrators before it runs
 * anything from it.
 *
 * The behavioral half runs `deploy/windows/installer/lock-program-folder.ps1` under Windows
 * PowerShell on folders it makes, elevated, since only an administrator may hand a folder to
 * Administrators. The wiring half reads the installer scripts.
 */
final class WindowsProgramFolderLockTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsPowerShell;

    private const string SCRIPT = 'deploy/windows/installer/lock-program-folder.ps1';

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /** A folder only administrators own and change is reported closed and left as it is. */
    public function testAFolderOnlyAdministratorsChangeIsLeftAsItIs(): void
    {
        $folder = $this->folder('closed');
        $this->ps("& icacls.exe '{$folder}' /setowner '*S-1-5-32-544' /C /Q | Out-Null; & icacls.exe '{$folder}' /inheritance:r /grant '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-32-545:(OI)(CI)RX' /C /Q | Out-Null; 'ok'");
        $before = $this->ps("(Get-Acl -LiteralPath '{$folder}').Sddl");

        [$code, $report] = $this->lock($folder);

        self::assertSame(0, $code, $report);
        self::assertStringContainsString('is closed to accounts that are not administrators', $report);
        self::assertSame($before, $this->ps("(Get-Acl -LiteralPath '{$folder}').Sddl"));
    }

    /**
     * A folder another account owns and may change becomes Administrators', with what it
     * holds, and keeps Program Files' entries alone, so a file inside inherits them.
     */
    public function testAFolderAnotherAccountMayChangeIsClosed(): void
    {
        $folder = $this->folder('open');
        $script = $folder . '\\deploy\\run-app.ps1';
        mkdir(dirname($script), 0777, true);
        file_put_contents($script, "'app'\n");
        $this->ps("& icacls.exe '{$folder}' /grant '*S-1-5-11:(OI)(CI)M' /C /Q | Out-Null; & icacls.exe '{$script}' /grant '*S-1-5-32-545:F' /C /Q | Out-Null; & icacls.exe '{$folder}' /setowner '*S-1-5-32-545' /T /C /Q | Out-Null; 'ok'");
        self::assertNotSame('', $this->openings($folder));

        [$code, $report] = $this->lock($folder);

        self::assertSame(10, $code, $report);
        self::assertStringContainsString('was open to other accounts', $report);
        self::assertSame('', $this->openings($folder));
        self::assertSame('S-1-5-32-544', $this->ps("(Get-Acl -LiteralPath '{$script}').GetOwner([System.Security.Principal.SecurityIdentifier]).Value"));
        self::assertSame(
            'S-1-15-2-1 ReadAndExecute, Synchronize|S-1-15-2-2 ReadAndExecute, Synchronize|S-1-5-18 FullControl|S-1-5-32-544 FullControl|S-1-5-32-545 ReadAndExecute, Synchronize',
            $this->entries($folder, explicit: true),
        );
        self::assertSame('', $this->entries($script, explicit: true), 'The file keeps no entry of its own.');
        self::assertStringNotContainsString('S-1-5-11', $this->entries($script, explicit: false));
    }

    /** The service manifest, which can hold a password, stays closed to Users after the reset. */
    public function testTheServiceManifestStaysClosedWhenTheFolderIsClosed(): void
    {
        $folder = $this->folder('manifest');
        $manifest = $folder . '\\deploy\\windows\\service\\tabularr.xml';
        mkdir(dirname($manifest), 0777, true);
        file_put_contents($manifest, "<service/>\n");
        $this->ps("& icacls.exe '{$folder}' /grant '*S-1-5-11:(OI)(CI)M' /C /Q | Out-Null; 'ok'");

        [$code, $report] = $this->lock($folder);

        self::assertSame(10, $code, $report);
        $entries = $this->entries($manifest, explicit: false);
        self::assertStringContainsString('S-1-5-18 FullControl', $entries);
        self::assertStringNotContainsString('S-1-5-32-545', $entries);
        self::assertStringNotContainsString('S-1-5-11', $entries);
    }

    /**
     * An open folder holding a junction is refused before anything changes, so the folder the
     * junction names keeps its owner and its protected entries.
     */
    public function testAnOpenFolderHoldingAJunctionIsRefusedAndWhatItNamesIsUntouched(): void
    {
        $folder = $this->folder('linked');
        $elsewhere = dirname($folder) . '\\elsewhere';
        $secret = $elsewhere . '\\inner\\secret.txt';
        mkdir(dirname($secret), 0777, true);
        file_put_contents($secret, "secret\n");
        $this->ps("& icacls.exe '{$elsewhere}' /grant '*S-1-1-0:(OI)(CI)R' /C /Q | Out-Null; & icacls.exe '{$secret}' /inheritance:r /grant:r '*S-1-5-18:F' '*S-1-5-32-544:F' /C /Q | Out-Null; 'ok'");
        $this->ps("New-Item -ItemType Junction -Path '{$folder}\\link' -Target '{$elsewhere}' | Out-Null; & icacls.exe '{$folder}' /grant '*S-1-5-11:(OI)(CI)M' /C /Q | Out-Null; 'ok'");
        $before = $this->ps("(Get-Acl -LiteralPath '{$secret}').Sddl");
        $folderBefore = $this->ps("(Get-Acl -LiteralPath '{$folder}').Sddl");

        try {
            [$code, $report] = $this->lock($folder);
        } finally {
            // The temporary directory's removal unlinks entries, which a junction refuses.
            rmdir($folder . '\link');
        }

        self::assertSame(1, $code, $report);
        self::assertStringContainsString('holds a link to somewhere else', $report);
        self::assertStringContainsString($folder . '\\link', $report);
        self::assertSame($before, $this->ps("(Get-Acl -LiteralPath '{$secret}').Sddl"), 'The file the junction reaches was changed.');
        self::assertSame($folderBefore, $this->ps("(Get-Acl -LiteralPath '{$folder}').Sddl"), 'The folder was changed before it was refused.');
        self::assertStringNotContainsString('S-1-1-0', $this->entries($secret, explicit: false));
    }

    /** A folder above that another account may move is reported, and one it may only add to is not. */
    public function testAFolderAboveThatAnotherAccountMayMoveIsReported(): void
    {
        $parent = $this->folder('parent');
        $folder = $parent . '\\Tabularr';
        mkdir($folder);
        $trusted = "@('S-1-5-18', 'S-1-5-32-544', '" . $this->currentUserSid() . "')";

        $this->ps("& icacls.exe '{$parent}' /inheritance:r /grant \"\$(whoami):(OI)(CI)F\" '*S-1-5-11:(AD)' '*S-1-5-11:(OI)(CI)(IO)M' /C /Q | Out-Null; 'ok'");
        self::assertSame('', $this->ps("(Get-TabularrParentOpenings '{$folder}' {$trusted} | Where-Object { \$_ -like '*{$parent}*' }) -join '|'"));

        $this->ps("& icacls.exe '{$parent}' /grant '*S-1-5-11:M' /C /Q | Out-Null; 'ok'");
        self::assertStringContainsString(
            'S-1-5-11 may change ' . $parent,
            $this->ps("(Get-TabularrParentOpenings '{$folder}' {$trusted}) -join '|'"),
        );
    }

    /**
     * Setup closes the folder first, and runs no installed script, the installed PHP
     * included, from a folder that was open.
     */
    public function testSetupClosesTheFolderBeforeItRunsAnythingFromIt(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertMatchesRegularExpression(
            '~Source: "\{#StageDir\}\\\\deploy\\\\windows\\\\installer\\\\lock-program-folder\.ps1"; DestName: "setup-lock-program-folder\.ps1"; Flags: dontcopy~',
            $iss,
        );
        preg_match('/function StopAndPrepare.*?\nbegin\n(?<body>.*?)\nend;/s', $iss, $matches);
        $prepare = (string) ($matches['body'] ?? '');
        $lockAt = strpos($prepare, 'LockProgramFolder()');
        $downgradeAt = strpos($prepare, 'DowngradeCompatibilityError()');
        self::assertIsInt($lockAt);
        self::assertIsInt($downgradeAt);
        self::assertLessThan($downgradeAt, $lockAt);

        foreach (['LogonTaskScript', 'ServiceScript'] as $script) {
            self::assertMatchesRegularExpression('/if FileExists\(' . $script . '\) and not ProgramFolderWasOpen/', $prepare, $script);
        }
        // The tray icons close through setup.exe's own copy of the sweep, whether the folder was open or not.
        self::assertMatchesRegularExpression(
            '/SweepScript := ExpandConstant\(\'\{tmp\}\\\\sweep-install-processes\.ps1\'\);\s+Exec\(\'powershell\.exe\',\s+\'[^\']+-File "\' \+ SweepScript\s+\+ \'" -StopIn "\' \+ ExpandConstant\(\'\{app\}\'\) \+ \'" -IconsAlone -ClosedList "\' \+ ClosedTrayIconsList\(\)\s+\+ \'" -WindowList "\' \+ OpenWindowsList\(\) \+ \'"\',/',
            $prepare,
        );
        self::assertSame(2, preg_match_all('/ExpandConstant\(\'\{app\}\\\\[^\']+\.ps1\'\)/', $prepare), 'Setup runs two installed scripts here, and each has its check above.');
        self::assertMatchesRegularExpression('/if not ProgramFolderWasOpen then\s+CheckStarted := Exec/', $iss);
        self::assertMatchesRegularExpression('/if ResultCode = 10 then\s+ProgramFolderWasOpen := True\s+else if ResultCode <> 0 then\s+Result :=/', $iss);
    }

    /** @return array{int, string} the exit code and the report */
    private function lock(string $folder): array
    {
        $report = $folder . '.report.txt';
        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            dirname(__DIR__, 3) . '/' . self::SCRIPT, '-AppDir', $folder, '-Report', $report,
        ]);
        $process->setTimeout(null);
        $process->run();
        $text = is_file($report) ? (string) file_get_contents($report) : '';
        @unlink($report);

        return [(int) $process->getExitCode(), $text . $process->getErrorOutput()];
    }

    private function openings(string $folder): string
    {
        return $this->ps("(Get-TabularrFolderOpenings '{$folder}' (Get-TabularrTrustedSids)) -join '|'");
    }

    /** Each Allow entry as "SID rights", sorted, explicit ones or all of them. */
    private function entries(string $path, bool $explicit): string
    {
        $inherited = $explicit ? '$false' : '$true';

        return $this->ps(
            "((Get-Acl -LiteralPath '{$path}').GetAccessRules(\$true, {$inherited}, [System.Security.Principal.SecurityIdentifier])"
            . " | ForEach-Object { \"\$(\$_.IdentityReference.Value) \$(\$_.FileSystemRights)\" } | Sort-Object -Unique) -join '|'",
        );
    }

    private function currentUserSid(): string
    {
        return $this->ps('[System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value');
    }

    /** A new folder in the temporary directory, in Windows' own spelling. */
    private function folder(string $name): string
    {
        $this->requireElevatedWindows();

        $root = str_replace('/', '\\', $this->createTemporaryDirectory('program-folder'));
        $folder = $root . '\\' . $name;
        mkdir($folder);

        return $folder;
    }

    private function requireElevatedWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The script runs under Windows PowerShell.');
        }
        $elevated = $this->ps('([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)');
        if ($elevated !== 'True') {
            self::markTestSkipped('Handing a folder to Administrators needs an elevated process.');
        }
    }

    /** Runs one PowerShell expression after dot-sourcing the script, and returns its output. */
    private function ps(string $expression): string
    {
        return $this->powerShell(self::SCRIPT, $expression);
    }

    private function read(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents);

        return $contents;
    }
}
