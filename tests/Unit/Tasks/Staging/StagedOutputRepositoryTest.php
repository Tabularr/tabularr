<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputProbe;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedProbeTrack;
use App\Tasks\Staging\WaitingRowsFilter;
use App\Tasks\Staging\WaitingRowsOrder;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;

/**
 * The `staged_outputs` table against real SQLite: a staged row, the per-task skip set and
 * the held temp paths both sweepers read.
 */
final class StagedOutputRepositoryTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(V83StagedOutputs::ddl());
        // V84's column and V133's rename, as CurrentSchema has them.
        $this->db->exec('ALTER TABLE staged_outputs ADD COLUMN review_reason TEXT');
        $this->db->exec('ALTER TABLE staged_outputs RENAME COLUMN task_id TO task_key');
        $this->db->exec('CREATE TABLE task_processed_files (
            task_key TEXT NOT NULL, media_file_id INTEGER NOT NULL, status TEXT NOT NULL, job_id INTEGER,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (task_key, media_file_id))');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, deleted_at TEXT)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testMalformedFilesAreSkippedAndPartsDoNotReplaceTheOriginal(): void
    {
        self::assertNull(StagedFile::fromArray(['temp_path' => '', 'role' => 'part']));
        self::assertNull(StagedFile::fromArray(['temp_path' => '/temp', 'role' => 'unknown']));
        $part = new StagedFile('/temp', '/final', StagedFileRole::Part);
        self::assertSame([], StagedOutput::filesFromJson('[null,"bad",{}]', $jsonProblem));
        self::assertEquals([$part], StagedOutput::filesFromJson('[null,' . json_encode($part->toArray()) . ']', $jsonProblem));
        self::assertFalse((new StagedOutput(1, 2, 'split', 3, '/source', 4, 5, [$part], 6, '2026-01-01'))->replaces());
    }

    public function testBeingAcceptedReturnsATrueSetWithoutInvalidIds(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0)');
        StoredRuns::open($this->db);
        $acceptStaged = TaskKeys::of(AcceptStagedOutput::class);
        $this->db->exec("INSERT INTO stored_runs (id, task_key, status, plan_json) VALUES (1, '{$acceptStaged}', 'running', '{\"entries\":[{\"staged_id\":0},{\"staged_id\":4},{\"staged_id\":4}]}')");
        $ids = $this->repository()->idsBeingAccepted();

        self::assertTrue($ids->isSuccess());
        self::assertSame([4 => true], $ids->getValue());
    }

    public function testAStagedRowRoundTripsItsFilesAndReport(): void
    {
        $probe = new StagedOutputProbe(
            'Matroska',
            1351.5,
            [new StagedProbeTrack(format: 'HEVC', width: 1920, height: 1080)],
            [new StagedProbeTrack(format: 'E-AC-3', language: 'en', title: 'Surround', channels: 6, default: true)],
            [new StagedProbeTrack(format: 'UTF-8', language: 'de', forced: true)],
        );
        $files = [
            new StagedFile('/tv/Show/.tmp/Show.S01E01.a1b2c3d4.mkv', '/tv/Show/Show.S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1351.5, $probe),
            new StagedFile('/tv/Show/.tmp/Show.S01E02.a1b2c3d4.mkv', '/tv/Show/Show.S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 1351.0, 1349.0, addedSubtitles: [2], embeddedFiles: [new EmbeddedSidecar('/tv/Show/Show.S01E02.de.srt', 'de', 412, 'c0ffee', true)]),
        ];

        $staged = $this->repository()->stage(12, TaskKeys::of(SplitMultiEpisodeFile::class), 40, '/tv/Show/Show.S01E01-E02.mkv', 900, 1_700_000_000, $files, FileReport::summary('Split into 2 parts'), 850);

        self::assertTrue($staged->isSuccess(), $staged->getMessage());
        self::assertGreaterThan(0, $staged->getValue());

        $row = $this->db->querySingle('SELECT * FROM staged_outputs', true);
        self::assertIsArray($row);
        /** @var array<string, mixed> $row */
        $output = self::assertSucceeded(StagedOutput::fromRow($row));
        self::assertSame($staged->getValue(), $output->id);
        self::assertSame(12, $output->jobId);
        self::assertSame(TaskKeys::of(SplitMultiEpisodeFile::class), $output->taskKey);
        self::assertSame(40, $output->mediaFileId);
        self::assertSame(900, $output->sourceSize);
        self::assertSame(1_700_000_000, $output->sourceMtime);
        self::assertSame(850, $output->bytes);
        self::assertEquals($files, $output->files);
        self::assertSame('Split into 2 parts', $output->report?->summary);
    }

    public function testAnInPlaceSubtitleRoundTripsAsAReplacement(): void
    {
        $files = [new StagedFile('/tv/.tmp/Episode.fixed.srt', '/tv/Episode.srt', StagedFileRole::InPlace)];
        $staged = $this->repository()->stage(12, TaskKeys::of(FixSubtitleFiles::class), 40, '/tv/Episode.srt', 100, 1, $files, null, 110);

        self::assertTrue($staged->isSuccess(), $staged->getMessage());
        $found = $this->repository()->find($staged->getValue());
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $output = $found->getValue();
        self::assertInstanceOf(StagedOutput::class, $output);
        self::assertTrue($output->replaces());
        self::assertEquals($files, $output->files);
    }

    public function testAnUnsureOutputKeepsItsReasonAndASureOneHasNone(): void
    {
        $repository = $this->repository();
        $reason = 'No black screen near 22:31, so the cut is at the chapter mark at 22:40. Play from the cut to check where episode 2 starts.';
        $unsure = $repository->stage(12, TaskKeys::of(SplitMultiEpisodeFile::class), 40, '/tv/a.mkv', 1, 1, [], null, 1, $reason)->getValue();
        $sure = $repository->stage(12, TaskKeys::of(SplitMultiEpisodeFile::class), 41, '/tv/b.mkv', 1, 1, [], null, 1)->getValue();

        self::assertSame($reason, $repository->find($unsure)->getValue()?->reviewReason);
        self::assertNull($repository->find($sure)->getValue()?->reviewReason);
    }

    public function testASecondStagingOfTheSameFileByTheSameTaskIsRefused(): void
    {
        $repository = $this->repository();
        self::assertTrue($this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40)->isSuccess());

        self::assertTrue($this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40)->isFailure());
        self::assertTrue($this->stageOne($repository, TaskKeys::of(ConvertToMkv::class), 40)->isSuccess(), 'another task holds its own output');
    }

    public function testTheSkipSetHoldsOnlyThatTasksFiles(): void
    {
        $repository = $this->repository();
        self::assertTrue($this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40)->isSuccess());
        self::assertTrue($this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 41)->isSuccess());
        self::assertTrue($this->stageOne($repository, TaskKeys::of(ConvertToMkv::class), 42)->isSuccess());

        $set = $repository->stagedFileIdsForTask(TaskKeys::of(SplitMultiEpisodeFile::class));

        self::assertTrue($set->isSuccess());
        self::assertSame([40 => true, 41 => true], $set->getValue());
    }

    /** Every waiting output is listed under its original, so one read serves a run of a task that changes files. */
    public function testTheTasksWaitingForEachOriginalAreReadInOneList(): void
    {
        $repository = $this->repository();
        $split = TaskKeys::of(SplitMultiEpisodeFile::class);
        $mkv = TaskKeys::of(ConvertToMkv::class);
        self::assertTrue($this->stageOne($repository, $split, 40)->isSuccess());
        self::assertTrue($this->stageOne($repository, $mkv, 40)->isSuccess());
        self::assertTrue($this->stageOne($repository, $mkv, 41)->isSuccess());

        $keys = $repository->stagedTaskKeysByFile();

        self::assertTrue($keys->isSuccess());
        $expected = [$split, $mkv];
        sort($expected);
        self::assertSame([40 => $expected, 41 => [$mkv]], $keys->getValue());
    }

    /** A restore finds the tasks whose output waits for the original at its path, as the disk matches a path. */
    public function testTheTasksWaitingAtAPathAreFoundByThePath(): void
    {
        $repository = $this->repository();
        self::assertTrue($this->stageOne($repository, TaskKeys::of(ConvertToMkv::class), 40)->isSuccess());

        self::assertSame([TaskKeys::of(ConvertToMkv::class)], $repository->taskKeysWaitingAt('/tv/source.mkv')->getValue());
        self::assertSame([], $repository->taskKeysWaitingAt('/tv/other.mkv')->getValue());
        self::assertTrue($repository->mayWaitAt('/tv/source.mkv', TaskKeys::of(ConvertToMkv::class)));
        self::assertTrue($repository->mayWaitAt('/tv/source.mkv', ''), 'A run whose row is gone names no task, so any waiting output counts.');
        self::assertFalse($repository->mayWaitAt('/tv/source.mkv', 'another'));
        self::assertFalse($repository->mayWaitAt('/tv/other.mkv', ''));

        $unread = $this->createPartialMock(StagedOutputRepository::class, ['taskKeysWaitingAt']);
        $unread->expects($this->once())->method('taskKeysWaitingAt')->willReturn(\App\Core\Models\Result::databaseFailure('refused'));
        self::assertTrue($unread->mayWaitAt('/tv/other.mkv', 'another'), 'An output that cannot be ruled out keeps the copies it needs.');
    }

    /** A run finds its own task's rows at a path, whichever file row each waits for, and no other task's. */
    public function testATasksRowsAtAPathAreFoundByThePath(): void
    {
        $repository = $this->repository();
        $mkv = TaskKeys::of(ConvertToMkv::class);
        self::assertTrue($this->stageOne($repository, $mkv, 40)->isSuccess());
        self::assertTrue($this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40)->isSuccess());

        $rows = $repository->findWaitingAt($mkv, '/tv/source.mkv');

        self::assertTrue($rows->isSuccess(), $rows->getMessage());
        self::assertSame([[$mkv, 40]], array_map(static fn(StagedOutput $row): array => [$row->taskKey, $row->mediaFileId], $rows->getValue()));
        self::assertSame([], $repository->findWaitingAt($mkv, '/tv/other.mkv')->getValue());
    }

    public function testHeldPathKeysNameEveryStagedTempPathOnDisk(): void
    {
        $repository = $this->repository();
        self::assertTrue($this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40, ['/tv/A/.tmp/a1.mkv', '/tv/A/.tmp/a2.mkv'])->isSuccess());
        self::assertTrue($this->stageOne($repository, TaskKeys::of(ConvertToMkv::class), 41, ['/tv/B/.tmp/b.mkv'])->isSuccess());

        $held = $repository->heldPathKeys();

        self::assertTrue($held->isSuccess());
        self::assertSame([
            PathNormalizer::onDiskKey('/tv/A/.tmp/a1.mkv') => true,
            PathNormalizer::onDiskKey('/tv/A/.tmp/a2.mkv') => true,
            PathNormalizer::onDiskKey('/tv/B/.tmp/b.mkv')  => true,
        ], $held->getValue());
    }

    /** An archive entry names the original's live path, which no sweeper looks at. */
    public function testAnArchiveEntryIsNotAHeldTemp(): void
    {
        $repository = $this->repository();
        $files = [
            new StagedFile('/tv/A/.tmp/a1.mkv', '/tv/A/a1.mkv', StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 1300.0),
            new StagedFile('/tv/A/a.mkv', '/trash/A/a.mkv', StagedFileRole::Archive, OutputKind::Trash),
        ];
        self::assertTrue($repository->stage(1, TaskKeys::of(SplitMultiEpisodeFile::class), 40, '/tv/A/a.mkv', 10, 20, $files, null, 5)->isSuccess());

        $held = $repository->heldPathKeys();

        self::assertTrue($held->isSuccess());
        self::assertSame([PathNormalizer::onDiskKey('/tv/A/.tmp/a1.mkv') => true], $held->getValue());
    }

    /** The row of one task for one file is found by the two, and another task's row is not. */
    public function testTheRowOfATaskForAFileIsFoundByTheTwo(): void
    {
        $repository = $this->repository();
        $split = $this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40)->getValue();
        self::assertTrue($this->stageOne($repository, TaskKeys::of(ConvertToMkv::class), 41)->isSuccess());

        self::assertSame($split, $repository->findWaitingFor(TaskKeys::of(SplitMultiEpisodeFile::class), 40)->getValue()?->id);
        self::assertNull($repository->findWaitingFor(TaskKeys::of(SplitMultiEpisodeFile::class), 41)->getValue());
        self::assertNull($repository->findWaitingFor(TaskKeys::of(ConvertToMkv::class), 40)->getValue());
    }

    public function testRowsAreFoundByIdAndADeletedRowIsGone(): void
    {
        $repository = $this->repository();
        $first = $this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 40)->getValue();
        $second = $this->stageOne($repository, TaskKeys::of(SplitMultiEpisodeFile::class), 41)->getValue();

        self::assertSame(40, $repository->find($first)->getValue()?->mediaFileId);
        self::assertSame([$first, $second], array_map(
            static fn(StagedOutput $row): int => $row->id,
            $repository->findMany([$second, $first, 999])->getValue(),
        ));

        self::assertSame(1, $repository->delete($first)->getValue());
        self::assertNull($repository->find($first)->getValue());
        self::assertSame(0, $repository->delete($first)->getValue(), 'a second decision finds nothing to remove');
    }

    /**
     * A rejection replaces the file's processed memory for that task alone, and Allow again
     * lifts only a rejection, never a processed row.
     */
    public function testARejectionIsRememberedPerTaskUntilAllowedAgain(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path) VALUES (40, '/tv/a.mkv'), (41, '/tv/b.mkv')");
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES ('" . TaskKeys::of(SplitMultiEpisodeFile::class) . "', 40, 'evaluated'), ('" . TaskKeys::of(ConvertToMkv::class) . "', 41, 'evaluated')");
        $repository = $this->repository();

        self::assertSame(1, $repository->recordRejection(TaskKeys::of(SplitMultiEpisodeFile::class), 40, 12)->getValue());

        $rejections = $repository->rejectionsForTask(TaskKeys::of(SplitMultiEpisodeFile::class))->getValue();
        self::assertSame([40], array_keys($rejections));
        self::assertSame([], $repository->rejectionsForTask(TaskKeys::of(ConvertToMkv::class))->getValue());
        self::assertSame(0, $repository->allowAgain(TaskKeys::of(ConvertToMkv::class), 41)->getValue(), 'a processed row is not a rejection');

        self::assertSame(1, $repository->allowAgain(TaskKeys::of(SplitMultiEpisodeFile::class), 40)->getValue());
        self::assertSame([], $repository->rejectionsForTask(TaskKeys::of(SplitMultiEpisodeFile::class))->getValue());
    }

    /**
     * The runs whose row a lifted skip changes are the runs of that task whose row of the file says
     * its output was rejected: not another task's run, not a run of the task that only passed over
     * the file, and each run once.
     */
    public function testTheRunsThatRejectedAFileAreItsTasksRunsWhoseRowWasRejected(): void
    {
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->db->exec('CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, job_id INTEGER NOT NULL, media_file_id INTEGER, effect TEXT)');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT)');
        $this->db->exec("INSERT INTO jobs (id, task_key) VALUES (12, 'split'), (13, 'split'), (14, 'split'), (15, 'join')");
        $this->db->exec("INSERT INTO runtime.job_files (job_id, media_file_id, effect) VALUES
            (12, 40, 'rejected'), (12, 40, 'rejected'), (13, 40, 'rejected'), (14, 40, NULL), (15, 40, 'rejected'), (13, 41, 'rejected')");

        self::assertSame([12, 13], self::assertSucceeded($this->repository()->runsThatRejected('split', 40)));
        self::assertSame([], self::assertSucceeded($this->repository()->runsThatRejected('split', 42)));
    }

    /**
     * An accepted replacement writes the processed row the staging task's live run would
     * have, which replaces a rejection and which the processed memory counts.
     */
    public function testAnAcceptedReplacementIsRememberedAsProcessedForItsTask(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path) VALUES (40, '/tv/a.mkv')");
        $repository = $this->repository();
        self::assertTrue($repository->recordRejection(TaskKeys::of(ConvertToMkv::class), 40, 11)->isSuccess());

        self::assertSame(1, $repository->recordAccepted(TaskKeys::of(ConvertToMkv::class), 40, 12)->getValue());

        $row = $this->db->querySingle("SELECT status, job_id FROM task_processed_files WHERE task_key = '" . TaskKeys::of(ConvertToMkv::class) . "' AND media_file_id = 40", true);
        self::assertSame(['status' => 'evaluated', 'job_id' => 12], $row);
        self::assertSame([], $repository->rejectionsForTask(TaskKeys::of(ConvertToMkv::class))->getValue());
    }

    /**
     * A staged row outlives a library purge of its original's file row, and its decision then
     * writes no marker, because the marker would name a file that no longer exists.
     */
    public function testADecisionOnAPurgedFileWritesNoMarker(): void
    {
        $repository = $this->repository();

        self::assertSame(0, $repository->recordRejection(TaskKeys::of(ConvertToMkv::class), 40, 11)->getValue());
        self::assertSame(0, $repository->recordAccepted(TaskKeys::of(ConvertToMkv::class), 40, 11)->getValue());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'));
    }

    /** The count covers the files chosen by id and the live files under a chosen folder. */
    public function testTheRejectionCountCoversChosenFilesAndFolders(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, deleted_at) VALUES
            (40, '/tv/Show/Season 01/a.mkv', NULL), (41, '/tv/Show/Season 01/b.mkv', NULL),
            (42, '/tv/Show/Season 01/c.mkv', '2026-09-01'), (43, '/tv/Show/Season 010/d.mkv', NULL),
            (44, '/tv/Other/e.mkv', NULL)");
        $repository = $this->repository();
        foreach ([40, 41, 42, 43, 44] as $id) {
            self::assertTrue($repository->recordRejection(TaskKeys::of(SplitMultiEpisodeFile::class), $id, 12)->isSuccess());
        }
        self::assertTrue($repository->recordRejection(TaskKeys::of(ConvertToMkv::class), 44, 12)->isSuccess());

        self::assertSame(3, $repository->countRejections(TaskKeys::of(SplitMultiEpisodeFile::class), [44], ['/tv/Show/Season 01/'])->getValue());
        self::assertSame(1, $repository->countRejections(TaskKeys::of(ConvertToMkv::class), [44, 40], [])->getValue());
        self::assertSame(0, $repository->countRejections(TaskKeys::of(SplitMultiEpisodeFile::class), [], [])->getValue());
    }

    /** A run's count and the table's size are read from the rows, never from the disk. */
    public function testCountsByRunAndTheTotalSizeComeFromTheRows(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0)');
        StoredRuns::open($this->db);
        $repository = $this->repository();
        foreach ([[12, 40], [12, 41], [13, 42]] as [$jobId, $mediaFileId]) {
            self::assertTrue($repository->stage($jobId, TaskKeys::of(SplitMultiEpisodeFile::class), $mediaFileId, '/tv/a.mkv', 1, 1, [], null, 100)->isSuccess());
        }

        self::assertSame([12 => 2, 13 => 1], $repository->countsByJob([12, 13, 14])->getValue());
        self::assertSame([], $repository->countsByJob([])->getValue());
        self::assertSame(300, $repository->totalBytes()->getValue());
        self::assertSame(3, $repository->countWaiting()->getValue());
    }

    /**
     * A row a run records before it installs its own output is that install going on, so while
     * the run works it is named as being installed and the top bar's count leaves it out. Once
     * the run has ended, the row is a stopped install that waits like any other.
     */
    public function testARowWhoseOwnRunIsInstallingItIsNotCountedAsWaiting(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0)');
        StoredRuns::open($this->db);
        $split = TaskKeys::of(SplitMultiEpisodeFile::class);
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (12, '{$split}', 'running'), (13, '{$split}', 'completed'), (14, '{$split}', 'running')");
        $repository = $this->repository();
        self::assertSame(1, $repository->stage(12, $split, 40, '/tv/a.mkv', 1, 1, [], null, 100, StagedOutputRepository::INSTALL_UNFINISHED)->getValue());
        self::assertSame(2, $repository->stage(13, $split, 41, '/tv/b.mkv', 1, 1, [], null, 100, StagedOutputRepository::INSTALL_UNFINISHED)->getValue());
        self::assertSame(3, $repository->stage(14, $split, 42, '/tv/c.mkv', 1, 1, [], null, 100, 'The cut is unsure.')->getValue());

        self::assertSame([1 => true], $repository->idsBeingInstalled()->getValue());
        self::assertSame(2, $repository->countWaiting()->getValue(), 'the row its running run is installing is not waiting');

        $this->db->exec("UPDATE jobs SET status = 'canceled' WHERE id = 12");
        self::assertSame([], $repository->idsBeingInstalled()->getValue());
        self::assertSame(3, $repository->countWaiting()->getValue(), 'a stopped install waits for Accept or Reject');
    }

    /**
     * The top bar, the page's totals, chips, and menu of runs, the history's count of a run, and
     * the size warning all count the same rows: every row that waits for a decision, with or
     * without a reason to look at it, while its run works and after it. Only a row its own run is
     * putting in place is left out of them all, because it waits for nobody until that run ends.
     */
    public function testEveryReadCountsTheSameWaitingRowsWhileTheirRunWorksAndAfterIt(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT, plan_json TEXT)');
        $split = TaskKeys::of(SplitMultiEpisodeFile::class);
        $convert = TaskKeys::of(ConvertToMkv::class);
        $this->db->exec("INSERT INTO jobs VALUES (12, '{$split}', 'running', NULL), (13, '{$convert}', 'completed', NULL), (14, '{$convert}', 'cancel_requested', NULL)");
        $repository = $this->repository();
        $bytes = 1;
        foreach ([
            [12, $split, null], [12, $split, 'The cut is unsure.'], [12, $split, StagedOutputRepository::INSTALL_UNFINISHED],
            [13, $convert, null], [13, $convert, 'A subtitle was left out.'], [13, $convert, StagedOutputRepository::INSTALL_UNFINISHED],
            [14, $convert, StagedOutputRepository::INSTALL_UNFINISHED],
        ] as $at => [$job, $task, $reason]) {
            $file = '/tv/' . $at . '.mkv';
            self::assertSucceeded($repository->stage($job, $task, 40 + $at, $file, 1000, 1, [new StagedFile('/tv/.tmp/' . $at . '.mkv', $file, StagedFileRole::Replacement)], null, $bytes, $reason));
            $bytes *= 10;
        }
        $counted = static function () use ($repository): array {
            $summary = self::assertSucceeded($repository->waitingSummary(self::assertSucceeded($repository->idsBeingInstalled())));

            return [
                'top bar' => self::assertSucceeded($repository->countWaiting()),
                'page' => $summary->count,
                'needs a look' => $summary->needsLook,
                'originals' => $summary->originalBytes,
                'outputs' => $summary->outputBytes,
                'chips' => array_column($summary->tasks, 'count', 'taskKey'),
                'menu of runs' => array_column($summary->runs, 'count', 'jobId'),
                'history' => self::assertSucceeded($repository->countsByJob([12, 13, 14])),
                'size warning' => self::assertSucceeded($repository->totalBytes()),
            ];
        };

        self::assertEquals([
            'top bar' => 5, 'page' => 5, 'needs a look' => 3, 'originals' => 5000, 'outputs' => 111_011,
            'chips' => [$split => 2, $convert => 3], 'menu of runs' => [12 => 2, 13 => 3], 'history' => [12 => 2, 13 => 3], 'size warning' => 111_011,
        ], $counted(), 'while runs 12 and 14 work, the two rows they are putting in place wait for nobody');

        $this->db->exec("UPDATE jobs SET status = 'canceled' WHERE id IN (12, 14)");
        self::assertEquals([
            'top bar' => 7, 'page' => 7, 'needs a look' => 5, 'originals' => 7000, 'outputs' => 1_111_111,
            'chips' => [$split => 3, $convert => 4], 'menu of runs' => [12 => 3, 13 => 3, 14 => 1], 'history' => [12 => 3, 13 => 3, 14 => 1], 'size warning' => 1_111_111,
        ], $counted(), 'an install whose run ended waits for Accept or Reject like any other row');
    }

    /**
     * Thousands of random sets of rows, each counted a second time by a plain loop over its rows. The
     * rows have no reason, the reason of an unfinished install, or a reason that only resembles it,
     * and come from runs in every state a run can have and from a run that is gone.
     */
    public function testEveryCountEqualsAPlainCountOfRandomRows(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT)');
        $repository = $this->repository();
        $tasks = [TaskKeys::of(SplitMultiEpisodeFile::class), TaskKeys::of(ConvertToMkv::class), TaskKeys::of(FixSubtitleFiles::class)];
        $statuses = array_map(static fn(JobLifecycle $status): string => $status->value, JobLifecycle::cases());
        $installing = StagedOutputRepository::INSTALL_UNFINISHED;
        $reasons = [null, null, $installing, $installing, 'The cut is unsure.', '', $installing . ' ', lcfirst($installing)];
        $random = new Randomizer(new Mt19937(841));
        $at = static fn(array $from): int => $random->getInt(0, count($from) - 1);
        $taskOf = [];
        $insert = $this->db->prepare('INSERT INTO staged_outputs (id, job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, bytes, staged_at, review_reason)
            VALUES (:id, :job, :task, :id, :path, :size, 1, :files, :bytes, :at, :reason)');
        self::assertNotFalse($insert);

        for ($set = 0; $set < 2500; $set++) {
            $this->db->exec('BEGIN');
            $this->db->exec('DELETE FROM staged_outputs');
            $this->db->exec('DELETE FROM jobs');
            $runs = [];
            foreach (range(1, $random->getInt(1, 5)) as $job) {
                // Run 5 has no row of its own, as a run whose record is gone.
                $taskOf[$job] = $tasks[$at($tasks)];
                $runs[$job] = $job === 5 ? null : $statuses[$at($statuses)];
                if ($runs[$job] !== null) {
                    $this->db->exec("INSERT INTO jobs VALUES ({$job}, '{$taskOf[$job]}', '{$runs[$job]}')");
                }
            }
            $expected = ['waiting' => 0, 'look' => 0, 'bytes' => 0, 'tasks' => [], 'runs' => [], 'installing' => []];
            $rows = $random->getInt(0, 12);
            for ($id = 1; $id <= $rows; $id++) {
                $job = $random->getInt(1, count($runs));
                $task = $taskOf[$job] ?? '';
                $reason = $reasons[$at($reasons)];
                $bytes = $random->getInt(0, 5_000_000_000);
                $path = '/tv/' . $id . '.mkv';
                foreach ([':id' => $id, ':job' => $job, ':task' => $task, ':path' => $path, ':size' => 1000, ':bytes' => $bytes,
                    ':files' => StagedOutput::filesToJson([new StagedFile('/tv/.tmp/' . $id . '.mkv', $path, StagedFileRole::Replacement)]),
                    ':at' => '2026-12-20 10:00:0' . $random->getInt(0, 9), ':reason' => $reason] as $name => $value) {
                    $insert->bindValue($name, $value);
                }
                $insert->execute();
                $insert->reset();
                if ($reason === $installing && in_array($runs[$job] ?? null, ['queued', 'starting', 'running', 'cancel_requested'], true)) {
                    $expected['installing'][$id] = true;
                    continue;
                }
                $expected['waiting']++;
                $expected['look'] += $reason === null ? 0 : 1;
                $expected['bytes'] += $bytes;
                $expected['tasks'][$task] = ($expected['tasks'][$task] ?? 0) + 1;
                $expected['runs'][$job] = ($expected['runs'][$job] ?? 0) + 1;
            }
            $this->db->exec('COMMIT');

            $label = 'set ' . $set;
            foreach (array_keys($runs) as $job) {
                self::assertSame(
                    $this->db->querySingle("SELECT COUNT(*) FROM staged_outputs WHERE job_id = {$job} AND review_reason = '{$installing}'") > 0,
                    self::assertSucceeded($repository->anyInstallLeftBy([$job])),
                    $label,
                );
            }
            $being = self::assertSucceeded($repository->idsBeingInstalled());
            $summary = self::assertSucceeded($repository->waitingSummary($being));
            $page = static fn(WaitingRowsFilter $filter): int => self::assertSucceeded($repository->waitingPage($filter, WaitingRowsOrder::Date, true, 1, 25, $being))['total'];
            $all = self::assertSucceeded($repository->waitingPage(new WaitingRowsFilter(), WaitingRowsOrder::Date, true, 1, 25, $being));
            self::assertCount($expected['waiting'], $all['rows'], $label);
            self::assertEqualsCanonicalizing(array_keys($expected['installing']), array_map(static fn(StagedOutput $row): int => $row->id, $all['installing']), $label);
            $chips = array_column($summary->tasks, 'count', 'taskKey');
            $menu = array_column($summary->runs, 'count', 'jobId');
            self::assertEquals($expected['installing'], $being, $label);
            self::assertSame($expected['waiting'], self::assertSucceeded($repository->countWaiting()), $label);
            self::assertSame([$expected['waiting'], $expected['look'], $expected['bytes']], [$summary->count, $summary->needsLook, $summary->outputBytes + $summary->addedBytes], $label);
            self::assertEquals($expected['tasks'], $chips, $label);
            self::assertEquals($expected['runs'], $menu, $label);
            self::assertEquals($expected['runs'], self::assertSucceeded($repository->countsByJob([1, 2, 3, 4, 5])), $label);
            self::assertSame($expected['bytes'], self::assertSucceeded($repository->totalBytes()), $label);
            // Each number stands over a list of exactly that many rows.
            self::assertSame($expected['waiting'], $page(new WaitingRowsFilter()), $label);
            self::assertSame($expected['look'], $page(new WaitingRowsFilter(needsLook: true)), $label);
            foreach ($tasks as $task) {
                self::assertSame($expected['tasks'][$task] ?? 0, $page(new WaitingRowsFilter(taskKey: $task)), $label);
            }
            foreach (array_keys($runs) as $job) {
                self::assertSame($expected['runs'][$job] ?? 0, $page(new WaitingRowsFilter(jobId: $job)), $label);
            }
        }
    }

    /**
     * The sentence an unfinished install is told by is stored in the rows that 0.1.0-beta and
     * 0.2.0-beta wrote, so other words would count an old row of a working run as waiting and
     * would offer no undo for one that stopped. New words need a schema step that rewrites the rows.
     */
    public function testTheSentenceOfAnUnfinishedInstallStaysAsReleasedVersionsStoredIt(): void
    {
        self::assertSame(
            'The run stopped or failed while it put this output in place, so part of it may already be in the folder. Accept puts the rest in place, and Reject puts back everything the run moved, so the folder holds the original and its files as it did before.',
            StagedOutputRepository::INSTALL_UNFINISHED,
        );
    }

    /**
     * The rows an unfinished Accept run covers come from its plan. A finished run, another
     * task's plan and a row id no plan names are not among them.
     */
    public function testTheRowsBeingAcceptedAreThoseAnUnfinishedAcceptPlanNames(): void
    {
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL, status TEXT NOT NULL, target_count INTEGER NOT NULL DEFAULT 0, has_plan INTEGER NOT NULL DEFAULT 0)');
        StoredRuns::open($this->db);
        $plan = static fn(int ...$ids): string => json_encode(['version' => 1, 'staging_job_id' => 12, 'entries' => array_map(
            static fn(int $id): array => ['media_file_id' => 40 + $id, 'path' => '/tv/x' . $id . '.mkv', 'staged_id' => $id],
            $ids,
        )], JSON_THROW_ON_ERROR);
        StoredRuns::open($this->db);
        $insert = $this->db->prepare('INSERT INTO stored_runs (task_key, status, plan_json) VALUES (:task, :status, :plan)');
        self::assertNotFalse($insert);
        foreach ([
            [TaskKeys::of(AcceptStagedOutput::class), 'queued', $plan(1, 2)],
            [TaskKeys::of(AcceptStagedOutput::class), 'running', $plan(3)],
            [TaskKeys::of(AcceptStagedOutput::class), 'cancel_requested', $plan(4)],
            [TaskKeys::of(AcceptStagedOutput::class), 'completed', $plan(5)],
            [TaskKeys::of(AcceptStagedOutput::class), 'failed', $plan(6)],
            [TaskKeys::of(SplitMultiEpisodeFile::class), 'running', $plan(7)],
            [TaskKeys::of(AcceptStagedOutput::class), 'queued', 'not json'],
        ] as [$task, $status, $json]) {
            $insert->bindValue(':task', $task);
            $insert->bindValue(':status', $status);
            $insert->bindValue(':plan', $json);
            $insert->execute();
            $insert->reset();
        }

        $result = $this->repository()->idsBeingAccepted();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $ids = array_keys($result->getValue());
        sort($ids);
        self::assertSame([1, 2, 3, 4], $ids);
    }

    public function testNothingStagedHoldsNothing(): void
    {
        $held = $this->repository()->heldPathKeys();

        self::assertTrue($held->isSuccess());
        self::assertSame([], $held->getValue());
    }

    /**
     * @param list<string> $tempPaths
     * @return \App\Core\Models\Result<int>
     */
    private function stageOne(StagedOutputRepository $repository, string $taskKey, int $mediaFileId, array $tempPaths = ['/tv/.tmp/x.mkv']): \App\Core\Models\Result
    {
        $files = array_map(
            static fn(string $path): StagedFile => new StagedFile($path, '/tv/' . basename($path), StagedFileRole::Replacement),
            $tempPaths,
        );

        return $repository->stage(1, $taskKey, $mediaFileId, '/tv/source.mkv', 10, 20, $files, null, 5);
    }

    private function repository(): StagedOutputRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new StagedOutputRepository(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            new TaskRegistry(),
            resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    /** Refused staging and decision writes propagate their database failure. */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedStagingWrites')]
    public function testRefusedWriteIsNotReportedAsSuccess(string $operation, string $table, string $event): void
    {
        $repo = $this->repository();
        $this->db->exec("INSERT INTO media_files (id, file_path) VALUES (1, '/tv/source.mkv')");
        $this->db->exec("INSERT INTO task_processed_files (task_key, media_file_id, status) VALUES ('task', 1, 'rejected')");
        $staged = $this->stageOne($repo, 'task', 1);
        if ($staged->isFailure()) {
            self::fail($staged->getMessage());
        }
        $this->db->exec("CREATE TRIGGER refuse_stage_write BEFORE {$event} ON {$table} BEGIN SELECT RAISE(ABORT, 'stage write refused'); END");
        $result = match ($operation) {
            'stage' => $this->stageOne($repo, 'other', 1),
            'delete' => $repo->delete($staged->getValue()),
            'recordRejection' => $repo->recordRejection('task', 1, 2),
            'recordAccepted' => $repo->recordAccepted('task', 1, 2),
            default => $repo->allowAgain('task', 1),
        };
        self::assertTrue($result->isDatabaseFailure());
    }

    /**
     * Supplies every staging write and both branches of the processed marker upsert.
     * @return iterable<string, array{string, string, string}>
     */
    public static function refusedStagingWrites(): iterable
    {
        yield 'stage' => ['stage', 'staged_outputs', 'INSERT'];
        yield 'delete' => ['delete', 'staged_outputs', 'DELETE'];
        yield 'rejection insert' => ['recordRejection', 'task_processed_files', 'INSERT'];
        yield 'rejection update' => ['recordRejection', 'task_processed_files', 'UPDATE'];
        yield 'accept insert' => ['recordAccepted', 'task_processed_files', 'INSERT'];
        yield 'accept update' => ['recordAccepted', 'task_processed_files', 'UPDATE'];
        yield 'allowAgain' => ['allowAgain', 'task_processed_files', 'DELETE'];
    }

    /** Accept installs the file the row names, so a path that is not UTF-8 keeps its bytes. */
    public function testAStagedPathThatIsNotUtf8KeepsItsBytes(): void
    {
        $files = [new StagedFile("/tmp/bad\xFF.mkv", "/media/output \xE9.mkv", StagedFileRole::Part, OutputKind::AddIndependent)];

        self::assertTrue($this->repository()->stage(12, 'split', 40, "/media/source \xE9.mkv", 900, 100, $files, null, 850)->isSuccess());

        $json = $this->db->querySingle('SELECT outputs_json FROM staged_outputs');
        self::assertIsString($json);
        self::assertEquals($files, \App\Tasks\Staging\StagedOutput::filesFromJson($json, $problem));
        self::assertNull($problem);
        self::assertSame("/media/source \xE9.mkv", $this->db->querySingle('SELECT source_path FROM staged_outputs'));
    }
}
