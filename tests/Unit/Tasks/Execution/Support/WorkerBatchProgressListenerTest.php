<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WorkerBatchProgressListener;
use PHPUnit\Framework\TestCase;

final class WorkerBatchProgressListenerTest extends TestCase
{
    public function testOnFileStatusChangedPublishesWhenJobValid(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishFileUpdated')
            ->with(7, 'success', 42)
            ->willReturn(Result::success('ok'));

        $listener = $this->makeListener($publisher, jobId: 7);
        $listener->onFileStatusChanged('success', 42);
    }

    public function testOnFileStatusChangedNoOpWhenJobInvalid(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishFileUpdated');

        $listener = $this->makeListener($publisher, jobId: 0);
        $listener->onFileStatusChanged('success', 42);
    }

    public function testOnFileStatusBatchPublishesWhenJobValid(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishFileStatusBatch')
            ->with(7, 'skipped', [42, 43])
            ->willReturn(Result::success('ok'));

        $listener = $this->makeListener($publisher, jobId: 7);
        $listener->onFileStatusBatch('skipped', [42, 43]);
    }

    public function testOnFileStatusBatchNoOpWhenJobInvalid(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishFileStatusBatch');

        $listener = $this->makeListener($publisher, jobId: 0);
        $listener->onFileStatusBatch('skipped', [42]);
    }

    public function testOnFileProgressEmitsProgressWithoutAnyRowRescan(): void
    {
        // Progress no longer drives row-mutation publishing: the hot path only
        // emits coalesced progress. Row replacements are published at
        // finalization, so onFileProgress must not touch the publisher/history.
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('emit')
            ->with('running', $this->greaterThanOrEqual(5), $this->stringContains('Processing file 3 of 10'));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishAddRemove');
        $publisher->expects($this->never())->method('publishFileMutated');

        $listener = $this->makeListener(publisher: $publisher, reporter: $reporter, jobId: 7);
        $listener->onFileProgress('/movie.mkv', 3, 10);
    }

    /** An upload's bar follows the bytes, so one large file does not read as done at once. */
    public function testAStartedItemHandsItsFileToTheReporterWithTheLastLine(): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('setCurrentMediaFileId')->with(41);
        $lines = [];
        $reporter->expects($this->exactly(2))->method('emit')->willReturnCallback(
            static function (string $status, int $percent, string $line) use (&$lines): void {
                $lines[] = [$percent, $line];
            },
        );
        $listener = $this->makeListener(reporter: $reporter, jobId: 7);

        $listener->onFileProgress('/show/a.mkv', 1, 2);
        $listener->onItemStarted(41, '/show/a.mkv');

        self::assertSame($lines[0], $lines[1]);
    }

    public function testAStartedItemWithoutAJobOrAFileIdIsIgnored(): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->never())->method('setCurrentMediaFileId');
        $reporter->expects($this->never())->method('emit');

        $this->makeListener(reporter: $reporter, jobId: 0)->onItemStarted(41, '/show/a.mkv');
        $this->makeListener(reporter: $reporter, jobId: 7)->onItemStarted(0, '/show/a.mkv');
    }

    public function testReceivedBytesMoveTheRunBarByTheRunsShare(): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('emit')
            ->with('running', 26, 'Uploading b.mkv… 50%');

        $this->makeListener(reporter: $reporter)->onBytesReceived('/show/b.mkv', 50, 100, 250, 1000);
    }

    public function testOnFilesDiscoveredPublishesWhenFreshFilesRecorded(): void
    {
        $recorder = self::createStub(DiscoveredFilesRecorder::class);
        $recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(4));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishTaskEvent')->willReturn(Result::success('ok'));

        $listener = $this->makeListener($publisher, recorder: $recorder, jobId: 7);
        $listener->onFilesDiscovered(['/a.mkv', '/b.mkv'], 2, 5);
    }

    /**
     * A list the recorder could not write is kept as the reason in words, which stops the run, and
     * nothing is announced for it.
     */
    public function testAListThatCannotBeWrittenIsKeptAsTheReasonAndNotAnnounced(): void
    {
        $recorder = self::createStub(DiscoveredFilesRecorder::class);
        $recorder->method('record')->willReturn(Result::databaseFailure('database or disk is full'));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishTaskEvent');

        $listener = $this->makeListener($publisher, recorder: $recorder, jobId: 7);
        self::assertSame('', $listener->listNotWritten());
        $listener->onFilesDiscovered(['/a.mkv'], 1, 1);

        self::assertSame(\App\Core\Models\ReaderMessage::DATABASE_DISK_FULL, $listener->listNotWritten());
    }

    public function testOnFilesDiscoveredSilentWhenNothingFresh(): void
    {
        $recorder = self::createStub(DiscoveredFilesRecorder::class);
        $recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(0));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishTaskEvent');

        $listener = $this->makeListener($publisher, recorder: $recorder, jobId: 7);
        $listener->onFilesDiscovered([], 0, 0);
    }

    public function testOnFilesDiscoveredPublishesScopeWhenNoFilesAreEligible(): void
    {
        $recorder = $this->createMock(DiscoveredFilesRecorder::class);
        $recorder->expects($this->once())->method('record')
            ->with(7, [], $this->anything(), 12, 0)
            ->willReturn(Result::successWithInt(0));

        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishTaskEvent')->willReturn(Result::success('ok'));

        $listener = $this->makeListener($publisher, recorder: $recorder, jobId: 7);
        $listener->onFilesDiscovered([], 0, 12);
    }

    /**
     * Discovery and per-file progress drive the run's stage checklist, which each progress
     * write carries to the task monitor's side panel.
     */
    public function testDiscoveryAndProgressDriveTheStageChecklist(): void
    {
        $stages = new BatchRunStages();
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturn(Result::success('ok'));
        $recorder = self::createStub(DiscoveredFilesRecorder::class);
        $recorder->method('record')->willReturn(\App\Core\Models\Result::successWithInt(2));
        $listener = $this->makeListener($publisher, recorder: $recorder, stages: $stages);

        $listener->onFilesDiscovered(['/movies/a.mkv', '/movies/b.mkv'], 2, 5);
        $listener->onFileProgress('/movies/a.mkv', 1, 2);

        $byKey = [];
        foreach ($stages->snapshot()->stages as $stage) {
            $byKey[$stage->key] = $stage;
        }
        self::assertSame('done', $byKey['find']->state->value);
        self::assertSame('done', $byKey['match']->state->value);
        self::assertSame('active', $byKey['process']->state->value);
        self::assertSame(1, $byKey['process']->done);
        self::assertSame(2, $byKey['process']->total);
    }

    public function testOutboundUpdatePublishesBothStageBoundaries(): void
    {
        $stages = new BatchRunStages(true);
        $stages->discovered();
        $statesAtEmit = [];
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects(self::exactly(2))->method('forceNextStageFlush');
        $reporter->expects(self::exactly(2))->method('emit')->willReturnCallback(
            static function () use ($stages, &$statesAtEmit): void {
                foreach ($stages->snapshot()->stages as $stage) {
                    if ($stage->key === BatchRunStages::CONNECTIONS) {
                        $statesAtEmit[] = $stage->state->value;
                    }
                }
            },
        );

        $listener = $this->makeListener(reporter: $reporter, stages: $stages);
        $listener->onUpdateStarted('/lib/Show A');
        $listener->onUpdateFinished();

        self::assertSame(['active', 'done'], $statesAtEmit);
    }

    /**
     * While moved titles wait for Plex to list them at their new folders before their metadata
     * refreshes, the card says how many of the run's titles wait, in place of the first title's folder.
     */
    public function testTheCardSaysHowManyMovedTitlesWaitForTheServerToListThem(): void
    {
        $lines = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $stages = new BatchRunStages(true);
        $listener = $this->makeListener(reporter: $reporter, stages: $stages);

        $listener->onUpdateStarted('/lib/Film 1');
        $listener->onUpdateWaits(40, 'Plex');
        $note = array_values(array_filter($stages->snapshot()->stages, static fn($stage): bool => $stage->key === BatchRunStages::CONNECTIONS))[0]->note;
        $listener->onUpdateWaits(1, 'Plex');

        self::assertSame('', $note, 'The step names no title folder while the titles wait.');

        self::assertSame([
            'Asking connections to rescan Film 1…',
            'Waiting for Plex to list 40 moved titles at their new folders before it refreshes them.',
            'Waiting for Plex to list 1 moved title at its new folder before it refreshes it.',
        ], $lines);
    }

    private function makeListener(
        ?MercurePublisher        $publisher = null,
        ?DiscoveredFilesRecorder $recorder = null,
        ?TaskProgressReporter    $reporter = null,
        int                      $jobId = 7,
        ?BatchRunStages          $stages = null,
    ): WorkerBatchProgressListener {
        return new WorkerBatchProgressListener(
            $recorder ?? self::createStub(DiscoveredFilesRecorder::class),
            $publisher ?? self::createStub(MercurePublisher::class),
            $reporter ?? self::createStub(TaskProgressReporter::class),
            self::createStub(ResultHandler::class),
            $jobId,
            'convert-task',
            '/movies',
            $stages,
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fileProgressCases')]
    public function testFileProgressUsesTheBoundedRunShare(int $current, int $total, int $expected): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('emit')->with('running', $expected, $this->anything());

        $this->makeListener(reporter: $reporter)->onFileProgress('/movie.mkv', $current, $total);
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function fileProgressCases(): iterable
    {
        yield 'unknown total' => [1, 0, 5];
        yield 'negative current' => [-1, 10, 5];
        yield 'half' => [1, 2, 48];
        yield 'round up' => [2, 3, 62];
        yield 'round down' => [3, 7, 41];
        yield 'complete' => [10, 10, 90];
        yield 'past complete' => [11, 10, 90];
    }

    public function testDiscoveryForJobOneKeepsCountsAndScopeInTheEvent(): void
    {
        $recorder = $this->createMock(DiscoveredFilesRecorder::class);
        $recorder->expects($this->once())->method('record')
            ->with(1, ['/a.mkv'], $this->anything(), 1, 1)->willReturn(Result::successWithInt(1));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishTaskEvent')
            ->with(1, $this->callback(static function (\App\Realtime\Mercure\Events\TaskProgressEvent $event): bool {
                $payload = $event->toArray();
                self::assertSame(5, $payload['percent']);
                self::assertSame(1, $payload['discovered_delta']);
                self::assertSame(1, $payload['discovered_total']);
                self::assertSame(1, $payload['scope_file_count']);
                self::assertSame(1, $payload['eligible_file_count']);
                self::assertSame('/movies', $payload['current_file']);
                self::assertSame('Found 1 file; 1 eligible for this task.', $payload['message']);
                return true;
            }))->willReturn(Result::success());

        $this->makeListener($publisher, recorder: $recorder, jobId: 1)->onFilesDiscovered(['/a.mkv'], 0, 0);
    }

    public function testDiscoveryRejectsInvalidJobsBeforeRecording(): void
    {
        $recorder = $this->createMock(DiscoveredFilesRecorder::class);
        $recorder->expects($this->never())->method('record');
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->never())->method('publishTaskEvent');

        $this->makeListener($publisher, recorder: $recorder, jobId: 0)->onFilesDiscovered(['/a.mkv'], 1, 1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uploadProgressCases')]
    public function testUploadRunAndFilePercentBoundaries(int $fileBytes, int $fileSize, int $runBytes, int $runSize, int $runPercent, string $line): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->once())->method('emit')->with('running', $runPercent, $line);

        $this->makeListener(reporter: $reporter, jobId: 1)->onBytesReceived('/movie.mkv', $fileBytes, $fileSize, $runBytes, $runSize);
    }

    /** @return iterable<string, array{int, int, int, int, int, string}> */
    public static function uploadProgressCases(): iterable
    {
        yield 'zero sizes' => [1, 0, 0, 0, 5, 'Uploading movie.mkv… 99%'];
        yield 'minimum' => [0, 1, -1, 10, 5, 'Uploading movie.mkv… 1%'];
        yield 'half' => [1, 2, 1, 2, 48, 'Uploading movie.mkv… 50%'];
        yield 'complete' => [10, 10, 10, 10, 90, 'Uploading movie.mkv… 99%'];
    }

    public function testUpdatesWithoutAChecklistStillFlushProgress(): void
    {
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects($this->exactly(2))->method('forceNextStageFlush');
        $reporter->expects($this->exactly(2))->method('emit')->with('running', 5, $this->anything());
        $listener = $this->makeListener(reporter: $reporter);
        $listener->onUpdateStarted('/show');
        $listener->onUpdateFinished();
    }

    public function testStatusUpdatesAcceptTheFirstValidJobId(): void
    {
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects($this->once())->method('publishFileUpdated')->with(1, 'success', 42)->willReturn(Result::success());
        $publisher->expects($this->once())->method('publishFileStatusBatch')->with(1, 'success', [42])->willReturn(Result::success());
        $listener = $this->makeListener($publisher, jobId: 1);
        $listener->onFileStatusChanged('success', 42);
        $listener->onFileStatusBatch('success', [42]);
    }

}
