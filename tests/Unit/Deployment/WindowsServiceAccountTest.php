<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RunsPowerShell;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `install-service.ps1 -ServiceAccount` puts the service on the account, in the form the WinSW
 * the installer ships reads, and fails when the registration did not take it.
 *
 * WinSW 2 reads `<domain>` and `<user>` and ignores WinSW 3's `<username>`, so a manifest in
 * the other form left a lab install on LocalSystem while every step reported success. The
 * behavioral half runs `deploy/windows/service-account.ps1` under Windows PowerShell. The
 * wiring half reads the two scripts that use it, for the order of their steps.
 */
final class WindowsServiceAccountTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use RunsPowerShell;

    private const string HELPER = 'deploy/windows/service-account.ps1';

    public function testALocalAccountIsRenderedAsWinSwTwosDomainAndUser(): void
    {
        $element = $this->call("Get-ServiceAccountElement '.\\mediasvc' 'p&w<'");

        self::assertStringContainsString('<domain>.</domain>', $element);
        self::assertStringContainsString('<user>mediasvc</user>', $element);
        self::assertStringContainsString('<password>p&amp;w&lt;</password>', $element);
        self::assertStringContainsString('<allowservicelogon>true</allowservicelogon>', $element);
        self::assertStringNotContainsString('<username>', $element, 'WinSW 2 ignores <username> and runs the service as LocalSystem.');
    }

    public function testABuiltInAccountCarriesItsAuthorityAndNoPassword(): void
    {
        $element = $this->call("Get-ServiceAccountElement 'NT AUTHORITY\\NetworkService' ''");

        self::assertStringContainsString('<domain>NT AUTHORITY</domain>', $element);
        self::assertStringContainsString('<user>NetworkService</user>', $element);
        self::assertStringNotContainsString('<password>', $element);
    }

    public function testNoAccountRendersNothingAndAnUnqualifiedOneIsRefused(): void
    {
        self::assertSame('', $this->call("Get-ServiceAccountElement '' ''"));
        self::assertStringContainsString(
            'must be qualified',
            $this->call("try { Get-ServiceAccountElement 'mediasvc' 'pw' } catch { \$_.Exception.Message }"),
        );
    }

    public function testTheRegistrationIsComparedByAccountRatherThanBySpelling(): void
    {
        $cases = [
            "Test-ServiceRunsAs '' 'LocalSystem'" => 'True',
            "Test-ServiceRunsAs '.\\xferp3' 'LocalSystem'" => 'False',
            "Test-ServiceRunsAs 'NT AUTHORITY\\NetworkService' 'NT AUTHORITY\\NETWORK SERVICE'" => 'True',
            "Test-ServiceRunsAs 'NT AUTHORITY\\NetworkService' 'LocalSystem'" => 'False',
            "Test-ServiceRunsAs '.\\nobody-f17' '.\\NOBODY-F17'" => 'True',
            "Test-ServiceRunsAs '.\\nobody-f17' 'OTHERHOST\\nobody-f17'" => 'False',
            "Test-ServiceRunsAs '.\\nobody-f17' ''" => 'False',
        ];

        foreach ($cases as $call => $expected) {
            self::assertSame($expected, $this->call($call), $call);
        }
    }

    public function testOnlyTheWinSwMajorVersionTheAccountIsRenderedForIsAccepted(): void
    {
        self::assertSame('True', $this->call("Test-WinSwReadsServiceAccount '2.12.0.0'"));
        self::assertSame('False', $this->call("Test-WinSwReadsServiceAccount '3.0.0-alpha.11'"));
        self::assertSame('False', $this->call("Test-WinSwReadsServiceAccount ''"));
        self::assertStringContainsString(
            'would run as LocalSystem',
            $this->call("try { Assert-WinSwReadsServiceAccount (Get-Command powershell.exe).Source } catch { \$_.Exception.Message }"),
        );
    }

    /** The account is checked before the manifest is written and read back before the start. */
    public function testInstallServiceChecksTheWinSwFirstAndTheRegistrationBeforeStarting(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');

        self::assertStringContainsString(". (Join-Path \$PSScriptRoot 'service-account.ps1')", $script);
        self::assertStringNotContainsString('function Get-ServiceAccountElement', $script, 'One renderer, in the helper.');
        $assertAt = strpos($script, 'Assert-WinSwReadsServiceAccount $WinSw');
        $writeAt = strpos($script, 'Set-Content -Path $manifest');
        $installAt = strpos($script, '& $serviceExe install');
        $readBackAt = strpos($script, 'Test-ServiceRunsAs $ServiceAccount $registeredAs');
        $startAt = strpos($script, '& $serviceExe start');
        self::assertIsInt($assertAt);
        self::assertIsInt($writeAt);
        self::assertIsInt($installAt);
        self::assertIsInt($readBackAt);
        self::assertIsInt($startAt);
        self::assertLessThan($writeAt, $assertAt);
        self::assertLessThan($readBackAt, $installAt);
        self::assertLessThan($startAt, $readBackAt, 'A service on the wrong account must not be started.');
    }

    public function testTheInstallerShipsOnlyAWinSwThatReadsTheAccount(): void
    {
        $script = $this->read('deploy/windows/installer/build-installer.ps1');

        $assertAt = strpos($script, 'Assert-WinSwReadsServiceAccount $WinSw');
        $copyAt = strpos($script, "Copy-Item -LiteralPath \$WinSw -Destination (Join-Path \$runtimeDir 'winsw\\winsw.exe')");
        self::assertIsInt($assertAt);
        self::assertIsInt($copyAt);
        self::assertLessThan($copyAt, $assertAt);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function renderedAccounts(): iterable
    {
        yield 'a local account, its password carrying XML specials' => ["'.\\mediasvc' 'p&w<\"x'", ".\\mediasvc|p&w<\"x"];
        yield 'a built-in account with no password' => ["'NT AUTHORITY\\NetworkService' ''", 'NT AUTHORITY\\NetworkService|'];
    }

    /** An update registers the service again from the manifest, so the manifest must give back what it was rendered with. */
    #[DataProvider('renderedAccounts')]
    public function testAManifestGivesBackTheAccountItWasRenderedWith(string $arguments, string $expected): void
    {
        $manifest = $this->renderManifest("Get-ServiceAccountElement {$arguments}");

        self::assertSame(
            $expected,
            $this->call("\$kept = Get-ManifestServiceAccount '{$manifest}'; \$kept.Account + '|' + \$kept.Password"),
        );
    }

    public function testAManifestWithoutAnAccountWinSwReadsGivesNone(): void
    {
        $none = $this->renderManifest("''");
        $winSwThree = $this->renderManifest("'<serviceaccount><username>.\\mediasvc</username><password>pw</password></serviceaccount>'");

        foreach ([$none, $winSwThree, $none . '.missing'] as $manifest) {
            self::assertSame('True', $this->call("\$null -eq (Get-ManifestServiceAccount '{$manifest}')"), $manifest);
        }
    }

    /** The kept account is read before the manifest that holds its password is rendered again. */
    public function testInstallServiceKeepsTheRegisteredAccountOnlyWhenAsked(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');

        $askedAt = strpos($script, 'if ($KeepServiceAccount -and [string]::IsNullOrWhiteSpace($ServiceAccount)) {');
        $readAt = strpos($script, "Get-ManifestServiceAccount (Join-Path \$ServiceDir 'tabularr.xml')");
        $renderAt = strpos($script, '$serviceAccountElement = Get-ServiceAccountElement $ServiceAccount $ServicePassword');
        $writeAt = strpos($script, 'Set-Content -Path $manifest');
        self::assertIsInt($askedAt);
        self::assertIsInt($readAt);
        self::assertIsInt($renderAt);
        self::assertIsInt($writeAt);
        self::assertLessThan($readAt, $askedAt);
        self::assertLessThan($renderAt, $readAt, 'The kept account must reach the element that is rendered.');
        self::assertLessThan($writeAt, $readAt, 'Rendering the manifest first would lose the password it holds.');
        self::assertStringContainsString(
            'if ($keepRegistrationAs -eq \'\') {' . "\n    Write-Log 'installing'",
            $script,
            'A registration whose password is unknown must not be replaced.',
        );
    }

    /** setup.exe stops a service it keeps rather than removing it, and post-install.ps1 asks to keep its account. */
    public function testAnUpdateKeepsTheServiceAndItsAccount(): void
    {
        self::assertStringContainsString(
            "\$accountArgs = @('-KeepServiceAccount')",
            $this->read('deploy/windows/installer/post-install.ps1'),
        );

        preg_match('/function StopAndPrepare.*?\n(?<body>.*?)\nend;/s', $this->read('deploy/windows/installer/tabularr.iss'), $matches);
        $prepare = (string) ($matches['body'] ?? '');
        self::assertMatchesRegularExpression(
            '/if FileExists\(ServiceScript\) and not ProgramFolderWasOpen\s+and not \(ShapeIsService\(\) and ServiceIsRegistered\(\)\) then\s+Exec\(\'powershell\.exe\',\s+\'-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "\' \+ ServiceScript \+ \'" -Uninstall\'/',
            $prepare,
            'An update in the service shape must keep the manifest that holds its account.',
        );
    }

    /**
     * setup.exe and the uninstaller stop a registered service before the task's removal.
     *
     * Both scripts end the service's supervisor even when their own shape is absent, and the
     * SCM restarts a service whose supervisor dies, 15 seconds later, in the middle of the copy.
     */
    public function testAnUpdateStopsTheServiceBeforeEitherRemovalRuns(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');
        self::assertLessThan(
            (int) strpos($iss, 'RunOnceId: "StopTabularrLogonTask"'),
            (int) strpos($iss, 'RunOnceId: "StopTabularrService"'),
            'The uninstaller removes the service before the task, for the same reason.',
        );

        preg_match('/function StopAndPrepare.*?\n(?<body>.*?)\nend;/s', $iss, $matches);
        $prepare = (string) ($matches['body'] ?? '');
        $stopAt = strpos($prepare, "if ServiceIsRegistered() then\n  begin\n    ServiceStoppedHere := True;\n    Exec('powershell.exe',\n      '-NoProfile -NonInteractive -Command \"Stop-Service -Name {#ServiceName} -Force");
        $taskRemovalAt = strpos($prepare, "LogonTaskScript + '\" -Uninstall'");
        $serviceRemovalAt = strpos($prepare, "ServiceScript + '\" -Uninstall'");

        self::assertIsInt($stopAt, 'PrepareToInstall must stop a registered service whatever the chosen shape.');
        self::assertIsInt($taskRemovalAt);
        self::assertIsInt($serviceRemovalAt);
        self::assertLessThan($taskRemovalAt, $stopAt, 'The task removal ends the service supervisor, so the service stops first.');
        self::assertLessThan($serviceRemovalAt, $stopAt);
    }

    /**
     * The stopped service's supervisor ends before its program is replaced.
     *
     * It stays, with that program open, while a Setup the app started holds the output pipe it
     * reads, and replacing the program then fails with the service already unregistered.
     */
    public function testTheStoppedServicesSupervisorEndsBeforeItsProgramIsReplaced(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');
        $endAt = strpos($script, 'Where-Object { $_.Path -eq $serviceExe }');
        $copyAt = strpos($script, 'Copy-Item -Path $WinSw -Destination $serviceExe -Force');
        $unregisteredAt = strpos($script, '$existingState = Wait-ServiceUnregistered');

        self::assertIsInt($endAt);
        self::assertIsInt($copyAt);
        self::assertIsInt($unregisteredAt);
        self::assertLessThan($copyAt, $endAt);
        self::assertLessThan($endAt, $unregisteredAt, 'Only a service that has stopped has its supervisor ended.');
    }

    /** The service's own account may stop it, and the grant is added once. */
    public function testTheServiceAccountIsGrantedTheStopOnce(): void
    {
        $default = 'D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCLCSWLOCRRC;;;SU)S:(AU;FA;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;WD)';
        $granted = $this->call("Add-ServiceAce '{$default}' 'S-1-5-21-7-1002' \$TabularrServiceStopRights");

        self::assertSame('D:(A;;LCWPLO;;;S-1-5-21-7-1002)(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCLCSWLOCRRC;;;SU)S:(AU;FA;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;WD)', $granted);
        self::assertSame($granted, $this->call("Add-ServiceAce '{$granted}' 'S-1-5-21-7-1002' \$TabularrServiceStopRights"), 'A second run must not add a second ACE.');
        self::assertSame(
            'O:SYD:AI(A;;LCWPLO;;;NS)(A;;CCLCSWLOCRRC;;;SU)',
            $this->call("Add-ServiceAce 'O:SYD:AI(A;;CCLCSWLOCRRC;;;SU)' 'S-1-5-20' \$TabularrServiceStopRights"),
            'The ACE goes after the DACL\'s flags.',
        );
        self::assertSame(
            'D:(A;;CCLCSWRPWPDTLOCRRC;;;S-1-5-21-7-1002)',
            $this->call("Add-ServiceAce 'D:(A;;CCLCSWRPWPDTLOCRRC;;;S-1-5-21-7-1002)' 'S-1-5-21-7-1002' \$TabularrServiceStopRights"),
        );
    }

    /** The grant comes after the read-back names the account and before the service starts. */
    public function testInstallServiceGrantsTheStopBeforeStarting(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');

        $readBackAt = strpos($script, 'Test-ServiceRunsAs $ServiceAccount $registeredAs');
        $grantAt = strpos($script, 'Grant-ServiceStopToServiceSid $registeredAs');
        $startAt = strpos($script, '& $serviceExe start');
        self::assertIsInt($readBackAt);
        self::assertIsInt($grantAt);
        self::assertIsInt($startAt);
        self::assertLessThan($grantAt, $readBackAt);
        self::assertLessThan($startAt, $grantAt, 'A refusal at the first start has to be able to stop the service.');
    }

    /**
     * The stop goes to NT SERVICE\tabularr, whose SID is the one Windows derives from the
     * service's name, so another program running as NetworkService cannot stop the service.
     * The value is the one a Windows 11 lab clone reported for the registered service.
     */
    public function testTheServiceSidIsTheOneWindowsDerivesFromItsName(): void
    {
        self::assertSame('S-1-5-80-903710829-906727006-437359954-487035435-4215636635', $this->call('Get-TabularrServiceSid'));
        self::assertStringContainsString('(Add-ServiceAce $sddl (Get-TabularrServiceSid) $TabularrServiceStopRights)', $this->read(self::HELPER));
    }

    /** Each registration turns the service SID on after the read-back and before the start. */
    public function testInstallServiceTurnsTheServiceSidOnBeforeStarting(): void
    {
        $script = $this->read('deploy/windows/install-service.ps1');
        $helper = $this->read(self::HELPER);

        self::assertStringContainsString('& sc.exe sidtype $TabularrServiceName unrestricted', $helper);
        self::assertStringContainsString("-notmatch 'SERVICE_SID_TYPE:\\s*UNRESTRICTED'", $helper, 'The type is read back, not assumed.');
        $readBackAt = strpos($script, 'Test-ServiceRunsAs $ServiceAccount $registeredAs');
        $sidAt = strpos($script, "\nEnable-TabularrServiceSid\n");
        $startAt = strpos($script, '& $serviceExe start');
        self::assertIsInt($readBackAt);
        self::assertIsInt($sidAt);
        self::assertIsInt($startAt);
        self::assertLessThan($sidAt, $readBackAt);
        self::assertLessThan($startAt, $sidAt, 'The folders were granted to the service SID alone, so it is in the token before the start.');
    }

    /** Renders the shipped manifest template with the given account element and returns its path. */
    private function renderManifest(string $elementExpression): string
    {
        $path = $this->createTemporaryDirectory('service-manifest') . DIRECTORY_SEPARATOR . 'tabularr.xml';
        $template = dirname(__DIR__, 3) . '/deploy/windows/tabularr.xml';
        $this->call(
            "\$rendered = (Get-Content -Path '{$template}' -Raw -Encoding UTF8).Replace('{{SERVICE_ACCOUNT}}', ({$elementExpression})); "
            . "Set-Content -Path '{$path}' -Value \$rendered -Encoding utf8; 'ok'",
        );

        return $path;
    }

    /** Runs one PowerShell expression after dot-sourcing the helper, and returns its output. */
    private function call(string $expression): string
    {
        return $this->powerShell(self::HELPER, $expression);
    }

    private function read(string $relative): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relative);
        self::assertIsString($contents);

        return $contents;
    }
}
