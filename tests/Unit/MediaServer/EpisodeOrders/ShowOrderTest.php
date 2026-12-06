<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\MediaServer\EpisodeOrders\ShowOrder;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaServer/EpisodeOrders/ShowOrder.php
 *
 * The orders a show lists keep one shape, and the order a library's series follow is named as a
 * show of the library names it, where a Plex library calls TheTVDB's aired order `aired`.
 */
final class ShowOrderTest extends TestCase
{
    public function testTheListKeepsEachOrdersIdNameAndTmdbOrder(): void
    {
        self::assertSame('[{"id":"tmdbAiring","name":"The Movie Database (Aired)","tmdb":"aired"}]', ShowOrder::listJson([new ShowOrder('tmdbAiring', 'The Movie Database (Aired)', 'aired')]));
        self::assertNull(ShowOrder::listJson([]));
    }

    public function testTheOrderOfALibraryIsNamedAsTheShowNamesIt(): void
    {
        $list = ShowOrder::listJson([new ShowOrder('tmdbAiring', 'The Movie Database (Aired)', 'aired'), new ShowOrder('tvdbAiring', 'TheTVDB (Aired Order)')]);

        self::assertSame('TheTVDB (Aired Order)', ShowOrder::libraryOrderName('aired', $list));
        self::assertSame('The Movie Database (Aired)', ShowOrder::libraryOrderName('tmdbAiring', $list));
    }

    /** A list a scan kept with Plex's mark in an order's name names the library's order without it. */
    public function testALibrarysOrderKeptWithPlexsMarkIsNamedWithoutIt(): void
    {
        self::assertSame('TheTVDB (Aired)', ShowOrder::libraryOrderName('aired', '[{"id":"tvdbAiring","name":"Deprecated - TheTVDB (Aired)","tmdb":""}]'));
        self::assertEquals(new ShowOrder('tvdbDvd', 'TheTVDB (DVD)', '', true), ShowOrder::of('tvdbDvd', "Deprecated \u{2013} TheTVDB (DVD)"));
        self::assertEquals(new ShowOrder('tvdbDvd', 'tvdbDvd', '', true), ShowOrder::of('tvdbDvd', 'Deprecated - '));
    }

    public function testAnOrderTheShowLeavesOutHasTabularrsName(): void
    {
        self::assertSame('TVDB (Aired)', ShowOrder::libraryOrderName('aired', '[{"id":"aired","name":"Aired","tmdb":""}]'));
        self::assertSame('The Movie Database (Aired)', ShowOrder::libraryOrderName('tmdbAiring', null));
        self::assertSame('', ShowOrder::libraryOrderName('', null));
        self::assertSame('', ShowOrder::libraryOrderName('somethingNew', null));
    }
}
