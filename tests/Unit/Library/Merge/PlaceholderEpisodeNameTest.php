<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Library\Merge\PlaceholderEpisodeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A name that only numbers its episode, in the languages the tools write it, and the names that look like one. */
final class PlaceholderEpisodeNameTest extends TestCase
{
    #[DataProvider('placeholders')]
    public function testANameThatOnlyNumbersItsEpisode(string $name): void
    {
        self::assertTrue(PlaceholderEpisodeName::is($name));
    }

    /** @return iterable<string, array{string}> */
    public static function placeholders(): iterable
    {
        foreach ([
            'Episode 5', 'EPISODE 07', ' episode 5 ', 'Ep. 5', 'Episode #5', 'Episode #1.5', 'Episode 5-6', 'Episode 5 / Episode 6', 'Épisode 12', 'Folge 3', 'Aflevering 4',
            'Avsnitt 4', 'Afsnit 4', 'Jakso 4', 'Odcinek 4', 'Episodio 4', 'Episódio 4', 'Episodul 4', 'Capítulo 4', '1. epizoda', '2. epizód', '5. Bölüm', '5. díl', 'Επεισόδιο 2',
            'Серия 4', '5 серия', '5-я серия', 'Эпизод 4', 'Епизод 4', 'Серія 4', 'פרק 3', 'الحلقة 5', 'الحلقة ٥', 'قسمت ۵', 'एपिसोड 5', 'ตอนที่ 5', 'Tập 5',
            '5', '504', '#5', 'S01E05', 'Show - S25E11 - [HDTV-1080p][8bit] - Name', 'Show.s01e117.2005',
            '第5話', '第 12 集', '第十二回', 'エピソード3', '5화', '제5회', '에피소드 5',
        ] as $name) {
            yield $name => [$name];
        }
    }

    /** A name that is the series' title and a number says nothing more, and one that only starts like it does. */
    public function testASeriesTitleBeforeTheNumberIsNoName(): void
    {
        self::assertTrue(PlaceholderEpisodeName::is('White Lies Episode 122', 'White Lies'));
        self::assertTrue(PlaceholderEpisodeName::is('WHITE LIES - 122', 'White Lies'));
        self::assertFalse(PlaceholderEpisodeName::is('White Lies Told in 1922', 'White Lies'));
        self::assertFalse(PlaceholderEpisodeName::is('24 Hours to 25', '24'));
    }

    /** The series' title alone is told apart, with or without its year, because a pilot often has it as its name. */
    public function testTheSeriesTitleAloneIsToldApart(): void
    {
        self::assertFalse(PlaceholderEpisodeName::is('White Lies', 'White Lies'));
        self::assertTrue(PlaceholderEpisodeName::isSeriesTitle('White Lies', 'White Lies'));
        self::assertTrue(PlaceholderEpisodeName::isSeriesTitle('My Girlfriend Is An Alien', 'My Girlfriend is an Alien'));
        self::assertTrue(PlaceholderEpisodeName::isSeriesTitle(' Coven Academy', 'Coven Academy (2016)'));
        self::assertFalse(PlaceholderEpisodeName::isSeriesTitle('White Lies (2008)', 'White Lies'));
        self::assertFalse(PlaceholderEpisodeName::isSeriesTitle('', ''));
        self::assertTrue(PlaceholderEpisodeName::is('White Lies Episode 133', 'White Lies (2008)'));
        self::assertFalse(PlaceholderEpisodeName::is('White Liesmith 3', 'White Lies'));
    }

    /**
     * The series' title written with other punctuation, as Jellyfin writes some, is the title still, so it
     * is compared as normalized text: letters and digits alone, folded to lower case and to plain Latin.
     */
    public function testTheSeriesTitleWithOtherPunctuationIsTheTitle(): void
    {
        foreach ([
            ["'Tis Time for Torture, Princess", "'Tis Time for \"Torture,\" Princess"],
            ["A Sister's All You Need", "A Sister's All You Need?"],
            ['All Out!!', 'All Out'],
            ['Deca-Dence', 'Decadence'],
            ["Devils' Line", "Devil's Line"],
            ['Food Wars!', 'Food Wars'],
            ['Fuuka', 'Fuuka!'],
            ['Ninja Vs. Gokudo', 'Ninja vs Gokudo'],
            ['Amélie', 'Amelie (2001)'],
        ] as [$name, $series]) {
            self::assertTrue(PlaceholderEpisodeName::isSeriesTitle($name, $series), $name);
        }
        self::assertFalse(PlaceholderEpisodeName::isSeriesTitle('Food Wars 2', 'Food Wars!'));
        self::assertFalse(PlaceholderEpisodeName::isSeriesTitle('!!', '??'));
        self::assertFalse(PlaceholderEpisodeName::isSeriesTitle('White Lies 2008', 'White Lies'));
    }

    /** The word alone, and a season before the episode, number nothing more. */
    public function testTheWordAloneAndASeasonBeforeTheEpisodeAreNoName(): void
    {
        foreach (['Episode', 'Folge', 'Season 2, Episode 8', 'Gourmet Season 1 Episode 16', 'Season 1 - Episode 3', 'Staffel 2 Folge 4'] as $name) {
            self::assertTrue(PlaceholderEpisodeName::is($name, 'Gourmet'), $name);
        }
    }

    /**
     * A number alone is a name unless it is the episode's own number, because `2009` of Glee, `11001001` of Star Trek: The Next Generation,
     * `200` of Criminal Minds, and `731` of The X-Files are real ones.
     */
    public function testANumberAloneIsANameUnlessItIsTheEpisodesOwn(): void
    {
        foreach (['2009' => [4, 2], '11001001' => [1, 15], '200' => [5, 14], '731' => [7, 10], '1998' => [1, 3], '1984' => [1, 5]] as $name => [$season, $episode]) {
            self::assertFalse(PlaceholderEpisodeName::is((string) $name, '', $season, $episode), (string) $name);
        }
        foreach (['5' => [1, 5], '05' => [1, 5], '#5' => [3, 5], '105' => [1, 5], '1012' => [10, 12], '205.' => [2, 5], '0' => [1, 1], '00' => [2, 7]] as $name => [$season, $episode]) {
            self::assertTrue(PlaceholderEpisodeName::is((string) $name, '', $season, $episode), (string) $name);
        }
        self::assertTrue(PlaceholderEpisodeName::is('Episode 47', '', 1, 3), 'a word and a number stay what they are');
    }

    #[DataProvider('names')]
    public function testAName(string $name): void
    {
        self::assertFalse(PlaceholderEpisodeName::is($name));
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        foreach ([
            '', 'Episode Five', 'Episode IV', 'Episode 5: The End', 'Episode 5 / The End', 'The Episode 5', 'Chapter 5', 'Part 2', 'Day 5', 'Season 1', 'TBA', 'Apollo 13', 'Area 51',
            'Room 237', 'Mission S1', 'Class 1E1', 'White Lies Episode 5', 'Folge dem Mond 3', "\xff 5", 'Episode ' . str_repeat('5', 100),
        ] as $name) {
            yield 'name ' . bin2hex(substr($name, 0, 24)) => [$name];
        }
    }
}
