<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\AbsoluteEpisodeName;
use PHPUnit\Framework\TestCase;

/**
 * The numbers a player reads from a name in absolute numbers. Plex 1.43.3 read `Show - 076 - Title.mkv` beside the
 * show's other folders as S01E76, and `Season 02/Show - 104 - Title.mkv` as S02E104, on lab guest 523 on 2026-11-28.
 */
final class AbsoluteEpisodeNameTest extends TestCase
{
    private const array BOXER = ['id' => 30, 'season' => 0, 'episode' => 1, 'absolute' => 76];

    public function testANameWithoutASeasonFolderIsSeasonOne(): void
    {
        self::assertSame(
            [['id' => 30, 'season' => 1, 'episode' => 76, 'absolute' => 76]],
            AbsoluteEpisodeName::shownAs("/tv/Ippo/Hajime no Ippo (2000) - 076 - The Boxer's Fist.mkv", [self::BOXER]),
        );
    }

    public function testANameInASeasonFolderTakesTheFoldersSeason(): void
    {
        self::assertSame(
            [['id' => 31, 'season' => 2, 'episode' => 104, 'absolute' => 104]],
            AbsoluteEpisodeName::shownAs('/tv/Ippo/Season 02/Hajime no Ippo (2000) - 104 - New Challenger.mkv', [['id' => 31, 'season' => 2, 'episode' => 26, 'absolute' => 104]]),
        );
    }

    public function testAnyOtherNameKeepsItsEpisodesNumbers(): void
    {
        foreach (['/tv/Ippo/Season 00/Ippo - S00E01 - 076 - The Boxer.mkv', '/tv/Ippo/Ippo - 077 - Champion Road.mkv', '/tv/Ippo/Ippo - The Boxer.mkv'] as $path) {
            self::assertSame([self::BOXER], AbsoluteEpisodeName::shownAs($path, [self::BOXER]), $path);
        }
    }
    /**
     * A long series numbers its episodes past 999 in four digits, as `Show - 1001 - Title.mkv` does. Four digits are as
     * often a year or a resolution, so they are read only from a name that gives no three-digit number and numbers its
     * episode no other way, and a caller joins them only to an episode Sonarr gave that absolute number.
     */
    public function testFourDigitsAreReadOnlyWhereTheNameGivesNoOtherNumber(): void
    {
        self::assertSame([1001], AbsoluteEpisodeName::longOf('/tv/Long/Long Show - 1001 - The Return.mkv'));
        self::assertSame([999, 1000], AbsoluteEpisodeName::longOf('Long Show - 999-1000 - Two Parts.mkv'));
        self::assertSame([1000, 1001], AbsoluteEpisodeName::longOf('Long Show - 1000-1001.mkv'));
        foreach ([
            'Long Show - 076 - Title.mkv',
            'Long Show - 2019 - 101 - Title.mkv',
            'Long Show - S01E05 - 1001 - Title.mkv',
            'Long Show - 1x05 - 1001 Nights.mkv',
            'Long Show - Episode 5 - 1001 Nights.mkv',
            'The Daily Show - 2019-05-01 - 1001 Nights.mkv',
            'Long Show - 1080p - Title.mkv',
            'Long Show - 10001 - Title.mkv',
            'Long Show - 076-077 - Title.mkv',
        ] as $name) {
            self::assertSame([], AbsoluteEpisodeName::longOf($name), $name);
        }
        self::assertSame([1001], AbsoluteEpisodeName::heldOf('Long Show - 1001 - The Return.mkv'));
        self::assertSame([76], AbsoluteEpisodeName::heldOf('Long Show - 076 - Title.mkv'));
    }

    public function testAFourDigitNameShowsAsItsAbsoluteNumber(): void
    {
        self::assertSame(
            [['id' => 32, 'season' => 1, 'episode' => 1001, 'absolute' => 1001]],
            AbsoluteEpisodeName::shownAs('/tv/Long/Long Show - 1001 - The Return.mkv', [['id' => 32, 'season' => 21, 'episode' => 4, 'absolute' => 1001]]),
        );
        $year = ['id' => 33, 'season' => 3, 'episode' => 4, 'absolute' => 140];
        self::assertSame([$year], AbsoluteEpisodeName::shownAs('/tv/Long/Long Show - 2019 - Title.mkv', [$year]), "A year that is not the episode's absolute number changes nothing.");
    }
}
