<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Core\Utils\Cast;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaTable\Fields\MediaFieldColumns;

/**
 * Tells a file's video streams from the cover images stored beside them as video tracks, which is
 * the one rule every reader of a file's video follows, so the Video section's columns, filters, and
 * styles and {@see VideoResolution} all read the picture a person watches.
 *
 * A cover image is a track MediaInfo reads from a Matroska attachment, whose MIME type is an image
 * type whatever format it reports, because MediaInfo has given HEVC as the format of a PNG cover
 * attached to an HEVC file. A track in a still-image format, which {@see StillImageFormat} names, is
 * a cover image only when it holds a single frame, when another video track of the file is in a
 * video format, or when another holds more frames than it does, so a file whose only video is Motion
 * JPEG, such as an old camera AVI, is read as video with its own resolution, and a poster beside an
 * HEVC video is a cover image even when MediaInfo reported no frame count for either. A frame count
 * MediaInfo did not report counts as none.
 */
final class MainVideoStream
{
    /** The MIME type a Matroska attachment read as a video track carries, among a track's extra fields. */
    private const string MIME_TYPE_FIELD = 'MIMETYPE';

    /**
     * The alias {@see sqlCondition()} gives the file's other video tracks, which no caller uses, and by
     * which {@see \App\Web\Query\KeptFolderViews} tells that read of the same file's tracks apart.
     */
    public const string OTHER_TRACK_ALIAS = '_main_video_other';

    /** The table whose rows {@see sqlCondition()} tests. */
    private const string VIDEO_TABLE = 'mediainfo_video_tracks';

    /**
     * Whether `$track` is a cover image among the file's video tracks `$videoTracks`, which may
     * hold `$track` itself.
     *
     * @param array<int, MediaInfoVideo> $videoTracks
     */
    public static function isCoverImage(MediaInfoVideo $track, array $videoTracks): bool
    {
        if (str_starts_with(strtolower(trim(Cast::toString($track->extra[self::MIME_TYPE_FIELD] ?? ''))), 'image')) {
            return true;
        }
        if (!StillImageFormat::isImage($track->format ?? '')) {
            return false;
        }
        $frames = $track->frameCount ?? 0;

        return $frames === 1
            || array_any($videoTracks, static fn(MediaInfoVideo $other): bool => $other !== $track
                && (!StillImageFormat::isImage($other->format ?? '') || ($other->frameCount ?? 0) > $frames));
    }

    /**
     * The file's main video stream: the first track in stream order that is no cover image and
     * has a size, or null when the file has none.
     */
    /**
     * The file's video tracks that hold a picture a person watches: each with a picture size that is
     * not a cover image.
     *
     * @return list<MediaInfoVideo>
     */
    public static function pictureStreams(MediaInfoRecord $record): array
    {
        return array_values(array_filter(
            $record->videoTracks,
            static fn(MediaInfoVideo $track): bool => (($track->width ?? 0) > 0 || ($track->height ?? 0) > 0)
                && !self::isCoverImage($track, $record->videoTracks),
        ));
    }

    public static function of(MediaInfoRecord $record): ?MediaInfoVideo
    {
        $tracks = $record->videoTracks;
        usort($tracks, static fn(MediaInfoVideo $a, MediaInfoVideo $b): int => ($a->streamOrder ?? PHP_INT_MAX) <=> ($b->streamOrder ?? PHP_INT_MAX));
        foreach ($tracks as $track) {
            if (!self::isCoverImage($track, $record->videoTracks) && (($track->width ?? 0) > 0 || ($track->height ?? 0) > 0)) {
                return $track;
            }
        }

        return null;
    }

    /**
     * The SQL test that a row of `mediainfo_video_tracks` under `$alias` is a video stream and no
     * cover image, the form of {@see isCoverImage()} turned around, which reads the file's other
     * video tracks through the row's `id` and `media_file_id`. A row with no format and no extra
     * fields is a video stream. The extra fields are matched as stored text, so a JSON document that
     * cannot be read never fails the statement. The format, extra field, and frame count columns are
     * named by {@see MediaFieldColumns}, so a renamed column needs no change here.
     */
    public static function sqlCondition(string $alias): string
    {
        $format = MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'format', $alias);
        $extra = MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'extra', $alias);
        $frames = 'COALESCE(' . MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'frame_count', $alias) . ', 0)';
        $other = self::OTHER_TRACK_ALIAS;
        $otherFrames = 'COALESCE(' . MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'frame_count', $other) . ', 0)';
        $otherFormat = MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'format', $other);
        $moreFrames = 'EXISTS (SELECT 1 FROM ' . self::VIDEO_TABLE . " {$other} WHERE {$other}.media_file_id = {$alias}.media_file_id"
            . " AND {$other}.id <> {$alias}.id AND (NOT " . StillImageFormat::sqlCondition("COALESCE({$otherFormat}, '')") . " OR {$otherFrames} > {$frames}))";

        return "NOT (COALESCE({$extra}, '') LIKE '%\"" . self::MIME_TYPE_FIELD . "\":\"image%'"
            . ' OR (' . StillImageFormat::sqlCondition("COALESCE({$format}, '')") . " AND ({$frames} = 1 OR {$moreFrames})))";
    }
}
