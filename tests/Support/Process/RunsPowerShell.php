<?php

declare(strict_types=1);

namespace Tests\Support\Process;

use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;

/** Runs a test class's PowerShell in one process, started before its first test and ended after its last. */
trait RunsPowerShell
{
    private static ?PowerShellSession $powerShell = null;

    /** A process that starts here is the class's, and one a test starts is ended with the test. */
    #[BeforeClass]
    public static function startPowerShell(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::$powerShell = new PowerShellSession();
        }
    }

    #[AfterClass]
    public static function endPowerShell(): void
    {
        self::$powerShell?->end();
        self::$powerShell = null;
    }

    /** Runs one expression after dot-sourcing the repository's script, and returns what it printed. */
    private function powerShell(string $script, string $expression): string
    {
        return $this->powerShellSession()->run(
            '$ErrorActionPreference = "Stop"; . ' . self::powerShellString(dirname(__DIR__, 3) . '/' . $script)
            . '; [string] $(' . $expression . ')',
        );
    }

    /**
     * Runs the repository's script with the arguments, as `powershell.exe -File` does.
     *
     * @param list<string> $arguments each a parameter's name or a value
     *
     * @return array{int, string} the exit code, and what went to standard error
     */
    private function runPowerShellScript(string $script, array $arguments): array
    {
        $call = '$ErrorActionPreference = "Continue"; & ' . self::powerShellString(dirname(__DIR__, 3) . '/' . $script);
        foreach ($arguments as $argument) {
            $call .= ' ' . (preg_match('/^-[A-Za-z]+$/', $argument) === 1 ? $argument : self::powerShellString($argument));
        }
        $this->powerShellSession()->errors();
        $code = $this->powerShellSession()->run($call . ' | Out-Null; $LASTEXITCODE');

        return [(int) $code, $this->powerShellSession()->errors()];
    }

    private static function powerShellString(string $text): string
    {
        return "'" . str_replace("'", "''", $text) . "'";
    }

    private function powerShellSession(): PowerShellSession
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('The script runs under Windows PowerShell.');
        }
        if (self::$powerShell === null || !self::$powerShell->isRunning()) {
            self::$powerShell?->end();
            self::$powerShell = new PowerShellSession();
        }

        return self::$powerShell;
    }
}
