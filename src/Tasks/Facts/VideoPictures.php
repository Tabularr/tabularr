<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Core\ScriptTaskApi;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\MediaInfo\MainVideoStream;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoResolution;

/**
 * The picture a person watches in a file, as every page of Tabularr reads it: the main video stream,
 * which a cover image attached as a video track never is, and the resolution label of that picture.
 *
 * A script task and the Find tasks read a file's picture through this class, so the rule that tells
 * a cover image from a video and the rule that names a resolution stay one rule each.
 */
#[ScriptTaskApi('The picture a person watches in a file: its main video stream, its resolution, its dynamic range, and their search conditions.')]
final readonly class VideoPictures
{
    /** The dynamic range of a picture with no HDR format. */
    public const string SDR = 'SDR';

    /** The label of a picture under every resolution tier. */
    public const string BELOW_EVERY_TIER = VideoResolution::BELOW_EVERY_TIER;

    /**
     * Every resolution label, highest first, with the label of a picture under every tier last.
     *
     * @var list<string>
     */
    public const array RESOLUTIONS = VideoResolution::LABELS;

    /** The file's main video stream, or null when it has only audio or a cover image. */
    public static function mainStream(MediaInfoRecord $record): ?MediaInfoVideo
    {
        return MainVideoStream::of($record);
    }

    /**
     * The file's picture streams, the video tracks with a size that are no cover image, which a
     * player shows, in the order the record holds them.
     *
     * @return list<MediaInfoVideo>
     */
    public static function pictureStreams(MediaInfoRecord $record): array
    {
        return array_values(array_filter(
            $record->videoTracks,
            static fn(MediaInfoVideo $track): bool => (($track->width ?? 0) > 0 || ($track->height ?? 0) > 0)
                && !MainVideoStream::isCoverImage($track, $record->videoTracks),
        ));
    }

    /** The resolution label of one video track, such as 1080p or 4K, or null when it has no size. */
    public static function resolution(MediaInfoVideo $track): ?string
    {
        return VideoResolution::ofTrack($track);
    }

    /**
     * The dynamic range of one video track by its short name, as the detail panel and file names
     * give it, such as HDR10 or DV HDR10, and SDR for a track with no HDR format.
     */
    public static function dynamicRange(MediaInfoVideo $track): string
    {
        $range = ArrMediaInfoFormatter::videoDynamicRangeType(ArrMediaInfoFormatter::hdrFormatWithCompatibility($track->hdrFormat, $track->hdrFormatCompatibility));

        return $range === '' ? self::SDR : $range;
    }

    /** The lines of a resolution label, such as 2160 for 4K, or null for the label of a picture under every tier. */
    public static function lines(string $resolution): ?int
    {
        return VideoResolution::lines($resolution);
    }

    /** The SQL test that a row of `mediainfo_video_tracks` under `$alias` is a video stream and no cover image. */
    public static function streamSql(string $alias): string
    {
        return MainVideoStream::sqlCondition($alias);
    }

    /** The SQL form of {@see resolution()} over a video track row under `$alias`. */
    public static function resolutionSql(string $alias): string
    {
        return VideoResolution::labelSql($alias . '.width', $alias . '.height', $alias . '.frame_rate');
    }
}
