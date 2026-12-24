<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;

/**
 * Whether the end of a run raises a notification in the desktop window, which the run's last
 * progress update carries under {@see KEY} for `app/desktop-notify` to read.
 *
 * A run a person started raises one, because the person waits to hear how it ended. A run
 * nobody started, such as one a schedule, the folder watcher, a trigger, or Tabularr itself
 * started, raises one only when it brings news a person acts on, which today is Check for
 * Updates finding a new version. Such a run that finished with nothing new, or failed, raises
 * none, because the Events page and the badges report it, and a notification for every quiet
 * daily check interrupts a person for nothing.
 */
final class DesktopNotice
{
    /** The key of the progress update that says whether the desktop window raises a notification. */
    public const string KEY = 'desktop_notice';

    /** The key of the title that takes the place of the task's name and "finished", see {@see SystemTaskOutcome::$goesOnAs}. */
    public const string TITLE_KEY = 'notice_title';

    /**
     * Whether a run that a person or `$origin` started, and that ended with `$outcome`, raises a
     * notification. A run that failed has no outcome.
     */
    public static function raised(string $origin, ?TaskOutcome $outcome): bool
    {
        return TaskRunEventRecorder::isStartedByPerson($origin) || $outcome?->bringsNews() === true;
    }

    /**
     * The field a run's last progress update carries.
     *
     * @return array{desktop_notice: bool, notice_title?: string}
     */
    public static function extra(string $origin, ?TaskOutcome $outcome): array
    {
        $goesOnAs = $outcome instanceof SystemTaskOutcome ? $outcome->goesOnAs : '';

        return [self::KEY => self::raised($origin, $outcome), ...$goesOnAs === '' ? [] : [self::TITLE_KEY => $goesOnAs]];
    }
}
