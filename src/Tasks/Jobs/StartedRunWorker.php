<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Process\ProcessIdentity;

/** A run whose worker started, with that worker and when the run last wrote its row. */
final readonly class StartedRunWorker
{
    public function __construct(
        public int $jobId,
        public ProcessIdentity $worker,
        public string $updatedAt,
    ) {}
}
