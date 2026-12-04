<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FileNameDiff;
use PHPUnit\Framework\TestCase;

/**
 * A file name as the task monitor draws it: a rename as one string with its changes marked,
 * and a head that may be cut beside a tail that never is.
 */
final class FileNameDiffTest extends TestCase
{
    private const string COMPASS = '#HORIZON2.0 ANIMATION PROJECT (2025) - S01E02 - 002 - [HDTV-1080p][10bit][x265][AAC 2.0][JA] - Will You Be My Partner -Judas.mkv';

    public function testANameWithNoRenameIsOneKeptRun(): void
    {
        self::assertSame(
            [['kind' => 'same', 'text' => 'movie.mkv']],
            FileNameDiff::segments('movie.mkv'),
        );
        self::assertSame(
            [['kind' => 'same', 'text' => 'movie.mkv']],
            FileNameDiff::segments('movie.mkv', 'movie.mkv'),
        );
    }

    public function testARenameMarksWhatWasAddedInPlace(): void
    {
        self::assertSame([
            ['kind' => 'same', 'text' => 'Show.S02E06'],
            ['kind' => 'added', 'text' => '.en'],
            ['kind' => 'same', 'text' => '.srt'],
        ], FileNameDiff::segments('Show.S02E06.srt', 'Show.S02E06.en.srt'));
    }

    /** A replaced word reads struck through first, then the word that took its place. */
    public function testAReplacementPutsTheRemovalBeforeTheAddition(): void
    {
        self::assertSame([
            ['kind' => 'same', 'text' => 'Show.'],
            ['kind' => 'removed', 'text' => 'eng'],
            ['kind' => 'added', 'text' => 'en'],
            ['kind' => 'same', 'text' => '.srt'],
        ], FileNameDiff::segments('Show.eng.srt', 'Show.en.srt'));
    }

    /** The episode title and release group stay whole, and the long middle is what is cut. */
    public function testALongNameKeepsItsLastSegmentAsTheTail(): void
    {
        $split = FileNameDiff::split(FileNameDiff::segments(self::COMPASS));

        self::assertSame(' - Will You Be My Partner -Judas.mkv', self::text($split['tail']));
        self::assertSame(self::COMPASS, self::text($split['head']) . self::text($split['tail']));
    }

    /** The tail starts at the bracketed group the change is in, so the change is never cut. */
    public function testARenameKeepsTheChangedGroupInTheTail(): void
    {
        $old = "Frieren - Beyond Journey's End (2023) - S01E14 - 014 - [WEBDL-1080p][8bit][x264][AAC 2.0][JA][EN+PT+ES+FR] - A Quiet Village -SubsPlease.mkv";
        $new = "Frieren - Beyond Journey's End (2023) - S01E14 - 014 - [WEBDL-1080p][8bit][x264][AAC 2.0][JA][EN] - A Quiet Village -SubsPlease.mkv";

        $split = FileNameDiff::split(FileNameDiff::segments($old, $new));

        self::assertStringStartsWith('[EN', self::text($split['tail']));
        self::assertSame([], array_values(array_filter($split['head'], static fn(array $s): bool => $s['kind'] !== 'same')));
    }

    public function testANameWithNoSegmentIsNotSplit(): void
    {
        $split = FileNameDiff::split(FileNameDiff::segments('A.Very.Long.Name.Without.Any.Dash.Segments.mkv'));

        self::assertSame([], $split['tail']);
    }

    /** A last segment longer than the cap would push the head out of the row, so it is not kept whole. */
    public function testAnOverlongTailIsNotKeptWhole(): void
    {
        $split = FileNameDiff::split(FileNameDiff::segments('Show - ' . str_repeat('word ', 30) . '.mkv'));

        self::assertSame([], $split['tail']);
    }

    /** @param list<array{kind: string, text: string}> $segments */
    private static function text(array $segments): string
    {
        return implode('', array_map(static fn(array $s): string => $s['text'], $segments));
    }

    public function testANameThatIsNotUtf8IsDrawnCleaned(): void
    {
        self::assertSame([['kind' => 'same', 'text' => "Film \u{FFFD}.mkv"]], FileNameDiff::segments("Film \xE9.mkv"));
        self::assertSame([
            ['kind' => 'added', 'text' => 'P '],
            ['kind' => 'same', 'text' => "Film \u{FFFD}.mkv"],
        ], FileNameDiff::segments("Film \xE9.mkv", "P Film \xE9.mkv"));
    }
}
