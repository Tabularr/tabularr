<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A health check is only a check if the aggregator is holding it.
 *
 * `SystemHealthService` is handed its list by the composition root, spelled out rather than
 * discovered, and `CoreDefinitions` says why: a scanned list would leave what the topbar
 * badge reports as a question answered by grepping. The cost of spelling it out is that a
 * new check can exist, pass its own test, and never run, which reads as a gate and is not
 * one. This is the check on that.
 *
 * It also asks for the `*Test` beside each, for the reason `PhpstanRuleInventoryTest` gives
 * about a rule: a check nobody has watched fire is evidence of nothing.
 *
 * And it asks that test to watch the check answer a read that failed with its Not checked row,
 * through `AssertsNotChecked`, because a check that answers a failed read with no row lets
 * Settings, Status say that no problems were detected while it did not look. A check that reads
 * nothing that can fail is named in {@see self::READS_NOTHING_THAT_CAN_FAIL} with the reason.
 */
final class HealthCheckInventoryTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../../src';
    private const string TESTS_DIR = __DIR__ . '/../../..';
    private const string DEFINITIONS = __DIR__ . '/../../../../src/Kernel/Definitions/CoreDefinitions.php';

    /**
     * The checks whose tests need not watch a failed read, because the check has no read that
     * can fail and leave it silent. A check added here states why, and a check that does read a
     * database, a record, or a list from another class watches its failure in its test instead.
     */
    private const array READS_NOTHING_THAT_CAN_FAIL = [
        'AppFolderInLibraryHealthCheck'        => 'It compares the app folders with the library paths config.json holds in memory.',
        'AuthenticationDisabledHealthCheck'    => 'It reads config.json, and a dismissal record that does not read shows the reminder.',
        'BootErrorHealthCheck'                 => 'It reads the boot error file, whose absence is the answer.',
        'ConnectionKeyHealthCheck'             => 'It reads the connections config.json holds in memory.',
        'ContainerDataHealthCheck'             => 'It reads the facts of the data folder the process found at its start.',
        'DatabaseDamageHealthCheck'            => 'It reads the damage marker file, whose absence is the answer.',
        'DatabaseFilesystemHealthCheck'        => 'It asks the database folder preflight, which reports a folder it cannot use as the fault.',
        'ExternalToolHealthCheck'              => 'It asks where each tool is, and a tool it cannot find is the fault it reports.',
        'IconCatalogHealthCheck'               => 'It reads the age of a marker file, whose absence is the answer.',
        'InotifyToolsHealthCheck'              => 'It asks whether a program is installed, and one it cannot find is the fault it reports.',
        'LoopbackRelayHealthCheck'             => 'It reads what this process saw in its own requests, in memory.',
        'MemoryCeilingHealthCheck'             => 'It reads the memory figures of the host, and a host that gives none sets no ceiling.',
        'OutdatedToolHealthCheck'              => 'It reads the version marker of each tool copy Tabularr installed, and a copy with none is not one it installed.',
        'PlainHttpVisitorsHealthCheck'         => 'It reads what this process saw in its own requests, in memory.',
        'RelayedVisitorsHealthCheck'           => 'It reads what this process saw in its own requests and config.json, in memory.',
        'RemoteAccessNeedsPasswordHealthCheck' => 'It reads config.json, in memory.',
        'UnreachableRootHealthCheck'           => 'It reads the marker files of the library folders, whose absence is the answer.',
        'UntrustedProxyHealthCheck'            => 'It reads what this process saw in its own requests and config.json, in memory.',
        'UpdateAvailableHealthCheck'           => 'It reads the last update check, and a check that failed is its own state, which Settings, Status shows.',
        'UpdateFeedHealthCheck'                => 'A record of the feed that does not read is a warning row of its own.',
        'WaitingRestoreHealthCheck'            => 'It looks for the files a waiting restore leaves beside the database, whose absence is the answer.',
    ];

    /** @return array<string, array{string}> */
    public static function checkProvider(): array
    {
        $checks = [];
        foreach (self::phpFiles(self::APP_DIR) as $path) {
            $contents = (string) file_get_contents($path);
            if (!str_contains($contents, 'implements HealthCheck')) {
                continue;
            }

            $name = basename($path, '.php');
            $checks[$name] = [$name];
        }

        self::assertNotSame([], $checks, 'no health checks found — has src/ moved?');

        return $checks;
    }

    #[DataProvider('checkProvider')]
    public function testEveryCheckIsInTheAggregatorsList(string $check): void
    {
        self::assertStringContainsString(
            $check . '::class',
            (string) file_get_contents(self::DEFINITIONS),
            sprintf(
                '%s implements HealthCheck but is not in the SystemHealthService list in '
                . 'CoreDefinitions, so it never runs. A check the aggregator does not hold '
                . 'reads as a gate and is not one.',
                $check,
            ),
        );
    }

    #[DataProvider('checkProvider')]
    public function testEveryCheckHasItsOwnTest(string $check): void
    {
        $found = false;
        foreach (self::phpFiles(self::TESTS_DIR) as $path) {
            if (basename($path) === $check . 'Test.php') {
                $found = true;
                break;
            }
        }

        self::assertTrue(
            $found,
            sprintf(
                '%sTest.php is missing. Every health check ships with a test that watches it '
                . 'fire and stay quiet, because the badge is the only place its verdict shows.',
                $check,
            ),
        );
    }

    #[DataProvider('checkProvider')]
    public function testEveryCheckSaysWhenItCouldNotLook(string $check): void
    {
        $test = '';
        foreach (self::phpFiles(self::TESTS_DIR) as $path) {
            if (basename($path) === $check . 'Test.php') {
                $test = (string) file_get_contents($path);
                break;
            }
        }
        $watched = str_contains($test, 'assertNotChecked(');
        $reason = self::READS_NOTHING_THAT_CAN_FAIL[$check] ?? null;

        if ($reason !== null) {
            self::assertFalse($watched, $check . ' is listed as reading nothing that can fail, and its test watches a failed read, so take it off the list.');

            return;
        }
        self::assertTrue(
            $watched,
            sprintf(
                '%sTest.php never watches %s answer a read that failed. Give the test a read that fails and '
                . 'assert its Not checked row with AssertsNotChecked, because a check that answers a failed read '
                . 'with no row lets Settings, Status say that no problems were detected while it did not look. '
                . 'A check with no read that can fail goes in READS_NOTHING_THAT_CAN_FAIL with the reason.',
                $check,
                $check,
            ),
        );
    }

    public function testEveryCheckThatReadsNothingThatCanFailIsACheck(): void
    {
        $checks = array_keys(self::checkProvider());
        foreach (array_keys(self::READS_NOTHING_THAT_CAN_FAIL) as $listed) {
            self::assertContains($listed, $checks, $listed . ' is listed as reading nothing that can fail, and no health check has that name.');
        }
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }
}
