<?php

declare(strict_types=1);

namespace App\Tasks\Cli;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Process\WindowsConsoleStop;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Models\ListedFilesTable;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\RunStopSignal;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\ConnectionUpdateLines;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

/**
 * CLI-path {@see BatchProgressListener}. It mirrors BatchProcessor progress into the `jobs`
 * table and Mercure, and owns the CLI-only concerns of terminal output capture and the handling of
 * SIGINT, SIGTERM, and the stop signal that the page's Cancel sends ({@see RunStopSignal}), which
 * on Windows are a Ctrl+C and a Ctrl+Break of the console ({@see WindowsConsoleStop}).
 *
 * BatchProcessor holds this object as an injected {@see BatchProgressListener}, so no
 * global state leaks across runs. {@see register()} installs the process-level parts that
 * are CLI-scoped, the output buffer and the signal handlers, and {@see teardown()} removes
 * them and returns the captured output.
 */
final class BatchProgressBridge implements BatchProgressListener
{
    /** @var callable|null Stored signal handler for teardown. */
    private mixed $signalHandler = null;

    /** @var array<string, int> The paths the run listed, each with its library ID or 0. */
    private array $cliDiscoveredSeenPaths = [];

    /** Why the run's list of files could not be written, or '' while it could. See {@see listNotWritten()}. */
    private string $listNotWritten = '';

    /**
     * The run's step list, which every write carries, as a run of the task worker writes it, or
     * null for a run whose job another process owns.
     */
    private ?BatchRunStages $stages = null;

    /** The job this bridge is registered for (set by register()). */
    private int $taskJobId = 0;

    /** Task name for the current run (set by register()). */
    private string $taskKey = '';

    /** Primary target path for the current run (set by register()). */
    private ?string $taskPrimaryPath = null;

    /** Accumulated terminal output. */
    private string $rawOutput = '';

    /**
     * The output buffer level this bridge's capture occupies, or null when it has none.
     *
     * Teardown ends only that buffer. A bridge whose registration never ran owns no buffer,
     * and the one on top belongs to its caller.
     */
    private ?int $outputCaptureLevel = null;

    /** Whether the output accumulator hit its 2 MB cap. */
    private bool $rawOutputCapped = false;

    private ?float $lastProgressEmitAt = null;

    /** The file the run is processing, or null before the first one starts. */
    private ?int $currentMediaFileId = null;

    /** The file the run's row names, or null when it names none. */
    private ?int $writtenMediaFileId = null;

    /** The path {@see onItemStarted()} named with the file in flight. */
    private string $currentMediaFilePath = '';

    /**
     * Whether the run has named another file since the file in flight started, so that file has
     * ended and the next file's own ID is not known yet.
     */
    private bool $currentFileEnded = false;

    /** When the current file started, on the monotonic clock. */
    private float $currentMediaFileSince = 0.0;

    /** The run's tally so far, which the next progress write carries. */
    private ?TaskRunSummary $resultCounts = null;

    /** The number RunStopWrites gave the writer of a tally no progress write has carried yet, or null while there is none. */
    private ?int $countsHold = null;

    /** The line onFileProgress() last wrote, which onItemStarted() repeats. */
    private string $lastProgressLine = '';

    /**
     * The file the run reached last, from a file's start, which the write after the file ends
     * names, because that write reports the settled count with no path of its own.
     */
    private string $itemPath = '';

    /**
     * How a transfer label reads on the job row. Anything unlisted says "Copying", which
     * is true of every transfer that gets this far.
     *
     * @var array<string, string>
     */
    private const array TRANSFER_VERBS = [
        'trash' => 'Moving to trash',
        'move-task' => 'Moving',
        'copy-task' => 'Copying',
        'import-move' => 'Importing',
        'import-copy' => 'Importing',
        'upload' => 'Uploading',
        'install' => 'Installing',
        'install-in-place' => 'Installing',
        'trash-original-subtitle' => 'Moving to trash',
        'restore' => 'Restoring',
        'checksum-read' => 'Reading',
    ];

    /**
     * The last percent published per file, so a repeat of the same reading is dropped
     * rather than published again.
     *
     * @var array<string, int>
     */
    private array $lastTransferPercent = [];

    /**
     * The percent onFileProgress() last put on the run bar, so a transfer line can narrate
     * one file without moving it.
     */
    private int $lastJobPercent = 6;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MercurePublisher          $mercurePublisher,
        private readonly LoggerInterface           $logger,
        private readonly ResultHandler             $resultHandler,
        private readonly DiscoveredFilesRecorder   $discoveredFilesRecorder,
        private readonly RunStopWrites             $runStopWrites,
    ) {}

    // Lifecycle.

    /**
     * Bind this bridge to a job and install the CLI-only process hooks: the output capture
     * and the signal handlers.
     *
     * @param string[] $targetPaths
     */
    public function register(int $taskJobId, string $taskKey, array $targetPaths, ?BatchRunStages $stages = null): void
    {
        $this->taskJobId = $taskJobId;
        $this->stages = $stages;
        $this->taskKey = $taskKey;
        $this->taskPrimaryPath = !empty($targetPaths) ? (string) $targetPaths[0] : null;
        $this->cliDiscoveredSeenPaths = [];
        $this->listNotWritten = '';
        $this->lastProgressEmitAt = null;
        $this->currentMediaFileId = null;
        $this->writtenMediaFileId = null;
        $this->currentMediaFilePath = '';
        $this->currentFileEnded = false;
        $this->lastProgressLine = '';
        $this->itemPath = '';

        $this->registerOutputCapture();
        $this->registerSignalHandlers($taskJobId);
    }

    /**
     * Tear down the output capture and signal handlers.
     *
     * @return string The captured raw output (after stripping \r lines and collapsing blank lines).
     */
    public function teardown(): string
    {
        $this->closeOutputCapture();

        $rawOutput = trim($this->rawOutput);
        $this->rawOutput = '';
        $this->rawOutputCapped = false;

        if ($this->signalHandler !== null && WindowsConsoleStop::takesStops()) {
            WindowsConsoleStop::stopTaking();
            $this->signalHandler = null;
        }
        if ($this->signalHandler !== null && function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            $stop = RunStopSignal::number();
            if ($stop !== null) {
                pcntl_signal($stop, SIG_DFL);
            }
            $this->signalHandler = null;
        }

        // Strip inline terminal progress lines (\r) and collapse blank lines.
        if ($rawOutput !== '') {
            $rawOutput = preg_replace('/\r[^\n]*/u', '', $rawOutput) ?? $rawOutput;
            $rawOutput = preg_replace('/(\n[ \t]*){3,}/u', "\n\n", $rawOutput) ?? $rawOutput;
            $rawOutput = trim($rawOutput);
        }

        $this->cliDiscoveredSeenPaths = [];
        $this->listNotWritten = '';
        $this->releaseCountsHold();
        $this->resultCounts = null;
        $this->taskJobId = 0;
        $this->stages = null;

        return $rawOutput;
    }

    // BatchProgressListener.

    public function onFilesDiscovered(array $files, int $total, int $scopeFileCount): void
    {
        if ($this->taskJobId < 1) {
            return;
        }

        $this->stages?->discovered();
        // Resolve and seed runtime.job_files through the shared recorder. A per-batch
        // re-announcement is a no-op, because paths are deduped against
        // $cliDiscoveredSeenPaths.
        $eligibleFileCount = max($total, count($files));
        $scopeFileCount = max($eligibleFileCount, $scopeFileCount);
        $listed = $this->discoveredFilesRecorder->record(
            $this->taskJobId,
            $files,
            $this->cliDiscoveredSeenPaths,
            $scopeFileCount,
            $eligibleFileCount,
        )->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            $this->listNotWritten = ReaderMessage::of($listed);
            return;
        }
        // The run's row says the files were found before the first of them is worked on, so the
        // list stays the run's whatever way the run ends.
        $this->writeStages();
        $this->announce($listed->getValue(), $eligibleFileCount, $scopeFileCount);
    }

    public function onListingStarted(): void
    {
        $this->writeStages();
    }

    public function onFilesListedInTable(ListedFilesTable $table, int $afterSeq, int $lastSeq): void
    {
        if ($this->taskJobId < 1 || $this->listNotWritten !== '') {
            return;
        }
        $listed = $this->discoveredFilesRecorder->recordFromWorkingTable($this->taskJobId, $table, $afterSeq, $lastSeq)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            $this->listNotWritten = ReaderMessage::of($listed);
        }
    }

    public function onListComplete(int $total, int $scopeFileCount, int $listed): void
    {
        if ($this->taskJobId < 1 || $this->listNotWritten !== '') {
            return;
        }
        $eligibleFileCount = max($total, $listed);
        $scopeFileCount = max($eligibleFileCount, $scopeFileCount);
        $this->discoveredFilesRecorder->countDiscovered($this->taskJobId, $scopeFileCount, $eligibleFileCount);
        $this->stages?->discovered();
        $this->writeStages();
        $this->announce($listed, $eligibleFileCount, $scopeFileCount);
        $this->discoveredFilesRecorder->announceListed($this->taskJobId);
    }

    public function useListedIds(array $ids): void
    {
        $this->cliDiscoveredSeenPaths = $ids;
    }

    /** Writes the run's stage list to its row at once, so the row says where the run is. */
    private function writeStages(): void
    {
        if ($this->taskJobId < 1 || $this->stages === null) {
            return;
        }
        $encoded = Json::encodeDisplayValue($this->stages->snapshot()->toArray());
        if ($encoded !== null) {
            $this->taskJobLifecycleRepository->updateStages($this->taskJobId, $encoded)->log($this->resultHandler, __METHOD__);
        }
    }

    /** Announces the run's count once its list is written, which the progress card and the Task Monitor show. */
    private function announce(int $freshCount, int $eligibleFileCount, int $scopeFileCount): void
    {
        if ($freshCount < 1 && $scopeFileCount < 1) {
            return;
        }

        $scopeLabel = CountFormatter::withNoun($scopeFileCount, 'file', 'files');
        $message = $eligibleFileCount > 0
            ? sprintf('Found %s; %s eligible for this task.', $scopeLabel, CountFormatter::format($eligibleFileCount))
            : sprintf('Found %s; none matched this task\'s input rules.', $scopeLabel);

        $event = TaskProgressEvent::make(
            $this->taskJobId,
            'running',
            5,
            $message,
            $this->taskPrimaryPath,
            $this->taskKey,
            [
                'trigger_source'      => 'cli',
                'discovered_delta'    => $freshCount,
                'discovered_total'    => $eligibleFileCount,
                'scope_file_count'    => $scopeFileCount,
                'eligible_file_count' => $eligibleFileCount,
            ],
        );
        $this->mercurePublisher->publishTaskEvent($this->taskJobId, $event)->log($this->resultHandler, __METHOD__);
    }

    public function listNotWritten(): string
    {
        return $this->listNotWritten;
    }

    public function listedFileId(string $path): int
    {
        return $this->cliDiscoveredSeenPaths[$path] ?? 0;
    }

    public function onRunPreparing(string $line): void
    {
        $now = $this->monotonicClock->now();
        if ($this->taskJobId < 1
            || ($this->lastProgressEmitAt !== null && ($now - $this->lastProgressEmitAt) < SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS)) {
            return;
        }
        $this->writeProgress($this->lastJobPercent, $line, $this->taskPrimaryPath, []);
        $this->lastProgressEmitAt = $now;
    }

    public function onFileProgress(string $filePath, int $current, int $total): void
    {
        if ($this->taskJobId < 1) {
            return;
        }

        $normalizedTotal = max(1, $total);
        $normalizedCurrent = max(0, min($current, $normalizedTotal));
        $isFinalStep = $normalizedCurrent >= $normalizedTotal;
        $percent = min(95, max(6, (int) floor(($normalizedCurrent / $normalizedTotal) * 95)));
        $this->lastJobPercent = $percent;
        $this->stages?->progressed($current, $total);
        // A new file starts a new transfer story; the previous one's readings are done.
        $this->lastTransferPercent = [];

        if (trim($filePath) !== '') {
            $this->itemPath = $filePath;
            // A line that names another file than the one in flight comes before that file's
            // own start, so the file in flight has ended and the write carries no file.
            if ($this->currentMediaFileId !== null && !self::samePath($filePath, $this->currentMediaFilePath)) {
                $this->currentFileEnded = true;
            }
        }
        $displayPath = $this->itemPath !== '' ? $this->itemPath : ($this->taskPrimaryPath ?? '');
        $line = 'Processing file ' . $normalizedCurrent . '/' . $normalizedTotal;
        if ($displayPath !== '') {
            $line .= ': ' . PathNormalizer::baseName($displayPath);
        }

        // The line is kept even when the cadence holds its write back, because the next write,
        // the next file's start or the next step past the interval, carries it.
        $this->lastProgressLine = $line;

        $now = $this->monotonicClock->now();
        if (
            !$isFinalStep
            && $this->lastProgressEmitAt !== null
            && ($now - $this->lastProgressEmitAt) < SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS
        ) {
            return;
        }

        $this->writeProgress($percent, $line, $displayPath !== '' ? $displayPath : $this->taskPrimaryPath, [
            'current' => $normalizedCurrent,
            'total'   => $normalizedTotal,
        ]);
        $this->lastProgressEmitAt = $now;

        // Browser row mutations are published per batch from the typed mutation facts the
        // reconciler emits, through App\Tasks\Batch\Progress\TaskRowMutationDispatcher,
        // rather than by rescanning task_file_history. This bridge only mirrors progress.

        // Flush the ob buffer so terminal output appears live while it is captured.
        if (ob_get_level() > 0) {
            ob_flush();
        }
    }

    /**
     * Keeps the tally for the next progress write, which the cadence already spaces, and holds a
     * writer of it in {@see RunStopWrites} until that write, because a stop writes only what is held
     * there before it marks the run canceled, and the canceled sentence on the Task Dashboard is made
     * from the job's counts.
     */
    public function onResultCounts(TaskRunSummary $counts): void
    {
        $this->resultCounts = $counts;
        if ($this->countsHold !== null || $this->taskJobId < 1) {
            return;
        }
        $this->countsHold = $this->runStopWrites->hold(function (): void {
            $this->countsHold = null;
            if ($this->resultCounts !== null && $this->taskJobId > 0) {
                $this->taskJobLifecycleRepository->updateRunningCounts($this->taskJobId, $this->resultCounts)
                    ->log($this->resultHandler, __METHOD__);
            }
        });
    }

    /**
     * Records the file in flight and writes it. Inside the progress cadence it writes only for
     * a run's first file or when the file before it was in flight for at least
     * {@see SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS}, as
     * TaskProgressReporter::setCurrentMediaFileId() does. The write carries the line of the
     * newest file the run reported, even one whose own write the cadence held back.
     */
    public function onItemStarted(int $mediaFileId, string $path): void
    {
        if ($this->taskJobId < 1) {
            return;
        }
        if (trim($path) !== '') {
            $this->itemPath = $path;
        }
        if ($mediaFileId < 1) {
            return;
        }
        if ($mediaFileId === $this->currentMediaFileId) {
            $this->currentFileEnded = false;

            return;
        }

        $now = $this->monotonicClock->now();
        $forced = $this->currentMediaFileId === null
            || ($now - $this->currentMediaFileSince) >= SettingsRegistry::TASK_FILE_IN_FLIGHT_MIN_SECONDS;
        $this->currentMediaFileId = $mediaFileId;
        $this->currentMediaFilePath = $path;
        $this->currentFileEnded = false;
        $this->currentMediaFileSince = $now;
        if (
            !$forced
            && $this->lastProgressEmitAt !== null
            && ($now - $this->lastProgressEmitAt) < SettingsRegistry::TASK_PROGRESS_EMIT_INTERVAL_SECONDS
        ) {
            return;
        }

        $line = $this->lastProgressLine !== '' ? $this->lastProgressLine : 'Processing ' . PathNormalizer::baseName($path);
        $this->writeProgress($this->lastJobPercent, $line, $path, []);
        $this->lastProgressEmitAt = $now;
    }

    public function onFileReadStarted(): void
    {
        if ($this->taskJobId < 1 || $this->currentMediaFileId === null || $this->currentMediaFileId === $this->writtenMediaFileId) {
            return;
        }
        $written = $this->taskJobLifecycleRepository->writeFileInWork($this->taskJobId, $this->currentMediaFileId)->log($this->resultHandler, __METHOD__);
        if ($written->isSuccess()) {
            $this->writtenMediaFileId = $this->currentMediaFileId;
        }
    }

    /** The line while the run asks the connections about the title folder at `$titlePath`, with the step list. */
    public function onUpdateStarted(string $titlePath): void
    {
        $this->stages?->updateStarted($titlePath);
        $this->writeLineNow(ConnectionUpdateLines::started($titlePath));
    }

    /** The line while the end of the run waits for `$app` to list the moved titles, with the step list. */
    public function onUpdateWaits(int $titles, string $app): void
    {
        $this->stages?->updateWaits();
        $this->writeLineNow(ConnectionUpdateLines::waits($titles, $app));
    }

    public function onUpdateFinished(): void
    {
        $this->stages?->updateFinished();
        $this->writeLineNow(ConnectionUpdateLines::finished());
    }

    /**
     * Writes the step list as it stands now with `$line` at `$percent`, as after a step of the
     * run's end, such as {@see BatchRunStages::FINALIZING_LINE} at 95.
     */
    public function writeSteps(int $percent, string $line): void
    {
        $this->lastJobPercent = $percent;
        $this->writeLineNow($line);
    }

    /** One write of `$line` at once, outside the cadence, because a step changed. */
    private function writeLineNow(string $line): void
    {
        if ($this->taskJobId < 1) {
            return;
        }
        $this->lastProgressLine = $line;
        $this->writeProgress($this->lastJobPercent, $line, $this->taskPrimaryPath, []);
        $this->lastProgressEmitAt = $this->monotonicClock->now();
    }

    /** Lets go of the held tally, because a write carried it or the run is over. */
    private function releaseCountsHold(): void
    {
        if ($this->countsHold !== null) {
            $this->runStopWrites->release($this->countsHold);
            $this->countsHold = null;
        }
    }

    /**
     * One progress write to the job row and its Mercure event, carrying the file in flight. A
     * write after that file ended clears it on the row, as 0, which every reader takes for no
     * file, and its event names none, so the monitor never marks a file the run has passed.
     *
     * @param array<string, mixed> $extra
     */
    private function writeProgress(int $percent, string $line, ?string $currentFile, array $extra): void
    {
        $inFlight = $this->currentFileEnded ? null : $this->currentMediaFileId;
        $stages = $this->stages?->snapshot()->toArray();
        $stagesJson = $stages === null ? null : Json::encodeDisplayValue($stages);
        $written = $this->taskJobLifecycleRepository->updateProgress(
            $this->taskJobId,
            'running',
            $percent,
            $line,
            stagesJson: $stagesJson,
            currentMediaFileId: $this->currentFileEnded && $this->currentMediaFileId !== null ? 0 : $inFlight,
            resultCounts: $this->resultCounts,
        )->log($this->resultHandler, __METHOD__);
        if ($written->isSuccess()) {
            $this->writtenMediaFileId = $inFlight;
            $this->releaseCountsHold();
        }

        $extra = ['trigger_source' => 'cli'] + $extra;
        if ($stages !== null) {
            $extra['stages'] = $stages;
        }
        if ($inFlight !== null) {
            $extra['current_media_file_id'] = $inFlight;
        }
        // The counts ride the push as they do on a web run's, so a running card's results and the
        // task monitor's count move with a run started on the command line too.
        $counts = $this->resultCounts?->progressCounts();
        if ($counts !== null) {
            $extra[TaskProgressEvent::RESULT_COUNTS] = $counts;
        }
        $event = TaskProgressEvent::make(
            $this->taskJobId,
            'running',
            $percent,
            $line,
            $currentFile,
            $this->taskKey,
            $extra,
        );

        $this->mercurePublisher->publishTaskEvent($this->taskJobId, $event)->log($this->resultHandler, __METHOD__);
    }

    /**
     * One file's copy, narrated on the job row while it happens.
     *
     * The transfer percent and the line move while the job's percent does not. This
     * narrates one file inside a run whose bar is driven by file count, and letting a byte
     * percentage steer it would send it backwards on every new file. It is coalesced per
     * file for the same reason the worker listener is: a percentage is a snapshot, and a
     * reading the next one has already superseded is worth nothing.
     */
    public function onFileTransferProgress(string $filePath, int $bytesDone, int $bytesTotal, string $label): void
    {
        if ($this->taskJobId < 1 || $bytesTotal < 1) {
            return;
        }

        $percent = min(99, max(1, (int) round(($bytesDone / $bytesTotal) * 100)));
        if (($this->lastTransferPercent[$filePath] ?? -1) === $percent) {
            return;
        }
        $this->lastTransferPercent[$filePath] = $percent;

        $line = sprintf(
            '%s %s… %d%%',
            self::TRANSFER_VERBS[$label] ?? 'Copying',
            PathNormalizer::baseName($filePath),
            $percent,
        );

        $event = TaskProgressEvent::make(
            $this->taskJobId,
            'running',
            $this->lastJobPercent,
            $line,
            $filePath,
            $this->taskKey,
            [
                'trigger_source' => 'cli',
                'transfer_label' => $label,
                'transfer_bytes' => $bytesDone,
                'transfer_total' => $bytesTotal,
            ],
        );

        $this->mercurePublisher->publishTaskEvent($this->taskJobId, $event)->log($this->resultHandler, __METHOD__);
    }

    /** An arriving file on the job row, with the job's percent at the run's share of bytes. */
    public function onBytesReceived(string $filePath, int $fileBytes, int $fileSize, int $runBytes, int $runSize): void
    {
        if ($runSize > 0) {
            $this->lastJobPercent = min(95, max(6, (int) floor(($runBytes / $runSize) * 95)));
        }
        $this->onFileTransferProgress($filePath, $fileBytes, max(1, $fileSize), 'upload');
    }

    public function onFileStatusChanged(string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): void
    {
        if ($this->taskJobId < 1) {
            return;
        }

        $this->mercurePublisher->publishFileUpdated($this->taskJobId, $status, $mediaFileId, $lane, $reason)
            ->log($this->resultHandler, __METHOD__);
    }

    public function onFileStatusBatch(string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): void
    {
        if ($this->taskJobId < 1) {
            return;
        }

        $this->mercurePublisher->publishFileStatusBatch($this->taskJobId, $status, $mediaFileIds, $lane, $reasons)
            ->log($this->resultHandler, __METHOD__);
    }

    // Output capture, capped at 2 MB.

    private function registerOutputCapture(): void
    {
        $this->rawOutput = '';
        $this->rawOutputCapped = false;

        $started = ob_start(function (string $chunk, int $phase): string {
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                $this->outputCaptureLevel = null;
            }
            if (!$this->rawOutputCapped) {
                $this->rawOutput .= $chunk;
                if (strlen($this->rawOutput) > SettingsRegistry::TASK_CLI_OUTPUT_CAPTURE_MAX_BYTES) {
                    $this->rawOutput = substr($this->rawOutput, 0, SettingsRegistry::TASK_CLI_OUTPUT_CAPTURE_KEEP_BYTES)
                        . "\n\n[... output truncated – exceeded the "
                        . CountFormatter::format(SettingsRegistry::TASK_CLI_OUTPUT_CAPTURE_MAX_BYTES)
                        . "-byte capture cap ...]\n";
                    $this->rawOutputCapped = true;
                }
            }
            fwrite(STDOUT, $chunk);
            return '';
        }, 0);
        if ($started) {
            $this->outputCaptureLevel = ob_get_level();
        }
    }

    /**
     * Closes the capture only when it is the current output buffer.
     */
    private function closeOutputCapture(): void
    {
        if ($this->outputCaptureLevel !== null && ob_get_level() === $this->outputCaptureLevel) {
            @ob_end_clean();
        }
    }

    // Signal handlers for SIGINT, SIGTERM, and the stop signal of the page's Cancel.

    /**
     * Ends the run canceled once it read between two groups that Cancel was pressed for it, as a
     * stop signal ends it but without ending the process, which then returns, so Cancel on
     * Windows, which sends a run in a person's console no Ctrl+Break, never has to end it.
     */
    public function endCanceledByCancel(): void
    {
        if ($this->taskJobId < 1) {
            return;
        }
        $this->logger->info('The task is being canceled, because its run was canceled.', LogChannel::CLI);
        $this->endCanceled('Cancel');
    }

    /**
     * Writes the results the run holds, marks the files it did not reach, ends its job canceled
     * with "Canceled by user (`$stop`)." as its message, and says so on the page and in the
     * console.
     */
    private function endCanceled(string $stop): void
    {
        $taskJobId = $this->taskJobId;
        $this->logger->debug(sprintf('Stop signal: %s. Task run: %d.', LogText::name($stop), $taskJobId), LogChannel::CLI);

        // Flush and discard the output buffer so the ob callback does not fire on a
        // partially written chunk after the process state is torn down.
        $this->closeOutputCapture();
        $this->rawOutput = '';
        $this->rawOutputCapped = false;

        // The results of the files the run finished and holds are written before the files it
        // did not reach are marked, so a finished file never reads as not reached.
        $this->runStopWrites->writeNow();

        // Mark the job as canceled in the database, its unreached files first.
        $this->taskJobLifecycleRepository->finalizeUnresolvedJobFiles($taskJobId, 'canceled')
            ->log($this->resultHandler, __METHOD__);
        $this->taskJobLifecycleRepository->markFinished($taskJobId, 'canceled', 'Canceled by user (' . $stop . ').')
            ->log($this->resultHandler, __METHOD__);

        // Publish a Mercure cancellation event so the UI updates immediately. It carries
        // the percent the run reached, which the row keeps.
        $this->taskJobLifecycleRepository->updateProgress($taskJobId, 'canceled', 0, 'CLI task canceled by user.')
            ->log($this->resultHandler, __METHOD__);
        $cancelEvent = TaskProgressEvent::make(
            $taskJobId,
            'canceled',
            $this->taskJobLifecycleRepository->storedPercent($taskJobId) ?? 0,
            'CLI task canceled by user.',
            $this->taskPrimaryPath,
            $this->taskKey,
            ['trigger_source' => 'cli'],
        );
        $this->mercurePublisher->publishTaskEvent($taskJobId, $cancelEvent)->log($this->resultHandler, __METHOD__);

        $this->logger->info(sprintf('Job #%d was canceled. Exiting.', $taskJobId), LogChannel::CLI);
    }

    private function registerSignalHandlers(int $taskJobId): void
    {

        $cancelRun = function (string $sigName): void {
            $this->logger->info('The task is being canceled after a stop signal.', LogChannel::CLI);
            $this->endCanceled($sigName);

            exit(130);
        };

        // Windows has no signals, so a Ctrl+C of the console runs the handler of SIGINT, and the
        // Ctrl+Break that Cancel and a stop of the service send runs the one of their signals.
        $windowsHandler = static function (bool $ctrlC) use ($cancelRun): void {
            $cancelRun($ctrlC ? 'Ctrl+C' : 'Ctrl+Break (Cancel or a stop of the service)');
        };
        if (WindowsConsoleStop::onStop($windowsHandler)) {
            $this->signalHandler = $windowsHandler;
            $this->logger->debug(sprintf('Console stop handler registered for task job %d.', $taskJobId), LogChannel::CLI);

            return;
        }
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);

        $this->signalHandler = $handler = static function (int $signo) use ($cancelRun): void {
            $cancelRun(match ($signo) {
                SIGINT => 'SIGINT (Ctrl+C)',
                SIGTERM => 'SIGTERM',
                default => 'SIGUSR1 (Cancel)',
            });
        };

        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
        // The page's Cancel asks a run to stop with this signal before it sends SIGTERM, and the
        // signal's default action ends the process at once, so a run on the command line takes it
        // too and writes the results it holds before it ends.
        $stop = RunStopSignal::number();
        if ($stop !== null) {
            pcntl_signal($stop, $handler);
        }

        $this->logger->debug(sprintf(
            'Signal handlers registered for task job %d (pid=%d).',
            $taskJobId,
            function_exists('getmypid') ? (int) getmypid() : 0,
        ), LogChannel::CLI);
    }

    /** Whether two paths name one file, whichever way their separators lean. */
    private static function samePath(string $one, string $other): bool
    {
        return PathNormalizer::toUnix($one) === PathNormalizer::toUnix($other);
    }
}
