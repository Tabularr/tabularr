<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Owed media manager reads are retired by an answer and otherwise wait longer after each read. */
final class MediaManagerOwedReadRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private MediaManagerOwedReadRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::mediaManagerOwedReadStatements() as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL, kind TEXT)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_extension TEXT, deleted_at TEXT, filename TEXT)');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT)');
        $this->db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, service TEXT, remote_id TEXT, remote_updated_at TEXT)');
        $this->db->exec('CREATE TABLE mediamanager_files (media_file_id INTEGER, connection_id INTEGER)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER)');
        $this->db->exec('CREATE TABLE mediamanager_entries (media_entry_id INTEGER, connection_id INTEGER)');
        $this->db->exec('CREATE TABLE mediamanager_title_absences (media_title_id INTEGER PRIMARY KEY, probed_at TEXT NOT NULL, held_by_media_title_id INTEGER)');
        $this->db->exec("INSERT INTO connections VALUES (1, 'sonarr', 'sonarr'), (2, 'radarr', 'radarr')");
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $this->repository = new MediaManagerOwedReadRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** A read retires a title its media manager answered for and counts one on every other. */
    public function testAnAnsweredReadRetiresTheDebtAndAnUnansweredOneWaits(): void
    {
        $this->title(1, '/s/Listed', 'mkv');
        $this->title(2, '/s/Unlisted', 'mkv');
        $this->title(3, '/s/Absent', 'mkv');
        $this->title(4, '/s/Unread', 'mkv');
        $this->title(5, '/s/Subtitle Only', 'srt');
        $this->place(2, 4);
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES
            (1, 1, 'sonarr', '11', '2026-11-15 00:00:00'), (2, 1, 'sonarr', '12', '2026-11-15 00:00:00'),
            (4, 1, 'sonarr', '14', NULL), (5, 1, 'sonarr', '15', '2026-11-15 00:00:00')");
        $this->db->exec('INSERT INTO mediamanager_files VALUES (1, 1)');
        $this->db->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (3, '2026-11-15 00:00:00')");
        self::assertSucceeded($this->repository->owe(['/s/Listed', '/s/Unlisted', '/s/Absent', '/s/Unread', '/s/Subtitle Only', '/s/Not Read'], '2026-11-15 00:00:00'));

        self::assertSame([], $this->repository->settleReads([1, 2, 3, 4, 5], '2026-11-15 01:00:00')->getValue()->dropped);

        self::assertSame([
            ['/s/Not Read', 0, null],
            ['/s/Unlisted', 1, '2026-11-15 02:00:00'],
            ['/s/Unread', 1, '2026-11-15 02:00:00'],
        ], $this->rows());
        self::assertSame(['/s/Not Read'], $this->repository->due('2026-11-15 01:30:00')->getValue());
        self::assertSame(['/s/Not Read', '/s/Unlisted', '/s/Unread'], $this->repository->due('2026-11-15 02:00:00')->getValue());
    }

    /**
     * A wait farther ahead than the longest a read sets, a day, was set while the clock ran ahead,
     * and the read is due now rather than when the clock catches up.
     */
    public function testAWaitFartherAheadThanADayIsDueAfterTheClockIsSetBack(): void
    {
        self::assertSucceeded($this->repository->owe(['/s/Ahead', '/s/Tomorrow'], '2026-11-15 00:00:00'));
        $this->db->exec("UPDATE runtime.mediamanager_owed_reads SET reads = 1, next_read_at = CASE title_path WHEN '/s/Ahead' THEN '2027-11-15 00:00:00' ELSE '2026-11-15 23:00:00' END");

        self::assertSame(['/s/Ahead'], $this->repository->due('2026-11-15 01:00:00')->getValue());
    }

    /** An unanswered read waits an hour, the next a day, and the read after that settles the title. */
    public function testTheWaitsAreAnHourThenADayAndTheThirdReadSettles(): void
    {
        $this->title(2, '/s/Unlisted', 'mkv');
        $this->place(2);
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES (2, 1, 'sonarr', '12', '2026-11-15 00:00:00')");
        self::assertSucceeded($this->repository->owe(['/s/Unlisted'], '2026-11-15 00:00:00'));

        $waits = [];
        for ($read = 1; $read < MediaManagerOwedReadRepository::readLimit(); $read++) {
            self::assertSame([], $this->repository->settleReads([2], '2026-11-15 00:00:00')->getValue()->dropped);
            $waits[] = (int) $this->db->querySingle("SELECT (julianday(next_read_at) - julianday('2026-11-15 00:00:00')) * 24 + 0.5 FROM runtime.mediamanager_owed_reads");
        }
        self::assertSame([1, 24], $waits);
        self::assertSame(3, MediaManagerOwedReadRepository::readLimit());

        self::assertSame(['/s/Unlisted'], $this->repository->settleReads([2], '2026-11-15 00:00:00')->getValue()->dropped);
        self::assertSame([], $this->rows());
    }

    /**
     * A reported change reopens a settled title for one read due now, and a title still owed
     * keeps its count and falls due now. A folder the library holds no title at is not owed.
     */
    public function testAReportedChangeReopensASettledTitleForOneRead(): void
    {
        $this->title(2, '/s/Unlisted', 'mkv');
        $this->title(3, '/s/Waiting', 'mkv');
        $this->place(2, 3);
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES
            (2, 1, 'sonarr', '12', '2026-11-15 00:00:00'), (3, 1, 'sonarr', '13', '2026-11-15 00:00:00')");
        self::assertSucceeded($this->repository->owe(['/s/Waiting'], '2026-11-15 00:00:00'));
        self::assertSame([], $this->repository->settleReads([3], '2026-11-15 00:00:00')->getValue()->dropped);

        $reopened = $this->repository->reopen(['/s/Unlisted', '/s/Waiting', '/s/Not Held', ''], '2026-11-20 00:00:00');

        self::assertSame(2, self::assertSucceeded($reopened));
        self::assertSame([['/s/Unlisted', 2, null], ['/s/Waiting', 1, null]], $this->rows());
        self::assertSame(['/s/Waiting', '/s/Unlisted'], $this->repository->due('2026-11-20 00:00:00')->getValue(), 'oldest debt first');
        self::assertSame(['/s/Unlisted'], $this->repository->settleReads([2], '2026-11-20 00:05:00')->getValue()->dropped, 'one read, then it settles again');
    }

    /** A changed file set is a new question, so owing a folder again starts its count over. */
    public function testOwingAgainStartsTheCountOverAndNotingKeepsIt(): void
    {
        self::assertSucceeded($this->repository->owe(['/s/A'], '2026-11-15 00:00:00'));
        $this->db->exec("UPDATE runtime.mediamanager_owed_reads SET reads = 3, read_at = '2026-11-15 01:00:00', next_read_at = '2026-11-16 00:00:00', rescan_asked_at = '2026-11-15 01:00:00'");

        self::assertSucceeded($this->repository->noteUnlisted(['/s/A', '/s/B'], '2026-11-15 05:00:00'));
        self::assertSame([['/s/A', 3, '2026-11-16 00:00:00'], ['/s/B', 0, null]], $this->rows());
        self::assertSame('2026-11-15 01:00:00', $this->db->querySingle("SELECT read_at FROM runtime.mediamanager_owed_reads WHERE title_path = '/s/A'"));
        self::assertSame('2026-11-15 05:00:00', $this->db->querySingle("SELECT read_at FROM runtime.mediamanager_owed_reads WHERE title_path = '/s/B'"));

        self::assertSucceeded($this->repository->owe(['/s/A'], '2026-11-15 06:00:00'));
        self::assertSame('["/s/A",0,null,null,null]', $this->db->querySingle("SELECT json_array(title_path, reads, read_at, next_read_at, rescan_asked_at) FROM runtime.mediamanager_owed_reads WHERE title_path = '/s/A'"));
    }

    /**
     * A rescan is due for a read title its media manager holds by an id and lists no media file
     * of, once per read, and never after one finished.
     */
    public function testARescanIsDueOncePerReadAndNeverAfterOneFinished(): void
    {
        $this->title(2, '/s/Unlisted', 'mkv');
        $this->title(6, '/m/Movie', 'mkv');
        $this->title(7, '/s/No Id', 'mkv');
        $this->place(2, 6, 7);
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES
            (2, 1, 'sonarr', '12', '2026-11-15 00:00:00'), (6, 2, 'radarr', '16', '2026-11-15 00:00:00'), (7, 1, 'sonarr', NULL, '2026-11-15 00:00:00')");
        self::assertSucceeded($this->repository->noteUnlisted(['/s/Unlisted', '/m/Movie', '/s/No Id'], '2026-11-15 01:00:00'));

        self::assertSame([['title_path' => '/s/Unlisted', 'config_key' => 'sonarr', 'connection_id' => 1]], $this->repository->dueRescans(['sonarr'])->getValue());
        self::assertSucceeded($this->repository->markAsked(['/s/Unlisted'], '2026-11-15 01:00:00'));
        self::assertSame([], $this->repository->dueRescans(['sonarr'])->getValue(), 'asked since the read');

        self::assertSame([], $this->repository->settleReads([2], '2026-11-15 03:00:00')->getValue()->dropped);
        self::assertCount(1, $this->repository->dueRescans(['sonarr'])->getValue(), 'a later read that still misses the file asks again');

        self::assertSucceeded($this->repository->markRescanned(['/s/Unlisted'], '2026-11-15 03:00:00'));
        self::assertSame([], $this->repository->settleReads([2], '2026-11-15 09:00:00')->getValue()->dropped);
        self::assertSame([], $this->repository->dueRescans(['sonarr'])->getValue(), 'a finished rescan is not asked for again');
        self::assertSame([1 => 2, 2 => 1], $this->repository->heldTitleCounts([1, 2, 1])->getValue());
    }

    /**
     * A title whose every unlisted file is one its media manager cannot list retires on the
     * first read with its reasons, and one file a rescan could list keeps the debt.
     */
    public function testATitleWhoseUnlistedFilesCannotBeListedRetiresWithItsReasons(): void
    {
        // Title 1: episode 1 listed, a copy of it unlisted, and a file at an entry Sonarr lacks.
        $this->title(1, '/s/Show', 'mkv');
        $this->file(1, 11, 'mkv');
        $this->file(1, 12, 'mkv');
        $this->db->exec('INSERT INTO media_entries VALUES (101, 1), (102, 1)');
        $this->db->exec('INSERT INTO media_entry_items VALUES (101, 1), (101, 11), (102, 12)');
        $this->db->exec('INSERT INTO mediamanager_entries VALUES (101, 1)');
        // Title 2: a movie with a second copy Radarr does not list.
        $this->title(2, '/m/Movie', 'mkv');
        $this->db->exec("UPDATE media_titles SET kind = 'movie' WHERE id = 2");
        $this->file(2, 21, 'mkv');
        // Title 3: a file at an entry Sonarr lists and no other file holds, so a rescan can list it.
        $this->title(3, '/s/Open', 'mkv');
        $this->file(3, 31, 'mkv');
        $this->db->exec('INSERT INTO media_entries VALUES (301, 3), (302, 3)');
        $this->db->exec('INSERT INTO media_entry_items VALUES (301, 3), (302, 31)');
        $this->db->exec('INSERT INTO mediamanager_entries VALUES (301, 1), (302, 1)');
        // Title 4: an album held here by title 5, with a file no entry places.
        $this->title(4, '/a/Album', 'flac');
        $this->title(5, '/a/Album (2)', 'flac');
        $this->db->exec("INSERT INTO mediamanager_title_absences VALUES (5, '2026-11-15 00:00:00', 4)");
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES
            (1, 1, 'sonarr', '11', '2026-11-15 00:00:00'), (2, 2, 'radarr', '12', '2026-11-15 00:00:00'),
            (3, 1, 'sonarr', '13', '2026-11-15 00:00:00'), (4, 1, 'lidarr', '14', '2026-11-15 00:00:00')");
        $this->db->exec('INSERT INTO mediamanager_files VALUES (1, 1), (2, 2), (3, 1)');
        self::assertSucceeded($this->repository->owe(['/s/Show', '/m/Movie', '/s/Open', '/a/Album', '/a/Album (2)'], '2026-11-15 00:00:00'));

        $explained = $this->repository->settleReads([1, 2, 3, 4, 5], '2026-11-15 01:00:00')->getValue()->explained;
        ksort($explained);

        self::assertSame([
            '/a/Album' => ['held_here' => 1],
            '/m/Movie' => ['slot_held' => 1],
            '/s/Show'  => ['no_entry' => 1, 'slot_held' => 1],
        ], $explained, 'title 5 retires on its probe row with nothing to explain');
        self::assertSame([['/s/Open', 1, '2026-11-15 02:00:00']], $this->rows());
    }

    /**
     * A file the scan placed at no episode or track, such as an episode 0 inside a regular
     * season, retires its title on the first read and asks for no rescan.
     */
    public function testAFileAtNoEntryRetiresItsTitleOnTheFirstRead(): void
    {
        $this->title(1, '/s/Game of Thrones', 'mkv');
        $this->file(1, 11, 'mkv');
        $this->place(1);
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES (1, 1, 'sonarr', '11', '2026-11-15 00:00:00')");
        $this->db->exec('INSERT INTO mediamanager_files VALUES (1, 1)');
        self::assertSucceeded($this->repository->noteUnlisted(['/s/Game of Thrones'], '2026-11-15 00:00:00'));

        self::assertSame([], $this->repository->dueRescans(['sonarr'])->getValue());
        self::assertSame(['/s/Game of Thrones' => ['unplaced' => 1]], $this->repository->settleReads([1], '2026-11-15 01:00:00')->getValue()->explained);
        self::assertSame([], $this->rows());
    }

    /**
     * Sonarr names the files of a daily series by their air date, of which Tabularr reads no episode, so a file the
     * folder watcher finds before Sonarr has it sits at none until Sonarr lists it, and its title stays owed a read.
     */
    #[TestWith(['The Daily Talk - 2026-11-14 - A Guest.mkv', true])]
    #[TestWith(['The.Daily.Talk.2026.11.14.1080p.mkv', true])]
    #[TestWith(['The Daily Talk 2026 11 14.mkv', true])]
    #[TestWith(['The Daily Talk - Behind the Scenes.mkv', false])]
    #[TestWith(['The Daily Talk 2026 - 99-99.mkv', false])]
    public function testAFileNamedByItsAirDateWaitsForTheServiceToListIt(string $name, bool $waits): void
    {
        $this->title(1, '/s/The Daily Talk', 'mkv');
        $this->db->exec("UPDATE media_titles SET kind = 'series'");
        $this->db->exec("UPDATE media_files SET filename = '{$name}' WHERE id = 1");
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES (1, 1, 'sonarr', '11', '2026-11-15 00:00:00')");
        self::assertSucceeded($this->repository->owe(['/s/The Daily Talk'], '2026-11-15 00:00:00'));

        $explained = $this->repository->settleReads([1], '2026-11-15 01:00:00')->getValue()->explained;

        self::assertSame($waits ? [] : ['/s/The Daily Talk' => ['unplaced' => 1]], $explained);
        self::assertSame($waits ? [['/s/The Daily Talk', 1, '2026-11-15 02:00:00']] : [], $this->rows());
    }

    /** A rescan is asked for only by a file a rescan could list. */
    public function testAFileTheServiceCannotListAsksForNoRescan(): void
    {
        $this->title(1, '/s/Show', 'mkv');
        $this->db->exec('INSERT INTO media_entries VALUES (101, 1)');
        $this->db->exec('INSERT INTO media_entry_items VALUES (101, 1)');
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, remote_updated_at) VALUES (1, 1, 'sonarr', '11', '2026-11-15 00:00:00')");
        self::assertSucceeded($this->repository->noteUnlisted(['/s/Show'], '2026-11-15 01:00:00'));

        self::assertSame([], $this->repository->dueRescans(['sonarr'])->getValue(), 'Sonarr lists no episode at the entry');

        $this->db->exec('INSERT INTO mediamanager_entries VALUES (101, 1)');
        self::assertCount(1, $this->repository->dueRescans(['sonarr'])->getValue(), 'Sonarr lists the episode, so a rescan can list the file');
    }

    private function file(int $titleId, int $id, string $extension): void
    {
        $this->db->exec("INSERT INTO media_items VALUES ($id, $titleId)");
        $this->db->exec("INSERT INTO media_files VALUES ($id, $id, '$extension', NULL, '')");
    }

    /** Places each item at an entry of its own title that both media managers list. */
    private function place(int ...$itemIds): void
    {
        foreach ($itemIds as $itemId) {
            $entryId = 900 + $itemId;
            $this->db->exec("INSERT INTO media_entries SELECT $entryId, media_title_id FROM media_items WHERE id = $itemId");
            $this->db->exec("INSERT INTO media_entry_items VALUES ($entryId, $itemId)");
            $this->db->exec("INSERT INTO mediamanager_entries VALUES ($entryId, 1), ($entryId, 2)");
        }
    }

    private function title(int $id, string $path, string $extension): void
    {
        $this->db->exec("INSERT INTO media_titles VALUES ($id, '$path', NULL)");
        $this->db->exec("INSERT INTO media_items VALUES ($id, $id)");
        $this->db->exec("INSERT INTO media_files VALUES ($id, $id, '$extension', NULL, '')");
    }

    /** @return list<array{string, int, ?string}> */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT title_path, reads, next_read_at FROM runtime.mediamanager_owed_reads ORDER BY title_path');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [RowCast::string($row[0]), RowCast::int($row[1]), $row[2] === null ? null : RowCast::string($row[2])];
        }

        return $rows;
    }
}
