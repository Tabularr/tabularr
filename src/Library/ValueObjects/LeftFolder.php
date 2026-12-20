<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

/** A folder a library scan left, because the run `$jobId` of the task named `$task` takes files from it or puts files into it. */
final readonly class LeftFolder
{
    public function __construct(
        public int $jobId,
        public string $task,
        public string $folder,
    ) {}
}
