<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\SettingsRegistry;
use App\ImageCache\IconCacheStore;

/**
 * Whether an icon a style names would reach the browser if a row asked for it now.
 *
 * A CSS mask gives the client no load event, so a mask whose address answers 404 paints
 * nothing and tells no one. The row shows a 14 px gap with no glyph, no broken-image mark
 * and no tooltip, and nothing running in the page can notice that and put something else
 * there. The decision is therefore the server's, and this is where it is made.
 *
 * The answer is optimistic. An icon nothing is recorded about draws, because the browser
 * is about to fetch it and the ordinary case is that it arrives. Only a recorded fact
 * turns it off: the catalog answered that it has no such icon, or the catalog is not
 * answering at all.
 *
 * It reads the same three files {@see \App\Web\Controllers\IconProxyController} writes and
 * holds nothing of its own, because FrankenPHP keeps this object across requests and a
 * latched answer would be one worker's opinion of a network that has since come back.
 *
 * A negative answer is also recorded, because this is the moment a row loses the icon its
 * style asked for and {@see IconCatalogHealthCheck} has no other way to learn of it. The
 * proxy is the wrong place to record it: the icon chooser previews its search results
 * through the same endpoint, so an offline user browsing the catalog would raise a health
 * row about styles and rows that are not involved.
 */
final class IconAvailability
{
    public function __construct(
        private readonly IconCacheStore $store,
    ) {}

    /** Whether an Iconify icon from one of the proxy's collections would draw. */
    public function iconifyWillDraw(string $collection, string $name): bool
    {
        return $this->willDraw(
            IconCacheStore::iconKey('iconify', $collection, $name),
            IconProxyUrls::iconifyUpstream($collection, $name),
        );
    }

    /** Whether a selfhst icon would draw. */
    public function selfhstWillDraw(string $name): bool
    {
        return $this->willDraw(
            IconCacheStore::iconKey('selfhst', '', $name),
            IconProxyUrls::selfhstUpstream($name),
        );
    }

    /**
     * The three recorded states, in the order that settles the answer.
     *
     * A cached body draws whatever the network is doing, which is what an install that
     * fetched its icons while it had a connection keeps seeing. A cached miss never draws,
     * because the catalog was asked and has none. Everything else rests on the host
     * marker, which is the only thing that knows an outage before an icon is asked for.
     *
     * The body is tested for existence rather than read. A page can carry hundreds of rows
     * under one style, and reading the SVG to learn it exists would pay for the icon on
     * every row while the browser fetches it once.
     */
    private function willDraw(string $key, string $upstream): bool
    {
        if ($this->store->hasFreshBody($key, SettingsRegistry::ICON_PROXY_CACHE_TTL_SECONDS)) {
            return true;
        }
        if ($this->store->hasFreshMiss($key, SettingsRegistry::ICON_PROXY_MISS_CACHE_TTL_SECONDS)) {
            return $this->undelivered();
        }

        $host = parse_url($upstream, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return true;
        }
        if ($this->store->isHostDown($host, SettingsRegistry::ICON_PROXY_HOST_DOWN_TTL_SECONDS)) {
            return $this->undelivered();
        }

        return true;
    }

    /**
     * Records that a row is about to lose an icon its style named, and answers false.
     *
     * Both causes are recorded. Whether the catalog has no such icon or is unreachable is
     * the operator's next question rather than this one, and the user's own question, that
     * the icon they chose is not on their rows, has one answer.
     *
     * The caller memoizes per distinct icon per render, so a page of hundreds of rows under
     * one style writes the marker once rather than once a row.
     */
    private function undelivered(): bool
    {
        $this->store->markIconUndelivered();

        return false;
    }
}
