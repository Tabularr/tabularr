<?php

declare(strict_types=1);

namespace App\Core\Models;

use App\Core\ScriptTaskApi;

/** Gives a failure the {@see WorkStop} that ended the work, and finds it again. */
#[ScriptTaskApi('A task that goes on after a failed read asks it whether a time limit or a Stop ended that read.')]
final class WorkStops
{
    /**
     * What stopped the work this failure is about, read along its cause chain, or null when the
     * failure has a cause of its own.
     *
     * @param Result<mixed> $failure
     */
    public static function in(Result $failure): ?WorkStop
    {
        for ($result = $failure; $result !== null; $result = $result->getCause()) {
            $reason = $result->getFailureReason();
            if ($result->isFailure() && $reason instanceof WorkStop) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * The failure with the stop that ended the work as its reason, or as it was when none did. A stop
     * of the run is no error, because the person or the time limit asked for it, so its failure is
     * logged at Info.
     *
     * @template T
     * @param Result<T> $failure
     * @return Result<T>
     */
    public static function mark(Result $failure, ?WorkStop $stop): Result
    {
        if ($stop === null) {
            return $failure;
        }

        return ($stop instanceof SkipReason ? $failure->withLogLevel(LogLevel::Info) : $failure)->withFailureReason($stop);
    }
}
