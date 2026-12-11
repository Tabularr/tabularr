<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderListedNow;
use PHPUnit\Framework\TestCase;

/**
 * The sentence the toast of a finished Set Episode Order in Media Servers adds, which says under which
 * pages of Episode Matching and Media Server Matching the series it set are listed now, so a person
 * knows where its card stands after the page is loaded again.
 */
final class EpisodeOrderListedNowTest extends TestCase
{
    public function testOneSeriesNamesEachViewItIsListedUnder(): void
    {
        self::assertSame('It is listed under Episode: Matched and Episode: Set in Media Servers now.', EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits], [7]));
        self::assertSame('It is listed under Episode: No Match (Wrong Order) now.', EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Switch], []));
        self::assertSame('It is listed under Episode: No Match (Wrong Order) and Episode: Set in Media Servers now.', EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Switch], [7]));
        self::assertSame('It is listed under Episode: Set in Media Servers now.', EpisodeOrderListedNow::sentence([7 => null], [7]));
        self::assertSame('', EpisodeOrderListedNow::sentence([7 => null], []), 'A series in no view is not named.');
    }

    public function testSeveralSeriesInTheSameViewsAreNamedTogether(): void
    {
        self::assertSame('They are listed under Episode: Matched and Episode: Set in Media Servers now.', EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits, 8 => EpisodeOrderGroup::Fits], [7, 8]));
    }

    public function testSeriesInOtherViewsAreCountedByView(): void
    {
        self::assertSame(
            '2 series are listed under Episode: Matched and Episode: Set in Media Servers now, and 1 under Episode: No Match (No Perfect Match) and Episode: Set in Media Servers.',
            EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits, 8 => EpisodeOrderGroup::Needs, 9 => EpisodeOrderGroup::Fits], [7, 8, 9]),
        );
    }

    public function testOneSeriesNamesItsHalfOfMediaServerNoMatch(): void
    {
        self::assertSame(
            'It is listed under Episode: Matched, Episode: Set in Media Servers, and Media Server: No Match (Wrong Order) now.',
            EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits], [7], [7 => EpisodeOrderGroup::Switch]),
        );
        self::assertSame(
            'It is listed under Media Server: No Match (No Perfect Match) now.',
            EpisodeOrderListedNow::sentence([7 => null], [], [7 => EpisodeOrderGroup::Needs]),
        );
    }

    public function testASeriesNoHalfListsIsSaidToBeOffMediaServerNoMatch(): void
    {
        self::assertSame(
            'It is listed under Episode: Matched and Episode: Set in Media Servers now. It is not listed under Media Server: No Match.',
            EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits], [7], [7 => null]),
        );
        self::assertSame('It is not listed under Media Server: No Match.', EpisodeOrderListedNow::sentence([7 => null], [], [7 => null]));
        self::assertSame('They are not listed under Media Server: No Match.', EpisodeOrderListedNow::sentence([7 => null, 8 => null], [], [7 => null, 8 => null]));
        self::assertSame(
            'They are listed under Episode: Matched and Episode: Set in Media Servers now. Neither of them is listed under Media Server: No Match.',
            EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits, 8 => EpisodeOrderGroup::Fits], [7, 8], [7 => null, 8 => null]),
        );
        self::assertSame(
            '2 series are listed under Episode: Matched and Episode: Set in Media Servers now, and 1 under Episode: Matched, Episode: Set in Media Servers, and Media Server: No Match (Wrong Order). 2 of them are not listed under Media Server: No Match.',
            EpisodeOrderListedNow::sentence(
                [7 => EpisodeOrderGroup::Fits, 8 => EpisodeOrderGroup::Fits, 9 => EpisodeOrderGroup::Fits],
                [7, 8, 9],
                [7 => null, 8 => EpisodeOrderGroup::Switch, 9 => null],
            ),
        );
    }

    public function testMediaServerMatchingIsLeftOutWhenItsHalvesCouldNotBeRead(): void
    {
        self::assertSame(
            'It is listed under Episode: Matched and Episode: Set in Media Servers now.',
            EpisodeOrderListedNow::sentence([7 => EpisodeOrderGroup::Fits], [7], null),
        );
    }
}
