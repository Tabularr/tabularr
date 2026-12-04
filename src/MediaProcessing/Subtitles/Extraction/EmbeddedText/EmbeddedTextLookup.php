<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

/** The answer {@see EmbeddedTextCache::lookup()} gives for one video. */
final readonly class EmbeddedTextLookup
{
    private function __construct(
        public EmbeddedTextState     $state,
        public ?EmbeddedTextKey      $key,
        public ?EmbeddedTextManifest $manifest,
        public string                $reason,
    ) {}

    public static function pending(EmbeddedTextKey $key): self
    {
        return new self(EmbeddedTextState::Pending, $key, null, '');
    }

    public static function ready(EmbeddedTextManifest $manifest): self
    {
        return new self(EmbeddedTextState::Ready, $manifest->key, $manifest, '');
    }

    /** `$key` is null when the video could not be read at all. */
    public static function failed(?EmbeddedTextKey $key, string $reason): self
    {
        return new self(EmbeddedTextState::Failed, $key, null, $reason);
    }
}
