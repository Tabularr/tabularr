<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

/** What a media server said when it was asked to read a title's NFO files. */
enum NfoReadAnswer
{
    /** It took the request. */
    case Asked;

    /** No library of it that holds the title reads NFO files, so it was not asked. */
    case NotRead;

    /**
     * The server reaches the title only through its whole library, so the reader holds one library
     * scan of that library for the end of the ledger, which {@see MediaServerNfoReader::afterLedger()}
     * sends. The title counts as asked only once that request has gone.
     */
    case Held;
}
