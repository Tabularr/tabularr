<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseVerdict;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedSidecar;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\JoinedInstallUndo;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedInstallPreparer;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputInstaller;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Accept installs a staged split or replacement the way a live run with Finished Output set to Install would,
 * writes the processed row a replacement's live run would have, and refuses an original
 * that changed after its output was staged.
 */
final class AcceptStagedOutputTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use \Tests\Support\Tasks\ProvidesDeniedMutationClaim;
    use \Tests\Support\Tasks\GuardsTemporaryTransfers;

    private string $dir;
    private string $source;
    private StagedOutput $staged;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory(TaskKeys::of(AcceptStagedOutput::class));
        mkdir($this->dir . '/.tmp');
        $this->source = $this->dir . '/Show S01E01-E02.mkv';
        file_put_contents($this->source, 'original');
        touch($this->source, 1_700_000_000);
        file_put_contents($this->dir . '/.tmp/Show S01E01.a1.mkv', 'part 1');
        file_put_contents($this->dir . '/.tmp/Show S01E02.a2.mkv', 'part 2');
        clearstatcache();

        $this->staged = new StagedOutput(
            id         : 7,
            jobId      : 12,
            taskKey     : TaskKeys::of(SplitMultiEpisodeFile::class),
            mediaFileId: 40,
            sourcePath : $this->source,
            sourceSize : 8,
            sourceMtime: 1_700_000_000,
            files      : [
                new StagedFile($this->dir . '/.tmp/Show S01E01.a1.mkv', $this->dir . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
                new StagedFile($this->dir . '/.tmp/Show S01E02.a2.mkv', $this->dir . '/Show S01E02.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
                new StagedFile($this->source, $this->dir . '/Originals/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
            ],
            bytes      : 12,
            stagedAt   : '2026-09-24 10:00:00',
            report     : FileReport::summary('Split into 2 episodes'),
        );
    }

    public function testAnAcceptedSplitIsInstalledAndItsStagedRowResolved(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->expects($this->once())->method('delete')->with(7)->willReturn(Result::successWithInt(1));
        $repository->expects($this->never())->method('recordAccepted');
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects($this->once())->method('updateJobFileStatus')
            ->with(12, 40, 'evaluated', null, JobFileEffect::Changed, self::callback(
                static fn(string $json): bool => FileReport::fromJson($json, $problem)?->toLogLine() === 'Split into 2 episodes (Accepted in Staged Files)',
            ))
            ->willReturn(Result::successWithInt(1));

        $result = $this->task($repository, $lifecycle)->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame('Installed the staged output (Split into 2 episodes)', $outcome->report?->toLogLine());
        self::assertCount(3, $outcome->outputs);
        self::assertSame('part 1', file_get_contents($this->dir . '/Show S01E01.mkv'));
        self::assertSame('original', file_get_contents($this->dir . '/Originals/Show S01E01-E02.mkv'));
        self::assertFileDoesNotExist($this->source);
    }

    /**
     * A player opened between Accept and its run converts an output the run is about to move,
     * so the run ends that conversion before it moves anything.
     */
    public function testTheRunEndsThePlaybackOfTheOutputsBeforeItMovesThem(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        $keys = array_values(array_filter(array_map(
            static fn(int $index, StagedFile $file): string => $file->role->holdsTemp() ? 'st7o' . $index : '',
            array_keys($this->staged->files),
            $this->staged->files,
        )));
        $playback = $this->createMock(\App\Streaming\HlsSessionStopper::class);
        $playback->expects($this->once())->method('stopSubjects')->with($keys)->willReturnCallback(function (): int {
            self::assertFileExists($this->source, 'The conversion ends before the run moves the files.');

            return 1;
        });

        $result = $this->task($repository, $lifecycle, playback: $playback)->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNotSame([], $keys);
    }

    /**
     * A replacement installs over the original through FileInstaller, and the staging task
     * gets the processed row its live run would have written, so Skip processed holds.
     */
    #[DataProvider('installationContexts')]
    public function testAnAcceptedReplacementWritesTheStagingTasksProcessedRow(bool $inBatch): void
    {
        $held = $this->dir . '/.tmp/held.mkv';
        file_put_contents($held, 'converted');
        $embedded = new EmbeddedSidecar($this->dir . '/Show S01E01-E02.de.srt', 'de', 412, 'c0ffee');
        $staged = new StagedOutput(
            id: 7,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 40,
            sourcePath: $this->source,
            sourceSize: 8,
            sourceMtime: 1_700_000_000,
            files: [new StagedFile($held, $this->dir . '/Show S01E01-E02 [MBv1].mkv', StagedFileRole::Replacement, embeddedFiles: [$embedded])],
            bytes: 9,
            stagedAt: '2026-09-24 10:00:00',
        );
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($staged, StagedOutput::class));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $repository->expects($this->once())->method('recordAccepted')->with(TaskKeys::of(ConvertToMkv::class), 40, 12)->willReturn(Result::successWithInt(1));
        $original = new TaskRunFile($this->source);
        $listener = $this->createMock(BatchProgressListener::class);
        $listener->expects($inBatch ? $this->once() : $this->never())->method('onFileTransferProgress')
            ->with($this->source, 12, 100, 'trash');
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects($this->once())->method('installHeldVersion')->with($original, $held, null)
            ->willReturnCallback(function (TaskRunFile $item) use ($inBatch): Result {
                $progress = $item->getTransferProgressCallback();
                if ($inBatch) {
                    self::assertNotNull($progress);
                    $progress('trash', 12, 100);
                } else {
                    self::assertNull($progress);
                }

                return Result::successWithObject(FileReplacement::make($this->source, $this->dir . '/Show S01E01-E02 [MBv1].mkv', null));
            });
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));

        $task = $this->task($repository, $lifecycle, $installer);
        if ($inBatch) {
            $batch = new BatchContext([$original]);
            $batch->setProgressListener($listener);
            $task->processBatch($batch);
            $outcome = $batch->getOutcome($original);
        } else {
            $result = $task->processItem($original);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $outcome = $result->getValue();
        }
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertSame([], $outcome->outputs, 'the reconciler follows the recorded replacement');
        self::assertEquals([$embedded], EmbeddedTrackFacts::of($original)->sidecars, 'the subtitle rows of the new version follow the files it took in');
    }

    /**
     * The original an Accept replaces goes to the folder of the task that staged the output, so a
     * conversion accepted later lands under ConvertToMkv beside that task's own originals, and the
     * run's own name is back once the install ends.
     */
    public function testAnAcceptedReplacementTrashesTheOriginalUnderTheStagingTasksFolder(): void
    {
        $held = $this->dir . '/.tmp/held.mkv';
        file_put_contents($held, 'converted');
        $staged = new StagedOutput(
            id: 7,
            jobId: 12,
            taskKey: TaskKeys::of(ConvertToMkv::class),
            mediaFileId: 40,
            sourcePath: $this->source,
            sourceSize: 8,
            sourceMtime: 1_700_000_000,
            files: [new StagedFile($held, $this->dir . '/Show S01E01-E02 [MBv1].mkv', StagedFileRole::Replacement)],
            bytes: 9,
            stagedAt: '2026-09-24 10:00:00',
        );
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($staged, StagedOutput::class));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $repository->method('recordAccepted')->willReturn(Result::successWithInt(1));
        $context = new \App\Core\Process\RuntimeProcessContext();
        $context->setMainProcessName('AcceptStagedOutput');
        $during = '';
        $installer = self::createStub(FileInstaller::class);
        $installer->method('installHeldVersion')->willReturnCallback(function () use ($context, &$during): Result {
            $during = $context->getMainProcessName();

            return Result::successWithObject(FileReplacement::make($this->source, $this->dir . '/Show S01E01-E02 [MBv1].mkv', null));
        });
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));

        $result = $this->task($repository, $lifecycle, $installer, context: $context)->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('ConvertToMkv', $during);
        self::assertSame('AcceptStagedOutput', $context->getMainProcessName());
    }

    /** @return iterable<string, array{bool}> */
    public static function installationContexts(): iterable
    {
        yield 'direct invocation has no transfer callback' => [false];
        yield 'the batch supplies transfer progress' => [true];
    }

    public function testAnOriginalThatChangedAfterStagingIsNotReplaced(): void
    {
        file_put_contents($this->source, 'edited since');
        clearstatcache();
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->expects($this->never())->method('delete');

        $result = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class))->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        self::assertSame('The original changed after its output was staged. Reject the output and run the task again.', $result->getMessage());
        self::assertFileExists($this->dir . '/.tmp/Show S01E01.a1.mkv');
        self::assertFileDoesNotExist($this->dir . '/Show S01E01.mkv');
    }

    /**
     * When the install refuses, the first line of the file's report, which the Tasks page row
     * shows, says why, rather than a bare "Could not install the staged output", and names no
     * file, because the failures box groups a run's files by it. The install's own sentence,
     * which names the cover, is in the file's details.
     */
    #[DataProvider('refusedCoverNames')]
    public function testARefusedInstallSaysWhyOnTheRow(bool $takenSinceStaging, string $why, string $sentence): void
    {
        $cover = $this->dir . '/Show S01E01-E02.en.ass';
        file_put_contents($this->dir . '/.tmp/cover.ass', 'cover');
        $stamp = null;
        if (!$takenSinceStaging) {
            file_put_contents($cover, 'earlier cover');
            $stamp = \App\Core\Files\FileStamp::of($cover);
            unlink($cover);
        } else {
            file_put_contents($cover, 'a person\'s own subtitles');
        }
        clearstatcache();
        $this->staged = new StagedOutput(
            id         : 7,
            jobId      : 12,
            taskKey    : TaskKeys::of(\App\Tasks\User\Subtitles\CoverBurnedInSubtitles::class),
            mediaFileId: 40,
            sourcePath : $this->source,
            sourceSize : 8,
            sourceMtime: 1_700_000_000,
            files      : [new StagedFile($this->dir . '/.tmp/cover.ass', $cover, StagedFileRole::Beside, OutputKind::AddIndependent, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime)],
            bytes      : 5,
            stagedAt   : '2026-09-24 10:00:00',
            report     : FileReport::summary('Covered'),
        );
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->expects($this->never())->method('delete');

        $result = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class))->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isFailure());
        $report = FileReport::failure($result);
        self::assertSame($why, $report->summary);
        self::assertStringContainsString('The output was not installed, and the original stays where it is. ' . $sentence . ' Reject the output and run the task again.', $report->details[0]->text ?? '');
        self::assertFileExists($this->dir . '/.tmp/cover.ass');
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function refusedCoverNames(): iterable
    {
        yield 'a file took the name' => [
            true,
            'A file took a name the output goes to after the output was staged. Reject the output and run the task again.',
            'A file took the name Show S01E01-E02.en.ass after the output was staged.',
        ];
        yield 'the file at the name is gone' => [
            false,
            NameMark::fromStars('A file that *Accept* moves is no longer there. Reject the output and run the task again.'),
            'Show S01E01-E02.en.ass is no longer there.',
        ];
    }

    public function testAnOutputAlreadyDecidedIsSkipped(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject(null, StagedOutput::class));

        $result = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class))->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('This output was already accepted or rejected', $outcome->report?->summary);
    }


    /** Each recorded source attribute independently protects an accepted output. */
    #[DataProvider('changedSourceAttributes')]
    public function testSizeAndTimeMustBothMatchTheStagedSource(string $attribute): void
    {
        self::assertSame(8, filesize($this->source));
        self::assertSame(1_700_000_000, filemtime($this->source));
        if ($attribute === 'size') {
            file_put_contents($this->source, 'longer original');
            touch($this->source, 1_700_000_000);
        } else {
            touch($this->source, 1_700_000_100);
        }
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->expects(self::never())->method('delete');

        $result = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class))
            ->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isLogicFailure());
        self::assertFileDoesNotExist($this->dir . '/Show S01E01.mkv');
        self::assertFileExists($this->source);
    }

    /** @return array<string, array{string}> */
    public static function changedSourceAttributes(): array
    {
        return ['size only' => ['size'], 'time only' => ['time']];
    }

    /** A dry acceptance retains staging, source bytes, and the original task status. */
    public function testDryAcceptanceWritesNothing(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->expects(self::never())->method('delete');
        $repository->expects(self::never())->method('recordAccepted');
        $lifecycle = $this->createMock(TaskJobLifecycleRepository::class);
        $lifecycle->expects(self::never())->method('updateJobFileStatus');
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects(self::never())->method('changed');

        $result = $this->task($repository, $lifecycle, dryRun: true, notifier: $notifier)
            ->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would install the staged output', $outcome->report?->summary);
        $logger = new SpyLogger();
        $result->log(new ResultHandler($logger));
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
        self::assertSame(['Would install the staged output.'], $logger->messagesAt(LogLevel::Verbose));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
        self::assertSame('original', file_get_contents($this->source));
        self::assertSame('part 1', file_get_contents($this->dir . '/.tmp/Show S01E01.a1.mkv'));
        self::assertDirectoryDoesNotExist($this->dir . '/Originals');
    }

    /** A claim refusal retains the staging row and the source. */
    public function testClaimRefusalDoesNotAcceptTheOutput(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->expects(self::never())->method('delete');
        $task = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class));
        $file = new TaskRunFile($this->source);
        $this->denyMutation($task, $file);

        $result = $task->processItem($file);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame('original', file_get_contents($this->source));
        self::assertFileDoesNotExist($this->dir . '/Show S01E01.mkv');
    }

    /** A later part leaves with the original, so one that is playing defers the Accept. */
    public function testAPartThatIsPlayingDefersTheAccept(): void
    {
        $part = $this->dir . '/Show cd2.mkv';
        file_put_contents($part, 'part 2');
        $staged = new StagedOutput(
            id: 7,
            jobId: 12,
            taskKey: TaskKeys::of(JoinVideoParts::class),
            mediaFileId: 40,
            sourcePath: $this->source,
            sourceSize: 8,
            sourceMtime: 1_700_000_000,
            files: [
                new StagedFile($this->dir . '/.tmp/held.mkv', $this->dir . '/Show.mkv', StagedFileRole::Joined),
                new StagedFile($part, $this->dir . '/Originals/Show cd2.mkv', StagedFileRole::Archive, OutputKind::TrashJoined, sourceSize: 6, sourceMtime: (int) filemtime($part)),
            ],
            bytes: 9,
            stagedAt: '2026-09-24 10:00:00',
        );
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($staged, StagedOutput::class));
        $repository->expects(self::never())->method('delete');
        $installer = $this->createMock(FileInstaller::class);
        $installer->expects(self::never())->method('placeJoined');
        $task = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class), $installer, checkUse: true);
        $file = new TaskRunFile($this->source);
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
        $queue->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $probe = self::createStub(FileUseProbe::class);
        $probe->method('probe')->willReturnCallback(
            static fn(string $path): FileUseVerdict => $path === $part ? FileUseVerdict::inUse('test', 'being played') : FileUseVerdict::free('test'),
        );
        $batch = new BatchContext([$file]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, FileTransferFactory::silentLogger(), 83, new TaskDeadline(new SettableMonotonicClock())));
        $batch->setFileUseInspector(new FileUseInspector([$probe]));
        (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);

        $result = $task->processItem($file);

        self::assertTrue($result->isNoOp(), $result->getMessage());
        self::assertFileExists($part);
    }

    /** A failed staging lookup fails the file with its cause before any install. */
    public function testRepositoryFailureIsNotAnAlreadyAcceptedSkip(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $failure = Result::databaseFailure('staged lookup failed');
        $repository->method('find')->willReturn($failure);

        $result = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class))
            ->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isDatabaseFailure());
        self::assertSame($failure, $result->getCause());
        self::assertSame('Could not read the staged output (staged lookup failed)', FileReport::failure($result)->summary . ' (' . (FileReport::failure($result)->details[0]->text ?? '') . ')');
        self::assertFileExists($this->source);
    }


    /** Accepted parts retain the accepting task as the source of every output. */
    public function testAcceptedOutputsCarryTheAcceptingActorAndNotify(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithNullableObject($this->staged, StagedOutput::class));
        $repository->method('delete')->willReturn(Result::successWithInt(1));
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects(self::once())->method('changed');

        $result = $this->task($repository, $lifecycle, notifier: $notifier)->processItem(new TaskRunFile($this->source));

        self::assertTrue($result->isSuccess());
        self::assertCount(3, $result->getValue()->outputs);
    }

    /**
     * A join whose run stopped after part 1 went to the trash has its joined file where part 1's
     * plan entry points nowhere, so the run looks at the joined file instead, and Accept finishes
     * the join from there. A join whose part 1 is still in its folder is looked at where it is.
     */
    public function testAJoinWhosePartOneIsInTheTrashIsLookedAtAsItsJoinedFile(): void
    {
        mkdir($this->dir . '/trash');
        $joined = $this->dir . '/Show S01E01-E02 [MBv1].mkv';
        $files = [
            new StagedFile($this->dir . '/.tmp/joined.mkv', $joined, StagedFileRole::Joined),
            new StagedFile($this->source, $this->dir . '/trash/Show S01E01-E02.mkv', StagedFileRole::ReplacedPart, sourceSize: 8, sourceMtime: 1_700_000_000),
        ];
        $row = new StagedOutput(7, 12, TaskKeys::of(JoinVideoParts::class), 40, $this->source, 8, 1_700_000_000, $files, 6, '2026-09-24 10:00:00');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithObject($row));
        $task = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class));
        file_put_contents($this->dir . '/.tmp/joined.mkv', 'joined');

        self::assertNull($task->relocatedSource($this->source), 'Part 1 is in its folder and the joined file waits.');

        rename($this->dir . '/.tmp/joined.mkv', $joined);
        rename($this->source, $this->dir . '/trash/Show S01E01-E02.mkv');

        self::assertSame($joined, $task->relocatedSource($this->source));
    }

    /**
     * A split whose run stopped after the original went to the trash is looked at in the trash,
     * where the original is now, so Accept finishes the split on the original's own row. A split
     * whose original is still in its folder, or is in neither place, is looked at where it is.
     */
    public function testASplitWhoseOriginalIsInTheTrashIsLookedAtThere(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('find')->willReturn(Result::successWithObject($this->staged));
        $task = $this->task($repository, self::createStub(TaskJobLifecycleRepository::class));
        $trashed = $this->dir . '/Originals/Show S01E01-E02.mkv';

        self::assertNull($task->relocatedSource($this->source), 'The original is in its folder.');

        mkdir($this->dir . '/Originals');
        rename($this->source, $trashed);

        self::assertSame($trashed, $task->relocatedSource($this->source));

        unlink($trashed);

        self::assertNull($task->relocatedSource($this->source), 'The original is in neither place.');
    }

    /** A preparer that adds nothing, for a row whose files the test names in full. */
    private static function passThroughPreparer(): StagedInstallPreparer
    {
        $preparer = self::createStub(StagedInstallPreparer::class);
        $preparer->method('prepare')->willReturnCallback(static fn(array $files): Result => Result::successWithArray($files));

        return $preparer;
    }

    private function task(StagedOutputRepository $repository, TaskJobLifecycleRepository $lifecycle, ?FileInstaller $fileInstaller = null, bool $dryRun = false, ?StagedOutputNotifier $notifier = null, bool $checkUse = false, ?\App\Streaming\HlsSessionStopper $playback = null, ?\App\Core\Process\RuntimeProcessContext $context = null): AcceptStagedOutput
    {
        $fileInstaller ??= self::createStub(FileInstaller::class);
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isCheckFileUse')->willReturn($checkUse);
        $config->method('runOptions')->willReturn($runOptions);
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);

        $plans = new TaskPlanRegistry();
        $planResult = AcceptStagedOutputPlan::fromArray([
            'version' => 1,
            'staging_job_id' => 12,
            'entries' => [['media_file_id' => 40, 'path' => $this->source, 'staged_id' => 7]],
        ]);
        self::assertTrue($planResult->isSuccess(), $planResult->getMessage());
        $plans->initialize($planResult->getValue(), [$this->source => new AcceptStagedOutputEntry(40, $this->source, 7)]);

        return new AcceptStagedOutput(
            $config,
            $logger,
            $resultHandler,
            $plans,
            $repository,
            new StagedOutputInstaller($this->guardedTransfer($this->dir, FileTransferFactory::sameDevice()), OutputTempPaths::alwaysReturning('/unused'), $resultHandler, $logger, $fileInstaller, FixedLongNameConfig::policy(), new JoinedInstallUndo(FileTransferFactory::sameDevice(), FixedLongNameConfig::policy(), $resultHandler, $logger)),
            $lifecycle,
            $notifier ?? self::createStub(StagedOutputNotifier::class),
            new TaskRegistry(),
            $playback ?? self::createStub(\App\Streaming\HlsSessionStopper::class),
            self::passThroughPreparer(),
            $context ?? new \App\Core\Process\RuntimeProcessContext(),
        );
    }
}
