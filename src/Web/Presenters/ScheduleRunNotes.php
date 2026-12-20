<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleSeeder;
use DateTimeImmutable;

/**
 * The sentence a row of the Schedules or System Schedules page carries when its next run is
 * not simply the next of its own days, keyed by schedule id.
 *
 * Three things the page can know make a run start at another time than the Next Run column
 * shows, and each row says which. A run missed while Tabularr was not running is made up once,
 * an hour after Tabularr starts, unless its next regular run is less than an hour away, or it
 * waits for that run when Run Missed Schedules After Startup is off, which is the test
 * {@see \App\Scheduling\SchedulingDuty::fireDueOrHold()} makes. Optimize Databases runs on the
 * first night after an update that left free space in the database, which
 * {@see \App\Scheduling\DatabaseOptimizeExpediter} sets, and that run is off its own days.
 * Scan & Update is skipped when Deep Scan & Update runs within the day after it, which
 * {@see \App\Scheduling\ScanScheduleSkips} decides.
 */
final class ScheduleRunNotes
{
    /** How long past its due time a row is before it reads as missed, so a row mid-tick wears no note. */
    private const int MISSED_AFTER_SECONDS = 300;

    /**
     * @param list<Schedule> $schedules
     * @param DateTimeImmutable $now now, in the zone the schedules' times of day are read in
     * @return array<int, string>
     */
    public static function of(array $schedules, DateTimeImmutable $now, bool $runMissedOnStartup, ?DateFormatter $dateFormatter): array
    {
        $when = static fn(string $utc): string => $dateFormatter !== null ? $dateFormatter->weekdayDate($utc) : $utc . ' UTC';
        $deep = null;
        foreach ($schedules as $schedule) {
            if ($schedule->isSystem() && $schedule->systemKey === 'deep-scan-and-update' && $schedule->enabled) {
                $deep = $schedule;
            }
        }

        $notes = [];
        foreach ($schedules as $schedule) {
            if (!$schedule->enabled) {
                continue;
            }
            $dueTs = DbClock::parse($schedule->nextDueAt);
            if ($dueTs === null) {
                continue;
            }
            if ($dueTs <= $now->getTimestamp() - self::MISSED_AFTER_SECONDS) {
                $notes[$schedule->id] = $runMissedOnStartup
                    ? sprintf(
                        'Missed on %s, while Tabularr was not running. It runs once, %d minutes after Tabularr starts, unless its next regular run is less than an hour away.',
                        $when($schedule->nextDueAt),
                        intdiv(SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS, 60),
                    )
                    : sprintf(
                        NameMark::fromStars('Missed on %s, while Tabularr was not running. It waits for its next regular run, because *Run Missed Schedules After Startup* is off.'),
                        $when($schedule->nextDueAt),
                    );
                continue;
            }
            $due = $now->setTimestamp($dueTs);
            if ($schedule->isSystem() && $schedule->systemKey === ScheduleSeeder::DATABASE_OPTIMIZE && !$schedule->isAutomatic() && !$schedule->cadence()->isOccurrence($due)) {
                $notes[$schedule->id] = 'Brought forward to the first night after an update that left free space in the database. The runs after it are on its own days again.';
                continue;
            }
            if ($deep !== null && $schedule->isSystem() && $schedule->systemKey === 'scan-and-update') {
                $deepTs = DbClock::parse($deep->nextDueAt);
                if ($deepTs !== null && $deepTs >= $dueTs && $deepTs <= $dueTs + SettingsRegistry::SCHEDULE_DEEP_SUPERSEDES_WINDOW_HOURS * 3600) {
                    $notes[$schedule->id] = sprintf(
                        NameMark::fromStars('Skipped on %s, because *Deep Scan & Update* runs on %s and reads everything it would.'),
                        $when($schedule->nextDueAt),
                        $when($deep->nextDueAt),
                    );
                }
            }
        }

        return $notes;
    }
}
