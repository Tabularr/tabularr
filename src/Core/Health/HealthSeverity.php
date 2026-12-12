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
 * A {@see self::NotChecked} row is not fine either: a check could not read what it looks at, so
 * nobody knows whether its fault is there. It is no problem the person can fix where the row
 * points, so it is muted and counted apart, but its being listed keeps Settings, Status from
 * saying that no problem was detected when a check did not answer.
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

    /** A check could not read what it looks at, so nobody knows whether its fault is there. */
    case NotChecked = 'not_checked';

    /**
     * The sort weight, highest first. It puts errors above warnings in the health list and
     * picks the badge color from the worst issue present. A check that could not answer sorts
     * above a reminder, because what it could not check may be a problem and a reminder is not.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Error      => 3,
            self::Warning    => 2,
            self::NotChecked => 1,
            self::Reminder   => 0,
        };
    }

    /** The label for the badge and the list row. */
    public function label(): string
    {
        return match ($this) {
            self::Error      => 'Error',
            self::Warning    => 'Warning',
            self::Reminder   => 'Reminder',
            self::NotChecked => 'Not checked',
        };
    }

    /**
     * Whether the issue is a problem, which an error and a warning are. A reminder is a choice and
     * a row that could not be checked is no known fault, so neither is one.
     */
    public function isProblem(): bool
    {
        return $this === self::Error || $this === self::Warning;
    }
}
