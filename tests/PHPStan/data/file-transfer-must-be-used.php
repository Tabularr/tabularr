<?php

declare(strict_types=1);

namespace App\Tasks\User;

/**
 * The flagged side: a task that moves a media file with the raw functions.
 *
 * The namespace is a real `App\` one because that is the rule's whole condition. The same
 * code under `Tests\` is not enforced.
 */
class FakeRenamingTask
{
    public function renameInPlace(string $realPath, string $newPath): bool
    {
        return rename($realPath, $newPath); // flagged
    }

    public function backup(string $realPath, string $trashFile): bool
    {
        return copy($realPath, $trashFile); // flagged
    }

    /** The leading backslash reaches the same global function, so it is flagged too. */
    public function fullyQualified(string $from, string $to): bool
    {
        return \rename($from, $to); // flagged
    }

    /**
     * Suppressing the warning does not change what the call does. That is how most of
     * these were written before the engine existed.
     */
    public function suppressed(string $from, string $to): bool
    {
        return @copy($from, $to); // flagged
    }
}
