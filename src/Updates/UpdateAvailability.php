<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * What Settings, Status has to say about updates right now.
 *
 * There are seven states rather than two, because no update available is six different
 * sentences and showing the wrong one is how a feature stops being believed. An
 * installation that has never checked, one whose feed is switched off, one that could not
 * reach it and one that is current all look identical from a boolean.
 */
enum UpdateAvailability: string
{
    /** There is no feed to ask: a source tree, or config.json says `off`. */
    case NotConfigured = 'not_configured';

    /** Configured, but nothing has checked yet on this installation. */
    case NeverChecked = 'never_checked';

    /** The last check succeeded and this build is the newest on its channel. */
    case UpToDate = 'up_to_date';

    /** The feed answered and lists no release on this channel, as after its only one was withdrawn. */
    case NoRelease = 'no_release';

    /** The feed advertises a newer version than the running build. */
    case Available = 'available';

    /** The last feed that was read is not the publisher's, or is older than one already accepted. */
    case Refused = 'refused';

    /** The last check could not complete. The reason travels alongside. */
    case Failed = 'failed';
}
