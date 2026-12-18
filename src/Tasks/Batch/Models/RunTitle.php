<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

/** One title folder of a run: its path, the first of its files in the run's order, and how many it has. */
final readonly class RunTitle
{
    public function __construct(
        public string $titlePath,
        public string $firstFile,
        public int $files,
    ) {}
}
