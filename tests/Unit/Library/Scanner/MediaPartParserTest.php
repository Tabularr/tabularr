<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Library\Scanner\MediaPartParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaPartParserTest extends TestCase
{
    /**
     * Each case is a folder Plex 1.43.3 scanned on 2026-10-29, the first file its subject and
     * the rest its siblings, with the part Plex's stack gives the subject.
     *
     * @param list<string> $siblings
     */
    #[DataProvider('plexStackProvider')]
    public function testAMoviePartFollowsPlexsStack(string $basename, array $siblings, int $part): void
    {
        $parser = new MediaPartParser();

        self::assertSame($part, $parser->stackPart($basename, $siblings, MediaKind::Movie));
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: int}> */
    public static function plexStackProvider(): iterable
    {
        yield 'a lone Part 2 is the whole film' => ['Brisk Talon Part 2 (2013).mkv', [], 1];
        yield 'a lone cd2 is the whole film' => ['Fenn Rook (1937) - cd2.mkv', [], 1];
        yield 'cd' => ['Orvel Mint (1931) - cd2.mkv', ['Orvel Mint (1931) - cd1.mkv'], 2];
        yield 'Part with a space' => ['Pell Ardo (1932) - Part 2.mkv', ['Pell Ardo (1932) - Part 1.mkv'], 2];
        yield 'pt' => ['Ystra Lom (1933) - pt2.mkv', ['Ystra Lom (1933) - pt1.mkv'], 2];
        yield 'disc' => ['Dovo Kinn (1934) - disc2.mkv', ['Dovo Kinn (1934) - disc1.mkv'], 2];
        yield 'disk' => ['Harl Esk (1935) - disk2.mkv', ['Harl Esk (1935) - disk1.mkv'], 2];
        yield 'dvd' => ['Wint Oru (1936) - dvd2.mkv', ['Wint Oru (1936) - dvd1.mkv'], 2];
        yield 'uppercase words' => ['Jax Lorn (1991) - PT2.mkv', ['Jax Lorn (1991) - PT1.mkv'], 2];
        yield 'no separator' => ['Mirro Tash (1944)cd2.mkv', ['Mirro Tash (1944)cd1.mkv'], 2];
        yield 'two spaces' => ['Cato Eln (1982) - part  2.mkv', ['Cato Eln (1982) - part  1.mkv'], 2];
        yield 'a dot before the word' => ['Dex Morl (1962).cd2.mkv', ['Dex Morl (1962).cd1.mkv'], 2];
        yield 'an underscore before the word' => ['Kael_Durn_(1945)_part2.mkv', ['Kael_Durn_(1945)_part1.mkv'], 2];
        yield 'a word inside a longer word' => ['Olin Depart2 (1977).mkv', ['Olin Depart1 (1977).mkv'], 2];
        yield 'a padded index' => ['Gile Hux (1965) - cd02.mkv', ['Gile Hux (1965) - cd01.mkv'], 2];
        yield 'letters' => ['Nera Volk (1946) - partb.mkv', ['Nera Volk (1946) - parta.mkv'], 2];
        yield 'letters as far as h' => ['Eno Gath (1985) - parth.mkv', ['Eno Gath (1985) - partg.mkv'], 8];
        yield 'a digit beside a letter' => ['Moe Oxt (1994) - cdb.mkv', ['Moe Oxt (1994) - cd1.mkv'], 2];
        yield 'a letter after the index' => ['Gus Ivar (1987) - cd2x.mkv', ['Gus Ivar (1987) - cd1x.mkv'], 2];
        yield 'the token mid-name' => ['Tovar Hask Part 2 (1940).mkv', ['Tovar Hask Part 1 (1940).mkv'], 2];
        yield 'Radarr names with the token in the title' => ['Rhea Sol Part 2 (1973) [Bluray-1080p].mkv', ['Rhea Sol Part 1 (1973) [Bluray-1080p].mkv'], 2];
        yield 'text after the index' => ['Kiro Lunt (1968) - Part 2 of 2.mkv', ['Kiro Lunt (1968) - Part 1 of 2.mkv'], 2];
        yield 'no part 1' => ['Grand Ulvo {tmdb-1} [WEBDL-1080p][AAC 2.0] -RSG-part2.mkv', ['Grand Ulvo {tmdb-1} [WEBDL-1080p][AAC 2.0] -RSG-part3.mkv'], 2];
        yield 'a gap' => ['Quill Marr (1951) - cd3.mkv', ['Quill Marr (1951) - cd1.mkv'], 3];
        yield 'nine parts' => ['Oda Quin (1996) - cd9.mkv', ['Oda Quin (1996) - cd1.mkv', 'Oda Quin (1996) - cd8.mkv'], 9];
        yield 'a version beside a stack' => ['Rovan Tels (1942).mkv', ['Rovan Tels (1942) - cd1.mkv', 'Rovan Tels (1942) - cd2.mkv'], 1];
        yield 'a part beside a version' => ['Rovan Tels (1942) - cd2.mkv', ['Rovan Tels (1942).mkv', 'Rovan Tels (1942) - cd1.mkv'], 2];
        yield 'the word case differs' => ['Elsa Fyn (1963) - cd2.mkv', ['Elsa Fyn (1963) - CD1.mkv'], 1];
        yield 'the title case differs' => ['ren tamm (1999) - cd2.mkv', ['Ren Tamm (1999) - cd1.mkv'], 1];
        yield 'the words differ' => ['Vex Wim (1975) - part2.mkv', ['Vex Wim (1975) - cd1.mkv'], 1];
        yield 'text differs after the index' => ['Lorr Penn (1948) - cd2 [1080p].mkv', ['Lorr Penn (1948) - cd1.mkv'], 1];
        yield 'text differs before the token' => ['Bram Ollo (1949) [1080p] - cd2.mkv', ['Bram Ollo (1949) [720p] - cd1.mkv'], 1];
        yield 'titles differ after the index' => ['Kesh Amar Part 2 Beta (1941).mkv', ['Kesh Amar Part 1 Alpha (1941).mkv'], 1];
        yield 'qualities differ' => ['Rune Sev Part 2 (1976) [WEBDL-1080p].mkv', ['Rune Sev Part 1 (1976) [Bluray-1080p].mkv'], 1];
        yield 'extensions differ' => ['Lea Nunn (1993) - cd2.mp4', ['Lea Nunn (1993) - cd1.mkv'], 1];
        yield 'a dot after the word' => ['Abel Cro (1980) - cd.2.mkv', ['Abel Cro (1980) - cd.1.mkv'], 1];
        yield 'an underscore after the word' => ['Bea Dun (1981) - cd_2.mkv', ['Bea Dun (1981) - cd_1.mkv'], 1];
        yield 'a hyphen after the word' => ['Tamo Ulf (1974) - pt-2.mkv', ['Tamo Ulf (1974) - pt-1.mkv'], 1];
        yield 'two digits' => ['Cyne Halo (1961) - part11.mkv', ['Cyne Halo (1961) - part10.mkv'], 1];
        yield 'one digit and two' => ['Zeno Fript (1952) - part9.mkv', ['Zeno Fript (1952) - part10.mkv'], 1];
        yield 'two zeros' => ['Hale Jom (1988) - cd002.mkv', ['Hale Jom (1988) - cd001.mkv'], 1];
        yield 'index 0' => ['Dara Fol (1984) - cd1.mkv', ['Dara Fol (1984) - cd0.mkv'], 1];
        yield 'bare letters' => ['Ivo Rask (1950) - b.mkv', ['Ivo Rask (1950) - a.mkv'], 1];
        yield 'bare numbers' => ['Yarn Zell (1979) - 2.mkv', ['Yarn Zell (1979) - 1.mkv'], 1];
        yield 'letters past h' => ['Pax Rull (1997) - party.mkv', ['Pax Rull (1997) - partx.mkv'], 1];
    }

    /**
     * Each case is a show the TV scanner of Plex 1.43.5 read on 2026-11-17, the first file its
     * subject and the rest its siblings, with the part Plex's stack gives the subject.
     *
     * @param list<string> $siblings
     */
    #[DataProvider('plexEpisodeStackProvider')]
    public function testAnEpisodePartFollowsPlexsStack(string $basename, array $siblings, int $part): void
    {
        self::assertSame($part, (new MediaPartParser())->stackPart($basename, $siblings, MediaKind::Series));
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: int}> */
    public static function plexEpisodeStackProvider(): iterable
    {
        yield 'pt, the form Plex documents' => ['Arvo Den - s01e01 - pt2.mkv', ['Arvo Den - s01e01 - pt1.mkv'], 2];
        yield 'part' => ['Brell Oak - s01e01 - part2.mkv', ['Brell Oak - s01e01 - part1.mkv'], 2];
        yield 'cd' => ['Cosk Vey - s01e01 - cd2.mkv', ['Cosk Vey - s01e01 - cd1.mkv'], 2];
        yield 'disc' => ['Dyle Marn - s01e01 - disc2.mkv', ['Dyle Marn - s01e01 - disc1.mkv'], 2];
        yield 'disk' => ['Eska Lund - s01e01 - disk2.mkv', ['Eska Lund - s01e01 - disk1.mkv'], 2];
        yield 'dvd' => ['Fenwy Tor - s01e01 - dvd2.mkv', ['Fenwy Tor - s01e01 - dvd1.mkv'], 2];
        yield 'Part and a space' => ['Gorr Pell - s01e01 - Part 2.mkv', ['Gorr Pell - s01e01 - Part 1.mkv'], 2];
        yield 'a dot before the word' => ['Lavo Prin - s01e01.pt2.mkv', ['Lavo Prin - s01e01.pt1.mkv'], 2];
        yield 'an underscore before the word' => ['Mesk Ural - s01e01_pt2.mkv', ['Mesk Ural - s01e01_pt1.mkv'], 2];
        yield 'a space before the word' => ['Norv Aste - s01e01 pt2.mkv', ['Norv Aste - s01e01 pt1.mkv'], 2];
        yield 'nothing before the word' => ['Olla Brisk - s01e01pt2.mkv', ['Olla Brisk - s01e01pt1.mkv'], 2];
        yield 'a comma before the word' => ['Pern Ivy - s01e01, Part 2.mkv', ['Pern Ivy - s01e01, Part 1.mkv'], 2];
        yield 'a title before the marker' => ['Quor Dant - s01e01 - The Garage Deposit Part 2.mkv', ['Quor Dant - s01e01 - The Garage Deposit Part 1.mkv'], 2];
        yield 'a title and a dash before the marker' => ['Rusk Ellen - s01e01 - The Garage Deposit - pt2.mkv', ['Rusk Ellen - s01e01 - The Garage Deposit - pt1.mkv'], 2];
        yield 'the marker mid-name' => ['Sorn Ivel - s01e01 - Part 2 Surfing.mkv', ['Sorn Ivel - s01e01 - Part 1 Surfing.mkv'], 2];
        yield 'the marker mid-name in a Sonarr name' => [
            'Tamm Oryx (2015) - S01E01 - [WEBDL-1080p][AC3 5.1][x265] - The Dreadtrux Part 2 -SiGMA.mkv',
            ['Tamm Oryx (2015) - S01E01 - [WEBDL-1080p][AC3 5.1][x265] - The Dreadtrux Part 1 -SiGMA.mkv'],
            2,
        ];
        yield 'text after the marker' => ['Ulve Carr - s01e01 - pt2 - Intro.mkv', ['Ulve Carr - s01e01 - pt1 - Intro.mkv'], 2];
        yield 'Part N of 2' => ['Vint Ardo - s01e01 - Wandering Fisherman Part 2 of 2.mkv', ['Vint Ardo - s01e01 - Wandering Fisherman Part 1 of 2.mkv'], 2];
        yield 'letters' => ['Zell Amon - s01e01 - ptb.mkv', ['Zell Amon - s01e01 - pta.mkv'], 2];
        yield 'a padded index' => ['Abri Coln - s01e01 - pt02.mkv', ['Abri Coln - s01e01 - pt01.mkv'], 2];
        yield 'no part 1' => ['Cren Yoll - s01e01 - pt3.mkv', ['Cren Yoll - s01e01 - pt2.mkv'], 3];
        yield 'three parts' => ['Dask Imre - s01e01 - pt3.mkv', ['Dask Imre - s01e01 - pt1.mkv', 'Dask Imre - s01e01 - pt2.mkv'], 3];
        yield 'a multi-episode file in parts' => ['Elm Varo - s01e01-e02 - pt2.mkv', ['Elm Varo - s01e01-e02 - pt1.mkv'], 2];
        yield 'a version beside a stack' => ['Ivor Selm - s01e01.mkv', ['Ivor Selm - s01e01 - pt1.mkv', 'Ivor Selm - s01e01 - pt2.mkv'], 1];
        yield 'a part beside a version' => ['Ivor Selm - s01e01 - pt2.mkv', ['Ivor Selm - s01e01.mkv', 'Ivor Selm - s01e01 - pt1.mkv'], 2];
        yield 'a lone pt2' => ['Fask Orin - s01e01 - pt2.mkv', [], 1];
        yield 'a lone Part 6' => ['Hiro Venn - s01e06 - Part 6.mkv', [], 1];
        yield 'another episode named Part 1' => ['Gell Tamo - s01e02 - The Breakup Part 2.mkv', ['Gell Tamo - s01e01 - The Breakup Part 1.mkv'], 1];
        yield 'Pt.N' => ['Hask Ime - s01e01 - Pt.2.mkv', ['Hask Ime - s01e01 - Pt.1.mkv'], 1];
        yield 'Pt. N' => ['Ilro Vash - s01e01 - Pt. 2.mkv', ['Ilro Vash - s01e01 - Pt. 1.mkv'], 1];
        yield 'a hyphen after the word' => ['Jaro Quell - s01e01 - pt-2.mkv', ['Jaro Quell - s01e01 - pt-1.mkv'], 1];
        yield 'an underscore after the word' => ['Kemm Ostra - s01e01 - pt_2.mkv', ['Kemm Ostra - s01e01 - pt_1.mkv'], 1];
        yield 'text differs before the marker' => ['Wesk Pola - s01e01 - Ending - pt2.mkv', ['Wesk Pola - s01e01 - Intro - pt1.mkv'], 1];
        yield 'extensions differ' => ['Xand Rell - s01e01 - pt2.mp4', ['Xand Rell - s01e01 - pt1.mkv'], 1];
        yield 'the word case differs' => ['Yorr Teska - s01e01 - pt2.mkv', ['Yorr Teska - s01e01 - PT1.mkv'], 1];
        yield 'one digit and two' => ['Bosk Hira - s01e01 - part9.mkv', ['Bosk Hira - s01e01 - part10.mkv'], 1];
    }

    /**
     * Names from the second purge's production scan, which stored each as part 2 or later with
     * no part 1. Each is one whole episode, its siblings the other videos of its season folder.
     *
     * @param list<string> $siblings
     */
    #[DataProvider('productionEpisodeTitleProvider')]
    public function testAnEpisodeTitleNamingAPartIsOneWholeEpisode(string $basename, array $siblings): void
    {
        self::assertSame(1, (new MediaPartParser())->stackPart($basename, $siblings, MediaKind::Series));
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function productionEpisodeTitleProvider(): iterable
    {
        yield 'the episode before is Part 1' => [
            'Townhall (1988) - S07E22 - [CMv1 HDTV-720p][AAC 2.0][x265] - The Garage Deposit Part 2.mkv',
            [
                'Townhall (1988) - S07E21 - [CMv1 HDTV-720p][AAC 2.0][x265] - The Garage Deposit Part 1.mkv',
                'Townhall (1988) - S07E23 - [HDTV-720p][AAC 2.0][x265] - The Long Out.mkv',
            ],
        ];
        yield 'no Part 1 in the folder' => [
            'Willow Corner (2000) - S01E17 - [NYX3][WEBDL-1080p][EAC3 2.0][x265] - The Breakup Part 2 -GroupHD.mkv',
            [
                'Willow Corner (2000) - S01E16 - [NYX3][WEBDL-1080p][EAC3 2.0][x265] - Rain-Crossed Harbor and Other Strangers -GroupHD.mkv',
                'Willow Corner (2000) - S01E18 - [NYX3][WEBDL-1080p][EAC3 2.0][x265] - The Third Madison -GroupHD.mkv',
            ],
        ];
        yield 'Part N at the very end' => ['The Real Landladies of Evening Hills (2010) - S06E23 - [CMv1][SDTV][AAC 2.0][x265] - Reunion Part 3.mkv', []];
        yield 'the whole title is Part N' => ['Shoreline (2015) - S01E06 - [HDTV-1080p][AC3 5.1][x265] - Part 6.mkv', []];
        yield 'Part N before a release group' => ['Escape at Silverton (2018) - S01E02 - [AMZN CMv2][WEBDL-1080p][EAC3 5.1][x265] - Part 2 -GRP.mkv', []];
        yield 'Part N of 2' => ['Ka-Ri-No! Duel Champion (2000) - S02E20 - 069 - [CMv1][SDTV][8bit][x265][Vorbis 2.0][JA] - Wandering Fisherman Part 2 of 2 -G-P.mkv', []];
        yield 'Part N opening the title' => ['Lin Lin (2014) - S01E33 - [CMv1][HDTV-720p][AAC 2.0][x265] - Part 6 Battle of Harlow 1.mkv', []];
        yield 'Pt.N' => ['Detective Riverside (2020) - S01E08 - [CMv1][HDTV-1080p][AAC 2.0][x265] - Yue Liang De Lu Zi Pt.4.mkv', []];
        yield 'Pt.N mid-title' => ['I Cook Alone (2013) - S2021E415 - [CMv1][WEBDL-720p][AAC 2.0][x265] - Corner Market Is Successful Pt.2 -GRP.mkv', []];
    }

    /** A true split episode named the way Plex documents it, and the same shape on a production name. */
    public function testATrueSplitEpisodeIsTwoParts(): void
    {
        $parser = new MediaPartParser();
        $documentedOne = "Grey's Anatomy (2005) - s01e01 - pt1.avi";
        $documentedTwo = "Grey's Anatomy (2005) - s01e01 - pt2.avi";
        $one = 'Townhall (1988) - S07E22 - [CMv1 HDTV-720p][AAC 2.0][x265] - The Garage Deposit Part 1.mkv';
        $two = 'Townhall (1988) - S07E22 - [CMv1 HDTV-720p][AAC 2.0][x265] - The Garage Deposit Part 2.mkv';

        self::assertSame(1, $parser->stackPart($documentedOne, [$documentedTwo], MediaKind::Series));
        self::assertSame(2, $parser->stackPart($documentedTwo, [$documentedOne], MediaKind::Series));
        self::assertSame(1, $parser->stackPart($one, [$two], MediaKind::Series));
        self::assertSame(2, $parser->stackPart($two, [$one], MediaKind::Series));
    }

    /**
     * Plex's music scanner stacked none of the songs the lab gave it on 2026-11-17, not even a
     * `pt1` and `pt2` pair that stacks as video, so a song is never a part.
     */
    public function testASongIsNeverAPart(): void
    {
        $parser = new MediaPartParser();

        self::assertSame(1, $parser->stackPart('11 - A Dozen Roses, Part 2.mp3', ['01 - A Dozen Roses, Part 1.mp3', '15 - A Dozen Roses, Part 3.mp3'], MediaKind::Music));
        self::assertSame(1, $parser->stackPart('44 - Oobu Joobu, Part 5.mp3', ['43 - Oobu Joobu, Part 4.mp3'], MediaKind::Music));
        self::assertSame(1, $parser->stackPart('01 - Morning Song - pt2.mp3', ['01 - Morning Song - pt1.mp3'], MediaKind::Music));
        self::assertFalse($parser->mayStack('01 - Morning Song - pt2.mp3', MediaKind::Music));
    }

    public function testOnlyANameWithAnIndexMayStack(): void
    {
        $parser = new MediaPartParser();

        self::assertTrue($parser->mayStack('Orvel Mint (1931) - cd1.mkv', MediaKind::Movie));
        self::assertTrue($parser->mayStack('Harry Potter and the Deathly Hallows Part 2 (2011).mkv', MediaKind::Movie));
        self::assertFalse($parser->mayStack('Metropolis (1927).mkv', MediaKind::Movie));
        self::assertFalse($parser->mayStack('Zeno Fript (1952) - part10.mkv', MediaKind::Movie));
        self::assertTrue($parser->mayStack('Cosk Vey - s01e01 - cd2.mkv', MediaKind::Series));
        self::assertFalse($parser->mayStack('Hask Ime - s01e01 - Pt.2.mkv', MediaKind::Series));
    }

    /** @param list<string> $prefixes */
    #[DataProvider('stackPrefixes')]
    public function testTheStackPrefixIsWhatTheNameHoldsBeforeItsIndex(string $basename, array $prefixes): void
    {
        self::assertSame($prefixes, (new MediaPartParser())->stackPrefixes($basename, MediaKind::Movie));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function stackPrefixes(): iterable
    {
        yield 'a digit' => ['Dune (1984) - cd2.mkv', ['Dune (1984) - cd']];
        yield 'a digit with a leading zero' => ['Dune (1984) - cd02.mkv', ['Dune (1984) - cd0']];
        yield 'part 1 itself' => ['Dune (1984) - pt1.mkv', ['Dune (1984) - pt']];
        yield 'two indexes' => ['Harry Potter Part 1 (2010) - cd2.mkv', ['Harry Potter Part ', 'Harry Potter Part 1 (2010) - cd']];
        yield 'no index' => ['Dune (1984).mkv', []];
        yield 'an edition tag' => ['Kill Bill (2003) {edition-Part 2}.mkv', []];
    }

    public function testTheJoinedStemIsTheNameTheStackedPartsShare(): void
    {
        $parser = new MediaPartParser();

        self::assertSame('Dune (1984)', $parser->joinedStemAmong('Dune (1984) - cd1.mkv', ['Dune (1984) - cd2.mkv', 'Heat (1995).mkv'], MediaKind::Movie));
        self::assertSame('Dune (1984) Remux', $parser->joinedStemAmong('Dune (1984) cd2 Remux.mkv', ['Dune (1984) cd3 Remux.mkv'], MediaKind::Movie));
        self::assertNull($parser->joinedStemAmong('Dune (1984) - cd1.mkv', ['Dune (1984) - cd2.avi'], MediaKind::Movie), 'Parts stack only in the same container.');
        self::assertNull($parser->joinedStemAmong('Harry Potter Part 2 (2011).mkv', [], MediaKind::Movie));
    }

    /** @param list<string> $stems */
    #[DataProvider('stemsWithoutPart')]
    public function testTheStemWithoutThePartIsTheWholeFilmsName(string $basename, array $stems): void
    {
        self::assertSame($stems, (new MediaPartParser())->stemsWithoutPart($basename, MediaKind::Movie));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function stemsWithoutPart(): iterable
    {
        yield 'a part after a spaced hyphen' => ['Dune (1984) - cd1.mkv', ['Dune (1984)']];
        yield 'a part between words' => ['Dune (1984) cd2 Remux.mkv', ['Dune (1984) Remux']];
        yield 'a part in brackets' => ['Dune (1984) [Part 2].mkv', ['Dune (1984)']];
        yield 'no index' => ['Dune (1984).mkv', []];
    }
}
