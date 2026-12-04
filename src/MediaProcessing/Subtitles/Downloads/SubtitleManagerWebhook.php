<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * The webhook a subtitle manager holds: its address, and whether it is on.
 */
final readonly class SubtitleManagerWebhook
{
    public function __construct(
        public string $url,
        public bool $enabled,
    ) {}

    /** The address the service calls, or '' when the webhook is off and calls nothing. */
    public function calledUrl(): string
    {
        return $this->enabled ? $this->url : '';
    }
}
