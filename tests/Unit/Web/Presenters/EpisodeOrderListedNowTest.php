<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderListedNow;
use PHPUnit\Framework\TestCase;

/**
 * The sentence the toast of a finished Set Episode Order in Plex adds, which says under which views
 * of Episode Matching the series it set are listed now, so a person whose card left the view knows
 * where to find it.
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
}
