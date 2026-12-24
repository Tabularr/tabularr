<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The parts of tabularr.iss around a held port that no unit test can run, held to their shape here.
 *
 * Setup's dialog about a held port, its Use Port button, and the wizard that comes to the front
 * after the User Account Control prompt run only in a real Setup, which the lab proves on a Windows
 * guest. deploy/windows/installer/port-held.ps1 does the work, and PortHeldSetupScriptTest runs it.
 */
final class SetupPortDialogTest extends TestCase
{
    private const string ISS = __DIR__ . '/../../../deploy/windows/installer/tabularr.iss';

    /** An upgrade keeps the port config.json names, in the shortcut and in the last step of Setup. */
    public function testAnUpgradeKeepsThePort(): void
    {
        $iss = $this->iss();

        self::assertStringContainsString("+ ' -Port ' + ServedPort();", $iss);
        self::assertStringNotContainsString('-Port {#DefaultPort}', $iss);
        self::assertStringContainsString('Filename: "http://localhost:{code:ServedPortParam}/"', $iss);
        self::assertStringNotContainsString('http://localhost:{#DefaultPort}/', $iss);
    }

    /** The wizard comes to the front once it shows, in an interactive install only. */
    public function testTheWizardComesToTheFrontOnceItShows(): void
    {
        $iss = $this->iss();

        self::assertMatchesRegularExpression('/if not WizardSilent then\s+StartBringingSetupToFront\(\)\s+else if ShowsProgressAlone\(\) then/', $this->routine($iss, 'InitializeWizard'));
        $front = $this->routine($iss, 'BringSetupToFront');
        self::assertMatchesRegularExpression('/if not IsWindowVisible\(WizardForm\.Handle\) then.*StopFrontTimer\(\);.*SetWindowPos\(WizardForm\.Handle, HwndTopmost.*SetWindowPos\(WizardForm\.Handle, HwndNotTopmost.*SetForegroundWindow\(WizardForm\.Handle\)/s', $front);
        self::assertStringContainsString('StopFrontTimer();', $this->routine($iss, 'DeinitializeSetup'));
    }

    /**
     * The button names a port the script found free, a move that worked ends the install as one that
     * runs, and a move that failed keeps the dialog with the failure first.
     */
    public function testTheButtonOffersOnlyAFreePortAndAMoveThatWorkedEndsWithoutTheWarning(): void
    {
        $iss = $this->iss();

        $form = $this->routine($iss, 'ShowPortHeldForm');
        // CreateCustomForm scales the size it is given by the wizard's scale itself, so the size goes
        // in unscaled. Given ScaleX(720), it scaled twice and made the form 2,000 pixels wide at 150%,
        // past the edge of a 1920 pixel screen, with its Close button cut off.
        self::assertStringContainsString('CreateCustomForm(720, 400, True, True)', $form);
        self::assertDoesNotMatchRegularExpression('/CreateCustomForm\(Scale/', $iss);
        self::assertMatchesRegularExpression("/if Free > 0 then\s+begin\s+CloseButton\.Caption := 'Close';.*UseButton\.Caption := 'Use Port ' \+ IntToStr\(Free\);/s", $form);
        self::assertMatchesRegularExpression("/else\s+begin\s+CloseButton\.Caption := 'OK';/", $form);
        self::assertStringContainsString("(Key = 'config') or (Key = 'command')", $form);
        self::assertStringContainsString('Result.ReadOnly := True;', $this->routine($iss, 'PortHeldField'));

        $offer = $this->routine($iss, 'OfferPortHeldDialog');
        self::assertMatchesRegularExpression("/if \(Code = 0\) and \(PortHeldValue\(Outcome, 'result'\) = 'ok'\) then\s+begin.*PostInstallExitCode := 0;.*PortSwitched := True;.*OpenTabularrAfterThePortMoved\(\);\s+Exit;/s", $offer);
        self::assertStringContainsString("Failure := PortHeldValue(Outcome, 'failure');", $offer);
        self::assertStringContainsString('OfferNoPort(Lines);', $offer);
    }

    /**
     * A port that came free before the dialog shows ends the install as one that can start, with no
     * dialog. post-install.ps1 checks the port before it stops a copy of Tabularr left running from
     * the program folder, so the copy it reported can be gone, and the old message box then said a
     * port was held that nobody held. A silent install never reaches this and keeps its exit code.
     */
    public function testAPortThatCameFreeEndsWithoutADialog(): void
    {
        $iss = $this->iss();
        self::assertMatchesRegularExpression('/^\s*PortHeldFreeNowCode = 4;/m', $iss);
        $script = (string) file_get_contents(__DIR__ . '/../../../deploy/windows/installer/port-held.ps1');
        self::assertMatchesRegularExpression("/if \(\\\$holders\.Count -eq 0\) \{.*?exit 4\s*\}/s", $script);

        $offer = $this->routine($iss, 'OfferPortHeldDialog');
        self::assertMatchesRegularExpression('/if Code = PortHeldFreeNowCode then\s+begin.*PostInstallExitCode := 0;\s+Result := True;\s+Exit;\s+end;\s+if Code <> 0 then\s+Exit;/s', $offer);
        self::assertLessThan(strpos($offer, 'ShowPortHeldForm('), (int) strpos($offer, 'PortHeldFreeNowCode'));
    }

    /**
     * post-install.ps1 stops a copy of Tabularr left running from the program folder before it
     * checks the port, with the sweep the scripts that register the supervisor run afterwards
     * anyway, so the port check no longer reports, logs, and writes to startup-issue.txt a holder
     * that is gone before Setup can show it.
     */
    public function testPostInstallStopsALeftoverCopyBeforeItChecksThePort(): void
    {
        $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../../deploy/windows/installer/post-install.ps1')));
        $code = implode("\n", array_filter($lines, static fn(string $line): bool => !str_starts_with(ltrim($line), '#')));

        $load = strpos($code, ". (Join-Path \$AppDir 'deploy\\windows\\stop-install-processes.ps1')");
        $sweep = strpos($code, "Stop-TabularrInstallProcesses -AppRoot \$AppDir -LogPrefix '[post-install]'");
        $check = strpos($code, '$checkOutput = @(& $frankenPhp php-cli $checkPort');
        $provision = strpos($code, '& $frankenPhp php-cli $provision');
        $retired = strpos($code, "& \$frankenPhp php-cli (Join-Path \$AppDir 'bin\\clean-retired-task-files.php')");
        self::assertNotFalse($check, 'post-install.ps1 no longer checks the port, so this test checks nothing.');
        self::assertNotFalse($provision, 'post-install.ps1 no longer provisions, so this test checks nothing.');
        self::assertNotFalse($retired, 'post-install.ps1 no longer removes retired task files, so this test checks nothing.');
        self::assertNotFalse($load, 'post-install.ps1 does not load the sweep of leftover processes.');
        self::assertNotFalse($sweep, 'post-install.ps1 does not stop a copy left running from the program folder.');
        self::assertLessThan($sweep, $load);
        self::assertLessThan($check, $sweep, 'post-install.ps1 checks the port before it stops a copy left running from the program folder.');
        // Provisioning deletes the live updates history, which a running copy holds open, so on
        // guest 821 it said the history "could not be deleted" when the sweep came after it.
        self::assertLessThan($provision, $sweep, 'post-install.ps1 provisions while a copy left running from the program folder still holds its files.');
        self::assertLessThan($retired, $sweep, 'post-install.ps1 removes retired task files while a copy left running from the program folder still runs.');
    }

    /**
     * Every script Setup runs from the installer folder of the program folder ships there.
     *
     * build-installer.ps1 prunes that folder to an allowlist, so a script tabularr.iss runs but the
     * allowlist leaves out is missing from every install, and Setup falls back without a word.
     */
    public function testEveryInstallerScriptSetupRunsShipsInThePayload(): void
    {
        $found = preg_match_all('/\{app\}\\\\deploy\\\\windows\\\\installer\\\\([\w-]+\.ps1)/', $this->iss(), $matches);
        self::assertGreaterThan(0, $found, 'tabularr.iss runs no script from the installer folder; this test is checking nothing.');

        $build = (string) file_get_contents(__DIR__ . '/../../../deploy/windows/installer/build-installer.ps1');
        self::assertSame(1, preg_match('/\$installerStage = .*?-notin @\(([^)]*)\)/s', $build, $allow), 'The allowlist of the installer folder is gone from build-installer.ps1.');
        foreach (array_unique($matches[1]) as $script) {
            self::assertStringContainsString("'" . $script . "'", $allow[1] ?? '', 'tabularr.iss runs ' . $script . ' from the program folder, but build-installer.ps1 prunes it from the payload.');
        }
    }

    private function iss(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(self::ISS));
    }

    /** One top-level procedure or function of [Code], from its header to the next one. */
    private function routine(string $iss, string $name): string
    {
        $found = preg_match('/^(?:procedure|function) ' . preg_quote($name, '/') . '\b.*?(?=^(?:procedure|function|var|const|type) )/ms', $iss, $match);
        self::assertSame(1, $found, $name . ' is gone from tabularr.iss.');

        return $match[0];
    }
}
