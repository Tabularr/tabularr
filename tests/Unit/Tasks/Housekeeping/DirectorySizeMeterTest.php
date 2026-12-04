<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Utils\DirectoryTools;
use App\Tasks\Housekeeping\DirectorySizeMeter;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The data-directory measurement behind Settings to Status and the trash-size
 * health check. Like {@see EventsPrunerTest}'s subject it had no test at all, so
 * it produced no mutants and read as fully held.
 *
 * Three things are worth pinning, and none of them is the byte count:
 *
 * - the SET of directories reported, keyed by the slugs the views reference. A
 * key that quietly stops being written is a panel row that quietly disappears;
 * - that a directory which is not there is SKIPPED rather than reported as
 * zero bytes. "0 bytes" and "not present" are different answers, and the
 * trash directory legitimately does not exist until something is trashed;
 * - that an incomplete walk (the entry budget stopped it) is announced, because
 * the number is then a lower bound and the panel says so.
 */
final class DirectorySizeMeterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = $this->createTemporaryDirectory('dirsizemeter');
        AppDataRoot::setAppRootForTests($this->root);
    }

    protected function tearDown(): void
    {
        AppDataRoot::resetForTests();

        parent::tearDown();
    }

    public function testEveryConfiguredDirectoryThatExistsIsMeasuredUnderItsOwnKey(): void
    {
        $dirs = $this->makeDirectories(['databases', 'logs', 'backups', 'temp', 'transcode', 'trash']);

        $result = $this->meter($dirs)->run();

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
        $report = $this->writtenReport();
        self::assertSame(
            ['databases', 'logs', 'backups', 'runtime', 'temp', 'transcode', 'cache', 'trash'],
            array_column($report['directories'], 'key'),
            'every panel row is written, in a stable order',
        );
        self::assertSame(8, $result->getValue());
    }

    /**
 * A path that is blank or absent is left out entirely. Reporting it as zero
 * bytes would claim the directory exists and is empty.
 */
    public function testAbsentDataDirectoriesAreSkippedAndMissingTrashIsRecordedIncomplete(): void
    {
        $dirs = $this->makeDirectories(['logs']);
        $dirs['databases'] = '';                              // unconfigured
        $dirs['trash'] = $this->root . '/nowhere-at-all';     // configured, not there

        $result = $this->meter($dirs)->run();

        self::assertTrue($result->isSuccess());
        $keys = array_column($this->writtenReport()['directories'], 'key');
        self::assertContains('logs', $keys);
        self::assertNotContains('databases', $keys);
        self::assertContains('trash', $keys);
        self::assertFalse($this->rowFor('trash')['complete']);
    }

    /** The trash path is trimmed before it is judged: " " is not a directory. */
    public function testAWhitespaceOnlyTrashPathIsNotADirectory(): void
    {
        $dirs = $this->makeDirectories(['logs']);
        $dirs['trash'] = '   ';

        self::assertTrue($this->meter($dirs)->run()->isSuccess());
        self::assertContains('trash', array_column($this->writtenReport()['directories'], 'key'));
    }

    /**
 * An incomplete walk is announced. The stored number is then a lower bound,
 * and a panel that showed it as a total would understate the disk use of the
 * one directory big enough to hit the budget.
 */
    public function testAnIncompleteWalkIsWarnedAboutAndRecordedAsIncomplete(): void
    {
        $dirs = $this->makeDirectories(['logs']);
        $logger = new SpyLogger();

        // A budget of one entry: the logs directory holds two (a file and, once
        // seeded below, a second), so its walk is cut short while the other
        // directories - which hold one entry each - finish. Both files are the same
        // size, because which one the walk meets first is the disk's listing order.
        file_put_contents($dirs['logs'] . '/b.bin', str_repeat('y', 16));
        $tools = new DirectoryTools($logger, 1);

        self::assertTrue($this->meter($dirs, $tools, $logger)->run()->isSuccess());

        $warnings = [];
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'DirectorySizeMeter' && is_string($entry['message'])) {
                $warnings[] = $entry['message'];
            }
        }
        self::assertCount(1, $warnings, 'only the directory whose walk was cut short is announced');
        self::assertStringContainsString('too many files to measure in full', $warnings[0]);
        self::assertStringContainsString($dirs['logs'], $warnings[0]);

        $row = $this->rowFor('logs');
        self::assertFalse($row['complete'], 'the row records that the walk did not finish');
        self::assertSame(16, $row['bytes'], 'the bytes counted before the budget ran out are still reported');
    }

    /** A trash directory that is not there is named as missing, not as one too large to measure. */
    public function testAMissingTrashDirectoryIsWarnedAboutAsMissing(): void
    {
        $dirs = $this->makeDirectories(['logs']);
        $dirs['trash'] = $this->root . '/unplugged/trash';
        $logger = new SpyLogger();

        self::assertTrue($this->meter($dirs, new DirectoryTools($logger), $logger)->run()->isSuccess());

        $warnings = [];
        foreach ($logger->entries as $entry) {
            if ($entry['category'] === 'DirectorySizeMeter' && is_string($entry['message'])) {
                $warnings[] = $entry['message'];
            }
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString($dirs['trash'] . ' could not be measured, because the folder is not there.', $warnings[0]);
        self::assertFalse($this->rowFor('trash')['complete']);
    }

    /** A report that cannot be written is a failure, not a silent success. */
    public function testAReportThatCannotBeWrittenIsAFailure(): void
    {
        $dirs = $this->makeDirectories(['logs']);

        // The runtime directory cannot be created because a FILE sits where it
        // has to go, which is the shape a read-only or half-provisioned data
        // root produces.
        $this->deleteTree($this->root . '/data');
        mkdir($this->root . '/data', 0777, true);
        file_put_contents($this->root . '/data/runtime', 'not a directory');

        $result = $this->meter($dirs)->run();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(DirectorySizeReport::FILE_NAME, (string) $result->getMessage());
    }

    public function testDefaultTrashAddsEveryRootAndPropagatesIncompleteMeasurements(): void
    {
        $this->makeDirectories([]);
        $locations = $this->createStub(\App\Library\Cleanup\TrashLocations::class);
        $locations->method('configuredRoot')->willReturn('');
        mkdir($this->root . '/one/.trash', 0777, true);
        mkdir($this->root . '/two/.trash', 0777, true);
        $locations->method('measuredRoots')->willReturn([$this->root . '/one/.trash', $this->root . '/two/.trash']);
        file_put_contents($this->root . '/one/.trash/a.bin', str_repeat('a', 12));
        // The same size, because which one the budget of one entry counts is the disk's listing order.
        file_put_contents($this->root . '/two/.trash/a.bin', str_repeat('b', 7));
        file_put_contents($this->root . '/two/.trash/b.bin', str_repeat('c', 7));
        $config = self::createStub(Config::class);
        $logger = new SpyLogger();
        $meter = new DirectorySizeMeter($config, new DirectoryTools($logger, 1), new DirectorySizeReport(), $logger, $locations);
        self::assertTrue($meter->run()->isSuccess());
        $trash = $this->rowFor('trash');
        self::assertSame('', $trash['path']);
        self::assertSame(19, $trash['bytes']);
        self::assertSame(2, $trash['files']);
        self::assertFalse($trash['complete']);
    }

    // Helpers

    /**
 * @param list<string> $keys
 * @return array<string, string>
 */
    private function makeDirectories(array $keys): array
    {
        $dirs = [];
        foreach ($keys as $key) {
            $path = $this->root . '/' . $key;
            mkdir($path, 0777, true);
            file_put_contents($path . '/a.bin', str_repeat('x', 16));
            $dirs[$key] = $path;
        }
        // The two AppDataRoot-derived targets are not configurable - they come
        // from the data root, and exist on any install that has run once.
        mkdir($this->root . '/data/cache', 0777, true);
        mkdir($this->root . '/data/runtime', 0777, true);

        return $dirs;
    }

    /**
 * @param array<string, string> $dirs
 */
    private function meter(array $dirs, ?DirectoryTools $tools = null, ?SpyLogger $logger = null): DirectorySizeMeter
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dirs['databases'] ?? '');
        $config->method('getLogDir')->willReturn($dirs['logs'] ?? '');
        $config->method('getDbBackupDir')->willReturn($dirs['backups'] ?? '');
        $config->method('getTempDir')->willReturn($dirs['temp'] ?? '');
        $config->method('getTranscodeDir')->willReturn($dirs['transcode'] ?? '');
        $config->method('getTrashDir')->willReturn($dirs['trash'] ?? '');

        $logger ??= new SpyLogger();

        return new DirectorySizeMeter(
            $config,
            $tools ?? new DirectoryTools($logger),
            new DirectorySizeReport(),
            $logger,
            \Tests\Support\TrashLocationsFactory::forConfig($config),
        );
    }

    /** @return array{measured_at: int, directories: list<array<string, mixed>>} */
    private function writtenReport(): array
    {
        $path = DirectorySizeReport::path();
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['directories'] ?? null);

        /** @var array{measured_at: int, directories: list<array<string, mixed>>} $decoded */
        return $decoded;
    }

    /** @return array<string, mixed> */
    private function rowFor(string $key): array
    {
        foreach ($this->writtenReport()['directories'] as $row) {
            if (($row['key'] ?? null) === $key) {
                return $row;
            }
        }
        self::fail('no report row for ' . $key);
    }

    private function deleteTree(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->deleteTree($path . '/' . $entry);
        }
        rmdir($path);
    }
}
