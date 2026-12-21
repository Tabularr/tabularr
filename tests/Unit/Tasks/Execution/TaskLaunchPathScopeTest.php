<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\MediaFileRepository;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\MovePlan;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\NoWaitingScans;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\ToolAvailabilityFactory;

/**
 * A task runs on files in the library, and a launch that names anything else is refused
 * before a job exists.
 *
 * Only two tasks consulted the library roots before this, `copy-files` and `import-files`,
 * and both did it inside their own run. Everything else took whatever `target_paths` it was
 * handed. The engine is reachable from the browser, from `POST /api/v1/tasks` with a
 * `tasks:run` token, from a Servarr webhook and from the CLI, so a task pointed at
 * `C:/Windows` was a way to make the app read, and for a mutating task rewrite, files
 * anywhere the service account could reach.
 *
 * The check sits in {@see TaskHandler}, which is where all four triggers meet and where
 * every source of a target path has already contributed: the request's own list, the ids it
 * resolved, the plan it carried and what the edit-tracks planner compiled. Putting it in a
 * controller would have covered one door.
 *
 * {@see \Tests\Unit\Core\Utils\PathGuardTest} holds the containment rule itself, including
 * the traversal case. This file is about which launches reach it.
 */
#[AllowMockObjectsWithoutExpectations]
final class TaskLaunchPathScopeTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** @var list<string> */
    private const array LIBRARY_ROOTS = ['/media/Movies', '/media/Series'];

    private const string INSIDE = '/media/Movies/Dune (2021)/Dune.mkv';
    private const string DOWNLOADS = '/downloads/complete';
    private const string IN_WORK_FOLDER = self::DOWNLOADS . '/Show.S01E01.srt';
    private const string WAITING = '/work/.tmp/Show.1a2b3c4d.srt';

    /** @var TaskRegistry&Stub */
    private TaskRegistry $registry;
    /** @var TaskJobRepository&Stub */
    private TaskJobRepository $repo;
    /** @var TaskJobLifecycleRepository&Stub */
    private TaskJobLifecycleRepository $lifecycleRepo;
    /** @var TaskQueueRepository&Stub */
    private TaskQueueRepository $queueRepo;
    /** @var QueuedJobGate&Stub */
    private QueuedJobGate $gate;

    /** @var array<string, mixed>|null the payload a job row would have been created from */
    private ?array $createdJob = null;

    protected function setUp(): void
    {
        $this->registry = self::createStub(TaskRegistry::class);
        $this->repo = self::createStub(TaskJobRepository::class);
        $this->lifecycleRepo = self::createStub(TaskJobLifecycleRepository::class);
        $this->queueRepo = self::createStub(TaskQueueRepository::class);
        $this->gate = self::createStub(QueuedJobGate::class);
        $this->createdJob = null;

        $this->registry->method('mutatingTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->lifecycleRepo->method('reconcileOrphanedActiveJobs')->willReturn(Result::successWithInt(0));
        $this->lifecycleRepo->method('createJob')->willReturnCallback(function (array $payload): Result {
            /** @var array<string, mixed> $payload */
            $this->createdJob = $payload;

            return Result::successWithInt(900);
        });

        $this->repo->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->repo->method('getById')->willReturn(Result::successWithObject(self::assertSucceeded(TaskJob::fromRow([
            'id'                => 900,
            'task_key'           => TaskKeys::of(ConvertToMkv::class),
            'status'            => 'queued',
            'target_paths_json' => json_encode([self::INSIDE]),
        ]))));
        $this->queueRepo->method('countRunningByTaskKey')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('countTotalRunningWorkers')->willReturn(Result::successWithInt(0));
        $this->queueRepo->method('hasActiveJobForPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->method('hasActiveJobForAnyPath')->willReturn(Result::successWithBool(false));
        $this->queueRepo->method('findQueuedDuplicateJob')->willReturn(Result::successWithInt(0));
        $this->gate->method('allTaskKeys')->willReturn([TaskKeys::of(ConvertToMkv::class)]);
        $this->gate->method('claimNextEligible')->willReturn(null);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function outsidePaths(): iterable
    {
        yield 'a system directory' => ['C:/Windows/System32'];
        yield 'a posix system file' => ['/etc/passwd'];
        yield 'traversal out of a root' => ['/media/Movies/../../etc/shadow'];
        yield 'a sibling sharing a prefix' => ['/media/Movies2/Elsewhere.mkv'];
        yield 'the data root' => ['/srv/tabularr/data/config.json'];
    }

    #[DataProvider('outsidePaths')]
    public function testALaunchNamingAPathOutsideTheLibraryIsRefused(string $path): void
    {
        $this->registry->method('get')->willReturn($this->definition());

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [$path],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('only runs on files in your library', $result->getMessage());
        self::assertNull($this->createdJob, 'A refused launch must not create a job.');
    }

    /**
     * A refused launch is one warning, the returned refusal its caller logs, so it is one
     * Events row. The handler's own line with the paths is a notice.
     */
    public function testARefusedLaunchIsOneWarningOnceItsCallerLogsIt(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $logger = new \Tests\Support\Logging\SpyLogger();

        $this->handler(logger: $logger)->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => ['/media/Traps/No-such-folder'],
        ])->log(new ResultHandler($logger), 'TasksController::launch');

        self::assertCount(1, $logger->messagesAt(\App\Core\Models\LogLevel::Warning));
        self::assertStringContainsString('only runs on files in your library', $logger->messagesAt(\App\Core\Models\LogLevel::Warning)[0]);
        self::assertCount(1, $logger->messagesAt(\App\Core\Models\LogLevel::Notice));
    }

    /**
     * One bad path spoils the launch rather than being quietly dropped.
     *
     * Filtering the list instead would run the task on the rest and report success, and the
     * caller would never learn that what it asked for is not what happened.
     */
    public function testOneOutsidePathRefusesTheWholeLaunch(): void
    {
        $this->registry->method('get')->willReturn($this->definition());

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::INSIDE, 'C:/Windows/System32/calc.exe'],
        ]);

        self::assertTrue($result->isFailure());
        self::assertNull($this->createdJob);
    }

    /**
     * A task that takes files out of the library refuses a library folder at its launch, in
     * words that say what to choose instead, and takes the folder of one title (S14).
     */
    public function testATaskThatRemovesFilesRefusesAWholeLibraryAtItsLaunch(): void
    {
        $this->registry->method('get')->willReturn($this->definition(removesFiles: true));

        $refused = $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/media/Movies']]);

        self::assertTrue($refused->isFailure());
        self::assertSame('Convert to MKV takes files, or the folder of one title, and /media/Movies holds a whole library. Choose the titles to move to the trash.', $refused->getMessage());
        self::assertNull($this->createdJob);

        $title = $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/media/Movies/Dune (2021)']]);
        self::assertTrue($title->isSuccess(), $title->getMessage());
    }

    /** A task that keeps its files may still be pointed at a whole library. */
    public function testATaskThatKeepsItsFilesTakesAWholeLibrary(): void
    {
        $this->registry->method('get')->willReturn($this->definition());

        self::assertTrue($this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/media/Movies']])->isSuccess());
    }

    public function testALaunchInsideTheLibraryStillRuns(): void
    {
        $this->registry->method('get')->willReturn($this->definition());

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => [self::INSIDE],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob);
    }

    /**
     * A launch with no targets at all is a whole-library sweep and is not what this guards.
     * Refusing it would stop every scheduled maintenance task on the install.
     */
    public function testALaunchWithNoTargetsIsUntouched(): void
    {
        $this->registry->method('get')->willReturn($this->definition());

        $result = $this->handler()->launch(['task_key' => TaskKeys::of(ConvertToMkv::class)]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * `import-files` brings a file in from outside, so the rule would refuse every import.
     * It declares the exception on its own attribute, where the reason sits beside it, and
     * its own destination check runs the other way: every destination must land in a
     * library root.
     */
    public function testATaskThatDeclaresItMayNameAPathOutsideTheLibrary(): void
    {
        $this->registry->method('get')->willReturn($this->definition(acceptsOutside: true));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => ['C:/Users/Someone/Downloads/Dune.mkv'],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob);
    }

    /**
     * The exception is opt-in, so a task that says nothing is held to the rule. A default of
     * "allowed" would mean every task written from here on reaches the whole host unless
     * somebody remembered a flag.
     */
    public function testTheExceptionIsOptIn(): void
    {
        self::assertFalse($this->definition()->acceptsOutsideLibraryPaths());
    }

    /**
     * A system task is held to the rule too, unlike `mutatesFiles()`, which scope overrides.
     * The maintenance tasks name library directories, and they run unattended from a
     * schedule with nobody reading the target, which makes an unbounded one the widest
     * opening rather than the safest.
     */
    public function testASystemTaskIsHeldToTheSameRule(): void
    {
        $this->registry->method('get')->willReturn($this->definition(scope: TaskDefinition::SCOPE_SYSTEM));

        $result = $this->handler()->launch([
            'task_key'      => TaskKeys::of(ConvertToMkv::class),
            'target_paths' => ['C:/Windows/System32'],
        ]);

        self::assertTrue($result->isFailure());
        self::assertNull($this->createdJob);
    }

    /** Selected ids become target paths, and an id whose file lies outside the library refuses the launch. */
    public function testSelectedIdsResolveToTheirPathsBeforeTheScopeCheck(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFilePathsByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(array_filter(
            [7 => self::INSIDE, 8 => '/etc/passwd'],
            static fn(int $id): bool => \in_array($id, $ids, true),
            ARRAY_FILTER_USE_KEY,
        )));

        $inside = $this->handler($files)->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'media_file_ids' => [7, 404]]);
        self::assertTrue($inside->isSuccess(), $inside->getMessage());
        self::assertSame([self::INSIDE], $this->createdJob['target_paths'] ?? null);

        $this->createdJob = null;
        $outside = $this->handler($files)->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'media_file_ids' => [7, 8]]);
        self::assertTrue($outside->isFailure());
        self::assertNull($this->createdJob);
    }

    /** A single-file launch resolves its one id the same way. */
    public function testASingleFileIdResolvesToItsPath(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFilePathsByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray($ids === [7] ? [7 => self::INSIDE] : []));

        $result = $this->handler($files)->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'media_file_id' => 7]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([self::INSIDE], $this->createdJob['target_paths'] ?? null);
    }

    /**
     * A failed read of the selected ids refuses the launch with a sentence that says so, rather
     * than starting a job with no files, which then asks for a path it was given.
     */
    public function testAFailedReadOfTheSelectedIdsRefusesTheLaunch(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFilePathsByIds')->willReturn(Result::databaseFailure('execute failed (1): integer overflow'));

        foreach ([['media_file_ids' => [7]], ['media_file_id' => 7]] as $ids) {
            $result = $this->handler($files)->launch(['task_key' => TaskKeys::of(ConvertToMkv::class)] + $ids);

            self::assertTrue($result->isFailure());
            self::assertSame('The database did not answer, so the files could not be read. Nothing was changed.', \App\Core\Models\ReaderMessage::of($result));
            self::assertNull($this->createdJob);
        }
    }

    /**
     * Save in Edit Cues writes an SRT file that waits in Staged Files where it waits, which a
     * Custom Folder puts outside every library, so Edit Subtitle Files launches on the exact temp
     * path a waiting row names, and on nothing else there.
     */
    #[DataProvider('waitingLaunches')]
    public function testOnlyAnEditOfTheExactWaitingFileLaunchesInACustomFolder(string $class, string $target, bool $launches): void
    {
        $this->registry->method('get')->willReturn($this->definition(class: $class));
        $waiting = new \Tests\Support\Subtitles\WaitingFiles([new \App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile(7, 3, self::WAITING, '/media/Series/Show/Show.en.srt')]);

        $result = $this->handler(waitingFiles: $waiting)->launch(['task_key' => TaskKeys::of($class), 'target_paths' => [$target]]);

        if ($launches) {
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertNotNull($this->createdJob);
        } else {
            self::assertSame(LibraryPathGuard::outsideLibraryRefusal($target), $result->getMessage());
            self::assertNull($this->createdJob);
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function waitingLaunches(): iterable
    {
        yield 'the waiting file' => [\App\Tasks\User\Subtitles\EditSubtitleFiles::class, self::WAITING, true];
        yield 'another file in the Custom Folder' => [\App\Tasks\User\Subtitles\EditSubtitleFiles::class, '/work/.tmp/Other.1a2b3c4d.srt', false];
        yield 'a path that only begins the same' => [\App\Tasks\User\Subtitles\EditSubtitleFiles::class, self::WAITING . '.bak', false];
        yield 'the folder the file waits in' => [\App\Tasks\User\Subtitles\EditSubtitleFiles::class, '/work/.tmp', false];
        yield 'another task on the waiting file' => [ConvertToMkv::class, self::WAITING, false];
    }

    /**
     * The Undo of Move Files brings files back from a folder outside every library, so its launch
     * names them there and makes no work folder of it. Only a file that such an undo takes back into
     * a library is let through, because any other plan could name any file of the computer.
     *
     * @param array<string, mixed> $plan
     */
    #[DataProvider('returningLaunches')]
    public function testOnlyAnUndoThatBringsFilesBackLaunchesOnAFileOutsideEveryLibrary(string $class, array $plan, bool $launches): void
    {
        $this->registry->method('get')->willReturn($this->definition(class: $class, planClass: MovePlan::class));
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');

        $result = $this->handler(workFolders: $workFolders)->launch(['task_key' => TaskKeys::of($class), 'plan' => $plan]);

        if ($launches) {
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertNotNull($this->createdJob);
        } else {
            self::assertSame(LibraryPathGuard::outsideLibraryRefusal(self::IN_WORK_FOLDER), $result->getMessage());
            self::assertNull($this->createdJob);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> */
    public static function returningLaunches(): iterable
    {
        $plan = static fn(int $undoOf, bool $returning, string $newPath): array => [
            'version' => 1, 'destination_dir' => dirname($newPath), 'undo_of' => $undoOf,
            'entries' => [['media_file_id' => 7, 'path' => self::IN_WORK_FOLDER, 'new_path' => $newPath, 'returning' => $returning]],
        ];
        $back = '/media/Series/Show/Show.S01E01.srt';
        yield 'an undo that brings the file back' => [MoveFiles::class, $plan(3, true, $back), true];
        yield 'a move that undoes no run' => [MoveFiles::class, $plan(0, true, $back), false];
        yield 'an entry that is not marked as returning' => [MoveFiles::class, $plan(3, false, $back), false];
        yield 'a new place outside every library' => [MoveFiles::class, $plan(3, true, '/etc/Show.S01E01.srt'), false];
        yield 'another task with the same plan' => [ConvertToMkv::class, $plan(3, true, $back), false];
    }

    /**
     * A work folder counts as inside, so the Undo of a move out of one brings the files back into it
     * and makes no work folder of the folder they come back from, whatever Tasks Outside Libraries says.
     */
    public function testAnUndoThatBringsFilesBackIntoAWorkFolderMakesNoWorkFolder(): void
    {
        $this->registry->method('get')->willReturn($this->definition(class: MoveFiles::class, planClass: MovePlan::class));
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');
        $workFolders->expects(self::never())->method('create');
        $back = '/work/Shows/Show/Show.S01E01.mkv';
        $plan = [
            'version' => 1, 'destination_dir' => dirname($back), 'undo_of' => 3,
            'entries' => [['media_file_id' => 7, 'path' => self::IN_WORK_FOLDER, 'new_path' => $back, 'returning' => true]],
        ];

        $result = $this->handler(outsideAllowed: true, workFolders: $workFolders, guard: LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS, ['/work/Shows']))
            ->launch(['task_key' => TaskKeys::of(MoveFiles::class), 'plan' => $plan]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotNull($this->createdJob);
    }

    public function testAnOutsideTargetIsRefusedWhileTasksOutsideLibrariesAreRefused(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');
        $workFolders->expects(self::never())->method('create');

        $result = $this->handler(workFolders: $workFolders)
            ->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::DOWNLOADS]]);

        self::assertTrue($result->isFailure());
        self::assertSame(LibraryPathGuard::outsideLibraryRefusal(self::DOWNLOADS), $result->getMessage());
        self::assertNull($this->createdJob);
    }

    public function testAnAllowedOutsideTargetBecomesAWorkFolderBeforeTheJobExists(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $jobExistedAtCreate = null;
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::once())->method('foldersToCreate')
            ->with([self::DOWNLOADS])
            ->willReturn(Result::successWithArray([self::DOWNLOADS]));
        $workFolders->expects(self::once())->method('create')
            ->with([self::DOWNLOADS])
            ->willReturnCallback(function () use (&$jobExistedAtCreate): Result {
                $jobExistedAtCreate = $this->createdJob !== null;

                return Result::successWithArray([]);
            });

        $result = $this->handler(outsideAllowed: true, workFolders: $workFolders)
            ->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::INSIDE, self::DOWNLOADS]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($jobExistedAtCreate, 'the work folder exists before the job does');
        self::assertSame([self::INSIDE, self::DOWNLOADS], $this->createdJob['target_paths'] ?? null);
    }

    public function testATargetTheWorkFolderServiceRefusesRefusesTheLaunch(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->method('foldersToCreate')
            ->willReturn(Result::invalidArgumentFailure('A task cannot run on /etc, because it is inside the operating system folder /etc.'));
        $workFolders->expects(self::never())->method('create');

        $result = $this->handler(outsideAllowed: true, workFolders: $workFolders)
            ->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => ['/etc']]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('operating system folder', $result->getMessage());
        self::assertNull($this->createdJob);
    }

    public function testALaunchRefusedAfterThePlanCreatesNoWorkFolder(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->method('foldersToCreate')->willReturn(Result::successWithArray([self::DOWNLOADS]));
        $workFolders->expects(self::never())->method('create');

        $result = $this->handler(
            outsideAllowed: true,
            workFolders: $workFolders,
            writePolicy: FixedWritePolicy::readOnlyUnder(['/media/Movies']),
        )->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::INSIDE, self::DOWNLOADS]]);

        self::assertTrue($result->isFailure());
        self::assertNull($this->createdJob);
    }

    /**
     * The setting governs creating a work folder. One the user already has keeps running while
     * it is refused, so its staged output can still be accepted.
     */
    public function testAWorkFolderStillRunsWhileTasksOutsideLibrariesAreRefused(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');
        $workFolders->expects(self::never())->method('create');

        $result = $this->handler(guard: $this->guardWithWorkFolder(), workFolders: $workFolders)
            ->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::IN_WORK_FOLDER]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([self::IN_WORK_FOLDER], $this->createdJob['target_paths'] ?? null);
    }

    public function testAWorkFolderIsReusedWhileTasksOutsideLibrariesAreAllowed(): void
    {
        $this->registry->method('get')->willReturn($this->definition());
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');
        $workFolders->expects(self::never())->method('create');

        $result = $this->handler(outsideAllowed: true, guard: $this->guardWithWorkFolder(), workFolders: $workFolders)
            ->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::IN_WORK_FOLDER]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([self::IN_WORK_FOLDER], $this->createdJob['target_paths'] ?? null);
    }

    private function guardWithWorkFolder(): LibraryPathGuard
    {
        return LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS, [self::DOWNLOADS]);
    }

    public function testATaskThatAcceptsOutsidePathsNeverMakesAWorkFolder(): void
    {
        $this->registry->method('get')->willReturn($this->definition(acceptsOutside: true));
        $workFolders = $this->createMock(WorkFolderService::class);
        $workFolders->expects(self::never())->method('foldersToCreate');

        $result = $this->handler(outsideAllowed: true, workFolders: $workFolders)
            ->launch(['task_key' => TaskKeys::of(ConvertToMkv::class), 'target_paths' => [self::DOWNLOADS]]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @param class-string|null $planClass */
    private function definition(
        bool $acceptsOutside = false,
        string $scope = TaskDefinition::SCOPE_USER,
        bool $removesFiles = false,
        string $class = ConvertToMkv::class,
        ?string $planClass = null,
    ): TaskDefinition {
        return new TaskDefinition(
            TaskKeys::of($class),
            $class,
            'Convert to MKV',
            'desc',
            true,   // canRunParallel
            true,   // allowDuplicateWhileRunning
            4,      // parallelLimit
            $scope,
            [],
            [],
            'fa-bolt',
            'conversion',
            true,   // supportsMultiSelect
            false,  // offersUndo
            [],     // resultColumns
            false,  // mutatesFiles, so the per-path conflict query stays out of these cases
            false,  // requiresPlan
            $planClass,
            \App\Tasks\Execution\Models\TaskResultProfile::Mutation,
            true,   // masterOptions
            [],     // hiddenSharedOptions
            [],     // acceptedSharedOptions
            true,   // showInTaskPicker
            [],     // requiredTools
            '',     // changeVerb
            '',     // processedVerb
            $acceptsOutside,
            removesFiles: $removesFiles,
        );
    }

    private function handler(
        ?MediaFileRepository $files = null,
        bool                 $outsideAllowed = false,
        ?WorkFolderService   $workFolders = null,
        ?LibraryPathGuard    $guard = null,
        ?WritePolicy         $writePolicy = null,
        ?LoggerInterface     $logger = null,
        ?\App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles $waitingFiles = null,
    ): TaskHandler {
        $logger ??= self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        $config->method('fileSettingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'tasks_outside_libraries' && $outsideAllowed,
        );

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskHandler(
            $this->registry,
            $this->repo,
            $this->lifecycleRepo,
            $this->queueRepo,
            self::createStub(TaskPresetRepository::class),
            self::createStub(TaskWorkerLauncher::class),
            $files ?? self::createStub(MediaFileRepository::class),
            new ResultHandler($logger),
            $logger,
            $publisher,
            $config,
            $this->gate,
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::none(),
            $guard ?? LibraryPathGuardFactory::withRoots(self::LIBRARY_ROOTS),
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            $workFolders ?? self::createStub(WorkFolderService::class),
            new NoWaitingScans(),
            waitingFiles: $waitingFiles ?? new \Tests\Support\Subtitles\WaitingFiles(),
        );
    }
}
