<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/**
 * Whether a person asked for a scan, which decides how the bulk-deletion guard judges its
 * missing files. See docs/LIBRARY_BULK_DELETION_GUARD.md "What in one go means".
 */
enum ScanStart
{
    /** A person started it in the app, with Run Now on a schedule, or at a command line. */
    case Person;

    /** The app, a schedule, a connection, or an API call started it. */
    case Automatic;
}
