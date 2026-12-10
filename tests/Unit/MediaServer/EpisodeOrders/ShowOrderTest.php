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

    /**
     * Tabularr shows an order Plex marks Deprecated by Plex's own name, mark included, whether the
     * list kept the name with the mark or kept the name without it and the mark as a flag, as a
     * list kept before 496-PLEX-TVDB-ORDERS-STAY-SETTABLE did.
     */
    public function testAnOrderPlexMarksDeprecatedKeepsPlexsName(): void
    {
        self::assertSame('Deprecated - TheTVDB (Aired)', ShowOrder::libraryOrderName('aired', '[{"id":"tvdbAiring","name":"Deprecated - TheTVDB (Aired)","tmdb":""}]'));
        self::assertSame('Deprecated - TheTVDB (Aired)', ShowOrder::libraryOrderName('aired', '[{"id":"tvdbAiring","name":"TheTVDB (Aired)","tmdb":"","stopped":true}]'));
        self::assertEquals(new ShowOrder('tvdbDvd', 'Deprecated - TheTVDB (DVD)', '', true), ShowOrder::of('tvdbDvd', "Deprecated \u{2013} TheTVDB (DVD)"));
        self::assertEquals(new ShowOrder('tvdbDvd', 'Deprecated - tvdbDvd', '', true), ShowOrder::of('tvdbDvd', 'Deprecated - '));
        self::assertEquals(new ShowOrder('tvdbDvd', 'Deprecated - TheTVDB (DVD)', '', true), ShowOrder::of('tvdbDvd', 'TheTVDB (DVD)', stopped: true));
    }

    public function testAnOrderTheShowLeavesOutHasTabularrsName(): void
    {
        self::assertSame('TVDB (Aired)', ShowOrder::libraryOrderName('aired', '[{"id":"aired","name":"Aired","tmdb":""}]'));
        self::assertSame('The Movie Database (Aired)', ShowOrder::libraryOrderName('tmdbAiring', null));
        self::assertSame('', ShowOrder::libraryOrderName('', null));
        self::assertSame('', ShowOrder::libraryOrderName('somethingNew', null));
    }
}
