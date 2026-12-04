<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The account that runs the Desktop shape publishes a startup problem local users may read,
 * inside a data root whose OWNER RIGHTS entry refuses it any change to an entry.
 *
 * It runs `deploy/windows/startup-issue.ps1` under Windows PowerShell, elevated, on folders it
 * makes. The writer holds Modify alone, as `install-logon-task.ps1` grants the Desktop account.
 */
final class WindowsStartupIssueFolderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsPowerShell;

    private const string SCRIPT = 'deploy/windows/startup-issue.ps1';

    private const string USERS = 'S-1-5-32-545';

    private const string OWNER_RIGHTS = 'S-1-3-4';

    /** @var list<string> junctions to unlink before the temporary directory goes */
    private array $junctions = [];

    protected function tearDown(): void
    {
        foreach ($this->junctions as $junction) {
            if (is_dir($junction)) {
                @rmdir($junction);
            }
        }
        $this->removeTemporaryDirectories();
        parent::tearDown();
    }

    /**
     * After Setup prepares the folder, an account with Modify alone writes the report, reads it
     * back, and the report carries the local users' read entry it inherits.
     */
    public function testTheDesktopAccountPublishesAReportLocalUsersMayRead(): void
    {
        $root = $this->dataRoot('desktop');
        file_put_contents($root . '\\runtime\\startup-issue.txt', "An earlier version's report.\n");
        $notes = $this->ps("(Initialize-StartupIssueFolder '{$root}') -join '|'");
        $this->restrictToModify($root);

        $written = $this->ps("Write-StartupIssue '{$root}' 'Port 7676 is held by standin.exe (PID 4242).'");

        self::assertSame('True', $written, 'The account could not publish the report.');
        self::assertStringContainsString('local users may read the startup problem in ' . $root . '\\runtime\\startup', $notes);
        self::assertFileDoesNotExist($root . '\\runtime\\startup-issue.txt', 'The earlier version\'s report stays where no reader looks.');
        self::assertSame('Port 7676 is held by standin.exe (PID 4242).', $this->ps("Read-StartupIssue '{$root}'"));
        $report = $root . '\\runtime\\startup\\startup-issue.txt';
        self::assertSame('', $this->entries($report, explicit: true), 'The report carries an entry of its own.');
        $inherited = $this->entries($report, explicit: false);
        self::assertStringContainsString(self::USERS . ' Read, Synchronize', $inherited);
        self::assertStringContainsString(self::OWNER_RIGHTS . ' ReadPermissions', $inherited);
        self::assertSame([], glob($root . '\\runtime\\startup\\*.tmp') ?: [], 'A temporary file was left behind.');

        $this->ps("Clear-StartupIssue '{$root}'; 'ok'");
        self::assertFileDoesNotExist($report, 'The account could not clear its report once the app serves.');
    }

    /**
     * The account publishes a report it can read back even where Setup has not prepared the
     * folder, because writing needs no change to an entry.
     */
    public function testTheDesktopAccountWritesAReportWithoutChangingAnEntry(): void
    {
        $root = $this->dataRoot('unprepared');
        $this->restrictToModify($root);

        $written = $this->ps("Write-StartupIssue '{$root}' 'Port 7676 is held by standin.exe (PID 4242).'");

        self::assertSame('True', $written, 'The account could not publish the report.');
        self::assertSame('Port 7676 is held by standin.exe (PID 4242).', $this->ps("Read-StartupIssue '{$root}'"));
    }

    /**
     * A report another account holds open is not replaced. The writer says so and leaves no
     * temporary file, also for a caller whose errors do not stop it.
     */
    public function testAReportHeldOpenIsNotClaimedAsWritten(): void
    {
        $root = $this->dataRoot('held');
        $this->ps("(Initialize-StartupIssueFolder '{$root}') -join '|'");
        self::assertSame('True', $this->ps("Write-StartupIssue '{$root}' 'The first problem.'"));

        $written = $this->ps(
            "\$ErrorActionPreference = 'Continue'; \$held = [System.IO.File]::Open((Get-StartupIssuePath '{$root}'), 'Open', 'Read', 'Read');"
            . " try { Write-StartupIssue '{$root}' 'A newer problem.' 2>\$null } finally { \$held.Dispose() }",
        );

        self::assertSame('False', $written, 'The writer claimed a report it could not write.');
        self::assertSame('The first problem.', $this->ps("Read-StartupIssue '{$root}'"));
        self::assertSame([], glob($root . '\\runtime\\startup\\*.tmp') ?: [], 'A temporary file was left behind.');
    }

    /** Local users read the report folder alone, and nothing else in the data root. */
    public function testOnlyTheReportFolderOpensToLocalUsers(): void
    {
        $root = $this->dataRoot('scope');
        file_put_contents($root . '\\runtime\\Caddyfile', "{}\n");

        $this->ps("(Initialize-StartupIssueFolder '{$root}') -join '|'");

        self::assertSame(self::USERS . ' Read, Synchronize', $this->entries($root . '\\runtime\\startup', explicit: true));
        foreach ([$root, $root . '\\runtime', $root . '\\runtime\\Caddyfile'] as $path) {
            self::assertStringNotContainsString(self::USERS, $this->entries($path, explicit: false), $path);
        }
    }

    /** A link where the folder belongs is left as it is, with the folder it names. */
    public function testALinkInPlaceOfTheFolderIsLeftAlone(): void
    {
        $root = $this->dataRoot('linked');
        $elsewhere = $this->folder('elsewhere');
        $this->junctions[] = $root . '\\runtime\\startup';
        $this->ps("New-Item -ItemType Junction -Path '{$root}\\runtime\\startup' -Target '{$elsewhere}' | Out-Null; 'ok'");
        $before = $this->ps("(Get-Acl -LiteralPath '{$elsewhere}').Sddl");

        $notes = $this->ps("(Initialize-StartupIssueFolder '{$root}') -join '|'");

        self::assertStringContainsString('because it is a link', $notes);
        self::assertSame($before, $this->ps("(Get-Acl -LiteralPath '{$elsewhere}').Sddl"));
    }

    /** post-install prepares the folder after it closes the data root and before it writes a report. */
    public function testPostInstallPreparesTheFolderAfterTheClose(): void
    {
        $postInstall = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/post-install.ps1');

        $closeAt = strpos($postInstall, '-DataDir $DataDir -Close');
        $initializeAt = strpos($postInstall, 'Initialize-StartupIssueFolder $DataDir');
        // The trap above the close writes only once the folder is ready.
        $writeAt = strpos($postInstall, 'Write-StartupIssue $DataDir', (int) $closeAt);
        self::assertIsInt($closeAt);
        self::assertIsInt($initializeAt);
        self::assertIsInt($writeAt);
        self::assertLessThan($initializeAt, $closeAt);
        self::assertLessThan($writeAt, $initializeAt);
    }

    /** The supervisor changes no entry, which the data root refuses the Desktop account. */
    public function testTheWriterChangesNoEntry(): void
    {
        $helper = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::SCRIPT);
        preg_match('/function Write-StartupIssue.*?\n}\n/s', $helper, $matches);
        $writer = $matches[0] ?? '';

        self::assertNotSame('', $writer);
        self::assertStringNotContainsString('icacls', $writer);
        self::assertStringNotContainsString('Set-Acl', $writer);
    }

    /**
     * A data root shaped as Setup leaves it, with SYSTEM's and Administrators' entries left
     * out, because this process is elevated and they would hand it the rights the Desktop
     * account lacks. It holds the inheritable OWNER RIGHTS entry, and this account's Full
     * control until restrictToModify().
     */
    private function dataRoot(string $name): string
    {
        $root = $this->folder($name);
        mkdir($root . '\\runtime');
        $this->ps("& icacls.exe '{$root}' /inheritance:r /grant:r ('*' + {$this->me()} + ':(OI)(CI)F') '*" . self::OWNER_RIGHTS . ":(OI)(CI)(RC)' /C /Q | Out-Null; & icacls.exe '{$root}\\*' /reset /T /C /Q | Out-Null; 'ok'");

        return $root;
    }

    /** Leaves this account Modify alone, the Desktop account's grant. */
    private function restrictToModify(string $root): void
    {
        $this->ps("& icacls.exe '{$root}' /grant:r ('*' + {$this->me()} + ':(OI)(CI)M') /C /Q | Out-Null; 'ok'");
    }

    private function me(): string
    {
        return '[Security.Principal.WindowsIdentity]::GetCurrent().User.Value';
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

    /** A new folder in the temporary directory, in Windows' own spelling. */
    private function folder(string $name): string
    {
        $this->requireElevatedWindows();

        $root = str_replace('/', '\\', $this->createTemporaryDirectory('startup-issue'));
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
            self::markTestSkipped('The data root is owned by Administrators only in an elevated process.');
        }
    }

    /** Runs one PowerShell expression after dot-sourcing the script, and returns its output. */
    private function ps(string $expression): string
    {
        return $this->powerShell(self::SCRIPT, $expression);
    }
}
