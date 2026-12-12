<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeOrders;

use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderMembers;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use PHPUnit\Framework\TestCase;

/** How a series' files fit an order: each file through its match, and the order by its members alone. */
final class EpisodeOrderScoreTest extends TestCase
{
    public function testEachFileCountsOnceByWhereItsEpisodeStands(): void
    {
        $order = EpisodeOrderMembers::of(EpisodeOrder::Alternate, [self::listed(1, 1, 'a'), self::listed(1, 2, 'b'), self::listed(1, 3, 'c'), self::listed(1, 4, 'd')]);
        $score = EpisodeOrderScore::of(
            [self::file(1, 1), self::file(1, 2), self::file(2, 1), self::file(2, 2), self::file(2, 3)],
            [
                101 => self::match(EpisodeMatchState::Sure, 'a'),
                102 => self::match(EpisodeMatchState::Sure, 'b'),
                201 => self::match(EpisodeMatchState::Sure, 'c'),
                202 => self::match(EpisodeMatchState::Review, 'd'),
                203 => new EpisodeMatch(EpisodeMatchState::None),
            ],
            $order,
        );

        self::assertSame([2, 1, 1, 1], [$score->same, $score->other, $score->review, $score->missing]);
        self::assertFalse($score->fits());
        self::assertFalse($score->newestFits, 'S02E03 is the newest file.');
    }

    /**
     * A file at another number whose episode the order lists only among its specials, as Baywatch's
     * "Panic at Malibu Pier" is TheTVDB's S00E03, counts at another number and among the specials. An
     * episode the order lists in a season too is not one of them.
     */
    public function testAFileOnASpecialCountsAtAnotherNumberAndAmongTheSpecials(): void
    {
        $order = EpisodeOrderMembers::of(EpisodeOrder::Aired, [self::listed(0, 3, 'p'), self::listed(1, 1, 'a'), self::listed(1, 2, 'b'), self::listed(0, 1, 'b')]);
        $score = EpisodeOrderScore::of(
            [self::file(1, 1), self::file(1, 2), self::file(1, 3)],
            [101 => self::match(EpisodeMatchState::Sure, 'p'), 102 => self::match(EpisodeMatchState::Sure, 'a'), 103 => self::match(EpisodeMatchState::Sure, 'b')],
            $order,
        );

        self::assertSame([0, 3, 1], [$score->same, $score->other, $score->specials]);
    }

    public function testASpecialAndAnEntryWithNoFileAreNotCounted(): void
    {
        $order = EpisodeOrderMembers::of(EpisodeOrder::Aired, [self::listed(1, 1, 'a')]);
        $score = EpisodeOrderScore::of([self::file(1, 1), self::file(0, 1), self::file(1, 2, '')], [101 => self::match(EpisodeMatchState::Person, 'a')], $order);

        self::assertTrue($score->fits());
        self::assertTrue($score->newestFits);
    }

    public function testAReviewTheNumberSupportsFitsWhereTheNumberIsTheSame(): void
    {
        $numbered = new EpisodeMatch(EpisodeMatchState::Review, ['a'], EpisodeProof::Number->value);

        self::assertSame(1, EpisodeOrderScore::of([self::file(1, 1)], [101 => $numbered], EpisodeOrderMembers::of(EpisodeOrder::Aired, [self::listed(1, 1, 'a')]))->same);
        self::assertSame(1, EpisodeOrderScore::of([self::file(1, 1)], [101 => $numbered], EpisodeOrderMembers::of(EpisodeOrder::Alternate, [self::listed(3, 4, 'a')]))->review);
    }

    /** A review at its own number fits the order and is still counted apart, as a match a person should look at. */
    public function testAReviewAtItsOwnNumberIsCountedApart(): void
    {
        $order = EpisodeOrderMembers::of(EpisodeOrder::Aired, [self::listed(1, 1, 'a'), self::listed(1, 2, 'b')]);
        $score = EpisodeOrderScore::of(
            [self::file(1, 1), self::file(1, 2)],
            [101 => self::match(EpisodeMatchState::Sure, 'a'), 102 => new EpisodeMatch(EpisodeMatchState::Review, ['b'], EpisodeProof::Number->value)],
            $order,
        );

        self::assertSame([2, 1], [$score->same, $score->reviewAtNumber]);
        self::assertTrue($score->fits(), 'The order fits, as Metadata Matches groups it.');
        self::assertSame([1, 1], [$score->fitting(), $score->toReview()]);
    }

    public function testAnAbsoluteOrderComparesAbsoluteNumbers(): void
    {
        $order = EpisodeOrderMembers::of(EpisodeOrder::Absolute, [new MetadataProviderEpisode(1, 13, 13, 'a', 'Landfall', null, null)]);

        self::assertSame(1, EpisodeOrderScore::of([self::file(2, 1, absolute: 13)], [201 => self::match(EpisodeMatchState::Sure, 'a')], $order)->same);
        self::assertSame(1, EpisodeOrderScore::of([self::file(2, 1, absolute: 12)], [201 => self::match(EpisodeMatchState::Sure, 'a')], $order)->other);
    }

    public function testAnEpisodeAnOrderListsTwiceFitsEitherPlace(): void
    {
        $order = EpisodeOrderMembers::of(EpisodeOrder::Alternate, [self::listed(1, 1, 'a'), self::listed(4, 7, 'a')]);

        self::assertSame(1, EpisodeOrderScore::of([self::file(4, 7)], [407 => self::match(EpisodeMatchState::Sure, 'a')], $order)->same);
    }

    public function testTheMembersReadBackAsStored(): void
    {
        $members = EpisodeOrderMembers::of(EpisodeOrder::Aired, [new MetadataProviderEpisode(1, 2, null, '7', 'Salt and Copper', '2024-01-02', null)]);

        self::assertEquals($members, EpisodeOrderMembers::fromJson(EpisodeOrder::Aired, $members->toJson(true)));
        self::assertSame('[[1,2,null,"7"]]', $members->toJson(false));
        self::assertSame('[[1,2,null,"7"]]', $members->toJson(false, ['7' => true]), 'An episode whose title is held elsewhere keeps no name.');
        self::assertSame('[[1,2,null,"7","Salt and Copper","2024-01-02"]]', $members->toJson(false, ['8' => true]), 'One whose title is held nowhere keeps it.');
        self::assertSame([1 => 1], $members->seasons());
    }

    private static function match(EpisodeMatchState $state, string $id): EpisodeMatch
    {
        return new EpisodeMatch($state, [$id]);
    }

    private static function file(int $season, int $number, string $fileName = 'file.mkv', ?int $absolute = null): FileEpisode
    {
        return new FileEpisode($season * 100 + $number, $season, $number, $absolute, '', null, null, [], $fileName);
    }

    private static function listed(int $season, int $number, string $id): MetadataProviderEpisode
    {
        return new MetadataProviderEpisode($season, $number, null, $id, '', null, null);
    }
}
