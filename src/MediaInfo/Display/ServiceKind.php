<?php

declare(strict_types=1);

namespace App\MediaInfo\Display;

use App\MediaProcessing\Formats\VideoContainers;

/**
 * Maps a MediaInfo ServiceKind abbreviation to its expanded label.
 *
 * The database stores space-separated abbreviations, such as "CM HI". This class is the
 * single source of the abbreviation-to-label mapping, and every display of a service_kind
 * value reads it.
 */
final class ServiceKind
{
    /**
     * The abbreviation-to-label map.
     *
     * @var array<string, string>
     */
    public const array MAP = [
        'CM' => 'Complete Main',
        'ME' => 'Music and Effects',
        'VI' => 'Visually Impaired',
        'HI' => 'Hearing Impaired',
        'D'  => 'Dialogue',
        'C'  => 'Commentary',
        'E'  => 'Emergency',
        'VO' => 'Voice Over',
        'TD' => 'Text Decoration',
        'O'  => 'Original',
    ];

    /** The first MediaInfoLib version that reports the Matroska track flags as service kinds. */
    public const string MATROSKA_TRACK_FLAGS_SINCE = '26.05';

    /**
     * Whether a record's service kinds report the track flags, so a missing abbreviation
     * means the flag is off. MediaInfo reports them for the MP4 family, a MOV among it, in every
     * version and for Matroska from 26.05. A record ffprobe wrote, or one with no version, reports none.
     */
    public static function reportsTrackFlags(?string $mediainfoVersion, string $container): bool
    {
        $version = trim((string) $mediainfoVersion);
        if (preg_match('/^\d+\.\d+(?:\.\d+)*$/', $version) !== 1) {
            return false;
        }
        if (VideoContainers::has(VideoContainers::MP4_FAMILY, $container)) {
            return true;
        }

        return version_compare($version, self::MATROSKA_TRACK_FLAGS_SINCE, '>=');
    }

    /**
     * Returns the expanded label for a service kind abbreviation, or the abbreviation
     * itself when it is unknown.
     */
    public static function label(string $abbreviation): string
    {
        return self::MAP[$abbreviation] ?? $abbreviation;
    }

    /**
     * Whether a space-separated MediaInfo ServiceKind value contains an
     * exact service-kind abbreviation.
     */
    public static function contains(?string $serviceKind, string $abbreviation): bool
    {
        if ($serviceKind === null || trim($serviceKind) === '') {
            return false;
        }

        return in_array($abbreviation, preg_split('/\s+/', trim($serviceKind)) ?: [], true);
    }

    /**
     * Splits a stored service-kind value into exact abbreviations.
     *
     * @return list<string>
     */
    public static function splitAbbreviations(?string $serviceKind): array
    {
        if ($serviceKind === null || trim($serviceKind) === '') {
            return [];
        }

        return array_values(array_filter(
            preg_split('/\s+/', trim($serviceKind)) ?: [],
            static fn(string $part): bool => $part !== '',
        ));
    }
}
