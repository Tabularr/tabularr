<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Why a read of an answer failed, where a caller acts on the cause rather than on the message.
 *
 * A Result carries it as its failure reason.
 */
enum TransferFailure: string
{
    /**
     * The server was connected to, and its whole answer did not arrive within the time the read
     * was given, so asking again for the same answer takes as long again.
     */
    case TimeLimit = 'time_limit';
}
