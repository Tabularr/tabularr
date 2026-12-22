<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\OwedTrashRecord;
use App\Library\Files\OwedTrashRecords;
use App\Library\Files\OwedTrashRecordSettler;
use App\Library\Files\OwedTrashSettlement;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedOutputRepository;
use Override;

/**
 * Record Trash Moves: records each file a run left in the trash when it ended before it could,
 * so Settings, Trash lists it and Restore can put it back. A Delete Title run that ended before
 * it removed a title from its media manager gets that title's files put back, so the files, the
 * media manager, and the list exclusion agree that nothing of the title was deleted. A copy of a
 * subtitle track that a run kept before it changed the video is deleted when the change never came.
 *
 * The background runner queues it, and {@see OwedTrashRecordSettler} decides each file from the
 * disk. A record whose run is still going is left for a later run of this task.
 */
final class RecordTrashMovesSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly OwedTrashRecords $records,
        private readonly OwedTrashRecordOwners $owners,
        private readonly OwedTrashRecordSettler $settler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskDeadline $deadline,
        private readonly ResultHandler $resultHandler,
        private readonly StagedOutputRepository $stagedOutputs,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $owners = clone $this->owners;
        $this->settler->reset();
        $now = time();
        // A move a Staged Files row names is that row's to settle, through its Accept or Reject,
        // as docs/FILE_RESTORE.md "A join stopped while it installs" says.
        $held = $this->stagedOutputs->heldTrashPathKeys()->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $held;
        }
        /** @var array<int, array{task: string, counts: array<string, int>, titles: array<string, int>}> $runs */
        $runs = [];
        $problems = [];
        $after = 0;
        do {
            if ($reporter->isCancelRequested() || $this->deadline->runLimitFailure() !== null) {
                break;
            }
            $page = $this->records->after($after)->log($this->resultHandler, __METHOD__);
            if ($page->isFailure()) {
                return $page;
            }
            foreach ($page->getValue() as $record) {
                $after = $record->id;
                if (!$owners->isOver($record, $now) || isset($held->getValue()[PathNormalizer::onDiskKey($record->trashPath)])) {
                    continue;
                }
                $settled = $this->settler->settle($record, $record->runTaskKey, $record->videoBefore !== null && $this->stagedOutputs->mayWaitAt($record->anchorPath, $record->runTaskKey))->log($this->resultHandler, __METHOD__);
                if ($settled->isFailure()) {
                    $problems[] = ReaderMessage::of($settled);
                    continue;
                }
                $this->count($runs, $record, $settled->getValue());
            }
        } while (count($page->getValue()) === SettingsRegistry::OWED_TRASH_RECORD_PAGE);

        $sentences = [];
        foreach ($runs as $jobId => $run) {
            foreach ($this->sentences($jobId, $run) as $sentence) {
                $sentences[] = $sentence;
            }
        }
        $sentences = [...$sentences, ...array_values(array_unique($problems))];
        // The records it did not reach stay, so the next run goes on with them.
        $stopped = $this->deadline->runLimitStop('Record Trash Moves', '', implode(' ', $sentences));
        if ($stopped !== null) {
            return $stopped;
        }
        $message = $sentences === [] ? 'No file was left in the trash without a record.' : implode(' ', $sentences);
        $changed = array_any($runs, static fn(array $run): bool => array_sum(array_diff_key($run['counts'], [OwedTrashSettlement::Waiting->value => 0])) > 0);

        return Result::successWithObject(new SystemTaskOutcome($message, $changed, $problems !== []), $message)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int, array{task: string, counts: array<string, int>, titles: array<string, int>}> $runs
     */
    private function count(array &$runs, OwedTrashRecord $record, OwedTrashSettlement $settlement): void
    {
        $runs[$record->jobId] ??= ['task' => $record->runTaskKey !== '' ? $record->runTaskKey : $record->taskKey, 'counts' => [], 'titles' => []];
        $runs[$record->jobId]['counts'][$settlement->value] = ($runs[$record->jobId]['counts'][$settlement->value] ?? 0) + 1;
        if ($settlement === OwedTrashSettlement::PutBack && $record->heldTitlePath !== null) {
            $runs[$record->jobId]['titles'][$record->heldTitlePath] = ($runs[$record->jobId]['titles'][$record->heldTitlePath] ?? 0) + 1;
        }
    }

    /**
     * What one run left and what became of it, in a sentence or two each.
     *
     * @param array{task: string, counts: array<string, int>, titles: array<string, int>} $run
     * @return list<string>
     */
    private function sentences(int $jobId, array $run): array
    {
        $label = $run['task'] === '' ? 'A task' : $this->taskRegistry->labelFor($run['task']);
        $name = $jobId > 0 ? $label . ' #' . $jobId : $label;
        $recorded = ($run['counts'][OwedTrashSettlement::RecordedFile->value] ?? 0) + ($run['counts'][OwedTrashSettlement::RecordedCopy->value] ?? 0);
        $waiting = $run['counts'][OwedTrashSettlement::Waiting->value] ?? 0;
        $takenBack = $run['counts'][OwedTrashSettlement::TakenBack->value] ?? 0;
        $sentences = [];
        foreach ($run['titles'] as $title => $files) {
            $sentences[] = sprintf(
                '%s ended before it removed "%s" from its media manager, so the %s it had moved to the trash went back. Nothing of the title was deleted, and no list exclusion was added.',
                $name,
                basename($title),
                CountFormatter::withNoun($files, 'file', 'files'),
            );
        }
        if ($recorded > 0) {
            $sentences[] = sprintf(
                NameMark::fromStars('%s ended before it recorded %s it had moved to the trash. %s recorded now, so *Trash* lists %s and *Restore* can put %s back.'),
                $name,
                CountFormatter::withNoun($recorded, 'file', 'files'),
                $recorded === 1 ? 'It is' : 'They are',
                $recorded === 1 ? 'it' : 'them',
                $recorded === 1 ? 'it' : 'them',
            );
        }
        if ($takenBack > 0) {
            $sentences[] = sprintf(
                $takenBack === 1
                    ? '%s ended before it changed a video, so the copy of a subtitle track it had put in the trash was deleted.'
                    : '%s ended before it changed a video, so the %s copies of subtitle tracks it had put in the trash were deleted.',
                $name,
                CountFormatter::format($takenBack),
            );
        }
        if ($waiting > 0) {
            $sentences[] = sprintf(
                '%s of %s wait, because the trash or the library did not answer.',
                CountFormatter::withNoun($waiting, 'file', 'files'),
                $name,
            );
        }

        return $sentences;
    }
}
