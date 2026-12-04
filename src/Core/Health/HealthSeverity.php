<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * How badly a {@see HealthIssue} hurts.
 *
 * The line between the two levels is about the app rather than about how annoyed the user
 * should be. A {@see self::Warning} means one feature is not delivering what it should, and
 * an {@see self::Error} means something about this installation is broken in a way that
 * outlives any one feature, such as a half-applied schema or a boot that died before the
 * app could log through its own logger.
 *
 * There is no info level. A health list that reports what is fine trains its reader to stop
 * looking at it.
 *
 * A {@see self::Reminder} is not fine either, but it is no problem: it names a choice a person may
 * keep on purpose, such as no password on a trusted network or an older release while a newer one
 * is out, and they can dismiss it. The top bar
 * counts it apart from the problems, the API's status leaves it out, and a health notification
 * never sends it, because a new install would otherwise report a problem it does not have.
 *
 * That rule is about what is fine rather than about what still functions. A configuration
 * that leaves a measured cost on the table and names the change that removes it is not
 * fine, and belongs here. What stays out is the observation a reader cannot act on. The
 * test for a new issue is whether the reader can do something specific about it, and
 * anything failing that test becomes no row rather than an info row.
 */
enum HealthSeverity: string
{
    /**
     * The app is otherwise healthy, and one feature refuses to run or runs measurably worse
     * than this install could make it, with a specific fix to point at.
     */
    case Warning = 'warning';

    /** The installation itself is in a bad state, broader than any one feature. */
    case Error = 'error';

    /** A choice a person may keep on purpose, said so they keep it knowingly, which they can dismiss. */
    case Reminder = 'reminder';

    /**
     * The sort weight, highest first. It puts errors above warnings in the health list and
     * picks the badge color from the worst issue present.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Error    => 2,
            self::Warning  => 1,
            self::Reminder => 0,
        };
    }

    /** The label for the badge and the list row. */
    public function label(): string
    {
        return match ($this) {
            self::Error    => 'Error',
            self::Warning  => 'Warning',
            self::Reminder => 'Reminder',
        };
    }

    /** Whether the issue is a problem, which every severity but a reminder is. */
    public function isProblem(): bool
    {
        return $this !== self::Reminder;
    }
}
