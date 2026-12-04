<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * No non-ASCII outside comments in the shipped PowerShell scripts.
 *
 * Windows PowerShell 5.1 decodes a `.ps1` using the ANSI codepage unless the file
 * carries a BOM, and these files are BOM-less UTF-8. PowerShell also accepts typographic
 * quotes (`“ ” ‘ ’`) as string delimiters. So a UTF-8 em dash, whose third byte is 0x94,
 * decodes to CP1252's `”` and closes the string it sits in. The rest of the script
 * then fails to parse.
 *
 * That is not theoretical: `deploy/run-app.ps1` was written with an em dash inside a
 * `throw "…"` and the whole supervisor became
 *
 * Unexpected token 'the' in expression or statement.
 *
 * Nothing in the PHP toolchain would have caught it, and the script's job is to be the
 * thing that starts the app. So it fails at the least recoverable moment.
 *
 * Comments are exempt because that is where every one of these files keeps its prose, a
 * stray delimiter there is inert, and rewriting them all to ASCII would lose the
 * formatting the repo uses everywhere else. The rule is only about executable lines.
 */
final class PowerShellScriptsAreAsciiOutsideCommentsTest extends TestCase
{
    /** @return list<string> */
    private function scripts(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        // A fixed list, so a new folder of scripts is checked once it is added here. Whether a
        // script ships does not matter: Windows PowerShell 5.1 reads a UTF-8 dash as a string
        // delimiter in any of them.
        foreach ([
            'deploy',
            'deploy/repository',
            'deploy/windows',
            'deploy/windows/shell',
            'deploy/windows/sqlite',
            'deploy/windows/installer',
            'bin/windows',
        ] as $dir) {
            foreach (glob($root . '/' . $dir . '/*.ps1') ?: [] as $path) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }

    public function testEveryShippedScriptIsAsciiOnItsExecutableLines(): void
    {
        $scripts = $this->scripts();
        // A floor: if the glob ever stops finding these, the test must fail rather than
        // pass by scanning nothing.
        self::assertGreaterThanOrEqual(2, count($scripts), 'No PowerShell scripts found to check.');

        $offenses = [];
        foreach ($scripts as $path) {
            $inBlockComment = false;
            foreach (explode("\n", (string) file_get_contents($path)) as $number => $line) {
                $trimmed = ltrim($line);

                if ($inBlockComment) {
                    if (str_contains($line, '#>')) {
                        $inBlockComment = false;
                    }
                    continue;
                }
                if (str_starts_with($trimmed, '<#')) {
                    $inBlockComment = !str_contains($line, '#>');
                    continue;
                }
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                if (preg_match('/[^\x00-\x7F]/', $line) === 1) {
                    $offenses[] = basename($path) . ':' . ($number + 1) . '  ' . trim($line);
                }
            }
        }

        self::assertSame(
            [],
            $offenses,
            "Non-ASCII on an executable line of a .ps1. PowerShell 5.1 reads these files as ANSI, "
            . "and a UTF-8 dash or quote decodes to a curly quote that PowerShell treats as a string "
            . "delimiter — the script stops parsing. Move the text into a comment or use ASCII:\n  "
            . implode("\n  ", $offenses),
        );
    }

    /**
 * No `2>&1` in a script that sets `$ErrorActionPreference = 'Stop'`.
 *
 * PowerShell 5.1 wraps a native command's *redirected* stderr in ErrorRecords, and
 * under `Stop` those are terminating. So `& taskkill … 2>&1 | Out-Null` does not
 * quietly discard a refusal. It kills the script. That has now cost two separate
 * outages in this deployment: the supervisor died mid-restart and left a server
 * holding the port while the service reported Stopped, and the installer's
 * post-install died on the one call whose failure it was written to ignore.
 *
 * Unredirected native stderr goes to the host and raises nothing, so the fix is
 * simply to drop the redirect. Which is why this scans for it rather than for
 * anything subtler. Scripts that set `Continue` are exempt, because there the redirect is
 * harmless.
 *
 * The one sanctioned exception, and why it is checked so narrowly.
 *
 * The failure message has always offered a second fix. "lower the preference around
 * that one call". But the scan did not recognize it, so `post-install.ps1`'s runtime
 * probe (which does exactly that, correctly) failed this test permanently. A gate that
 * is red on a compliant file is worse than no gate: the red line becomes furniture,
 * and the next genuine offense arrives in a list that everyone has learned to skip.
 *
 * The exemption is deliberately *adjacency*, not "the file lowered it somewhere".
 * `$ErrorActionPreference` is scoped, so tracking it across a whole script would need
 * to follow function and block boundaries, and getting that wrong silently un-gates
 * every redirect after the first `Continue` anywhere in the file. Requiring the
 * lowering to sit within the previous two executable lines matches the pattern this
 * codebase actually uses, cannot be satisfied by an assignment in some other scope,
 * and keeps the check to something a reader can confirm at a glance.
 */
    public function testNoNativeStderrRedirectInScriptsThatStopOnError(): void
    {
        $offenses = [];
        foreach ($this->scripts() as $path) {
            $contents = (string) file_get_contents($path);
            if (!preg_match('/^\s*\$ErrorActionPreference\s*=\s*[\'"]Stop[\'"]/m', $contents)) {
                continue;
            }

            /** @var list<string> $recentExecutable The last two executable lines seen. */
            $recentExecutable = [];

            foreach (explode("\n", $contents) as $number => $line) {
                $trimmed = ltrim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                if (str_contains($line, '2>&1') && !$this->preferenceJustLowered($recentExecutable)) {
                    $offenses[] = basename($path) . ':' . ($number + 1) . '  ' . trim($line);
                }

                $recentExecutable[] = $line;
                if (count($recentExecutable) > 2) {
                    array_shift($recentExecutable);
                }
            }
        }

        self::assertSame(
            [],
            $offenses,
            "`2>&1` in a .ps1 that sets ErrorActionPreference='Stop'. PowerShell wraps redirected "
            . "native stderr in ErrorRecords, which are TERMINATING under 'Stop' — the script dies "
            . "instead of ignoring the output. Drop the redirect (unredirected stderr raises "
            . "nothing), or set \$ErrorActionPreference to 'Continue' on the line immediately "
            . "before the call and restore it immediately after:\n  "
            . implode("\n  ", $offenses),
        );
    }

    /**
 * Whether one of the previous couple of executable lines took the preference off
 * `Stop`. The guarded form this test exempts.
 *
 * Only a literal counts. `$ErrorActionPreference = $previousPreference` is the
 * *restore* half of the pattern and says nothing about what it restores to, so
 * treating it as a lowering would exempt every redirect that follows a guarded block.
 *
 * @param list<string> $recentExecutable
 */
    private function preferenceJustLowered(array $recentExecutable): bool
    {
        foreach ($recentExecutable as $line) {
            if (preg_match('/\$ErrorActionPreference\s*=\s*[\'"](Continue|SilentlyContinue|Ignore)[\'"]/', $line) === 1) {
                return true;
            }
        }

        return false;
    }
}
