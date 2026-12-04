<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypes;

/**
 * A service's or a site's logo, from `web/assets/img/logos`.
 *
 * Each logo has a file for a light ground, `-on-dark` for a dark one and `-mono`, a one-color
 * silhouette, and logo.css shows the one the theme or the place calls for. A logo in
 * {@see self::PUBLISHER_FILE_ONLY_KEYS} has only the first. The markup is a
 * span rather than an image, because an image cannot change its file with the theme. Its
 * place sizes it, through the class passed here. The browser's twin is app/logo.
 *
 * A connection type's logo is the key its descriptor names, so a new type adds its logo in its
 * own module. The sites, tools and notification services that are no connection type are
 * listed here.
 */
final class Logo
{
    /**
     * The logos of the sites and tools that are no connection type, by the key their files and
     * their color tokens are named for.
     */
    public const array SITE_AND_TOOL_KEYS = [
        'ffmpeg', 'imdb', 'letterboxd', 'mdblist', 'mediainfo', 'metacritic',
        'mkvtoolnix', 'musicbrainz', 'rottentomatoes', 'rottentomatoes-audience', 'servarr', 'tmdb',
        'trakt', 'tvdb', 'tvmaze',
    ];

    /**
     * The logos of the notification services a target type sends to, which its descriptor
     * names as its logo.
     */
    public const array NOTIFICATION_SERVICE_KEYS = ['apprise', 'discord', 'ntfy'];

    /**
     * The logos whose publisher forbids a changed mark, so each has the publisher's one file and
     * no `-on-dark` or `-mono`. logo.css draws that file on every ground and in place of the
     * silhouette. TMDB's terms forbid changing its logo.
     */
    public const array PUBLISHER_FILE_ONLY_KEYS = ['tmdb'];

    /**
     * Every logo's key: the sites and tools, the notification services, and each connection
     * type's.
     *
     * @return list<string> in alphabetical order
     */
    public static function keys(): array
    {
        $keys = [...self::SITE_AND_TOOL_KEYS, ...self::NOTIFICATION_SERVICE_KEYS];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->logo !== null) {
                $keys[] = $descriptor->logo;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    public static function exists(string $key): bool
    {
        return in_array($key, self::keys(), true);
    }

    /**
     * The logo's markup, or '' for a key with no logo.
     *
     * @param string $label Its accessible name, or '' when the text beside it already names it.
     * @param string $class The classes of the place it sits in, which size it.
     * @param bool $mono Whether it is the silhouette, in the current text color.
     */
    public static function html(string $key, string $label = '', string $class = '', bool $mono = false): string
    {
        if (!self::exists($key)) {
            return '';
        }
        $classes = 'logo' . ($mono ? ' logo--mono' : '') . ($class !== '' ? ' ' . $class : '');
        $name = $label === '' ? 'aria-hidden="true"' : 'role="img" aria-label="' . ViewEscape::escape($label) . '"';

        return '<span class="' . ViewEscape::escape($classes) . '" data-logo="' . ViewEscape::escape($key) . '" ' . $name . '></span>';
    }
}
