<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** Why a run left a series as it is. */
enum LockRefusal
{
    case Busy;
    case NotThere;
    case AnotherWork;
    case NotAllowed;
    case NothingToLock;
    case LockedAlready;
    case NothingToUnlock;
    case AnotherServer;

    /** Whether the series is as the run would leave it. */
    public function isDone(): bool
    {
        return $this === self::LockedAlready || $this === self::NothingToUnlock;
    }
}
