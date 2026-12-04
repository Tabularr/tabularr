<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Which drive a key backup goes to, and what the two key scripts say about it before they go on.
 */
final class BackupDriveScriptTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** @return iterable<string, array{string}> */
    public static function launchers(): iterable
    {
        yield 'the release key' => ['deploy/release-signing/signing.ps1'];
        yield 'the repository key' => ['deploy/repository/repository.ps1'];
    }

    /** Every path that leads to a drive asks first, and no script names a letter some PC uses for a disk. */
    #[DataProvider('launchers')]
    public function testEveryStepAsksAboutItsDriveBeforeItOpensIt(string $launcher): void
    {
        $text = (string) file_get_contents(self::ROOT . '/' . $launcher);

        self::assertStringContainsString("backup-drive.ps1'", $text);
        self::assertSame(
            substr_count($text, "Assert-Given \$Backup 'Backup'"),
            preg_match_all("/Assert-Given \\\$Backup 'Backup'\R\s+Confirm-BackupDrive \\\$Backup/", $text),
        );
        self::assertGreaterThan(0, substr_count($text, 'Confirm-BackupDrive $Backup'));
        foreach (["'key-new'", "'key-check'"] as $action) {
            self::assertStringContainsString($action, $text);
        }
        self::assertDoesNotMatchRegularExpression('/\b[A-Z]:\\\\Tabularr|-Backup [A-Z]:/', $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedFolders(): iterable
    {
        yield 'the root of a drive' => ['Z:\\', 'is the root of a drive'];
        yield 'the drive Windows runs from' => ['$env:SystemDrive\\Tabularr', 'is the drive Windows runs from'];
        yield 'a share' => ['\\\\server\\share\\Tabularr', 'Name a folder on a drive of this PC'];
        yield 'a letter no drive has' => ['$free\\Tabularr', 'There is no drive'];
    }

    #[DataProvider('refusedFolders')]
    public function testAFolderThatIsNoBackupPlaceIsRefused(string $path, string $reason): void
    {
        $free = '$free = [char[]](90..68) | ForEach-Object { "$($_):" } | Where-Object { -not (Test-Path "$_\") } | Select-Object -First 1; ';

        self::assertStringContainsString($reason, $this->powershell($free . "try { Get-BackupDrive \"{$path}\" } catch { \"\$_\" }"));
    }

    /** A copy of a backup lies where its maker put it, also in the root of a stick. */
    public function testTheBackupItselfAndTheRootOfAStickAreRead(): void
    {
        $said = $this->powershell(
            'foreach ($path in "Q:\\Tabularr", "Q:\\Tabularr\\", "Q:\\Tabularr\\key-folder", "Q:\\key-folder", "Q:\\") { Get-BackupParent $path "key-folder" }; '
            . 'function Test-Path { $true }; Get-BackupDrive "Q:\\" -Reading; try { Get-BackupDrive "Q:\\" } catch { "refused" }',
        );

        self::assertSame(['Q:\\Tabularr', 'Q:\\Tabularr\\', 'Q:\\Tabularr', 'Q:\\', 'Q:\\', 'Q:', 'refused'], preg_split('/\R/', trim($said)));
    }

    /** PowerShell's own resolver refuses a drive that is gone, before the script can say what to do. */
    public function testARelativePathAndOneOnAMissingDriveAreResolved(): void
    {
        $said = $this->powershell('Set-Location $env:SystemRoot; Resolve-GivenPath "System32\\..\\Temp"; Resolve-GivenPath "Q:\\Tabularr"');

        self::assertMatchesRegularExpression('/^[A-Z]:\\\\Windows\\\\Temp\R+Q:\\\\Tabularr\R*$/i', $said);
    }

    /** Windows runs from a disk that stays in the PC, whatever else this one has. */
    public function testAFixedDriveIsNamedAsOne(): void
    {
        $words = $this->powershell('$label = (New-Object IO.DriveInfo $env:SystemDrive).VolumeLabel; Get-DriveWords $env:SystemDrive; "[$label]"');

        self::assertMatchesRegularExpression('/a FIXED drive of this PC\. A backup there is lost with the PC\.|a disk connected by USB\./', $words);
        $label = preg_match('/\[(.*)\]\s*$/', $words, $found) === 1 ? $found[1] : null;
        self::assertIsString($label);
        self::assertStringContainsString($label === '' ? 'without a label' : '"' . $label . '"', $words);
    }

    /** @return iterable<string, array{string, string}> */
    public static function answers(): iterable
    {
        yield 'yes' => ['yes', 'went on'];
        yield 'no' => ['no', 'Stopped, and nothing changed.'];
        yield 'nothing' => ['', 'Stopped, and nothing changed.'];
    }

    #[DataProvider('answers')]
    public function testOnlyAYesGoesOn(string $answer, string $result): void
    {
        $said = $this->powershell(
            "function Get-BackupDrive { 'C:' }; function Read-Host { Write-Host \$args[0]; '{$answer}' }; try { Confirm-BackupDrive 'C:\\x'; 'went on' } catch { \"\$_\" }",
        );

        self::assertStringContainsString($result, $said);
        self::assertStringContainsString('C: is ', $said);
        self::assertStringContainsString('Go on with C:\x? Type yes', $said);
    }

    private function powershell(string $code): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Windows PowerShell only.');
        }
        $script  = str_replace('/', '\\', (string) realpath(self::ROOT . '/deploy/release-signing/backup-drive.ps1'));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', ". '{$script}'; {$code}"]);
        $process->setTimeout(null);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return $process->getOutput();
    }
}
