<?php

declare(strict_types=1);

namespace App\Core\Models;

/** Whom a failure's message is written for, where its subtype does not say. */
enum MessageAudience: string
{
    /**
     * A database failure whose message is a sentence for a reader. {@see ReaderMessage} shows
     * it as it is, and every other database failure's message stays in the log.
     */
    case Reader = 'reader';
}
