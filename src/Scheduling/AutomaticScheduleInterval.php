<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Utils\NameMark;
use App\Config\Automatic\AutomaticValue;
use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LibraryFileCount;
use App\Scheduling\Models\Schedule;
use App\Tasks\Jobs\ScheduleRun;
use App\Tasks\Jobs\TaskJobRepository;

/** Derives bounded day intervals from a schedule's representative scan runs. */
class AutomaticScheduleInterval
{
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly LibraryFileCount $files,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function isEligible(Schedule $schedule): bool
    {
        return $schedule->isSystem() && isset(SettingsRegistry::SCHEDULE_AUTOMATIC_INTERVALS[$schedule->systemKey ?? '']);
    }

    /** @return Result<AutomaticValue> */
    public function resolve(Schedule $schedule): Result
    {
        if (!$this->isEligible($schedule)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Automatic intervals are available for *Scan & Update* system schedules.'));
        }
        $count = $this->files->count()->log($this->resultHandler, __METHOD__);
        if ($count->isFailure()) {
            return $count;
        }
        return $this->resolveWithFileCount($schedule, $count->getValue());
    }

    /**
     * Every eligible schedule's value, keyed by schedule id, counting the library once.
     * A null value means that schedule's history or the file count could not be read.
     *
     * @param list<Schedule> $schedules
     * @return array<int, AutomaticValue|null>
     */
    public function resolveEligible(array $schedules): array
    {
        $eligible = array_values(array_filter($schedules, $this->isEligible(...)));
        if ($eligible === []) {
            return [];
        }
        $count = $this->files->count()->log($this->resultHandler, __METHOD__);
        $values = [];
        foreach ($eligible as $schedule) {
            $resolved = $count->isSuccess()
                ? $this->resolveWithFileCount($schedule, $count->getValue())->log($this->resultHandler, __METHOD__)
                : null;
            $values[$schedule->id] = $resolved !== null && $resolved->isSuccess() ? $resolved->getValue() : null;
        }
        return $values;
    }

    /** @return Result<AutomaticValue> */
    private function resolveWithFileCount(Schedule $schedule, int $fileCount): Result
    {
        $history = $this->jobs->scheduleRuns($schedule->id, SettingsRegistry::SCHEDULE_AUTOMATIC_HISTORY_RUNS * 2)
            ->log($this->resultHandler, __METHOD__);
        if ($history->isFailure()) {
            return $history;
        }
        return Result::successWithObject($this->derive($schedule, $history->getValue(), $fileCount));
    }

    /** @param list<ScheduleRun> $history Newest runs first, from the same schedule. */
    public function derive(Schedule $schedule, array $history, int $fileCount): AutomaticValue
    {
        $rule = SettingsRegistry::SCHEDULE_AUTOMATIC_INTERVALS[$schedule->systemKey ?? ''];
        $durations = [];
        $backlog = 0;
        foreach ($history as $run) {
            $start = DbClock::parse($run->startedAt);
            $finish = DbClock::parse($run->finishedAt);
            if ($run->fileCount <= 0 || $start === null || $finish === null || $finish < $start) {
                continue;
            }
            if ($run->changed * 100 > $run->fileCount * SettingsRegistry::SCHEDULE_AUTOMATIC_BACKLOG_CHANGED_PERCENT) {
                $backlog++;
                continue;
            }
            $durations[] = $finish - $start;
            if (count($durations) === SettingsRegistry::SCHEDULE_AUTOMATIC_HISTORY_RUNS) {
                break;
            }
        }
        if ($fileCount === 0) {
            return new AutomaticValue((string) $rule['ceiling'], sprintf(
                'No library files yet. Runs wait %s days until files are found.',
                CountFormatter::format($rule['ceiling']),
            ));
        }
        if (count($durations) < SettingsRegistry::SCHEDULE_AUTOMATIC_MIN_RUNS) {
            $days = $rule['ceiling'];
            foreach ($rule['tiers'] as $tier) {
                if ($fileCount < $tier['below']) {
                    $days = $tier['days'];
                    break;
                }
            }
            $sentence = sprintf(
                'Sized for %s files until %s runs have finished.',
                CountFormatter::format($fileCount),
                CountFormatter::format(SettingsRegistry::SCHEDULE_AUTOMATIC_MIN_RUNS),
            );
        } else {
            sort($durations, SORT_NUMERIC);
            $count = count($durations);
            $middle = intdiv($count, 2);
            $median = $count % 2 === 0 ? ($durations[$middle - 1] + $durations[$middle]) / 2 : $durations[$middle];
            $raw = (int) ceil($median * 100 / (86400 * SettingsRegistry::SCHEDULE_AUTOMATIC_RUN_SHARE_PERCENT));
            $days = max($rule['floor'], min($rule['ceiling'], $raw));
            $duration = DurationFormatter::elapsedMs((int) round($median * 1000));
            $sentence = $raw > $rule['ceiling']
                ? sprintf('The last %s runs took a median of %s, which is capped at %d days.', CountFormatter::format($count), $duration, $rule['ceiling'])
                : sprintf(
                    'The last %s runs took a median of %s, kept under %d%% of the time between runs.',
                    CountFormatter::format($count),
                    $duration,
                    SettingsRegistry::SCHEDULE_AUTOMATIC_RUN_SHARE_PERCENT,
                );
        }
        if ($backlog > 0) {
            $sentence .= sprintf(
                ' %s that filled the library %s left out.',
                CountFormatter::withNoun($backlog, 'run', 'runs'),
                $backlog === 1 ? 'is' : 'are',
            );
        }
        return new AutomaticValue((string) $days, $sentence);
    }
}
