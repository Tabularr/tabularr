<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Setup refuses a program folder whose name Windows would change when it starts Tabularr, and
 * only such a folder.
 *
 * Windows reads the text between two percent signs in a program's path, such as %TEMP%, as one
 * of its settings and puts its value in that place, so the service never started from a folder
 * named "Tabularr 100% %TEMP% a^b". Letters outside English and an emoji are allowed, because
 * Tabularr starts from such a folder. The rule is Pascal in `program-folder.iss`, which no PHP
 * can run, so `program-folder-check.iss` compiles it into a checker that runs a table of cases,
 * and this test requires the rows that pin the rule and the two places Setup asks it. It does
 * not run ISCC, for the reason {@see VersionCompareParityTest} gives.
 */
final class ProgramFolderNameTest extends TestCase
{
    private const string ISS = 'deploy/windows/installer/tabularr.iss';
    private const string CHECK = 'deploy/windows/installer/program-folder-check.iss';

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved, so this gate checks nothing.");

        return (string) file_get_contents($path);
    }

    /**
     * The `Check(...)` calls in the checker, as the folder's Pascal expression and whether it is refused.
     *
     * @return list<array{string, bool}>
     */
    private function pascalRows(): array
    {
        preg_match_all('/^\s+Check\((.+), (True|False)\);$/m', $this->read(self::CHECK), $matches, PREG_SET_ORDER);

        return array_map(static fn(array $match): array => [$match[1], $match[2] === 'True'], $matches);
    }

    /** @return iterable<string, array{array{string, bool}}> */
    public static function requiredRows(): iterable
    {
        yield 'the default folder' => [["'C:\\Program Files\\Tabularr'", false]];
        yield 'an accented letter' => [["'C:\\Program Files\\Tabularr M' + #\$00E9 + 'dias'", false]];
        yield 'Cyrillic letters' => [["'C:\\Program Files\\Tabularr ' + #\$0424#\$0438#\$043B#\$044C#\$043C#\$044B", false]];
        yield 'Japanese letters' => [["'C:\\Program Files\\Tabularr ' + #\$6771#\$4EAC", false]];
        yield 'an emoji' => [["'C:\\Program Files\\Tabularr ' + #\$D83D#\$DE00", false]];
        yield 'one percent sign' => [["'C:\\Program Files\\Tabularr 100%'", false]];
        yield 'a setting between two percent signs' => [["'C:\\Program Files\\Tabularr %TEMP%'", true]];
        yield 'a setting after a lone percent sign' => [["'C:\\Program Files\\Tabularr 100% %TEMP% a^b'", true]];
        yield 'two percent signs in a parent folder' => [["'C:\\%TEMP%\\Tabularr'", true]];
    }

    /** @param array{string, bool} $row */
    #[DataProvider('requiredRows')]
    public function testTheCheckerRunsTheRow(array $row): void
    {
        self::assertContains($row, $this->pascalRows(), 'program-folder-check.iss no longer runs this case.');
    }

    /**
     * The `CheckOver(...)` calls in the checker: the folder, the folder the install being upgraded
     * is in, and which sentence Setup says, `fresh`, `upgrade`, or `none`.
     *
     * @return list<array{string, string, string}>
     */
    private function overRows(): array
    {
        preg_match_all("/^\\s+CheckOver\\((.+), (.+), '(fresh|upgrade|none)'\\);$/m", $this->read(self::CHECK), $matches, PREG_SET_ORDER);

        return array_map(static fn(array $match): array => [$match[1], $match[2], $match[3]], $matches);
    }

    /** @return iterable<string, array{array{string, string, string}}> */
    public static function requiredOverRows(): iterable
    {
        yield 'a fresh install in a refused folder' => [["'C:\\Program Files\\Tabularr %TEMP%'", "''", 'fresh']];
        yield 'an upgrade in the refused folder it is in' => [["'C:\\Program Files\\Tabularr 100% %TEMP% a^b'", "'C:\\Program Files\\Tabularr 100% %TEMP% a^b'", 'upgrade']];
        yield 'an upgrade whose folder is written with other capitals and a last backslash' => [["'C:\\Program Files\\Tabularr %TEMP%'", "'c:\\program files\\tabularr %temp%\\'", 'upgrade']];
        yield 'an upgrade moved by /DIR= to another refused folder' => [["'C:\\%TEMP%\\Tabularr'", "'C:\\Program Files\\Tabularr'", 'fresh']];
        yield 'an upgrade in an allowed folder' => [["'C:\\Program Files\\Tabularr'", "'C:\\Program Files\\Tabularr'", 'none']];
    }

    /**
     * An install made before the folder rule can sit in a refused folder, and an upgrade, which
     * skips the folder page, says how to move it rather than to choose a folder no page offers.
     *
     * @param array{string, string, string} $row
     */
    #[DataProvider('requiredOverRows')]
    public function testTheCheckerRunsTheUpgradeRow(array $row): void
    {
        self::assertContains($row, $this->overRows(), 'program-folder-check.iss no longer runs this case of an upgrade.');
    }

    /**
     * The folder page keeps the wizard on itself with the reason, and the step before anything
     * is written stops a silent install given such a folder with /DIR=, before the program
     * folder is created or locked, with the sentence for an upgrade when the folder is the one
     * the install being upgraded is in.
     */
    public function testSetupAsksTheRuleOnTheFolderPageAndBeforeItWritesAnything(): void
    {
        $iss = $this->read(self::ISS);

        self::assertStringContainsString('#include "program-folder.iss"', $iss);
        self::assertMatchesRegularExpression(
            '/if \(CurPageID = wpSelectDir\) and not WizardSilent then\s+begin\s+Refusal := ProgramFolderRefusal\(WizardDirValue\(\)\);/',
            $iss,
        );

        if (preg_match('/function StopAndPrepare\(\): String;.*?\nend;/s', $iss, $matches) !== 1) {
            self::fail('StopAndPrepare() is gone from tabularr.iss.');
        }
        $refusal = strpos($matches[0], "ProgramFolderRefusalOver(ExpandConstant('{app}'), WizardForm.PrevAppDir)");
        $lock = strpos($matches[0], 'LockProgramFolder()');
        self::assertNotFalse($refusal, 'StopAndPrepare() no longer refuses a folder Tabularr cannot start from.');
        self::assertNotFalse($lock);
        self::assertLessThan($lock, $refusal, 'The program folder is locked, which writes to it, before the refusal.');
    }
}
