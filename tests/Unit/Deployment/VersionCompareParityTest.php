<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\Core\AppVersion;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Core\AppVersionTest;

/**
 * The version comparison exists twice, so the fixture table must exist once.
 *
 * The setup.exe wizard has to decide *upgrade / reinstall / downgrade* before there is any
 * PHP on the machine to ask. Its comparison mirrors {@see AppVersion::compare()}
 * in Inno Pascal (`deploy/windows/installer/version-compare.iss`). Two implementations drift
 *. That is the whole reason this repo gates cross-language copies rather than trusting
 * them, and a drift here is unusually expensive: the wizard would announce the wrong
 * direction, or the in-app check would offer an "update" that is really a downgrade.
 *
 * The three-part gate.
 *
 * 1. {@see AppVersionTest::versionOrderingProvider()} is the authority: one row per case.
 * 2. `version-compare-check.iss` compiles a throwaway exe that runs those same rows
 * through the real Pascal (including it from the same single copy the installer uses)
 * and writes `PASS (n rows)`. That is what proves the Pascal answers are right.
 * 3. This test asserts the two tables list the same rows, so step 2 cannot quietly
 * stop covering a case that step 1 gained.
 *
 * This test deliberately does not run ISCC: a compiler is not guaranteed on a machine
 * running the suite, and a gate that skips itself when a tool is absent is a gate that
 * reports clean while checking nothing. Compiling and running the checker is a manual
 * step, documented in that file's header and in docs/PACKAGING.md "The Windows installer";
 * what has to be automatic is noticing that the two lists disagree, and that is here.
 */
final class VersionCompareParityTest extends TestCase
{
    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $path = $this->repositoryRoot() . '/' . $relative;
        self::assertFileExists($path, "The deployment script {$relative} has moved; this gate is now checking nothing.");

        return (string) file_get_contents($path);
    }

    /**
 * The `Check('a', 'b', n);` rows from the Pascal harness, normalized to the same shape
 * the PHP provider yields.
 *
 * @return list<array{string, string, int}>
 */
    private function pascalRows(): array
    {
        $source = $this->read('deploy/windows/installer/version-compare-check.iss');

        // Only the calls, not the procedure that declares Check(). Hence the leading
        // whitespace and the requirement for two quoted arguments.
        preg_match_all("/^\\s+Check\\('([^']*)', '([^']*)', (-?\\d+)\\);/m", $source, $matches, PREG_SET_ORDER);

        $rows = [];
        foreach ($matches as $match) {
            $rows[] = [$match[1], $match[2], (int) $match[3]];
        }

        return $rows;
    }

    /**
 * @return list<array{string, string, int}>
 */
    private function phpRows(): array
    {
        $rows = [];
        foreach (AppVersionTest::versionOrderingProvider() as $row) {
            $rows[] = [$row[0], $row[1], $row[2]];
        }

        return $rows;
    }

    public function testTheHarnessActuallyFoundRows(): void
    {
        // Without this, a regex that stopped matching would make every assertion below
        // pass over an empty list. A gate that scans nothing reports clean.
        self::assertGreaterThanOrEqual(
            10,
            count($this->pascalRows()),
            'version-compare-check.iss yielded almost no Check() rows. Either the file lost its '
            . 'table or the `Check(\'a\', \'b\', n);` shape this test parses has changed.',
        );
    }

    public function testEveryPhpFixtureRowIsExercisedInPascal(): void
    {
        $pascal = $this->pascalRows();

        foreach ($this->phpRows() as $row) {
            self::assertContains(
                $row,
                $pascal,
                sprintf(
                    "AppVersionTest expects compare('%s', '%s') === %d, but version-compare-check.iss "
                    . "never runs that row. Add `Check('%s', '%s', %d);` to it — the Pascal "
                    . 'comparator in the installer is otherwise untested for this case.',
                    $row[0],
                    $row[1],
                    $row[2],
                    $row[0],
                    $row[1],
                    $row[2],
                ),
            );
        }
    }

    public function testPascalClaimsNothingPhpDoesNot(): void
    {
        $php = $this->phpRows();

        foreach ($this->pascalRows() as $row) {
            self::assertContains(
                $row,
                $php,
                sprintf(
                    "version-compare-check.iss runs compare('%s', '%s') expecting %d, but "
                    . 'AppVersionTest has no such row. The PHP provider is the authority — add it '
                    . 'there first, so both implementations are held to the same expectation.',
                    $row[0],
                    $row[1],
                    $row[2],
                ),
            );
        }
    }

    /**
 * The installer must not carry its own copy of the comparator.
 *
 * The whole arrangement rests on there being exactly one Pascal implementation, shared
 * by `#include`. A pasted-in second copy would compile perfectly and pass every test
 * here while the checker went on proving the *other* copy correct.
 */
    public function testTheInstallerIncludesTheSharedComparatorRatherThanCopyingIt(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString(
            '#include "version-compare.iss"',
            $iss,
            'tabularr.iss no longer includes version-compare.iss. The wizard needs the '
            . 'comparator, and a local copy of it would not be the one version-compare-check.iss '
            . 'verifies.',
        );

        self::assertStringNotContainsString(
            'function CompareVersions',
            $iss,
            'tabularr.iss declares its own CompareVersions. There must be exactly one '
            . 'Pascal implementation (version-compare.iss) or the checker proves the wrong copy.',
        );
    }

    /**
 * The wizard actually uses the verdict.
 *
 * A comparator nothing calls is the same as no comparator, and the file it lives in is
 * two directories away from the page that needs it.
 */
    public function testTheWizardJudgesTheExistingInstallWithIt(): void
    {
        $iss = $this->read('deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString(
            "CompareVersions('{#AppVersion}', ExistingVersion)",
            $iss,
            'The maintenance page no longer compares the version being installed against the one '
            . 'already there, so it cannot say whether this is an upgrade or a downgrade.',
        );
    }
}
