<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\DialogueRows;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which rows of an ad cue read as a line of dialogue, in the shapes the corpus of fan and
 * official subtitles holds.
 */
final class DialogueRowsTest extends TestCase
{
    /** @return iterable<string, array{string, list<bool>, ?string}> */
    public static function cues(): iterable
    {
        yield 'a question beside a credit' => ["Did you turn these away from each other?\nsubtitles ripped by someone", [false, true], 'Did you turn these away from each other?'];
        yield 'a line of a song in music notes' => ["♪ Baby when it comes to love it should be mutual ♪\nSubtitle by someone", [false, true], '♪ Baby when it comes to love it should be mutual ♪'];
        yield 'a line a speaker dash opens' => ["- You get what I mean, right?\nwww.example.com", [false, true], '- You get what I mean, right?'];
        yield 'a notice in capitals' => ["Translated by someone.\nNOT FOR Sale or Profit!", [true, false], null];
        yield 'a team name in title case' => ["Subtitles by someone\nThe Underground Black Sheeps Team.", [true, false], null];
        yield 'a row with no end mark' => ["Best watched using Open\nSubtitles MKV Player", [false, true], null];
        yield 'a row of two words' => ["THE END.\nSubtitles by someone", [false, true], null];
        yield 'a row in lowercase from its start' => ["a substance abuse assistance organization,\nsuch as https://www.example.org.", [false, true], null];
        yield 'a script without capital letters' => ["お前は何をしているのか分からない。\nSubtitles by someone", [false, true], null];
        yield 'a cue with markup' => ["<i>Did you turn these away from each other?</i>\nSubtitles by someone", [false, true], null];
        yield 'an ad that reads only across its rows' => ["Subtitles\nby someone", [false, false], null];
        yield 'a cue of one row' => ['Did you turn these away? Subtitles by someone', [], null];
    }

    /** @param list<bool> $matches */
    #[DataProvider('cues')]
    public function testARowStaysOnlyWhenItReadsAsALineOfDialogue(string $text, array $matches, ?string $kept): void
    {
        $line = self::line($text, $matches);

        self::assertSame($kept, DialogueRows::keptText($line, DialogueRows::repeats([$line])));
    }

    /** A subber's notice is written into many ad cues, so a row two ad cues hold never stays. */
    public function testARowThatAnotherAdCueHoldsIsANotice(): void
    {
        $first = self::line("Subtitles by someone\nPlease support the official release if possible.", [true, false]);
        $second = self::line("Synced by someone\nPlease support the  official release if possible.", [true, false]);
        $repeats = DialogueRows::repeats([$first, $second]);

        self::assertNull(DialogueRows::keptText($first, $repeats));
        self::assertNull(DialogueRows::keptText($second, $repeats));
        self::assertSame('Please support the official release if possible.', DialogueRows::keptText($first, DialogueRows::repeats([$first])));
    }

    /** @param list<bool> $matches */
    private static function line(string $text, array $matches): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->getCleanerData()->setRowMatches($matches);

        return $line;
    }
}
