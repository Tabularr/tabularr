<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one comparison of a file name's episode title with Sonarr's title of its episode, and with
 * the title a media server shows. Two titles disagree whenever their words differ. Letter case,
 * punctuation, colons, and spacing do not count, because Sonarr's own naming writes a colon as a
 * spaced dash or a dash between dots, and a title cut short agrees with the title it starts,
 * with "..." at its end or none, because Tabularr's file name shortener writes "..." and Sonarr's
 * {Episode Title:N} cuts a title where it ends.
 */
final class EpisodeTitleAgreementTest extends TestCase
{
    /** @return array<string, array{string, list<string>}> */
    public static function agreeing(): array
    {
        return [
            'the same title'                      => ['The Quicksand Girlfriend', ['The Quicksand Girlfriend']],
            'letter case'                         => ['the quicksand GIRLFRIEND', ['The Quicksand Girlfriend']],
            'a colon Sonarr writes as a spaced dash' => ['Star Trek - The Cage', ['Star Trek: The Cage']],
            'a colon Sonarr writes as a dash between dots' => ['Star.Trek-The.Cage', ['Star Trek: The Cage']],
            'a colon Sonarr leaves out'           => ['Star Trek The Cage', ['Star Trek: The Cage']],
            'a question mark Sonarr writes as an exclamation mark' => ['Who Is It!', ['Who Is It?']],
            'apostrophes and quotes'              => ['Dont Stop', ["Don't \"Stop\""]],
            'spacing'                             => ['The  Quick sand   Girlfriend', ['The Quicksand Girlfriend']],
            'an ampersand'                        => ['Tom and Jerry', ['Tom & Jerry']],
            'accents'                             => ['Cafe Society', ['Café Society']],
            'a part number in parentheses'        => ['Maris Returns 1', ['Maris Returns (1)']],
            'a part number Sonarr writes as Part' => ['Maris Returns, Part 1', ['Maris Returns (1)']],
            'a title cut with three dots'         => ['The Unbearable Lightness of...', ['The Unbearable Lightness of Being Leonard']],
            'a title cut with an ellipsis'        => ['The Unbearable Lightness of…', ['The Unbearable Lightness of Being Leonard']],
            'a title cut with nothing at its end' => ['The Unbearable Lightness of Be', ['The Unbearable Lightness of Being Leonard']],
            'a file of two episodes, joined'      => ['Pilot (1) + Pilot (2)', ['Pilot (1)', 'Pilot (2)']],
            'a file of two parts, Sonarr\'s one title' => ['Pilot', ['Pilot (1)', 'Pilot (2)']],
            'a file of two episodes, cut'         => ['The First One + The Sec...', ['The First One', 'The Second One']],
            'titles in another script'            => ['東京', ['東京']],
            'a number with a leading zero'        => ['Episode 07', ['Episode 7']],
            'a part of a count'                   => ['Into The Hornets Nest Part 1 of 2', ["Into The Hornet's Nest (Part 1 of 2)"]],
            'a file of two episodes joined by and' => ['Be Stella My Heart and House of Lies', ['Be Stella My Heart', 'House of Lies']],
            'a file of two episodes joined by &'  => ['Be Stella My Heart & House of Lies', ['Be Stella My Heart', 'House of Lies']],
            'a part ending after a dash'          => ['Pilot - part1', ['Pilot']],
            'a part ending of pt'                 => ['Pilot pt2', ['Pilot']],
            'a part ending of cd after a dot'     => ['Pilot.cd1', ['Pilot']],
            'a part ending with a space'          => ['The Garage Deposit Part 2', ['The Garage Deposit']],
            'a part ending of a letter'           => ['Pilot - pta', ['Pilot']],
        ];
    }

    /** @param list<string> $titles */
    #[DataProvider('agreeing')]
    public function testTitlesThatDifferOnlyAsSonarrsNamingMakesThemAgree(string $fileTitle, array $titles): void
    {
        self::assertTrue(EpisodeTitleAgreement::agrees($fileTitle, $titles));
        self::assertFalse(EpisodeTitleAgreement::differs($fileTitle, $titles));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function disagreeing(): array
    {
        return [
            'another episode'                    => ['Bo Fight', ['The Quicksand Girlfriend']],
            'one word more'                      => ['The Quicksand Girlfriends', ['The Quicksand Girlfriend']],
            'one word less in the middle'        => ['The Girlfriend', ['The Quicksand Girlfriend']],
            'an article Sonarr does not write'   => ['The Pilot', ['Pilot']],
            'another part'                       => ['Maris Returns 1', ['Maris Returns (2)']],
            'a title longer than Sonarr\'s'      => ['Pilot (1)', ['Pilot']],
            'a placeholder title of the file\'s'  => ['TBA', ['The Quicksand Girlfriend']],
            'an episode number of the file\'s'    => ['Episode 2', ['The Quicksand Girlfriend']],
            'a number that is Sonarr\'s title'    => ['Pilot', ['1984']],
            'Untitled with more words of Sonarr\'s' => ['Pilot', ['Untitled Draft Ten']],
            'a file of two episodes named for the second' => ['The Second One', ['The First One', 'The Second One']],
            'three dots that cut nothing Sonarr starts with' => ['The Second...', ['The First One']],
            'a part ending on another episode\'s title' => ['Bo Fight - part1', ['The Quicksand Girlfriend']],
            'another part of an episode in two parts' => ['The Big One Part 2', ['The Big One (1)']],
            'a part ending on the start of a title' => ['The Big - part1', ['The Big One']],
        ];
    }

    /** @param list<string> $titles */
    #[DataProvider('disagreeing')]
    public function testTitlesWhoseWordsDifferDisagree(string $fileTitle, array $titles): void
    {
        self::assertFalse(EpisodeTitleAgreement::agrees($fileTitle, $titles));
        self::assertTrue(EpisodeTitleAgreement::differs($fileTitle, $titles));
    }

    /**
     * A title of Sonarr's that is only a placeholder never makes a file count as named otherwise,
     * because Rename in Sonarr would write the placeholder over a real title. It is no Same either, because it says nothing.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function sonarrPlaceholders(): array
    {
        return [
            'TBA'                         => ['Pilot', ['TBA']],
            'TBD in lower case'           => ['Pilot', ['tbd']],
            'TBC'                         => ['Pilot', ['TBC']],
            'To Be Announced'             => ['Pilot', ['To Be Announced']],
            'Untitled alone'              => ['Pilot', ['Untitled']],
            'the word and the number'     => ['Pilot', ['Episode 1']],
            'the word with a season'      => ['Pilot', ['Season 2, Episode 8']],
            'a code'                      => ['Pilot', ['S01E01']],
            'another language'            => ['Pilot', ['Folge 12']],
            'both sides placeholders'     => ['TBA', ['Episode 4']],
            'one of two episodes'         => ['The First One + The Second One', ['The First One', 'TBA']],
        ];
    }

    /** @param list<string> $titles */
    #[DataProvider('sonarrPlaceholders')]
    public function testAPlaceholderTitleOfSonarrsDoesNotDisagree(string $fileTitle, array $titles): void
    {
        self::assertFalse(EpisodeTitleAgreement::differs($fileTitle, $titles));
        self::assertFalse(EpisodeTitleAgreement::agrees($fileTitle, $titles));
    }

    /**
     * A file name that gives no title, and a title of Sonarr's that is empty, compare nothing, so
     * they neither agree nor disagree: Tabularr offers no rename and no Same chip for them.
     */
    public function testATitleThatIsMissingNeitherAgreesNorDisagrees(): void
    {
        foreach ([['', ['Pilot']], ['...', ['Pilot']], ['Pilot', []], ['Pilot', ['']], ['Pilot', ['Pilot', '']]] as [$fileTitle, $titles]) {
            self::assertFalse(EpisodeTitleAgreement::agrees($fileTitle, $titles), $fileTitle . ' against ' . implode(', ', $titles));
            self::assertFalse(EpisodeTitleAgreement::differs($fileTitle, $titles), $fileTitle . ' against ' . implode(', ', $titles));
        }
    }

    /**
     * Found on the database copy, 2026-12-12: a release group that holds an underscore, a dash, or a
     * second word stayed in the file name's title, so every file of Arthur, Castle, and Sailor Moon
     * disagreed with Sonarr's titles by the group's name alone.
     *
     * @return array<string, array{string, string}>
     */
    public static function fileNames(): array
    {
        return [
            'Sonarr\'s name of a daily file' => ['Your Home (2020) - 2020-12-04 - [CMv1][WEBDL-1080p][AAC 2.0][x265] - #YourHomeMud -TorrentResQ.mkv', '#YourHomeMud'],
            'a daily release'               => ['Some.Talk.2020.08.21.A.Guest.1080p.WEB.h264-GRP.mkv', 'A.Guest.'],
            'a daily release with no title' => ['Goedam.2020.08.21.Bluray-1080p.mkv', ''],
            'a date no calendar has'        => ['Some Talk - 2020-13-41 - A Guest.mkv', ''],
            'a group of letters'       => ['Happy Endings - S01E02 - [Bluray-1080p] - Bo Fight -GROUP.mkv', 'Bo Fight'],
            'a group with an underscore' => ['Sailor Moon (1992) - S01E04 - 004 - [DVD][10bit][x265] - Learn How to Be Skinny from Usagi -Koten_Gars.mkv', 'Learn How to Be Skinny from Usagi'],
            'a group with a dash'      => ['Yu-Gi-Oh! Duel Monsters (2000) - S01E01 - 001 - [SDTV][x265] - The Heart of the Cards -F-R.mkv', 'The Heart of the Cards'],
            'a group of two words'     => ['Castle (2009) - S01E02 - [WEBDL-1080p][EAC3 5.1][x265] - Nanny McDead -cYpHer HONE.mkv', 'Nanny McDead'],
            'a dash with spaces stays' => ['Star Trek - S01E01 - [HDTV-720p] - Star Trek - The Cage.mkv', 'Star Trek - The Cage'],
            // Tabularr writes a part's ending after Sonarr's name, release group and all, so the group comes off before it.
            'a part ending after a group' => ['666 Park Avenue (2012) - S01E06 - [CMv1][WEBDL-1080p][AC3 5.1][x265] - Diabolic -ECI - part2.mkv', 'Diabolic - part2'],
            'a part of a title stays'  => ['666 Park Avenue (2012) - S01E13 - [WEBDL-1080p][x265] - Lazarus Part 1 -ECI.mkv', 'Lazarus Part 1'],
        ];
    }

    /**
     * Each part of an episode kept as parts in Reorder Files is named as Sonarr names the episode with
     * the part's ending after it, so neither counts as named for another episode, while a part named
     * for another episode still does.
     */
    public function testAPartNamedAfterSonarrsNameIsNamedForItsEpisode(): void
    {
        $part = static fn(int $index, string $title): string => '666 Park Avenue (2012) - S01E06 - [CMv1][WEBDL-1080p][AC3 5.1][x265] - ' . $title . ' -ECI - part' . $index . '.mkv';

        self::assertFalse(\App\MetadataProvider\EpisodeMap\FileNamedOtherwise::namesOther($part(1, 'Diabolic'), ['Diabolic']));
        self::assertFalse(\App\MetadataProvider\EpisodeMap\FileNamedOtherwise::namesOther($part(2, 'Diabolic'), ['Diabolic']));
        self::assertTrue(\App\MetadataProvider\EpisodeMap\FileNamedOtherwise::namesOther($part(2, 'Downward Spiral'), ['Diabolic']));
    }

    /**
     * A media server shows an episode's whole title, so what it shows agrees with Sonarr's title only
     * when the words are the same, and a placeholder on either side agrees with nothing.
     *
     * @param list<string> $titles
     */
    #[DataProvider('shownTitles')]
    public function testAServersTitleAgreesOnlyWhenItIsSonarrsWholeTitle(string $shown, array $titles, bool $agrees): void
    {
        self::assertSame($agrees, EpisodeTitleAgreement::shownAgrees($shown, $titles));
    }

    /** @return array<string, array{string, list<string>, bool}> */
    public static function shownTitles(): array
    {
        return [
            'the same title'               => ['Star Trek: The Cage', ['Star Trek - The Cage'], true],
            'punctuation and case'         => ['who is it?', ['Who Is It!'], true],
            'two episodes joined'          => ['Pilot & The Return', ['Pilot', 'The Return'], true],
            'the start of Sonarr\'s title' => ['A Quiet', ['A Quiet Harbor'], false],
            'one digit of a number'        => ['Day 1', ['Day 10'], false],
            'a title cut with dots'        => ['A Quiet...', ['A Quiet Harbor'], false],
            'equal placeholders'           => ['Episode 3', ['Episode 3'], false],
            'Sonarr\'s placeholder'        => ['A Quiet Harbor', ['TBA'], false],
            'the server\'s placeholder'    => ['TBA', ['A Quiet Harbor'], false],
            'no title shown'               => ['', ['A Quiet Harbor'], false],
        ];
    }

    #[DataProvider('fileNames')]
    public function testTheFileNamesTitleLeavesOutTheReleaseGroup(string $fileName, string $title): void
    {
        self::assertSame($title, \App\MetadataProvider\EpisodeMap\EpisodeMatchRun::titleText($fileName));
    }
}
