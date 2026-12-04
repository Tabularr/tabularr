<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

/** What one container track carries. */
enum TrackKind: string
{
    case Video = 'video';
    case Audio = 'audio';
    case Subtitles = 'subtitles';
    /** The text track an MP4 keeps its chapter list in, which ffmpeg writes again from the chapters. */
    case Chapters = 'chapters';
    case Data = 'data';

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
