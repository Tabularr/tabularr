<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Scheduling\Models\ScheduleCadence;

/**
 * The shortest cadence a schedule may be saved with, which Schedules, System Schedules, and Setup's
 * Automation step both enforce.
 *
 * The floor is policy, so it lives here rather than in {@see ScheduleCadence}, which is the
 * next-occurrence math.
 */
final class ScheduleIntervalFloor
{
    /** The setting that holds the floor, in minutes. */
    public const string SETTING = 'schedules.minimum_interval_minutes';

    /** Why `$cadence` cannot be saved under a floor of `$minimumMinutes`, or '' when it can. */
    public static function refusal(ScheduleCadence $cadence, int $minimumMinutes): string
    {
        if ($cadence->totalMinutes() >= $minimumMinutes) {
            return '';
        }

        return sprintf(
            'A schedule runs no more often than every %s. Raise the interval, or lower the minimum interval on'
            . ' ' . NameMark::of(SettingsPath::SystemSchedules->value) . '.',
            CountFormatter::withNoun($minimumMinutes, 'minute', 'minutes'),
        );
    }
}
