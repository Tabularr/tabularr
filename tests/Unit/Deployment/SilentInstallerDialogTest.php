<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * A silent setup.exe never waits on a dialog, and a failed post-install step reaches its exit code.
 *
 * Inno's plain MsgBox ignores /SUPPRESSMSGBOXES, and a /VERYSILENT run as SYSTEM has no desktop
 * to show it on, so one reachable call blocks the install forever. The lab harness and the in-app
 * updater both run setup.exe that way, and a lab run sat for 11 minutes after post-install
 * until it was killed.
 */
final class SilentInstallerDialogTest extends TestCase
{
    private const string ISS = 'deploy/windows/installer/tabularr.iss';

    /**
     * Every routine allowed to call MsgBox, each with what keeps a silent run away from it.
     *
     * @var array<string, string>
     */
    private const array INTERACTIVE_ONLY = [
        'PerformRemoval' => 'it runs from the maintenance page when Remove is selected, and a silent run keeps the preselected repair',
        'ShowLeftData' => 'PerformRemoval and CurUninstallStepChanged call it, and only after the user checked the delete box, which a silent run never shows',
        'DowngradeCompatibilityError' => 'its WizardSilent branch returns before the question',
        'ReportPostInstallFailure' => 'it shows the dialog only when the wizard is not silent',
        'ReportPortHeld' => 'it shows the dialog only when the wizard is not silent',
        'ShowPortHeldForm' => 'OfferPortHeldDialog calls it, which ReportPortHeld calls only when the wizard is not silent',
        'InitializeUninstallProgressForm' => 'its UninstallSilent branch returns before the question',
        'ConfirmServiceReach' => 'NextButtonClick calls it from the shape page only when the wizard is not silent',
        'OfferServiceAccountMove' => 'NextButtonClick calls it only when ServiceAccountOfferApplies, which is false on a silent run',
        'NextButtonClick' => 'it shows the folder refusal only when the wizard is not silent, and a silent run meets the refusal in StopAndPrepare',
    ];

    /**
     * The [Code] section split into its top-level routines, with comments removed.
     *
     * @return array<string, string> routine name => body
     */
    private function routines(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::ISS);
        $start = strpos($source, "\n[Code]");
        self::assertNotFalse($start, self::ISS . ' has no [Code] section.');

        $code = $this->withoutComments(substr($source, $start));
        $parts = preg_split('/^(?=(?:function|procedure)\s+\w+)/m', $code) ?: [];

        $routines = [];
        foreach ($parts as $part) {
            if (preg_match('/^(?:function|procedure)\s+(\w+)/', $part, $match) !== 1) {
                continue;
            }
            // A forward declaration has no body and would shadow the real routine.
            if (preg_match('/^[^\n]*;\s*forward;/', $part) === 1) {
                continue;
            }
            $routines[$match[1]] = $part;
        }
        self::assertArrayHasKey('CurStepChanged', $routines, 'The routine split found nothing; this test is checking nothing.');

        return $routines;
    }

    /**
     * Pascal source with `//` comments removed, leaving quoted strings intact.
     */
    private function withoutComments(string $code): string
    {
        $lines = [];
        foreach (explode("\n", $code) as $line) {
            $inString = false;
            $length = strlen($line);
            for ($i = 0; $i < $length; $i++) {
                if ($line[$i] === "'") {
                    $inString = !$inString;
                } elseif (!$inString && $line[$i] === '/' && ($line[$i + 1] ?? '') === '/') {
                    $line = substr($line, 0, $i);
                    break;
                }
            }
            $lines[] = rtrim($line);
        }

        return implode("\n", $lines);
    }

    /** Whether the routine shows a message box or a form of its own, both of which wait for a click. */
    private static function callsPlainMsgBox(string $body): bool
    {
        return preg_match('/(?<![A-Za-z])MsgBox\s*\(|\.ShowModal\s*\(/', $body) === 1;
    }

    public function testOnlyRoutinesASilentRunCannotReachShowADialog(): void
    {
        $routines = $this->routines();

        foreach ($routines as $name => $body) {
            if (!self::callsPlainMsgBox($body)) {
                continue;
            }
            self::assertArrayHasKey(
                $name,
                self::INTERACTIVE_ONLY,
                $name . ' calls MsgBox, which /SUPPRESSMSGBOXES does not suppress. A /VERYSILENT '
                . 'install running as SYSTEM has no desktop to show it on and waits forever. Guard it '
                . 'with WizardSilent and report through Log() and the exit code, as '
                . 'ReportPostInstallFailure does, then list it here with what keeps a silent run away.',
            );
        }

        foreach (array_keys(self::INTERACTIVE_ONLY) as $name) {
            self::assertArrayHasKey($name, $routines, $name . ' is gone; remove it from INTERACTIVE_ONLY.');
        }
    }

    public function testEachDialogKeepsTheGuardThatHidesItFromASilentRun(): void
    {
        $routines = $this->routines();

        self::assertMatchesRegularExpression(
            '/if not WizardSilent then\s+MsgBox\(/',
            $routines['ReportPostInstallFailure'],
            'ReportPostInstallFailure shows its dialog on a silent install again. '
            . self::INTERACTIVE_ONLY['ReportPostInstallFailure'] . ' is what allows it a MsgBox.',
        );
        self::assertMatchesRegularExpression(
            '/if WizardSilent then\s+Exit;.*OfferPortHeldDialog\(\).*MsgBox\(/s',
            $routines['ReportPortHeld'],
            'ReportPortHeld shows its dialog on a silent install again. '
            . self::INTERACTIVE_ONLY['ReportPortHeld'] . ' is what allows it a MsgBox and the form.',
        );
        $callers = array_keys(array_filter($routines, static fn(string $body): bool => preg_match('/(?<![A-Za-z])OfferPortHeldDialog\(/', $body) === 1));
        self::assertSame(['ReportPortHeld'], array_values(array_diff($callers, ['OfferPortHeldDialog'])), 'Something else shows the dialog about a held port, which a silent run may reach.');

        $downgrade = $routines['DowngradeCompatibilityError'];
        $silent = strpos($downgrade, 'if WizardSilent then');
        $dialog = strpos($downgrade, 'MsgBox(');
        self::assertNotFalse($silent, 'DowngradeCompatibilityError lost its WizardSilent branch.');
        self::assertNotFalse($dialog);
        self::assertLessThan($dialog, $silent, 'DowngradeCompatibilityError asks before its WizardSilent branch returns.');

        self::assertMatchesRegularExpression(
            '/if UninstallSilent then\s+Exit;/',
            $routines['InitializeUninstallProgressForm'],
            'A silent uninstall reaches the delete-data page again, and with it the dialog in CurUninstallStepChanged.',
        );
        self::assertMatchesRegularExpression(
            '/begin\s+if not UninstallDeleteData then\s+Exit;.*ShowLeftData\(/s',
            $routines['CurUninstallStepChanged'],
            'CurUninstallStepChanged shows what is left outside the user-checked delete branch.',
        );
        self::assertMatchesRegularExpression(
            '/if DeleteData then\s+begin.*ShowLeftData\(/s',
            $routines['PerformRemoval'],
            'PerformRemoval shows what is left without the delete box checked.',
        );
        self::assertSame(
            2,
            substr_count(implode('', array_diff_key($routines, ['ShowLeftData' => true])), 'ShowLeftData('),
            'Something other than PerformRemoval and CurUninstallStepChanged calls ShowLeftData, which a silent run may reach.',
        );

        self::assertStringContainsString(
            'if ShapeIsService() and not WizardSilent and not ConfirmServiceReach() then',
            $routines['NextButtonClick'],
            'ConfirmServiceReach asks on a silent install again. '
            . self::INTERACTIVE_ONLY['ConfirmServiceReach'] . ' is what allows it a MsgBox.',
        );
        self::assertSame(
            1,
            substr_count(implode('', array_diff_key($routines, ['ConfirmServiceReach' => true])), 'ConfirmServiceReach()'),
            'Something other than NextButtonClick calls ConfirmServiceReach, which a silent run may reach.',
        );

        self::assertStringContainsString(
            "if ServiceAccountOfferApplies() then\n      OfferServiceAccountMove();",
            $routines['NextButtonClick'],
            'OfferServiceAccountMove is reached another way. ' . self::INTERACTIVE_ONLY['OfferServiceAccountMove'] . ' is what allows it a MsgBox.',
        );
        self::assertStringContainsString(
            '(not WizardSilent)',
            $routines['ServiceAccountOfferApplies'],
            'The service account offer is made on a silent install again.',
        );
        self::assertSame(
            1,
            substr_count(implode('', array_diff_key($routines, ['OfferServiceAccountMove' => true])), 'OfferServiceAccountMove()'),
            'Something other than NextButtonClick calls OfferServiceAccountMove, which a silent run may reach.',
        );

        self::assertMatchesRegularExpression(
            '/MaintenancePage\.SelectedValueIndex := MaintenanceRepairIndex;/',
            $routines['InitializeWizard'],
            'The maintenance page no longer preselects the repair, so a silent run can choose removal and its dialogs.',
        );
        self::assertMatchesRegularExpression(
            '/SelectedValueIndex = MaintenanceRemoveIndex\)\s+then\s+begin\s+PerformRemoval\(\);/',
            $routines['NextButtonClick'],
            'PerformRemoval runs outside the Remove choice on the maintenance page.',
        );
    }

    public function testAFailedPostInstallStepEndsSetupWithANonZeroExitCode(): void
    {
        $routines = $this->routines();
        $step = $routines['CurStepChanged'];

        self::assertFalse(
            self::callsPlainMsgBox($step),
            'CurStepChanged calls MsgBox directly again. A silent install blocks on it, and setup '
            . 'exits 0 over a failed post-install step. Report through ReportPostInstallFailure.',
        );
        self::assertSame(
            1,
            substr_count($step, 'PostInstallNotStartedExitCode'),
            'The post-install step that could not be started no longer reports its own exit code.',
        );
        self::assertSame(
            2,
            substr_count($step, 'PostInstallFailedExitCode'),
            'Both outcomes of a non-zero post-install exit report PostInstallFailedExitCode.',
        );
        self::assertStringContainsString(
            "Log('post-install.ps1 exited with code '",
            $step,
            'The post-install exit code is no longer written to the setup log, which is all a silent failure leaves behind.',
        );

        self::assertMatchesRegularExpression(
            '/PostInstallExitCode := Code;\s+Log\(Message\);/',
            $routines['ReportPostInstallFailure'],
            'ReportPostInstallFailure no longer records the exit code and logs the message before anything else.',
        );
        self::assertMatchesRegularExpression(
            '/function GetCustomSetupExitCode\(\): Integer;\s+begin\s+Result := PostInstallExitCode;/',
            $routines['GetCustomSetupExitCode'],
            'GetCustomSetupExitCode no longer returns the recorded failure, so setup exits 0 over it.',
        );
    }

    public function testTheExitCodesSitAboveTheOnesInnoUsesForItself(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::ISS);
        $codes = [];
        foreach (['PostInstallNotStartedExitCode', 'PostInstallFailedExitCode'] as $name) {
            if (preg_match('/^\s*' . $name . ' = (\d+);/m', $source, $match) !== 1) {
                self::fail($name . ' is not declared.');
            }
            $codes[$name] = (int) $match[1];
            // Inno documents 1 to 8, from a failed initialization to a PrepareToInstall that needs a restart.
            self::assertGreaterThan(8, $codes[$name], $name . ' collides with an exit code Inno uses for its own failures.');
        }
        self::assertCount(2, array_unique($codes), 'The two post-install failures share an exit code.');
    }
}
