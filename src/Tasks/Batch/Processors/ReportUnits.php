<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Models\ReportUnitGroup;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\History\JobReportUnitRepository;

/**
 * The task runner's side of report units: which unit a processor's task reports by, its run's
 * files grouped by that unit, the unit rows written for a job, and the tracker that keeps them
 * current while the run goes. {@see BatchProcessor} asks it, so no task groups its own rows.
 */
class ReportUnits
{
    public function __construct(
        private readonly ReportUnitGrouper       $grouper,
        private readonly JobReportUnitRepository $repository,
        private readonly MercurePublisher        $publisher,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface         $logger,
    ) {}

    /** The unit the processor's task declares, File for a processor with no `#[Task]`. */
    public static function of(object $processor): ReportUnit
    {
        $attributes = (new \ReflectionClass($processor))->getAttributes(Task::class);

        return $attributes === [] ? ReportUnit::File : $attributes[0]->newInstance()->reportUnit;
    }

    /**
     * @param list<string> $files
     * @return list<ReportUnitGroup>
     */
    public function group(array $files, ReportUnit $unit): array
    {
        return $this->grouper->group($files, $unit);
    }

    /**
     * Stamps the job with its unit and writes a queued row for each unit, before the run lists
     * its files. A job-less run writes nothing.
     *
     * @param list<ReportUnitGroup> $groups
     * @return array<string, int> Each unit's row id by its key.
     */
    public function seed(int $jobId, ReportUnit $unit, array $groups): array
    {
        if ($jobId < 1 || $groups === []) {
            return [];
        }
        $seeded = $this->repository->seedUnits($jobId, $unit, $groups)->log($this->resultHandler, __METHOD__);
        if ($seeded->isFailure()) {
            $this->logger->warning('The run lists its files without their ' . $unit->nouns() . ', because the rows could not be written.', LogCategory::forClass(self::class));

            return [];
        }

        return $seeded->getValue();
    }

    /**
     * Names the unit of each file the run listed, and builds the tracker that keeps the unit rows
     * current. A run whose units were not written gets a tracker that does nothing.
     *
     * @param list<ReportUnitGroup> $groups
     * @param array<string, int> $ids from {@see seed()}
     */
    public function track(int $jobId, array $groups, array $ids): ReportUnitTracker
    {
        if ($jobId < 1 || $ids === []) {
            return ReportUnitTracker::none();
        }
        $unitOf = [];
        $keyOf = [];
        foreach ($groups as $group) {
            $unitId = $ids[$group->key] ?? 0;
            if ($unitId < 1) {
                continue;
            }
            $keyOf[$unitId] = $group->key;
            foreach ($group->paths as $path) {
                $unitOf[$path] = $unitId;
            }
        }
        $this->repository->assignFiles($jobId, $unitOf)->log($this->resultHandler, __METHOD__);

        return new ReportUnitTracker($unitOf, $keyOf, $jobId, $this->repository, $this->publisher, $this->resultHandler);
    }
}
