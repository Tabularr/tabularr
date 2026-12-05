<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The icon of each view of the Media page, which its view button draws and the Default View of
 * the library dialogs repeats, so a person recognizes the same view in both places. Last Used,
 * which names no view, draws the icon of recently used things.
 */
final class MediaViewIcon
{
    /** The icon classes of the view `$view`, a key of `MediaControlRegistry::VIEWS` or `last_used`. */
    public static function classNames(string $view): string
    {
        return match ($view) {
            'flat'    => 'fa-solid fa-list',
            'folder'  => Icon::GroupedItems->classes(),
            'tree'    => 'fa-solid fa-folder-tree',
            'posters' => Icon::PostersView->classes(),
            default   => Icon::RecentItems->classes(),
        };
    }

    /** The `<i>` of the view `$view`, hidden from a screen reader, which reads the name beside it. */
    public static function html(string $view): string
    {
        return '<i class="' . ViewEscape::escape(self::classNames($view)) . '" aria-hidden="true"></i>';
    }
}
