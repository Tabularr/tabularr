<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Library\Scanner\FileChangeClassifier;
use PHPUnit\Framework\TestCase;

/**
 * The installer's long-path option, which is three separate declarations that only work
 * together.
 *
 * Windows will not open a path of 260 characters or more unless `LongPathsEnabled` is
 * set, and a library reaches that without trying: a folder named
 * `<Long Title> (2019) {tmdb-nnnnnn}` holding a file named the same again plus release
 * tags is most of the way there. On a fresh install 37 of 942 walked files were lost to
 * it, each leaving one line in a log nobody reads, and the scan reported success. PHP
 * cannot work around it. Its stream layer rejects a `\\?\` prefixed path however short
 *. So the machine setting is the only lever, and Setup is the one moment we are running
 * with the rights to pull it.
 *
 * Nothing here executes Inno Setup; this asserts that the three declarations still refer
 * to each other. Any one of them going missing leaves an installer that compiles, runs,
 * and quietly does nothing about the limit. The same silence the option was added to
 * break.
 *
 * @see \App\Library\Scanner\ScanOutcomeSentence which tells the user this exists
 */
final class LongPathTaskDeploymentTest extends TestCase
{
    private function installerScript(): string
    {
        $path = dirname(__DIR__, 3) . '/deploy/windows/installer/tabularr.iss';
        self::assertFileExists($path, 'tabularr.iss has moved; this gate is checking nothing.');

        return (string) file_get_contents($path);
    }

    /** The task exists, and offers itself only where there is something to offer. */
    public function testTheLongPathTaskIsDeclaredAndHiddenWhereItIsAlreadyOn(): void
    {
        $iss = $this->installerScript();

        self::assertMatchesRegularExpression(
            '/^Name: "longpaths";/m',
            $iss,
            'The [Tasks] entry that offers to lift the 260-character path limit is gone. '
            . 'Without it a fresh install keeps silently dropping every file whose path is too long.',
        );
        self::assertMatchesRegularExpression(
            '/^Name: "longpaths";.*Check: not LongPathsAlreadyEnabled/m',
            $iss,
            'The longpaths task no longer hides itself on a machine that already allows long '
            . 'paths. It would be shown checked and inert, which reads as a setting Setup is '
            . 'about to change when there is nothing to change.',
        );
    }

    /**
 * The registry write is what the checkbox actually does, and it is scoped to it.
 *
 * A `[Registry]` line without `Tasks: longpaths` would set a machine-wide Windows
 * policy on every install regardless of what the user chose. The one outcome this
 * option must never have.
 */
    public function testTheRegistryWriteExistsAndIsScopedToTheTask(): void
    {
        $iss = $this->installerScript();

        $matched = preg_match(
            '/^Root: HKLM; Subkey: "SYSTEM\\\\CurrentControlSet\\\\Control\\\\FileSystem".*$/m',
            $iss,
            $matches,
        );
        self::assertSame(1, $matched, 'The LongPathsEnabled registry write is missing from tabularr.iss.');

        $line = $matches[0];
        self::assertStringContainsString('ValueName: "LongPathsEnabled"', $line);
        self::assertStringContainsString('ValueData: 1', $line);
        self::assertStringContainsString(
            'Tasks: longpaths',
            $line,
            'The LongPathsEnabled write is not scoped to the longpaths task, so it would fire on '
            . 'every install whether the user asked for it or not.',
        );
        self::assertStringNotContainsString(
            'uninsdeletevalue',
            $line,
            'The long-path setting is deliberately NOT reverted on uninstall: by then other '
            . 'software may depend on it, and withdrawing a machine capability to tidy up after '
            . 'ourselves would break them.',
        );
    }

    /** The Pascal function the task's Check: names has to exist, and read the same key. */
    public function testTheCheckFunctionExistsAndReadsTheSameRegistryValue(): void
    {
        $iss = $this->installerScript();

        self::assertStringContainsString(
            'function LongPathsAlreadyEnabled(): Boolean;',
            $iss,
            'The [Tasks] Check: names LongPathsAlreadyEnabled, but no such function is declared — '
            . 'Inno fails at compile time, so this is a build break rather than a silent one.',
        );
        self::assertMatchesRegularExpression(
            "/RegQueryDWordValue\(HKEY_LOCAL_MACHINE, 'SYSTEM\\\\CurrentControlSet\\\\Control\\\\FileSystem', 'LongPathsEnabled'/",
            $iss,
            'LongPathsAlreadyEnabled() no longer reads the same value the [Registry] section '
            . 'writes, so the offer and the action have drifted apart.',
        );
    }

    /**
 * The number in the installer's own description is the number the app enforces.
 *
 * The description names 260 to the user; {@see FileChangeClassifier::WINDOWS_MAX_PATH}
 * is what decides a file was lost to it, and the scan's closing sentence prints that
 * one. Two spellings of the same platform constant would eventually disagree.
 */
    public function testTheDescriptionQuotesTheLimitTheScannerEnforces(): void
    {
        self::assertStringContainsString(
            'longer than ' . FileChangeClassifier::WINDOWS_MAX_PATH . ' characters',
            $this->installerScript(),
        );
    }
}
