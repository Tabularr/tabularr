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
     * stream copy that writes the name as `handler_name` for MP4, M4V, and MOV. A MOV keeps fewer
     * languages and flags than an MP4, as {@see QUICKTIME_LANGUAGES} says, so an edit that needs one
     * it cannot hold is made in an MKV, as
     * {@see \App\MediaProcessing\Pipeline\Services\MovTrackLimits} says. AVI keeps no language or
     * default flag.
     *
     * @var list<string>
     */
    public const array EDIT_TRACKS = ['mkv', 'mp4', 'm4v', 'mov'];

    /**
     * The containers whose ffmpeg muxer keeps a track language only as a code of QuickTime's own
     * table of languages, as {@see QuickTimeLanguages} lists them, and writes no Forced, Hearing
     * Impaired, Visually Impaired, or Commentary flag.
     *
     * @var list<string>
     */
    public const array QUICKTIME_LANGUAGES = ['mov'];

    /**
     * A task that removes, cleans, fixes, or converts a track rewrites the file: mkvmerge for MKV,
     * and an ffmpeg stream copy for MP4, M4V, and MOV.
     *
     * @var list<string>
     */
    public const array REWRITE_TRACKS = ['mkv', 'mp4', 'm4v', 'mov'];

    /**
     * Embed Subtitles muxes a subtitle file in: mkvmerge for MKV, and ffmpeg as `mov_text` for MP4
     * and M4V. ffmpeg writes `mov_text` into a MOV as well, but warns that QuickTime may not play
     * the file, so Embed Subtitles does not offer MOV. An AVI takes no text subtitle.
     *
     * @var list<string>
     */
    public const array EMBED_INTO = ['mkv', 'mp4', 'm4v'];

    /**
     * Add Blank Forced Subtitle Tracks inserts its track with mkvmerge for MKV and ffmpeg for MP4
     * and M4V.
     *
     * @var list<string>
     */
    public const array BLANK_FORCED_INTO = ['mkv', 'mp4', 'm4v'];

    /**
     * The MP4 family, which ffmpeg writes with one muxer code and MediaInfo reads with one parser:
     * a track's language is kept as three letters, a stream copy keeps a Default track of each
     * kind, and a track's name is its `handler_name`. A MOV is written by the `mov` muxer and an MP4
     * or an M4V by the `mp4` one, as {@see \App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat::ffmpegMuxer()} says,
     * and the `mov` muxer keeps fewer languages and flags, as {@see QUICKTIME_LANGUAGES} says.
     *
     * @var list<string>
     */
    public const array MP4_FAMILY = ['mp4', 'm4v', 'mov'];

    /**
     * The containers of the Matroska family, whose track headers hold a language with its region and
     * whether a track is enabled, which FFmpeg copies neither of.
     */
    public const array MATROSKA_FAMILY = ['mkv', 'mk3d', 'webm'];

    /**
     * The containers ffmpeg writes as an MPEG transport stream, whose frames carry the settings of the
     * video themselves, because the container has no header to hold them.
     *
     * @var list<string>
     */
    public const array TRANSPORT_STREAM = ['ts', 'm2ts', 'mts', 'm2t'];

    /**
     * The containers Edit Tracks writes again whole with ffmpeg for any edit, which the browser's
     * Edit Tracks reads from the page: the MP4 family it offers.
     *
     * @return list<string>
     */
    public static function editedByFfmpeg(): array
    {
        return array_values(array_intersect(self::EDIT_TRACKS, self::MP4_FAMILY));
    }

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
