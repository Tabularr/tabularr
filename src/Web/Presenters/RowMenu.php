<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The attributes a list row carries for its right-click menu, which `app/row-menus` reads.
 *
 * The row names its list and itself, and names its paths for the Copy submenu, inline or as a
 * URL that answers with them. Each control the menu offers carries `data-row-action` in the
 * row's own markup.
 */
final class RowMenu
{
    /**
     * The escaped attributes that make an element a row of a list's menu, with a leading space:
     * `data-row-menu`, the list's declaration in `app/row-menu-lists`, and `data-row-name`, the
     * menu's heading.
     */
    public static function row(string $list, string $name): string
    {
        return ' data-row-menu="' . ViewEscape::escape($list) . '" data-row-name="' . ViewEscape::escape($name) . '"';
    }

    /**
     * The escaped `data-row-paths` attribute, with a leading space, or "" when there is no path.
     *
     * @param list<array{path: string, folder: bool}> $paths server paths, each a file or a folder
     */
    public static function paths(array $paths): string
    {
        $paths = array_values(array_filter($paths, static fn(array $entry): bool => $entry['path'] !== ''));

        return $paths === [] ? '' : ' data-row-paths="' . ViewEscape::jsonAttribute($paths) . '"';
    }

    /** The escaped `data-row-paths-url` attribute, with a leading space. */
    public static function pathsUrl(string $url): string
    {
        return ' data-row-paths-url="' . ViewEscape::escape($url) . '"';
    }
}
