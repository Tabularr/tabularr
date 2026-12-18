<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\Cast;

/**
 * Stores a staged track's raw format and fields used by the Changes panel.
 * Audio profiles distinguish MPEG Audio layers for display. A video track keeps its HDR format
 * as {@see PictureRangeName} names it, and null means it was not read, which a probe stored
 * before the panel compared HDR formats holds, so the panel claims no HDR change for it.
 */
final readonly class StagedProbeTrack
{
    public function __construct(
        public ?string $format = null,
        public ?string $language = null,
        public ?string $title = null,
        public ?int    $channels = null,
        public ?int    $width = null,
        public ?int    $height = null,
        public bool    $default = false,
        public bool    $forced = false,
        public ?string $formatProfile = null,
        public ?string $hdr = null,
    ) {}

    /** @return array{format: string|null, language: string|null, title: string|null, channels: int|null, width: int|null, height: int|null, default: bool, forced: bool, format_profile: string|null, hdr: string|null} */
    public function toArray(): array
    {
        return [
            'format'   => $this->format,
            'language' => $this->language,
            'title'    => $this->title,
            'channels' => $this->channels,
            'width'    => $this->width,
            'height'   => $this->height,
            'default'  => $this->default,
            'forced'   => $this->forced,
            'format_profile' => $this->formatProfile,
            'hdr'      => $this->hdr,
        ];
    }

    /** @param array<mixed> $entry */
    public static function fromArray(array $entry): self
    {
        return new self(
            format  : Cast::toStringOrNull($entry['format'] ?? null),
            language: Cast::toStringOrNull($entry['language'] ?? null),
            title   : Cast::toStringOrNull($entry['title'] ?? null),
            channels: Cast::toIntOrNull($entry['channels'] ?? null),
            width   : Cast::toIntOrNull($entry['width'] ?? null),
            height  : Cast::toIntOrNull($entry['height'] ?? null),
            default : ($entry['default'] ?? false) === true,
            forced  : ($entry['forced'] ?? false) === true,
            formatProfile: Cast::toStringOrNull($entry['format_profile'] ?? null),
            hdr     : Cast::toStringOrNull($entry['hdr'] ?? null),
        );
    }
}
