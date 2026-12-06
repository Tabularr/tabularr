<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Files\AppDiskSpace;

/**
 * Why a session could not be started for a visitor who has none yet. While the disk that holds
 * Tabularr's data is full, PHP cannot keep the visitor's session, so the visitor reads a page that
 * says the disk is full and what to do, in place of a 500 that sends them to the log. PHP creates
 * a session's file empty and writes it as the request ends, so a disk with every block used and
 * inodes left lets the start succeed and loses the session after it, which is why a new session
 * is refused by the free space before it starts, see {@see refusesNewSession()}.
 */
final class SessionStartFailure
{
    /** Free space below which the session folder's disk counts as full. */
    public const int FULL_BELOW_BYTES = AppDiskSpace::FULL_BELOW_BYTES;

    /** What a visitor with no session reads while the disk that holds the data folder is full. */
    public const string ADVICE = 'Free some space on the disk that holds the data folder of Tabularr, then load this page again. A person who is signed in already can go on using Tabularr meanwhile.';

    /**
     * Whether a request that brings no session id, `$incomingId` empty, is refused before its
     * session starts because the session folder has less than {@see FULL_BELOW_BYTES} free. A
     * request that brings one goes on, as the page tells a person who is signed in already.
     */
    public static function refusesNewSession(string $incomingId, int|float|false $freeBytes): bool
    {
        return $incomingId === '' && self::diskIsFull('', $freeBytes);
    }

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
