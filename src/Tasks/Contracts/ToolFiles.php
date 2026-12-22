<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Core\Files\FileExtension;

/**
 * The `toolsFor` keys several tasks share, each naming the files a tool is for.
 *
 * A key completes the sentence "<files> needs mkvmerge" on the task's manual page, so it is a
 * noun phrase with a capital letter and no full stop.
 */
final class ToolFiles
{
    public const string MKV = 'An MKV';

    public const string OTHER_FILE = 'Any other file';

    public const string MP4_M4V_MOV = 'An MP4, M4V, or MOV';

    public const string WEBVTT_IN_MKV = 'A WebVTT track in an MKV';

    /**
     * A file the task asks the media information of, which MediaInfo reads when the stored
     * reading is missing or older than the file.
     */
    public const string UNREAD = 'A file with no stored media information, or one changed since it was read';

    /** A file MediaInfo reads no tracks from, which FFprobe reads in its place. */
    public const string NO_MEDIAINFO_TRACKS = 'A file MediaInfo reads no tracks from';

    /**
     * Whether the file at `$path` is one of the files `$key` names, which its extension tells for
     * an MKV, any other file, and an MP4, M4V, or MOV, or null for a key whose files only the task
     * can tell, such as a file with no stored media information.
     */
    public static function holds(string $key, string $path): ?bool
    {
        $extension = strtolower(FileExtension::of($path));

        return match ($key) {
            self::MKV         => $extension === 'mkv',
            self::OTHER_FILE  => $extension !== 'mkv',
            self::MP4_M4V_MOV => \in_array($extension, ['mp4', 'm4v', 'mov'], true),
            default           => null,
        };
    }
}
