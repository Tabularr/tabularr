<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * What {@see TrackEditRepeatGuard::look()} finds for a file a launch of a schedule or a trigger plans.
 */
enum TrackEditRepeatLook
{
    /** The plan changes nothing, or a second run would leave the file as the first leaves it. */
    case Settles;

    /**
     * A second run would change the file again, and no earlier run left its tracks as they are,
     * so this run changes the file and the guard remembers the tracks it leaves.
     */
    case ChangesOnce;

    /** An earlier run of the presets left the file's tracks as they are, so this run skips it. */
    case Left;
}
