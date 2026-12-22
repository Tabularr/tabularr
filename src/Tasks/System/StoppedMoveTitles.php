<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\MediaManagerChangeSink;
use App\Tasks\Jobs\PlanEntriesInRows;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\FileOpEntry;
use App\Tasks\Plans\MovedWholeFolders;
use App\Tasks\Plans\MovePlan;
use App\Tasks\Plans\PlanEntriesInMemory;
use App\Tasks\Plans\PlanEntryIndex;

/**
 * Tells Sonarr and Radarr the new folder of each title that a run of Move Files moved whole before it
 * was stopped, because such a run never reaches the end where it tells them.
 *
 * A run writes a row of the reason {@see OwedWorkLedger::STOPPED_MOVE} before its first file moves,
 * and takes it away at its end, once it told Sonarr and Radarr. A row that outlives its run names a
 * run that was canceled, or whose worker or Tabularr was killed, or that ended with the computer.
 * {@see HeldFolderScans} asks this when such a run is over, before a library scan reads the folders the
 * run held, so the title has its new folder before the scan looks at it. A title moved in part is not
 * told, and Sonarr and Radarr each get one request for each title, which is a change of the title's
 * folder and never a refresh of the series or the movie. The title in Tabularr gets its new folder
 * as at the end of a finished run, and so does a title of a run that asked no connection. A run whose
 * folders are on a share that gives no answer keeps its row until the share answers.
 */
class StoppedMoveTitles
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
        private readonly TaskJobRepository $jobs,
        private readonly MediaManagerChangeSink $mediaManagers,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly UnreachableRootGuard $guard,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * Writes that run `$jobId` may move titles whole from here on.
     *
     * @return Result<int>
     */
    public function open(int $jobId): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :job, '', NULL, :now, :seq) ON CONFLICT (reason, source, subject_id, subject_path) DO NOTHING",
            [':reason' => [OwedWorkLedger::STOPPED_MOVE, SQLITE3_TEXT], ':job' => [$jobId, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT], ':seq' => [$seq, SQLITE3_INTEGER]],
            'open stopped move',
            LogCategory::forClass(self::class),
        ), 'note a run that moves titles');
    }

    /**
     * Takes the row of run `$jobId` away, once the run itself told Sonarr and Radarr.
     *
     * @return Result<int>
     */
    public function close(int $jobId): Result
    {
        return $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :job',
            [':reason' => [OwedWorkLedger::STOPPED_MOVE, SQLITE3_TEXT], ':job' => [$jobId, SQLITE3_INTEGER]],
            'close stopped move',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Tells Sonarr and Radarr of the titles run `$jobId` moved whole, when the run is over and did not
     * tell them itself, and takes its row away. A run whose plan cannot be read keeps its row, so the
     * next pass asks again.
     */
    public function tellOf(int $jobId): void
    {
        $owed = $this->runner->fetchColumnList(
            'SELECT subject_id FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :job',
            [':reason' => [OwedWorkLedger::STOPPED_MOVE, SQLITE3_TEXT], ':job' => [$jobId, SQLITE3_INTEGER]],
            'stopped move owed',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure() || $owed->getValue() === []) {
            return;
        }
        $job = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return;
        }
        // The plan's entries are read a page at a time, because this runs in the background runner,
        // whose memory is far less than the plan of a move of 200,000 files.
        $rows = $this->jobs->planEntries()->count($jobId)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return;
        }
        $inPages = $rows->getValue() > 0;
        $read = ($inPages ? MovePlan::withoutEntriesFromArray($job->getValue()->planChoices()) : MovePlan::fromArray($job->getValue()->plan()))
            ->log($this->resultHandler, __METHOD__);
        $plan = $read->isSuccess() ? $read->getValue() : null;
        $entries = !$plan instanceof MovePlan ? null
            : ($inPages ? PlanEntriesInRows::of($this->jobs->planEntries(), $jobId, MovePlan::class, $this->resultHandler) : new PlanEntriesInMemory($plan->entries(), $plan->folderOf(...)));
        // The folders the run moved files out of and into are asked through the guard first, as a request
        // asks a share, because a move into a share that stopped answering is the kind a person stops,
        // and a read of a hard NFS mount would hold the background runner until the share answers.
        if ($plan instanceof MovePlan && !$this->answers([...$plan->pruneRoots, $plan->destinationDir])) {
            $this->logger->notice('Run #' . $jobId . ' was stopped while it moved files on a share that does not answer, so Sonarr and Radarr hear of its titles once the share answers.', LogCategory::forClass(self::class));

            return;
        }
        $folders = $plan instanceof MovePlan && $entries !== null ? $this->movedWhole($plan, $entries) : [];
        if ($entries?->failed() === true) {
            return;
        }
        if ($plan instanceof MovePlan && $folders !== []) {
            $this->mediaManagers->beginRun();
            try {
                $this->mediaManagers->afterMoveOrRename($folders, $plan->askConnections);
            } finally {
                $this->mediaManagers->endRun();
            }
            $this->logger->info(sprintf(
                'Run #%d was stopped after it moved %s whole, so Tabularr gave %s the new folder%s.',
                $jobId,
                CountFormatter::withNoun(count($folders), 'title', 'titles'),
                count($folders) === 1 ? 'it' : 'them',
                $plan->askConnections ? ' and told Sonarr and Radarr' : '',
            ), LogCategory::forClass(self::class));
        }
        $this->close($jobId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Whether every one of `$folders` answered the guard, which a folder on a share that is silent does not.
     *
     * @param list<string> $folders
     */
    private function answers(array $folders): bool
    {
        $questions = [];
        foreach (array_unique(array_filter($folders, static fn(string $folder): bool => $folder !== '')) as $folder) {
            $questions[] = [DiskOps::IS_DIR, $folder];
        }

        return $questions === [] || count($this->guard->ask($questions)) === count($questions);
    }

    /**
     * The folders of the plan whose every file is at its new path and no longer at its old one.
     *
     * @return list<array{kind: string, oldPath: string, newPath: string}>
     */
    private function movedWhole(MovePlan $plan, PlanEntryIndex $entries): array
    {
        $completed = static function (FileOpEntry $entry) use ($plan): ?array {
            $oldPath = PathNormalizer::normalize($entry->path);
            $newPath = PathNormalizer::normalize($plan->newPathOf($entry));

            return !file_exists(WindowsLongPath::forPhp($oldPath)) && is_file(WindowsLongPath::forPhp($newPath)) ? ['oldPath' => $oldPath, 'newPath' => $newPath] : null;
        };

        return array_column(MovedWholeFolders::of($plan, $entries, $completed), 'change');
    }
}
