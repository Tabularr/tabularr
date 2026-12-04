<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

/**
 * The files a {@see MediaInfoReadPool} run must leave unread, such as those on a share that
 * stopped answering during the run. The pool hands such a file back as a
 * {@see MediaInfoReadPool::STATUS_HELD} payload rather than reading it.
 */
interface WorkHold
{
    /** A number that changes each time the hold grows, so the pool asks again only then. */
    public function version(): int;

    /**
     * Whether the file at `$filePath` is to be left unread.
     *
     * @phpstan-impure
     */
    public function holds(string $filePath): bool;
}
