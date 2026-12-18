<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Progress\StageState;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;

/**
 * Finds which queued scans a running library scan takes in, from the active runs.
 *
 * A running scan takes in the queue when it does what a plain scan does and has not ended its
 * media info pass, which is where `ScanChangeAbsorber` reads the folders waiting scans owe. It
 * takes in a waiting scan {@see ScanFoldersOwedRepository::isTakenInByARunningScan()} accepts
 * whose every folder lies inside its own scope. A forced refresh, a scan past its media info
 * pass, and a waiting scan with a folder outside the scope are left as they are, because that
 * scan runs after the running one. Once the running scan has read the folders, a waiting scan
 * with a folder written after the read is left as well, because the take keeps that folder for
 * the waiting scan.
 */
final readonly class RunningScanIntakeReader
{
    public function __construct(
        private TaskRegistry        $taskRegistry,
        private TaskJobRepository   $taskJobRepository,
        private LibraryRepository   $libraryRepository,
        private ResultHandler       $resultHandler,
        private ScanFoldersOwedRepository $owedFolders,
    ) {}

    /** @param list<TaskJob> $activeJobs Every unfinished run, as the active list reads them. */
    public function read(array $activeJobs): RunningScanIntake
    {
        $scanKey = $this->taskRegistry->scanKeyFor('scan');
        $queued = array_values(array_filter(
            $activeJobs,
            static fn(TaskJob $job): bool => ScanFoldersOwedRepository::isTakenInByARunningScan($job, $scanKey),
        ));
        if ($queued === [] || $scanKey === '') {
            return new RunningScanIntake();
        }

        foreach ($activeJobs as $running) {
            $roots = $this->rootsTakingInTheQueue($running);
            if ($roots === null) {
                continue;
            }
            $readSeq = $running->owedReadSeq();
            $lastWrites = $readSeq === null ? null : $this->owedFolders->lastWritesOf(array_map(static fn(TaskJob $job): int => $job->id, $queued))->log($this->resultHandler, __METHOD__);
            $takenIn = [];
            foreach ($queued as $job) {
                $writtenSinceRead = $readSeq !== null && $lastWrites !== null
                    && ($lastWrites->isFailure() || ($lastWrites->getValue()[$job->id] ?? 0) > $readSeq);
                if (!$writtenSinceRead && self::allInside($job->targetPaths, $roots)) {
                    $takenIn[$job->id] = [$running->id, count($job->targetPaths)];
                }
            }

            return new RunningScanIntake($takenIn);
        }

        return new RunningScanIntake();
    }

    /**
     * The folders a running scan walks, [] for every library, or null when it takes in no
     * queued watch scan.
     *
     * @return list<string>|null
     */
    private function rootsTakingInTheQueue(TaskJob $job): ?array
    {
        if ($job->status !== 'running' || $job->cancelRequestedAt !== null || !$this->taskRegistry->isScanFamily($job->taskKey)) {
            return null;
        }
        $gates = Cast::toString($job->options['scan_gates'] ?? '');
        if (trim($gates) === '') {
            $gates = $this->taskRegistry->get($job->taskKey)?->getScanPreset() ?? 'scan';
        }
        if (!ScanGates::fromString(trim($gates))->covers(ScanGates::scan())) {
            return null;
        }

        $stages = $this->taskJobRepository->progressStages($job->id)->log($this->resultHandler, __METHOD__);
        if ($stages->isFailure()) {
            return null;
        }
        foreach ($stages->getValue()->stages as $stage) {
            if ($stage->key === ScanPhase::mediaInfo()->value && in_array($stage->state, [StageState::Done, StageState::Skipped], true)) {
                return null;
            }
        }

        if ($job->targetPaths !== []) {
            return $job->targetPaths;
        }
        $libraryIds = TaskDefinition::libraryIds($job->options['library_ids'] ?? null);
        if ($libraryIds === []) {
            return [];
        }
        $paths = $this->libraryRepository->listActivePaths($libraryIds)->log($this->resultHandler, __METHOD__);

        return $paths->isSuccess() && $paths->getValue() !== [] ? array_values(array_map(Cast::toString(...), $paths->getValue())) : null;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $roots [] for every library.
     */
    private static function allInside(array $paths, array $roots): bool
    {
        if ($roots === []) {
            return true;
        }
        foreach ($paths as $path) {
            $inside = false;
            foreach ($roots as $root) {
                if (PathNormalizer::isAncestorOrEqualOnDisk($root, $path)) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                return false;
            }
        }

        return true;
    }
}
