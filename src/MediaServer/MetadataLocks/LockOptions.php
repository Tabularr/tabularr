<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** What a lock run was asked. */
final readonly class LockOptions
{
    /**
     * @param list<LockField> $fields
     * @param bool $parents Whether seasons and the series are locked with their episodes.
     * @param int|null $jobId The run, null for one the command line started.
     */
    public function __construct(
        public array $fields,
        public bool $parents,
        public bool $skipWrong,
        public bool $dryRun,
        public ?int $jobId,
    ) {}
}
