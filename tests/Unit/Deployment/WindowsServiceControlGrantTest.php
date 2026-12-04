<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RunsPowerShell;

/**
 * Setup grants the user who installs Tabularr start, stop and query on the service, and the
 * tray and start-app.ps1 control it from that user's process with no UAC prompt.
 *
 * The grant never carries SERVICE_CHANGE_CONFIG. The service runs as LocalSystem, so an account
 * that may repoint its binary runs its own program as SYSTEM. The behavioral half runs the
 * helpers under Windows PowerShell, and the wiring half reads the scripts for the order of
 * their steps.
 */
final class WindowsServiceControlGrantTest extends TestCase
{
    use RunsPowerShell;

    private const string WINSW_DEFAULT = 'D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;BA)(A;;CCLCSWLOCRRC;;;IU)(A;;CCLCSWLOCRRC;;;SU)S:(AU;FA;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;WD)';

    private const string USER = 'S-1-5-21-7-1001';

    public function testTheUserIsGrantedStartStopAndQueryOnce(): void
    {
        $granted = $this->account("Add-ServiceAce '" . self::WINSW_DEFAULT . "' '" . self::USER . "' \$TabularrServiceControlRights");

        self::assertSame('D:(A;;CCLCSWRPWPLO;;;' . self::USER . ')' . substr(self::WINSW_DEFAULT, 2), $granted);
        self::assertSame(
            $granted,
            $this->account("Add-ServiceAce '{$granted}' '" . self::USER . "' \$TabularrServiceControlRights"),
            'A second install must not add a second ACE.',
        );
    }

    public function testNoGrantCarriesARightThatChangesTheService(): void
    {
        self::assertSame('0', $this->account('$TabularrServiceControlRights -band $TabularrServiceForbiddenRights'));
        self::assertSame('0', $this->account('$TabularrServiceStopRights -band $TabularrServiceForbiddenRights'));
        self::assertStringContainsString(
            "Refusing to grant rights that change the service's configuration",
            $this->account("try { Add-ServiceAce 'D:' '" . self::USER . "' 0x2 } catch { \$_.Exception.Message }"),
            'SERVICE_CHANGE_CONFIG on a LocalSystem service is a way to become SYSTEM.',
        );
    }

    /** The stop the service's own account holds is narrower, so the user still gets an ACE of their own. */
    public function testAStopGrantDoesNotStandInForTheControlGrant(): void
    {
        $stopOnly = 'D:(A;;LCWPLO;;;' . self::USER . ')(A;;CCLCSWLOCRRC;;;IU)';
        $granted = $this->account("Add-ServiceAce '{$stopOnly}' '" . self::USER . "' \$TabularrServiceControlRights");

        self::assertSame('D:(A;;CCLCSWRPWPLO;;;' . self::USER . ')(A;;LCWPLO;;;' . self::USER . ')(A;;CCLCSWLOCRRC;;;IU)', $granted);
    }

    public function testTheNewAceGoesAfterTheDenyAces(): void
    {
        $granted = $this->account("Add-ServiceAce 'D:(D;;WP;;;BG)(A;;CCLCSWLOCRRC;;;IU)' '" . self::USER . "' \$TabularrServiceControlRights");

        self::assertSame('D:(D;;WP;;;BG)(A;;CCLCSWRPWPLO;;;' . self::USER . ')(A;;CCLCSWLOCRRC;;;IU)', $granted);
    }

    /** sc.exe sdshow writes the built-in Administrator as LA, which a string match on the SID misses. */
    public function testAGrantWrittenAsAnAliasIsRecognized(): void
    {
        $sddl = 'D:(A;;CCLCSWRPWPLO;;;LA)(A;;CCLCSWLOCRRC;;;IU)';
        $administrator = "(New-Object System.Security.AccessControl.RawSecurityDescriptor '{$sddl}').DiscretionaryAcl[0].SecurityIdentifier.Value";

        self::assertSame($sddl, $this->account("Add-ServiceAce '{$sddl}' ({$administrator}) \$TabularrServiceControlRights"));
        self::assertSame('True', $this->account("(Get-ServiceControlSids '{$sddl}') -contains ({$administrator})"));
    }

    /** Only the exact control ACE is carried to a new registration, never SYSTEM's, the administrators' or a stop grant. */
    public function testOnlyControlGrantsAreCarried(): void
    {
        $sddl = 'D:(A;;CCLCSWRPWPLO;;;' . self::USER . ')(A;;LCWPLO;;;S-1-5-21-7-1002)' . substr(self::WINSW_DEFAULT, 2);

        self::assertSame(self::USER, $this->account("(Get-ServiceControlSids '{$sddl}') -join ','"));
        self::assertSame('', $this->account("(Get-ServiceControlSids '" . self::WINSW_DEFAULT . "') -join ','"));
        self::assertSame('0', $this->account("@(Get-ServiceControlSids '').Count"), 'No registration holds no grants.');
    }

    /** One sdset for every grantee, none for a service account, and none when nothing changes. */
    public function testGrantingWritesOnceAndSkipsServiceAccounts(): void
    {
        $stub = "function Get-ServiceSddl { '" . self::WINSW_DEFAULT . "' }; "
            . "\$script:writes = @(); function Set-ServiceSddl([string] \$before, [string] \$after) { if (\$after -ne \$before) { \$script:writes += \$after } }; ";

        $result = $this->account($stub
            . "\$granted = Grant-ServiceControlToSids @('" . self::USER . "', 'S-1-5-18', '" . self::USER . "', 'S-1-5-21-7-1003', ''); "
            . "(\$granted -join ',') + '|' + \$script:writes.Count + '|' + \$script:writes[0]");

        [$granted, $writes, $sddl] = explode('|', $result);
        self::assertSame(self::USER . ',S-1-5-21-7-1003', $granted);
        self::assertSame('1', $writes);
        self::assertStringContainsString('(A;;CCLCSWRPWPLO;;;' . self::USER . ')', $sddl);
        self::assertStringContainsString('(A;;CCLCSWRPWPLO;;;S-1-5-21-7-1003)', $sddl);
        self::assertStringNotContainsString('(A;;CCLCSWRPWPLO;;;SY)', $sddl, 'LocalSystem runs the service and needs no grant.');

        self::assertSame('0', $this->account($stub . "Grant-ServiceControlToSids @() | Out-Null; \$script:writes.Count"));
    }

    public function testAnAccessDeniedIsToldApartFromOtherFailures(): void
    {
        $wrapped = 'New-Object System.InvalidOperationException ("outer", (New-Object System.ComponentModel.Win32Exception %d))';

        self::assertSame('True', $this->control('Test-TabularrAccessDenied (' . sprintf($wrapped, 5) . ')'));
        self::assertSame('False', $this->control('Test-TabularrAccessDenied (' . sprintf($wrapped, 1062) . ')'));
        self::assertSame(
            'failed',
            $this->control("(Start-TabularrService -ServiceName 'tabularr-no-such-service-7f3').Outcome"),
        );
    }

    /** The grants of a registration about to be replaced are read before it goes, and granted before the start. */
    public function testInstallServiceCarriesTheGrantsAndGrantsBeforeStarting(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');

        $carryAt = strpos($script, '$carriedControlSids = @(Get-ServiceControlSids (Get-ServiceSddl))');
        $uninstallAt = strpos($script, "\$existing = Get-Service -Name 'tabularr'");
        $readBackAt = strpos($script, 'Test-ServiceRunsAs $ServiceAccount $registeredAs');
        $grantAt = strpos($script, 'Grant-ServiceControlToSids $controlSids');
        $startAt = strpos($script, '& $serviceExe start');
        self::assertIsInt($carryAt);
        self::assertIsInt($uninstallAt);
        self::assertIsInt($readBackAt);
        self::assertIsInt($grantAt);
        self::assertIsInt($startAt);
        self::assertLessThan($uninstallAt, $carryAt, 'The old registration takes its grants with it.');
        self::assertLessThan($grantAt, $readBackAt);
        self::assertLessThan($startAt, $grantAt);
        self::assertStringContainsString('[string] $ControlUser,', $script);
    }

    /** setup.exe names the person at the keyboard, never the account running Setup. */
    public function testSetupPassesTheControlUserInTheServiceShapeOnly(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        preg_match('/function SelectedControlUser\(\): String;\nbegin\n(?<body>.*?)\nend;/s', $iss, $matches);
        $body = (string) ($matches['body'] ?? '');

        self::assertStringContainsString('InteractiveSessionUser()', $body);
        self::assertStringNotContainsString('GetUserNameString', $body, 'The account running Setup is the approving administrator, or SYSTEM under the updater.');
        self::assertStringContainsString(
            "  else if SelectedControlUser() <> '' then\n    Params := Params + ' -ControlUser \"' + SelectedControlUser() + '\"';",
            $iss,
        );

        $postInstall = $this->read('deploy/windows/installer/post-install.ps1');
        self::assertStringContainsString("\$controlArgs = @('-ControlUser', \$ControlUser)", $postInstall);
        self::assertStringContainsString('-DataDir $DataDir @accountArgs @controlArgs', $postInstall);
    }

    /** The tray and start-app.ps1 try the unelevated call first and relaunch elevated only on a refusal. */
    public function testTheUserSessionProgramsElevateOnlyWhenRefused(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');
        self::assertSame(1, preg_match('/private bool StopService\(bool thenStart\)\s*\{(.*?)\n        \}/s', $tray, $matches));
        $action = $matches[1] ?? '';
        $control = strpos($action, 'Supervisor.Control(false, out message)');
        $denied = strpos($action, 'case ControlOutcome.Denied:');
        $elevated = strpos($action, '-Force", true, verb, ');
        self::assertIsInt($control);
        self::assertIsInt($denied);
        self::assertIsInt($elevated);
        self::assertTrue($control < $denied && $denied < $elevated);
        self::assertSame(1, substr_count($tray, '"runas"'), 'The elevated relaunch lives in StartPowerShell alone.');
        self::assertSame(1, substr_count($tray, 'powershell.exe")'), 'Windows PowerShell is named once, by its full path.');

        $starter = $this->read('deploy/windows/start-app.ps1');
        $startAt = strpos($starter, '$start = Start-TabularrService -ServiceName $ServiceName');
        $deniedAt = strpos($starter, "if (\$start.Outcome -eq 'denied') {");
        $runAsAt = strpos($starter, '-Verb RunAs');
        self::assertIsInt($startAt);
        self::assertIsInt($deniedAt);
        self::assertIsInt($runAsAt);
        self::assertLessThan($deniedAt, $startAt);
        self::assertLessThan($runAsAt, $deniedAt);

        self::assertStringContainsString(". (Join-Path \$PSScriptRoot 'app-port.ps1')", $starter);
        self::assertStringNotContainsString('That is the gate', $starter);
        self::assertStringContainsString(". (Join-Path \$PSScriptRoot 'service-control.ps1')", $this->read('deploy/windows/app-port.ps1'));
    }

    private function account(string $expression): string
    {
        return $this->runHelper('deploy/windows/service-account.ps1', $expression);
    }

    private function control(string $expression): string
    {
        return $this->runHelper('deploy/windows/service-control.ps1', $expression);
    }

    /** Runs one PowerShell expression after dot-sourcing a helper, and returns its output. */
    private function runHelper(string $helper, string $expression): string
    {
        return $this->powerShell($helper, $expression);
    }

    private function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($contents);

        return $contents;
    }
}
