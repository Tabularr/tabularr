<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Models\ListedFilesTable;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Execution\Models\TaskRunSummary;

/**
 * Worker-path {@see BatchProgressListener} used when a batch/user task runs
 * in-process under {@see \App\Tasks\Execution\TaskWorkerService} via
 * {@see \App\Tasks\Execution\BatchTaskAdapter}.
 *
 * It carries the three signals of discovery, progress and per-file updates in one injected
 * object. {@see WorkerBatchProgressListenerFactory} builds it per run, so none of its
 * state, meaning the discovered-paths dedup set and the bound reporter and job, can survive
 * into the next job on a long-lived worker.
 */
final class WorkerBatchProgressListener implements BatchProgressListener
{
    /**
     * How a transfer label reads on the task monitor. Anything unlisted says "Copying",
     * which is true of every transfer that gets this far.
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

    /** @var array<string, int> The paths the run listed, each with its library ID or 0. */
    private array $seenPaths = [];

    /** Why the run's list of files could not be written, or '' while it could. See {@see listNotWritten()}. */
    private string $listNotWritten = '';

    /**
     * The last percent published per file, so a repeat of the same reading is dropped
     * rather than published again. Per run, like everything else on this object.
     *
     * @var array<string, int>
     */
    private array $lastTransferPercent = [];

    /**
     * The percent onFileProgress() last put on the run bar, so a transfer line can narrate
     * a file without moving it.
     */
    private int $lastJobPercent = 5;

    /** The line onFileProgress() last emitted, which onItemStarted() repeats. */
    private string $lastProgressLine = '';

    public function __construct(
        private readonly DiscoveredFilesRecorder $discoveredFilesRecorder,
        private readonly MercurePublisher        $mercurePublisher,
        private readonly TaskProgressReporter    $reporter,
        private readonly ResultHandler           $resultHandler,
        private readonly int                     $jobId,
        private readonly string                  $taskKey,
        private readonly ?string                 $primaryPath,
        private readonly ?BatchRunStages         $stages = null,
    ) {}

    public function onFilesDiscovered(array $files, int $total, int $scopeFileCount): void
    {
        if ($this->jobId < 1) {
            return;
        }

        $eligibleFileCount = max($total, count($files));
        $scopeFileCount = max($eligibleFileCount, $scopeFileCount);
        $this->stages?->discovered();
        $listed = $this->discoveredFilesRecorder->record(
            $this->jobId,
            $files,
            $this->seenPaths,
            $scopeFileCount,
            $eligibleFileCount,
        )->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            $this->listNotWritten = ReaderMessage::of($listed);
            return;
        }
        // The run's row says the files were found before the first of them is worked on, so the
        // list stays the run's whatever way the run ends.
        $this->reporter->writeStages();
        $this->announce($listed->getValue(), $eligibleFileCount, $scopeFileCount);
    }

    public function onListingStarted(): void
    {
        if ($this->jobId > 0) {
            $this->reporter->writeStages();
        }
    }

    public function onFilesListedInTable(ListedFilesTable $table, int $afterSeq, int $lastSeq): void
    {
        if ($this->jobId < 1 || $this->listNotWritten !== '') {
            return;
        }
        $listed = $this->discoveredFilesRecorder->recordFromWorkingTable($this->jobId, $table, $afterSeq, $lastSeq)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            $this->listNotWritten = ReaderMessage::of($listed);
        }
    }

    public function onListComplete(int $total, int $scopeFileCount, int $listed): void
    {
        if ($this->jobId < 1 || $this->listNotWritten !== '') {
            return;
        }
        $eligibleFileCount = max($total, $listed);
        $scopeFileCount = max($eligibleFileCount, $scopeFileCount);
        $this->discoveredFilesRecorder->countDiscovered($this->jobId, $scopeFileCount, $eligibleFileCount);
        $this->stages?->discovered();
        $this->reporter->writeStages();
        $this->announce($listed, $eligibleFileCount, $scopeFileCount);
        $this->discoveredFilesRecorder->announceListed($this->jobId);
    }

    public function useListedIds(array $ids): void
    {
        $this->seenPaths = $ids;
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
            $this->jobId,
            'running',
            5,
            $message,
            $this->primaryPath,
            $this->taskKey,
            [
                'discovered_delta'    => $freshCount,
                'discovered_total'    => $eligibleFileCount,
                'scope_file_count'    => $scopeFileCount,
                'eligible_file_count' => $eligibleFileCount,
                'discovered_source'   => 'worker-batch-memory',
            ],
        );
        $this->mercurePublisher->publishTaskEvent($this->jobId, $event)->log($this->resultHandler, __METHOD__);
    }

    public function listNotWritten(): string
    {
        return $this->listNotWritten;
    }

    public function listedFileId(string $path): int
    {
        return $this->seenPaths[$path] ?? 0;
    }

    public function onRunPreparing(string $line): void
    {
        $this->reporter->emit('running', $this->lastJobPercent, $line);
    }

    public function onFileProgress(string $filePath, int $current, int $total): void
    {
        $pct = $total > 0 ? min(90, max(5, (int) round(($current / $total) * 85 + 5))) : 5;
        $this->lastJobPercent = $pct;
        $this->stages?->progressed($current, $total);
        $this->lastProgressLine = 'Processing file ' . $current . ' of ' . $total . '…';
        $this->reporter->emit('running', $pct, $this->lastProgressLine);
        // A new file starts a new transfer story; the previous one's readings are done.
        $this->lastTransferPercent = [];

        // Row-mutation publishing is deliberately not driven off the progress cadence. A
        // browser row mutation is published per batch from the typed mutation facts the
        // reconciler emits, through App\Tasks\Batch\Progress\TaskRowMutationDispatcher.
        // This listener mirrors progress alone, with no history rescan and no row deltas.
    }

    /** Hands the tally to the reporter, which writes it with its next flush. */
    public function onResultCounts(TaskRunSummary $counts): void
    {
        $this->reporter->setResultCounts($counts);
    }

    /** Hands the file to the reporter, which writes it with its next flush. */
    public function onItemStarted(int $mediaFileId, string $path): void
    {
        if ($this->jobId < 1 || $mediaFileId < 1) {
            return;
        }

        $this->reporter->setCurrentMediaFileId($mediaFileId);
        $this->reporter->emit('running', $this->lastJobPercent, $this->lastProgressLine !== '' ? $this->lastProgressLine : 'Processing ' . LogText::name(basename($path)) . '…');
    }

    public function onFileReadStarted(): void
    {
        $this->reporter->writeFileInWork();
    }

    public function onUpdateStarted(string $titlePath): void
    {
        $this->stages?->updateStarted($titlePath);
        $this->reporter->forceNextStageFlush();
        $this->reporter->emit('running', $this->lastJobPercent, ConnectionUpdateLines::started($titlePath));
    }

    /**
     * The card's line while the end of the run waits for `$app` to list `$titles` moved titles at
     * their new folders before it sends each its metadata refresh, which can take a minute, in place
     * of the first title's folder that {@see onUpdateStarted()} named.
     */
    public function onUpdateWaits(int $titles, string $app): void
    {
        $this->stages?->updateWaits();
        $this->reporter->forceNextStageFlush();
        $this->reporter->emit('running', $this->lastJobPercent, ConnectionUpdateLines::waits($titles, $app));
    }

    public function onUpdateFinished(): void
    {
        $this->stages?->updateFinished();
        $this->reporter->forceNextStageFlush();
        $this->reporter->emit('running', $this->lastJobPercent, ConnectionUpdateLines::finished());
    }

    /**
     * Mirror one file's copy progress into the task monitor's current line.
     *
     * It coalesces, on top of the engine's own throttle. Two things can still pile up: a
     * batch that copies several files at once, and a publish slower than the two-second
     * floor. Keeping only the newest reading per file is safe because a percentage is a
     * snapshot rather than an event, so a 41 percent that a 43 percent has already
     * superseded is worth nothing, and it is what stops a slow hub from turning into a
     * backlog the worker has to drain.
     *
     * The percent is capped below 100. This line is replaced by the file's terminal status,
     * and a copy that says 100 percent before the install has happened reads as finished
     * when it is not.
     */
    public function onFileTransferProgress(string $filePath, int $bytesDone, int $bytesTotal, string $label): void
    {
        if ($this->jobId < 1 || $bytesTotal < 1) {
            return;
        }

        $percent = min(99, max(1, (int) round(($bytesDone / $bytesTotal) * 100)));
        if (($this->lastTransferPercent[$filePath] ?? -1) === $percent) {
            return;
        }
        $this->lastTransferPercent[$filePath] = $percent;

        // The job's own percent is left where onFileProgress() put it. This line
        // narrates one file, and letting a byte percentage drive the run bar would make it
        // jump backwards on every new file.
        $this->reporter->emit('running', $this->lastJobPercent, sprintf(
            '%s %s… %d%%',
            self::TRANSFER_VERBS[$label] ?? 'Copying',
            LogText::name(basename($filePath)),
            $percent,
        ));
    }

    /**
     * An arriving file on the current line, with the run's bar at the run's share of bytes.
     *
     * The bar stays inside the 5 to 90 band onFileProgress() uses, so the processing that
     * follows the upload does not move it backwards past where it started.
     */
    public function onBytesReceived(string $filePath, int $fileBytes, int $fileSize, int $runBytes, int $runSize): void
    {
        if ($runSize > 0) {
            $this->lastJobPercent = min(90, max(5, (int) round(5 + ($runBytes / $runSize) * 85)));
        }
        $this->onFileTransferProgress($filePath, $fileBytes, max(1, $fileSize), 'upload');
    }

    public function onFileStatusChanged(string $status, int $mediaFileId, string $lane = 'unchanged', string $reason = ''): void
    {
        if ($this->jobId < 1) {
            return;
        }

        $this->mercurePublisher->publishFileUpdated($this->jobId, $status, $mediaFileId, $lane, $reason)
            ->log($this->resultHandler, __METHOD__);
    }

    public function onFileStatusBatch(string $status, array $mediaFileIds, string $lane = 'unchanged', array $reasons = []): void
    {
        if ($this->jobId < 1) {
            return;
        }

        $this->mercurePublisher->publishFileStatusBatch($this->jobId, $status, $mediaFileIds, $lane, $reasons)
            ->log($this->resultHandler, __METHOD__);
    }
}
