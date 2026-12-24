<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Pipeline\Services\Mp4Timecode;

/** What one container track carries. */
enum TrackKind: string
{
    case Video = 'video';
    case Audio = 'audio';
    case Subtitles = 'subtitles';
    /** The text track an MP4 keeps its chapter list in, which ffmpeg writes again from the chapters. */
    case Chapters = 'chapters';
    /** The track an MP4 or a MOV keeps the timecode of its first frame in, which {@see Mp4Timecode} has ffmpeg make again. */
    case Timecode = 'timecode';
    case Data = 'data';

    /** Whether ffmpeg writes the track again from something else, so no copy maps it. */
    public function isMadeAgain(): bool
    {
        return $this === self::Chapters || $this === self::Timecode;
    }

    /** The kind for mkvmerge's track type or ffprobe's codec type. */
    public static function fromToolType(string $type): self
    {
        return match ($type) {
            'video' => self::Video,
            'audio' => self::Audio,
            'subtitles', 'subtitle' => self::Subtitles,
            default => self::Data,
        };
    }
}
