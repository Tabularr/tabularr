<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompileContext;
use App\Tasks\TrackEdit\Compiler\TrackCompileContextFactory;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use App\Tasks\TrackEdit\Recipe\V2\SortRule;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackSortRuleSorterTest extends TestCase
{
    public function testZeroAndNegativeNumbersSortWithMissingValues(): void
    {
        $tracks = [$this->stream(1, bitRate: 0), $this->stream(2, bitRate: -1), $this->stream(3, bitRate: null), $this->stream(4, bitRate: 10)];
        foreach ([SortDirection::Ascending, SortDirection::Descending] as $direction) {
            $sorted = (new TrackSortRuleSorter())->sort($tracks, [new SortRule(SortCriterion::Bitrate, direction: $direction)], $this->context());
            self::assertSame([4, 1, 2, 3], $this->orders($sorted));
        }
    }

    public function testNoRuleKeepsSourceOrder(): void
    {
        $tracks = [$this->stream(3), $this->stream(1), $this->stream(2)];

        self::assertSame([1, 2, 3], $this->orders((new TrackSortRuleSorter())->sort($tracks, [], $this->context())));
    }

    /** A lower rule decides only between tracks the rule above ties on. */
    public function testALowerRuleBreaksTiesOfTheRuleAbove(): void
    {
        $tracks = [
            $this->stream(1, 'en', channels: 2),
            $this->stream(2, 'ja', channels: 6),
            $this->stream(3, 'en', channels: 6),
            $this->stream(4, 'fr', channels: 8),
        ];
        $rules = [
            new SortRule(SortCriterion::Language, ['en', 'ja']),
            new SortRule(SortCriterion::Channels, direction: SortDirection::Descending),
        ];

        self::assertSame([3, 1, 2, 4], $this->orders((new TrackSortRuleSorter())->sort($tracks, $rules, $this->context())));
    }

    public function testOriginalRanksTheTitlesLanguage(): void
    {
        $tracks = [$this->stream(1, 'en'), $this->stream(2, 'ja')];

        $sorted = (new TrackSortRuleSorter())->sort($tracks, [new SortRule(SortCriterion::Language, ['original'])], $this->context('ja'));

        self::assertSame([2, 1], $this->orders($sorted));
    }

    public function testAMissingNumberSortsLastInBothDirections(): void
    {
        $tracks = [$this->stream(1, bitRate: null), $this->stream(2, bitRate: 128000), $this->stream(3, bitRate: 640000)];
        $sorter = new TrackSortRuleSorter();

        self::assertSame([3, 2, 1], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::Bitrate, direction: SortDirection::Descending)], $this->context())));
        self::assertSame([2, 3, 1], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::Bitrate, direction: SortDirection::Ascending)], $this->context())));
    }

    public function testFormatRanksByAnyNameOfTheFormat(): void
    {
        $tracks = [$this->stream(1, format: 'AAC'), $this->stream(2, format: 'MLP FBA'), $this->stream(3, format: 'DTS')];

        $sorted = (new TrackSortRuleSorter())->sort($tracks, [new SortRule(SortCriterion::Format, ['TrueHD', 'DTS'])], $this->context());

        self::assertSame([2, 3, 1], $this->orders($sorted));
    }

    public function testRolesSortFirstOrLast(): void
    {
        $tracks = [
            $this->stream(1, title: 'English'),
            $this->stream(2, title: 'English SDH'),
            $this->stream(3, title: 'Signs', flags: ['forced' => true]),
            $this->stream(4, title: 'Commentary'),
        ];
        $sorter = new TrackSortRuleSorter();

        self::assertSame([3, 1, 2, 4], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::Forced, direction: SortDirection::First)], $this->context())));
        self::assertSame([1, 3, 4, 2], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::Sdh, direction: SortDirection::Last)], $this->context())));
        self::assertSame([4, 1, 2, 3], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::Commentary, direction: SortDirection::First)], $this->context())));
    }

    /** Audio description is found by its flag or its title. A subtitle is never one. */
    public function testAudioDescriptionSortsFirstOrLast(): void
    {
        $tracks = [
            $this->stream(1, title: 'English (AD)'),
            $this->stream(2),
            $this->stream(3, title: 'Commentary', flags: ['visual_impaired' => true]),
        ];
        $sorter = new TrackSortRuleSorter();

        self::assertSame([2, 1, 3], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::AudioDescription, direction: SortDirection::Last)], $this->context())));
        self::assertSame([1, 3, 2], $this->orders($sorter->sort($tracks, [new SortRule(SortCriterion::AudioDescription, direction: SortDirection::First)], $this->context())));

        $edited = [$this->stream(1, title: 'English (AD)'), $this->stream(2)];
        $edited[0]->flags['visual_impaired'] = TrackFlagEdit::Off;
        self::assertSame([1, 2], $this->orders($sorter->sort($edited, [new SortRule(SortCriterion::AudioDescription, direction: SortDirection::Last)], $this->context())));
        $text = new TrackCompiledStream(TrackSnapshotFactory::create('u1', StreamKind::Text, 1, 0, 'en', 'en', 'English (AD)', 'ASS', null, '', '', []));
        self::assertFalse($this->context()->isAudioDescription($text));
    }

    private function context(?string $originalLanguage = null): TrackCompileContext
    {
        return TrackCompileContextFactory::create(new TrackLanguageNormalizer(new LanguageUtils()), new TrackRoleDetector(), $originalLanguage, 'mkv');
    }

    /** @param array<string, bool> $flags */
    private function stream(int $order, string $language = 'en', ?int $channels = 2, ?int $bitRate = null, string $format = 'AAC', string $title = '', array $flags = []): TrackCompiledStream
    {
        $states = array_map(static fn(bool $value): TrackFlagState => TrackFlagState::fromNullable($value), $flags);

        return new TrackCompiledStream(TrackSnapshotFactory::create('u' . $order, StreamKind::Audio, $order, $order, $language, $language, $title, $format, $channels, '', '', $states, bitRate: $bitRate));
    }

    /**
     * @param list<TrackCompiledStream> $tracks
     * @return list<int>
     */
    private function orders(array $tracks): array
    {
        return array_map(static fn(TrackCompiledStream $track): int => $track->source->streamOrder, $tracks);
    }
}
