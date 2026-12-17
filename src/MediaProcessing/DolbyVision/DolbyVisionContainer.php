<?php

declare(strict_types=1);

namespace App\MediaProcessing\DolbyVision;

/**
 * The containers whose Dolby Vision video Tabularr rewrites, which are the two that carry Dolby
 * Vision's configuration in a form MediaInfo, FFmpeg, and mkvmerge all read: Matroska, and the
 * MPEG-4 family of MP4, M4V, and MOV. A transport stream such as TS or M2TS written by FFmpeg
 * carries the RPUs without the configuration, and MediaInfo reads no Dolby Vision there, as
 * measured on lab guest 1396.
 */
enum DolbyVisionContainer
{
    case Matroska;
    case Mpeg4;

    /** The container of a file by its extension, or null for one Tabularr does not rewrite. */
    public static function forExtension(string $extension): ?self
    {
        return match (strtolower($extension)) {
            'mkv' => self::Matroska,
            'mp4', 'm4v', 'mov' => self::Mpeg4,
            default => null,
        };
    }
}
