<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * Immutable source metadata for one media stream.
 */
final readonly class TrackSnapshot
{
    /**
     * The trailing nullable fields feed the recipe title-template tokens through
     * {@see \App\Tasks\TrackEdit\Compiler\TrackTitleTransformer}. They default to null, so
     * a caller that needs only the identity and the flags stays unchanged.
     *
     * @param array<string, TrackFlagState> $flags
     */
    public function __construct(
        public ?string $uid,
        public StreamKind $streamKind,
        public int $streamOrder,
        public int $streamKindOrder,
        public string $language,
        public string $rawLanguage,
        public string $title,
        public string $format,
        public ?int $channels,
        public string $channelLayout,
        public string $serviceKind,
        public array $flags,
        public ?string $formatCommercial = null,
        public ?int $bitRate = null,
        public ?int $samplingRate = null,
        public ?int $bitDepth = null,
        public ?int $height = null,
        public ?string $hdrFormat = null,
        public ?string $formatProfile = null,
        public ?int $cueCount = null,
        public ?float $duration = null,
        public ?string $codecId = null,
        public ?int $width = null,
        public ?float $frameRate = null,
    ) {}

    /** The whole language tag, region and script included. `$language` holds the language alone. */
    public function languageTag(): string
    {
        return trim($this->rawLanguage) === '' ? $this->language : $this->rawLanguage;
    }

    /**
     * The same track with other flags.
     *
     * @param array<string, TrackFlagState> $flags
     */
    public function withFlags(array $flags): self
    {
        return clone($this, ['flags' => $flags]);
    }

    public function flag(string $name): TrackFlagState
    {
        return $this->flags[$name] ?? TrackFlagState::Unknown;
    }
}
