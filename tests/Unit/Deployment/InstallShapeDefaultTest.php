<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A fresh Windows install defaults to the Desktop shape, and an upgrade keeps the shape it finds.
 *
 * The rule is Pascal in `install-shape.iss`, which no PHP can run. `install-shape-check.iss`
 * compiles it into a checker that runs a table of cases, and this test requires the rows that
 * state the default and the upgrade, so the table cannot stop covering them. It does not run
 * ISCC, for the reason {@see VersionCompareParityTest} gives: a gate that skips itself when a
 * compiler is absent reports clean while checking nothing.
 */
final class InstallShapeDefaultTest extends TestCase
{
    private const string ISS = 'deploy/windows/installer/tabularr.iss';
    private const string RULE = 'deploy/windows/installer/install-shape.iss';
    private const string CHECK = 'deploy/windows/installer/install-shape-check.iss';

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "{$relative} has moved, so this gate checks nothing.");

        return (string) file_get_contents($path);
    }

    /**
     * The `Check(...)` calls in the checker, as shape, mode, task, service, user and expected.
     *
     * @return list<array{string, string, bool, bool, bool, string}>
     */
    private function pascalRows(): array
    {
        preg_match_all(
            "/^\\s+Check\\('([^']*)', '([^']*)', (True|False), (True|False), (True|False), '([^']*)'\\);/m",
            $this->read(self::CHECK),
            $matches,
            PREG_SET_ORDER,
        );

        $rows = [];
        foreach ($matches as $match) {
            $rows[] = [$match[1], $match[2], $match[3] === 'True', $match[4] === 'True', $match[5] === 'True', $match[6]];
        }

        return $rows;
    }

    /** @return iterable<string, array{array{string, string, bool, bool, bool, string}}> */
    public static function requiredRows(): iterable
    {
        yield 'a fresh install takes the Desktop shape' => [['', '', false, false, true, 'desktop']];
        yield 'a fresh install with nobody signed in takes the service' => [['', '', false, false, false, 'service']];
        yield 'an upgrade over a service keeps the service' => [['', '', false, true, true, 'service']];
        yield 'a silent upgrade over a service as SYSTEM keeps the service' => [['', '', false, true, false, 'service']];
        yield 'an upgrade over a Desktop install keeps the Desktop shape' => [['', '', true, false, true, 'desktop']];
        yield 'an explicit service wins on a fresh install' => [['service', '', false, false, true, 'service']];
        yield 'an explicit Desktop shape wins over a registered service' => [['desktop', '', false, true, true, 'desktop']];
        yield 'the older mode word logon still means the Desktop shape' => [['', 'logon', false, true, true, 'desktop']];
    }

    public function testTheCheckerHasATable(): void
    {
        self::assertGreaterThanOrEqual(
            10,
            count($this->pascalRows()),
            'install-shape-check.iss yielded almost no Check() rows. Either it lost its table or '
            . "the `Check('shape', 'mode', task, service, user, 'expected');` shape changed.",
        );
    }

    /** @param array{string, string, bool, bool, bool, string} $row */
    #[DataProvider('requiredRows')]
    public function testTheCheckerRunsTheRow(array $row): void
    {
        self::assertContains(
            $row,
            $this->pascalRows(),
            'install-shape-check.iss no longer runs this case, so nothing proves the installer '
            . 'still makes that choice.',
        );
    }

    /**
     * The installer asks the machine and hands the answers to the one rule.
     *
     * A second copy of the order inside tabularr.iss would be a rule the checker never runs.
     */
    public function testTheInstallerDecidesThroughTheRule(): void
    {
        $iss = $this->read(self::ISS);

        self::assertStringContainsString('#include "install-shape.iss"', $iss);
        self::assertMatchesRegularExpression(
            '/InitialShapeAnswer := ChooseInstallShape\(\s*'
            . "ExpandConstant\\('\\{param:Shape\\|\\}'\\),\\s*"
            . "ExpandConstant\\('\\{param:Mode\\|\\}'\\),\\s*"
            . 'LogonTaskIsRegistered\(\),\s*'
            . 'ServiceIsRegistered\(\),/',
            $iss,
        );

        if (preg_match('/function InitialShape\(\): String;.*?\nend;/s', $iss, $matches) !== 1) {
            self::fail('InitialShape() is gone from tabularr.iss.');
        }
        self::assertStringNotContainsString(
            "Result := 'service'",
            $matches[0],
            'InitialShape() decides on its own again instead of asking ChooseInstallShape.',
        );
    }

    /**
     * The answer is a memo, taken before PrepareToInstall unregisters the logon task.
     *
     * Asked again afterwards, a Desktop install being upgraded looks like no install at all.
     */
    public function testTheShapeIsAnsweredOnceBeforeTheSupervisorsAreRemoved(): void
    {
        $iss = $this->read(self::ISS);

        self::assertStringContainsString("if InitialShapeAnswer = '' then", $iss);
        self::assertStringNotContainsString(
            "InitialShapeAnswer := ''",
            $iss,
            'Something clears the memo, so a later ask reads the machine again.',
        );

        if (preg_match('/function StopAndPrepare.*?\n(?<body>.*?)\nend;/s', $iss, $matches) !== 1) {
            self::fail('PrepareToInstall is gone from tabularr.iss.');
        }
        $body = $matches['body'];
        $firstAsk = strpos($body, 'InitialShape();');
        $taskRemoval = strpos($body, 'install-logon-task.ps1');
        self::assertNotFalse($firstAsk);
        self::assertNotFalse($taskRemoval);
        self::assertLessThan($taskRemoval, $firstAsk, 'The shape must be asked before the logon task is removed.');
    }

    /** The recommended shape is the first radio, so the preselected one is at the top. */
    public function testTheDesktopShapeIsTheFirstChoice(): void
    {
        $iss = $this->read(self::ISS);

        self::assertMatchesRegularExpression('/ShapeDesktopIndex = 0;/', $iss);
        self::assertMatchesRegularExpression('/ShapeServiceIndex = 1;/', $iss);
        self::assertLessThan(
            strpos($iss, 'AddShapeChoice(ShapeServiceIndex'),
            strpos($iss, 'AddShapeChoice(ShapeDesktopIndex'),
            'The Desktop choice is added below the service, so the page reads upside down.',
        );
    }

    /**
     * The fresh-install default is stated once, in the rule.
     *
     * The lab harness used to rely on a silent install meaning the service, and now passes
     * the shape it is verifying, so the default can move without changing what it tests.
     */
    public function testTheLabHarnessNamesTheShapeItVerifies(): void
    {
        $harness = $this->read('deploy/windows/installer/verify-install.ps1');

        self::assertStringContainsString('\'/NORESTART\', "/SHAPE=$Shape")', $harness);
        self::assertDoesNotMatchRegularExpression(
            '/if \(\$Shape -eq \'desktop\'\) \{\s*\$setupArgs \+= "\/SHAPE=\$Shape"/',
            $harness,
            'verify-install.ps1 passes /SHAPE= only for the Desktop shape, so a service pass now installs the Desktop shape.',
        );
        self::assertStringContainsString('function ChooseInstallShape(', $this->read(self::RULE));
    }
}
