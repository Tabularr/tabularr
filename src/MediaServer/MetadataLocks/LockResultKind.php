<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** What came of one series. */
enum LockResultKind
{
    case Would;
    case Done;
    case Refused;
    case Failed;
}
