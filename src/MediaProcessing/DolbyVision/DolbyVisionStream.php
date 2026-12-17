<?php

declare(strict_types=1);

namespace App\MediaProcessing\DolbyVision;

use App\MediaInfo\Models\MediaInfoVideo;

/**
 * The Dolby Vision video of one file, as MediaInfo reads it.
 *
 * MediaInfo names every HDR format a track carries in one list, such as
 * `Dolby Vision / SMPTE ST 2086`, and gives each format's profile, settings, and compatibility at
 * the same place in their own lists, so the Dolby Vision entry is read from the place
 * `Dolby Vision` holds. The profile is the number at the end of the codec string, `dvhe.07` for an
 * HEVC profile 7 and `dav1.10` for an AV1 profile 10. The compatibility names the picture under the
 * Dolby Vision data that a player without Dolby Vision shows: HDR10, SDR, or HLG, and `Blu-ray` for
 * profile 7, whose base layer is the HDR10 picture of a UHD Blu-ray. Profile 5 names none, because
 * its picture is in a color space only a Dolby Vision player decodes.
 *
 * A profile 7 file may hold its enhancement layer in the same video track as the base layer, which
 * MakeMKV and dovi_tool write, or in a second video track of its own. In the second case MediaInfo
 * reads Dolby Vision only in the second track, and the base layer is the HEVC track before it,
 * which {@see self::$baseVideoIndex} names.
 */
final readonly class DolbyVisionStream
{
    /** The base layer's own pictures under each compatibility MediaInfo names. */
    private const array PICTURES = ['HDR10' => 'HDR10', 'Blu-ray' => 'HDR10', 'SDR' => 'SDR', 'HLG' => 'HLG'];

    /**
     * @param int $profile The Dolby Vision profile number, such as 5, 7, 8, or 10.
     * @param string $codec MediaInfo's video format, `HEVC`, `AV1`, or `AVC`.
     * @param string $layers MediaInfo's settings of the Dolby Vision entry, such as `BL+RPU` or `BL+EL+RPU`.
     * @param string $compatibility MediaInfo's compatibility of the Dolby Vision entry, or empty when it names none.
     * @param int $videoIndex Which video track holds the Dolby Vision data, counted from 0 among the video tracks.
     * @param int|null $trackId MediaInfo's ID of that track, its track number in an MKV.
     * @param int|null $baseVideoIndex The video track of the base layer when the enhancement layer is a track of its own, else null.
     * @param int|null $baseTrackId MediaInfo's ID of that base layer track.
     * @param int|null $frameCount The frames of the picture, read from the base layer's track.
     */
    public function __construct(
        public int $profile,
        public string $codec,
        public string $layers,
        public string $compatibility,
        public int $videoIndex,
        public ?int $trackId = null,
        public ?int $baseVideoIndex = null,
        public ?int $baseTrackId = null,
        public ?int $frameCount = null,
    ) {}

    /**
     * The Dolby Vision video among the file's video tracks, or null when none carries Dolby Vision.
     *
     * @param list<MediaInfoVideo> $videoTracks
     */
    public static function fromVideoTracks(array $videoTracks): ?self
    {
        foreach ($videoTracks as $index => $track) {
            $formats = self::entries($track->hdrFormat);
            $at = array_search('Dolby Vision', $formats, true);
            if ($at === false) {
                continue;
            }
            $profileCode = self::entries($track->hdrFormatProfile)[$at] ?? '';
            if (preg_match('/\.(\d{1,2})$/', $profileCode, $match) !== 1) {
                continue;
            }
            $layers = self::entries($track->hdrFormatSettings)[$at] ?? '';
            $base = self::separateBaseLayer($videoTracks, $index, $layers);

            return new self(
                profile: (int) $match[1],
                codec: (string) $track->format,
                layers: $layers,
                compatibility: self::entries($track->hdrFormatCompatibility)[$at] ?? '',
                videoIndex: $index,
                trackId: $track->trackId,
                baseVideoIndex: $base,
                baseTrackId: $base === null ? null : $videoTracks[$base]->trackId,
                frameCount: $base === null ? $track->frameCount : $videoTracks[$base]->frameCount,
            );
        }

        return null;
    }

    /** Whether the Dolby Vision data includes an enhancement layer, as profile 7's does. */
    public function hasEnhancementLayer(): bool
    {
        return str_contains($this->layers, 'EL');
    }

    /** Whether the enhancement layer is a video track of its own beside the base layer's. */
    public function isTwoTracks(): bool
    {
        return $this->baseVideoIndex !== null;
    }

    /**
     * The picture a player without Dolby Vision shows, `HDR10`, `SDR`, or `HLG`, or null when the
     * file has no such picture, as profile 5 has none, and the colors are wrong without the
     * Dolby Vision data.
     */
    public function pictureUnderneath(): ?string
    {
        return self::PICTURES[$this->compatibility] ?? null;
    }

    /**
     * The profile as people write it, with the compatibility after the point where the profile
     * has one: `7`, `8.1` for HDR10, `8.2` for SDR, `8.4` for HLG, `10.1`, and `5`.
     */
    public function profileName(): string
    {
        if ($this->profile !== 8 && $this->profile !== 10) {
            return (string) $this->profile;
        }

        return match ($this->compatibility) {
            'HDR10' => $this->profile . '.1',
            'SDR'   => $this->profile . '.2',
            'HLG'   => $this->profile . '.4',
            default => $this->profile . '.0',
        };
    }

    /** The video track that holds the picture, the base layer's when the enhancement layer is a track of its own. */
    public function pictureVideoIndex(): int
    {
        return $this->baseVideoIndex ?? $this->videoIndex;
    }

    /**
     * One MediaInfo list as its entries, which it separates with ` / `.
     *
     * @return list<string>
     */
    private static function entries(?string $value): array
    {
        return $value === null || $value === '' ? [] : array_map(trim(...), explode('/', $value));
    }

    /**
     * The base layer's video track when the Dolby Vision track at `$index` is an enhancement layer
     * in a track of its own: an HEVC track before it that carries no Dolby Vision.
     *
     * @param list<MediaInfoVideo> $videoTracks
     */
    private static function separateBaseLayer(array $videoTracks, int $index, string $layers): ?int
    {
        if (!str_contains($layers, 'EL')) {
            return null;
        }
        for ($i = $index - 1; $i >= 0; $i--) {
            $track = $videoTracks[$i];
            if ($track->format === 'HEVC' && !in_array('Dolby Vision', self::entries($track->hdrFormat), true)) {
                return $i;
            }
        }

        return null;
    }
}
