<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaTable\Fields\TrackPosition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackPositionTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: string, 2: int|string|null}> */
    public static function parseProvider(): array
    {
        return [
            'a number'                    => [2, 'audio', 2],
            'a numeric string'            => ['3', 'text', 3],
            'the last track'              => ['last', 'video', 'last'],
            'the last track, any case'    => [' LAST ', 'audio', 'last'],
            'the same track'              => ['same', 'text', 'same'],
            'the same track, any case'    => [' Same ', 'video', 'same'],
            'the same track, no tracks'   => ['same', 'general', null],
            'no track'                    => ['none', 'text', 'none'],
            'no track, any case'          => [' None ', 'audio', 'none'],
            'no track, no tracks'         => ['none', 'general', null],
            'the highest position'        => [TrackPosition::MAX, 'audio', TrackPosition::MAX],
            'past the highest position'   => [TrackPosition::MAX + 1, 'audio', null],
            'zero'                        => [0, 'audio', null],
            'a negative number'           => [-1, 'audio', null],
            'a leading zero'              => ['02', 'audio', null],
            'a fraction'                  => ['1.5', 'audio', null],
            'a float'                     => [1.0, 'audio', null],
            'a word'                      => ['first', 'audio', null],
            'missing'                     => [null, 'audio', null],
            'a source without tracks'     => [2, 'general', null],
            'a calculated audio source'   => [2, 'calc_audio', null],
            'an unknown source'           => [2, 'nope', null],
        ];
    }

    #[DataProvider('parseProvider')]
    public function testParseReadsAPositionOnlyOnATrackSource(mixed $raw, string $source, int|string|null $expected): void
    {
        self::assertSame($expected, TrackPosition::parse($raw, $source));
    }

    public function testOfRuleReadsTheTrackKeyAgainstTheRulesSource(): void
    {
        self::assertSame(2, TrackPosition::ofRule(['source' => 'audio', 'track' => '2']));
        self::assertNull(TrackPosition::ofRule(['source' => 'file', 'track' => 2]));
        self::assertNull(TrackPosition::ofRule(['track' => 2]));
        self::assertNull(TrackPosition::ofRule(['source' => 'audio']));
    }

    public function testCarryWritesAPositionAndLeavesAnyTrackWithoutTheKey(): void
    {
        self::assertSame(
            ['source' => 'audio', 'track' => 'last'],
            TrackPosition::carry(['source' => 'audio'], 'Last'),
        );
        self::assertSame(['source' => 'audio'], TrackPosition::carry(['source' => 'audio', 'track' => 4], ''));
        self::assertSame(['source' => 'file'], TrackPosition::carry(['source' => 'file'], 2));
    }

    public function testAStyleReadsSameAsAnyTrack(): void
    {
        $audio = ['columns' => [['source' => 'audio', 'field' => 'format']]];
        self::assertNull(TrackPosition::ofStyle($audio + ['track' => 'same']));
        self::assertSame(2, TrackPosition::ofStyle($audio + ['track' => 2]));
        self::assertSame($audio, TrackPosition::carryStyle($audio, 'same'));
        self::assertSame($audio + ['track' => 'last'], TrackPosition::carryStyle($audio, 'last'));
        self::assertSame(['source' => 'audio', 'track' => 'same'], TrackPosition::carry(['source' => 'audio'], 'SAME'));
    }

    /** A style tests one cell, so it has no tracks to find none of, and reads No track as any track. */
    public function testAStyleReadsNoTrackAsAnyTrack(): void
    {
        $text = ['columns' => [['source' => 'text', 'field' => 'language']]];
        self::assertNull(TrackPosition::ofStyle($text + ['track' => 'none']));
        self::assertSame($text, TrackPosition::carryStyle($text, 'none'));
        self::assertSame(['source' => 'text', 'track' => 'none'], TrackPosition::carry(['source' => 'text'], 'NONE'));
    }

    public function testAStyleNeedsOneTrackColumnToNameAPosition(): void
    {
        $mixed = ['columns' => [['source' => 'title', 'field' => 'original_language'], ['source' => 'text', 'field' => 'language']]];
        self::assertSame(2, TrackPosition::ofStyle($mixed + ['track' => 2]));
        self::assertSame($mixed + ['track' => 2], TrackPosition::carryStyle($mixed, '2'));

        $title = ['columns' => [['source' => 'title', 'field' => 'original_language']]];
        self::assertNull(TrackPosition::ofStyle($title + ['track' => 2]));
        self::assertSame($title, TrackPosition::carryStyle($title + ['track' => 2], 2));
        self::assertNull(TrackPosition::ofStyle(['columns' => 'audio', 'track' => 2]));
        self::assertNull(TrackPosition::ofStyle(['track' => 2]));
    }

    public function testMatchesIndexPicksOneTrackOfACell(): void
    {
        self::assertTrue(TrackPosition::matchesIndex(null, 3, 4));
        self::assertTrue(TrackPosition::matchesIndex(2, 1, 4));
        self::assertFalse(TrackPosition::matchesIndex(2, 0, 4));
        self::assertTrue(TrackPosition::matchesIndex('last', 3, 4));
        self::assertFalse(TrackPosition::matchesIndex('last', 2, 4));
        self::assertTrue(TrackPosition::matchesIndex(1, 0, 1));
        self::assertTrue(TrackPosition::matchesIndex('last', 0, 1));
        self::assertTrue(TrackPosition::matchesIndex('same', 2, 4));
    }
}
