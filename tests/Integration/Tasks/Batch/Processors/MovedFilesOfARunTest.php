<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Batch\Processors;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\RunsTheBatchEngine;

/**
 * A run lists its files when it starts, and a file can move before the run reaches it. The run then
 * finds it by its ID in the library and works on it where it is, and leaves out a file that is none
 * of its files any more, with a reason that says where it went. See docs/TASK_ENGINE.md "A file that
 * moves before the run reaches it".
 *
 * Each test runs the batch engine over the application's container, a migrated database, and real
 * files, and moves files while the run works on another one, as a second run or Sonarr does.
 */
final class MovedFilesOfARunTest extends TestCase
{
    use RunsTheBatchEngine;

    /**
     * The rename of a title folder moves the rows of its files in place. The run worked on the
     * first file before it and finds the others at the new folder, in a batch of one and in a
     * batch of the whole title, in a real run and in a dry run.
     */
    #[TestWith([BatchMode::SINGLE, false])]
    #[TestWith([BatchMode::SINGLE, true])]
    #[TestWith([BatchMode::TITLE, false])]
    #[TestWith([BatchMode::TITLE, true])]
    #[TestWith([BatchMode::SEASON, false])]
    #[TestWith([BatchMode::ALL, false])]
    public function testFilesWhoseTitleFolderWasRenamedAreWorkedOnAtTheNewFolder(string $mode, bool $dryRun): void
    {
        $this->library(['Show (2020)/Season 01/Show - S01E01.mkv', 'Show (2020)/Season 01/Show - S01E02.mkv', 'Show (2020)/Season 01/Show - S01E03.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                $this->renameFolder('Show (2020)', 'Show (2020) {tvdb-5}');
            }
        });

        $this->runTask($task, ['batch_mode' => $mode, 'dry_run' => $dryRun]);

        self::assertSame(
            ['Show (2020)/Season 01/Show - S01E01.mkv', 'Show (2020) {tvdb-5}/Season 01/Show - S01E02.mkv', 'Show (2020) {tvdb-5}/Season 01/Show - S01E03.mkv'],
            $task->worked,
        );
        self::assertSame([
            'Show (2020) {tvdb-5}/Season 01/Show - S01E01.mkv' => 'done',
            'Show (2020) {tvdb-5}/Season 01/Show - S01E02.mkv' => 'done',
            'Show (2020) {tvdb-5}/Season 01/Show - S01E03.mkv' => 'done',
        ], $this->listed());
    }

    /** A rename of one file makes a new row for it, and the run's list shows the file there, once. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testARenamedFileIsWorkedOnUnderItsNewName(bool $withEvent): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? $this->renameFile('Show (2020)/S01E02.mkv', 'Show (2020)/Show - S01E02.mkv', $withEvent) : null);

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show (2020)/Show - S01E02.mkv'], $task->worked);
        self::assertSame(['Show (2020)/S01E01.mkv' => 'done', 'Show (2020)/Show - S01E02.mkv' => 'done'], $this->listed());
    }

    /** Sonarr renamed the folder, and a scan has seen it. */
    public function testAFolderSonarrRenamedIsFollowedOnceAScanKnowsIt(): void
    {
        $this->library(['Show (2020)/Season 01/Show - S01E01.mkv', 'Show (2020)/Season 01/Show - S01E02.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                rename($this->shows . '/Show (2020)', $this->shows . '/Show [tvdb-5]');
                $this->scan();
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/Season 01/Show - S01E01.mkv', 'Show [tvdb-5]/Season 01/Show - S01E02.mkv'], $task->worked);
        self::assertSame('done', $this->listed()['Show [tvdb-5]/Season 01/Show - S01E02.mkv'] ?? null);
    }

    /** The file is there when the run looks at it and gone when the run has its claim. */
    public function testAFileThatMovesWhileTheRunWaitsForItsClaimIsWorkedOnAtItsNewPlace(): void
    {
        $this->library(['Show (2020)/S01E01.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_starts_with($path, 'Show (2020)/')) {
                $this->renameFolder('Show (2020)', 'Show');
            }
        }, beforeClaim: true);

        $this->runTask($task);

        self::assertSame(['Show/S01E01.mkv'], $task->worked);
        self::assertSame(['Show/S01E01.mkv' => 'done'], $this->listed());
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.job_listed_files WHERE state = 1'), 'No claim is left behind.');
    }

    /** A file that something renames each time the run looks at it ends as gone rather than never. */
    public function testAFileThatIsRenamedForEverIsLeft(): void
    {
        $this->library(['Show 0/S01E01.mkv']);
        $turn = 0;
        $task = $this->task(function () use (&$turn): void {
            $this->renameFolder('Show ' . $turn, 'Show ' . ++$turn);
        }, beforeClaim: true);

        $this->runTask($task);

        self::assertSame([], $task->worked);
        self::assertSame([FileReport::REASON_GONE_BEFORE_CHANGE], array_values($this->listed()));
    }

    /** The run's list holds the file's new version too, so the old entry is left out. */
    public function testAFileWhoseNewVersionTheRunListsIsWorkedOnOnce(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02 new.mkv', 'Show (2020)/S01E02.mkv']);
        $old = $this->idOf('Show (2020)/S01E02.mkv');
        $new = $this->idOf('Show (2020)/S01E02 new.mkv');
        $task = $this->task(function (string $path) use ($old, $new): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                unlink($this->shows . '/Show (2020)/S01E02.mkv');
                $this->db()->exec("UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP, deleted_reason = 'processed' WHERE id = $old");
                self::assertTrue($this->service(MediaFileEventRepository::class)->record($old, $new, null, 'other', 'changed')->isSuccess());
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02 new.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_LISTED_ALREADY, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** Two files of the list became one, as a join outside this run makes them, and it is worked on once. */
    public function testTwoFilesThatBecameOneAreWorkedOnOnce(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv', 'Show (2020)/S01E03.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                $this->renameFile('Show (2020)/S01E02.mkv', 'Show (2020)/both.mkv', true);
                unlink($this->shows . '/Show (2020)/S01E03.mkv');
                $third = $this->idOf('Show (2020)/S01E03.mkv');
                $this->db()->exec("UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP, deleted_reason = 'processed' WHERE id = $third");
                self::assertTrue($this->service(MediaFileEventRepository::class)->record($third, $this->idOf('Show (2020)/both.mkv'), null, 'other', 'changed')->isSuccess());
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show (2020)/both.mkv'], $task->worked);
    }

    /** A file in the trash is no file to work on, though another version of its episode is there. */
    public function testAFileThatWentToTheTrashIsLeftOut(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                unlink($this->shows . '/Show (2020)/S01E02.mkv');
                $this->db()->exec("UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP, deleted_reason = 'trashed' WHERE file_path LIKE '%S01E02.mkv'");
                $this->write('Show (2020)/S01E02 other.mkv');
                $this->scan();
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_IN_TRASH, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** A run on one folder does not go after a file that was moved out of it. */
    public function testAFileMovedOutOfTheRunsFolderIsLeftOutWithItsNewPlace(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv', 'Other (2021)/S01E01.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? $this->renameFile('Show (2020)/S01E02.mkv', 'Other (2021)/S01E02.mkv', true) : null);

        $this->runTask($task, ['directories' => [$this->shows . '/Show (2020)']]);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_LEFT_FOLDERS, $this->listed()['Show (2020)/S01E02.mkv']);
        self::assertStringContainsString('The file is now at ' . $this->shows . '/Other (2021)/S01E02.mkv.', $this->reports());
    }

    /** The folder a run was given is the same folder when something renames it where it is. */
    public function testARunOnATitleFolderFollowsTheFolderItself(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => $path === 'Show (2020)/S01E01.mkv' ? $this->renameFolder('Show (2020)', 'Show [2020]') : null);

        $this->runTask($task, ['directories' => [$this->shows . '/Show (2020)']]);

        self::assertSame(['Show (2020)/S01E01.mkv', 'Show [2020]/S01E02.mkv'], $task->worked);
    }

    /** A conversion by another run made a file this task does not take. */
    public function testAFileThatBecameAnotherKindIsLeftOut(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? $this->renameFile('Show (2020)/S01E02.mkv', 'Show (2020)/S01E02.mp4', true) : null);

        $this->runTask($task, ['include_extensions' => ['mkv']]);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_OTHER_KIND, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** A file that is gone, with no record of where it went, reads as it always did. */
    public function testAFileThatIsReallyGoneReadsAsNotFound(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = $this->task(fn(string $path) => str_ends_with($path, 'S01E01.mkv') ? unlink($this->shows . '/Show (2020)/S01E02.mkv') : null);

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_NOT_FOUND, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** A task that takes files out of the library leaves the file that replaced the one it was given. */
    public function testATaskThatRemovesFilesLeavesANewVersionAlone(): void
    {
        $this->library(['Show (2020)/S01E01.mkv', 'Show (2020)/S01E02.mkv']);
        $task = new RemovingMovedFilesTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), $this->shows, function (string $path): void {
            if (str_ends_with($path, 'S01E01.mkv')) {
                unlink($this->shows . '/Show (2020)/S01E02.mkv');
                $this->write('Show (2020)/S01E02 2160p.mkv');
                $this->scan();
            }
        });

        $this->runTask($task);

        self::assertSame(['Show (2020)/S01E01.mkv'], $task->worked);
        self::assertSame(FileReport::REASON_REPLACED, $this->listed()['Show (2020)/S01E02.mkv']);
    }

    /** @param \Closure(string): mixed $onFile */
    private function task(\Closure $onFile, bool $beforeClaim = false): MovedFilesTask
    {
        return new MovedFilesTask($this->service(Config::class), $this->logger, $this->service(ResultHandler::class), $this->shows, $onFile, $beforeClaim);
    }

    /** Renames a title folder as a task of Tabularr does, which moves the stored paths in place. */
    private function renameFolder(string $from, string $to): void
    {
        self::assertTrue(rename($this->shows . '/' . $from, $this->shows . '/' . $to));
        $move = MediaLocationMove::fromInput($this->shows . '/' . $from, $this->shows . '/' . $to)->getValue();
        self::assertInstanceOf(MediaLocationMove::class, $move);
        $written = $this->service(MediaWriteTransaction::class)->run(fn(): Result => $this->service(MediaLocationMoveRepository::class)->rewrite($move));
        self::assertTrue($written instanceof Result && $written->isSuccess());
    }

    /** Renames one file as a task of Tabularr does, which ends its row and makes a new one. */
    private function renameFile(string $from, string $to, bool $withEvent): void
    {
        $old = $this->idOf($from);
        self::assertTrue(rename($this->shows . '/' . $from, $this->shows . '/' . $to));
        $moved = $this->service(ProcessedFileLineageService::class)->recordFileMoved($old, $this->shows . '/' . $to);
        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        if ($withEvent) {
            self::assertTrue($this->service(MediaFileEventRepository::class)->record($old, $this->idOf($to), null, 'other', 'changed')->isSuccess());
        }
    }
}

/** A task that claims each file and then says it changed it, with a hook for what happens meanwhile. */
#[Task(key: 'moved-files-test', label: 'Test Task', writesFiles: true)]
class MovedFilesTask extends AbstractBatchProcessor
{
    /** @var list<string> The files it worked on, below the library. */
    public array $worked = [];

    /** @param \Closure(string): mixed $onFile */
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly string $shows,
        private readonly \Closure $onFile,
        private readonly bool $beforeClaim = false,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = substr($taskRunFile->getRealPath(), strlen($this->shows) + 1);
        if ($this->beforeClaim) {
            ($this->onFile)($path);
        }
        if ($this->runOptions->isDryRun()) {
            $this->worked[] = $path;
            ($this->onFile)($path);

            return Result::successWithObject(ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would change')));
        }
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $this->worked[] = $path;
        if (!$this->beforeClaim) {
            ($this->onFile)($path);
        }

        return Result::successWithObject((new ProcessOutcomeBuilder())->recordMetadataChange(MetadataChangeFact::titleFolderRenamed('test'))->report(FileReport::summary('Changed'))->build());
    }
}

/** The same task as one that takes its files out of the library. */
#[Task(key: 'moved-files-test', label: 'Test Task', writesFiles: true, removesFiles: true)]
final class RemovingMovedFilesTask extends MovedFilesTask {}
