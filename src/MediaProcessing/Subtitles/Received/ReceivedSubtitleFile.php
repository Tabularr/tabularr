<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Received;

/** One received subtitle whose bytes are held under the data root. */
final readonly class ReceivedSubtitleFile
{
    public function __construct(
        public string $id,
        public string $sessionKey,
        public string $name,
        public int $size,
        public ?int $mtime,
        public int $createdAt,
    ) {}
}
