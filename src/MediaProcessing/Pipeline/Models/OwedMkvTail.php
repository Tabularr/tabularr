<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * The bytes a failed edit left after the end of an MKV, which is as it was before them, because the disk refused to
 * cut them off while it was full.
 */
final readonly class OwedMkvTail
{
    /** The most bytes that are owed. A disk keeps up to one of its blocks, and what is longer is something else. */
    public const int MOST_BYTES = 1024 * 1024;

    /**
     * @param string $video The path of the file.
     * @param int<0, max> $cutAt The size the file had before the edit.
     * @param int $modifiedAt The modified time of the file with the bytes.
     * @param string $tail The bytes after `$cutAt`.
     * @param array<int, string> $content What stands at some places of the picture and sound, by the place, which the file is known by.
     */
    public function __construct(
        public string $video,
        public int $cutAt,
        public int $modifiedAt,
        public string $tail,
        public array $content,
    ) {}

    /** The size of the file with the bytes. */
    public function size(): int
    {
        return $this->cutAt + strlen($this->tail);
    }
}
