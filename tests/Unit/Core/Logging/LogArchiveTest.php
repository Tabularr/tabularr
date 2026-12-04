<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see LogArchive::isArchive()} is the ownership test that lets the maintenance task
 * delete files from a directory it does not exclusively own, so most of this suite is
 * about what it must REFUSE to claim.
 */
final class LogArchiveTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('logarchive');
    }

    /** @return list<array{0: string}> */
    public static function ourArchiveNames(): array
    {
        return [
            ['app.log.20260724-041500'],
            ['app.log.20260724-041500.gz'],
            ['app.log.20260724-041500-3.gz'],
            ['task-worker.log.20260101-000000.gz'],
        ];
    }

    #[DataProvider('ourArchiveNames')]
    public function testRecognizesEveryNameRotationCanProduce(string $name): void
    {
        self::assertTrue(LogArchive::isArchive($name));
        self::assertTrue(LogArchive::isArchive('/var/log/app/' . $name), 'the test is on the basename, not the directory');
    }

    /** @return list<array{0: string}> */
    public static function foreignNames(): array
    {
        return [
            // Live logs. Open handles; the size cap retires these, never age.
            ['app.log'],
            ['scheduler.log'],
            ['database_errors.log'],
            // Files a human dropped in the log directory. Deleting one of these is the
            // exact failure this predicate exists to prevent.
            ['probe.log'],
            ['_repro.log'],
            ['Standard input code.log'],
            ['app.log.bak'],
            // A numbered rotation slot, which an external rotator writes and this app does not.
            ['app.log.1'],
            ['app.log.1.gz'],
            ['notes.txt'],
            // A neighboring archive that is not a LOG archive: same timestamp shape,
            // no `.log` segment, so it is somebody else's file.
            ['backup.20260724-041500.gz'],
            ['tabularr.db.20260724-041500.gz'],
            // Near-misses on the stamp itself.
            ['app.log.2026-07-24.gz'],
            ['app.log.20260724.gz'],
            ['app.log.20260724-041500.zip'],
        ];
    }

    #[DataProvider('foreignNames')]
    public function testRefusesAnythingRotationCannotProduce(string $name): void
    {
        self::assertFalse(LogArchive::isArchive($name));
    }

    public function testIsCompressedSeparatesPendingArchivesFromFinishedOnes(): void
    {
        self::assertTrue(LogArchive::isCompressed('app.log.20260724-041500.gz'));
        self::assertFalse(LogArchive::isCompressed('app.log.20260724-041500'));
        // Not an archive at all, so not a compressed archive either.
        self::assertFalse(LogArchive::isCompressed('something.gz'));
    }

    public function testRotationTargetIsDerivedFromTheGivenTimestamp(): void
    {
        $target = LogArchive::rotationTarget($this->tempDir . '/app.log', mktime(4, 15, 0, 7, 24, 2026) ?: 0);

        self::assertNotNull($target);
        self::assertMatchesRegularExpression('#/app\.log\.\d{8}-\d{6}$#', $target);
        self::assertTrue(LogArchive::isArchive($target));
    }

    public function testRotationTargetSkipsNamesAlreadyTaken(): void
    {
        $log = $this->tempDir . '/app.log';
        $now = time();

        $first = LogArchive::rotationTarget($log, $now);
        self::assertNotNull($first);
        touch($first);

        $second = LogArchive::rotationTarget($log, $now);
        self::assertNotNull($second);
        self::assertNotSame($first, $second, 'a second rotation in the same second must not overwrite the first');

        // A COMPRESSED archive occupies the slot too. Otherwise the plain rename would
        // succeed and its later compression would collide with the existing .gz.
        touch($second . '.gz');
        $third = LogArchive::rotationTarget($log, $now);
        self::assertNotNull($third);
        self::assertNotSame($second, $third);
    }

    public function testRotatedAtReadsTheStampInTheName(): void
    {
        $at = self::utc('2026-07-24 04:15:00');

        self::assertSame($at, LogArchive::rotatedAt('/logs/app.log.20260724-041500'));
        self::assertSame($at, LogArchive::rotatedAt('/logs/app.log.20260724-041500-3.gz'));
        self::assertNull(LogArchive::rotatedAt('/logs/app.log'));
        self::assertNull(LogArchive::rotatedAt('/logs/backup.20260724-041500.gz'));
    }

    /** An archive settles once no process that missed the rotation can still write into it. */
    public function testAnArchiveSettlesAtTheSettleTime(): void
    {
        $rotatedAt = self::utc('2026-07-24 04:15:00');
        $path = '/logs/app.log.20260724-041500';

        self::assertFalse(LogArchive::isSettled($path, $rotatedAt + SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS - 1));
        self::assertTrue(LogArchive::isSettled($path, $rotatedAt + SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS));
        self::assertFalse(LogArchive::isSettled('/logs/app.log', $rotatedAt + 86400), 'a live log never settles');
        self::assertGreaterThan(SettingsRegistry::LOG_SINK_RECHECK_SECONDS, SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS);
    }

    public function testCompressSettledTakesOnlyThisLogsSettledPlainArchives(): void
    {
        $now = self::utc('2026-07-24 12:00:00');
        $log = $this->tempDir . '/app.log';
        $settled = $log . '.' . gmdate('Ymd-His', $now - SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS);
        $young = $log . '.' . gmdate('Ymd-His', $now - SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS + 1);
        $otherLog = $this->tempDir . '/library-scan.log.' . gmdate('Ymd-His', $now - 86400);
        $foreign = $this->tempDir . '/app.log.old';
        foreach ([$log, $settled, $young, $otherLog, $foreign] as $path) {
            file_put_contents($path, 'lines');
        }

        self::assertSame(1, LogArchive::compressSettled($log, $now));

        self::assertFileExists($settled . '.gz');
        self::assertFileDoesNotExist($settled);
        self::assertFileExists($young);
        self::assertFileExists($otherLog, 'another log is compressed by its own rotation or the sweep');
        self::assertFileExists($foreign);
        self::assertFileExists($log);
    }

    private static function utc(string $at): int
    {
        return (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->getTimestamp();
    }

    public function testCompressRoundTripsContentAndRemovesTheSource(): void
    {
        $path = $this->tempDir . '/app.log.20260724-041500';
        $content = str_repeat("a log line that repeats\n", 5000);
        file_put_contents($path, $content);

        self::assertTrue(LogArchive::compress($path));

        self::assertFileDoesNotExist($path);
        self::assertFileExists($path . '.gz');
        self::assertSame($content, (string) file_get_contents('compress.zlib://' . $path . '.gz'));
        self::assertLessThan(strlen($content), (int) filesize($path . '.gz'));
    }

    public function testCompressCarriesTheOriginalModificationTime(): void
    {
        $path = $this->tempDir . '/app.log.20260724-041500';
        file_put_contents($path, 'old news');
        $old = time() - 86400 * 40;
        touch($path, $old);

        self::assertTrue(LogArchive::compress($path));

        self::assertSame($old, filemtime($path . '.gz'), 'retention is decided on mtime — it must survive compression');
    }

    public function testCompressRefusesWhenTheTargetAlreadyExistsAndLeavesBothFilesIntact(): void
    {
        $path = $this->tempDir . '/app.log.20260724-041500';
        file_put_contents($path, 'fresh');
        file_put_contents($path . '.gz', 'pre-existing archive');

        self::assertFalse(LogArchive::compress($path));

        self::assertFileExists($path, 'the source must survive a refused compression');
        self::assertSame('pre-existing archive', (string) file_get_contents($path . '.gz'));
    }

    public function testCompressReportsFailureForAMissingSource(): void
    {
        self::assertFalse(LogArchive::compress($this->tempDir . '/nope.log.20260724-041500'));
        self::assertFileDoesNotExist($this->tempDir . '/nope.log.20260724-041500.gz');
    }

    public function testCompressHandlesAnEmptyFile(): void
    {
        $path = $this->tempDir . '/app.log.20260724-041500';
        touch($path);

        self::assertTrue(LogArchive::compress($path));

        self::assertFileDoesNotExist($path);
        self::assertSame('', (string) file_get_contents('compress.zlib://' . $path . '.gz'));
    }
}
