<?php

declare(strict_types=1);

namespace App\Web\Http;

/**
 * Why a session could not be started for a visitor who has none yet. While the disk that holds
 * Tabularr's data is full, PHP cannot write the visitor's session file, so the visitor reads a
 * page that says the disk is full and what to do, in place of a 500 that sends them to the log.
 */
final class SessionStartFailure
{
    /** Free space below which the session folder's disk counts as full. */
    public const int FULL_BELOW_BYTES = 1024 * 1024;

    /** What a visitor with no session reads while the disk that holds the data folder is full. */
    public const string ADVICE = 'Free some space on the disk that holds the data folder of Tabularr, then load this page again. A person who is signed in already can go on using Tabularr meanwhile.';

    /**
     * Whether the session could not be started because its disk is full, which PHP's warning in
     * `$why` says, or which `$freeBytes`, the free space of the session folder, shows when PHP said
     * nothing about it. A folder whose free space cannot be read is not taken for full.
     */
    public static function diskIsFull(string $why, int|float|false $freeBytes): bool
    {
        if (str_contains($why, 'No space left on device')) {
            return true;
        }

        return $freeBytes !== false && $freeBytes < self::FULL_BELOW_BYTES;
    }
}
