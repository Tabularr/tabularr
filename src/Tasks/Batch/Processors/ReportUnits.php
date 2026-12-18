<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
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
     * The units of a page of whole titles, each under its own name, for a run that lists a page
     * of titles at a time and names the units that share a name with {@see nameShared()}.
     *
     * @param list<string> $files
     * @return list<ReportUnitGroup>
     */
    public function groupPage(array $files, ReportUnit $unit): array
    {
        return $this->grouper->group($files, $unit, false);
    }

    /**
     * Writes a queued row for each unit of a page, numbered from `$firstSeq`, without stamping
     * the run, which {@see nameShared()} does once the run wrote its last unit.
     *
     * @param list<ReportUnitGroup> $groups
     * @return Result<array<string, int>> Each unit's row id by its key.
     */
    public function seedPage(int $jobId, ReportUnit $unit, array $groups, int $firstSeq): Result
    {
        if ($jobId < 1 || $groups === []) {
            return Result::successWithArray([], 'No units to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->repository->seedUnits($jobId, $unit, $groups, $firstSeq, false)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Names again the units that share a name with another unit of the run, as a run that groups
     * all its files at once names them, and stamps the run with its unit and its count of units.
     *
     * @param array<int, array{string, string, ?string}> $shared each unit that shares its name, as
     *        its name, the folder or file it names, and its season, by its row id
     * @return array<int, string> Each of those units' new name by its row id.
     */
    public function nameShared(int $jobId, ReportUnit $unit, int $count, array $shared): array
    {
        $labels = $this->nameApart($jobId, $count, $shared);
        if ($jobId > 0 && $count > 0) {
            $this->stamp($jobId, $unit, $count);
        }

        return $labels;
    }

    /**
     * Names again the units of `$shared`, which hold every unit of each name they hold, as
     * {@see nameShared()} does, for a run that reads the units that share a name a page of names
     * at a time and stamps the run with {@see stamp()} once it named the last page.
     *
     * @param array<int, array{string, string, ?string}> $shared each unit that shares its name, as
     *        its name, the folder or file it names, and its season, by its row id
     * @return array<int, string> Each of those units' new name by its row id.
     */
    public function nameApart(int $jobId, int $count, array $shared): array
    {
        $labels = [];
        if ($shared !== []) {
            $byKey = [];
            foreach ($shared as $unitId => $place) {
                $byKey['u' . $unitId] = $place;
            }
            foreach ($this->grouper->distinctLabels($byKey) as $key => $label) {
                $labels[(int) substr($key, 1)] = $label;
            }
        }
        if ($jobId > 0 && $count > 0 && $labels !== []) {
            $this->repository->relabelUnits($jobId, $labels)->log($this->resultHandler, __METHOD__);
        }

        return $labels;
    }

    /** Stamps the run with its unit and its count of units, once it wrote and named its last unit. */
    public function stamp(int $jobId, ReportUnit $unit, int $count): void
    {
        $this->repository->stampUnits($jobId, $unit, $count)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Moves units of a run to the places of their first files in the run's order.
     *
     * @param array<int, int> $places Each unit's place by its row id.
     */
    public function place(int $jobId, array $places): void
    {
        if ($jobId > 0 && $places !== []) {
            $this->repository->placeUnits($jobId, $places)->log($this->resultHandler, __METHOD__);
        }
    }

    /** Removes the units a run wrote, for a run that goes on without them. */
    public function drop(int $jobId): void
    {
        if ($jobId > 0) {
            $this->repository->dropUnits($jobId)->log($this->resultHandler, __METHOD__);
        }
    }

    /** A tracker for a run of `$unitCount` units that hands it a page of whole titles at a time. */
    public function trackerForPages(int $jobId, int $unitCount): ReportUnitTracker
    {
        if ($jobId < 1 || $unitCount < 1) {
            return ReportUnitTracker::none();
        }

        return ReportUnitTracker::forPages($jobId, $unitCount, $this->repository, $this->publisher, $this->resultHandler);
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
