<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodePhrases;
use PHPUnit\Framework\TestCase;

/**
 * The index of the provider's episode names that a file name is looked up in. It answers what
 * reading every name of the series for the file answers, which the last test holds over many
 * made-up lists of names and file names.
 */
final class EpisodePhrasesTest extends TestCase
{
    public function testTheLongestNameTheFileNameHoldsIsTheAnswer(): void
    {
        $phrases = new EpisodePhrases([3 => 'pilot', 7 => 'pilot program', 9 => 'program']);

        self::assertSame(7, $phrases->longestIn(['pilot', 'program', '1080p']));
        self::assertSame(3, $phrases->longestIn(['pilot']));
        self::assertSame(9, $phrases->longestIn(['program', 'pilot']), 'Of two names that do not overlap, the longer one wins.');
    }

    public function testTwoNamesOfTheLongestLengthTellNothing(): void
    {
        $phrases = new EpisodePhrases([1 => 'oak tree', 2 => 'elm tree', 5 => 'tree']);

        self::assertNull($phrases->longestIn(['oak', 'tree', 'elm', 'tree']));
        self::assertSame(1, $phrases->longestIn(['the', 'oak', 'tree']));
    }

    public function testTwoEpisodesOfOneNameTellNothing(): void
    {
        $phrases = new EpisodePhrases([1 => 'reunion', 2 => 'reunion']);

        self::assertNull($phrases->longestIn(['reunion']));
    }

    public function testANameHasToStandAsWholeWordsInARow(): void
    {
        $phrases = new EpisodePhrases([1 => 'red fox', 2 => 'fox den']);

        self::assertNull($phrases->longestIn(['red', 'foxes']));
        self::assertNull($phrases->longestIn(['red', 'the', 'fox']));
        self::assertSame(2, $phrases->longestIn(['a', 'fox', 'den']));
        self::assertNull($phrases->longestIn([]));
    }

    public function testNumbersAreWordsLikeAnyOther(): void
    {
        $phrases = new EpisodePhrases([4 => '1999', 6 => '1999 party']);

        self::assertSame(6, $phrases->longestIn(['1999', 'party']));
        self::assertSame(4, $phrases->longestIn(['party', '1999']));
    }

    /**
     * Made-up names from a few words, so names hold each other, repeat, and tie, against file names
     * from the same words: the index finds what a reading of every name with `str_contains` finds.
     */
    public function testTheIndexAnswersWhatReadingEveryNameAnswers(): void
    {
        $words = ['oak', 'elm', 'ash', 'fir', 'yew', '12', 'red'];
        mt_srand(20261129);
        for ($round = 0; $round < 400; $round++) {
            $phrases = [];
            $count = mt_rand(0, 30);
            for ($t = 0; $t < $count; $t++) {
                $length = mt_rand(1, 4);
                $phrase = [];
                for ($w = 0; $w < $length; $w++) {
                    $phrase[] = $words[mt_rand(0, count($words) - 1)];
                }
                $phrases[mt_rand(0, 3) * 100 + $t] = implode(' ', $phrase);
            }
            $index = new EpisodePhrases($phrases);
            for ($file = 0; $file < 20; $file++) {
                $fileWords = [];
                $length = mt_rand(0, 8);
                for ($w = 0; $w < $length; $w++) {
                    $fileWords[] = $words[mt_rand(0, count($words) - 1)];
                }

                self::assertSame(self::readEveryName($phrases, $fileWords), $index->longestIn($fileWords), json_encode([$phrases, $fileWords], JSON_THROW_ON_ERROR));
            }
        }
    }

    /**
     * The answer as the matcher found it before the index, by reading every name in turn.
     *
     * @param array<int, string> $phrases
     * @param list<string> $words
     */
    private static function readEveryName(array $phrases, array $words): ?int
    {
        $text = ' ' . implode(' ', $words) . ' ';
        $best = null;
        $length = 0;
        foreach (trim($text) === '' ? [] : $phrases as $t => $phrase) {
            if (!str_contains($text, ' ' . $phrase . ' ')) {
                continue;
            }
            if (strlen($phrase) === $length) {
                $best = null;
            } elseif (strlen($phrase) > $length) {
                $best = $t;
                $length = strlen($phrase);
            }
        }

        return $best;
    }
}
