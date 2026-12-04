<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Windows service must refuse a data root it cannot use, the way the systemd unit does.
 *
 * A lab guest measured the gap: a `db_dir` on a UNC path left the Windows service
 * reporting Running while the port answered a bare HTTP 500, with nothing created on the
 * share and no message naming a network filesystem. Linux refuses the identical
 * configuration at boot, because the unit's `ExecStartPre=` runs `provision.php` and
 * honors its exit code. Windows has no `ExecStartPre`; `deploy/run-app.ps1`
 * is where the equivalent has to live.
 *
 * Two things are asserted, and the second is the one that would rot quietly: the preflight
 * runs at all, and it runs after `Initialize-PhpIni`. The mapped-drive half of the
 * check reaches `GetDriveTypeW` through FFI, and FFI arrives only with the rendered ini
 * that `PHPRC` points at. So a preflight placed above that line still refuses a UNC path
 * and silently stops noticing mapped drives, which is the harder half of the bug.
 */
final class WindowsServiceRefusesABadDataRootTest extends TestCase
{
    private function runApp(): string
    {
        $path = dirname(__DIR__, 3) . '/deploy/run-app.ps1';
        self::assertFileExists($path);
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        return $contents;
    }

    public function testTheLaunchPathRunsTheProvisionPreflight(): void
    {
        $script = $this->runApp();

        self::assertStringContainsString(
            'bin\\provision.php',
            $script,
            'run-app.ps1 never runs provision.php, so a Windows service starts over a data root '
            . 'the preflight would have refused — the HTTP 500 OS_TESTING_MATRIX.md row M20 records.',
        );
        self::assertStringContainsString(
            'Assert-DataRootIsUsable $FrankenPhp',
            $script,
            'The preflight is defined but never called from the launch loop.',
        );
    }

    public function testAFailedPreflightStopsTheServiceInsteadOfBeingLogged(): void
    {
        $script = $this->runApp();
        $body = $this->functionBody($script, 'Assert-DataRootIsUsable');

        self::assertStringContainsString(
            'throw',
            $body,
            'The preflight logs its refusal and starts the server anyway. A service that is '
            . 'Running must serve: the refusal has to fail the launch so Services shows it '
            . 'stopped and the reason is the last line in the log.',
        );
        self::assertStringContainsString(
            '$provisionExit -ne 0',
            $body,
            'The preflight does not check provision.php\'s exit code, which is the only thing '
            . 'that distinguishes a refusal from an ordinary idempotent run.',
        );
    }

    public function testThePreflightRunsAfterThePhpIniIsRendered(): void
    {
        $script = $this->runApp();

        $iniAt = strpos($script, 'Initialize-PhpIni $FrankenPhp');
        $preflightAt = strpos($script, 'Assert-DataRootIsUsable $FrankenPhp');

        self::assertIsInt($iniAt, 'The launch loop no longer renders the php.ini.');
        self::assertIsInt($preflightAt, 'The launch loop no longer runs the data-root preflight.');
        self::assertGreaterThan(
            $iniAt,
            $preflightAt,
            'The preflight runs before Initialize-PhpIni, so PHPRC is unset and the bundle has no '
            . 'FFI. The UNC check still fires, but the mapped-drive check silently degrades to '
            . '"cannot tell" — which is the case that produced a 500 rather than a refusal.',
        );
    }

    /**
 * Redirecting a NATIVE command's stderr at all is a trap in Windows PowerShell 5.1:
 * each stderr line comes back wrapped in an ErrorRecord, and this script sets
 * `$ErrorActionPreference = 'Stop'`, so the first line `provision.php` writes throws
 * before its exit code can be read.
 *
 * `2>&1` is the well-known half. `2> $file` behaves the same way, which is the half
 * that cost a guest run: measured on a fresh Windows guest at 0.1.0.2404-beta, the
 * service did stop, but the refusal reached the log as a `NativeCommandError` stack
 * trace naming run-app.ps1 rather than the message that names the fix. And the exit
 * code went with it. `Start-Process -RedirectStandardError` hands the stream to a file
 * outside the error machinery and returns the real `ExitCode`.
 */
    public function testThePreflightDoesNotRedirectNativeStderrThroughPowerShell(): void
    {
        $body = $this->functionBody($this->runApp(), 'Assert-DataRootIsUsable');

        foreach (['2>&1', '2>'] as $redirect) {
            self::assertStringNotContainsString(
                $redirect,
                $body,
                'The preflight redirects provision.php\'s stderr with "' . $redirect . '", which '
                . 'wraps every line in an ErrorRecord and throws under $ErrorActionPreference = '
                . '\'Stop\' before the exit code can be read. Use Start-Process with '
                . '-RedirectStandardError instead.',
            );
        }

        self::assertStringContainsString(
            '-RedirectStandardError',
            $body,
            'The preflight no longer captures provision.php\'s stderr to a file, so the refusal '
            . 'that names the fix never reaches the service log.',
        );
        self::assertStringContainsString(
            '$probe.ExitCode',
            $body,
            'The preflight no longer reads the real exit code from the started process.',
        );
    }

    /**
 * The refusal has to survive being READ, and `Get-Content` is where it stops doing so.
 *
 * `provision.php` writes UTF-8. Windows PowerShell 5.1's `Get-Content` decodes with the
 * ANSI codepage unless told otherwise, so the bytes never come back as the string that
 * was written: measured on a Windows host, the refusal's em dash returned as the three
 * characters `â€”` and its middle dot as `Â·`, the mojibake a Windows lab guest
 * reported. That is not a display quirk. The mangled string is
 * what this function then logs AND what it interpolates into the `throw`, so the
 * operator-facing sentence is re-spelled before anyone sees it.
 *
 * The remedy is the encoder, never an ASCII rewrite of the message: the text comes from
 * PHP and stays as written.
 */
    public function testThePreflightReadsProvisionOutputAsUtf8(): void
    {
        $body = $this->functionBody($this->runApp(), 'Assert-DataRootIsUsable');

        self::assertStringNotContainsString(
            'Get-Content',
            $body,
            'The preflight reads provision.php\'s captured output with Get-Content, which on '
            . 'Windows PowerShell 5.1 decodes UTF-8 as the ANSI codepage. The refusal reaches '
            . 'the log and the throw already mojibaked. Read it with '
            . '[System.IO.File]::ReadAllLines($path, $utf8NoBom) instead.',
        );
        self::assertMatchesRegularExpression(
            '/New-Object\s+System\.Text\.UTF8Encoding\s*\(\s*\$false\s*\)/i',
            $body,
            'The preflight no longer builds a BOM-less UTF-8 encoder to read provision.php\'s '
            . 'output with.',
        );
        self::assertStringContainsString(
            'ReadAllLines',
            $body,
            'The preflight no longer reads its captured stdout/stderr through an explicitly '
            . 'encoded reader.',
        );
    }

    /**
 * The single writing point for everything a Windows operator reads.
 *
 * Under the service there is no `-LogFile`: `Write-Log` writes to this process's stdout
 * and WinSW's `<logpath>` captures it into `tabularr.out.log`. PowerShell encodes
 * that stream with `[Console]::OutputEncoding`, which 5.1 leaves on the OEM console
 * codepage. 437 on a stock install, which has no em dash. Measured here: with the read
 * side fixed but the encoder left alone, the refusal's em dash still left the process as
 * a lone `?`; with both, the log carries the bytes E2 80 94.
 *
 * Same defect and same remedy as the `bin/windows` bridges already pin
 * ({@see \Tests\Unit\Deployment\WindowsBridgeScriptsReturnUtf8Test}); the supervisor was
 * simply outside that policy's scope, and it writes the one message this deployment most
 * wants read.
 */
    public function testTheSupervisorPinsItsOwnStdoutToUtf8(): void
    {
        $script = $this->runApp();

        self::assertMatchesRegularExpression(
            '/\[Console\]::OutputEncoding\s*=\s*New-Object\s+System\.Text\.UTF8Encoding\s*\(\s*\$false\s*\)/i',
            $script,
            'run-app.ps1 does not pin [Console]::OutputEncoding to a BOM-less UTF8Encoding, so '
            . 'every non-ASCII character in a supervisor line is re-encoded into the machine\'s '
            . 'console codepage on its way into tabularr.out.log.',
        );

        $encoderAt = strpos($script, '[Console]::OutputEncoding');
        $writeLogAt = strpos($script, 'function Write-Log');
        self::assertIsInt($encoderAt);
        self::assertIsInt($writeLogAt, 'run-app.ps1 has no Write-Log function.');
        self::assertLessThan(
            $writeLogAt,
            $encoderAt,
            'The output encoder is pinned after Write-Log is defined. It has to be set before '
            . 'any line can be written, or the first lines of a launch, which include the '
            . 'refusal on a bad data root, go out under the old codepage.',
        );
    }

    /**
 * The CODE of a PowerShell function: its declaration through the closing brace in
 * column 0 that ends it, with `#` comment lines removed.
 *
 * Bounded by the brace rather than by "up to the next function", which in this script
 * runs on through hundreds of lines of top-level code and would make every assertion
 * here answer about the wrong text. Comments are stripped because this file asserts
 * that certain constructs are ABSENT, and the comments in run-app.ps1 name the very
 * constructs they exist to warn against. A prose warning about `2>&1` would fail the
 * test that checks `2>&1` is not used.
 */
    private function functionBody(string $script, string $name): string
    {
        $start = strpos($script, 'function ' . $name);
        self::assertIsInt($start, 'run-app.ps1 has no ' . $name . ' function.');

        $close = strpos($script, "\n}", $start);
        self::assertIsInt($close, $name . ' has no closing brace in column 0.');

        $code = [];
        foreach (explode("\n", substr($script, $start, $close - $start)) as $line) {
            if (str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $code[] = $line;
        }

        return implode("\n", $code);
    }
}
