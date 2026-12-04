<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Process;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\PowerShellSession;
use Tests\Support\Process\RunsPowerShell;

/**
 * A script run in a session answers as it does in a process of its own, so a test class may
 * share one.
 */
final class PowerShellSessionTest extends TestCase
{
    use RunsPowerShell;

    public function testAScriptReturnsWhatItPrints(): void
    {
        $session = $this->powerShellSession();

        self::assertSame('a b', $session->run("'a'; 'b'"));
        self::assertSame('', $session->run('$null'));
        self::assertSame('hosté', $session->run("Write-Host 'host' -NoNewline; [string] [char] 0xE9"));
        self::assertSame("two\nlines", $session->run('"two`nlines"'));
    }

    /** A function, a variable, a preference, and an exit code end with the script that set them. */
    public function testNothingAScriptSetsReachesTheNext(): void
    {
        $session = $this->powerShellSession();
        $session->run('function icacls.exe { "stand-in" }; $left = 1; $ErrorActionPreference = "SilentlyContinue"; & cmd.exe /c "exit 5"');

        self::assertSame(
            'Application||Stop|0',
            $session->run('[string] (Get-Command icacls.exe).CommandType + "|$left|$ErrorActionPreference|$LASTEXITCODE"'),
        );
    }

    /** A function a script defines after another stands in for it in the functions that call it. */
    public function testAStandInReachesTheFunctionsThatCallIt(): void
    {
        self::assertSame(
            'stand-in',
            $this->powerShellSession()->run('function Inner { "real" }; function Outer { Inner }; function Inner { "stand-in" }; Outer'),
        );
    }

    /** An error that a script alone runs past is run past here, and is reported once. */
    public function testAnErrorAScriptRunsPastIsReported(): void
    {
        $session = $this->powerShellSession();

        self::assertSame('after', $session->run('$ErrorActionPreference = "Continue"; [int] "x"; "after"'));
        self::assertStringContainsString('Cannot convert value "x"', $session->errors());
        self::assertSame('2', $session->run('$ErrorActionPreference = "Stop"; & cmd.exe /c "echo no 1>&2 & exit 2" | Out-Null; $LASTEXITCODE'));
        self::assertSame('no', trim($session->errors()));
        self::assertSame('', $session->errors());
    }

    /** @return array<string, array{string, string}> */
    public static function scriptsThatEndTheSession(): array
    {
        return [
            'a throw' => ['throw "the reason"', 'the reason'],
            'an error under Stop' => ['Get-Item "C:\\no-such-folder-here"', 'no-such-folder-here'],
            'a script that does not parse' => ['if (', 'Missing condition'],
            'an exit' => ['exit 3', 'ended Windows PowerShell'],
        ];
    }

    #[DataProvider('scriptsThatEndTheSession')]
    public function testAnErrorThatEndsAScriptIsNamedAndEndsTheSession(string $script, string $reason): void
    {
        $session = $this->powerShellSession();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($reason);
        try {
            $session->run($script);
        } finally {
            self::assertFalse($session->isRunning());
        }
    }

    /** A script past the limit is named, and ended with the session. */
    public function testAScriptPastTheLimitEndsTheSession(): void
    {
        $this->powerShellSession();
        $session = new PowerShellSession(limitSeconds: 2.0);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('The script ran past 2 s: Start-Sleep');
        $session->run('Start-Sleep -Seconds 60');
    }

    public function testAnEndedSessionLeavesNoFile(): void
    {
        $session = $this->powerShellSession();
        $mark = $session->run('$Mark');
        $files = static fn(): array => glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . $mark . '.*') ?: [];
        self::assertCount(2, $files());

        $session->end();

        self::assertSame([], $files());
        self::assertFalse($session->isRunning());
    }
}
