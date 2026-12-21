<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Library\Rename\StoppedRename;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Processors\StoppedFileRecord;
use App\Tasks\Batch\Processors\StoppedFileRecords;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Finish Stopped Renames: gives each file that a run left in the middle of a rename, when it was
 * stopped, the file name it is owed. That is a video in the hidden folder of a trade of names, and the
 * subtitles and other files that did not follow their video. It also gives renamed files their details at
 * Sonarr, Radarr, or Lidarr again where a run could not, see {@see StoppedFileRecords}.
 *
 * {@see StoppedRenamesDuty} queues it, and {@see StoppedSidecarMoves} does the work. Each Sonarr, Radarr,
 * and media server hears of the changes once, as after a finished rename, with a library scan of the
 * title's folder. A row that cannot be finished yet is tried again later, and a person is told once why.
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
final class FinishStoppedRenamesSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly StoppedSidecarMoves      $stoppedMoves,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly TaskJobRepository        $jobs,
        private readonly TaskRegistry             $taskRegistry,
        private readonly StoppedFileRecords       $fileRecords,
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
        $this->broadcaster->beginRun();
        try {
            $renames = $this->stoppedMoves->finish($context->getJobId(), dueOnly: true);
            // Once every file has its name, because a media manager's record names the path.
            $records = $this->fileRecords->finish(time());
            $notTold = $this->broadcaster->connectionsNotTold();
            $onlyOutages = $this->broadcaster->onlyOutages();
        } finally {
            $this->broadcaster->endRun();
        }
        /** @var array<int, list<StoppedRename>> $runs */
        $runs = [];
        foreach ($renames as $rename) {
            if ($rename->isNews) {
                $runs[$rename->jobId][] = $rename;
            }
        }
        $sentences = [];
        foreach ($runs as $jobId => $left) {
            array_push($sentences, ...StoppedRenameSentences::of($this->nameOf($jobId), $left));
        }
        array_push($sentences, ...StoppedRenameSentences::ofRecords(array_values(array_filter($records, static fn(StoppedFileRecord $record): bool => $record->isNews))));
        $waits = array_any($renames, static fn(StoppedRename $rename): bool => $rename->why !== null && !$rename->isLibraryOnly);
        $listWaits = array_any($renames, static fn(StoppedRename $rename): bool => $rename->why !== null && $rename->isLibraryOnly);
        $recordsWait = array_any($records, static fn(StoppedFileRecord $record): bool => $record->why !== null);
        $isNewWait = array_any([...$renames, ...$records], static fn(StoppedRename|StoppedFileRecord $left): bool => $left->why !== null && $left->isNews);
        $message = trim($notTold . ' ' . match (true) {
            $sentences !== [] => implode(' ', $sentences),
            $waits            => NameMark::fromStars('The files of a stopped run still wait for their file names, for the reason the *Status* page shows.'),
            $listWaits        => NameMark::fromStars('The library still lists the files of a stopped run by their old file names, for the reason the *Status* page shows.'),
            $recordsWait      => NameMark::fromStars('The details of renamed files still wait for their media manager, for the reason the *Status* page shows.'),
            default           => 'No stopped run left a file without its file name.',
        });

        return Result::successWithObject(
            new SystemTaskOutcome($message, $sentences !== [], $isNewWait || $notTold !== '', onlyOutages: $isNewWait ? null : $onlyOutages),
            $message,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** The run as a person reads it, such as "Rename Files #12", or "A task" for one that is not in the history any more. */
    private function nameOf(int $jobId): string
    {
        $job = $jobId < 1 ? null : $this->jobs->getById($jobId);

        return $job === null || $job->isFailure() ? 'A task' : $this->taskRegistry->labelFor($job->getValue()->taskKey) . ' #' . $jobId;
    }
}
