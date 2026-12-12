<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use PHPUnit\Framework\TestCase;

/**
 * The names a show gives its orders, which Order Now, New Order, the run's lines, and the changes
 * Tabularr keeps write. An order the server no longer names is called by the name a card's season
 * table gives it, such as "TMDB Aired", and never by the server's key for it, such as `tmdbAiring`.
 */
final class ServerShowTest extends TestCase
{
    /**
     * Plex lists no order for a show it matched to nothing, so the library's order the show follows
     * has no name from Plex, which the lab saw as "tmdbAiring" under Order Now.
     */
    public function testTheLibrarysOrderOfAShowThatListsNoOrderIsNamedAsTheCardNamesIt(): void
    {
        $show = self::show('', [], 'tmdbAiring');

        self::assertSame('TMDB Aired', $show->orderName(''));
        self::assertSame('TMDB Aired, the library\'s default', $show->orderNameFirst(''));
        self::assertSame('The library\'s, TMDB Aired', $show->orderText(''));
        self::assertSame('TVDB Aired', self::show('', [], 'tvdbAiring')->orderName(''));
    }

    /** An order Plex no longer lists for the show is named as the card names it. */
    public function testAnOrderTheServerNoLongerListsIsNamedAsTheCardNamesIt(): void
    {
        $show = self::show('tvdbDvd', [ShowOrder::of('tmdbAiring', 'The Movie Database (Aired)')], 'tmdbAiring');

        self::assertSame('TVDB DVD', $show->orderName('tvdbDvd'));
        self::assertSame('TVDB DVD', $show->orderNameFirst('tvdbDvd'));
        self::assertSame('TVDB DVD', $show->orderText('tvdbDvd'));
        self::assertSame('TVDB Absolute', $show->orderName('tvdbAbsolute'));
        self::assertSame('TVDB Aired', $show->orderName('tvdbAiring'));
        self::assertSame('The Movie Database (Aired)', $show->orderName('tmdbAiring'), 'An order the server lists keeps the server\'s name.');
    }

    /** An order the server lists without a name is named as the card names it too. */
    public function testAnOrderTheServerListsWithoutANameIsNamedAsTheCardNamesIt(): void
    {
        self::assertSame('TMDB Aired', self::show('tmdbAiring', [ShowOrder::of('tmdbAiring', '')], '')->orderName('tmdbAiring'));
    }

    /**
     * A TMDB episode group the server no longer lists takes the name Tabularr holds for it, and a
     * group or an order no one names is called by what it is.
     */
    public function testAnUnlistedGroupTakesTheNameTabularrHoldsForIt(): void
    {
        $show = self::show('tmdbGroup-62e3', [], 'tmdbAiring');

        self::assertSame('TMDB DVD Order', $show->withKnownNames(['tmdbGroup-62e3' => 'TMDB DVD Order'])->orderName('tmdbGroup-62e3'));
        self::assertSame('TMDB Episode Group', $show->orderName('tmdbGroup-62e3'));
        self::assertSame('Unnamed Order', $show->orderName('somethingElse'));
        self::assertSame('The Movie Database (Aired)', self::show('', [ShowOrder::of('tmdbAiring', 'The Movie Database (Aired)')], 'tmdbAiring')->withKnownNames(['tmdbAiring' => 'TMDB Aired'])->orderName(''), 'The server\'s own name comes first.');
    }

    /** Jellyfin's and Emby's kinds of order are named by their kind. */
    public function testAJellyfinKindOfOrderIsNamedByItsKind(): void
    {
        self::assertSame('DVD', self::show('dvd', [], '')->orderName('dvd'));
        self::assertSame('Absolute', self::show('absolute', [], '')->orderName('absolute'));
    }

    /** @param list<ShowOrder> $orders */
    private static function show(string $order, array $orders, string $library): ServerShow
    {
        return new ServerShow('900', 'plex://show/5d9c0874705e7a001e6ddd35', 'Some Show', 2019, '1', 'Anime', $order, $orders, $library, null, 4);
    }
}
