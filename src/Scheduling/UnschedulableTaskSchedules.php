<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Config\Registry\ProviderAvailability;
use App\Core\Utils\ResultHandler;
use App\Scheduling\Models\Schedule;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskScheduleRefusal;

/**
 * Why a person's own schedule cannot run its task, which the Schedules page shows on its row,
 * the scheduler skips it for, and a save of the schedule is refused with.
 *
 * Two answers keep a schedule from running. A task whose own answer refuses a schedule, as
 * Retime Subtitle Files does, or a task a later version retired, can never run on one, so the
 * scheduler turns such a schedule off and its row says why, and nothing deletes it, because a
 * person made it. A task that refuses
 * only one of its options, as Extract Subtitles refuses Replace Existing Output Files, is
 * skipped while the schedule's preset sets that option, and the schedule stays on, because
 * changing the preset fixes it. A System Schedules row runs whatever its task answers.
 * A schedule whose task needs a connection that no usable connection serves, such as Get Recent
 * Changes from Managers and Servers with no media manager or media server, stays on and is passed
 * over quietly, and its row says what it needs, so it runs on its own once one is added.
 * See docs/TASK_ENGINE.md "Scheduling a task".
 */
final class UnschedulableTaskSchedules
{
    public function __construct(
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly ResultHandler $resultHandler,
        private readonly ProviderAvailability $providerAvailability,
    ) {}

    /**
     * What the schedule's task needs while no usable connection meets it, as
     * {@see ProviderAvailability::unmetSentence()} says it, such as "Needs a media manager or media server", or an
     * empty string. The scheduler passes over such a schedule without a run and without a log
     * line, because nothing is wrong, and its row shows this sentence.
     */
    public function connectionReason(Schedule $schedule): string
    {
        $definition = $this->taskRegistry->get($schedule->taskKey);

        return $definition === null ? '' : $this->providerAvailability->unmetSentence(TaskConnectionPreflight::needOf($definition));
    }

    /**
     * @param list<Schedule> $schedules
     * @return array<int, string> Schedule id to {@see connectionReason()}, for the enabled schedules that wait for a connection.
     */
    public function connectionReasons(array $schedules): array
    {
        $reasons = [];
        foreach ($schedules as $schedule) {
            $reason = $schedule->enabled ? $this->connectionReason($schedule) : '';
            if ($reason !== '') {
                $reasons[$schedule->id] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * Why a schedule of this task with these presets cannot be saved, or null when it can. A key
     * no task has gets no answer here, because the save refuses an unknown task on its own.
     *
     * @param list<TaskPreset> $presets
     */
    public function saveRefusal(string $taskKey, array $presets): ?string
    {
        $definition = $this->taskRegistry->get($taskKey);

        return $definition === null ? null : TaskScheduleRefusal::of($definition, $presets);
    }

    /**
     * The sentence on the row of a schedule that its task can no longer run on, or an empty
     * string. The scheduler turns such a schedule off. A task that no longer exists, because a
     * later version retired it, can never run either, so its schedule is turned off the same way.
     */
    public function turnedOffReason(Schedule $schedule): string
    {
        if (!$schedule->isSystem() && $this->taskRegistry->isRetired($schedule->taskKey)) {
            return $this->taskRegistry->retiredName($schedule->taskKey) . ' is no longer a task. The schedule stays off, and you can change its task or delete it.';
        }
        $definition = $schedule->isSystem() ? null : $this->taskRegistry->get($schedule->taskKey);
        $refusal = $definition?->scheduleRefusal();
        if ($definition === null || $refusal === null) {
            return '';
        }
        $because = $definition->schedulable()?->because() ?? 'it does not say whether running it again is safe';

        return sprintf(
            '%s can no longer run on a schedule, because %s. The schedule stays off, and you can change its task or delete it.',
            $definition->getLabel(),
            $because,
        );
    }

    /**
     * Why the scheduler skips a schedule whose preset, or whose own options, which a settings
     * import writes, set an option its task refuses on a schedule, or an empty string. A preset
     * that cannot be read gives no sentence, so the launch goes ahead and reports its own refusal.
     */
    public function optionReason(Schedule $schedule): string
    {
        $definition = $schedule->isSystem() ? null : $this->taskRegistry->get($schedule->taskKey);
        if ($definition === null || $definition->scheduleRefusal() !== null || !TaskScheduleRefusal::guardsOptions($definition)) {
            return '';
        }
        $presets = [];
        if ($schedule->presetIds !== []) {
            $read = $this->taskPresetRepository->getByIdsOrdered($schedule->presetIds, $schedule->taskKey)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return '';
            }
            $presets = $read->getValue();
        }
        $own = SavedTaskOptions::forRun($definition, $schedule->options, $schedule->optionsVersion ?? TaskOptionHistory::VERSION, $presets === []);
        $refusal = TaskScheduleRefusal::ofOptions($definition, $presets, $own);

        return $refusal ?? '';
    }

    /**
     * Why a launch of the schedule is refused: the turned-off sentence or the option sentence,
     * or an empty string when the schedule can run.
     */
    public function launchRefusal(Schedule $schedule): string
    {
        $turnedOff = $this->turnedOffReason($schedule);

        return $turnedOff !== '' ? $turnedOff : $this->optionReason($schedule);
    }

    /**
     * @param list<Schedule> $schedules
     * @return array<int, string> Schedule id to its turned-off sentence, for the schedules whose task can no longer run on one.
     */
    public function turnedOffReasons(array $schedules): array
    {
        $reasons = [];
        foreach ($schedules as $schedule) {
            $reason = $this->turnedOffReason($schedule);
            if ($reason !== '') {
                $reasons[$schedule->id] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * @param list<Schedule> $schedules
     * @return array<int, string> Schedule id to its option sentence after "Will not run:", for the enabled schedules the scheduler skips.
     */
    public function optionReasons(array $schedules): array
    {
        $reasons = [];
        foreach ($schedules as $schedule) {
            $reason = $schedule->enabled ? $this->optionReason($schedule) : '';
            if ($reason !== '') {
                $reasons[$schedule->id] = 'Will not run: ' . $reason;
            }
        }

        return $reasons;
    }
}
