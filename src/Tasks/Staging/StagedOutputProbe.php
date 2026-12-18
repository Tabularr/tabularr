<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\Cast;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * What a staged output holds, read when it is staged: container, duration and tracks.
 *
 * The Changes panel compares it with the original's stored MediaInfo, so it keeps the fields
 * that comparison names and nothing else. It is stored with its entry in `outputs_json`,
 * because the output has no `media_files` row until it is accepted.
 */
final readonly class StagedOutputProbe
{
    /**
     * @param list<StagedProbeTrack> $video
     * @param list<StagedProbeTrack> $audio
     * @param list<StagedProbeTrack> $subtitles
     */
    public function __construct(
        public ?string $container = null,
        public ?float  $durationSeconds = null,
        public array   $video = [],
        public array   $audio = [],
        public array   $subtitles = [],
    ) {}

    public static function fromRecord(MediaInfoRecord $record): self
    {
        return new self(
            container      : $record->general?->format,
            durationSeconds: $record->general?->duration,
            video          : array_values(array_map(
                static fn(MediaInfoVideo $track): StagedProbeTrack => new StagedProbeTrack(
                    format: $track->format,
                    width : $track->width,
                    height: $track->height,
                    hdr   : PictureRangeName::of($track),
                ),
                $record->videoTracks,
            )),
            audio          : array_values(array_map(
                static fn(MediaInfoAudio $track): StagedProbeTrack => new StagedProbeTrack(
                    format  : $track->format,
                    language: $track->languageNormalized ?? $track->language,
                    title   : $track->title,
                    channels: $track->channels,
                    default : $track->default === true,
                    forced  : $track->forced === true,
                    formatProfile: $track->formatProfile,
                ),
                $record->audioTracks,
            )),
            subtitles      : array_values(array_map(
                static fn(MediaInfoText $track): StagedProbeTrack => new StagedProbeTrack(
                    format  : $track->format,
                    language: $track->languageNormalized ?? $track->language,
                    title   : $track->title,
                    default : $track->default === true,
                    forced  : $track->forced === true,
                ),
                $record->textTracks,
            )),
        );
    }

    /** @return array{container: string|null, duration_seconds: float|null, video: list<array<string, mixed>>, audio: list<array<string, mixed>>, subtitles: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'container'        => $this->container,
            'duration_seconds' => $this->durationSeconds,
            'video'            => self::tracksToArray($this->video),
            'audio'            => self::tracksToArray($this->audio),
            'subtitles'        => self::tracksToArray($this->subtitles),
        ];
    }

    /**
     * The probe a stored entry holds, or null when the entry has none.
     *
     * @param mixed $entry
     */
    public static function fromArray(mixed $entry): ?self
    {
        if (!is_array($entry)) {
            return null;
        }

        return new self(
            container      : Cast::toStringOrNull($entry['container'] ?? null),
            durationSeconds: Cast::toFloatOrNull($entry['duration_seconds'] ?? null),
            video          : self::tracksFrom($entry['video'] ?? null),
            audio          : self::tracksFrom($entry['audio'] ?? null),
            subtitles      : self::tracksFrom($entry['subtitles'] ?? null),
        );
    }

    /**
     * @param list<StagedProbeTrack> $tracks
     * @return list<array<string, mixed>>
     */
    private static function tracksToArray(array $tracks): array
    {
        $stored = [];
        foreach ($tracks as $track) {
            $stored[] = $track->toArray();
        }

        return $stored;
    }

    /** @return list<StagedProbeTrack> */
    private static function tracksFrom(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }

        $tracks = [];
        foreach ($list as $entry) {
            if (is_array($entry)) {
                $tracks[] = StagedProbeTrack::fromArray($entry);
            }
        }

        return $tracks;
    }
}
