<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\DolbyVision\DolbyVisionStream;

/**
 * The HDR format of one video track as the Changes panel names it, such as
 * "Dolby Vision profile 8.1", "HDR10", "HLG", or "SDR".
 *
 * Dolby Vision is named by its profile alone, because a fast MediaInfo read gives Dolby Vision
 * without the HDR10 fallback that the detailed read of a staged output adds, so naming the
 * fallback would show a change no task made. A track with no HDR format is named by its
 * transfer characteristics, because MediaInfo names no HDR format for most HLG video, and a
 * track with neither is SDR.
 */
final class PictureRangeName
{
    /** The short names of a dynamic range that people write another way. */
    private const array NAMES = ['HDR10Plus' => 'HDR10+'];

    public static function of(MediaInfoVideo $track): string
    {
        $dolbyVision = DolbyVisionStream::fromVideoTracks([$track]);
        if ($dolbyVision !== null) {
            return 'Dolby Vision profile ' . $dolbyVision->profileName();
        }

        $range = ArrMediaInfoFormatter::videoDynamicRangeType(
            ArrMediaInfoFormatter::hdrFormatWithCompatibility($track->hdrFormat, $track->hdrFormatCompatibility),
        );
        if ($range === '') {
            $range = ArrMediaInfoFormatter::videoDynamicRangeType($track->transferCharacteristics);
        }

        if ($range === '') {
            return 'SDR';
        }

        // A Dolby Vision format whose profile MediaInfo did not give is named without one.
        return str_starts_with($range, 'DV') ? 'Dolby Vision' : (self::NAMES[$range] ?? $range);
    }
}
