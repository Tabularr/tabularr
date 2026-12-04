<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * What a caller knows about a move into the trash that the paths alone do not say. The owed
 * record keeps it, so a move settled after its run ended is recorded as the run would have.
 *
 * `$heldTitlePath` names the title a Delete Title run removes from its media manager only once
 * every file is in the trash. A file held for it goes back if the run ends first. `$jobId` and
 * `$taskKey` name the run a copy belongs to when that is not the run moving it, as a staged
 * output's. `$takenBy` names the file that takes the name of a file moved aside, as an install's
 * output or a restored copy does, so a run that ended before it did puts the file back.
 */
final readonly class TrashRecordHint
{
    public function __construct(
        public string  $role = '',
        public int     $mediaFileId = 0,
        public ?string $originalPath = null,
        public ?string $heldTitlePath = null,
        public int     $jobId = 0,
        public string  $taskKey = '',
        public ?string $takenBy = null,
    ) {}
}
