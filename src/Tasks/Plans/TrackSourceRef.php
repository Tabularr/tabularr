<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Tasks\TrackEdit\StreamKind;

/**
 * One track of a file as it was when a track edit was planned, kept or not. The worker
 * compares these with the file before it writes, because a plan names only the tracks it
 * keeps and the file may have gained, lost, or exchanged a track since.
 */
final readonly class TrackSourceRef
{
    public function __construct(
        public int $streamOrder,
        public string $uid,
        public StreamKind $kind,
        public string $language,
        public string $title,
        public string $format = '',
        public ?int $channels = null,
    ) {}

    /** @return array{source_stream_order: int, uid: string, stream_kind: string, language: string, title: string, format: string, channels: ?int} */
    public function toArray(): array
    {
        return [
            'source_stream_order' => $this->streamOrder,
            'uid' => $this->uid,
            'stream_kind' => $this->kind->value,
            'language' => $this->language,
            'title' => $this->title,
            'format' => $this->format,
            'channels' => $this->channels,
        ];
    }
}
