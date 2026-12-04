<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * The size and modification time that date a subtitle source.
 *
 * An external source is dated by its subtitle file and an embedded one by its video. A task
 * refuses an entry whose fingerprint changed since the preview the user approved.
 */
final readonly class SourceFingerprint
{
    public function __construct(
        public int $size,
        public int $mtime,
    ) {}

    public function equals(self $other): bool
    {
        return $this->size === $other->size && $this->mtime === $other->mtime;
    }
}
