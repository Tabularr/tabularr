<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\FileUse\FileUseInspector;
use App\Library\Libraries\LibraryRepository;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Plans\ImportPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\User\Manage\ImportFiles;
use App\Tasks\User\Manage\ImportLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\ChecksKeptFileRecords;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ImportFilesTest extends TestCase
{
    use \Tests\Support\Logging\AssertsNormalLogs;
    use ChecksKeptFileRecords;

    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;
    use \Tests\Support\Tasks\ProvidesStoppableDeadline;

    private string $tmp;
    private string $libRoot;
    private TaskPlanRegistry $registry;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('importfiles') . '/importfiles';
        $this->libRoot = $this->tmp . DIRECTORY_SEPARATOR . 'lib';
        mkdir($this->libRoot, 0777, true);
        $this->registry = new TaskPlanRegistry();
    }

    public function testACopyLandsTheFileAndLeavesTheSourceAlone(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $outcome = $this->runImport($src);

        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->needsUpdate);
        self::assertFileExists($newPath);
        self::assertFileExists($src);
    }

    /**
 * The registration declaration is the whole reason an import is a task and not a copy
 * in a request handler: `AddIndependent` is what sends the new file through
 * `OutputFileReconciler` to `LiveFileRegistrar`, the one path that gives it durable
 * identity. Without it the file lands on disk and the library never learns it exists
 * until the next scan walks that folder.
 */
    public function testAnImportedFileIsDeclaredForRegistration(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $outcome = $this->runImport($src);

        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind);
        self::assertSame($newPath, $outcome->outputs[0]->path);
    }

    public function testAMoveTakesTheSourceWithIt(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $outcome = $this->runImport($src);

        self::assertTrue($outcome->changed);
        self::assertFileExists($newPath);
        self::assertFileDoesNotExist($src);
    }

    /**
     * A moving import writes down each move and the folders it made, so its Undo takes each file back
     * to the folder it was dropped from and removes only those folders. A copying import moves
     * nothing, so it writes nothing down and offers no Undo.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([ImportPlan::MODE_MOVE])]
    #[\PHPUnit\Framework\Attributes\TestWith([ImportPlan::MODE_COPY])]
    public function testAMovingImportWritesDownItsMovesAndTheFoldersItMadeForUndo(string $mode): void
    {
        $src = \App\Core\Utils\PathNormalizer::normalize($this->makeFile('drop/Show/a.mkv'));
        $library = \App\Core\Utils\PathNormalizer::normalize($this->libRoot);
        $newPath = $library . '/Show/Season 01/a.mkv';
        $this->seed($mode, $src, $newPath, $library);
        $file = new TaskRunFile($src);
        $batch = new \App\Tasks\Batch\Models\BatchContext([$file]);
        $appended = [];
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item) use (&$appended): Result {
            $appended[] = [$list, $item];

            return Result::success();
        });
        $batch->setResultRecorder(new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));

        $this->task()->processBatch($batch);

        self::assertFileExists($newPath);
        self::assertSame($mode === ImportPlan::MODE_MOVE ? [
            [\App\Tasks\User\Rename\RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]],
            [\App\Tasks\User\Rename\RenameMoveList::LIST_KEY, ['old_path' => $src, 'new_path' => $newPath]],
            [\App\Tasks\User\Rename\RenameMoveList::MADE_FOLDERS_KEY, ['path' => $library . '/Show']],
            [\App\Tasks\User\Rename\RenameMoveList::MADE_FOLDERS_KEY, ['path' => $library . '/Show/Season 01']],
        ] : [], $appended);
    }

    /**
     * A moving import knows where each file goes from its plan, so a batch writes the moves of its files down
     * with one sync before the first of them moves, which a worker killed at any point then leaves in the
     * list for Undo, and each file's own step writes no move again.
     */
    public function testAMovingImportWritesTheMovesOfABatchDownBeforeTheFirstFileMoves(): void
    {
        $src = \App\Core\Utils\PathNormalizer::normalize($this->makeFile('drop/Show/a.mkv'));
        $library = \App\Core\Utils\PathNormalizer::normalize($this->libRoot);
        $newPath = $library . '/Show/Season 01/a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath, $library);
        $appended = [];
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item, bool $isSynced = false) use (&$appended): Result {
            $appended[] = [$list, $item, $isSynced];

            return Result::success();
        });
        $recorder = new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
        $task = $this->task();

        self::assertTrue($task->writeMovesAhead([$src], $recorder)->isSuccess());
        $moves = static function () use (&$appended): array {
            return array_values(array_filter($appended, static fn(array $append): bool => $append[0] === \App\Tasks\User\Rename\RenameMoveList::LIST_KEY));
        };
        self::assertSame([[\App\Tasks\User\Rename\RenameMoveList::LIST_KEY, ['old_path' => $src, 'new_path' => $newPath], true]], $moves(), 'the move is on the disk before the file moves');

        $batch = new \App\Tasks\Batch\Models\BatchContext([new TaskRunFile($src)]);
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);

        self::assertFileExists($newPath);
        self::assertCount(1, $moves(), 'the file\'s own step writes no move again');
    }

    /**
     * A moving import of three videos with a subtitle beside each, written down ahead, is killed at each
     * point a worker can be killed at: before the batch is written down, between that write and the first
     * move, before each video and each subtitle moves, and after the batch. The list a kill leaves, every
     * write up to the last one synced, holds every file that moved, so Undo puts each back, and an entry of
     * a file that did not move is one Undo reads as never made.
     */
    public function testAMovingImportKilledAtEachPointLeavesUndoKnowingEveryFileThatMoved(): void
    {
        $library = \App\Core\Utils\PathNormalizer::normalize($this->libRoot);
        $videos = [];
        $moves = [];
        $entries = [];
        foreach ([1, 2, 3] as $number) {
            $video = \App\Core\Utils\PathNormalizer::normalize($this->makeFile("drop/Show/e$number.mkv"));
            $subtitle = \App\Core\Utils\PathNormalizer::normalize($this->makeFile("drop/Show/e$number.en.srt"));
            $videos[] = $video;
            $moves[$video] = "$library/Show/Season 01/e$number.mkv";
            $moves[$subtitle] = "$library/Show/Season 01/e$number.en.srt";
            $entries[] = ['path' => $video, 'new_path' => $moves[$video]];
        }
        $plan = ImportPlan::fromArray(['version' => 1, 'mode' => ImportPlan::MODE_MOVE, 'destination_dir' => $library, 'entries' => $entries]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $plan = $plan->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        $this->registry->initialize($plan, array_combine($videos, $plan->entries()));
        $appended = [];
        $results = self::createStub(\App\Tasks\Results\TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(static function (int $jobId, string $group, string $list, array $item, bool $isSynced = false) use (&$appended): Result {
            $appended[] = [$list, $item, $isSynced];

            return Result::success();
        });
        $results->method('groupListItemsStartingWith')->willReturnCallback(static function (string $group, string $list, string $field, string $prefix) use (&$appended): Result {
            $rows = [];
            foreach ($appended as $index => [$of, $item]) {
                if ($of === $list && ($item[$field] ?? '') === $prefix) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $item, 'since' => null];
                }
            }

            return Result::successWithArray($rows);
        });
        $results->method('rewriteGroupListItem')->willReturnCallback(static function (int $jobId, string $group, string $list, int $position) use (&$appended): Result {
            unset($appended[$position]);

            return Result::successWithInt(1);
        });
        $recorder = new \App\Tasks\Results\TaskResultRecorder($results, self::createStub(\App\Tasks\Jobs\TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);
        $killedHere = static function (string $point) use (&$appended, $moves): void {
            $onDisk = [];
            $pending = [];
            foreach ($appended as [$list, $item, $isSynced]) {
                if ($list !== \App\Tasks\User\Rename\RenameMoveList::LIST_KEY) {
                    continue;
                }
                $pending[] = [\App\Core\Utils\Cast::toString($item['old_path'] ?? ''), \App\Core\Utils\Cast::toString($item['new_path'] ?? '')];
                if ($isSynced) {
                    array_push($onDisk, ...$pending);
                    $pending = [];
                }
            }
            clearstatcache();
            foreach ($moves as $old => $new) {
                if (!file_exists($old)) {
                    self::assertContains([$old, $new], $onDisk, basename($old) . ' moved and Undo knows it, killed ' . $point);
                }
            }
            foreach ($onDisk as [$old, $new]) {
                self::assertTrue((!file_exists($old) && file_exists($new)) || \App\Tasks\User\Rename\MoveBackPlan::neverHappened($old, $new), 'Undo moves nothing for ' . basename($old) . ', which did not move, killed ' . $point);
            }
        };
        $points = 0;
        $engine = \Tests\Support\FileTransferFactory::recordingMoves(static function (string $source) use ($killedHere, &$points): void {
            $killedHere('before ' . basename($source) . ' moved');
            $points++;
        });
        $task = $this->task(engine: $engine);

        $killedHere('before the batch was written down');
        self::assertTrue($task->writeMovesAhead($videos, $recorder)->isSuccess());
        $killedHere('between the batch\'s write and its first move');
        $batch = new \App\Tasks\Batch\Models\BatchContext(array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), $videos));
        $batch->setResultRecorder($recorder);
        $task->processBatch($batch);
        $killedHere('after the batch');
        $task->settleMovesAhead();
        $killedHere('after the batch was settled');

        self::assertGreaterThanOrEqual(3, $points, 'each video moved, and each move was a point to kill the run at');
        foreach ($videos as $video) {
            self::assertFileExists($moves[$video]);
        }
    }

    /**
 * A nested destination is the normal case for a dropped folder, and its subtree does
 * not exist yet. This is the test that would have caught `LibraryPathGuard::isWithin()`
 * being used on the entry's own path: it realpath()s and requires an existing directory,
 * so it answers false for every import and the task would refuse itself.
 */
    public function testADestinationSubtreeThatDoesNotExistYetIsCreated(): void
    {
        $src = $this->makeFile('drop/Show/Season 01/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'Show'
            . DIRECTORY_SEPARATOR . 'Season 01' . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath, $this->libRoot);

        $outcome = $this->runImport($src);

        self::assertTrue($outcome->changed);
        self::assertFileExists($newPath);
    }

    /**
     * A script that imports a new series through the API names its folder before the folder is
     * made, which failed "Destination is not inside a library path", so a destination inside a
     * library is taken whether or not it exists yet, and the import makes it.
     */
    public function testADestinationFolderInsideALibraryThatIsNotMadeYetIsMade(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $declared = $this->libRoot . DIRECTORY_SEPARATOR . 'New Show (2026)' . DIRECTORY_SEPARATOR . 'Season 01';
        $newPath = $declared . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath, $declared);

        $outcome = $this->runImport($src);

        self::assertTrue($outcome->changed);
        self::assertFileExists($newPath);
    }

    /**
     * A folder not made yet is inside a library only when the nearest folder above it that exists
     * is, so a folder outside every library, or one that walks out of a library through `..`, is
     * still refused and nothing is made.
     */
    public function testADestinationNotMadeYetOutsideEveryLibraryIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        foreach ([
            $this->tmp . DIRECTORY_SEPARATOR . 'outside' . DIRECTORY_SEPARATOR . 'New Show',
            $this->libRoot . DIRECTORY_SEPARATOR . 'New Show' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'escaped',
        ] as $declared) {
            $newPath = $declared . DIRECTORY_SEPARATOR . 'a.mkv';
            $this->seed(ImportPlan::MODE_COPY, $src, $newPath, $declared);

            $result = $this->task()->processItem($this->taskRunFile($src));

            self::assertTrue($result->isFailure());
            self::assertStringStartsWith('The destination folder is outside every library', $result->getMessage());
            self::assertDirectoryDoesNotExist($declared);
        }
        self::assertDirectoryDoesNotExist($this->tmp . DIRECTORY_SEPARATOR . 'escaped');
    }

    /**
 * A destination outside every library is a FAILURE, not a skip. Reported as a skip,
 * a whole import of files nobody can find would finish green.
 */
    public function testADestinationOutsideEveryLibraryFails(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $outside = $this->tmp . DIRECTORY_SEPARATOR . 'outside';
        mkdir($outside, 0777, true);
        $newPath = $outside . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath, $outside);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('The destination folder is outside every library', $result->getMessage());
        self::assertFileDoesNotExist($newPath);
    }

    /**
 * The plan says one destination and the entry names another. A hand-edited or
 * mis-authored plan. Refused rather than performed, because `destination_dir` is what a
 * person reviewing the persisted job row will have read.
 */
    public function testAnEntryThatEscapesTheDeclaredDestinationFails(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $declared = $this->libRoot . DIRECTORY_SEPARATOR . 'movies';
        mkdir($declared, 0777, true);
        $elsewhere = $this->libRoot . DIRECTORY_SEPARATOR . 'music' . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $elsewhere, $declared);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('outside the plan', $result->getMessage());
        self::assertFileDoesNotExist($elsewhere);
    }

    /** A stored plan that names a key in a private folder copies nothing, as a retry runs it without a preview. */
    public function testASourceInAPrivateFolderFails(): void
    {
        $src = $this->makeFile('home/.ssh/id_ed25519');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'id_ed25519';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('because it is in a folder that holds keys, passwords, or browser data', $result->getMessage());
        self::assertFileDoesNotExist($newPath);
        self::assertFileExists($src);
    }

    /** A source that became a link to a private folder after the preview is refused at the read. */
    public function testASourceThatLinksIntoAPrivateFolderFails(): void
    {
        $key = $this->makeFile('home/.ssh/id_ed25519');
        $src = $this->tmp . DIRECTORY_SEPARATOR . 'drop' . DIRECTORY_SEPARATOR . 'film.mkv';
        mkdir(dirname($src), 0777, true);
        if (!@symlink($key, $src)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'film.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('a folder that holds keys, passwords, or browser data', $result->getMessage());
        self::assertFileDoesNotExist($newPath);
    }

    public function testAnExistingDestinationIsSkippedRatherThanOverwritten(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        file_put_contents($newPath, 'the file that was already there');
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $logger = new \Tests\Support\Logging\SpyLogger();
        $result = $this->task(logger: $logger)->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $this->assertNormalLog($logger, 'The destination already contains this file name, so the file is skipped.');
        self::assertContains('Destination: ' . PathNormalizer::forDisplay($newPath), $logger->messagesAt(\App\Core\Models\LogLevel::Debug));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('the file that was already there', file_get_contents($newPath));
        // And a skipped MOVE must not have deleted the source on the way past.
        self::assertFileExists($src);
    }

    /** A move import that ended after its copy took the name and before the source went is finished. */
    public function testAMoveImportThatStoppedAfterItsCopyIsFinished(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        touch($src, 1_700_000_000);
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        copy($src, $newPath);
        touch($newPath, 1_700_000_000);
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        // A move leaves its copy and its source only between two disks.
        $result = $this->refusingToRename()->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        self::assertTrue($outcome->changed);
        self::assertFileDoesNotExist($src);
        self::assertFileExists($newPath);
    }

    /** A move import that ended between the rename aside of its source and the delete is finished too. */
    public function testAMoveImportThatStoppedBeforeItRemovedTheSetAsideSourceIsFinished(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        touch($src, 1_700_000_000);
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        copy($src, $newPath);
        touch($newPath, 1_700_000_000);
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $result = $this->refusingToRename()->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        self::assertTrue($outcome->changed);
        self::assertSame([], array_values(array_diff((array) scandir(dirname($src)), ['.', '..'])));
        self::assertFileExists($newPath);
    }

    /** A moving import's set-aside sources take their names back before the run looks for its files, and a copying import's do not. */
    public function testOnlyAMovingImportRestoresItsPlannedSources(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';

        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);
        $copyPlan = $this->registry->getPlan();
        self::assertInstanceOf(ImportPlan::class, $copyPlan);
        $this->refusingToRename()->restorePlannedSources($copyPlan);
        self::assertFileDoesNotExist($src);

        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);
        $movePlan = $this->registry->getPlan();
        self::assertInstanceOf(ImportPlan::class, $movePlan);
        $this->refusingToRename()->restorePlannedSources($movePlan);
        self::assertSame(['a.mkv'], array_values(array_diff((array) scandir(dirname($src)), ['.', '..'])));
    }

    /** A copy import reads its source and never renames it, so a set-aside file there stays. */
    public function testACopyImportLeavesASetAsideFileAlone(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        rename($src, $src . '.1a2b3c4d.move-finishing');
        $this->seed(ImportPlan::MODE_COPY, $src, $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv');

        self::assertTrue($this->runImport($src)->isSkipped());
        self::assertSame(['a.mkv.1a2b3c4d.move-finishing'], array_values(array_diff((array) scandir(dirname($src)), ['.', '..'])));
    }

    public function testAVanishedSourceIsSkipped(): void
    {
        $src = $this->tmp . DIRECTORY_SEPARATOR . 'drop' . DIRECTORY_SEPARATOR . 'gone.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $this->libRoot . DIRECTORY_SEPARATOR . 'gone.mkv');

        $outcome = $this->runImport($src);

        self::assertTrue($outcome->isSkipped());
    }

    /**
 * THE CROSS-VOLUME MOVE. The only code in this feature that can destroy a file.
 *
 * A download on C: and a library on a NAS is the ordinary shape of an import, so
 * `rename()` failing is expected rather than exotic, and the fallback copies and then
 * unlinks. Everything about that path is invisible to a test working in one temp
 * directory, which always takes the `rename()` branch. Hence the `renameFile()` seam.
 */
    public function testAMoveAcrossVolumesCopiesThenRemovesTheSource(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $result = $this->refusingToRename()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($newPath);
        self::assertSame('content', file_get_contents($newPath));
        self::assertFileDoesNotExist($src);
    }

    /**
 * AND THE ORDER IS THE WHOLE OF IT. When the copy cannot be made, the source must
 * still be there. A move that unlinked first, or unlinked on an unverified copy, would
 * leave the user with no version of the file at all, and PHP would report it as `false`.
 *
 * The failing copy is injected rather than contrived on disk: every setup that makes a
 * real `copy()` fail (a destination that exists, a directory in the way, a source that is
 * not a file) is refused by a guard ABOVE the copy, so the ordering below would never be
 * reached. See the note in {@see \App\Tasks\User\Manage\ImportFiles::processItem()} on where
 * the ordering lives.
 */
    public function testAMoveThatCannotCopyLeavesTheSourceAlone(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $result = $this->refusingToRename(copyFails: true)->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertFileExists($src, 'A move that could not copy must never have removed the source.');
        self::assertFileDoesNotExist($newPath);
    }

    /**
     * A copy import asks the library's disk for the room of its copy first, as every output asks,
     * so a video keeps the margin free beside it and a disk without it is refused with the sentence
     * that names its folder.
     */
    public function testACopyImportToADiskWithoutRoomIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $result = $this->task(engine: FileTransferFactory::sameDeviceWithFreeSpace((float) (filesize($src) + 1024 * 1024)))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('and Tabularr keeps 256 MB free beside each output it writes, so the copy of', (string) $result->getCause()?->getMessage());
        self::assertFileDoesNotExist($newPath);
        self::assertFileExists($src);
    }

    /** A move to another drive is a copy, so it asks the same, and the source stays. */
    public function testAMoveImportToAnotherDriveWithoutRoomIsRefused(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $result = $this->refusingToRename(free: (float) (filesize($src) + 1024 * 1024))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('and Tabularr keeps 256 MB free beside each output it writes, so the copy of', (string) $result->getCause()?->getMessage());
        self::assertFileDoesNotExist($newPath);
        self::assertFileExists($src);
    }

    /** A move on one drive is a rename, which needs no room, so a full disk takes it. */
    public function testAMoveImportOnOneDriveNeedsNoRoom(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $result = $this->task(engine: FileTransferFactory::sameDeviceWithFreeSpace(0.0))->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($newPath);
    }

    public function testADryRunWritesNothing(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);

        $result = $this->task(dryRun: true)->processItem($this->taskRunFile($src));

        self::assertTrue($result->isSuccess());
        self::assertSame('Would move', $result->getValue()->report?->details[2]->text);
        self::assertFileDoesNotExist($newPath);
        self::assertFileExists($src);
    }

    public function testAFileWithNoPlanEntryIsSkipped(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $other = $this->makeFile('drop/b.mkv');
        $this->seed(ImportPlan::MODE_COPY, $other, $this->libRoot . DIRECTORY_SEPARATOR . 'b.mkv');

        $outcome = $this->runImport($src);

        self::assertTrue($outcome->isSkipped());
    }

    // helpers

    /** An import reports its destination and whether the source moved or was copied. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $case): void
    {
        $source = $this->makeFile('drop/a.mkv');
        $folder = $this->libRoot . '/show';
        mkdir($folder);
        $mode = str_contains($case, 'move') ? ImportPlan::MODE_MOVE : ImportPlan::MODE_COPY;
        $target = $folder . '/a.mkv';
        if ($case !== 'unplanned') {
            $this->seed($mode, $source, $target, $this->libRoot);
        }
        if ($case === 'missing') {
            unlink($source);
        }
        if ($case === 'occupied') {
            file_put_contents($target, 'occupant');
        }
        $result = $this->task(dryRun: str_starts_with($case, 'dry'))->processItem($this->taskRunFile($source));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        $skip = in_array($case, ['unplanned', 'missing', 'occupied'], true);
        $dry = str_starts_with($case, 'dry');
        self::assertSame($skip ? \App\Tasks\Batch\Results\ItemResolution::Skipped : \App\Tasks\Batch\Results\ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame(!$skip && !$dry, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame(match ($case) {
            'unplanned' => 'No plan entry for this file',
            'missing' => 'Source file is missing on disk',
            'occupied' => 'A file with the same name already exists at the destination',
            default => $dry ? 'Would import to show' : 'Imported to show',
        }, $outcome->report?->summary);
        if (!$skip) {
            self::assertSame('Destination', $outcome->report->details[0]->label);
            self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Added, $outcome->report->details[0]->tone);
            self::assertSame([['text' => 'a.mkv', 'title' => $target]], $outcome->report->details[0]->items);
            self::assertSame(($dry ? 'Would ' : '') . ($dry ? $mode : ($mode === ImportPlan::MODE_MOVE ? 'Moved' : 'Copied')), $outcome->report->details[2]->text);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportCases(): iterable
    {
        foreach (['copy', 'move', 'dry copy', 'dry move', 'unplanned', 'missing', 'occupied'] as $case) {
            yield $case => [$case];
        }
    }

    /** Import failures group by cause while their destination paths remain in Details. */
    #[\PHPUnit\Framework\Attributes\DataProvider('reportFailureCases')]
    public function testImportFailuresCarryTheirCause(string $case): void
    {
        $source = $this->makeFile('drop/a.mkv');
        $declared = $this->libRoot;
        $target = $this->libRoot . '/nested/a.mkv';
        if ($case === 'outside library') {
            $declared = $this->tmp . '/outside';
            mkdir($declared);
            $target = $declared . '/a.mkv';
        }
        if ($case === 'outside plan') {
            $declared = $this->libRoot . '/declared';
            mkdir($declared);
        }
        if ($case === 'folder failure') {
            file_put_contents($this->libRoot . '/nested', 'blocker');
        }
        $this->seed($case === 'move failure' ? ImportPlan::MODE_MOVE : ImportPlan::MODE_COPY, $source, $target, $declared);
        if ($case === 'wrong plan') {
            $entry = $this->registry->entryForPath($source);
            self::assertNotNull($entry);
            $this->registry->initialize(new \stdClass(), [$source => $entry]);
        }
        $task = in_array($case, ['copy failure', 'move failure'], true) ? $this->refusingToRename(true) : $this->task();
        $result = $task->processItem($this->taskRunFile($source));
        self::assertTrue($result->isFailure());
        $report = \App\Tasks\Batch\Results\FileReport::failure($result);
        self::assertSame(match ($case) {
            'outside library' => 'The destination folder is outside every library',
            'outside plan' => "Entry lands outside the plan's destination folder",
            'folder failure' => 'Could not create the destination folder',
            'wrong plan' => 'Plan is missing or of the wrong type',
            default => 'Could not import the file',
        }, $report->summary);
        self::assertStringNotContainsString($source, $report->summary);
        self::assertStringNotContainsString($target, $report->summary);
        self::assertSame('content', file_get_contents($source));
        if ($case !== 'wrong plan') {
            self::assertNotEmpty($report->details);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportFailureCases(): iterable
    {
        foreach (['outside library', 'outside plan', 'folder failure', 'wrong plan', 'copy failure', 'move failure'] as $case) {
            yield $case => [$case];
        }
    }

    public function testADeepDestinationFitsTheFileNameAndKeepsEveryFolder(): void
    {
        $source = $this->makeFile('src/' . str_repeat('Title', 24) . '.mkv');
        $folder = \App\Core\Utils\PathNormalizer::normalize($this->libRoot) . '/deep/' . str_repeat('folder', 6);
        $this->seed(ImportPlan::MODE_COPY, $source, $folder . '/' . basename($source), $this->libRoot);
        $policy = \Tests\Support\Config\FixedLongNameConfig::policy('fit_windows_paths', strlen($folder) + 65);
        $task = $this->task(policy: $policy);
        $result = $task->processItem($this->taskRunFile($source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertTrue($outcome->changed);
        $actual = $outcome->outputs[0]->path;
        self::assertSame($folder, dirname($actual));
        self::assertNotSame(basename($source), basename($actual));
        self::assertFileExists($actual);
        self::assertFileExists($source);
        self::assertLessThanOrEqual(strlen($folder) + 65, strlen($actual) + 10);
        self::assertNotNull($outcome->report);
        self::assertStringContainsString(basename($source), $outcome->report->toLogLine());
        self::assertStringContainsString(basename($actual), $outcome->report->toLogLine());
        self::assertSame($actual, $this->registry->destinationFor($source, 'unfitted'));
    }

    private function runImport(string $src): ProcessOutcome
    {
        $result = $this->task()->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        return $outcome;
    }

    // The post-import broadcast

    // An import must not call `afterCopy($destinations, true)`. That would ask every
    // connection about every dropped file, with no surface offering the choice. The drop
    // dialog spends its two buttons on "Copy here / Move here", so the flag resolves through
    // the engine baseline plus each connection's Scan Requests.

    /** Run one real copy through the task and let afterRun() fire the broadcast. */
    private function importOneFile(LibraryChangeBroadcaster $broadcaster, bool $ask): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'movies' . DIRECTORY_SEPARATOR . 'a.mkv';
        mkdir(dirname($newPath), 0777, true);
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $task = $this->task(false, $broadcaster, $ask);
        // The per-item Result is not this test's subject, but it must have succeeded for
        // afterRun() to have a destination to announce. So assert it rather than drop it.
        self::assertTrue($task->processItem($this->taskRunFile($src))->isSuccess());
        $task->afterRun();
    }

    /**
     * A drop is one launch, so a file the run deferred because it was still being written
     * has no next run unless the task queues one. It goes back on the queue alone, with a
     * start time, in the same mode and to the same destination.
     */
    public function testAFileTheRunDeferredIsQueuedAgainToWaitForIt(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath);
        $state = new ProcessState();
        $state->incrementTotalDeferred(path: $src);

        $captured = null;
        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launch');
        $taskHandler->expects(self::once())->method('launchDelayed')
            ->willReturnCallback(function (array $input, int $delay) use (&$captured): Result {
                $captured = ['input' => $input, 'delay' => $delay];

                return Result::successWithArray(['job_id' => 9, 'not_before' => '2026-11-09 12:00:00']);
            });

        $this->task(taskHandler: $taskHandler, processState: $state)->afterRun();

        self::assertIsArray($captured);
        $plan = $captured['input']['plan'];
        self::assertIsArray($plan);
        self::assertSame(ImportPlan::MODE_MOVE, $plan['mode']);
        self::assertSame([['path' => $src, 'new_path' => $newPath]], $plan['entries']);
        self::assertSame(1, $plan['wait_round']);
        self::assertGreaterThan(0, $captured['delay']);
        self::assertFileDoesNotExist($newPath, 'Queuing the file again must not import it now.');
    }

    /**
     * A Stop that the run read between two files ends the loop without a signal, so the run's
     * closing steps still run. The person stopped the import, so the files that were still
     * being written are not queued for another round.
     */
    public function testAStoppedRunDoesNotQueueItsDeferredFilesAgain(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $this->seed(ImportPlan::MODE_MOVE, $src, $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv');
        $state = new ProcessState();
        $state->incrementTotalDeferred(path: $src);

        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launchDelayed');
        $taskHandler->expects(self::never())->method('launch');
        $deadline = $this->deadlineOfAJob(new SettableMonotonicClock(), static fn(): bool => true);

        $this->task(taskHandler: $taskHandler, processState: $state, deadline: $deadline)->afterRun();

        self::assertFileExists($src, 'A stopped import leaves the waiting file where it is.');
    }

    public function testARunThatDeferredNothingQueuesNothing(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $this->seed(ImportPlan::MODE_COPY, $src, $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv');

        $taskHandler = $this->createMock(TaskHandler::class);
        $taskHandler->expects(self::never())->method('launchDelayed');
        $taskHandler->expects(self::never())->method('launch');

        $this->task(taskHandler: $taskHandler)->afterRun();
    }

    public function testAnImportPushesToBothWhenTheRunAsksForBoth(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterCopy')->with(self::anything(), true);

        $this->importOneFile($broadcaster, true);
    }

    /**
 * THE HALF THAT WAS BROKEN. The destinations still reach the broadcaster. The
 * files really did land. But both flags are false, so nothing is sent anywhere.
 */
    public function testAnImportPushesNowhereWhenTheRunAsksForNeither(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterCopy')->with(self::anything(), false);

        $this->importOneFile($broadcaster, false);
    }

    /** A dry run copies nothing, so there are no destinations and nothing to announce. */
    public function testADryRunBroadcastsNothing(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');

        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'movies' . DIRECTORY_SEPARATOR . 'a.mkv';
        mkdir(dirname($newPath), 0777, true);
        $this->seed(ImportPlan::MODE_COPY, $src, $newPath);

        $task = $this->task(true, $broadcaster, true);
        // A dry run's Result is a NoOp, NOT a success. `isSuccess()` is false for it.
        // Asserting the specific dry-run status is also what makes this test say something:
        // `isNoOp()` alone would pass for any no-op at all, including a refusal that never
        // reached the dry-run branch, and then "nothing was broadcast" would be true for
        // the wrong reason.
        self::assertTrue($task->processItem($this->taskRunFile($src))->getValue()->wouldChange);
        $task->afterRun();
    }

    private function seed(string $mode, string $src, string $newPath, ?string $destinationDir = null): void
    {
        $planResult = ImportPlan::fromArray([
            'version'         => 1,
            'mode'            => $mode,
            'destination_dir' => $destinationDir ?? dirname($newPath),
            'entries'         => [['path' => $src, 'new_path' => $newPath]],
        ]);
        self::assertTrue($planResult->isSuccess(), $planResult->getMessage());
        $plan = $planResult->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        $this->registry->initialize($plan, [$src => $plan->entries()[0]]);
    }


    /** A blocked destination fails before an import declares a changed file. */
    public function testBlockedDestinationFailsWithoutRemovingTheSource(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $blocker = $this->makeFile('lib/blocker');
        $newPath = $blocker . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed(ImportPlan::MODE_MOVE, $src, $newPath, $this->libRoot);

        $result = $this->task()->processItem($this->taskRunFile($src));

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('content', file_get_contents($src));
        self::assertSame('content', file_get_contents($blocker));
    }

    /** Both import modes stop when another run holds the source claim. */
    #[\PHPUnit\Framework\Attributes\DataProvider('claimedImportModes')]
    public function testClaimRefusalPreservesBothImportModes(string $mode): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed($mode, $src, $newPath);
        $task = $this->task();
        $file = $this->taskRunFile($src);
        $this->denyMutation($task, $file);

        $result = $task->processItem($file);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame('content', file_get_contents($src));
        self::assertFileDoesNotExist($newPath);
    }

    /**
     * A file whose claim is refused leaves no folder made for it, as a refused move leaves none, so
     * the next file of the import that goes there makes the folder and writes it down for Undo.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('claimedImportModes')]
    public function testAFileRefusedAtItsClaimLeavesNoFolderMadeForIt(string $mode): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $made = $this->libRoot . DIRECTORY_SEPARATOR . 'Show';
        $this->seed($mode, $src, $made . DIRECTORY_SEPARATOR . 'Season 01' . DIRECTORY_SEPARATOR . 'a.mkv', $this->libRoot);
        $task = $this->task();
        $file = $this->taskRunFile($src);
        $this->denyMutation($task, $file);

        $result = $task->processItem($file);

        self::assertSame([true, true, false], [$result->isRuntimeFailure(), is_file($src), is_dir($made)]);
    }

    /** @return array<string, array{string}> */
    public static function claimedImportModes(): array
    {
        return ['copy' => [ImportPlan::MODE_COPY], 'move' => [ImportPlan::MODE_MOVE]];
    }

    /** Both import modes preserve source time and declare one independent output. */
    #[\PHPUnit\Framework\Attributes\DataProvider('claimedImportModes')]
    public function testImportKeepsModificationTimeAndOutputIdentity(string $mode): void
    {
        $src = $this->makeFile('drop/a.mkv');
        touch($src, 1_700_000_000);
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed($mode, $src, $newPath);

        $outcome = $this->runImport($src);

        clearstatcache();
        self::assertSame(1_700_000_000, filemtime($newPath));
        self::assertSame($mode === ImportPlan::MODE_COPY, is_file($src));
        self::assertTrue($outcome->changed);
        self::assertCount(1, $outcome->outputs);
        self::assertSame(OutputKind::AddIndependent, $outcome->outputs[0]->kind);
    }

    /** A dry import leaves existing bytes intact and sends no completion notification. */
    #[\PHPUnit\Framework\Attributes\DataProvider('claimedImportModes')]
    public function testDryImportSuppressesCompletionForExistingDestinations(string $mode): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . DIRECTORY_SEPARATOR . 'a.mkv';
        $this->seed($mode, $src, $newPath);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $broadcaster->expects(self::never())->method('afterMoveOrRename');
        $task = $this->task(dryRun: true, broadcaster: $broadcaster);

        $result = $task->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($newPath);
        file_put_contents($newPath, 'content');
        $task->afterRun();

        self::assertSame('content', file_get_contents($src));
        self::assertSame('content', file_get_contents($newPath));
    }

    /** Dry imports create no destination directory in either mode. */
    #[\PHPUnit\Framework\Attributes\DataProvider('claimedImportModes')]
    public function testDryRunWithMissingParents(string $mode): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $dest = $this->libRoot . DIRECTORY_SEPARATOR . 'absent' . DIRECTORY_SEPARATOR . 'nested';
        $this->seed($mode, $src, $dest . DIRECTORY_SEPARATOR . 'a.mkv', $this->libRoot);
        $result = $this->task(dryRun: true)->processItem($this->taskRunFile($src));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->wouldChange);
        self::assertSame('Would import to absent/nested', $result->getValue()->report?->summary);
        self::assertSame($mode === ImportPlan::MODE_MOVE ? 'Would move' : 'Would copy', $result->getValue()->report->details[2]->text);
        self::assertSame('content', file_get_contents($src));
        self::assertFileDoesNotExist($dest . DIRECTORY_SEPARATOR . 'a.mkv');
        self::assertDirectoryDoesNotExist(dirname($dest));
    }

    private function task(
        bool                      $dryRun = false,
        ?LibraryChangeBroadcaster $broadcaster = null,
        bool                      $ask = false,
        ?\App\Core\Files\LongNamePolicy $policy = null,
        ?LoggerInterface $logger = null,
        ?TaskHandler $taskHandler = null,
        ?ProcessState $processState = null,
        ?TaskDeadline $deadline = null,
        ?FileTransfer $engine = null,
    ): ImportFiles {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        // It defaults to false, matching the engine baseline: an import that was never
        // told to push must not. See docs/CONNECTIONS.md "Scan requests".
        $runOptions->method('isAskConnectionsToRescan')->willReturn($ask);

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));
        $guard = new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        return new ImportFiles(
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            $guard,
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
            $this->guardedTransfer($this->tmp, $engine ?? FileTransferFactory::sameDevice()),
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner($policy ?? \Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
            processState: $processState ?? new ProcessState(),
            importLauncher: $this->launcher($config, $taskHandler),
            deadline: $deadline ?? new TaskDeadline(new SettableMonotonicClock()),
            fileRecords: $this->fileRecords(),
        );
    }

    /**
 * The task wired to an engine that has been told the two paths are on different
 * filesystems. Which is what a cross-volume import looks like from PHP: no exception,
 * no message, just a `rename()` that returns `false`.
 *
 * The stand-in is on {@see DeviceIdentity}, not on the task: since the ladder moved
 * into {@see FileTransfer}, this class has no seam of its own to override, and the
 * destructive half is reached by telling the engine the truth about a filesystem the development
 * host does not have. `$copyFails` goes one step further and refuses every write, which
 * is the ordering assertion. A move that cannot copy must never have removed the
 * source.
 */
    /** An import that fails takes away the folders it made for the file, so a refused move leaves nothing behind. */
    public function testAFailedImportRemovesTheFoldersItMadeForTheFile(): void
    {
        $source = $this->makeFile('drop/a.mkv');
        $this->seed(ImportPlan::MODE_MOVE, $source, $this->libRoot . '/Show/Season 01/a.mkv', $this->libRoot);

        $result = $this->refusingToRename(true)->processItem($this->taskRunFile($source));

        self::assertTrue($result->isFailure());
        self::assertFileExists($source);
        self::assertDirectoryDoesNotExist($this->libRoot . '/Show');
        self::assertDirectoryExists($this->libRoot);
    }

    /**
     * A move import of a video and its read-only subtitle to another drive on Windows refuses
     * both, in either order, because Windows does not delete the subtitle after its copy and the
     * video would arrive without it. A copy import leaves the sources, so it takes both.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testAReadOnlySubtitleKeepsItsVideoOutOfAMoveImportToAnotherDrive(): void
    {
        $video = $this->makeFile('drop/Show - S01E01.mkv');
        $subtitle = $this->makeFile('drop/Show - S01E01.en.srt');
        $plan = ImportPlan::fromArray(['version' => 1, 'mode' => ImportPlan::MODE_MOVE, 'destination_dir' => $this->libRoot, 'entries' => [
            ['path' => $subtitle, 'new_path' => $this->libRoot . '/Show - S01E01.en.srt'],
            ['path' => $video, 'new_path' => $this->libRoot . '/Show - S01E01.mkv'],
        ]])->getValue();
        self::assertInstanceOf(ImportPlan::class, $plan);
        $this->registry->initialize($plan, [$subtitle => $plan->entries()[0], $video => $plan->entries()[1]]);
        chmod($subtitle, 0444);
        $task = $this->refusingToRename();

        try {
            $first = $task->processItem($this->taskRunFile($subtitle));
            $second = $task->processItem($this->taskRunFile($video));
        } finally {
            chmod($subtitle, 0666);
        }

        self::assertSame([true, true], [$first->isFailure(), $second->isFailure()]);
        $cause = $second;
        $messages = [];
        for (; $cause !== null; $cause = $cause->getCause()) {
            $messages[] = $cause->getMessage();
        }
        self::assertStringContainsString($subtitle . ' has the read-only attribute', implode("\n", $messages));
        self::assertSame([true, true], [is_file($video), is_file($subtitle)]);
        self::assertSame([], array_values(array_diff(scandir($this->libRoot) ?: [], ['.', '..'])), 'nothing reached the library');
    }

    private function refusingToRename(bool $copyFails = false, ?float $free = null): ImportFiles
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn(false);

        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$this->libRoot]));

        return new ImportFiles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            new LibraryPathGuard(
                $libraryRepository,
                self::createStub(LoggerInterface::class),
                self::createStub(ResultHandler::class),
            ),
            self::createStub(LibraryChangeBroadcaster::class),
            $this->guardedTransfer($this->tmp, $free === null ? FileTransferFactory::crossDevice($copyFails) : FileTransferFactory::crossDeviceWithFreeSpace($free)),
            namePlanner: new \App\Tasks\Plans\FileOperationNamePlanner(\Tests\Support\Config\FixedLongNameConfig::policy(), self::createStub(\App\Core\Utils\ResultHandler::class)),
            processState: new ProcessState(),
            importLauncher: $this->launcher($config),
            deadline: new TaskDeadline(new SettableMonotonicClock()),
            fileRecords: $this->fileRecords(),
        );
    }

    /** A real launcher over a stubbed queue. The run never asks it about a busy file. */
    private function launcher(Config $config, ?TaskHandler $taskHandler = null): ImportLauncher
    {
        return new ImportLauncher(
            $taskHandler ?? self::createStub(TaskHandler::class),
            new TaskRegistry(),
            new FileUseInspector([]),
            $config,
            self::createStub(ResultHandler::class),
        );
    }

    private function taskRunFile(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function makeFile(string $relative): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($path, 'content');

        return $path;
    }

    public function testWhatTheMediaManagerRecordsForAFileIsKeptBeforeAMoveAndNotForACopy(): void
    {
        $src = $this->makeFile('drop/a.mkv');
        $newPath = $this->libRoot . '/a.mkv';
        $import = function (string $mode) use ($src, $newPath): Result {
            $this->seed($mode, $src, $newPath);

            return $this->task()->processItem($this->taskRunFile($src));
        };
        $records = $this->fileRecords = new RecordingFileRecords();
        self::assertTrue($import(ImportPlan::MODE_COPY)->isSuccess());
        self::assertSame([], $records->kept);
        unlink($newPath);

        $this->assertRecordsAreKeptBeforeTheRename([$src => $newPath], RenamedFilePlace::Held, static fn() => $import(ImportPlan::MODE_MOVE));
    }
}
