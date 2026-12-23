<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\Support\Tasks\CliSignalFunctions;

/**
 * CLI callbacks publish progress snapshots and seed each discovered file once.
 */
final class BatchProgressBridgeCallbacksTest extends TestCase
{
    private BatchProgressBridge $bridge;

    private \App\Tasks\Batch\Progress\RunStopWrites $stopWrites;
    private int $outputLevel;
    /** @var array<string, list<mixed>> */
    private array $observed = [];

    /** Builds the bridge and discovery recorder over observed repository writes. */
    protected function setUp(): void
    {
        $this->outputLevel = ob_get_level();
        $this->observed = ['progress' => [], 'events' => [], 'statuses' => [], 'batches' => [], 'counts' => [], 'seeded' => [], 'discovered' => [], 'stopCounts' => [], 'fileInWork' => []];
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $repo = self::createStub(TaskJobLifecycleRepository::class);
        foreach (['updateProgress' => 'progress', 'updateDiscoveryCounts' => 'counts', 'seedJobFiles' => 'seeded', 'updateRunningCounts' => 'stopCounts', 'writeFileInWork' => 'fileInWork'] as $method => $key) {
            $repo->method($method)->willReturnCallback(function (...$args) use ($key): Result {
                $this->observed[$key][] = $key === 'progress' ? array_slice($args, 0, 4) : $args;
                return Result::successWithInt(1);
            });
        }
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishTaskEvent')->willReturnCallback(function (int $jobId, MercureEvent $event): Result {
            $payload = $event->toArray();
            unset($payload['timestamp']);
            unset($payload['version'], $payload['event_type']);
            $this->observed['events'][] = [$jobId, $payload];
            return Result::success();
        });
        foreach (['publishFileUpdated' => 'statuses', 'publishFileStatusBatch' => 'batches', 'publishFilesDiscovered' => 'discovered'] as $method => $key) {
            $publisher->method($method)->willReturnCallback(function (...$args) use ($key): Result {
                $this->observed[$key][] = $args;
                return Result::success();
            });
        }
        $files = self::createStub(TaskJobRepository::class);
        $files->method('getMediaFileRowsByPaths')->willReturn(Result::successWithArray(['/m/a.mkv' => ['id' => 101]]));
        $this->bridge = new BatchProgressBridge(new \App\Core\Utils\SystemMonotonicClock(), $repo, $publisher, $logger, $handler, new DiscoveredFilesRecorder($files, $repo, $publisher, $logger, $handler), $this->stopWrites = new \App\Tasks\Batch\Progress\RunStopWrites(self::createStub(\App\Core\Logging\LoggerInterface::class), self::createStub(\App\Core\Database\MainConnection::class)));
    }

    /** Releases every output buffer the registered bridge owns. */
    protected function tearDown(): void
    {
        if (ob_get_level() > $this->outputLevel) {
            $this->bridge->teardown();
        }
        while (ob_get_level() > $this->outputLevel) {
            ob_end_clean();
        }
    }

    /** The line of the work before the first file is written at the progress cadence. */
    public function testThePreparingLineIsWrittenAtTheCadence(): void
    {
        $this->bridge->onRunPreparing('Nothing is registered.');
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onRunPreparing('Reading title 1 of 3…');
        $this->bridge->onRunPreparing('Reading title 2 of 3…');

        self::assertSame(['Reading title 1 of 3…'], array_column($this->observed['progress'], 3));
    }

    /** Each transfer label narrates bytes without moving the file-count progress bar. */
    #[DataProvider('transferLabels')]
    public function testTransferKeepsTheRunPercent(string $label, string $verb): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileProgress('/m/a.mkv', 5, 10);
        $this->bridge->onFileTransferProgress('C:\\m\\a.mkv', 51, 100, $label);
        self::assertSame([
            [[42, 'running', 47, 'Processing file 5/10: a.mkv']],
            [42, $this->payload(47, $verb . ' a.mkv… 51%', 'C:\\m\\a.mkv', ['transfer_label' => $label, 'transfer_bytes' => 51, 'transfer_total' => 100])],
        ], [$this->observed['progress'], $this->observed['events'][1] ?? null], 'transfer-label');
    }

    /** Supplies the task transfer labels and the fallback label.
     * @return iterable<string, array{string, string}>
     */
    public static function transferLabels(): iterable
    {
        foreach (['trash' => 'Moving to trash', 'move-task' => 'Moving', 'copy-task' => 'Copying', 'import-move' => 'Importing', 'import-copy' => 'Importing', 'upload' => 'Uploading', 'install' => 'Installing', 'install-in-place' => 'Installing', 'trash-original-subtitle' => 'Moving to trash', 'restore' => 'Restoring', 'unlisted' => 'Copying'] as $label => $verb) {
            yield $label => [$label, $verb];
        }
    }

    /** Repeated percentages coalesce per file and a new file step resets that state. */
    public function testTransferReadingsCoalesceAndClamp(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileTransferProgress('/m/a.mkv', -5, 100, 'copy-task');
        $this->bridge->onFileTransferProgress('/m/a.mkv', 0, 100, 'copy-task');
        $this->bridge->onFileTransferProgress('/m/b.mkv', 0, 100, 'copy-task');
        $this->bridge->onFileTransferProgress('/m/a.mkv', 500, 100, 'copy-task');
        $this->bridge->onFileTransferProgress('/m/a.mkv', 600, 100, 'copy-task');
        $this->bridge->onFileTransferProgress('/m/a.mkv', 1, 0, 'copy-task');
        $this->bridge->onFileProgress('/m/b.mkv', 10, 10);
        $this->bridge->onFileTransferProgress('/m/a.mkv', 600, 100, 'copy-task');
        self::assertSame([
            [42, $this->payload(6, 'Copying a.mkv… 1%', '/m/a.mkv', ['transfer_label' => 'copy-task', 'transfer_bytes' => -5, 'transfer_total' => 100])],
            [42, $this->payload(6, 'Copying b.mkv… 1%', '/m/b.mkv', ['transfer_label' => 'copy-task', 'transfer_bytes' => 0, 'transfer_total' => 100])],
            [42, $this->payload(6, 'Copying a.mkv… 99%', '/m/a.mkv', ['transfer_label' => 'copy-task', 'transfer_bytes' => 500, 'transfer_total' => 100])],
            [42, $this->payload(95, 'Processing file 10/10: b.mkv', '/m/b.mkv', ['current' => 10, 'total' => 10])],
            [42, $this->payload(95, 'Copying a.mkv… 99%', '/m/a.mkv', ['transfer_label' => 'copy-task', 'transfer_bytes' => 600, 'transfer_total' => 100])],
        ], $this->observed['events'], 'transfer-coalescing');
    }

    /** Upload progress uses the run byte ratio and retains it when the run size is unknown. */
    public function testReceivedBytesUseTheRunRatio(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onBytesReceived('/m/a.mkv', 50, 100, 250, 1000);
        $this->bridge->onBytesReceived('/m/b.mkv', 0, 0, 0, 0);
        $this->bridge->onBytesReceived('/m/c.mkv', 200, 100, 2000, 1000);
        $this->bridge->onBytesReceived('/m/d.mkv', 0, 100, -1, 1000);
        self::assertSame([
            [42, $this->payload(23, 'Uploading a.mkv… 50%', '/m/a.mkv', ['transfer_label' => 'upload', 'transfer_bytes' => 50, 'transfer_total' => 100])],
            [42, $this->payload(23, 'Uploading b.mkv… 1%', '/m/b.mkv', ['transfer_label' => 'upload', 'transfer_bytes' => 0, 'transfer_total' => 1])],
            [42, $this->payload(95, 'Uploading c.mkv… 99%', '/m/c.mkv', ['transfer_label' => 'upload', 'transfer_bytes' => 200, 'transfer_total' => 100])],
            [42, $this->payload(6, 'Uploading d.mkv… 1%', '/m/d.mkv', ['transfer_label' => 'upload', 'transfer_bytes' => 0, 'transfer_total' => 100])],
        ], $this->observed['events'], 'upload-ratio');
    }

    /** Status callbacks forward identifiers only while a job is registered. */
    public function testStatusCallbacksRespectRegistration(): void
    {
        $this->bridge->onFileStatusBatch('queued', [1, 2]);
        $this->bridge->onFileTransferProgress('/m/a.mkv', 1, 2, 'copy-task');
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileStatusChanged('changed', 101);
        $this->bridge->onFileStatusBatch('skipped', [101, 102]);
        $this->bridge->teardown();
        $this->bridge->onFileStatusBatch('failed', [103]);
        self::assertSame([[[42, 'changed', 101, 'unchanged', '']], [[42, 'skipped', [101, 102], 'unchanged', []]], []], [$this->observed['statuses'], $this->observed['batches'], $this->observed['events']], 'status-callbacks');
    }

    /** Discovery inserts resolved ids and unresolved paths once per registration. */
    public function testDiscoverySeedsRowsAndResetsDeduplication(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFilesDiscovered(['/m/a.mkv', '/m/b.mkv'], 1, 1);
        $this->bridge->onFilesDiscovered(['/m/a.mkv', '/m/b.mkv'], 2, 4);
        $this->bridge->teardown();
        $this->bridge->register(43, 'test-task', []);
        $this->bridge->onFilesDiscovered(['/m/a.mkv'], 1, 1);
        self::assertSame([
            'counts' => [[42, 2, 2], [42, 4, 2], [43, 1, 1]], 'seeded' => [
                [42, [['mediaFileId' => 101, 'path' => '/m/a.mkv'], ['mediaFileId' => 0, 'path' => '/m/b.mkv']]],
                [43, [['mediaFileId' => 101, 'path' => '/m/a.mkv']]],
            ], 'discovered' => [[42, [101]], [43, [101]]],
            'events' => [
                [42, $this->payload(5, 'Found 2 files; 2 eligible for this task.', '/m', ['discovered_delta' => 2, 'discovered_total' => 2, 'scope_file_count' => 2, 'eligible_file_count' => 2])],
                [42, $this->payload(5, 'Found 4 files; 2 eligible for this task.', '/m', ['discovered_delta' => 0, 'discovered_total' => 2, 'scope_file_count' => 4, 'eligible_file_count' => 2])],
                [43, $this->payload(5, 'Found 1 file; 1 eligible for this task.', null, ['discovered_delta' => 1, 'discovered_total' => 1, 'scope_file_count' => 1, 'eligible_file_count' => 1], 43)],
            ],
        ], ['counts' => $this->observed['counts'], 'seeded' => $this->observed['seeded'], 'discovered' => $this->observed['discovered'], 'events' => $this->observed['events']], 'discovery-rows');
    }

    /**
     * The counts the run has so far ride its progress push, as they do on a web run's, so a
     * running card and the task monitor move with a run started on the command line.
     */
    public function testTheProgressPushCarriesTheRunCounts(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onResultCounts(new TaskRunSummary(10, 3, 1, 2, 1, matched: 4, wouldChange: 5));
        $this->bridge->onFileProgress('/m/a.mkv', 4, 10);
        $published = $this->observed['events'][0] ?? null;
        self::assertIsArray($published, 'pushed');
        self::assertIsArray($published[1], 'payload');
        self::assertSame(
            ['done' => 4, 'whole' => 10, 'evaluated' => 3, 'failed' => 1, 'skipped' => 2, 'changed' => 1, 'matched' => 4, 'would_change' => 5],
            $published[1][TaskProgressEvent::RESULT_COUNTS] ?? null,
            'cli-result-counts',
        );
    }

    /**
     * A stop on the command line, Ctrl+C or the signal Cancel sends, writes the tally the next
     * progress write would have carried before it marks the run canceled, because the canceled
     * sentence on the Task Dashboard is made from the job's counts. A tally a write carried
     * already is not written again.
     */
    public function testAStopWritesTheTallyNoProgressWriteCarriedYet(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onResultCounts(new TaskRunSummary(12, 4, 0, 0, 0));
        $this->bridge->onFileProgress('/m/a.mkv', 4, 12);
        $this->stopWrites->writeNow();
        $carried = count($this->observed['stopCounts']);
        $this->bridge->onResultCounts(new TaskRunSummary(12, 5, 0, 0, 0));
        $this->stopWrites->writeNow();

        $stopCounts = $this->observed['stopCounts'];
        $first = is_array($stopCounts[0] ?? null) ? $stopCounts[0] : [];
        $last = $first[1] ?? null;
        self::assertSame([0, 1, 42, 5], [$carried, count($stopCounts), $first[0] ?? null, $last instanceof TaskRunSummary ? $last->evaluated : null]);
    }

    /** An expired interval emits again and registration starts a fresh interval. */
    public function testProgressResumesAfterTheInterval(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileProgress('/m/a.mkv', 1, 10);
        (new ReflectionProperty($this->bridge, 'lastProgressEmitAt'))->setValue($this->bridge, (hrtime(true) / 1_000_000_000) - SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS - 1);
        $this->bridge->onFileProgress('/m/b.mkv', 2, 10);
        $this->bridge->teardown();
        $this->bridge->register(43, 'test-task', []);
        $this->bridge->onFileProgress('', 3, 10);
        self::assertSame([
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current' => 1, 'total' => 10])],
            [42, $this->payload(19, 'Processing file 2/10: b.mkv', '/m/b.mkv', ['current' => 2, 'total' => 10])],
            [43, $this->payload(28, 'Processing file 3/10', null, ['current' => 3, 'total' => 10], 43)],
        ], $this->observed['events'], 'progress-interval');
    }

    /** The first file in flight and a file after a slow one write at once, and a file after a fast one waits. */
    public function testTheFileInFlightRidesTheProgressCadence(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileProgress('/m/a.mkv', 1, 10);
        $this->bridge->onItemStarted(101, '/m/a.mkv');
        $this->bridge->onItemStarted(102, '/m/b.mkv');
        (new ReflectionProperty($this->bridge, 'lastProgressEmitAt'))->setValue($this->bridge, (hrtime(true) / 1_000_000_000) - SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS - 1);
        $this->bridge->onFileProgress('/m/b.mkv', 2, 10);
        (new ReflectionProperty($this->bridge, 'currentMediaFileSince'))->setValue($this->bridge, (hrtime(true) / 1_000_000_000) - SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS - 1);
        $this->bridge->onItemStarted(103, '/m/c.mkv');
        self::assertSame([
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current' => 1, 'total' => 10])],
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current_media_file_id' => 101])],
            [42, $this->payload(19, 'Processing file 2/10: b.mkv', '/m/b.mkv', ['current' => 2, 'total' => 10, 'current_media_file_id' => 102])],
            [42, $this->payload(19, 'Processing file 2/10: b.mkv', '/m/c.mkv', ['current_media_file_id' => 103])],
        ], $this->observed['events'], 'file-in-flight');
    }

    /** A long read names its file on the row as it starts, unless a progress write has named it already. */
    public function testALongReadNamesItsFileOnTheRowAsItStarts(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileProgress('/m/a.mkv', 1, 10);
        $this->bridge->onItemStarted(101, '/m/a.mkv');
        $this->bridge->onFileReadStarted();
        self::assertSame([], $this->observed['fileInWork'], 'The first file was named by its own start.');

        $this->bridge->onItemStarted(102, '/m/b.mkv');
        $this->bridge->onFileReadStarted();
        $this->bridge->onFileReadStarted();

        self::assertSame([[42, 102]], $this->observed['fileInWork']);
    }

    /**
     * The write that names the next file before that file's own start carries no file in flight,
     * because the file before it has ended, and the next file's start names its own.
     */
    public function testTheWriteThatNamesTheNextFileCarriesNoFileInFlight(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileProgress('/m/a.mkv', 1, 10);
        $this->bridge->onItemStarted(101, '/m/a.mkv');
        (new ReflectionProperty($this->bridge, 'lastProgressEmitAt'))->setValue($this->bridge, null);
        $this->bridge->onFileProgress('/m/b.mkv', 2, 10);
        (new ReflectionProperty($this->bridge, 'currentMediaFileSince'))->setValue($this->bridge, (hrtime(true) / 1_000_000_000) - SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS - 1);
        $this->bridge->onItemStarted(102, '/m/b.mkv');

        self::assertSame([
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current' => 1, 'total' => 10])],
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current_media_file_id' => 101])],
            [42, $this->payload(19, 'Processing file 2/10: b.mkv', '/m/b.mkv', ['current' => 2, 'total' => 10])],
            [42, $this->payload(19, 'Processing file 2/10: b.mkv', '/m/b.mkv', ['current_media_file_id' => 102])],
        ], $this->observed['events'], 'next-file-line');
    }

    /**
     * A file's line that the cadence held back is the line the next write carries, so the row
     * never shows a file the run has already passed.
     */
    public function testALineTheCadenceHeldBackIsTheLineTheNextFileWrites(): void
    {
        $this->bridge->register(42, 'test-task', ['/m']);
        $this->bridge->onFileProgress('/m/a.mkv', 1, 10);
        $this->bridge->onItemStarted(101, '/m/a.mkv');
        $this->bridge->onFileProgress('/m/b.mkv', 2, 10);
        (new ReflectionProperty($this->bridge, 'currentMediaFileSince'))->setValue($this->bridge, (hrtime(true) / 1_000_000_000) - SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS - 1);
        $this->bridge->onItemStarted(102, '/m/b.mkv');
        self::assertSame([
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current' => 1, 'total' => 10])],
            [42, $this->payload(9, 'Processing file 1/10: a.mkv', '/m/a.mkv', ['current_media_file_id' => 101])],
            [42, $this->payload(19, 'Processing file 2/10: b.mkv', '/m/b.mkv', ['current_media_file_id' => 102])],
        ], $this->observed['events'], 'held-back-line');
    }

    /**
     * The write after a file ends names that file, as the write at its start does, and not the
     * folder the run was started on. A file with no row of its own is named too.
     */
    public function testTheWriteAfterAFileEndsNamesThatFile(): void
    {
        $this->bridge->register(42, 'test-task', ['/m/Show']);
        $this->bridge->onFileProgress('/m/Show/a.mkv', 1, 2);
        $this->bridge->onItemStarted(101, '/m/Show/a.mkv');
        (new ReflectionProperty($this->bridge, 'lastProgressEmitAt'))->setValue($this->bridge, null);
        $this->bridge->onFileProgress('', 1, 2);
        $this->bridge->onFileProgress('/m/Show/b.srt', 2, 2);
        $this->bridge->onFileProgress('', 2, 2);

        self::assertSame([
            'Processing file 1/2: a.mkv',
            'Processing file 1/2: a.mkv',
            'Processing file 1/2: a.mkv',
            'Processing file 2/2: b.srt',
            'Processing file 2/2: b.srt',
        ], array_column(array_column($this->observed['events'], 1), 'message'), 'after-file-line');
        self::assertSame(['/m/Show/a.mkv', '/m/Show/a.mkv', '/m/Show/a.mkv', '/m/Show/b.srt', '/m/Show/b.srt'], array_column(array_column($this->observed['events'], 1), 'current_file'));
    }

    /** Output capture caps stored text and ignores later chunks until the next registration. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCapturedOutputIsBoundedAndResets(): void
    {
        require dirname(__DIR__, 3) . '/Support/Tasks/CliSignalFunctions.php';
        $this->bridge->register(42, 'test-task', []);
        echo str_repeat('a', SettingsRegistry::TASK_CLI_OUTPUT_CAPTURE_MAX_BYTES + 1);
        ob_flush();
        echo 'later output';
        ob_flush();
        $cleaned = $this->bridge->teardown();
        $empty = $this->bridge->teardown();
        $this->bridge->register(43, 'test-task', []);
        echo 'new run';
        ob_flush();
        $next = $this->bridge->teardown();
        $expected = str_repeat('a', SettingsRegistry::TASK_CLI_OUTPUT_CAPTURE_KEEP_BYTES)
            . "\n\n[... output truncated – exceeded the 2,097,152-byte capture cap ...]";
        self::assertSame([$expected, '', 'new run', [[true, 2097153], [true, 12], [true, 7]]], [$cleaned, $empty, $next, CliSignalFunctions::$writes], 'capture-cap');
    }

    /** Returns the expected progress fields without the publication timestamp.
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function payload(int $percent, string $message, ?string $path, array $extra, int $jobId = 42): array
    {
        return ['task_job_id' => $jobId, 'status' => 'running', 'percent' => $percent, 'message' => $message, 'current_file' => $path, 'task_key' => 'test-task', 'task_label' => '', 'trigger_source' => 'cli'] + $extra;
    }
}
