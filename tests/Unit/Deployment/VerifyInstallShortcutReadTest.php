<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The Windows install harness reads a shortcut's target the way Tabularr writes it, so it can check an install in any program folder.
 *
 * `WScript.Shell` turns every letter that the PC's ANSI code page cannot write into a question
 * mark, so in a program folder named `Tabularr Médias Фильмы 東京 😀` on an English Windows the
 * target it read never equaled the tray program's path, and the harness reported a failure that
 * was not one. `startup-shortcut.ps1`, which the install ships, reads a target through the
 * shell's `IShellLinkW` with every letter, and the harness reads through that same copy. The
 * harness also takes the program folder as `-Dir`, so an install in such a folder can be checked
 * at all, and it then looks for the uninstaller there rather than in Program Files.
 */
final class VerifyInstallShortcutReadTest extends TestCase
{
    private const string HARNESS = 'deploy/windows/installer/verify-install.ps1';

    private function harness(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::HARNESS;
        self::assertFileExists($path, self::HARNESS . ' has moved, so this test checks nothing.');

        return (string) file_get_contents($path);
    }

    public function testNoShortcutTargetIsReadThroughWScriptShell(): void
    {
        $harness = $this->harness();

        self::assertDoesNotMatchRegularExpression('/\.TargetPath\b/', $harness, 'A target read through WScript.Shell loses every letter the code page cannot write.');
        self::assertGreaterThanOrEqual(3, substr_count($harness, '[TabularrShortcuts.Link]::Target('), 'The tray, the Start menu, and the sign-in shortcuts are each read through IShellLinkW.');
    }

    public function testTheHarnessReadsThroughTheCopyTheInstallShips(): void
    {
        self::assertMatchesRegularExpression(
            "/\\. \\(Join-Path \\\$installDir 'deploy\\\\windows\\\\startup-shortcut\\.ps1'\\)\\s+Initialize-TabularrShortcutType/",
            $this->harness(),
        );
    }

    public function testTheProgramFolderIsAParameterThatTheInstallAndTheUninstallBothUse(): void
    {
        $harness = $this->harness();

        self::assertMatchesRegularExpression('/\[string\] \$Dir = \(Join-Path \$env:ProgramFiles \'Tabularr\'\)/', $harness);
        self::assertStringContainsString('"/DIR=`"$Dir`""', $harness, 'The folder is quoted, because Start-Process quotes no argument.');
        self::assertStringContainsString('$installDir = $Dir', $harness);
        self::assertStringNotContainsString('"$env:ProgramFiles\Tabularr\unins*.exe"', $harness, 'The uninstaller is in the folder Tabularr was installed in.');
    }
}
