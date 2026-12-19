<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;

/**
 * The line a failed system task shows in the task monitor and on the page that started it, which
 * says in Tabularr's words what failed and what a person can do.
 *
 * The system's own message, such as a folder's path and the reason the system gave, is not a
 * sentence a person who has never seen Tabularr understands, so it stays in the run's error, which
 * Run Info shows, and in the log, and this line names only its kind: a full disk, a folder or a
 * file Tabularr could not use, or anything else.
 */
final class FailedRunLine
{
    private function __construct() {}

    /**
     * The line for a failed run, such as "The support export failed, so it wrote no new file. The
     * run's Run Info says why."
     *
     * @param string        $what   what failed, as the line's subject, such as "The support export"
     * @param string        $result what the failure left, after "so", such as "it wrote no new file"
     * @param string        $task   the task's name, which a person runs again once a disk has room
     * @param Result<mixed> $failure
     */
    public static function of(string $what, string $result, string $task, Result $failure): string
    {
        if (ReaderMessage::isDiskFull($failure)) {
            return $what . ' failed, because a disk was full, so ' . $result . '. Free some space, then run ' . $task . ' again.';
        }
        if ($failure->isFileSystemFailure()) {
            return $what . ' failed, because Tabularr could not use a folder or a file it needs, so ' . $result . NameMark::fromStars(". The run's *Run Info* names it.");
        }

        return $what . ' failed, so ' . $result . NameMark::fromStars(". The run's *Run Info* says why.");
    }
}
