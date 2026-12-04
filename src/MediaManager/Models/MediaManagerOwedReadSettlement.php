<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\MediaManager\MediaManagerUnlistedFileReason;

/**
 * What one settling of owed reads did beyond retiring the answered titles.
 *
 * `explained` holds each title retired although its media manager lists not every file, with
 * its unlisted file count per reason. `dropped` holds each title that reached the read limit.
 */
final readonly class MediaManagerOwedReadSettlement
{
    /**
     * @param array<string, array<value-of<MediaManagerUnlistedFileReason>, int>> $explained
     * @param list<string> $dropped
     */
    public function __construct(
        public array $explained = [],
        public array $dropped = [],
    ) {}
}
