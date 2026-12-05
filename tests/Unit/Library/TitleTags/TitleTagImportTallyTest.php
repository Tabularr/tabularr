<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Library\TitleTags\TitleTagImportTally;
use PHPUnit\Framework\TestCase;

/** The counts and the message of one configuration import. */
final class TitleTagImportTallyTest extends TestCase
{
    public function testAnImportThatAddedNothingSaysEverythingIsHere(): void
    {
        $tally = new TitleTagImportTally();

        self::assertSame(0, $tally->total());
        self::assertSame('Everything in the file is already here.', $tally->describe());
    }

    public function testCountsAreListedInSectionOrderWithTheirOwnPlurals(): void
    {
        $tally = new TitleTagImportTally();
        $tally->added(TitleTagImportTally::SKIPS);
        $tally->added(TitleTagImportTally::TAGS);
        $tally->added(TitleTagImportTally::TAGS);
        $tally->added(TitleTagImportTally::DEFINITIONS);
        $tally->added(TitleTagImportTally::FORMER_LINKS);
        $tally->added(TitleTagImportTally::SETTINGS);
        $tally->added(TitleTagImportTally::SETTINGS);

        self::assertSame(7, $tally->total());
        self::assertSame(
            'Imported 2 tags, 1 rule or policy, the earlier tag of 1 connection tag, the sync settings of 2'
            . ' connections, and 1 skipped connection tag.'
            . ' Anything already here was left as it is.',
            $tally->describe(),
        );
    }

    public function testOneSectionNeedsNoConjunction(): void
    {
        $tally = new TitleTagImportTally();
        $tally->added(TitleTagImportTally::GROUPS);
        $tally->added(TitleTagImportTally::GROUPS);

        self::assertSame('Imported 2 groups. Anything already here was left as it is.', $tally->describe());
    }

    public function testRowsLeftOutNameEachMissingConnectionOnce(): void
    {
        $tally = new TitleTagImportTally();
        $tally->leftOut(TitleTagImportTally::LINKS, 'sonarr_anime');
        $tally->leftOut(TitleTagImportTally::LINKS, 'sonarr_anime');
        $tally->leftOut(TitleTagImportTally::SETTINGS, 'plex_2');

        self::assertSame(0, $tally->total());
        self::assertSame(
            'Nothing was imported. Left out 2 links and the sync settings of 1 connection for plex_2 and'
            . ' sonarr_anime, because no connection here of the same kind has the same ID.',
            $tally->describe(),
        );
    }

    public function testThreeMissingConnectionsAreJoinedWithCommas(): void
    {
        $tally = new TitleTagImportTally();
        $tally->added(TitleTagImportTally::LINKS);
        foreach (['c', 'a', 'b'] as $key) {
            $tally->leftOut(TitleTagImportTally::SKIPS, $key);
        }

        self::assertSame(
            'Imported 1 link. Anything already here was left as it is. Left out 3 skipped connection tags for a, b,'
            . ' and c, because no connection here of the same kind has the same ID.',
            $tally->describe(),
        );
    }

    public function testEachConnectionSectionHasARowNoun(): void
    {
        self::assertSame('a link', TitleTagImportTally::rowNoun(TitleTagImportTally::LINKS));
        self::assertSame('an earlier tag', TitleTagImportTally::rowNoun(TitleTagImportTally::FORMER_LINKS));
        self::assertSame('sync settings', TitleTagImportTally::rowNoun(TitleTagImportTally::SETTINGS));
        self::assertSame('a skipped connection tag', TitleTagImportTally::rowNoun(TitleTagImportTally::SKIPS));
    }
}
