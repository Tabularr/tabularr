<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Models\Result;
use App\Library\FileUse\FileUseVerdict;

/**
 * What keeps files from trading names: the file that cannot be renamed, why in words a person reads, and
 * the verdict of the file use check when another program has the file open, because the files then all
 * wait for a later run.
 */
final readonly class RingStop
{
    /** @param Result<ProcessOutcome>|null $own What the file that cannot be renamed reports itself, where the task has an answer of its own for it. */
    public function __construct(
        public string $path,
        public string $why,
        public ?FileUseVerdict $inUse = null,
        public ?Result $own = null,
    ) {}
}
