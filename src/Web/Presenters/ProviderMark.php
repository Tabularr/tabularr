<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;

/**
 * A metadata provider named in the heading of a table of Metadata Matches, by its mark with its
 * name as the mark's label, because the mark names it and the word beside it would say it twice.
 *
 * Every provider with a logo in `web/assets/img/logos`, such as TMDB and TheTVDB, shows its square
 * mark at one size, in the file for the theme, so no provider looks favored over another. A
 * provider with no logo keeps its name in text.
 */
final class ProviderMark
{
    /** The provider's mark or name, such as TMDB's logo for `themoviedb`. */
    public static function html(string $service): string
    {
        $descriptor = ConnectionTypes::find($service);
        $label = $descriptor->label ?? $service;
        $mark = Logo::html($descriptor->logo ?? '', $label, 'pm-details-mark');

        return $mark === '' ? ViewEscape::escape($label) : $mark;
    }
}
