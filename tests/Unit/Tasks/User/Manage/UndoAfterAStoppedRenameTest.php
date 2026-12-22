<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Files\MediaFileRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\RenameEditEngine;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\SubtitleRenamePolicy;
use App\Library\Rename\TemplateContextSource;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\SubtitleNameParser;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\StoppedRunLists;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Batch\Progress\TaskRowMutationDispatcher;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Plans\RenamePlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\FollowingSidecars;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\MoveBackPlan;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameUndoLauncher;
use App\Tasks\User\Rename\SpecialCharacterOptions;
use App\Tasks\User\Rename\StripSpecialCharacters;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FormerNamesShowingFileTransfer;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * The Undo of a rename that was stopped after its video moved puts the sidecars back with the video,
 * also when Undo was launched before any run moved the sidecars the stopped run left behind. Undo's
 * list of sidecars is read when it is launched, and the run of the Undo itself moves those sidecars
 * to the video's new name first, so the run has to read again which sidecars the video took along.
 */
final class UndoAfterAStoppedRenameTest extends TestCase
{
    use \Tests\Support\Library\BuildsStoppedMoveLibraryRows;
    use \Tests\Support\Library\FinishesStoppedRenames;
    use CreatesMigratedJobDatabase;

    /** The stopped rename is job 1 of the migrated database and the Undo is job 2. */
    private const int STOPPED_JOB = 1;
    private const int UNDO_JOB = 2;

    private string $folder;
    private OwedSidecarMoveRepository $owed;
    private TaskResultRepository $results;
    private ?FormerNamesShowingFileTransfer $transfer = null;

    /** The engine of a run whose worker is killed at a move, which every part of the run moves its files with. */
    private ?\App\Core\Files\FileTransfer $dying = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec("UPDATE jobs SET task_key = 'ee3206ea', status = 'canceled' WHERE id = " . self::STOPPED_JOB);
        $this->owed = new OwedSidecarMoveRepository($this->library, $this->logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->library, $this->logger, new SqliteRunnerFactory()), new \App\Library\Rename\OwedRenameRows($this->library, $this->logger, new SqliteRunnerFactory(), new \App\Core\Process\RuntimeProcessContext(), new \App\Core\Files\VolumeIdentity()));
        $this->results = new TaskResultRepository($this->library, new SqliteRunnerFactory(), $this->logger, new JobListedFileRepository($this->library, new SqliteRunnerFactory(), $this->logger));
        $this->folder = $this->createTemporaryDirectory('undo-stopped-rename');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testAnUndoLaunchedBeforeTheSidecarsFollowedPutsThemBackWithTheVideo(): void
    {
        // The stopped run moved the video and the NFO file, and ended before the subtitle and
        // before it recorded the NFO file's move for Undo.
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 New.nfo', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        self::assertTrue($this->results->appendToGroupList(self::STOPPED_JOB, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        self::assertTrue($this->owed->write($old . '.mkv', $new . '.mkv', [new SidecarMove($old . '.nfo', $new . '.nfo'), new SidecarMove($old . '.en.srt', $new . '.en.srt')], new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());

        // Undo is launched now, so its plan names the video alone, as RenameUndoLauncher builds it
        // from a list that names no sidecar yet.
        $this->runTheUndo(['version' => 1, 'mode' => 'explicit', 'undo_of' => self::STOPPED_JOB, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $new . '.mkv', 'new_name' => 'Show - S01E01 Old.mkv'],
        ]]);

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv', 'Show - S01E01 Old.nfo'], $this->names(), 'the sidecars go back with the video');
    }

    public function testAnUndoLaunchedAfterTheSidecarsFollowedMovesEachBackOnce(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        self::assertTrue($this->results->appendToGroupList(self::STOPPED_JOB, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        self::assertTrue($this->owed->write($old . '.mkv', $new . '.mkv', [new SidecarMove($old . '.en.srt', $new . '.en.srt')], new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());
        $this->recovery()->finish();

        // Undo is launched after the recovery, so its plan names the subtitle the recovery recorded.
        $this->runTheUndo(['version' => 1, 'mode' => 'explicit', 'undo_of' => self::STOPPED_JOB, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $new . '.mkv', 'new_name' => 'Show - S01E01 Old.mkv', 'sidecars' => [['path' => $new . '.en.srt', 'new_name' => 'Show - S01E01 Old.en.srt']]],
        ]]);

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
    }

    /**
     * The worker was killed after it renamed a video and its subtitle and before the library listed them by
     * the new names, and before it wrote the subtitle down. Finish Stopped Renames has the library follow both,
     * and the Undo of the stopped run, launched from the run's list as a person launches it, still gives every
     * file its old name back.
     */
    public function testAnUndoAfterTheLibraryFollowedAKilledRenameGivesEveryOldNameBack(): void
    {
        $this->files(['Show - S01E01 New.mkv', 'Show - S01E01 New.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach (['.mkv', '.en.srt'] as $ending) {
            $this->db->exec(sprintf(
                "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, '%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00')",
                \SQLite3::escapeString($old . $ending),
                \SQLite3::escapeString(basename($old . $ending)),
                pathinfo($ending, PATHINFO_EXTENSION),
                filesize($new . $ending),
                filemtime($new . $ending),
            ));
        }
        self::assertTrue($this->results->appendToGroupList(self::STOPPED_JOB, RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => $old . '.mkv', 'new_path' => $new . '.mkv'])->isSuccess());
        $runs = \Tests\Support\Library\OwedRenameRunsFactory::over($this->library);
        self::assertTrue($runs->write(self::STOPPED_JOB, new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());
        $libraryRows = $this->stoppedMoveLibraryRows($this->library, $this->logger, $this->folder);
        self::stoppedRenames($this->owed, results: $this->results, libraryRows: $libraryRows, logger: $this->logger, runLists: new StoppedRunLists(
            $runs,
            $this->results,
            $libraryRows,
            $this->runRecord(),
            self::stoppedFolders(),
            $this->sidecarFiles(),
            self::createStub(\App\Tasks\User\Rename\MovedTitleFolder::class),
            new ResultHandler($this->logger),
            $this->logger,
            FileTransferFactory::sameDevice(),
        ))->finish(5, dueOnly: true);
        self::assertSame([$new . '.en.srt', $new . '.mkv'], $this->liveFilePaths(), 'the library follows both files');

        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $request) use (&$launched): Result {
            $launched = $request;

            return Result::successWithArray(['job_id' => self::UNDO_JOB]);
        });
        $registry = new TaskRegistry();
        $jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), $registry);
        $files = new MediaFileRepository($this->library, $this->logger, new SqliteRunnerFactory());
        $undo = (new RenameUndoLauncher(
            $jobs,
            $this->results,
            $files,
            $handler,
            new ResultHandler($this->logger),
            $this->logger,
            $registry,
            new MoveBackPlan(
                $this->results,
                $files,
                $libraryRows,
                new TaskRowMutationDispatcher(self::createStub(\App\Realtime\Mercure\MercurePublisher::class), new ResultHandler($this->logger)),
                new ResultHandler($this->logger),
                $this->logger,
                $jobs,
            ),
        ))->launch(self::STOPPED_JOB);
        self::assertTrue($undo->isSuccess(), $undo->getMessage());
        $plan = $launched['plan'] ?? null;
        self::assertIsArray($plan);

        /** @var array<string, mixed> $plan */
        $this->runTheUndo($plan);

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
    }

    /**
     * Replace Special Characters renamed a video and cleaned its subtitle's ending too, and its worker was
     * killed as the step returned, before the batch wrote anything after it. The subtitle's move was written
     * into the run's list with the video's before the video moved, so Finish Stopped Renames has the library
     * follow the subtitle, whose old name it could not tell from its new one, and the Undo of the stopped
     * run gives both files their old names back.
     */
    public function testAKilledRunThatCleanedASubtitlesEndingIsUndoneWhole(): void
    {
        $this->files(['Café♥.mkv', 'Café♥.en★.srt']);
        $this->db->exec("UPDATE jobs SET task_key = '" . \Tests\Support\Tasks\TaskKeys::of(StripSpecialCharacters::class) . "' WHERE id = " . self::STOPPED_JOB);
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Café', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach (['Café♥.mkv', 'Café♥.en★.srt'] as $name) {
            $this->db->exec(sprintf(
                "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, '%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00')",
                \SQLite3::escapeString($this->folder . '/' . $name),
                \SQLite3::escapeString($name),
                pathinfo($name, PATHINFO_EXTENSION),
                filesize($this->folder . '/' . $name),
                filemtime($this->folder . '/' . $name),
            ));
        }
        $runs = \Tests\Support\Library\OwedRenameRunsFactory::over($this->library);
        self::assertTrue($runs->write(self::STOPPED_JOB, new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());

        $this->runUntilKilled($this->folder . '/Café♥.mkv');
        self::assertSame(['Cafe_.en_.srt', 'Cafe_.mkv'], $this->names(), 'the run renamed both files before it was killed');
        $listed = $this->results->findGroupValues(self::STOPPED_JOB, RenameMoveList::GROUP_KEY);
        self::assertTrue($listed->isSuccess());
        self::assertContains($this->folder . '/Café♥.en★.srt', array_column(RenameMoveList::fromGroupValues($listed->getValue()), 'old_path'), 'the subtitle is in the list for Undo');

        $libraryRows = $this->stoppedMoveLibraryRows($this->library, $this->logger, $this->folder);
        self::stoppedRenames($this->owed, results: $this->results, libraryRows: $libraryRows, logger: $this->logger, runLists: new StoppedRunLists(
            $runs,
            $this->results,
            $libraryRows,
            $this->runRecord(),
            self::stoppedFolders(),
            $this->sidecarFiles(),
            self::createStub(\App\Tasks\User\Rename\MovedTitleFolder::class),
            new ResultHandler($this->logger),
            $this->logger,
            FileTransferFactory::sameDevice(),
        ))->finish(5, dueOnly: true);
        self::assertSame([$this->folder . '/Cafe_.en_.srt', $this->folder . '/Cafe_.mkv'], $this->liveFilePaths(), 'the library follows both files');

        $this->runTheUndo($this->launchedUndo($libraryRows));

        self::assertSame(['Café♥.en★.srt', 'Café♥.mkv'], $this->names());
    }

    /**
     * Rename Files renamed a video, and its worker was killed as it went to rename the subtitle beside it.
     * The subtitle's move was written into the run's list with the video's, before the video moved, so
     * Finish Stopped Renames moves the subtitle beside the video, and the Undo of the stopped run, launched
     * from its list as a person launches it, gives both files their old names back.
     */
    public function testARenameKilledBeforeItsSubtitleMovedIsUndoneWhole(): void
    {
        $this->files(['Show - S01E01 Old.mkv', 'Show - S01E01 Old.en.srt']);
        $old = $this->folder . '/Show - S01E01 Old';
        $new = $this->folder . '/Show - S01E01 New';
        $this->db->exec("UPDATE jobs SET task_key = '" . \Tests\Support\Tasks\TaskKeys::of(RenameFiles::class) . "' WHERE id = " . self::STOPPED_JOB);
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach (['.mkv', '.en.srt'] as $ending) {
            $this->db->exec(sprintf(
                "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (10, '%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00')",
                \SQLite3::escapeString($old . $ending),
                \SQLite3::escapeString(basename($old . $ending)),
                pathinfo($ending, PATHINFO_EXTENSION),
                filesize($old . $ending),
                filemtime($old . $ending),
            ));
        }
        $runs = \Tests\Support\Library\OwedRenameRunsFactory::over($this->library);
        self::assertTrue($runs->write(self::STOPPED_JOB, new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());
        $this->transfer = null;
        $this->dying = FileTransferFactory::beforeEachMove(static function (string $from) use ($old): void {
            if ($from === $old . '.en.srt') {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a worker that is killed here)
                throw new \RuntimeException('The worker was killed.');
            }
        });

        try {
            $this->runTheRename(['version' => 1, 'mode' => 'explicit', 'preserve_subtitle_tags' => false, 'entries' => [
                ['media_file_id' => 1, 'path' => $old . '.mkv', 'new_name' => 'Show - S01E01 New.mkv', 'sidecars' => [['path' => $old . '.en.srt', 'new_name' => 'Show - S01E01 New.en.srt']]],
            ]]);
            // @phpstan-ignore catch.swallowedException (the throw is the kill under test, and the list is what it checks)
        } catch (\RuntimeException) {
            // Whether the batch ends the run or only the file, nothing after the kill runs.
        }
        $this->dying = null;
        self::assertSame(['Show - S01E01 New.mkv', 'Show - S01E01 Old.en.srt'], $this->names(), 'the run renamed the video before it was killed');
        $listed = $this->results->findGroupValues(self::STOPPED_JOB, RenameMoveList::GROUP_KEY);
        self::assertTrue($listed->isSuccess());
        self::assertContains($old . '.en.srt', array_column(RenameMoveList::fromGroupValues($listed->getValue()), 'old_path'), 'the subtitle is in the list for Undo');

        $libraryRows = $this->stoppedMoveLibraryRows($this->library, $this->logger, $this->folder);
        self::stoppedRenames($this->owed, results: $this->results, libraryRows: $libraryRows, logger: $this->logger, runLists: new StoppedRunLists(
            $runs,
            $this->results,
            $libraryRows,
            $this->runRecord(),
            self::stoppedFolders(),
            $this->sidecarFiles(),
            self::createStub(\App\Tasks\User\Rename\MovedTitleFolder::class),
            new ResultHandler($this->logger),
            $this->logger,
            FileTransferFactory::sameDevice(),
        ))->finish(5, dueOnly: true);
        self::assertSame(['Show - S01E01 New.en.srt', 'Show - S01E01 New.mkv'], $this->names(), 'Finish Stopped Renames moves the subtitle beside its video');

        $this->runTheUndo($this->launchedUndo($libraryRows));

        self::assertSame(['Show - S01E01 Old.en.srt', 'Show - S01E01 Old.mkv'], $this->names());
    }

    /**
     * Bulk Rename wrote the renames of a batch of three videos and their subtitles down ahead, renamed the
     * first video and its subtitle, and its worker was killed as it went to rename the second video. The
     * Undo of the stopped run, launched from its list as a person launches it, gives the first video and its
     * subtitle their old names back and leaves the two files the run never renamed where they are.
     */
    public function testABulkRenameKilledAfterItsBatchWasWrittenDownAheadIsUndoneWhole(): void
    {
        $this->files(['One Old.mkv', 'One Old.en.srt', 'Two Old.mkv', 'Two Old.en.srt', 'Three Old.mkv']);
        $this->db->exec("UPDATE jobs SET task_key = '" . \Tests\Support\Tasks\TaskKeys::of(RenameFiles::class) . "' WHERE id = " . self::STOPPED_JOB);
        $this->db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '" . \SQLite3::escapeString($this->folder) . "', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        foreach (['One Old.mkv' => 10, 'One Old.en.srt' => 10, 'Two Old.mkv' => 11, 'Two Old.en.srt' => 11, 'Three Old.mkv' => 12] as $name => $item) {
            $this->db->exec("INSERT OR IGNORE INTO media_items (id, media_title_id, created_at, updated_at) VALUES ($item, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
            $path = $this->folder . '/' . $name;
            $this->db->exec(sprintf(
                "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, '%s', '%s', '%s', %d, %d, '2026-01-01 00:00:00')",
                $item,
                \SQLite3::escapeString($path),
                \SQLite3::escapeString($name),
                pathinfo($name, PATHINFO_EXTENSION),
                filesize($path),
                filemtime($path),
            ));
        }
        $runs = \Tests\Support\Library\OwedRenameRunsFactory::over($this->library);
        self::assertTrue($runs->write(self::STOPPED_JOB, new ProcessIdentity(0, ''), 1_800_000_000)->isSuccess());
        $plan = ['version' => 1, 'mode' => 'explicit', 'preserve_subtitle_tags' => false, 'rename_sidecars' => true, 'entries' => []];
        foreach (['One', 'Two', 'Three'] as $id => $name) {
            $plan['entries'][] = ['media_file_id' => $id + 1, 'path' => $this->folder . '/' . $name . ' Old.mkv', 'new_name' => $name . ' New.mkv'];
        }
        $two = $this->folder . '/Two Old.mkv';
        $this->dying = FileTransferFactory::beforeEachMove(static function (string $from) use ($two): void {
            if ($from === $two) {
                // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a worker that is killed here)
                throw new \RuntimeException('The worker was killed.');
            }
        });

        try {
            $this->runTheRename($plan, ahead: true);
            // @phpstan-ignore catch.swallowedException (the throw is the kill under test, and the list is what it checks)
        } catch (\RuntimeException) {
            // Whether the batch ends the run or only the file, nothing after the kill runs.
        }
        $this->dying = null;
        self::assertSame(['One New.en.srt', 'One New.mkv', 'Three Old.mkv', 'Two Old.en.srt', 'Two Old.mkv'], $this->names(), 'the run renamed the first video and its subtitle before it was killed');
        $listed = $this->results->findGroupValues(self::STOPPED_JOB, RenameMoveList::GROUP_KEY);
        self::assertTrue($listed->isSuccess());
        self::assertContains($this->folder . '/Three Old.mkv', array_column(RenameMoveList::fromGroupValues($listed->getValue()), 'old_path'), 'the list holds the renames written ahead that no step reached');

        $libraryRows = $this->stoppedMoveLibraryRows($this->library, $this->logger, $this->folder);
        self::stoppedRenames($this->owed, results: $this->results, libraryRows: $libraryRows, logger: $this->logger, runLists: new StoppedRunLists(
            $runs,
            $this->results,
            $libraryRows,
            $this->runRecord(),
            self::stoppedFolders(),
            $this->sidecarFiles(),
            self::createStub(\App\Tasks\User\Rename\MovedTitleFolder::class),
            new ResultHandler($this->logger),
            $this->logger,
            FileTransferFactory::sameDevice(),
        ))->finish(5, dueOnly: true);
        self::assertSame(['One New.en.srt', 'One New.mkv', 'Three Old.mkv', 'Two Old.en.srt', 'Two Old.mkv'], $this->names(), 'Finish Stopped Renames moves no file the run never renamed');

        $this->runTheUndo($this->launchedUndo($libraryRows));

        self::assertSame(['One Old.en.srt', 'One Old.mkv', 'Three Old.mkv', 'Two Old.en.srt', 'Two Old.mkv'], $this->names());
    }

    /**
     * Runs Rename Files with this plan as job 1, the run that is stopped.
     *
     * @param array<string, mixed> $plan
     */
    private function runTheRename(array $plan, bool $ahead = false): void
    {
        $registry = new TaskPlanRegistry();
        $parsed = RenamePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess());
        $renamePlan = $parsed->getValue();
        self::assertInstanceOf(RenamePlan::class, $renamePlan);
        $entries = [];
        foreach ($renamePlan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $registry->initialize($renamePlan, $entries);
        $batch = new BatchContext(array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), array_keys($entries)));
        $recorder = new TaskResultRecorder($this->results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), self::STOPPED_JOB);
        $batch->setResultRecorder($recorder);
        $task = $this->renameFiles($registry);
        if ($ahead) {
            self::assertTrue($task->writeMovesAhead(array_keys($entries), $recorder)->isSuccess());
        }
        $task->processBatch($batch);
    }

    /**
     * Runs Replace Special Characters on the video as a batch of the stopped run does, and stops it as a
     * killed worker stops, when its step returns, so nothing the batch writes after the step is written.
     */
    private function runUntilKilled(string $video): void
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getStringSetting')->willReturnArgument(1);
        $options = new TaskRunOptions();
        $options->initialize(['transliterate_accents' => true]);
        $task = new StripSpecialCharacters(
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            $this->sidecarFiles(),
            new SpecialCharacterOptions($options, new StringUtils($this->logger), $this->logger),
            new BatchLogPresenter(new Logger(LogThreshold::Silent, LogThreshold::Silent, new LogClock($config), 'test', 0, new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false), [], new TaskLogCapture()), self::createStub(ProcessState::class)),
            FileTransferFactory::sameDevice(),
            $options,
            FileTransferFactory::renamedNameFitter(),
            new RecordingFileRecords(),
        );
        $batch = new BatchContext([new TaskRunFile($video)]);
        $batch->setResultRecorder(new TaskResultRecorder($this->results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), self::STOPPED_JOB));
        (new \ReflectionProperty(\App\Tasks\Batch\Processors\AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);

        $result = $task->processItem(new TaskRunFile($video));
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * The plan of the Undo of the stopped run, launched from its list as a person launches it.
     *
     * @return array<string, mixed>
     */
    private function launchedUndo(\App\Tasks\Batch\Processors\StoppedMoveLibraryRows $libraryRows): array
    {
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $request) use (&$launched): Result {
            $launched = $request;

            return Result::successWithArray(['job_id' => self::UNDO_JOB]);
        });
        $registry = new TaskRegistry();
        $jobs = new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), $registry);
        $files = new MediaFileRepository($this->library, $this->logger, new SqliteRunnerFactory());
        $undo = (new RenameUndoLauncher($jobs, $this->results, $files, $handler, new ResultHandler($this->logger), $this->logger, $registry, new MoveBackPlan(
            $this->results,
            $files,
            $libraryRows,
            new TaskRowMutationDispatcher(self::createStub(\App\Realtime\Mercure\MercurePublisher::class), new ResultHandler($this->logger)),
            new ResultHandler($this->logger),
            $this->logger,
            $jobs,
        )))->launch(self::STOPPED_JOB);
        self::assertTrue($undo->isSuccess(), $undo->getMessage());
        $plan = $launched['plan'] ?? null;
        self::assertIsArray($plan);

        /** @var array<string, mixed> $plan */
        return $plan;
    }

    /** A share shows the video at its old name for a minute after the rename was killed, and the Undo gives it that name. */
    public function testAnUndoGivesBackANameTheShareStillShows(): void
    {
        $this->files(['Show - S01E01 New.mkv']);
        $this->transfer = FileTransferFactory::showingFormerNames();
        $this->transfer->show($this->folder . '/Show - S01E01 Old.mkv', $this->folder . '/Show - S01E01 New.mkv');

        $this->runTheUndo(['version' => 1, 'mode' => 'explicit', 'undo_of' => self::STOPPED_JOB, 'preserve_subtitle_tags' => false, 'entries' => [
            ['media_file_id' => 1, 'path' => $this->folder . '/Show - S01E01 New.mkv', 'new_name' => 'Show - S01E01 Old.mkv'],
        ]]);

        self::assertSame(['Show - S01E01 Old.mkv'], $this->names());
    }

    /**
     * Runs the Undo as its run does: the stopped run's sidecars follow their video first, see
     * {@see \App\Tasks\Batch\Processors\BatchProcessor}, and then Rename Files renames by the plan.
     *
     * @param array<string, mixed> $plan
     */
    private function runTheUndo(array $plan): void
    {
        $registry = new TaskPlanRegistry();
        $parsed = RenamePlan::fromArray($plan);
        self::assertTrue($parsed->isSuccess());
        $renamePlan = $parsed->getValue();
        self::assertInstanceOf(RenamePlan::class, $renamePlan);
        $entries = [];
        foreach ($renamePlan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $registry->initialize($renamePlan, $entries);

        $this->recovery()->finish();

        $batch = new BatchContext(array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), array_keys($entries)));
        $batch->setResultRecorder(new TaskResultRecorder($this->results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), self::UNDO_JOB));
        $this->renameFiles($registry)->processBatch($batch);
    }

    private function renameFiles(TaskPlanRegistry $registry): RenameFiles
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn($this->folder);
        $options = new TaskRunOptions();
        $options->initialize([]);
        $policy = new SubtitleRenamePolicy(new SubtitleNameParser(new LanguageUtils()), new RenameRuleEngine());

        return new RenameFiles(
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            $registry,
            self::createStub(LibraryChangeBroadcaster::class),
            $this->dying ?? $this->transfer ?? FileTransferFactory::sameDevice(),
            self::createStub(TemplateContextSource::class),
            $policy,
            new RenameEditEngine($policy, new RenameRuleEngine()),
            $this->sidecarFiles(),
            FileTransferFactory::renamedNameFitter('fit_file_names', 259),
            $options,
            self::createStub(EpisodeRenameRunFactory::class),
            $titlePaths,
            new FollowingSidecars($this->sidecarFiles(), $this->dying ?? FileTransferFactory::sameDevice(), new ResultHandler($this->logger), FixedLongNameConfig::policy()),
            \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
            self::shortenedNames(),
            (new \Tests\Support\Library\OwedNameTradesFactory())->recorded(),
            new RecordingFileRecords(),
        );
    }

    private function recovery(): StoppedSidecarMoves
    {
        return self::stoppedRenames(
            $this->owed,
            results: $this->results,
            runRecord: $this->runRecord(),
            logger: $this->logger,
        );
    }

    private function runRecord(): StoppedRunRecord
    {
        return new StoppedRunRecord($this->results, new TaskJobRepository(new \App\Core\Utils\SystemMonotonicClock(), $this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry()), new TaskRegistry(), new ResultHandler($this->logger));
    }

    private function sidecarFiles(): SidecarFiles
    {
        return new SidecarFiles($this->dying ?? FileTransferFactory::sameDevice(), new ResultHandler($this->logger), FixedLongNameConfig::policy(), $this->owed);
    }

    /** @return list<string> The path of each file the library lists. */
    private function liveFilePaths(): array
    {
        $paths = [];
        $rows = $this->db->query('SELECT file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path');
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = \App\Core\Utils\RowCast::string($row['file_path'] ?? '');
        }

        return $paths;
    }

    /** @param list<string> $names */
    private function files(array $names): void
    {
        foreach ($names as $name) {
            file_put_contents($this->folder . '/' . $name, $name);
        }
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    /** The record of shortened names, which an Undo hands on to each name it puts back. */
    private static function shortenedNames(): \App\Library\Rename\ShortenedFileNameRepository
    {
        $names = self::createStub(\App\Library\Rename\ShortenedFileNameRepository::class);
        $names->method('putBack')->willReturn(\App\Core\Models\Result::success());

        return $names;
    }
}
