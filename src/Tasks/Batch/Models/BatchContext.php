<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Core\Files\WritePolicy;
use App\Core\Logging\TaskLogCapture;
use App\Core\ScriptTaskApi;
use App\Library\FileUse\FileUseInspector;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Processors\ReportUnitTracker;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Results\TaskResultRecorder;

#[ScriptTaskApi('The type of the base class\'s batch hooks.')]
class BatchContext
{
    /** @var TaskRunFile[] */
    private array $taskRunFiles;

    /** @var array<string, mixed> */
    private array $batchData;

    /** @var array<string, string> Why the run leaves out a file that would be in this batch, by path. */
    private array $leftOut = [];

    private bool $continueBatch = true;
    private ?\App\Tasks\Execution\TaskDeadline $deadline = null;
    private ?\App\Tasks\Execution\TaskPacing $pacing = null;

    /** @var (\Closure(non-empty-list<TaskRunFile>): void)|null Writes the outputs of items to the library, null outside a run. */
    private ?\Closure $itemReconciler = null;

    /** @var (\Closure(TaskRunFile): bool)|null Takes an item whose file moved out of the batch, null outside a run. */
    private ?\Closure $movedItemTaker = null;

    /**
     * Live-update sink for the current run. Defaults to a no-op, so a context created
     * outside a task run is inert.
     */
    private BatchProgressListener $progressListener;

    /**
     * Per-file exclusivity claim for file-mutating tasks. Set by BatchItemProcessor before
     * processBatch() when the run has a job id, null otherwise.
     */
    private ?FileMutationClaim $fileMutationClaim = null;

    /**
     * The run's writer-detection inspector, used by
     * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor::claimFileForMutation()} to
     * re-ask whether something else is writing the file at the moment of mutation. The
     * answer from batch admission can be minutes stale in a multi-file batch mode.
     *
     * It is carried on the context rather than injected into AbstractBatchProcessor, whose
     * three-argument constructor every concrete task calls by hand. Null when the run has
     * no inspector wired, and the recheck is then skipped.
     */
    private ?FileUseInspector $fileUseInspector = null;

    /**
     * The run's write policy, asked per item by
     * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor::processBatch()} before a
     * writing task touches a file. It is what catches the run that reached the loop through
     * a door with no launch check, such as `bin/run.php --run`.
     *
     * It is carried on the context for the same reason {@see $fileUseInspector} is: every
     * concrete task calls AbstractBatchProcessor's three-argument constructor by hand. Null
     * when the run has no policy wired, which is a context built outside a task run, and
     * the per-item check is then skipped. The launch refusal and FileTransfer are the
     * layers that still apply there.
     */
    private ?WritePolicy $writePolicy = null;

    /**
     * The title tag safety policies, asked by
     * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor::claimFileForMutation()} at the
     * moment of a change, because a policy may have been added since the run started. Carried
     * on the context for the same reason {@see $fileUseInspector} is, and null outside a run.
     */
    private ?TitleTagPolicyService $titleTagPolicies = null;

    /**
     * Per-run sink for calculated task results, both group aggregates and per-file
     * synthetic values. Set by BatchItemProcessor before processBatch() when the run has a
     * job id, null otherwise, and recording is then a no-op.
     */
    private ?TaskResultRecorder $resultRecorder = null;

    /** The seasons or titles of a run that reports by one, or null outside a run. */
    private ?ReportUnitTracker $unitTracker = null;

    /**
     * The batch task-log presenter for this run, owning the title and season headers and
     * the per-file banner. Set by BatchItemProcessor before processBatch(), null for a
     * context created outside a task run, and the per-item banner is then not emitted.
     */
    private ?BatchLogPresenter $presenter = null;

    /**
     * The shared task-log capture for this run, owning the per-file scope tokens and the
     * job buffer. Set by BatchItemProcessor before processBatch() with the injected
     * TaskLogCapture singleton, null for a context created outside a task run, and
     * per-file capture is then not opened.
     */
    private ?TaskLogCapture $taskLogCapture = null;

    /**
     * Per-item outcome map keyed by spl_object_id($taskRunFile). Written by
     * AbstractBatchProcessor and read by BatchProcessor during the post-batch sync.
     *
     * @var array<int, ProcessOutcome>
     */
    private array $outcomes = [];

    /** @var (\Closure(list<TaskRunFile>): void)|null Writes what a file the batch finished came to, or null for a batch that keeps its files to its end. */
    private ?\Closure $handOff = null;

    /** @var array<int, true> The items the run was stopped before it reached, by object ID. */
    private array $notReached = [];

    /**
     * @param TaskRunFile[] $taskRunFiles
     * @param array<string, mixed> $batchData
     */
    public function __construct(array $taskRunFiles, array $batchData = [])
    {
        $this->taskRunFiles = $taskRunFiles;
        $this->batchData = $batchData;
        $this->progressListener = new NullBatchProgressListener();
    }

    /**
     * Keeps why the run leaves out files that would be in this batch, such as one a filter skips, for a
     * task whose files need each other.
     *
     * @param array<string, string> $leftOut
     */
    public function setLeftOut(array $leftOut): void
    {
        $this->leftOut = $leftOut;
    }

    /** Why the run leaves the file at `$path` out, in words a person reads, or null when it does not say. */
    public function whyLeftOut(string $path): ?string
    {
        return $this->leftOut[$path] ?? null;
    }

    /**
     * The live-update sink for this run. Set by BatchProcessor before processBatch(), a
     * no-op listener otherwise.
     */
    public function getProgressListener(): BatchProgressListener
    {
        return $this->progressListener;
    }

    public function setProgressListener(BatchProgressListener $progressListener): void
    {
        $this->progressListener = $progressListener;
    }

    /**
     * The write policy for this run, or null when the context was built outside one.
     */
    public function getWritePolicy(): ?WritePolicy
    {
        return $this->writePolicy;
    }

    public function setWritePolicy(?WritePolicy $writePolicy): void
    {
        $this->writePolicy = $writePolicy;
    }

    /** The title tag safety policies for this run, or null when the context was built outside one. */
    public function getTitleTagPolicies(): ?TitleTagPolicyService
    {
        return $this->titleTagPolicies;
    }

    public function setTitleTagPolicies(TitleTagPolicyService $titleTagPolicies): void
    {
        $this->titleTagPolicies = $titleTagPolicies;
    }

    /**
     * The per-file mutation claim for this run, or null when no exclusivity guard applies.
     */
    public function getFileMutationClaim(): ?FileMutationClaim
    {
        return $this->fileMutationClaim;
    }

    public function setFileMutationClaim(?FileMutationClaim $fileMutationClaim): void
    {
        $this->fileMutationClaim = $fileMutationClaim;
    }

    /**
     * The writer-detection inspector for this run, or null when none is wired. The
     * write-time in-use recheck is then skipped.
     */
    public function getFileUseInspector(): ?FileUseInspector
    {
        return $this->fileUseInspector;
    }

    public function setFileUseInspector(?FileUseInspector $fileUseInspector): void
    {
        $this->fileUseInspector = $fileUseInspector;
    }

    /**
     * The result recorder for this run, or null when there is no job context to record
     * against. Result recording is then a no-op.
     */
    public function getResultRecorder(): ?TaskResultRecorder
    {
        return $this->resultRecorder;
    }

    public function setResultRecorder(?TaskResultRecorder $resultRecorder): void
    {
        $this->resultRecorder = $resultRecorder;
    }

    /** The run's seasons or titles, which a task gives its report and values for one through. */
    public function getUnitTracker(): ReportUnitTracker
    {
        return $this->unitTracker ?? ReportUnitTracker::none();
    }

    public function setUnitTracker(ReportUnitTracker $unitTracker): void
    {
        $this->unitTracker = $unitTracker;
    }

    /** The batch task-log presenter for this run, or null outside a task run. */
    public function getPresenter(): ?BatchLogPresenter
    {
        return $this->presenter;
    }

    public function setPresenter(?BatchLogPresenter $presenter): void
    {
        $this->presenter = $presenter;
    }

    /** The shared task-log capture for this run, or null outside a task run. */
    public function getTaskLogCapture(): ?TaskLogCapture
    {
        return $this->taskLogCapture;
    }

    public function setTaskLogCapture(?TaskLogCapture $taskLogCapture): void
    {
        $this->taskLogCapture = $taskLogCapture;
    }

    /** @param \Closure(non-empty-list<TaskRunFile>): void $itemReconciler */
    public function setItemReconciler(\Closure $itemReconciler): void
    {
        $this->itemReconciler = $itemReconciler;
    }

    /**
     * Writes one item's declared outputs to the library now, rather than with the batch's. A task
     * whose batch may be ended with its process calls it once an item's outcome is set.
     */
    public function reconcileItem(TaskRunFile $taskRunFile): void
    {
        $this->reconcileItems([$taskRunFile]);
    }

    /**
     * Writes the declared outputs of these items to the library now, as one, so files that traded
     * names are each read at the name they had before one of them takes another's.
     *
     * @param list<TaskRunFile> $taskRunFiles
     */
    public function reconcileItems(array $taskRunFiles): void
    {
        if ($this->itemReconciler !== null && $taskRunFiles !== []) {
            ($this->itemReconciler)($taskRunFiles);
        }
    }

    /**
     * Has the batch hand each file it finished to the run at once, through $handOff, which writes
     * what the file came to, so a run that is stopped keeps the result of every file it finished.
     * The batch then forgets that file's outcome.
     *
     * @param \Closure(list<TaskRunFile>): void $handOff
     */
    public function setHandOff(\Closure $handOff): void
    {
        $this->handOff = $handOff;
    }

    /**
     * Notes that the batch is done with an item. A batch that hands its files off hands this one
     * to the run at once, so its result is written before the next file starts, and the batch's
     * end settles the last one.
     */
    public function itemFinished(TaskRunFile $taskRunFile): void
    {
        if ($this->handOff === null) {
            return;
        }
        ($this->handOff)([$taskRunFile]);
        unset($this->outcomes[spl_object_id($taskRunFile)]);
    }

    /** @param \Closure(TaskRunFile): bool $movedItemTaker */
    public function setMovedItemTaker(\Closure $movedItemTaker): void
    {
        $this->movedItemTaker = $movedItemTaker;
    }

    /**
     * Whether the item's file moved since the batch was made, so that the batch is done with the
     * item. The run works on the file at its new place in a batch of its own after this one, or the
     * item has an outcome that says why it does not. A file that is at its path, or that the
     * library does not know the new place of, stays in this batch.
     */
    public function takesMovedItem(TaskRunFile $taskRunFile): bool
    {
        return $this->movedItemTaker !== null && ($this->movedItemTaker)($taskRunFile);
    }

    public function setDeadline(\App\Tasks\Execution\TaskDeadline $deadline): void
    {
        $this->deadline = $deadline;
    }

    public function getDeadline(): ?\App\Tasks\Execution\TaskDeadline
    {
        return $this->deadline;
    }

    public function setPacing(\App\Tasks\Execution\TaskPacing $pacing): void
    {
        $this->pacing = $pacing;
    }

    public function getPacing(): ?\App\Tasks\Execution\TaskPacing
    {
        return $this->pacing;
    }

    /**
     * @return TaskRunFile[]
     */
    public function getTaskRunFiles(): array
    {
        return $this->taskRunFiles;
    }

    /**
     * @param array<TaskRunFile> $taskRunFiles
     * @return void
     */
    public function setTaskRunFiles(array $taskRunFiles): void
    {
        $this->taskRunFiles = $taskRunFiles;
    }

    /**
     * @return array<string, mixed>
     */
    public function getBatchData(): array
    {
        return $this->batchData;
    }

    /**
     * @param array<string, mixed> $batchData
     */
    public function setBatchData(array $batchData): void
    {
        $this->batchData = $batchData;
    }

    /**
     * @param array<string, mixed> $batchData
     */
    public function mergeBatchData(array $batchData): void
    {
        $this->batchData = array_merge($this->batchData, $batchData);
    }

    public function getBatchDataValue(string $key, mixed $default = null): mixed
    {
        return $this->batchData[$key] ?? $default;
    }

    public function setBatchDataValue(string $key, mixed $value): void
    {
        $this->batchData[$key] = $value;
    }

    public function shouldContinueBatch(): bool
    {
        return $this->continueBatch;
    }

    public function setContinueBatch(bool $continue): void
    {
        $this->continueBatch = $continue;
    }

    public function stopBatch(): void
    {
        $this->setContinueBatch(false);
    }

    /**
     * Store the processing outcome for a TaskRunFile.
     */
    public function setOutcome(TaskRunFile $taskRunFile, ProcessOutcome $outcome): void
    {
        $this->outcomes[spl_object_id($taskRunFile)] = $outcome;
    }

    /**
     * Retrieve the stored processing outcome for a TaskRunFile, or null when none is stored.
     */
    public function getOutcome(TaskRunFile $taskRunFile): ?ProcessOutcome
    {
        return $this->outcomes[spl_object_id($taskRunFile)] ?? null;
    }

    /**
     * Notes that the run was stopped before it reached an item, so the run writes no result for it
     * and the sweep at the run's end records it as not reached before the run was canceled. An
     * item that already has an outcome keeps it.
     */
    public function leaveNotReached(TaskRunFile $taskRunFile): void
    {
        if ($this->getOutcome($taskRunFile) === null) {
            $this->notReached[spl_object_id($taskRunFile)] = true;
        }
    }

    /** Whether the run was stopped before it reached the item, {@see leaveNotReached()}. */
    public function isNotReached(TaskRunFile $taskRunFile): bool
    {
        return isset($this->notReached[spl_object_id($taskRunFile)]) && $this->getOutcome($taskRunFile) === null;
    }
}
