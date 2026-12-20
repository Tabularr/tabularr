<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Cleanup;

use App\Config\AppSettingsRepository;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\BulkDeletionAssessment;
use App\Library\Cleanup\BulkDeletionGuard;
use App\Library\Cleanup\MissingFilesConfirmation;
use App\Library\Cleanup\MissingFilesGuard;
use App\Library\Cleanup\MissingFilesJudgment;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\RecentlyMissingFileRepository;
use App\Library\ValueObjects\ScanStart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The guard over a run of scans, against a real database, with each scan's mark written as the
 * scan's own transaction writes it.
 */
final class MissingFilesGuardTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;
    private int $percent = 50;
    private int $nextItem = 1;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('missing-guard');
        $this->runMigration();
        // The fixture rows name media items and events no test needs whole.
        $this->mainDatabase()->getDb()->exec('PRAGMA foreign_keys = OFF');
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    // A run of small scans

    /** The measured case: 42 of 60 files gone, met two or three at a time. */
    public function testARunOfSmallAutomaticScansStopsWhereOneScanOfThemAllWould(): void
    {
        $paths = $this->library(60);
        $gone = array_slice($paths, 0, 42);

        $marked = 0;
        foreach (array_chunk($gone, 3) as $scan) {
            $marked += $this->scan($scan)->trips() ? 0 : count($scan);
        }

        self::assertSame(30, $marked, 'thirty of sixty is the limit, and a file more is past it');
        self::assertTrue((new BulkDeletionAssessment(31, 60, 50))->trips(), 'where one scan of all of them stops');
        self::assertFalse((new BulkDeletionAssessment(30, 60, 50))->trips());
    }

    /** @return array<string, array{int, positive-int, int}> Files, files per scan, files marked before a refusal. */
    public static function limits(): array
    {
        return [
            'ten files, one at a time' => [10, 1, 9],
            'a library of one show, 24 episodes' => [24, 1, 23],
            'sixty files, one at a time' => [60, 1, 30],
            'a thousand files, ten at a time' => [1000, 10, 500],
            'a thousand files, one at a time' => [1000, 1, 500],
        ];
    }

    /**
     * Every file of a library goes, the same number at a time. A scan of the last file of a
     * small library is past the percentage by itself, as it was before the sum.
     *
     * @param positive-int $perScan
     */
    #[DataProvider('limits')]
    public function testWhereTheLimitFalls(int $files, int $perScan, int $expected): void
    {
        $marked = 0;
        foreach (array_chunk($this->library($files), $perScan) as $scan) {
            if ($this->scan($scan)->trips()) {
                break;
            }
            $marked += count($scan);
        }

        self::assertSame($expected, $marked);
    }

    public function testAPersonsScanIsJudgedAloneAndItsFilesNeverCount(): void
    {
        $paths = $this->library(100);
        self::assertFalse($this->scan(array_slice($paths, 0, 40), ScanStart::Person)->trips());
        self::assertFalse($this->scan(array_slice($paths, 40, 25), ScanStart::Automatic)->trips(), '25 of 60');
        self::assertFalse(
            $this->scan(array_slice($paths, 65, 10), ScanStart::Person)->trips(),
            'a person answers for 10 of 35, whatever automatic scans took',
        );

        $judged = $this->judge(array_slice($paths, 75, 1));
        self::assertSame(1 + 25, $judged->assessment->affected + $judged->assessment->earlier, 'only the automatic 25 count');
    }

    /** Two scans in one second, one a person's, must not be taken for each other. */
    public function testAPersonsScanAndAnAutomaticOneInTheSameSecondStayApart(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 10));
        $this->scan(array_slice($paths, 10, 10), ScanStart::Person);
        $this->scan(array_slice($paths, 20, 10));
        $this->scan(array_slice($paths, 30, 5), ScanStart::Person);
        $this->scan(array_slice($paths, 35, 5));

        self::assertSame(25, $this->judge(array_slice($paths, 40, 1))->assessment->earlier);
        self::assertSame(
            15,
            $this->scalar("SELECT COUNT(*) FROM media_files WHERE deleted_at IN (SELECT value FROM json_each("
                . "(SELECT setting_value FROM app_settings WHERE setting_key = 'library.missing_files_guard'), '$.person_marks'))"),
            "no automatic scan marked a file at a person's time",
        );
    }

    public function testAMarkOlderThanADayDoesNotCount(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        self::assertTrue($this->judge(array_slice($paths, 30, 1))->assessment->trips());

        $this->execute("UPDATE media_files SET deleted_at = '" . DbClock::fromTimestamp(time() - 86500) . "' WHERE deleted_at IS NOT NULL");

        self::assertFalse($this->judge(array_slice($paths, 30, 1))->assessment->trips());
    }

    /** The marks are in the database, so a process that starts later reads the same sum. */
    public function testAnotherProcessReadsTheSameSum(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $this->scan(array_slice($paths, 30, 5), ScanStart::Person);
        $this->mainDatabase = null;

        $assessment = $this->judge(array_slice($paths, 35, 1))->assessment;
        self::assertSame(30, $assessment->earlier);
        self::assertTrue($assessment->trips());
    }

    /** A restored backup is from before some marks, and its rows and their record go back together. */
    public function testARestoredDatabaseCountsTheMarksItHolds(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 20));
        $this->scan(array_slice($paths, 20, 5), ScanStart::Person);
        $this->mainDatabase()->getDb()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $backup = $this->tempDir . '/backup.db';
        self::assertTrue(copy($this->tempDir . '/tabularr.db', $backup));
        $this->scan(array_slice($paths, 25, 10));
        $this->scan(array_slice($paths, 35, 4), ScanStart::Person);

        $restored = $this->createTemporaryDirectory('missing-guard-restored');
        self::assertTrue(copy($backup, $restored . '/tabularr.db'));
        $this->mainDatabase = null;
        $this->tempDir = $restored;

        self::assertSame(20, $this->judgedWithEarlier(array_slice($paths, 25, 11))->earlier, 'the marks made after the backup are gone from both');
    }

    /** Both scans were judged before either marked its files. */
    public function testASecondScanJudgedBeforeTheFirstMarkedIsJudgedAgain(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 10));
        $this->execute("UPDATE media_files SET deleted_at = datetime(deleted_at, '-60 seconds') WHERE deleted_at IS NOT NULL");
        $first = array_slice($paths, 10, 15);
        $second = array_slice($paths, 25, 15);
        $judged = $this->judge($second);
        self::assertFalse($judged->assessment->trips(), 'ten and fifteen of sixty');
        self::assertTrue($this->stillPasses($judged));

        self::assertFalse($this->scan($first)->trips());

        self::assertFalse($this->stillPasses($judged));
        $again = $this->judge($second)->assessment;
        self::assertTrue($again->trips(), 'forty of sixty');
        self::assertSame([15, 25, 60], [$again->affected, $again->earlier, $again->liveBefore()]);
    }

    /** Both scans cover one folder, so the first to mark it leaves the other nothing. */
    public function testAFileAnotherScanMarkedMeanwhileIsCountedOnce(): void
    {
        $paths = $this->library(60);
        $shared = array_slice($paths, 0, 28);
        $judged = $this->judge($shared);
        $this->scan($shared);

        self::assertFalse($this->stillPasses($judged));
        $again = $this->judge($shared)->assessment;
        self::assertFalse($again->trips());
        self::assertSame([0, 28], [$again->affected, $again->earlier]);
    }

    /** A file marked in the second of the judgment is not counted twice. */
    public function testAFileMarkedInTheSecondOfTheJudgmentIsCountedOnce(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 14));
        $this->execute("UPDATE media_files SET deleted_at = '" . DbClock::fromTimestamp(time() + 5) . "' WHERE deleted_at IS NOT NULL");

        self::assertTrue($this->stillPasses($this->judge(array_slice($paths, 14, 14))), 'twenty-eight of sixty');
    }

    /** A wrong clock dated the marks years ahead, and they count for none of those years. */
    public function testAMarkYearsAheadDoesNotCount(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 28), ScanStart::Person);
        $this->execute("UPDATE media_files SET deleted_at = '2099-01-01 00:00:00' WHERE deleted_at IS NOT NULL");
        $this->execute("UPDATE app_settings SET setting_value = replace(setting_value, substr(setting_value, 19, 4), '2099') WHERE setting_key = 'library.missing_files_guard'");

        self::assertFalse($this->judge(array_slice($paths, 28, 16))->assessment->trips());
        self::assertFalse($this->scan(array_slice($paths, 28, 16))->trips());
        self::assertLessThan('2099', $this->text("SELECT MIN(deleted_at) FROM media_files WHERE deleted_at IS NOT NULL"));
    }

    public function testWithTheGuardOffAPersonsFilesAreStillRecorded(): void
    {
        $paths = $this->library(60);
        $this->percent = 100;
        $this->scan(array_slice($paths, 0, 28), ScanStart::Person);
        $this->percent = 50;

        self::assertSame(0, $this->judgedWithEarlier(array_slice($paths, 28, 16))->earlier);
    }

    // What counts as still missing

    /**
     * @return array<string, array{string, bool}> SQL over `%d`, the missing row, and whether it
     *         still counts.
     */
    public static function leftoverRows(): array
    {
        $live = 'INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)'
            . ' SELECT %s FROM media_files WHERE id = {id}';
        $cut = static fn(string $columns): string => sprintf($live, $columns);
        $bare = 'UPDATE media_files SET edge_hash = NULL WHERE id = {id}; ';

        return [
            'nothing happened' => ['SELECT 1', true],
            'the row came back' => ["UPDATE media_files SET deleted_at = NULL, deleted_reason = 'restored_from_missing' WHERE id = {id}", false],
            'changed, and a new row holds its path' => [$cut("NULL, file_path, filename, 'mkv', 5, X'01', 5, CURRENT_TIMESTAMP"), false],
            'moved, and the same content is elsewhere' => [$cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, edge_hash, 9, CURRENT_TIMESTAMP"), false],
            'moved with no edge hash, known by its size and time' => [$cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, NULL, file_mtime, CURRENT_TIMESTAMP"), false],
            'had no edge hash, and a hashed file has its size and time' => [$bare . $cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, X'77', file_mtime, CURRENT_TIMESTAMP"), false],
            'had no edge hash, and a file of its size has another time' => [$bare . $cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, X'77', 9, CURRENT_TIMESTAMP"), true],
            'had no edge hash, and a file of its time has another size' => [$bare . $cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', 9, X'77', file_mtime, CURRENT_TIMESTAMP"), true],
            'had no edge hash, and its match was there for months' => [$bare . $cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, X'77', file_mtime, datetime('now', '-60 days')"), true],
            'had no edge hash, and its match came back' => [$bare . $cut("NULL, '/old/a.mkv', 'a.mkv', 'mkv', file_size, X'77', file_mtime, datetime('now', '-60 days')") . "; UPDATE media_files SET deleted_reason = 'restored_from_missing' WHERE file_path = '/old/a.mkv'", false],
            'empty with no edge hash, like another empty file' => [$bare . 'UPDATE media_files SET file_size = 0 WHERE id = {id}; ' . $cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', 0, NULL, file_mtime, CURRENT_TIMESTAMP"), true],
            'replaced by an upgrade of the same item' => [$cut("media_item_id, '/media/new.mp4', 'new.mp4', 'mp4', 7, X'07', 7, CURRENT_TIMESTAMP"), false],
            'only a subtitle of the same item arrived' => [$cut("media_item_id, '/media/new.srt', 'new.srt', 'srt', 7, X'07', 7, CURRENT_TIMESTAMP"), true],
            'another version of the item was there for months' => [$cut("media_item_id, '/media/other.mkv', 'other.mkv', 'mkv', 7, X'07', 7, datetime('now', '-60 days')"), true],
            'other content of the same size arrived' => [$cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, X'77', file_mtime, CURRENT_TIMESTAMP"), true],
            'other content of its size and time arrived, beside a file with no edge hash' => [$cut("NULL, '/elsewhere/a.mkv', 'a.mkv', 'mkv', file_size, X'77', file_mtime, CURRENT_TIMESTAMP") . '; ' . $cut("NULL, '/elsewhere/b.mkv', 'b.mkv', 'mkv', file_size, NULL, 9, CURRENT_TIMESTAMP"), true],
            'a task trashed it as the scan ran' => ["INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES ({id}, '/trash/a.mkv')", false],
            'a task replaced it as the scan ran' => ["INSERT INTO media_file_events (media_file_id, new_media_file_id, kind) VALUES ({id}, 50, 'replaced')", false],
            'an event that names the row itself' => ["INSERT INTO media_file_events (media_file_id, new_media_file_id, kind) VALUES ({id}, {id}, 'replaced')", true],
            'a task replaced it long ago, and it was restored' => ["INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES ({id}, 50, 'replaced', datetime('now', '-9 days'))", true],
            'trashed and restored from the trash before' => ["INSERT INTO media_file_trash_entries (media_file_id, trashed_path, deleted_at, deleted_reason) VALUES ({id}, '/trash/a.mkv', datetime('now', '-9 days'), 'restored')", true],
            'moved back, and its old row is live again' => [$cut("NULL, '/old/a.mkv', 'a.mkv', 'mkv', file_size, edge_hash, 9, datetime('now', '-60 days')") . "; UPDATE media_files SET deleted_reason = 'restored_from_missing' WHERE file_path = '/old/a.mkv'", false],
            'a task only looked at it' => ["INSERT INTO media_file_events (media_file_id, kind) VALUES ({id}, 'evaluated')", true],
            'purged' => ['DELETE FROM media_files WHERE id = {id}', false],
            'trashed' => ["UPDATE media_files SET deleted_reason = 'trashed' WHERE id = {id}", false],
            'processed' => ["UPDATE media_files SET deleted_reason = 'processed' WHERE id = {id}", false],
            'moved, as a scan recorded it' => ["UPDATE media_files SET deleted_reason = 'moved' WHERE id = {id}", false],
        ];
    }

    #[DataProvider('leftoverRows')]
    public function testOnlyAFileStillMissingCounts(string $sql, bool $counts): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 29));
        $id = $this->scalar("SELECT id FROM media_files WHERE file_path = '" . $paths[0] . "'");

        $this->execute(str_replace('{id}', (string) $id, $sql));

        // A two-file scan is past the limit with every row counted, so the count is exact.
        self::assertSame(
            $counts ? 29 : 28,
            $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier,
        );
    }

    /** One new file replaces one missing file, however many the item or the content had. */
    public function testOneNewFileStandsInForOneMissingFile(): void
    {
        $paths = $this->library(60);
        $this->insertItem(900, 900);
        $this->execute('UPDATE media_files SET media_item_id = 900 WHERE id <= 3');
        $this->scan(array_slice($paths, 0, 29));
        $this->execute("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)"
            . " VALUES (900, '/media/new.mkv', 'new.mkv', 'mkv', 7, X'07', 7, CURRENT_TIMESTAMP)");

        self::assertSame(28, $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier);
    }

    /**
     * Each copy of a film has a line of versions of its own, and an upgrade that arrives on the line
     * of another copy still stands in for the copy that went missing, because both hold the film.
     * A file of another film stands in for nothing.
     */
    #[DataProvider('otherLines')]
    public function testAnUpgradeOnTheLineOfAnotherCopyStandsInForAMissingCopy(int $title, int $counted): void
    {
        $paths = $this->library(60);
        $this->insertItem(901, $title);
        $this->scan(array_slice($paths, 0, 29));
        $this->execute("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)"
            . " VALUES (901, '/media/new.mkv', 'new.mkv', 'mkv', 7, X'07', 7, CURRENT_TIMESTAMP)");

        self::assertSame($counted, $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier);
    }

    /** @return array<string, array{int, int}> The title of the new file's line, and the files still counted. */
    public static function otherLines(): array
    {
        return ['a copy of the first film' => [1, 28], 'another film' => [900, 29]];
    }

    /**
     * A file of several episodes is no longer missing only when a new file holds each of them, so a scan
     * after which one episode of a double is gone counts it as before. A new file stands in for each
     * episode it holds once.
     *
     * @param list<array{list<int>, 1?: int}> $gone The episodes and the part of each missing file.
     * @param list<array{0: list<int>, 1?: string, 2?: string, 3?: int}> $arrived Each new file's episodes, extension, age, and part.
     */
    #[DataProvider('filesOfSeveralEpisodes')]
    public function testAMissingFileIsReplacedOnlyWhenEachOfItsEpisodesIs(array $gone, array $arrived, int $replaced): void
    {
        $paths = $this->library(60);
        foreach ($gone as $index => $file) {
            $this->execute("UPDATE media_items SET media_title_id = 900, part_number = " . ($file[1] ?? 1) . " WHERE id = " . ($index + 1));
            $this->linkEpisodes($index + 1, $file[0]);
        }
        $this->scan(array_slice($paths, 0, 29));
        foreach ($arrived as $index => $file) {
            $item = 950 + $index;
            $extension = $file[1] ?? 'mkv';
            $this->insertItem($item, 900);
            $this->execute("UPDATE media_items SET kind = '" . ($extension === 'srt' ? 'companion' : 'media') . "', part_number = " . ($file[3] ?? 1) . " WHERE id = $item");
            $this->linkEpisodes($item, $file[0]);
            $this->execute("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)"
                . " VALUES ($item, '/media/new$index.$extension', 'new$index.$extension', '$extension', " . (7 + $index) . ", X'07', 7, datetime('now', '" . ($file[2] ?? '-0 days') . "'))");
        }

        self::assertSame(29 - $replaced, $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier);
    }

    /** @return iterable<string, array{list<array{0: list<int>, 1?: int}>, list<array{0: list<int>, 1?: string, 2?: string, 3?: int}>, int}> */
    public static function filesOfSeveralEpisodes(): iterable
    {
        yield 'a double, and a file of each episode came' => [[[[1, 2]]], [[[1]], [[2]]], 1];
        yield 'a double, and one episode came' => [[[[1, 2]]], [[[1]]], 0];
        yield 'a double, and two copies of one episode came' => [[[[1, 2]]], [[[1]], [[1]]], 0];
        yield 'a double, and a double came' => [[[[1, 2]]], [[[1, 2]]], 1];
        yield 'a double, and a file of four episodes came' => [[[[1, 2]]], [[[1, 2, 3, 4]]], 1];
        yield 'two files of one episode, and a double came' => [[[[1]], [[2]]], [[[1, 2]]], 2];
        yield 'two copies of a double, and one file of each episode came' => [[[[1, 2]], [[1, 2]]], [[[1]], [[2]]], 1];
        yield 'a double and a copy of its first episode, and a double came' => [[[[1, 2]], [[1]]], [[[1, 2]]], 1];
        yield 'a double, and the second episode was there for months' => [[[[1, 2]]], [[[2], 'mkv', '-60 days'], [[1]]], 0];
        yield 'a double, and a subtitle alone came for the second episode' => [[[[1, 2]]], [[[1]], [[2], 'srt']], 0];
        yield 'the second part of an episode, and a first part came' => [[[[1], 2]], [[[1]]], 0];
        yield 'the second part of an episode, and it came again' => [[[[1], 2]], [[[1], 'mkv', '-0 days', 2]], 1];
        yield 'a double, and another episode came' => [[[[1, 2]]], [[[3]]], 0];
    }

    /** @param list<int> $episodes */
    private function linkEpisodes(int $item, array $episodes): void
    {
        $this->execute("INSERT OR IGNORE INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (900, 'Show', '/media/Show', 'series', datetime('now'), datetime('now'))");
        $this->execute("INSERT OR IGNORE INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (900, 900, 1, datetime('now'), datetime('now'))");
        foreach ($episodes as $index => $episode) {
            $entry = 900 + $episode;
            $this->execute("INSERT OR IGNORE INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($entry, 900, 900, $episode, datetime('now'), datetime('now'))");
            $this->execute("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ($entry, $item, 900, " . ($index + 1) . ", datetime('now'))");
        }
    }

    /** @return array<string, array{string}> The column every file shares. */
    public static function sharedColumns(): array
    {
        return ['DVD parts of one size' => ['file_size'], 'a copied library of one date' => ['file_mtime']];
    }

    /** With no edge hash, a file is told by its size and its date, whichever one the library shares. */
    #[DataProvider('sharedColumns')]
    public function testFilesThatShareASizeOrADateArePairedByBoth(string $shared): void
    {
        $paths = $this->library(60);
        $this->execute("UPDATE media_files SET edge_hash = NULL, {$shared} = 1073739776");
        $this->scan(array_slice($paths, 0, 29));
        self::assertSame(29, $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier);

        // Two files are like the third, and one of them stands in for it.
        foreach ([3, 3, 7] as $number => $id) {
            $this->execute('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)'
                . " SELECT NULL, '/elsewhere/{$number}.mkv', '{$number}.mkv', 'mkv', file_size, X'77', file_mtime, CURRENT_TIMESTAMP FROM media_files WHERE id = {$id}");
        }

        self::assertSame(27, $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier);
    }

    /** Where many files share the size and the date, both still have to match, and each new file stands in for one. */
    public function testFilesThatShareASizeAndADateArePairedByBoth(): void
    {
        $paths = $this->library(120);
        $this->execute('UPDATE media_files SET edge_hash = NULL, file_size = 1073739776, file_mtime = 1700000000 + id % 2');
        $this->scan(array_slice($paths, 0, 59));
        self::assertGreaterThan(SettingsRegistry::RECENTLY_MISSING_FILE_FEW_ALIKE, intdiv(120 - 59, 2));
        self::assertSame(59, $this->judgedWithEarlier(array_slice($paths, 59, 6))->earlier, 'the files that were there for months stand in for none');

        // 30 missing files have the third file's date, and 29 the other one.
        foreach ([...array_fill(0, 32, 'file_size, file_mtime, 3'), 'file_size, 9, 3', '9, file_mtime, 4'] as $number => $like) {
            [$size, $date, $id] = explode(', ', $like);
            $this->execute('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)'
                . " SELECT NULL, '/elsewhere/{$number}.mkv', '{$number}.mkv', 'mkv', {$size}, NULL, {$date}, CURRENT_TIMESTAMP FROM media_files WHERE id = {$id}");
        }

        self::assertSame(29, $this->judgedWithEarlier(array_slice($paths, 59, 6))->earlier);
    }

    /** A title upgraded over a day, one webhook scan at a time. */
    public function testADayOfUpgradesNeverStopsAScan(): void
    {
        $paths = $this->library(60);
        foreach ($paths as $index => $path) {
            $item = $this->scalar("SELECT media_item_id FROM media_files WHERE file_path = '" . $path . "'");
            $this->execute("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)"
                . " VALUES ({$item}, '{$path}.new.mkv', 'new.mkv', 'mkv', " . (90000 + $index) . ", X'" . bin2hex('n' . $index) . "', 7, CURRENT_TIMESTAMP)");
            self::assertFalse($this->scan([$path])->trips(), 'upgrade ' . $index);
        }
    }

    // A refusal

    public function testARefusalIsReportedOnceUntilAPersonsScanOfEveryLibrarySettlesIt(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $refused = $this->judge(array_slice($paths, 30, 2))->assessment;
        self::assertTrue($refused->trips());

        self::assertTrue($this->recordRefusal($refused), 'the first refusal is news');
        self::assertFalse($this->recordRefusal($refused), 'and the next is not');

        // A person scans every library: the twelve left are marked, and the thirty are settled.
        self::assertFalse($this->scan(array_slice($paths, 30, 12), ScanStart::Person, $this->reading())->trips(), 'twelve of thirty');
        self::assertFalse($this->scan(array_slice($paths, 42, 3))->trips());
        self::assertTrue($this->recordRefusal($refused), 'a later refusal is news again');
    }

    /** A person scans the libraries one by one, which settles the refusal as one scan of them all does. */
    public function testAPersonsScansOfEveryFolderSettleTheRefusal(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $refused = $this->judge(array_slice($paths, 30, 4))->assessment;
        $this->recordRefusal($refused);
        $this->scan(array_slice($paths, 30, 4), ScanStart::Person, $this->reading(['/media/Movies']));

        self::assertFalse($this->scan(array_slice($paths, 34, 2))->trips(), 'two of twenty-six');
        self::assertTrue($this->recordRefusal($refused), 'the pass after it settled the refusal');
    }

    public function testAPersonsScanOfOneFolderSettlesThatFolderAlone(): void
    {
        $show = array_map(static fn(int $n): string => "/media/Show/{$n}.mkv", range(1, 20));
        foreach ($show as $path) {
            $this->insertFile($path);
        }
        $paths = $this->library(40);
        $this->scan(array_slice($show, 0, 18));
        $this->scan(array_slice($paths, 0, 12));
        $refused = $this->judge(array_slice($paths, 12, 2))->assessment;
        self::assertTrue($refused->trips());
        $this->recordRefusal($refused);

        $this->scan([], ScanStart::Person, $this->reading(['/media/Show']));

        self::assertSame(12, $this->judgedWithEarlier(array_slice($paths, 12, 16))->earlier);
        self::assertFalse($this->recordRefusal($refused), 'the rest of the refusal stands');
    }

    public function testAPersonsScanWithNoRefusalStandingConfirmsNothing(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 29));
        $this->scan([], ScanStart::Person, $this->reading());

        self::assertSame(29, $this->judgedWithEarlier(array_slice($paths, 29, 6))->earlier);
    }

    /** A scan of files alone reads no folder. */
    public function testAPersonsScanThatReadNoFolderConfirmsNothing(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $this->recordRefusal($this->judge(array_slice($paths, 30, 2))->assessment);
        $this->scan([], ScanStart::Person, null);

        self::assertTrue($this->judge(array_slice($paths, 30, 1))->assessment->trips());
    }

    /** The folder a person's scan could not read is not settled, and the rest is. */
    public function testAPersonsScanSettlesAllButTheFolderItCouldNotRead(): void
    {
        $show = array_map(static fn(int $n): string => "/media/Show/{$n}.mkv", range(1, 20));
        foreach ($show as $path) {
            $this->insertFile($path);
        }
        $paths = $this->library(40);
        $this->scan(array_slice($show, 0, 12));
        $this->scan(array_slice($paths, 0, 18));
        $this->recordRefusal($this->judge(array_slice($paths, 18, 2))->assessment);

        $this->scan([], ScanStart::Person, $this->reading([], ['/media/Show']));

        self::assertSame(12, $this->judgedWithEarlier(array_slice($paths, 18, 16))->earlier);
        self::assertTrue($this->guard()->awaitsReading(ScanStart::Person)->getValue(), 'the refusal stands for the folder');

        $this->scan([], ScanStart::Person, $this->reading());
        self::assertFalse($this->guard()->awaitsReading(ScanStart::Person)->getValue());
        self::assertSame(0, $this->judgedWithEarlier(array_slice($paths, 18, 26 - 4))->earlier);
    }

    /** The files went after the person's scan walked their folder, so the person never saw them gone. */
    public function testAFileMarkedAfterThePersonsWalkBeganStillCounts(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 20));
        $this->execute("UPDATE media_files SET deleted_at = datetime(deleted_at, '-60 seconds') WHERE deleted_at IS NOT NULL");
        $walkBegan = new MissingFilesConfirmation(DbClock::fromTimestamp(time() - 30));
        $this->scan(array_slice($paths, 20, 10));
        $this->recordRefusal($this->judge(array_slice($paths, 30, 2))->assessment);

        $this->scan([], ScanStart::Person, $walkBegan);

        self::assertSame(10, $this->judgedWithEarlier(array_slice($paths, 30, 18))->earlier);
    }

    /** A confirmation a wrong clock dated years ahead confirms nothing. */
    public function testAConfirmationYearsAheadConfirmsNothing(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $this->recordRefusal($this->judge(array_slice($paths, 30, 2))->assessment);
        $this->scan([], ScanStart::Person, new MissingFilesConfirmation('2099-01-01 00:00:00'));

        self::assertTrue($this->judge(array_slice($paths, 30, 1))->assessment->trips());
    }

    /** A scan past the limit by itself always warns, and leaves the first stop by earlier scans to warn. */
    public function testARefusalByAScansOwnFilesDoesNotSpendTheWarning(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 10));
        $alone = $this->judge(array_slice($paths, 10, 40))->assessment;
        self::assertTrue($alone->tripsAlone());
        self::assertTrue($this->recordRefusal($alone));
        self::assertTrue($this->recordRefusal($alone));

        $this->scan(array_slice($paths, 10, 20));
        $sum = $this->judge(array_slice($paths, 30, 2))->assessment;
        self::assertFalse($sum->tripsAlone());
        self::assertTrue($this->recordRefusal($sum));
        self::assertFalse($this->recordRefusal($sum));
    }

    public function testConfirmationsDoNotPileUp(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $this->recordRefusal($this->judge(array_slice($paths, 30, 2))->assessment);
        for ($i = 0; $i < 60; $i++) {
            $this->scan([], ScanStart::Person, $this->reading(['/media/Other/' . $i]));
        }
        self::assertSame(50, $this->scalar($this->confirmationCount()));

        $this->scan([], ScanStart::Person, $this->reading(['/media/Other']));
        self::assertSame(1, $this->scalar($this->confirmationCount()), 'the folder above them replaces them');
    }

    /** The files come back, as they do when a share returns, and go again. */
    public function testARefusalIsNewsAgainOnceTheFilesCameBack(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $this->recordRefusal($this->judge(array_slice($paths, 30, 2))->assessment);
        $this->execute('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL');

        $this->scan(array_slice($paths, 0, 3));
        $this->scan(array_slice($paths, 3, 27));

        self::assertTrue($this->recordRefusal($this->judge(array_slice($paths, 30, 2))->assessment));
    }

    /** A scan small enough to pass beside a refused larger one leaves the refusal standing. */
    public function testAPassUnderAStandingRefusalDoesNotSettleIt(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 28));
        $refused = $this->judge(array_slice($paths, 28, 3))->assessment;
        $this->recordRefusal($refused);

        self::assertFalse($this->scan(array_slice($paths, 28, 1))->trips(), '29 of 60');
        self::assertFalse($this->recordRefusal($refused));
    }

    // What Settings, Status reports

    /** @return array<string, array{ScanStart, list<string>, list<string>, list<list<string>>}> */
    public static function readings(): array
    {
        $movies = ['/media/Movies'];
        $both = ['/media/Movies', '/media/Show'];

        return [
            'a scan of every library' => [ScanStart::Automatic, $both, [], []],
            'the folder itself' => [ScanStart::Automatic, $movies, $movies, []],
            'the folder above it' => [ScanStart::Person, $movies, ['/media'], []],
            'a folder in it' => [ScanStart::Person, $movies, ['/media/Movies/Film 1'], [$movies]],
            'another folder' => [ScanStart::Person, $movies, ['/media/Show'], [$movies]],
            'one folder of two' => [ScanStart::Automatic, $both, ['/media/Show'], [$movies]],
            'every library, refused over all of them' => [ScanStart::Person, [], [], []],
            'one folder, refused over every library' => [ScanStart::Person, [], $movies, [[]]],
        ];
    }

    /**
     * A refused scan is reported until a scan that is not refused has read its folders, whoever
     * started either.
     *
     * @param list<string> $refused
     * @param list<string> $read
     * @param list<list<string>> $left The folders still reported, by refused scan.
     */
    #[DataProvider('readings')]
    public function testARefusedScanIsReportedUntilAScanReadsItsFolders(ScanStart $start, array $refused, array $read, array $left): void
    {
        $paths = $this->library(60);
        foreach (ScanStart::cases() as $refusedStart) {
            $this->recordRefusal($this->judge(array_slice($paths, 0, 42))->assessment, $refusedStart, $refused);
        }
        self::assertSame([['paths' => $refused, 'files' => 42, 'live_total' => 60, 'earlier' => 0, 'unread' => []]], $this->reported());
        self::assertTrue($this->guard()->awaitsReading($start)->getValue());

        $this->scan([], $start, $this->reading($read));

        self::assertSame($left, array_column($this->reported(), 'paths'));
    }

    /** The part that was not read stays, and a scan that reads it settles it. */
    public function testAFolderWithAPartThatWasNotReadStaysReported(): void
    {
        $paths = $this->library(60);
        $this->recordRefusal($this->judge(array_slice($paths, 0, 42))->assessment);

        $this->scan([], ScanStart::Person, $this->reading(['/media/Movies'], ['/media']));
        self::assertSame([['/media/Movies']], array_column($this->reported(), 'paths'));
        $this->scan([], ScanStart::Person, $this->reading([], ['/media/Movies/Film 1']));
        self::assertSame([['/media/Movies/Film 1']], array_column($this->reported(), 'paths'));

        $this->scan([], ScanStart::Person, $this->reading(['/media/Movies'], ['/media/Movies/Film 2', '/media/Other']));
        self::assertSame([], $this->reported());
    }

    /** A folder no scan can read, such as a dead link, holds none of the refused files. */
    public function testAFolderThatCouldNotBeReadThenIsNotWaitedFor(): void
    {
        $paths = $this->library(60);
        $refused = $this->judge(array_slice($paths, 0, 42))->assessment;
        $dead = ['/media/Movies/Dead', '/media/Show/Dead'];
        foreach ([['/media/Movies'], []] as $folders) {
            $this->recordRefusal($refused, ScanStart::Person, $folders, $dead);
            self::assertCount(1, $this->reported());
            $this->scan([], ScanStart::Automatic, $this->reading([], [...$dead, '/media/Movies/Dead/Deeper']));
            self::assertSame([], $this->reported());
        }

        $many = array_map(static fn(int $n): string => '/media/Movies/Dead ' . $n, range(1, 60));
        $this->recordRefusal($refused, ScanStart::Automatic, ['/media/Movies'], $many);
        $this->scan([], ScanStart::Person, $this->reading(['/media/Movies'], $many));
        self::assertSame([], $this->reported(), 'too many to keep, and not too many to settle');
    }

    /** A refusal over every library that a scan of them all could not read in full keeps the rest. */
    public function testARefusalOverEveryLibraryKeepsWhatCouldNotBeRead(): void
    {
        $paths = $this->library(60);
        $this->recordRefusal($this->judge(array_slice($paths, 0, 42))->assessment, ScanStart::Automatic, []);

        $this->scan([], ScanStart::Automatic, $this->reading([], ['/media/Show']));

        self::assertSame([['/media/Show']], array_column($this->reported(), 'paths'));
    }

    /** The same refusal again writes nothing, so no process reads its settings anew. */
    public function testARepeatedRefusalIsNotWrittenAgain(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $refused = $this->judge(array_slice($paths, 30, 2))->assessment;
        $this->recordRefusal($refused);
        $this->execute("UPDATE app_settings SET setting_value = json_set(setting_value, '$.refusals[0].at', 'earlier') WHERE setting_key = 'library.missing_files_guard'");

        $this->recordRefusal($refused);

        self::assertSame('earlier', $this->text("SELECT json_extract(setting_value, '$.refusals[0].at') FROM app_settings WHERE setting_key = 'library.missing_files_guard'"));
    }

    /** The day that ends the sum does not end the report, because nothing was settled. */
    public function testARefusedScanIsReportedPastTheDay(): void
    {
        $paths = $this->library(60);
        $this->scan(array_slice($paths, 0, 30));
        $refused = $this->judge(array_slice($paths, 30, 6))->assessment;
        $this->recordRefusal($refused);
        $this->execute("UPDATE app_settings SET setting_value = json_set(setting_value, '$.refused_at', '" . DbClock::fromTimestamp(time() - 90000)
            . "', '$.refusals[0].at', '" . DbClock::fromTimestamp(time() - 90000) . "') WHERE setting_key = 'library.missing_files_guard'");

        $this->scan([], ScanStart::Automatic, $this->reading(['/media/Show']));

        self::assertSame([['paths' => ['/media/Movies'], 'files' => 6, 'live_total' => 30, 'earlier' => 30, 'unread' => []]], $this->reported());
        self::assertTrue($this->recordRefusal($refused), 'the sum is warned about anew');
    }

    public function testAPersonsRefusedScanHoldsBackNoAutomaticScan(): void
    {
        $paths = $this->library(60);
        $this->recordRefusal($this->judge(array_slice($paths, 0, 42), ScanStart::Person)->assessment, ScanStart::Person);

        self::assertSame('', $this->text("SELECT json_extract(setting_value, '$.refused_at') FROM app_settings WHERE setting_key = 'library.missing_files_guard'"));
        self::assertCount(1, $this->reported());
    }

    /** Past the cap the oldest become one, which a scan of every library settles. */
    public function testRefusedScansDoNotPileUp(): void
    {
        $paths = $this->library(60);
        $refused = $this->judge(array_slice($paths, 0, 42))->assessment;
        for ($i = 0; $i < 60; $i++) {
            $this->recordRefusal($refused, ScanStart::Automatic, ['/media/Other/' . $i]);
        }
        $reported = $this->reported();
        self::assertCount(50, $reported);
        self::assertSame([[], ['/media/Other/11'], ['/media/Other/59']], [$reported[0]['paths'], $reported[1]['paths'], $reported[49]['paths']]);

        $this->scan([], ScanStart::Person, $this->reading(['/media/Other']));
        self::assertSame([[]], array_column($this->reported(), 'paths'));
        $this->scan([], ScanStart::Automatic, $this->reading());
        self::assertSame([], $this->reported());
    }

    // Fixtures

    /** @return list<array<mixed>> The refused scans still reported, without their times. */
    private function reported(): array
    {
        $stored = json_decode($this->text("SELECT setting_value FROM app_settings WHERE setting_key = 'library.missing_files_guard'"), true);
        $refusals = is_array($stored) && is_array($stored['refusals'] ?? null) ? $stored['refusals'] : [];

        return array_values(array_map(
            static fn(mixed $refusal): array => is_array($refusal) ? array_diff_key($refusal, ['at' => '']) : [],
            $refusals,
        ));
    }

    /**
     * One scan: the judgment, and the marking when it passes, as the scan's own transaction
     * runs them.
     *
     * @param list<string> $paths
     */
    private function scan(array $paths, ScanStart $start = ScanStart::Automatic, ?MissingFilesConfirmation $confirmation = null): BulkDeletionAssessment
    {
        $guard = $this->guard();
        $judgment = null;
        if ($paths !== [] && $guard->isEnabled()) {
            $judgment = $this->judge($paths, $start);
            if ($judgment->assessment->trips()) {
                return $judgment->assessment;
            }
        }
        $markedAt = $guard->beginMarking($start, count($paths), $judgment, $confirmation);
        self::assertTrue($markedAt->isSuccess(), $markedAt->getMessage());
        foreach ($paths as $path) {
            $this->execute("UPDATE media_files SET deleted_at = '" . $markedAt->getValue() . "', deleted_reason = '" . DeleteReason::MISSING
                . "' WHERE deleted_at IS NULL AND file_path = '" . $path . "'");
        }

        return $judgment !== null ? $judgment->assessment : new BulkDeletionAssessment(count($paths), 1, 100);
    }

    private function stillPasses(MissingFilesJudgment $judgment): bool
    {
        $now = $this->guard()->withMarkedSince($judgment, ScanStart::Automatic);
        self::assertTrue($now->isSuccess(), $now->getMessage());

        return !$now->getValue()->trips();
    }

    /** @param list<string> $paths */
    private function judge(array $paths, ScanStart $start = ScanStart::Automatic): MissingFilesJudgment
    {
        if ($paths === []) {
            self::fail('A scan with nothing missing is not judged.');
        }
        $judged = $this->guard()->judge($paths, $start);
        self::assertTrue($judged->isSuccess(), $judged->getMessage());

        return $judged->getValue();
    }

    /**
     * A judgment close enough to the limit that the earlier files are counted one by one.
     *
     * @param list<string> $paths
     */
    private function judgedWithEarlier(array $paths): BulkDeletionAssessment
    {
        $this->percent = 1;
        try {
            return $this->judge($paths)->assessment;
        } finally {
            $this->percent = 50;
        }
    }

    private function confirmationCount(): string
    {
        return "SELECT json_array_length(setting_value, '$.confirmations') FROM app_settings WHERE setting_key = 'library.missing_files_guard'";
    }

    /**
     * A person's scan that began its walk after everything marked so far.
     *
     * @param list<string> $folders
     * @param list<string> $unread
     */
    private function reading(array $folders = [], array $unread = []): MissingFilesConfirmation
    {
        return new MissingFilesConfirmation(DbClock::fromTimestamp(time() + 5), $folders, $unread);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $unread
     */
    private function recordRefusal(BulkDeletionAssessment $assessment, ScanStart $start = ScanStart::Automatic, array $paths = ['/media/Movies'], array $unread = []): bool
    {
        $recorded = $this->guard()->recordRefusal($assessment, $start, $paths, $unread);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());

        return $recorded->getValue();
    }

    /** @return list<string> The paths of `$count` new live files, each of its own item and content. */
    private function library(int $count): array
    {
        $paths = array_map(static fn(int $n): string => "/media/Movies/Film {$n}.mkv", range(1, $count));
        $this->execute('BEGIN');
        foreach ($paths as $path) {
            $this->insertFile($path);
        }
        $this->execute('COMMIT');

        return $paths;
    }

    private function insertFile(string $path): void
    {
        $item = $this->nextItem++;
        $this->insertItem($item, $item);
        $this->execute('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, edge_hash, file_mtime, created_at)'
            . " VALUES ({$item}, '{$path}', '" . basename($path) . "', 'mkv', " . (1000 + $item) . ", X'" . bin2hex('h' . $item) . "', " . (1700000000 + $item) . ", datetime('now', '-30 days'))");
    }

    /** A film's own item, of title `$title`, as a scan makes one for each line of versions. */
    private function insertItem(int $item, int $title): void
    {
        $this->execute("INSERT OR IGNORE INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$title}, 'Film {$title}', '/media/Movies/Film {$title}', 'movie', datetime('now'), datetime('now'))");
        $this->execute("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES ({$item}, {$title}, 1, 'media', datetime('now'), datetime('now'))");
    }

    private function execute(string $sql): void
    {
        $db = $this->mainDatabase()->getDb();
        self::assertTrue($db->exec($sql), $sql . ': ' . $db->lastErrorMsg());
    }

    private function scalar(string $sql): int
    {
        $value = $this->mainDatabase()->getDb()->querySingle($sql);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function text(string $sql): string
    {
        $value = $this->mainDatabase()->getDb()->querySingle($sql);

        return is_string($value) ? $value : '';
    }

    private function guard(): MissingFilesGuard
    {
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($this->percent);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1));

        return new MissingFilesGuard(
            new BulkDeletionGuard($config),
            new MediaFileScopeRepository($this->mainDatabase(), $logger, $factory),
            new RecentlyMissingFileRepository($this->mainDatabase(), $logger, $factory),
            new AppSettingsRepository($this->mainDatabase(), $logger, $factory, $cache, new ResultHandler($logger)),
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('getDbDir')->willReturn($this->tempDir);

        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
