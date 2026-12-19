<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileUseCheckReport;
use App\Tasks\Execution\History\JobReportUnitRepository;
use App\Tasks\Execution\History\OutcomeTally;
use App\Tasks\Execution\History\ReportUnitState;
use App\Tasks\Execution\History\TaskMonitorTab;

/**
 * Follows the seasons or titles of one run that reports by one, and writes and announces each
 * unit's row when its state or its counts change: when its first file starts and when its last
 * file ends, never once for each file.
 *
 * The item processor tells it which files start and in which tab each file ends, and a task tells
 * it its report for a unit through {@see AbstractBatchProcessor::reportUnit()}. A run
 * that reports by file, or has no job, gets {@see none()}, which does nothing. Built per run.
 */
class ReportUnitTracker
{
    /** @var array<int, OutcomeTally> each unit's files by the tab they ended in, by unit row id */
    private array $tallies = [];

    /** @var array<int, int> how many files each unit holds, by unit row id */
    private array $sizes;

    /** @var array<int, true> the units whose first file started */
    private array $started = [];

    /** @var array<int, true> the units whose last file ended */
    private array $resolved = [];

    /** @var array<int, FileReport> the task's report for each unit it gave one */
    private array $reports = [];

    /** @var array<int, array{string, FileReport}> the first deferred file of each unit and its report, by unit row id */
    private array $holds = [];

    /** How many of the run's units ended in each tab. */
    private OutcomeTally $runTally;

    /** How many units the run listed, for a run that hands the tracker a page of titles at a time, or null. */
    private ?int $unitCount = null;

    /** How many of the run's units ended. */
    private int $resolvedCount = 0;

    /**
     * How many of the run's units changed a file, whatever tab each ended in. A unit's tab is the
     * worst of its files', so a title that changed one file and deferred another ends deferred,
     * and the run's line counts it as changed from this.
     */
    private int $changedCount = 0;

    /**
     * @param array<string, int> $unitOf each file's unit row id, by the path the run found it at
     * @param array<int, string> $keyOf each unit's key, by its row id
     */
    public function __construct(
        private array $unitOf,
        private array $keyOf,
        private readonly int $jobId,
        private readonly ?JobReportUnitRepository $repository = null,
        private readonly ?MercurePublisher $publisher = null,
        private readonly ?ResultHandler $resultHandler = null,
    ) {
        $sizes = [];
        foreach ($unitOf as $unitId) {
            $sizes[$unitId] = ($sizes[$unitId] ?? 0) + 1;
        }
        $this->sizes = $sizes;
        $this->runTally = new OutcomeTally();
    }

    /** How many of the run's units changed a file, whatever tab each ended in. */
    public function unitsChanged(): int
    {
        return $this->changedCount;
    }

    /** How many of the run's units ended in each tab, with those it never reached pending. */
    public function tally(): OutcomeTally
    {
        if ($this->unitCount !== null) {
            return $this->runTally->plus(null, $this->unitCount - $this->resolvedCount);
        }

        return $this->runTally->plus(null, count($this->sizes) - count($this->resolved));
    }

    /**
     * A tracker for a run of `$unitCount` units that hands it the files of a page of whole titles
     * at a time through {@see addPage()}, so it holds only those.
     */
    public static function forPages(int $jobId, int $unitCount, JobReportUnitRepository $repository, MercurePublisher $publisher, ResultHandler $resultHandler): self
    {
        $tracker = new self([], [], $jobId, $repository, $publisher, $resultHandler);
        $tracker->unitCount = $unitCount;

        return $tracker;
    }

    /**
     * The next page's files, each with its unit row id, and the key of each of their units. The
     * units of a page are whole, so every unit of the page before has ended.
     *
     * @param array<string, int> $unitOf
     * @param array<int, string> $keyOf
     */
    public function addPage(array $unitOf, array $keyOf): void
    {
        $this->finish();
        $this->unitOf = $unitOf;
        $this->keyOf = $keyOf;
        $this->started = [];
        $this->resolved = [];
        $sizes = [];
        foreach ($unitOf as $unitId) {
            $sizes[$unitId] = ($sizes[$unitId] ?? 0) + 1;
        }
        $this->sizes = $sizes;
    }

    /** A tracker for a run with no units, which does nothing. */
    public static function none(): self
    {
        return new self([], [], 0);
    }

    /** Whether the run reports by season or title. */
    public function tracksUnits(): bool
    {
        return $this->unitCount !== null || $this->unitOf !== [];
    }

    /** The unit row id of a file of the run, or null for a file in no unit. */
    public function unitOf(string $path): ?int
    {
        return $this->unitOf[$path] ?? null;
    }

    /** Counts a file that moved from `$from` to `$to` while the run worked toward the unit the run listed it in. */
    public function follow(string $from, string $to): void
    {
        if (isset($this->unitOf[$from])) {
            $this->unitOf[$to] ??= $this->unitOf[$from];
        }
    }

    /** The key of a unit row, as its title folder, or its title folder and season, or '' for none. */
    public function keyOf(int $unitId): string
    {
        return $this->keyOf[$unitId] ?? '';
    }

    /**
     * Marks the units of these files as in flight, the first time one of their files starts.
     *
     * @param list<string> $paths
     */
    public function start(array $paths): void
    {
        foreach ($paths as $path) {
            $unitId = $this->unitOf[$path] ?? null;
            if ($unitId === null || isset($this->started[$unitId])) {
                continue;
            }
            $this->started[$unitId] = true;
            $this->write($unitId, ReportUnitState::Processing, (new OutcomeTally())->plus(null, $this->sizes[$unitId] ?? 0));
        }
    }

    /** Keeps the task's report for the unit of `$path`, which the unit's row shows once the unit ends. */
    public function report(string $path, FileReport $report): void
    {
        $unitId = $this->unitOf[$path] ?? null;
        if ($unitId !== null) {
            $this->reports[$unitId] = $report;
        }
    }

    /**
     * Counts one file of a unit as ended in `$tab`, and writes the unit once its last file ends.
     * The report of the unit's first deferred file is kept, because a unit that ends deferred
     * says on its row what holds it.
     */
    public function settle(string $path, TaskMonitorTab $tab, ?FileReport $report = null): void
    {
        $unitId = $this->unitOf[$path] ?? null;
        if ($unitId === null || isset($this->resolved[$unitId])) {
            return;
        }
        $this->started[$unitId] = true;
        if ($tab === TaskMonitorTab::Deferred && $report !== null && $report->summary !== '') {
            $this->holds[$unitId] ??= [$path, $report];
        }
        $tally = ($this->tallies[$unitId] ?? new OutcomeTally())->plus($tab);
        $this->tallies[$unitId] = $tally;
        if ($tally->resolved() >= ($this->sizes[$unitId] ?? 0)) {
            $this->resolve($unitId, $tally);
        }
    }

    /**
     * Ends every unit that started and has files the run never settled, as a file whose item could
     * not be made leaves it, with those files counted as skipped. A unit that never started stays
     * queued for the sweep that ends the run.
     */
    public function finish(): void
    {
        foreach (array_keys($this->started) as $unitId) {
            if (isset($this->resolved[$unitId])) {
                continue;
            }
            $tally = $this->tallies[$unitId] ?? new OutcomeTally();
            $missing = ($this->sizes[$unitId] ?? 0) - $tally->resolved();
            $this->resolve($unitId, $missing > 0 ? $tally->plus(TaskMonitorTab::Skipped, $missing) : $tally);
        }
    }

    private function resolve(int $unitId, OutcomeTally $tally): void
    {
        $this->resolved[$unitId] = true;
        $this->resolvedCount++;
        if ($tally->of(TaskMonitorTab::Changed) > 0) {
            $this->changedCount++;
        }
        $state = ReportUnitState::worstOf($tally);
        $this->runTally = $this->runTally->plus($state->tab());
        $report = $this->reports[$unitId] ?? null;
        if ($report === null && $state === ReportUnitState::Deferred && isset($this->holds[$unitId])) {
            $report = self::heldBy(...$this->holds[$unitId]);
        }
        $this->write($unitId, $state, $tally, $report);
        unset($this->tallies[$unitId], $this->reports[$unitId], $this->holds[$unitId]);
    }

    /**
     * The report of a unit that ended deferred and whose task gave none: what held its first
     * deferred file. A check of Skip Files in Use speaks of the file alone, so the unit's line
     * names the file and then says, in the same sentence, what the check found, and keeps the code
     * that names the check in the row's tooltip. Any other deferral already says what holds the
     * title, so it stands as it is.
     */
    private static function heldBy(string $path, FileReport $report): FileReport
    {
        if (FileUseCheckReport::tooltip($report) === '') {
            return FileReport::summary($report->summary)->withCode($report->code);
        }
        $found = str_starts_with($report->summary, 'Deferred: ') ? substr($report->summary, strlen('Deferred: ')) : $report->summary;

        return FileReport::summary('Deferred: ' . basename($path) . ' is in use, because ' . FileUseCheckReport::because($found) . '.')->withCode($report->code);
    }

    private function write(int $unitId, ReportUnitState $state, OutcomeTally $tally, ?FileReport $report = null): void
    {
        if ($this->jobId < 1 || $this->repository === null || $this->resultHandler === null) {
            return;
        }
        $this->repository->writeUnit($this->jobId, $unitId, $state, $tally, $report?->toJson())->log($this->resultHandler, __METHOD__);
        if ($state->isResolved()) {
            $this->repository->refreshJobCounts($this->jobId)->log($this->resultHandler, __METHOD__);
        }
        $this->publisher?->publishUnitUpdated($this->jobId, $unitId, strtolower($state->name))->log($this->resultHandler, __METHOD__);
    }
}
