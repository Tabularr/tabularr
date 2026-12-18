<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * What a running scan's take of the folders waiting scans owe did: the folders it ended, the
 * waiting scans it ended because none was left, how many folders a write touched after its read
 * so they wait for their own scan, and the task key of those scans.
 */
final readonly class OwedFolderTake
{
    /**
     * @param list<string> $folders
     * @param list<int> $endedJobIds
     */
    public function __construct(
        public array $folders,
        public array $endedJobIds,
        public int $askedAgain,
        public string $taskKey,
    ) {}
}
