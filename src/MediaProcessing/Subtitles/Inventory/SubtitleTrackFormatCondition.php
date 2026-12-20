<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;

/**
 * The SQL condition on `mediainfo_text_tracks` that finds the tracks a task reads by extension, from
 * the same table of codec ids and format names {@see SubtitleFormat::resolveExtension()} reads, so the
 * list of files a task starts with and the check it makes on each file cannot disagree.
 */
final class SubtitleTrackFormatCondition
{
    /**
     * @param list<string> $extensions the extensions a task reads, as `srt`
     * @param string $alias the name the query gives `mediainfo_text_tracks`
     */
    public static function resolvingTo(array $extensions, SqlPlaceholderAllocator $allocator, string $alias = 'mt'): SqlFragment
    {
        return SqlFragment::merge(
            '',
            SqlFragment::raw('('),
            SqlFragment::inList('UPPER(TRIM(' . $alias . '.codec_id))', SubtitleFormat::codecIdsResolvingTo($extensions), $allocator),
            SqlFragment::raw(' OR '),
            SqlFragment::inList('UPPER(TRIM(' . $alias . '.format))', SubtitleFormat::formatNamesResolvingTo($extensions), $allocator),
            SqlFragment::raw(')'),
        );
    }
}
