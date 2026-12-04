<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * What {@see EdgeHashFiller::fill()} did with a row whose edge hash is empty.
 */
enum EdgeHashFill
{
    /** The file matched the row on both sides of the read, and the row now carries its hash. */
    case Filled;

    /** The file could not be read, so the row stays empty. */
    case Unreadable;

    /** The file's size or modification time no longer match the row, so nothing was written. */
    case Changed;

    /** The hash was read and the row was not written, because the write failed or another writer changed the row. */
    case NotWritten;
}
