<?php

declare(strict_types=1);

namespace App\MediaProcessing\Formats;

use App\Core\Utils\ListWords;

/**
 * Which video containers each feature works on, by extension, so a page offers a feature for
 * exactly the files its task takes. Every gate, every offer, and every task default that names
 * containers reads one of these lists, and the browser reads them from the page, which
 * {@see \App\Web\Presenters\PreviewableMedia::forBrowser()} writes.
 *
 * Each list is what Tabularr's own tool path does with the container, checked on real files with
 * the tools a feature runs: mkvpropedit and mkvmerge for Matroska, and an ffmpeg stream copy for
 * the MP4 family. A container a tool handles but no feature offers yet is named on its list's
 * docblock, because offering it widens what a task does, which is a decision of its own.
 * `FileFormatListMustUseCatalogRule` refuses a list of containers anywhere else.
 */
final class VideoContainers
{
    /**
     * Edit Tracks sets a track's language, name, and flags: mkvpropedit for MKV, and an ffmpeg
     * stream copy that writes the name as `handler_name` for MP4 and M4V. ffmpeg does the same for
     * MOV, which Edit Tracks does not offer. AVI keeps no language or default flag.
     *
     * @var list<string>
     */
    public const array EDIT_TRACKS = ['mkv', 'mp4', 'm4v'];

    /**
     * A task that removes, cleans, fixes, or converts a track rewrites the file: mkvmerge for MKV,
     * and an ffmpeg stream copy for MP4, M4V, and MOV.
     *
     * @var list<string>
     */
    public const array REWRITE_TRACKS = ['mkv', 'mp4', 'm4v', 'mov'];

    /**
     * Embed Subtitles muxes a subtitle file in: mkvmerge for MKV, and ffmpeg as `mov_text` for MP4.
     * ffmpeg writes `mov_text` into M4V and MOV as well, which Embed Subtitles does not offer, and
     * an AVI takes no text subtitle.
     *
     * @var list<string>
     */
    public const array EMBED_INTO = ['mkv', 'mp4'];

    /**
     * Add Blank Forced Subtitle Tracks inserts its track with mkvmerge for MKV and ffmpeg for MP4
     * and M4V, so it takes the M4V that Embed Subtitles does not.
     *
     * @var list<string>
     */
    public const array BLANK_FORCED_INTO = ['mkv', 'mp4', 'm4v'];

    /**
     * Extract Subtitles reads an embedded track out with mkvextract, which reads Matroska only.
     *
     * @var list<string>
     */
    public const array EXTRACT_FROM = ['mkv'];

    /**
     * The preview plays it through HLS, copying a video the browser decodes and encoding any other
     * to H.264. An AVI file stores no display time for its pictures, so one that holds B-frames is
     * encoded too, as VideoCopyCheck says.
     *
     * @var list<string>
     */
    public const array PREVIEW = ['mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm'];

    /**
     * A conversion to MKV cannot take it, because mkvmerge names the format and reads no track of
     * it: Windows Media in all its extensions, and raw DV. Checked with mkvmerge 92 on a file of
     * every other video extension of Extension Groups, each of which it read.
     *
     * @var list<string>
     */
    public const array NOT_CONVERTIBLE = ['asf', 'dv', 'wmv', 'wmx'];

    /**
     * Whether `$extension` is on `$containers`, one of the lists above, in any case and with or
     * without its dot.
     *
     * @param list<string> $containers
     */
    public static function has(array $containers, string $extension): bool
    {
        return in_array(strtolower(ltrim(trim($extension), '.')), $containers, true);
    }

    /**
     * The containers of a list as a person reads them, as "MKV, MP4, and M4V".
     *
     * @param list<string> $containers
     */
    public static function named(array $containers): string
    {
        return ListWords::joined(array_map(strtoupper(...), $containers), 'and');
    }
}
