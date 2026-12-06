<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * The one PHP-side fact about the Settings sidebar's browser-local disclosure state.
 *
 * The state itself lives in the visitor's `localStorage` and belongs to
 * `web/assets/js/app/settings-navigation.js`, and the server neither reads nor writes it.
 * The server has to know the key, because layout.php renders a parser-blocking snippet
 * that applies the stored set before first paint. Without it the deferred module's
 * correction arrives after the sidebar is on screen, and every group whose stored state
 * disagrees with the server's guess flickers open and shut on each navigation.
 *
 * The constant is declared once here and handed to the page as `data-nav-storage-key`, so
 * there is one copy of the storage key.
 * {@see \Tests\Unit\Web\Views\SettingsNavigationStorageKeyTest} fails the build if the JS
 * module's own literal stops matching it.
 */
final class SettingsNavigation
{
    /**
     * Must equal `STORAGE_KEY` in `web/assets/js/app/settings-navigation.js`.
     *
     * Versioned there, so versioned here. A group whose name changes takes a new suffix, so a
     * stored set that names the old group is not read.
     */
    public const string STORAGE_KEY = 'settings-navigation-open-groups-v3';

    /**
     * The `sessionStorage` key the sidebar's place is kept under from one Settings page to the
     * next: how far it was scrolled, and the entry chosen with where it stood on screen. Each
     * page is a whole page load, so without it the list is drawn at its top every time. A tab
     * keeps its own place, which is why it is not `localStorage`.
     */
    public const string PLACE_KEY = 'settings-navigation-place-v1';
}
