<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Formats\VideoContainers;

/**
 * A container whose subtitle tracks can be rewritten in place.
 *
 * Matroska goes through mkvmerge and the MP4 family through ffmpeg. Every other container
 * is refused, because ffmpeg cannot carry its text subtitles through a stream copy.
 */
enum ContainerFormat: string
{
    case Matroska = 'matroska';
    case Mp4 = 'mp4';

    /**
     * Every extension {@see fromExtension()} accepts. A video task lists these as its
     * default extensions, so a Task Picker run never selects a file it must fail.
     *
     * @var list<string>
     */
    public const array EXTENSIONS = VideoContainers::REWRITE_TRACKS;

    /** The format for a file extension, or null when the container cannot be rewritten. */
    public static function fromExtension(string $extension): ?self
    {
        return match (true) {
            strtolower($extension) === 'mkv' => self::Matroska,
            VideoContainers::has(VideoContainers::MP4_FAMILY, $extension) => self::Mp4,
            default => null,
        };
    }

    /** The ffmpeg muxer for an extension of this format, or null for Matroska. */
    public function ffmpegMuxer(string $extension): ?string
    {
        if ($this === self::Matroska) {
            return null;
        }

        return strtolower($extension) === 'mov' ? 'mov' : 'mp4';
    }
}
