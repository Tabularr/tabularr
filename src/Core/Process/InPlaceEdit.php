<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\AppDataRoot;
use Closure;

/**
 * Says to every process of this install that a run writes into a person's own file where it stands
 * now, and puts it back as it was when that fails.
 *
 * Who stops a task worker ends it two seconds after asking, and a worker that is ended in the middle
 * of putting a file back leaves the file damaged. On a slow share, a file with large attachments takes
 * longer than that. The worker therefore holds a shared advisory `flock()` on a file in the runtime
 * directory, and {@see \App\Tasks\Execution\TaskLifecycleService} and the Windows service's stop
 * script give a worker more time while one is held. The operating system releases the lock when its
 * holder ends, so nobody waits for a worker that is gone. Where the file system of the data root
 * keeps no locks, a worker is given the two seconds, as without this class.
 */
final class InPlaceEdit
{
    private function __construct() {}

    /**
     * Runs `$work`, which edits a file where it stands, while a stop is told to give it time.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function during(Closure $work): mixed
    {
        $handle = @fopen(self::path(), 'c');
        if ($handle === false) {
            return $work();
        }
        try {
            // The askers hold the lock for microseconds, so this waits for no longer.
            @flock($handle, LOCK_SH);

            return $work();
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Whether a run of this install edits a file where it stands now. */
    public static function isUnderWay(): bool
    {
        $handle = @fopen(self::path(), 'r');
        if ($handle === false) {
            return false;
        }
        try {
            $free = @flock($handle, LOCK_EX | LOCK_NB, $heldByAnother);
            if ($free) {
                @flock($handle, LOCK_UN);
            }

            return !$free && $heldByAnother === 1;
        } finally {
            fclose($handle);
        }
    }

    private static function path(): string
    {
        return AppDataRoot::runtimeDir() . '/' . AppDataRoot::IN_PLACE_EDIT_LOCK;
    }
}
