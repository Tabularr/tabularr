<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What a person is told to do about a folder Tabularr cannot write, chosen by the operating
 * system's reason.
 *
 * A folder on a full disk, or past the disk quota of the account that writes to it, refuses a new
 * file with "No space left on device" or "Disk quota exceeded" while its ownership and permissions
 * are right, so it is told to free some space. Every other reason is about who may write there, and it is told to
 * check ownership and permissions, which the app names rather than diagnoses, because it cannot
 * tell a wrong owner from a read-only mount from this side.
 */
final class FolderWriteAdvice
{
    /** The reasons, in lower case, of a disk or a quota with no room left. */
    private const array NO_ROOM = ['no space left on device', 'disk quota exceeded'];

    private function __construct() {}

    /** Whether the operating system's reason says the folder's disk or quota has no room left. */
    public static function saysNoRoom(string $detail): bool
    {
        $detail = strtolower($detail);
        foreach (self::NO_ROOM as $reason) {
            if (str_contains($detail, $reason)) {
                return true;
            }
        }

        return false;
    }

    /** The step to take about a folder that refused a write for this reason, as a clause after the refusal. */
    public static function forDetail(string $detail): string
    {
        return self::saysNoRoom($detail) ? 'Free some space on the disk that holds it' : 'Check ownership and permissions on it';
    }
}
