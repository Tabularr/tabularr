<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class SortCriterionTest extends TestCase
{
    public function testEachTypeOffersItsCriteriaInTheBuildersOrder(): void
    {
        self::assertSame([], SortCriterion::offeredFor(StreamKind::Video));
        self::assertSame(
            [SortCriterion::Language, SortCriterion::Channels, SortCriterion::Format, SortCriterion::Bitrate, SortCriterion::Commentary, SortCriterion::AudioDescription],
            SortCriterion::offeredFor(StreamKind::Audio),
        );
        self::assertSame(
            [SortCriterion::Forced, SortCriterion::Language, SortCriterion::Format, SortCriterion::Sdh, SortCriterion::Commentary],
            SortCriterion::offeredFor(StreamKind::Text),
        );
    }

    public function testLanguageAndFormatRankByValuesAndOffersNoDirection(): void
    {
        foreach (SortCriterion::cases() as $criterion) {
            $ranked = $criterion === SortCriterion::Language || $criterion === SortCriterion::Format;
            self::assertSame($ranked, $criterion->ranksByValues(), $criterion->value);
            self::assertSame($ranked, $criterion->directions() === [], $criterion->value);
        }
    }

    public function testNumbersSortUpOrDownAndRolesSortFirstOrLast(): void
    {
        self::assertSame([SortDirection::Descending, SortDirection::Ascending], SortCriterion::Channels->directions());
        self::assertSame([SortDirection::Descending, SortDirection::Ascending], SortCriterion::Bitrate->directions());
        self::assertSame([SortDirection::First, SortDirection::Last], SortCriterion::Commentary->directions());
        self::assertSame([SortDirection::First, SortDirection::Last], SortCriterion::AudioDescription->directions());
        self::assertSame([SortDirection::First, SortDirection::Last], SortCriterion::Forced->directions());
        self::assertSame([SortDirection::First, SortDirection::Last], SortCriterion::Sdh->directions());
    }
}
