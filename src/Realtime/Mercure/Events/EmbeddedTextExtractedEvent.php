<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Published on {@see \App\Realtime\Mercure\MercureTopics::embeddedText()} when a video's
 * embedded text extraction ends, so a page showing a pending track reads it again.
 *
 * `state` is `ready` or `failed`, and `reason` says why a failed one failed.
 */
final readonly class EmbeddedTextExtractedEvent implements MercureEvent
{
    private function __construct(
        private int    $mediaFileId,
        private string $state,
        private string $reason,
        private string $cacheKey,
    ) {}

    public static function ready(int $mediaFileId, string $cacheKey): self
    {
        return new self($mediaFileId, 'ready', '', $cacheKey);
    }

    public static function failed(int $mediaFileId, string $reason, string $cacheKey): self
    {
        return new self($mediaFileId, 'failed', $reason, $cacheKey);
    }

    public function eventType(): string
    {
        return MercureEvents::EMBEDDED_TEXT_EXTRACTED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version'       => 1,
            'event_type'    => MercureEvents::EMBEDDED_TEXT_EXTRACTED,
            'media_file_id' => $this->mediaFileId,
            'state'         => $this->state,
            'reason'        => $this->reason,
            'cache_key'     => $this->cacheKey,
        ];
    }
}
