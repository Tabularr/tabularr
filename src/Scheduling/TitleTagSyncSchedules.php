<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use App\Scheduling\Models\Schedule;
use App\Scheduling\Models\ScheduleCadence;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SyncTitleTagsSystemTask;
use Override;

/**
 * The schedule rows of the connections whose tag sync runs on its own schedule.
 *
 * Each is a system row keyed `title-tag-sync:<connection id>` that runs
 * Sync Title Tags for that connection alone. The seeder does not define these
 * keys and leaves them alone, and a settings bundle carries them in the connection's tag sync
 * settings rather than among the schedules, because a row id means another connection on
 * another installation.
 */
final class TitleTagSyncSchedules implements TagSyncScheduleStore
{
    /** Every row this class owns has a key with this prefix and the connection id after it. */
    public const string KEY_PREFIX = 'title-tag-sync:';

    private const string CATEGORY = self::class;

    public function __construct(
        private readonly ScheduleRepository $scheduleRepository,
        private readonly TaskRegistry $taskRegistry,
        private readonly ScheduleClock $scheduleClock,
    ) {}

    /** The name of a connection's own schedule. */
    public static function nameFor(string $connectionName): string
    {
        return 'Sync Title Tags: ' . $connectionName;
    }

    public static function keyFor(int $connectionId): string
    {
        return self::KEY_PREFIX . $connectionId;
    }

    /** Whether a schedule row belongs to a connection's tag sync. */
    public static function owns(?string $systemKey): bool
    {
        return $systemKey !== null && str_starts_with($systemKey, self::KEY_PREFIX);
    }

    /** The connection a tag sync row belongs to, or 0 for a key this class does not own. */
    public static function connectionIdOf(?string $systemKey): int
    {
        return self::owns($systemKey) ? max(0, (int) substr((string) $systemKey, strlen(self::KEY_PREFIX))) : 0;
    }

    /**
     * A whole number of days or hours when the minutes divide evenly, else minutes.
     */
    public static function cadenceFor(int $minutes, ?string $anchorTime = null): ScheduleCadence
    {
        $minutes = max(1, $minutes);

        return match (true) {
            $minutes % 1440 === 0 => new ScheduleCadence(intdiv($minutes, 1440), ScheduleCadence::UNIT_DAYS, $anchorTime),
            $minutes % 60 === 0 => new ScheduleCadence(intdiv($minutes, 60), ScheduleCadence::UNIT_HOURS, $anchorTime),
            default => new ScheduleCadence($minutes, ScheduleCadence::UNIT_MINUTES, $anchorTime),
        };
    }

    /** @return Result<array<int, int>> */
    #[Override]
    public function intervals(): Result
    {
        $rows = $this->scheduleRepository->listBySystemKeyPrefix(self::KEY_PREFIX);
        if ($rows->isFailure()) {
            return $rows;
        }

        $intervals = [];
        foreach ($rows->getValue() as $schedule) {
            $connectionId = self::connectionIdOf($schedule->systemKey);
            if ($connectionId > 0) {
                $intervals[$connectionId] = $schedule->cadence()->totalMinutes();
            }
        }
        ksort($intervals);

        return Result::successWithArray($intervals, sprintf('%s.', CountFormatter::withNoun(count($intervals), 'tag sync schedule', 'tag sync schedules')), LogLevel::Debug);
    }

    /** @return Result<null> */
    #[Override]
    public function keep(int $connectionId, string $connectionName, int $intervalMinutes, bool $startsOff = false): Result
    {
        $key = self::keyFor($connectionId);
        $name = self::nameFor($connectionName);
        $existing = $this->scheduleRepository->getBySystemKey($key);
        if ($existing->isFailure() && !$existing->isSubtype(ResultSubtype::FileNotFoundFailure)) {
            return $existing;
        }
        $now = $this->scheduleClock->now();

        if ($existing->isFailure()) {
            $cadence = self::cadenceFor($intervalMinutes);
            $inserted = $this->scheduleRepository->insertSystemSchedule(
                $key,
                $name,
                $this->taskRegistry->keyFor(SyncTitleTagsSystemTask::class),
                ['connection_ids' => [$connectionId]],
                $cadence,
                $cadence->nextDueUtcAfter($now),
                enabled: !$startsOff,
            );

            return $inserted->isFailure()
                ? $inserted
                : Result::success('Tag sync schedule added for ' . LogText::name($connectionName) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        /** @var Schedule $schedule */
        $schedule = $existing->getValue();
        if ($schedule->scheduleName !== $name) {
            $renamed = $this->scheduleRepository->renameSystemSchedule($schedule->id, $name);
            if ($renamed->isFailure()) {
                return $renamed;
            }
        }
        if ($schedule->cadence()->totalMinutes() !== $intervalMinutes) {
            $cadence = self::cadenceFor($intervalMinutes, $schedule->anchorTime);
            $updated = $this->scheduleRepository->updateSystemCadence(
                $schedule->id,
                $cadence,
                $schedule->enabled,
                $cadence->nextDueUtcAfter($now),
            );
            if ($updated->isFailure()) {
                return $updated;
            }
        }

        return Result::success('Tag sync schedule kept for ' . LogText::name($connectionName) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    #[Override]
    public function remove(int $connectionId): Result
    {
        $deleted = $this->scheduleRepository->deleteSystemScheduleByKey(self::keyFor($connectionId));

        return $deleted->isFailure()
            ? $deleted
            : Result::success('Tag sync schedule removed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
