<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * A Windows service whose account is not an administrator asks the Tabularr tray icon of a signed-in
 * person to start an update's Setup, which src\Updates\WindowsTrayUpdate.php describes. These read the
 * two Windows halves: Setup's permissions on the update folder and the tray's own checks.
 */
final class TrayStartsUpdateTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /**
     * The people signed in may read the update folder and add a file of their own to its tray folder,
     * and only for the Windows service, whose data root is otherwise closed to them. No grant follows a link.
     */
    public function testSetupOpensTheUpdateFolderToTheSignedInPeopleForTheServiceAlone(): void
    {
        $postInstall = self::read('deploy/windows/installer/post-install.ps1');
        $block = substr($postInstall, (int) strpos($postInstall, "if (-not \$isDesktopShape) {\n    \$updatesFolder"), 1600);

        self::assertStringContainsString("Join-Path \$DataDir 'runtime\\updates'", $block);
        self::assertStringContainsString("icacls.exe \$updatesFolder /grant '*S-1-5-4:(OI)(CI)(RX)' /L /C /Q", $block);
        self::assertStringContainsString("icacls.exe \$trayFolder /grant '*S-1-5-4:(WD)' '*S-1-3-0:(OI)(IO)(M)' /L /C /Q", $block);
        self::assertStringContainsString('ReparsePoint', $block, 'A folder that is a link gets no grant.');
        self::assertLessThan(
            strpos($postInstall, "if (-not \$isDesktopShape) {\n    \$updatesFolder"),
            strpos($postInstall, '-Close -Report'),
            'The grants come after the data root is closed, which would take them away again.',
        );
    }

    /**
     * The tray checks the installer against the signed feed with the program's own PHP and no php.ini
     * from the data root, holds it open so nobody changes it, and starts it through Windows' prompt.
     */
    public function testTheTrayChecksTheInstallerItselfAndHoldsItWhileItStartsIt(): void
    {
        $tray = self::read('deploy/windows/shell/tray/TrayUpdate.cs');

        self::assertStringContainsString('new FileStream(setup, FileMode.Open, FileAccess.Read, FileShare.Read)', $tray);
        self::assertStringContainsString('info.Arguments = "-n ', $tray, 'No php.ini is read, because the service could change the one in the data root.');
        self::assertStringContainsString('bin\check-update-file.php', $tray);
        self::assertStringContainsString('info.Verb = "runas";', $tray);
        self::assertStringContainsString('FileMode.CreateNew', $tray, 'One tray asks at a time.');
        self::assertLessThan(strpos($tray, 'info.Verb = "runas";'), strpos($tray, 'if (!Check(appRoot, setup'), 'The check comes before the start.');
        self::assertMatchesRegularExpression('/SetupName = new Regex\(@"\^\[A-Za-z0-9\._-\]\+\\\\\.exe\$"\)/', $tray, 'The request names a file in the update folder and nothing more.');
    }

    /**
     * Each account writes its answer to a file only it and the service may change, so two accounts
     * in one session, such as a program started as another user, need a file each.
     */
    public function testEachAccountAnswersInAFileOfItsOwn(): void
    {
        $tray = self::read('deploy/windows/shell/tray/TrayUpdate.cs');

        self::assertStringContainsString('"answer-" + token + "-" + Process.GetCurrentProcess().SessionId + "-" + WindowsIdentity.GetCurrent().User.Value + ".txt"', $tray);
    }

    public function testTheTrayLooksForARequestOnlyForTheWindowsService(): void
    {
        self::assertStringContainsString("if (latest.Shape == \"service\")\n                {\n                    TrayUpdate.Look(", self::read('deploy/windows/shell/tray/TrayIcon.cs'));
    }
}
