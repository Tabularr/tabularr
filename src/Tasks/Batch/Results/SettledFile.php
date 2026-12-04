<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * The media_files row a settled path is recorded against, and the result values its row
 * carries in the run's results view.
 */
final readonly class SettledFile
{
    /** @param array<string, mixed> $values Keyed by the task's result column keys, empty for none. */
    public function __construct(
        public int $mediaFileId,
        public array $values = [],
    ) {}
}
