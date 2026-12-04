<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WorkerBatchProgressListener;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * How a copy in flight reads on the task monitor.
 *
 * Two rules, and the second is the one that keeps a slow hub from becoming a backlog the
 * worker has to drain: the job's own percent never moves (this line narrates ONE file
 * inside a run whose bar is driven by file count), and a repeated reading is dropped
 * (a percentage is a snapshot, and nobody wants the 41% that a 43% already superseded).
 */
final class WorkerTransferProgressTest extends TestCase
{
    public function testTheLineNamesTheFileAndThePercentWithoutMovingTheRunBar(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        // The run bar is put at 30% by the per-file signal…
        $listener->onFileProgress('/media/Movies/Movie.mkv', 3, 10);
        // …and stays there while one file's bytes go past.
        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 430, 1000, 'move-task');

        self::assertCount(2, $reporter->emits);
        self::assertSame($reporter->emits[0]['percent'], $reporter->emits[1]['percent']);
        self::assertStringContainsString('Moving Movie.mkv', $reporter->emits[1]['message']);
        self::assertStringContainsString('43%', $reporter->emits[1]['message']);
    }

    public function testTheLabelDecidesTheVerb(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 500, 1000, 'trash');

        self::assertStringContainsString('Moving to trash Movie.mkv', $reporter->emits[0]['message']);
    }

    /** The two hops FileInstaller makes for an in-place subtitle install name their own verbs. */
    public function testTheInPlaceInstallHopsHaveVerbs(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        $listener->onFileTransferProgress('/media/Movies/Movie.en.srt', 500, 1000, 'trash-original-subtitle');
        $listener->onFileTransferProgress('/media/Movies/Movie.en.srt', 600, 1000, 'install-in-place');

        self::assertStringContainsString('Moving to trash Movie.en.srt', $reporter->emits[0]['message']);
        self::assertStringContainsString('Installing Movie.en.srt', $reporter->emits[1]['message']);
    }

    /** An unknown label still reads as something true rather than as the label. */
    public function testAnUnknownLabelFallsBackToCopying(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 500, 1000, 'something-new');

        self::assertStringContainsString('Copying Movie.mkv', $reporter->emits[0]['message']);
    }

    public function testARepeatOfTheSameReadingIsDropped(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 430, 1000, 'move-task');
        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 431, 1000, 'move-task');
        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 440, 1000, 'move-task');

        self::assertCount(2, $reporter->emits, '43% twice is one thing worth saying, not two');
    }

    /**
 * Never 100. This line is replaced by the file's terminal status, and a copy that
 * says 100% before the install has happened reads as finished when it is not.
 */
    public function testACompletedCopyStillReadsAsInProgress(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 1000, 1000, 'move-task');

        self::assertStringContainsString('99%', $reporter->emits[0]['message']);
    }

    public function testASizelessTransferIsNotDividedByZero(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);

        $listener->onFileTransferProgress('/media/Movies/Movie.mkv', 0, 0, 'move-task');

        self::assertSame([], $reporter->emits);
    }


    public function testFractionalTransferReadingsRoundAndClampAtTheMinimum(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);
        $listener->onFileTransferProgress('/a.mkv', 0, 1000, 'copy-task');
        $listener->onFileTransferProgress('/a.mkv', 436, 1000, 'copy-task');
        $listener->onFileTransferProgress('/a.mkv', 441, 1000, 'copy-task');

        self::assertCount(2, $reporter->emits);
        self::assertStringContainsString('1%', $reporter->emits[0]['message']);
        self::assertStringContainsString('44%', $reporter->emits[1]['message']);
    }

    public function testTransferDeduplicationResetsForTheNextFile(): void
    {
        $reporter = $this->recordingReporter();
        $listener = $this->listener($reporter);
        $listener->onFileTransferProgress('/a.mkv', 50, 100, 'copy-task');
        $listener->onFileProgress('/b.mkv', 1, 2);
        $listener->onFileTransferProgress('/a.mkv', 50, 100, 'copy-task');

        self::assertCount(3, $reporter->emits);
    }

    // Helpers

    private function listener(TaskProgressReporter $reporter): WorkerBatchProgressListener
    {
        return new WorkerBatchProgressListener(
            self::createStub(DiscoveredFilesRecorder::class),
            self::createStub(MercurePublisher::class),
            $reporter,
            new ResultHandler(FileTransferFactory::silentLogger()),
            42,
            TaskKeys::of(MoveFiles::class),
            null,
        );
    }

    private function recordingReporter(): RecordingTaskProgressReporter
    {
        return new RecordingTaskProgressReporter();
    }
}

/** Keeps every emit so the test can read the percent and the line back. */
final class RecordingTaskProgressReporter extends TaskProgressReporter
{
    /** @var list<array{status: string, percent: int, message: string}> */
    public array $emits = [];

    /** @noinspection PhpMissingParentConstructorInspection — nothing below the recording is used. */
    public function __construct() {}

    /** @param array<string, mixed> $extra */
    #[\Override]
    public function emit(
        string  $status,
        int     $percent,
        string  $message,
        ?string $currentFile = null,
        string  $logLevel = 'info',
        array   $extra = [],
    ): void {
        $this->emits[] = ['status' => $status, 'percent' => $percent, 'message' => $message];
    }
}
