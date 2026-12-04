<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Files\DeleteReason;
use App\Library\Files\TrashLedgerCopies;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Library\Files\TrashRemovalReason;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Config\TrashLedgerSort;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Repositories\TrashLedgerRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The Settings to Trash read model.
 *
 * Two properties carry the page, and both are asserted here:
 *
 *  1. It is the ONE reader that sees rows whose copy is gone. Everything else joins
 *     `AND mft.deleted_at IS NULL`; if this repository picked up that guard by imitation,
 *     the page would silently answer "no such file" to exactly the question it exists for.
 *  2. The Source chip is what keeps it usable. `processed` rows outnumber deliberate user
 *     deletions by orders of magnitude, so "just the ones I deleted" must actually narrow.
 */
final class TrashLedgerRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private TrashLedgerRepository $repository;
    private TrashLedgerCopies $copies;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            file_path TEXT NOT NULL,
            filename TEXT NOT NULL,
            file_extension TEXT,
            file_size INTEGER NOT NULL DEFAULT 0,
            deleted_at TEXT,
            deleted_reason TEXT
        )');
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::mediaFileTrashEntriesDdl());
        $this->db->exec(\App\Core\Database\Schema\CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_file_events (
            id INTEGER PRIMARY KEY,
            media_file_id INTEGER NOT NULL,
            new_media_file_id INTEGER,
            job_id INTEGER,
            task_key TEXT NOT NULL,
            details_json TEXT,
            created_at TEXT NOT NULL
        )');

        // `runtime` is a real ATTACHed schema in production (RuntimeDatabase attaches
        // runtime.db to the main connection), and the repository reaches into its
        // `job_files` for the run whose log covers each trashing. Attaching a second
        // in-memory database under the same name is what makes the production SQL legal
        // here. An unqualified table would test different SQL from the one that ships.
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->db->exec('CREATE TABLE runtime.job_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_id INTEGER NOT NULL,
            media_file_id INTEGER NOT NULL,
            raw_output TEXT
        )');

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->repository = new TrashLedgerRepository(
            $mainDatabase,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
        $this->copies = new TrashLedgerCopies($mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTaskOptionsUseDistinctLedgerTasksIncludingRemovedRows(): void
    {
        $one = $this->seed('one.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $two = $this->seed('two.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $three = $this->seed('three.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED, removedAt: '2026-09-01 00:00:00', removedReason: TrashRemovalReason::EXPIRED);
        $this->seed('no-task.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $event = $this->db->prepare('INSERT INTO media_file_events (media_file_id, new_media_file_id, task_key, created_at) VALUES (:id, 999, :task, :created)');
        self::assertNotFalse($event);
        foreach ([$one => ConvertToMp4::class, $two => ConvertToMp4::class, $three => CleanSubtitleFiles::class] as $id => $task) {
            $event->bindValue(':id', $id, SQLITE3_INTEGER);
            $event->bindValue(':task', TaskKeys::of($task), SQLITE3_TEXT);
            $event->bindValue(':created', '2026-08-01 10:00:00', SQLITE3_TEXT);
            self::assertNotFalse($event->execute());
        }
        $event->close();
        $keys = $this->repository->taskKeys();
        self::assertTrue($keys->isSuccess(), $keys->getMessage());
        self::assertEqualsCanonicalizing([TaskKeys::of(ConvertToMp4::class), TaskKeys::of(CleanSubtitleFiles::class)], $keys->getValue());
    }

    /** The property every other reader has the opposite of. */
    public function testARemovedRowIsListed(): void
    {
        $this->seed('gone.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::EXPIRED);

        $rows = $this->page();

        self::assertCount(1, $rows);
        self::assertSame('gone.mkv', $rows[0]->filename);
        self::assertFalse($rows[0]->isInTrash());
        self::assertSame(TrashRemovalReason::EXPIRED, $rows[0]->removedReason);
    }

    public function testARowWithNoLedgerEntryIsNotListed(): void
    {
        // Soft-deleted for a reason that never made a trash copy, and never backfilled.
        $this->insertFile('missing.mkv', '2026-08-01 10:00:00', DeleteReason::MISSING);

        self::assertSame([], $this->page());
    }

    public function testNewestTrashingComesFirst(): void
    {
        $this->seed('older.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('newer.mkv', '2026-08-05 10:00:00', DeleteReason::TRASHED);

        self::assertSame(['newer.mkv', 'older.mkv'], array_map(
            static fn(TrashLedgerEntry $entry): string => $entry->filename,
            $this->page(),
        ));
    }

    public function testSortingHappensBeforePaging(): void
    {
        $this->seed('zeta.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('alpha.mkv', '2026-08-05 10:00:00', DeleteReason::TRASHED);
        $result = $this->repository->page('', TrashLedgerState::All, TrashLedgerSource::All, 1, 0, '', TrashLedgerSort::File, 'asc');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('alpha.mkv', $result->getValue()['rows'][0]->filename);
        self::assertSame(2, $result->getValue()['total']);
    }

    public function testExtensionSortingIsCaseInsensitiveAndPrecedesPaging(): void
    {
        $this->seed('a.SRT', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('z.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('b.MKV', '2026-08-01 10:00:00', DeleteReason::TRASHED);

        $result = $this->repository->page('', TrashLedgerState::All, TrashLedgerSource::All, 1, 1, '', TrashLedgerSort::Extension, 'asc');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('z.mkv', $result->getValue()['rows'][0]->filename);

        $result = $this->repository->page('', TrashLedgerState::All, TrashLedgerSource::All, 1, 0, '', TrashLedgerSort::Extension, 'desc');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('a.SRT', $result->getValue()['rows'][0]->filename);
    }

    public function testWhySortingUsesDisplayedLabelsIncludingTaskVerbsAndRestoredFiles(): void
    {
        $converted = $this->seed('converted.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $this->seed('replaced.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $this->seed('trashed.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $restored = $this->seed('restored.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->db->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = ' . $restored);
        $this->db->exec('INSERT INTO media_file_events (id, media_file_id, new_media_file_id, task_key, created_at)
            VALUES (1, ' . $converted . ', 999, \'' . TaskKeys::of(ConvertToMp4::class) . '\', \'2026-08-01 10:00:00\')');

        $result = $this->repository->page('', TrashLedgerState::All, TrashLedgerSource::All, 2, 0, '', TrashLedgerSort::Why, 'asc', [TaskKeys::of(ConvertToMp4::class) => 'converted']);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['converted.mkv', 'restored.mkv'], $this->filenames($result->getValue()['rows']));

        $result = $this->repository->page('', TrashLedgerState::All, TrashLedgerSource::All, 2, 0, '', TrashLedgerSort::Why, 'desc', [TaskKeys::of(ConvertToMp4::class) => 'converted']);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['trashed.mkv', 'replaced.mkv'], $this->filenames($result->getValue()['rows']));
    }

    public function testTheStateChipSeparatesLiveCopiesFromRemovedOnes(): void
    {
        $this->seed('kept.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('gone.mkv', '2026-08-02 10:00:00', DeleteReason::TRASHED, removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::EXPIRED);

        self::assertSame(['kept.mkv'], $this->filenames($this->page(state: TrashLedgerState::InTrash)));
        self::assertSame(['gone.mkv'], $this->filenames($this->page(state: TrashLedgerState::Removed)));
        self::assertCount(2, $this->page(state: TrashLedgerState::All));
    }

    public function testTheSourceChipSeparatesUserDeletionsFromTaskReplacements(): void
    {
        $this->seed('deleted.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('folder.mkv', '2026-08-02 10:00:00', DeleteReason::FOLDER_TRASHED);
        $this->seed('rewritten.mkv', '2026-08-03 10:00:00', DeleteReason::PROCESSED);
        $this->seed('undone.mkv', '2026-08-04 10:00:00', DeleteReason::ROLLED_BACK);

        self::assertSame(
            ['folder.mkv', 'deleted.mkv'],
            $this->filenames($this->page(source: TrashLedgerSource::User)),
        );
        self::assertSame(
            ['undone.mkv', 'rewritten.mkv'],
            $this->filenames($this->page(source: TrashLedgerSource::Task)),
        );
        self::assertCount(4, $this->page(source: TrashLedgerSource::All));
    }

    /**
     * *All* adds no predicate at all rather than an IN over every reason it knows. A row
     * written by some future reason must not silently vanish from the unfiltered view.
     * "everything ever trashed" has to mean everything.
     */
    public function testTheUnfilteredViewIncludesAReasonNoChipClaims(): void
    {
        $this->seed('exotic.mkv', '2026-08-01 10:00:00', 'some_future_reason');

        self::assertSame(['exotic.mkv'], $this->filenames($this->page()));
        self::assertSame([], $this->page(source: TrashLedgerSource::User));
        self::assertSame([], $this->page(source: TrashLedgerSource::Task));
    }

    public function testSearchMatchesPartOfTheFilename(): void
    {
        $this->seed('Show - S01E01.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('Movie (2020).mkv', '2026-08-02 10:00:00', DeleteReason::TRASHED);

        self::assertSame(['Show - S01E01.mkv'], $this->filenames($this->page(search: 's01e')));
    }

    /**
     * The folder is searched too, because it is usually the half the reader remembers.
     * Someone hunting a vanished episode knows the show; the exact filename, with its
     * release group and codec tags, is the part nobody types from memory.
     */
    public function testSearchMatchesTheOriginalFolderToo(): void
    {
        $this->seed('a.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, filePath: '/library/Wild Kratts/S07/a.mkv');
        $this->seed('b.mkv', '2026-08-02 10:00:00', DeleteReason::TRASHED, filePath: '/library/Bluey/S01/b.mkv');

        self::assertSame(['a.mkv'], $this->filenames($this->page(search: 'wild kratts')));
    }

    /**
     * One search term, two columns, and the whole clause is parenthesized. So widening the
     * search must not also relax the chips beside it. Without the parentheses the OR binds
     * looser than the AND joining the filters, and every row whose path matched would come
     * back regardless of state or source.
     */
    public function testTheWidenedSearchStillObeysTheOtherFilters(): void
    {
        $this->seed('kept.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, filePath: '/library/Wild Kratts/kept.mkv');
        $this->seed('gone.mkv', '2026-08-02 10:00:00', DeleteReason::TRASHED, filePath: '/library/Wild Kratts/gone.mkv', removedAt: '2026-08-03 10:00:00', removedReason: TrashRemovalReason::EXPIRED);

        self::assertSame(
            ['kept.mkv'],
            $this->filenames($this->page(search: 'wild kratts', state: TrashLedgerState::InTrash)),
        );
    }

    /**
     * A filename legitimately containing `%` or `_` must not widen into a wildcard. Without
     * the ESCAPE clause, searching for "100_" would match every file with any character
     * where the underscore is. Which reads as "the search is broken", not as "the search
     * is a LIKE pattern".
     */
    public function testLikeWildcardsInTheSearchTermAreTakenLiterally(): void
    {
        $this->seed('Episode_01.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('EpisodeX01.mkv', '2026-08-02 10:00:00', DeleteReason::TRASHED);

        self::assertSame(['Episode_01.mkv'], $this->filenames($this->page(search: 'Episode_01')));
        self::assertSame([], $this->page(search: '%'));
    }

    public function testPagingWalksTheWholeLedgerWithoutRepeatingOrSkipping(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->seed('file' . $i . '.mkv', '2026-08-0' . $i . ' 10:00:00', DeleteReason::TRASHED);
        }

        $first = $this->filenames($this->page(limit: 2, offset: 0));
        $second = $this->filenames($this->page(limit: 2, offset: 2));
        $third = $this->filenames($this->page(limit: 2, offset: 4));

        self::assertSame(['file5.mkv', 'file4.mkv'], $first);
        self::assertSame(['file3.mkv', 'file2.mkv'], $second);
        self::assertSame(['file1.mkv'], $third);
    }

    /**
     * Rows sharing a `deleted_at`. A folder trashed in one operation writes the same
     * timestamp to every file in it. Must still page deterministically, or one of them
     * appears on both pages and another on neither.
     */
    public function testRowsSharingATimestampStillPageDeterministically(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->seed('same' . $i . '.mkv', '2026-08-01 10:00:00', DeleteReason::FOLDER_TRASHED);
        }

        $walked = array_merge(
            $this->filenames($this->page(limit: 2, offset: 0)),
            $this->filenames($this->page(limit: 2, offset: 2)),
        );

        self::assertSame(['same4.mkv', 'same3.mkv', 'same2.mkv', 'same1.mkv'], $walked);
    }

    /**
     * A restored row keeps its place in the list.
     *
     * The restore clears `media_files.deleted_at`, so ordering on that column alone sinks
     * every restored file to the bottom (SQLite sorts NULLs last under DESC) the instant it
     * is put back. The row the reader was just looking at vanishes from view. `deleted_at`
     * is when the copy left the trash, seconds after the trashing it undid, so it stands in
     * for the timestamp the restore erased.
     *
     * Found in the browser, immediately after restoring a row from this page.
     */
    public function testARestoredRowKeepsItsPlaceInTheOrdering(): void
    {
        $this->seed('older.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        // Trashed between the two, then restored. So its deleted_at is gone.
        $id = $this->seed('restored.mkv', '2026-08-03 10:00:00', DeleteReason::TRASHED, removedAt: '2026-08-03 10:05:00', removedReason: TrashRemovalReason::RESTORED);
        $this->db->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = ' . $id);
        $this->seed('newer.mkv', '2026-08-05 10:00:00', DeleteReason::TRASHED);

        self::assertSame(
            ['newer.mkv', 'restored.mkv', 'older.mkv'],
            $this->filenames($this->page()),
        );
    }

    public function testTheTotalCountsEveryMatchNotJustThePage(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->seed('file' . $i . '.mkv', '2026-08-0' . $i . ' 10:00:00', DeleteReason::TRASHED);
        }

        $result = $this->repository->page('', TrashLedgerState::All, TrashLedgerSource::All, 2, 0);
        self::assertTrue($result->isSuccess());
        /** @var array{rows: list<TrashLedgerEntry>, total: int} $payload */
        $payload = $result->getValue();

        self::assertCount(2, $payload['rows']);
        self::assertSame(5, $payload['total']);
    }

    public function testTheUnfilteredTotalIgnoresEveryChip(): void
    {
        $this->seed('a.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->seed('b.mkv', '2026-08-02 10:00:00', DeleteReason::PROCESSED);

        $result = $this->repository->totalCount();

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
    }

    public function testEmptyTrashSelectionUsesTheSameSearchAndSourceAsTheTable(): void
    {
        $matching = $this->seed('episode.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, filePath: '/library/Show/episode.mkv');
        $this->seed('task.mkv', '2026-08-02 10:00:00', DeleteReason::PROCESSED, filePath: '/library/Show/task.mkv');
        $this->seed('other.mkv', '2026-08-03 10:00:00', DeleteReason::TRASHED, filePath: '/library/Other/other.mkv');
        $this->seed('gone.mkv', '2026-08-04 10:00:00', DeleteReason::TRASHED, filePath: '/library/Show/gone.mkv', removedAt: '2026-08-05 10:00:00', removedReason: TrashRemovalReason::EXPIRED);

        $copies = $this->copies->activeCopies('Show', TrashLedgerSource::User);

        self::assertTrue($copies->isSuccess());
        self::assertCount(1, $copies->getValue());
        self::assertSame($matching, $copies->getValue()[0]['media_file_id']);
    }

    public function testManualRemovalKeepsTheLedgerHistory(): void
    {
        $id = $this->seed('episode.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);

        $mark = $this->copies->markCopyRemoved($id, TrashRemovalReason::EMPTIED);

        self::assertTrue($mark->isSuccess());
        self::assertSame([], $this->copies->activeCopies('', TrashLedgerSource::All)->getValue());
        self::assertSame(TrashRemovalReason::EMPTIED, $this->page()[0]->removedReason);
    }

    /**
     * Clean Up Tabularr Data pages through the copies still in the trash with no volume, from both
     * ledgers, and a recorded volume takes the row out of the list and onto the page's row.
     */
    public function testCopiesWithoutAVolumePageInKeyOrderAndARecordedVolumeSticks(): void
    {
        $one = $this->seed('one.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, trashedPath: '/trash/one.mkv');
        $two = $this->seed('two.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, trashedPath: '/trash/two.mkv');
        $this->seed('gone.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED, removedAt: '2026-08-02 10:00:00', removedReason: TrashRemovalReason::EXPIRED);
        $this->db->exec("INSERT INTO task_trash_copies (id, media_file_id, source_path, job_id, task_key, role, trash_path, created_at)
            VALUES (5, $one, '/library/one.mkv', 91, 'x', 'original', '/trash/copy.mkv', '2026-08-01 10:00:00')");

        $first = $this->copies->withoutVolume(2);
        $rest = $this->copies->withoutVolume(2, 'file', $one);
        self::assertTrue($first->isSuccess() && $rest->isSuccess());

        self::assertSame([['copy', 5], ['file', $one]], array_map(static fn(array $r): array => [$r['kind'], $r['row_id']], $first->getValue()));
        self::assertSame([['file', $two]], array_map(static fn(array $r): array => [$r['kind'], $r['row_id']], $rest->getValue()));

        self::assertSame(1, $this->copies->recordVolume('copy', 5, 'uuid:abc')->getValue());
        self::assertSame(1, $this->copies->recordVolume('file', $one, 'serial:6446e6ad')->getValue());
        self::assertSame(0, $this->copies->recordVolume('file', $one, 'serial:00000000')->getValue(), 'A recorded volume is never overwritten.');

        self::assertSame([$two], array_map(static fn(array $r): mixed => $r['row_id'], $this->copies->withoutVolume(10)->getValue()));
        $volumes = [];
        foreach ($this->page() as $entry) {
            $volumes[$entry->key()] = $entry->trashVolume;
        }
        self::assertSame('serial:6446e6ad', $volumes['file:' . $one]);
        self::assertSame('uuid:abc', $volumes['copy:5']);
        $active = [];
        foreach ($this->copies->activeCopies('', TrashLedgerSource::All)->getValue() as $row) {
            $active[Cast::toString($row['kind']) . ':' . Cast::toInt($row['row_id'])] = $row['trash_volume'];
        }
        ksort($active);
        self::assertSame(['copy:5' => 'uuid:abc', 'file:' . $one => 'serial:6446e6ad', 'file:' . $two => null], $active);
    }

    /**
     * The legacy backfill's shape, as the page reads it: `deleted_at` is a floor, so the
     * entry must refuse to call it a removal date.
     */
    public function testALegacyBackfilledRowOffersNoRemovalDate(): void
    {
        $this->seed('legacy.mkv', '2026-01-01 10:00:00', DeleteReason::PROCESSED, trashedPath: '', removedAt: '2026-01-01 10:00:00', removedReason: TrashRemovalReason::UNKNOWN);

        $rows = $this->page();

        self::assertCount(1, $rows);
        self::assertFalse($rows[0]->isInTrash());
        self::assertFalse($rows[0]->hasRealRemovalDate());
        self::assertSame('', $rows[0]->trashedPath);
    }

    /**
     * The row carries the run whose log covers the trashing, so Settings to Trash can
     * offer the same View log button the task monitor draws.
     */
    public function testARowCarriesTheJobWhoseLogCoversTheTrashing(): void
    {
        $id = $this->seed('rewritten.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $historyId = $this->seedJobFile($id, jobId: 91, trashFiles: '["x.mkv"]', rawOutput: 'moved to trash');

        $rows = $this->page();

        self::assertTrue($rows[0]->hasTaskLog());
        self::assertSame(91, $rows[0]->logJobId);
        self::assertSame($historyId, $rows[0]->logFileHistoryId);
    }

    public function testReplacementTaskComesFromTheSuccessorEventAndItsJob(): void
    {
        $id = $this->seed('rewritten.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $this->db->exec("INSERT INTO jobs (id, task_key) VALUES (91, '" . TaskKeys::of(ConvertToMp4::class) . "')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, created_at)
            VALUES ($id, 400, 91, 'index', '2026-08-01 10:00:00')");

        self::assertSame(TaskKeys::of(ConvertToMp4::class), $this->page()[0]->changeTaskKey);
        self::assertCount(1, $this->page(taskKey: TaskKeys::of(ConvertToMp4::class)));
        self::assertSame([], $this->page(taskKey: TaskKeys::of(CleanSubtitleFiles::class)));
        self::assertCount(1, $this->copies->activeCopies('', TrashLedgerSource::All, TaskKeys::of(ConvertToMp4::class))->getValue());
    }

    public function testSplitTaskComesFromTheEventThatRecordedTheTrashMove(): void
    {
        $id = $this->seed('combined.mkv', '2026-08-01 10:00:00', DeleteReason::TRASHED);
        $this->db->exec("INSERT INTO jobs (id, task_key) VALUES (92, '" . TaskKeys::of(SplitMultiEpisodeFile::class) . "')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, job_id, task_key, details_json, created_at)
            VALUES ($id, 92, 'index', '{\"trash_files\":[\"combined.mkv\"]}', '2026-08-01 10:00:00')");

        self::assertSame(TaskKeys::of(SplitMultiEpisodeFile::class), $this->page()[0]->changeTaskKey);
        self::assertCount(1, $this->page(taskKey: TaskKeys::of(SplitMultiEpisodeFile::class)));
    }

    /**
     * A run that kept no per-file log offers no button, rather than a button that opens
     * an empty modal.
     */
    public function testARowWhoseRunKeptNoLogOffersNone(): void
    {
        $id = $this->seed('quiet.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $this->seedJobFile($id, jobId: 91, trashFiles: '["x.mkv"]', rawOutput: '');

        self::assertFalse($this->page()[0]->hasTaskLog());
    }

    /**
     * The run that TRASHED it, not merely the last one to touch it.
     *
     * A restore writes its own `job_files` row minutes later, and it is the newer one.
     * so "latest with a log" would routinely open the log of the undo instead of the log
     * of the deletion the reader came here to understand. The trashing run's event, which
     * lists the copies it kept, is what tells the two apart.
     */
    public function testTheTrashingRunWinsOverALaterRunThatTouchedTheSameFile(): void
    {
        $id = $this->seed('restored.mkv', '2026-08-01 10:00:00', DeleteReason::PROCESSED);
        $trashing = $this->seedJobFile($id, jobId: 91, trashFiles: '["x.mkv"]', rawOutput: 'moved to trash');
        $this->seedJobFile($id, jobId: 92, trashFiles: null, rawOutput: 'put it back');

        $rows = $this->page();

        self::assertSame(91, $rows[0]->logJobId);
        self::assertSame($trashing, $rows[0]->logFileHistoryId);
    }

    // Fixture plumbing

    /** @return list<TrashLedgerEntry> */
    private function page(
        string $search = '',
        TrashLedgerState $state = TrashLedgerState::All,
        TrashLedgerSource $source = TrashLedgerSource::All,
        int $limit = 50,
        int $offset = 0,
        string $taskKey = '',
    ): array {
        $result = $this->repository->page($search, $state, $source, $limit, $offset, $taskKey);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{rows: list<TrashLedgerEntry>, total: int} $payload */
        $payload = $result->getValue();

        return $payload['rows'];
    }

    /**
     * @param list<TrashLedgerEntry> $rows
     * @return list<string>
     */
    private function filenames(array $rows): array
    {
        return array_map(static fn(TrashLedgerEntry $entry): string => $entry->filename, $rows);
    }

    private function seed(
        string $filename,
        string $deletedAt,
        string $deletedReason,
        string $trashedPath = '/trash/x.mkv',
        ?string $removedAt = null,
        ?string $removedReason = null,
        ?string $filePath = null,
    ): int {
        $id = $this->insertFile($filename, $deletedAt, $deletedReason, $filePath);

        $stmt = $this->db->prepare(
            'INSERT INTO media_file_trash_entries (media_file_id, trashed_path, deleted_at, deleted_reason)
             VALUES (:id, :p, :ra, :rr)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':p', $trashedPath, SQLITE3_TEXT);
        $stmt->bindValue(':ra', $removedAt, $removedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':rr', $removedReason, $removedReason === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();

        return $id;
    }

    /**
     * One `runtime.job_files` row, a run's record of what it did to this file, and, when the
     * run kept trash copies, the change event that lists them.
     */
    private function seedJobFile(int $mediaFileId, int $jobId, ?string $trashFiles, string $rawOutput): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO runtime.job_files (job_id, media_file_id, raw_output) VALUES (:job, :file, :raw)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':job', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':file', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':raw', $rawOutput, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();
        $id = (int) $this->db->lastInsertRowID();
        if ($trashFiles !== null) {
            $event = $this->db->prepare(
                "INSERT INTO media_file_events (media_file_id, job_id, task_key, details_json, created_at)
                 VALUES (:file, :job, 'task', :details, '2026-08-01 10:00:00')",
            );
            self::assertNotFalse($event);
            $event->bindValue(':file', $mediaFileId, SQLITE3_INTEGER);
            $event->bindValue(':job', $jobId, SQLITE3_INTEGER);
            $event->bindValue(':details', '{"trash_files":' . $trashFiles . '}', SQLITE3_TEXT);
            self::assertNotFalse($event->execute());
            $event->close();
        }

        return $id;
    }

    private function insertFile(string $filename, string $deletedAt, string $deletedReason, ?string $filePath = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (file_path, filename, file_extension, file_size, deleted_at, deleted_reason)
             VALUES (:path, :name, :extension, 1024, :d, :r)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $filePath ?? '/library/Show/' . $filename, SQLITE3_TEXT);
        $stmt->bindValue(':name', $filename, SQLITE3_TEXT);
        $stmt->bindValue(':extension', pathinfo($filename, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':d', $deletedAt, SQLITE3_TEXT);
        $stmt->bindValue(':r', $deletedReason, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $stmt->close();

        return (int) $this->db->lastInsertRowID();
    }
}
