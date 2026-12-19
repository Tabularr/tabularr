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
        self::assertStringContainsString('deploy\windows\check-update-file.php', $tray);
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

    /**
     * Setup started from the tray closes the tray icon, like every Setup, and runs silently, so the
     * finish page's entry that starts it again is skipped. On a Windows 11 lab guest the icon stayed
     * gone after the update, so Setup starts it again for the person who allowed the installer, as the
     * Desktop shape's update does, and not from session 0, where the service's own Setup runs.
     */
    public function testSetupStartedFromTheTrayStartsTheTrayAgainForThatPerson(): void
    {
        $iss = self::read('deploy/windows/installer/tabularr.iss');
        $procedure = substr($iss, (int) strpos($iss, 'procedure StartTrayAgainAfterTrayUpdate();'), 1200);

        self::assertStringContainsString("if ShapeIsDesktop() or (ExpandConstant('{param:UPDATEOUTCOME|}') = '') or not RunsInAPersonsSession() then", $procedure);
        self::assertStringContainsString("ExecAsOriginalUser(ExpandConstant('{win}\\explorer.exe')", $procedure);
        self::assertStringContainsString("  if ResultCode = 0 then\n  begin\n    StartDesktopAgainAfterInAppUpdate();\n    StartTrayAgainAfterTrayUpdate();\n  end;", $iss);
        self::assertStringContainsString("external 'ProcessIdToSessionId@kernel32.dll stdcall'", $iss);
    }

    /** Setup has run, so a request in the tray folder is over, and Setup removes it with its claim and answers. */
    public function testSetupRemovesAFinishedRequestFromTheTrayFolder(): void
    {
        $postInstall = self::read('deploy/windows/installer/post-install.ps1');
        $block = substr($postInstall, (int) strpos($postInstall, 'if (-not $isDesktopShape) {' . "\n" . '    $updatesFolder'), 2400);

        self::assertStringContainsString("Get-ChildItem -LiteralPath \$trayFolder -File -Force | Remove-Item -Force", $block);
    }

    /**
     * Windows brings an administrator prompt to the front only for a program the person has just used. A
     * prompt the tray opened by itself waited on a Windows 11 lab guest as a flashing shield on the taskbar
     * behind a notification that said Windows asks. So Setup starts from the person's click on the
     * notification or on Install Update in the icon's menu, on the thread that drew them.
     */
    public function testSetupStartsFromThePersonsClickOnTheNotificationOrTheMenu(): void
    {
        $update = self::read('deploy/windows/shell/tray/TrayUpdate.cs');
        $icon = self::read('deploy/windows/shell/tray/TrayIcon.cs');

        self::assertSame(1, substr_count($update, 'Process.Start(offered.Start)'), 'Setup starts in one place.');
        $started = substr($update, (int) strpos($update, 'internal static void StartOffered()'), 1600);
        self::assertStringContainsString('Process.Start(offered.Start)', $started);
        self::assertStringContainsString('updateItem.Click += delegate { InstallOfferedUpdate(); };', $icon);
        self::assertMatchesRegularExpression('/icon\.BalloonTipClicked \+= delegate\s*\{\s*if \(updateBalloonShown && updateItem\.Visible\)\s*\{\s*InstallOfferedUpdate\(\);/', $icon);
        self::assertStringContainsString('TrayUpdate.StartOffered();', substr($icon, (int) strpos($icon, 'private void InstallOfferedUpdate()'), 400));
    }

    public function testTheTrayLooksForARequestOnlyForTheWindowsService(): void
    {
        self::assertStringContainsString("if (latest.Shape == \"service\")\n                {\n                    TrayUpdate.Look(", self::read('deploy/windows/shell/tray/TrayIcon.cs'));
    }
}
