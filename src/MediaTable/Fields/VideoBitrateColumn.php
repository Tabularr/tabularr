<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\MediaInfo\VideoBitrateSource;

/**
 * The Video group's Bitrate column, which shows the bitrate {@see \App\MediaInfo\VideoBitrate} stores
 * for each video track, and whose cell carries a tooltip that says where the figure comes from when
 * it is not MediaInfo's own.
 */
final class VideoBitrateColumn
{
    /** The column's key. */
    public const string KEY = 'video.bit_rate';

    /** The column of a video track that says where its figure comes from, which the page reads beside the figure. */
    public const string SOURCE_FIELD = 'bit_rate_figure_source';

    /**
     * The tooltip of a cell whose tracks' figures come from `$sources`, each a
     * {@see VideoBitrateSource} value or null for MediaInfo's own figure, or '' when every figure is
     * MediaInfo's own.
     *
     * @param list<?string> $sources
     */
    public static function tooltip(array $sources): string
    {
        $sentences = [];
        foreach ($sources as $source) {
            $known = $source === null ? null : VideoBitrateSource::tryFrom($source);
            if ($known !== null) {
                $sentences[$known->value] = $known->sentence() . '.';
            }
        }

        return implode(' ', $sentences);
    }
}
