<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

/**
 * What the filtered walk of one Jellyfin or Emby library established, which decides whether the
 * library is walked in full after it and what that full walk may settle.
 */
enum JellyfinFamilyFilteredWalk
{
    /** The filtered walk proved it read every change, so the library needs no full walk. */
    case Proven;

    /** The filtered walk was not tried or proved nothing, so a plain full walk follows. */
    case NotProven;

    /** The library's item count does not add up against the stored count, so a full walk counts it again. */
    case CountDiffers;

    /** The filtered listing holds more than half of the library, so the full walk runs in its place. */
    case MostOfLibrary;

    /**
     * The library counts more items than the filtered walk explains, and every one of them is an
     * item the server created since the last read and has not saved yet, so the library waits for
     * the next run with its stored count and is not walked in full.
     */
    case AwaitsUnsavedItems;

    /**
     * Whether the full walk after it was started by the count check, which is the one full walk a
     * pass that does not sweep may follow with a sweep of that library, when the pass asks for it.
     * Both cases mean the stored count can no longer anchor a filtered walk, so a full walk that saw
     * every item has to settle the library, or the next run walks it in full again.
     */
    public function startedByTheCountCheck(): bool
    {
        return $this === self::CountDiffers || $this === self::MostOfLibrary;
    }
}
