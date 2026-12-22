<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/**
 * What a task that removes tracks puts in their place, which a task declares beside removesTracks
 * when its run takes subtitle tracks out to put SRT where they were. Run Task then labels the task
 * Replaces Tracks rather than Removes Tracks, with the tooltip of the case, which leads with what
 * the run takes out and what it puts in its place. See docs/TASK_ENGINE.md "Task labels".
 */
enum TrackReplacement: string
{
    /** ASS subtitle tracks become SRT tracks in the same places. */
    case AssWithSrtTracks = 'ass-srt-tracks';

    /** VTT subtitle tracks become SRT tracks in the same places. */
    case VttWithSrtTracks = 'vtt-srt-tracks';

    /** Image-based subtitle tracks become SRT tracks in the same places. */
    case ImageBasedWithSrtTracks = 'image-based-srt-tracks';

    /** Image-based subtitle tracks leave the video, and SRT files beside it take their place. */
    case ImageBasedWithSrtFiles = 'image-based-srt-files';

    /** The tooltip of the Replaces Tracks label. */
    public function description(): string
    {
        return match ($this) {
            self::AssWithSrtTracks        => 'Takes the ASS subtitle tracks it converts out of the video, puts SRT tracks in their place, and keeps the original video in the trash.',
            self::VttWithSrtTracks        => 'Takes the VTT subtitle tracks it converts out of the video, puts SRT tracks in their place, and keeps the original video in the trash.',
            self::ImageBasedWithSrtTracks => 'Takes the image-based subtitle tracks it reads out of the video, puts SRT tracks in their place, and keeps the original video in the trash.',
            self::ImageBasedWithSrtFiles  => 'Takes the image-based subtitle tracks it reads out of the video, puts SRT files beside the video in their place, and keeps the original video in the trash.',
        };
    }
}
