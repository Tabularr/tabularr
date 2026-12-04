<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * Short names for a track's format, as the detail panel's chips and count tables show them.
 *
 * Video reads as codec and resolution tier, such as `HEVC 1080p`. Audio uses the spellings
 * Sonarr and Radarr put in a filename, such as `EAC3` or `TrueHD Atmos`. Subtitles use the
 * file type a reader knows, such as `SRT`, `ASS` or `PGS`.
 */
final class MediaTrackLabels
{
    /** MediaInfo video formats whose everyday name differs from the raw one. */
    private const array VIDEO_CODECS = [
        'MPEG-4 VISUAL' => 'MPEG-4',
        'MPEG VIDEO' => 'MPEG-2',
        'VC-1' => 'VC-1',
        'AVC' => 'AVC',
        'HEVC' => 'HEVC',
        'AV1' => 'AV1',
        'VP8' => 'VP8',
        'VP9' => 'VP9',
    ];

    /** Subtitle codec ids, which name the format more reliably than `format` does. */
    private const array SUBTITLE_CODEC_IDS = [
        'S_TEXT/UTF8' => 'SRT',
        'S_TEXT/ASCII' => 'SRT',
        'S_TEXT/ASS' => 'ASS',
        'S_TEXT/SSA' => 'SSA',
        'S_TEXT/WEBVTT' => 'WebVTT',
        'S_HDMV/PGS' => 'PGS',
        'S_HDMV/TEXTST' => 'TextST',
        'S_VOBSUB' => 'VobSub',
        'S_DVBSUB' => 'DVB',
        'TX3G' => 'TX3G',
    ];

    /** Subtitle `format` values, for a track whose codec id is absent or unknown. */
    private const array SUBTITLE_FORMATS = [
        'UTF-8' => 'SRT',
        'SUBRIP' => 'SRT',
        'ASS' => 'ASS',
        'SSA' => 'SSA',
        'PGS' => 'PGS',
        'VOBSUB' => 'VobSub',
        'DVB SUBTITLE' => 'DVB',
        'TIMED TEXT' => 'TX3G',
        'S_TEXT/WEBVTT' => 'WebVTT',
        'EIA-608' => 'EIA-608',
    ];

    /** The codec name alone, such as `HEVC`, or '' when the format is unknown. */
    public static function videoCodec(?string $format): string
    {
        $format = trim((string) $format);

        return self::VIDEO_CODECS[strtoupper($format)] ?? (string) MediaInfoDisplayLabels::label(MediaInfoDisplayLabels::KIND_VIDEO, $format);
    }

    /** Codec and resolution tier, such as `HEVC 1080p`, with either half left out when unknown. */
    public static function video(?string $format, ?int $width, ?int $height): string
    {
        $tier = ($width ?? 0) > 0 && ($height ?? 0) > 0
            ? MediaColumnReferenceCatalog::resolveResolutionLabel((int) $width, (int) $height)
            : '';

        return trim(self::videoCodec($format) . ' ' . $tier);
    }

    /** The filename spelling of an audio format, such as `EAC3`, `DTS-HD MA` or `AAC`. */
    public static function audio(
        ?string $format,
        ?string $profile = null,
        ?string $codecId = null,
        ?string $additionalFeatures = null,
        ?string $commercial = null,
    ): string {
        return ArrMediaInfoFormatter::audioCodec($format, $profile, $codecId, $additionalFeatures, $commercial);
    }

    /** The file type of a subtitle track, such as `SRT` or `PGS`, from its codec id first. */
    public static function subtitle(?string $format, ?string $codecId = null): string
    {
        $byCodec = self::SUBTITLE_CODEC_IDS[strtoupper(trim((string) $codecId))] ?? null;
        if ($byCodec !== null) {
            return $byCodec;
        }
        $format = trim((string) $format);

        return self::SUBTITLE_FORMATS[strtoupper($format)] ?? $format;
    }

    /**
     * The non-empty labels once each, in first-seen order.
     *
     * @param list<string> $labels
     * @return list<string>
     */
    public static function distinct(array $labels): array
    {
        $seen = [];
        foreach ($labels as $label) {
            if ($label !== '') {
                $seen[$label] = true;
            }
        }

        return array_map(strval(...), array_keys($seen));
    }
}
