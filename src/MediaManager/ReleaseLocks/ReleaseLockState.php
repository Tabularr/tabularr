<?php

declare(strict_types=1);

namespace App\MediaManager\ReleaseLocks;

/** What a title's tags, release profiles, and files say of one list of values to lock titles to. */
enum ReleaseLockState
{
    /** A tag, a release profile, or both are missing for the title's lock. */
    case ToLock;

    /** A release profile that is on already holds the title to one value. */
    case Locked;

    /** Release profiles hold the title to two values of one list, which no release has at once. */
    case LockedTwice;

    /** The title has the tag, and the release profile of that tag is off or leaves the title out. */
    case Off;

    /** No file of the title has a value of the list. */
    case NoneListed;

    /** The tag the lock would use already holds titles to another value. */
    case TagTaken;

    /** The value has no letter or digit a tag can hold. */
    case NoTag;
}
