<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * MediaInfo records whose main video stream has a given width and height, for the tests of the
 * tasks that read a file's resolution through {@see \App\MediaInfo\VideoResolution}.
 */
final class SizedMediaInfoRecords
{
    /** The width and height a test means by a resolution label, the common frame of each. */
    private const array SIZES = [
        '480p' => [720, 480],
        '576p' => [720, 576],
        '720p' => [1280, 720],
        '1080p' => [1920, 1080],
        '4K' => [3840, 2160],
    ];

    /**
     * `$record` with a video stream of the size `$label` names added in front of its tracks, or
     * with no video stream at all when `$label` is null, so the record holds no width or height.
     */
    public static function withResolution(?string $label, ?MediaInfoRecord $record = null): MediaInfoRecord
    {
        $record ??= new MediaInfoRecord();
        $size = $label === null ? null : (self::SIZES[$label] ?? null);
        $video = $size === null ? [] : [new MediaInfoVideo(streamOrder: 0, format: 'HEVC', width: $size[0], height: $size[1])];

        return self::withVideo($video, $record);
    }

    /** `$record` with a video stream of exactly this size, and this frame rate when one is given. */
    public static function withSize(int $width, int $height, ?float $frameRate = null, ?MediaInfoRecord $record = null): MediaInfoRecord
    {
        return self::withVideo([new MediaInfoVideo(streamOrder: 0, format: 'HEVC', width: $width, height: $height, frameRate: $frameRate)], $record ?? new MediaInfoRecord());
    }

    /** @param list<MediaInfoVideo> $video */
    private static function withVideo(array $video, MediaInfoRecord $record): MediaInfoRecord
    {
        return new MediaInfoRecord($record->general, [...$video, ...$record->videoTracks], $record->audioTracks, $record->textTracks, $record->music);
    }
}
