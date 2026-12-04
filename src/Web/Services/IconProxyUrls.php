<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * The single authority for icon catalog addresses, on both sides of the proxy.
 *
 * Every icon a user picks is served from this origin. The browser asks
 * {@see \App\Web\Controllers\IconProxyController} for a path this class builds, the
 * controller asks this class for the upstream address, and neither spells a host of its
 * own. That is what lets the Content Security Policy read `'self'` and nothing else.
 *
 * A name reaching the upstream address has passed {@see isName()}, and a collection has to
 * be one of {@see COLLECTIONS}. The upstream address is therefore a template with two
 * constrained slots rather than a value a request can steer, which is the property the
 * proxy's safety rests on.
 *
 * The methods are static because three renderers build these addresses, none of which
 * takes a constructor dependency today, and the class holds no state.
 */
final class IconProxyUrls
{
    /**
     * The Iconify collections the icon picker searches, and the only ones the proxy
     * fetches.
     *
     * These are Iconify's own collection names. The prefixes the app stores in an icon
     * spec map onto them in each renderer, which is where a spec is read. A seventh
     * collection is a decision, because each one is a catalog of thousands this will fetch
     * on request.
     *
     * `fa-solid` is here for the picker's preview alone. A stored `fa-` spec renders as a
     * local webfont glyph and asks for nothing, but a Font Awesome result in the picker's
     * search list is previewed as an Iconify mask like every other result.
     *
     * @var list<string>
     */
    public const array COLLECTIONS = ['mdi', 'simple-icons', 'solar', 'tabler', 'phosphor', 'fa-solid'];

    /** The path prefix every proxied icon is served under. */
    public const string PREFIX = '/ui/icons';

    /** The longest name the proxy accepts, which is well past the longest one either catalog has. */
    private const int MAX_NAME_LENGTH = 64;

    /** The proxy path for an Iconify icon, or '' when the collection or the name is not one. */
    public static function iconify(string $collection, string $name): string
    {
        if (!in_array($collection, self::COLLECTIONS, true) || !self::isName($name)) {
            return '';
        }

        return self::PREFIX . '/iconify/' . $collection . '/' . $name;
    }

    /** The proxy path for a selfhst icon, or '' when the name is not one. */
    public static function selfhst(string $name): string
    {
        return self::isName($name) ? self::PREFIX . '/selfhst/' . $name : '';
    }

    /** The proxy path the icon picker's search asks. */
    public static function search(): string
    {
        return self::PREFIX . '/search';
    }

    /** The upstream address for an Iconify icon, or '' when the collection or the name is not one. */
    public static function iconifyUpstream(string $collection, string $name): string
    {
        if (!in_array($collection, self::COLLECTIONS, true) || !self::isName($name)) {
            return '';
        }

        return 'https://api.iconify.design/' . $collection . '/' . $name . '.svg';
    }

    /** The upstream address for a selfhst icon, or '' when the name is not one. */
    public static function selfhstUpstream(string $name): string
    {
        return self::isName($name)
            ? 'https://cdn.jsdelivr.net/gh/selfhst/icons/png/' . $name . '.png'
            : '';
    }

    /**
     * The upstream search address for a query already constrained by the controller.
     *
     * @param list<string> $collections Iconify collection names, each one of {@see COLLECTIONS}.
     */
    public static function searchUpstream(string $query, int $limit, array $collections): string
    {
        return 'https://api.iconify.design/search?query=' . rawurlencode($query)
            . '&limit=' . $limit
            . '&prefixes=' . rawurlencode(implode(',', $collections));
    }

    /**
     * Whether a string is a catalog icon name.
     *
     * It admits the lowercase slug both catalogs use and nothing else, so a name cannot
     * carry a path segment, a query, a scheme or a host into the upstream address.
     */
    public static function isName(string $name): bool
    {
        return $name !== ''
            && strlen($name) <= self::MAX_NAME_LENGTH
            && preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $name) === 1
            && !str_contains($name, '..');
    }
}
