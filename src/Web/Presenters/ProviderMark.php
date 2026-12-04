<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;

/**
 * A metadata provider named in the heading of a table of Metadata Matches, by its mark with its
 * name as the mark's label, because the mark names it and the word beside it would say it twice.
 *
 * Every provider with a mark shows it, so no provider looks favored over another. TMDB shows the
 * attribution logo its terms require, and a provider with a logo of its own in
 * `web/assets/img/logos`, such as TheTVDB, shows that logo in the file for the theme. A provider
 * with neither keeps its name in text.
 */
final class ProviderMark
{
    /** The provider's mark or name, such as TMDB's logo for `themoviedb`. */
    public static function html(string $service): string
    {
        $descriptor = ConnectionTypes::find($service);
        $label = $descriptor->label ?? $service;
        $logo = ConnectionTypeCatalog::attributionLogo($service) ?? '';
        if ($logo !== '') {
            return '<img class="pm-details-logo" src="/assets/img/' . ViewEscape::escape($logo) . '" alt="' . ViewEscape::escape($label) . '">';
        }
        $mark = Logo::html($descriptor->logo ?? '', $label, 'pm-details-logo pm-details-mark');

        return $mark === '' ? ViewEscape::escape($label) : $mark;
    }
}
