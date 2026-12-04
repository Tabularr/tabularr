<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\SettingsDestination;

/** One page's link in the settings menu. `app/icon-names` shows its name where the menu shows only icons. */
final class SettingsNavLink
{
    /** @param string $activeNav The page id the controller renders with. */
    public static function html(SettingsDestination $page, string $activeNav): string
    {
        $label = ViewEscape::escape($page->label());

        return '<a aria-label="' . $label . '" href="' . ViewEscape::escape(AppLink::url($page))
            . '" class="nav-link ' . ($activeNav === $page->pageId() ? 'is-active' : '') . '" data-icon-name="' . $label . '">'
            . $page->icon()->html() . '<span>' . $label . '</span></a>';
    }
}
