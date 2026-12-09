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
 * A cover image is a track whose format is a still-image format, which {@see StillImageFormat}
 * names, or a track MediaInfo reads from a Matroska attachment, whose MIME type is an image type
 * whatever format it reports. MediaInfo has given HEVC as the format of a PNG cover attached to an
 * HEVC file, so the format alone does not find every cover.
 */
final class MainVideoStream
{
    /** The MIME type a Matroska attachment read as a video track carries, among a track's extra fields. */
    private const string MIME_TYPE_FIELD = 'MIMETYPE';

    /** The table whose rows {@see sqlCondition()} tests. */
    private const string VIDEO_TABLE = 'mediainfo_video_tracks';

    public static function isCoverImage(MediaInfoVideo $track): bool
    {
        return StillImageFormat::isImage($track->format ?? '')
            || str_starts_with(strtolower(trim(Cast::toString($track->extra[self::MIME_TYPE_FIELD] ?? ''))), 'image');
    }

    /**
     * The file's main video stream: the first track in stream order that is no cover image and
     * has a size, or null when the file has none.
     */
    public static function of(MediaInfoRecord $record): ?MediaInfoVideo
    {
        $tracks = $record->videoTracks;
        usort($tracks, static fn(MediaInfoVideo $a, MediaInfoVideo $b): int => ($a->streamOrder ?? PHP_INT_MAX) <=> ($b->streamOrder ?? PHP_INT_MAX));
        foreach ($tracks as $track) {
            if (!self::isCoverImage($track) && (($track->width ?? 0) > 0 || ($track->height ?? 0) > 0)) {
                return $track;
            }
        }

        return null;
    }

    /**
     * The SQL test that a row of `mediainfo_video_tracks` under `$alias` is a video stream and no
     * cover image, the form of {@see isCoverImage()} turned around. A row with no format and no
     * extra fields is a video stream. The extra fields are matched as stored text, so a JSON
     * document that cannot be read never fails the statement. Both columns are named by
     * {@see MediaFieldColumns}, so a renamed column needs no change here.
     */
    public static function sqlCondition(string $alias): string
    {
        $format = MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'format', $alias);
        $extra = MediaFieldColumns::valueSql(self::VIDEO_TABLE, 'extra', $alias);

        return 'NOT (' . StillImageFormat::sqlCondition("COALESCE({$format}, '')")
            . " OR COALESCE({$extra}, '') LIKE '%\"" . self::MIME_TYPE_FIELD . "\":\"image%')";
    }
}
