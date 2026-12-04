<?php

declare(strict_types=1);

namespace App\MediaInfo;

/**
 * Names the still-image formats that MediaInfo, mkvmerge and FFprobe report as video tracks.
 *
 * It classifies by format name, never by frame count. V_QUICKTIME and every other motion
 * codec stay video.
 */
final class StillImageFormat
{
    /** @var list<string> */
    private const array FORMATS = [
        'JPEG', 'MJPEG', 'V_MJPEG', 'PNG', 'V_PNG', 'GIF', 'BMP', 'WEBP',
        '0X4D4A5047 "MJPG"', '0X4D504E47 "MPNG"',
    ];

    public static function isImage(string $format): bool
    {
        return in_array(strtoupper(trim($format)), self::FORMATS, true);
    }

    /**
     * The SQL form of {@see isImage()} over a format column, which a NULL fails as an empty
     * format does. It strips the characters PHP's `trim()` strips and uppercases ASCII alone,
     * as `strtoupper()` does.
     */
    public static function sqlCondition(string $column): string
    {
        $formats = implode(', ', array_map(static fn(string $format): string => "'" . $format . "'", self::FORMATS));

        return "UPPER(TRIM({$column}, ' ' || char(9) || char(10) || char(11) || char(13) || char(0))) IN ({$formats})";
    }
}
