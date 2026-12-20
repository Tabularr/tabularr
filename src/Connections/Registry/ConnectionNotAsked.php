<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/**
 * The failure reason of a title or a file that a run did not ask a connection about, because the
 * connection did not answer earlier in the run or the connection monitor holds it unavailable.
 * The run's closing line names the connection, so such a file is no problem of its own.
 */
enum ConnectionNotAsked
{
    case NotAsked;

    /**
     * Whether a connection the run could not read is why this failed: the request was not sent, or
     * it reached nothing or met a refused credential. An error the service answered for one title
     * is that title's, as {@see ConnectionRunWatch} keeps them apart.
     *
     * @param Result<mixed> $failure
     */
    public static function isWhy(Result $failure): bool
    {
        for ($at = $failure; $at !== null; $at = $at->getCause()) {
            if ($at->getFailureReason() === self::NotAsked) {
                return true;
            }
        }
        $kind = ConnectionFailure::of($failure);

        return $kind !== null && (!$kind->answered() || $kind === ConnectionFailure::CredentialRefused);
    }
}
