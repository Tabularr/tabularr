<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\PowerShellLiteral;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Process/PowerShellLiteral.php
 *
 * A value written as a literal reaches PowerShell as it is, whatever kind of quote mark, sigil,
 * or letter it holds.
 */
final class PowerShellLiteralTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string}> */
    public static function values(): iterable
    {
        yield 'a plain quote' => ["it's"];
        yield 'a typographic apostrophe' => ['Pat’s films'];
        yield 'every kind of single quote' => ["'‘’‚‛"];
        yield 'two quotes of one kind in a row' => ["a''b’’c"];
        yield 'a sigil, a backtick, and a subexpression' => ['$HOME `n $(whoami) @(1)'];
        yield 'letters past ASCII and an emoji' => ['Ünïcødé 映画 🎬'];
        yield 'double quotes' => ['say "hi" “there”'];
    }

    #[DataProvider('values')]
    #[RequiresOperatingSystemFamily('Windows')]
    public function testPowerShellReadsTheValueAsItIs(string $value): void
    {
        $dir = $this->createTemporaryDirectory('powershell-literal');
        $script = $dir . '/echo.ps1';
        $out = $dir . '/out.txt';
        // The value goes out as UTF-8 through a file, so the console's code page plays no part.
        self::assertNotFalse(file_put_contents($script, "\u{FEFF}" . '[IO.File]::WriteAllText(' . PowerShellLiteral::quote($out) . ', ' . PowerShellLiteral::quote($value) . ")\n"));

        $process = proc_open(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertSame($value, (string) @file_get_contents($out), $err);
    }

    public function testEscapeDoublesEachQuoteMarkAndNothingElse(): void
    {
        self::assertSame("a''b‘‘c’’d‚‚e‛‛f\"g", PowerShellLiteral::escape("a'b‘c’d‚e‛f\"g"));
        self::assertSame("'x'", PowerShellLiteral::quote('x'));
    }
}
