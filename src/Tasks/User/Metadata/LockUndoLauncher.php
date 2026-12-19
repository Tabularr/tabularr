<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/** Launches the undo of a finished lock run as an Unlock run over its series and movies and its locks alone. */
readonly class LockUndoLauncher
{
    public function __construct(
        private TaskJobRepository $jobs,
        private FieldLockRepository $records,
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Returns the launch payload with `undone_series`.
     *
     * @return Result<array<mixed>>
     */
    public function launch(int $jobId): Result
    {
        $job = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return Result::fileNotFoundFailure('Task not found: #' . $jobId, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->taskRegistry->get($job->getValue()->taskKey)?->getClassName() !== LockMetadataInPlex::class) {
            return self::refused('Task #' . $jobId . ' locked nothing.');
        }
        if (JobLifecycle::isUnfinishedStatus($job->getValue()->status)) {
            return self::refused('Task #' . $jobId . ' is still running.');
        }
        $counts = $this->records->countsOfRuns([$jobId])->log($this->resultHandler, __METHOD__);
        $folders = $counts->isFailure() ? $counts : $this->records->titlePathsOfRun($jobId)->log($this->resultHandler, __METHOD__);
        if ($folders->isFailure()) {
            return $folders;
        }
        if (!($counts->getValue()[$jobId] ?? null) instanceof LockedCounts) {
            return self::refused('Task #' . $jobId . NameMark::fromStars(' has no locks to undo. *Unlock Titles and Summaries in Media Servers* takes away any it left.'));
        }
        if ($folders->getValue() === []) {
            return self::refused('No series or movie task #' . $jobId . ' locked is in the library.');
        }
        $launch = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(UnlockMetadataInPlex::class),
            'target_paths'   => $folders->getValue(),
            'options'        => [UnlockMetadataInPlex::OPTION_UNDO_OF => $jobId, UnlockMetadataInPlex::OPTION_TITLES => true, UnlockMetadataInPlex::OPTION_SUMMARIES => true, 'dry_run' => false],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            return $launch;
        }
        $payload = $launch->getValue();
        $payload = is_array($payload) ? $payload : [];
        $payload['undone_series'] = count($folders->getValue());

        return Result::successWithArray($payload, 'Undoing the locks of ' . CountFormatter::withNoun($payload['undone_series'], 'series or movie', 'series and movies') . '.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function refused(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
