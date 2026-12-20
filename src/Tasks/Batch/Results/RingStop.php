<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Library\FileUse\FileUseVerdict;

/**
 * What keeps the files of a ring from trading names: the file that cannot move, why in words a person
 * reads, and the verdict of the file use check when another program has the file open, because the files
 * of the ring then all wait for a later run.
 */
final readonly class RingStop
{
    public function __construct(
        public string $path,
        public string $why,
        public ?FileUseVerdict $inUse = null,
    ) {}
}
