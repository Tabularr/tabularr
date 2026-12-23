<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

/** What {@see MovIndexFile::write()} changed in a file, which {@see MovIndexFile::undo()} takes back. */
final readonly class MovIndexChange
{
    /**
     * @param string $index the index as it was
     * @param int $at where the index starts
     * @param int $end where it ended
     * @param int $size how large the file was
     * @param int $by how far the bytes after the index moved
     * @param ?string $problem why the file could not be changed and is as it was, or null when it was changed
     */
    public function __construct(
        public string $index,
        public int $at,
        public int $end,
        public int $size,
        public int $by,
        public ?string $problem = null,
    ) {}
}
