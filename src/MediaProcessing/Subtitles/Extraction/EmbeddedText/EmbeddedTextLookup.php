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
        public bool                  $lasting = false,
    ) {}

    public static function pending(EmbeddedTextKey $key): self
    {
        return new self(EmbeddedTextState::Pending, $key, null, '');
    }

    public static function ready(EmbeddedTextManifest $manifest): self
    {
        return new self(EmbeddedTextState::Ready, $manifest->key, $manifest, '');
    }

    /**
     * `$key` is null when the video could not be read at all. `$lasting` says that the failure is
     * of the video as it is now, as {@see EmbeddedTextCache::LASTING_ATTEMPTS} counts it, so another
     * extraction would end the same way. A drive that did not answer is never one.
     */
    public static function failed(?EmbeddedTextKey $key, string $reason, bool $lasting = false): self
    {
        return new self(EmbeddedTextState::Failed, $key, null, $reason, $lasting);
    }
}
