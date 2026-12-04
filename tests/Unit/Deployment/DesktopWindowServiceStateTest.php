<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * On the Service shape a start reads the service's state before it asks for approval, so a
 * running service raises no UAC prompt.
 *
 * It reads the window's start in `desktop/src/endpoint.rs`, whose decision the crate's own tests
 * cover, and runs the start the Start menu and the tray make, in `service-control.ps1`.
 */
final class DesktopWindowServiceStateTest extends TestCase
{
    public function testTheWindowReadsTheServicesStateBeforeItAsksForApproval(): void
    {
        $start = $this->method('fn start_service(&self, approval: &mut Approval)', '#[cfg(windows)]');
        $read = strpos($start, 'service_start(state)');
        $ask = strpos($start, 'StartServiceW(service');
        $elevated = strpos($start, 'self.start_service_elevated()');

        self::assertIsInt($read, 'The window asks for a start before it knows whether the service runs.');
        self::assertIsInt($ask);
        self::assertIsInt($elevated);
        self::assertLessThan($ask, $read);
        self::assertLessThan($elevated, $read);
        self::assertStringContainsString('ServiceStart::NotNeeded => return Ok(StartAnswer::Asked),', $start);
        self::assertMatchesRegularExpression(
            '/ServiceStart::Unreadable => \{\s+let said = if self\.port_is_hidden\(\) \{ PORT_IS_HIDDEN\.into\(\) \} else '
            . '\{ service_unreadable\(&self\.url\(\)\) \};\s+return Err\(std::io::Error::new\(std::io::ErrorKind::PermissionDenied, said\)\);/',
            $start,
            'An account that may not read the state gets the reason at once and no prompt.',
        );
        self::assertSame(1, substr_count($this->read('desktop/src/endpoint.rs'), 'self.start_service_elevated()'), 'Nothing else raises the prompt.');
    }

    /**
     * The window asks for the start again every few seconds. A prompt that was declined, or one
     * that was approved and whose elevated process has not started the service yet, would come
     * straight back.
     */
    public function testAStartPromptsOnceAndADeclinedPromptEndsIt(): void
    {
        self::assertStringContainsString(
            'ERROR_ACCESS_DENIED if approval.take() => {' . "\n" . '                let answer = self.start_service_elevated()?;',
            $this->method('fn start_service(&self, approval: &mut Approval)', '#[cfg(windows)]'),
        );

        $window = $this->read('desktop/src/main.rs');
        $start = strpos($window, "\nfn start_the_server(");
        self::assertIsInt($start);
        $body = substr($window, $start, (int) strpos($window, "\n}\n", $start) - $start);
        $approval = strpos($body, 'let mut approval = endpoint::Approval::default();');
        $ask = strpos($body, 'let mut ask_to_start = || {');
        self::assertIsInt($approval);
        self::assertIsInt($ask);
        self::assertLessThan($ask, $approval, 'The one prompt is counted per ask rather than per start.');
        self::assertSame(2, substr_count($body, 'Ok(StartAnswer::Declined(said)) => return fail(said, true),'));
    }

    /** An account that may not read the service would otherwise be told that setup did not finish. */
    public function testAServiceTheAccountMayNotReadStillMakesTheServiceShape(): void
    {
        self::assertStringContainsString('error == 0 || error == ERROR_ACCESS_DENIED', $this->read('desktop/src/shape.rs'));
    }

    public function testTheStartMenusStartAsksNothingOfARunningService(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('service-control.ps1 runs under Windows PowerShell.');
        }

        // The service controller is a stand-in whose start is refused, as for an account that
        // holds no grant.
        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command',
            '$ErrorActionPreference = "Stop"; . "' . $this->path('deploy/windows/service-control.ps1') . '"; '
            . 'function New-Object { param($TypeName, $ArgumentList) $service = [pscustomobject]@{ Status = $global:state }; '
            . '$service | Add-Member ScriptMethod Start { $global:started = $true; throw (Microsoft.PowerShell.Utility\New-Object System.ComponentModel.Win32Exception 5) }; '
            . '$service | Add-Member ScriptMethod Dispose { }; return $service }; '
            . 'foreach ($state in "Running", "StartPending", "Stopped") { $global:state = $state; $global:started = $false; $outcome = (Start-TabularrService).Outcome; Write-Output "${state}: $outcome, start asked: $global:started" }',
        ]);
        $process->setTimeout(null);
        $process->run();

        self::assertSame(
            "Running: requested, start asked: False\r\nStartPending: requested, start asked: False\r\nStopped: denied, start asked: True\r\n",
            $process->getOutput(),
            $process->getErrorOutput(),
        );
    }

    /** A method's text from its signature, the one this attribute precedes, to its closing brace. */
    private function method(string $signature, string $attribute): string
    {
        $source = $this->read('desktop/src/endpoint.rs');
        $start = strpos($source, $attribute . "\n    " . $signature);
        self::assertIsInt($start, 'desktop/src/endpoint.rs has no ' . $signature);
        $end = strpos($source, "\n    }\n", $start);
        self::assertIsInt($end);

        return substr($source, $start, $end - $start);
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private function read(string $relative): string
    {
        $source = file_get_contents($this->path($relative));
        self::assertIsString($source);

        return str_replace("\r\n", "\n", $source);
    }
}
