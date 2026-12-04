<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * Which tracks an integrity decode reads.
 *
 * `V` rather than `v` leaves out attached pictures such as cover art, and the trailing `?`
 * lets a file without audio pass the mapping. No scope maps subtitles, because ffmpeg's
 * progress time stops at the output track that ends first, and a subtitle track often ends
 * minutes before the video. The duration check would then fail a whole file.
 */
enum IntegrityTrackScope: string
{
    case All = 'all';
    case FirstVideoAndAudio = 'first';
    case VideoOnly = 'video';

    /**
     * The ffmpeg output options that select these tracks for a null-muxer decode.
     *
     * @return list<string>
     */
    public function ffmpegArgs(): array
    {
        return match ($this) {
            self::All => ['-map', '0:V?', '-map', '0:a?'],
            self::FirstVideoAndAudio => ['-map', '0:V:0?', '-map', '0:a:0?'],
            self::VideoOnly => ['-map', '0:V?'],
        };
    }
}
