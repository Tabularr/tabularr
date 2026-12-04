<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Every `bin/windows` bridge must pin its stdout to UTF-8 before it writes anything.
 *
 * These scripts exist to carry a binary's output back to PHP, such as ffmpeg's decode
 * summary. PowerShell encodes whatever it writes to stdout with
 * `[Console]::OutputEncoding`, which defaults to the machine's console codepage. OEM
 * 437 on a stock Windows install. Left alone, `é` (C3 A9) leaves as the single byte 82,
 * PHP receives text that is not valid UTF-8, and `json_encode()` throws where the payload
 * is written. The file is then silently left with no mediainfo at all and never retried.
 *
 * Measured on a fresh install: 19 of 905 files lost their mediainfo that way, and all 19
 * were the ones with a Japanese title, an accent or a `²` somewhere in mediainfo's output.
 *
 * A source scan, because the failure is invisible on any machine whose console already
 * runs UTF-8. Which is what a developer box tends to have, and precisely why this shipped.
 * This keeps the line from quietly going away on the Linux build too.
 */
final class WindowsBridgeScriptsReturnUtf8Test extends TestCase
{
    public function testEveryWindowsBridgeScriptPinsItsOutputEncodingToUtf8(): void
    {
        $scripts = glob(dirname(__DIR__, 3) . '/bin/windows/*.ps1') ?: [];
        // A floor, so a moved directory fails the test instead of passing it by
        // scanning nothing at all.
        self::assertGreaterThanOrEqual(1, count($scripts), 'No bin/windows PowerShell scripts found to check.');

        $offenders = [];
        foreach ($scripts as $path) {
            $contents = (string) file_get_contents($path);
            $assignsUtf8 = preg_match(
                '/\[Console\]::OutputEncoding\s*=\s*(\$\w+|New-Object\s+System\.Text\.UTF8Encoding|\[System\.Text\.UTF8Encoding\])/i',
                $contents,
            ) === 1;
            $buildsUtf8NoBom = preg_match('/New-Object\s+System\.Text\.UTF8Encoding\s+\$false/i', $contents) === 1;

            if (!$assignsUtf8 || !$buildsUtf8NoBom) {
                $offenders[] = basename($path);
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A bin/windows bridge does not pin [Console]::OutputEncoding to a BOM-less UTF8Encoding. "
            . "Without it PowerShell re-encodes the binary's UTF-8 output into the machine's console "
            . "codepage on the way back to PHP, and every non-ASCII character becomes a lone high byte "
            . "that json_encode() rejects — the payload is dropped and the file gets no mediainfo:\n  "
            . implode("\n  ", $offenders),
        );
    }

    /**
 * The read side has to be explicit too.
 *
 * `Get-Content` on Windows PowerShell 5.1 defaults to the ANSI codepage, so a
 * UTF-8 temp file holding mediainfo's output comes back mojibaked before the encoding
 * above ever gets a say. Both bridges read their child's output from a temp file, so
 * both must name UTF8 at the point they read it.
 */
    public function testEveryWindowsBridgeScriptReadsItsCapturedOutputAsUtf8(): void
    {
        $offenders = [];
        foreach (glob(dirname(__DIR__, 3) . '/bin/windows/*.ps1') ?: [] as $path) {
            foreach (explode("\n", (string) file_get_contents($path)) as $number => $line) {
                $trimmed = ltrim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                if (!preg_match('/Get-Content\b/', $line)) {
                    continue;
                }
                if (!preg_match('/-Encoding\s+UTF8\b/i', $line)) {
                    $offenders[] = basename($path) . ':' . ($number + 1) . '  ' . trim($line);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "Get-Content without -Encoding UTF8 in a bin/windows bridge. PowerShell 5.1 reads with the "
            . "ANSI codepage by default, which mojibakes the UTF-8 the captured binary wrote:\n  "
            . implode("\n  ", $offenders),
        );
    }
}
