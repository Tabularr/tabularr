<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SplitSegmentNamer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SplitSegmentNamer turns a source name and a list of episodes into the name each split
 * segment gets.
 *
 * It decides no episodes. Which episodes a file holds is {@see \App\MediaProcessing\Splitting\SplitEpisodeResolver}'s
 * question, answered from the identity chain and from `EpisodeParser`, so the rows here hand
 * the episodes in and assert only the naming.
 *
 * These are the characterization rows written against the filename parser this replaced,
 * carried over where the answer is unchanged. Three answers did change, each marked, and every
 * row about expanding a range is gone, because `EpisodeParser` owns that and
 * `EpisodeParserTest` covers it.
 */
final class SplitSegmentNamerTest extends TestCase
{
    private SplitSegmentNamer $namer;

    protected function setUp(): void
    {
        $this->namer = new SplitSegmentNamer();
    }

    /**
     * @param list<int> $episodes
     * @param list<array<string, string>>|null $expected
     */
    #[DataProvider('segmentsProvider')]
    public function testSegmentsFor(string $filename, int $season, array $episodes, ?array $expected): void
    {
        self::assertSame($expected, $this->namer->segmentsFor($filename, $season, $episodes));
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: list<int>, 3: list<array<string, string>>|null}>
     */
    public static function segmentsProvider(): iterable
    {
        yield 'two episodes, both titles' => [
            'S01E01-E02 First Title and Second Title.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'First Title'),
                self::ep('S01', 'E02', 'Second Title'),
            ],
        ];

        yield 'three episodes' => [
            'S02E05-E06-E07 A and B and C.mp4',
            2,
            [5, 6, 7],
            [
                self::ep('S02', 'E05', 'A'),
                self::ep('S02', 'E06', 'B'),
                self::ep('S02', 'E07', 'C'),
            ],
        ];

        yield 'an E-less second number is still one ordinal block' => [
            'S01E01-02 Title.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'Title'),
                // One title over two episodes fills from the front and blanks the rest.
                self::ep('S01', 'E02', ''),
            ],
        ];

        yield 'a lowercase ordinal block is found and the season comes from the caller' => [
            's01e01-e02 lower title and second.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'lower title'),
                self::ep('S01', 'E02', 'second'),
            ],
        ];

        yield 'the show name before the ordinal is the prefix' => [
            'Some Show Name S01E01-E02 First and Second.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'First', 'Some Show Name '),
                self::ep('S01', 'E02', 'Second', 'Some Show Name '),
            ],
        ];

        yield 'full release name with tag block and release group' => [
            'Farm Squad - S01E01-E02 - [HDTV-1080p][EAC3 5.1][x265] - Cubs Make a Splash and Cubs Fall Festival -TEAM.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'Cubs Make a Splash', 'Farm Squad - ', ' - [HDTV-1080p][EAC3 5.1][x265] - ', ' -TEAM'),
                self::ep('S01', 'E02', 'Cubs Fall Festival', 'Farm Squad - ', ' - [HDTV-1080p][EAC3 5.1][x265] - ', ' -TEAM'),
            ],
        ];

        // The split is positional and keeps the last (episodeCount - 1) separators, so a
        // title that itself contains " and " lands entirely in the first episode.
        yield 'more titles than episodes: extra "and"s join into the first title' => [
            'S01E01-E02 Rock and Roll and Bread and Butter.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'Rock and Roll and Bread'),
                self::ep('S01', 'E02', 'Butter'),
            ],
        ];

        yield 'titles joined with a plus sign, as Sonarr joins them' => [
            'Show - S01E01-E02 - Rock and Roll + Bread and Butter -GRP.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'Rock and Roll', 'Show - ', ' - ', ' -GRP'),
                self::ep('S01', 'E02', 'Bread and Butter', 'Show - ', ' - ', ' -GRP'),
            ],
        ];

        yield 'a plus sign inside a title joins nothing when "and" gives one title per episode' => [
            'S01E01-E02 One + One + One and Two.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'One + One + One'),
                self::ep('S01', 'E02', 'Two'),
            ],
        ];

        yield 'a plus sign inside the first title stays in it when there are more pieces than episodes' => [
            'S01E01-E02 Romeo + Juliet + Fire.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'Romeo + Juliet'),
                self::ep('S01', 'E02', 'Fire'),
            ],
        ];

        yield 'one title for three episodes leaves the rest blank' => [
            'S01E01-E03 Only One Title.mkv',
            1,
            [1, 2, 3],
            [
                self::ep('S01', 'E01', 'Only One Title'),
                self::ep('S01', 'E02', ''),
                self::ep('S01', 'E03', ''),
            ],
        ];

        yield 'three-digit episode numbers' => [
            'S01E100-E101 A and B.mkv',
            1,
            [100, 101],
            [
                self::ep('S01', 'E100', 'A'),
                self::ep('S01', 'E101', 'B'),
            ],
        ];

        yield 'single-digit source numbers are padded to two' => [
            'S01E1-E2 A and B.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', 'A'),
                self::ep('S01', 'E02', 'B'),
            ],
        ];

        yield 'the source ordinal sets the pad width' => [
            'S01E001-E002 A and B.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E001', 'A'),
                self::ep('S01', 'E002', 'B'),
            ],
        ];

        // CHANGED. The parser this replaced refused a name with nothing after its ordinal,
        // which refused the split of a genuine two-episode file. Blank titles name each
        // segment after its number alone.
        yield 'a name with nothing after its ordinal gets blank titles' => [
            'S01E01-E02.mkv',
            1,
            [1, 2],
            [
                self::ep('S01', 'E01', '', '', ''),
                self::ep('S01', 'E02', '', '', ''),
            ],
        ];

        // CHANGED. A season of three or four digits is a year-based season, which
        // `EpisodeParser` reads and the parser this replaced refused.
        yield 'a year-based season is an ordinal block' => [
            'S2009E01-E02 A and B.mkv',
            2009,
            [1, 2],
            [
                self::ep('S2009', 'E01', 'A'),
                self::ep('S2009', 'E02', 'B'),
            ],
        ];

        yield 'a 1x01 ordinal block is found' => [
            '56 Days 1x02-1x03 A and B.mkv',
            1,
            [2, 3],
            [
                self::ep('S01', 'E02', 'A', '56 Days '),
                self::ep('S01', 'E03', 'B', '56 Days '),
            ],
        ];

        yield 'a name with no ordinal at all is refused' => ['Some Movie (2019).mkv', 1, [1, 2], null];
    }

    /**
     * Only the basename is read, so a full path names the same segments as the bare filename.
     */
    /** @return iterable<string, array{string, bool}> */
    public static function multiEpisodeNames(): iterable
    {
        yield 'a range with E' => ['Show - S01E01-E02 - Title.mkv', true];
        yield 'three in a range' => ['Show - S01E01-E02-E03.mkv', true];
        yield 'two joined' => ['Show - S01E01E02 - Title.mkv', true];
        yield 'a range without E' => ['Show - S01E01-02 - Title.mkv', true];
        yield 'small letters' => ['show.s01e01-e02.mkv', true];
        yield 'a year season' => ['Show - S2009E01-E02.mkv', true];
        yield 'season x episode' => ['Show - 1x01-1x02 - Title.mkv', true];
        yield 'one episode' => ['Show - S01E01 - Title.mkv', false];
        yield 'one season x episode' => ['Show - 1x01 - Title.mkv', false];
        yield 'a bare episode range' => ['Show - E01-E02.mkv', false];
        yield 'words' => ['Show - Episodes One and Two.mkv', false];
        yield 'a resolution' => ['Show - S01E01 - 1920x1080.mkv', false];
        yield 'the folder names the range' => ['/tv/S01E01-E02/Show - S01E01.mkv', false];
    }

    /** A name holds a multi-episode format when its episode block names two or more episodes. */
    #[DataProvider('multiEpisodeNames')]
    public function testANameHoldsAMultiEpisodeFormat(string $path, bool $expected): void
    {
        self::assertSame($expected, SplitSegmentNamer::hasMultiEpisodeFormat($path));
    }

    public function testOnlyTheBasenameIsRead(): void
    {
        self::assertSame(
            $this->namer->segmentsFor('S01E01-E02 A and B.mkv', 1, [1, 2]),
            $this->namer->segmentsFor('/media/shows/Show/S01E01-E02 A and B.mkv', 1, [1, 2]),
        );
    }

    /**
     * The leftmost ordinal wins, so `S01E01` is matched whole rather than as the `E01` inside
     * it. Reading the inner `E01` would leave `S01` stranded in the prefix and write the
     * season twice.
     */
    public function testTheOrdinalBlockIsMatchedWholeRatherThanFromItsEpisodeMarker(): void
    {
        $segments = $this->namer->segmentsFor('Show S01E01-E02 A and B.mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame('Show ', $segments[0]['prefix']);
    }

    // epToString

    /** @param array<string, string> $ep */
    #[DataProvider('epToStringProvider')]
    public function testEpToString(array $ep, string $expected): void
    {
        self::assertSame($expected, $this->namer->epToString($ep));
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string}> */
    public static function epToStringProvider(): iterable
    {
        yield 'title present, space middle' => [
            self::ep('S01', 'E01', 'First Title'),
            'S01E01 First Title',
        ];

        yield 'title present, prefix and tag block preserved' => [
            self::ep('S01', 'E01', 'Cubs Make a Splash', 'Farm Squad - ', ' - [HDTV-1080p][EAC3 5.1][x265] - ', ' -TEAM'),
            'Farm Squad - S01E01 - [HDTV-1080p][EAC3 5.1][x265] - Cubs Make a Splash -TEAM',
        ];

        yield 'title present, empty middle gets a single space' => [
            self::ep('S01', 'E02', 'Hello', '', ''),
            'S01E02 Hello',
        ];

        yield 'blank title drops the trailing dash but keeps the tag block' => [
            self::ep('S01', 'E02', '', 'Show ', ' - [HDTV-1080p] - ', ' -NTS'),
            'Show S01E02 - [HDTV-1080p] -NTS',
        ];

        yield 'blank title, tag block, release group without a leading dash' => [
            // current behavior, preserved deliberately: a bare RG gains " -".
            self::ep('S01', 'E02', '', '', ' - [x265] - ', 'NTS'),
            'S01E02 - [x265] -NTS',
        ];

        yield 'blank title, no tag block: middle separators vanish' => [
            self::ep('S01', 'E02', '', 'Show ', ' - ', ' -TEAM'),
            'Show S01E02 -TEAM',
        ];

        yield 'blank title, no tag block, no release group' => [
            self::ep('S01', 'E02', '', 'Show ', ' - ', ''),
            'Show S01E02',
        ];

        // current behavior, preserved deliberately: every key is optional and an
        // empty array formats to an empty string rather than raising.
        yield 'empty array yields an empty string' => [[], ''];
    }

    /**
     * segmentsFor to epToString is the round trip the splitter relies on to name its output.
     *
     * @param list<int> $episodes
     * @param list<string> $expected
     */
    #[DataProvider('roundTripProvider')]
    public function testEpToStringRoundTripsNamedSegments(string $filename, int $season, array $episodes, array $expected): void
    {
        $segments = $this->namer->segmentsFor($filename, $season, $episodes);
        self::assertNotNull($segments);

        self::assertSame($expected, array_map(
            fn(array $ep): string => $this->namer->epToString($ep),
            $segments,
        ));
    }

    /** @return iterable<string, array{0: string, 1: int, 2: list<int>, 3: list<string>}> */
    public static function roundTripProvider(): iterable
    {
        yield 'simple pair' => [
            'S01E01-E02 First Title and Second Title.mkv',
            1,
            [1, 2],
            ['S01E01 First Title', 'S01E02 Second Title'],
        ];

        yield 'three episodes' => [
            'S02E05-E06-E07 A and B and C.mp4',
            2,
            [5, 6, 7],
            ['S02E05 A', 'S02E06 B', 'S02E07 C'],
        ];

        yield 'prefix is repeated onto every episode' => [
            'Some Show Name S01E01-E02 First and Second.mkv',
            1,
            [1, 2],
            ['Some Show Name S01E01 First', 'Some Show Name S01E02 Second'],
        ];

        yield 'full release name keeps its tag block and release group' => [
            'Farm Squad - S01E01-E02 - [HDTV-1080p][EAC3 5.1][x265] - Cubs Make a Splash and Cubs Fall Festival -TEAM.mkv',
            1,
            [1, 2],
            [
                'Farm Squad - S01E01 - [HDTV-1080p][EAC3 5.1][x265] - Cubs Make a Splash -TEAM',
                'Farm Squad - S01E02 - [HDTV-1080p][EAC3 5.1][x265] - Cubs Fall Festival -TEAM',
            ],
        ];

        // The blank second title collapses to just "S01E02". The segment is
        // named after its number alone.
        yield 'blank filled title formats to the number alone' => [
            'S01E01-02 Title.mkv',
            1,
            [1, 2],
            ['S01E01 Title', 'S01E02'],
        ];

        // The whole point of the change: a two-episode file with no titles is cut and its
        // segments are named, where the parser this replaced refused it.
        yield 'a title-less two-episode name still names both segments' => [
            '56 Days S01E20-E21.mkv',
            1,
            [20, 21],
            ['56 Days S01E20', '56 Days S01E21'],
        ];
    }

    /**
     * Build the naming shape segmentsFor returns.
     *
     * @return array<string, string>
     */
    private static function ep(
        string $season,
        string $number,
        string $title,
        string $prefix = '',
        string $middle = ' ',
        string $releaseGroup = '',
        string $absolute = '',
    ): array {
        return [
            'season'       => $season,
            'number'       => $number,
            'title'        => $title,
            'prefix'       => $prefix,
            'middle'       => $middle,
            'releaseGroup' => $releaseGroup,
            'absolute'     => $absolute,
        ];
    }

    // The remainder: middle, titles and release group

    /**
     * One title for several episodes goes to the first episode and the rest are blank.
     */
    public function testASingleTitleFillsTheFirstEpisodeAndBlanksTheRest(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E03 One Long Title.mkv', 1, [1, 2, 3]);

        self::assertNotNull($segments);
        self::assertSame(['One Long Title', '', ''], array_column($segments, 'title'));
    }

    /**
     * A stored title wins over the file name's, which Sonarr shortened with "..." here, and the
     * rest of the name keeps its tags and release group.
     */
    public function testAStoredTitleWinsOverTheShortenedFileNameTitle(): void
    {
        $segments = $this->namer->segmentsFor(
            'Otter Creek (2015) - S02E13-E15 - [WEBDL-1080p][x265] - The Pond Skater and Idas Big Boat Trip and Spot The... -G.R.P.mkv',
            2,
            [13, 14, 15],
            ['The Pond Skater', "Ida's Big Boat Trip", 'Spot The Kestrels'],
        );

        self::assertNotNull($segments);
        self::assertSame(
            [
                "Otter Creek (2015) - S02E13 - [WEBDL-1080p][x265] - The Pond Skater -G.R.P",
                "Otter Creek (2015) - S02E14 - [WEBDL-1080p][x265] - Ida's Big Boat Trip -G.R.P",
                "Otter Creek (2015) - S02E15 - [WEBDL-1080p][x265] - Spot The Kestrels -G.R.P",
            ],
            array_map($this->namer->epToString(...), $segments),
        );
    }

    /**
     * A stored title is cleaned and ended as Sonarr writes a title token, and an episode with no stored
     * title keeps the title its file name gives it.
     */
    public function testAStoredTitleIsCleanedAndAMissingOneFallsBackToTheFileName(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E02 First and Second.mkv', 1, [1, 2], ['', 'Who: The Return?']);

        self::assertNotNull($segments);
        self::assertSame(['First', 'Who - The Return'], array_column($segments, 'title'));
    }

    /**
     * An absolute range after the ordinal block belongs to it. Each part gets its own absolute
     * number at the source's width, and the tags and the title after it stay in their places.
     */
    public function testAnAbsoluteRangeGivesEachPartItsOwnNumber(): void
    {
        $segments = $this->namer->segmentsFor(
            'Ho Ri Kazane Nyo! (2003) - S01E13-E14 - 013-014 - [CMv2][SDTV][8bit][x265][AAC 2.0][JA] - Midorigawa no Asagohan da yo and Asagohan no Kayou Time da yo -TEAM.mkv',
            1,
            [13, 14],
        );

        self::assertNotNull($segments);
        self::assertSame(
            [
                'Ho Ri Kazane Nyo! (2003) - S01E13 - 013 - [CMv2][SDTV][8bit][x265][AAC 2.0][JA] - Midorigawa no Asagohan da yo -TEAM',
                'Ho Ri Kazane Nyo! (2003) - S01E14 - 014 - [CMv2][SDTV][8bit][x265][AAC 2.0][JA] - Asagohan no Kayou Time da yo -TEAM',
            ],
            array_map($this->namer->epToString(...), $segments),
        );
    }

    /** A stored absolute number wins over counting on from the range's first number. */
    public function testAStoredAbsoluteNumberWinsOverTheCount(): void
    {
        $segments = $this->namer->segmentsFor('Show - S02E01-E03 - 0025-0027 - A and B and C.mkv', 2, [1, 2, 3], [], [25, null, 30]);

        self::assertNotNull($segments);
        self::assertSame([' - 0025', ' - 0026', ' - 0030'], array_column($segments, 'absolute'));
        self::assertSame(['A', 'B', 'C'], array_column($segments, 'title'));
    }

    /** A lone number after the ordinal block opens a title rather than an absolute range. */
    public function testALoneNumberAfterTheOrdinalStaysInTheTitle(): void
    {
        $segments = $this->namer->segmentsFor('Show - S01E01-E02 - 101 Dalmatians and Cruella.mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(['', ''], array_column($segments, 'absolute'));
        self::assertSame(['101 Dalmatians', 'Cruella'], array_column($segments, 'title'));
    }

    /** One title per episode, in order. */
    public function testTitlesAndEpisodesMatchOneForOne(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E02 First and Second.mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(['First', 'Second'], array_column($segments, 'title'));
    }

    /**
     * More `and`s than episodes: the last separators are the boundaries, so the extra ones
     * stay inside the first title, rejoined with the same ` and ` they were split on.
     */
    public function testExtraAndSeparatorsStayInsideTheFirstTitle(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E02 Cats and Dogs and Sequel.mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(['Cats and Dogs', 'Sequel'], array_column($segments, 'title'));
    }

    /** The `and` split is case-insensitive and needs whitespace on both sides. */
    public function testTheAndSeparatorIsCaseInsensitiveAndNeedsWhitespace(): void
    {
        $upper = $this->namer->segmentsFor('S01E01-E02 First AND Second.mkv', 1, [1, 2]);
        self::assertNotNull($upper);
        self::assertSame(['First', 'Second'], array_column($upper, 'title'));

        // "Sandwiches" contains "and" but no whitespace around it. One title, not two.
        $inWord = $this->namer->segmentsFor('S01E01-E02 Sandwiches.mkv', 1, [1, 2]);
        self::assertNotNull($inWord);
        self::assertSame(['Sandwiches', ''], array_column($inWord, 'title'));
    }

    /**
     * The three separator shapes the remainder can take, and the release group split.
     *
     * `middle` and `releaseGroup` are handed straight back to `epToString()`, so what they
     * capture, including their whitespace, is the reconstructed filename.
     *
     * @param non-empty-string $filename
     */
    #[DataProvider('remainderShapeProvider')]
    public function testTheRemainderIsSplitIntoMiddleTitlesAndReleaseGroup(
        string $filename,
        string $middle,
        string $releaseGroup,
    ): void {
        $segments = $this->namer->segmentsFor($filename, 1, [1, 2]);

        self::assertNotNull($segments, $filename);
        self::assertSame($middle, $segments[0]['middle'], 'middle');
        self::assertSame($releaseGroup, $segments[0]['releaseGroup'], 'releaseGroup');
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function remainderShapeProvider(): array
    {
        return [
            'a plain space'      => ['S01E01-E02 A and B.mkv', ' ', ''],
            'a dash separator'   => ['S01E01-E02 - A and B.mkv', ' - ', ''],
            'tags then a dash'   => ['S01E01-E02 - [HDTV-1080p][x265] - A and B.mkv',
                ' - [HDTV-1080p][x265] - ', ''],
            'a release group'    => ['S01E01-E02 A and B -TEAM.mkv', ' ', ' -TEAM'],
            'tags and a group'   => ['S01E01-E02 - [x265] - A and B -TEAM.mkv',
                ' - [x265] - ', ' -TEAM'],
        ];
    }

    /** A trailing dashed word is the release group, and the titles before it are unaffected. */
    public function testATrailingDashedWordIsTheReleaseGroup(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E02 A and B -C.mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(['A', 'B'], array_column($segments, 'title'));
        self::assertSame(' -C', $segments[0]['releaseGroup']);
    }

    /** Trailing whitespace on the remainder is dropped before anything else looks at it. */
    public function testTrailingWhitespaceOnTheRemainderIsDropped(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E02 A and B   .mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(['A', 'B'], array_column($segments, 'title'));
        self::assertSame('', $segments[0]['releaseGroup']);
    }

    /**
     * A trailing part that names a version of the video, such as " - Extended", belongs to the
     * whole file, so every part carries it. A part without it would take the name of the same
     * episode split from a look-alike file without the word, and the second split would be
     * refused on a taken name.
     */
    public function testATrailingVersionWordGoesOnEveryPart(): void
    {
        $extended = $this->namer->segmentsFor('Fern Gully Road (2017) - S01E01-E02 - First and Second - Extended.mkv', 1, [1, 2]);
        $plain = $this->namer->segmentsFor('Fern Gully Road (2017) - S01E01-E02 - First and Second.mkv', 1, [1, 2]);

        self::assertNotNull($extended);
        self::assertNotNull($plain);
        self::assertSame(
            ['Fern Gully Road (2017) - S01E01 - First - Extended', 'Fern Gully Road (2017) - S01E02 - Second - Extended'],
            array_map($this->namer->epToString(...), $extended),
        );
        self::assertSame([], array_intersect(
            array_map($this->namer->epToString(...), $extended),
            array_map($this->namer->epToString(...), $plain),
        ), 'no part of one file takes the name of a part of the other');
    }

    /** A version phrase of two words, with the release group after it, goes on every part too. */
    public function testATrailingVersionPhraseGoesOnEveryPartBeforeTheReleaseGroup(): void
    {
        $segments = $this->namer->segmentsFor("S01E01-E02 - First and Second - Director's Cut -TEAM.mkv", 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(
            ["S01E01 - First - Director's Cut -TEAM", "S01E02 - Second - Director's Cut -TEAM"],
            array_map($this->namer->epToString(...), $segments),
        );
    }

    /**
     * A stored title says where the last episode's title ends, so whatever the name adds after
     * it goes on every part, whether or not it is a version word.
     */
    public function testAStoredTitleSaysWhereTheTrailingPartStarts(): void
    {
        $segments = $this->namer->segmentsFor('S01E01-E02 - First and Second - Fan Edit.mkv', 1, [1, 2], ['First', 'Second']);

        self::assertNotNull($segments);
        self::assertSame(['S01E01 - First - Fan Edit', 'S01E02 - Second - Fan Edit'], array_map($this->namer->epToString(...), $segments));
    }

    /** The name may hold the title as Sonarr ends it, or with its question mark, as an older rename wrote it. */
    public function testATrailingPartIsFoundAfterATitleWhoseMarksTheNameHasOrLacks(): void
    {
        foreach (['Second', 'Second!'] as $named) {
            $segments = $this->namer->segmentsFor("S01E01-E02 - First and {$named} - Fan Edit.mkv", 1, [1, 2], ['First', 'Second?']);

            self::assertNotNull($segments);
            self::assertSame(['S01E01 - First - Fan Edit', 'S01E02 - Second - Fan Edit'], array_map($this->namer->epToString(...), $segments));
        }
    }

    /**
     * Sonarr writes a colon in a title as " - ", so a dash in the last title is the title's own
     * unless a stored title or a version word says otherwise.
     */
    public function testADashInTheLastTitleStaysInThatTitle(): void
    {
        $unstored = $this->namer->segmentsFor('S01E01-E02 - Arrival and Departure - Part Two.mkv', 1, [1, 2]);
        $stored = $this->namer->segmentsFor('S01E01-E02 - Arrival and Departure - Extended.mkv', 1, [1, 2], ['Arrival', 'Departure - Extended']);

        self::assertNotNull($unstored);
        self::assertNotNull($stored);
        self::assertSame(['Arrival', 'Departure - Part Two'], array_column($unstored, 'title'));
        self::assertSame(['Arrival', 'Departure - Extended'], array_column($stored, 'title'));
    }

    /** The season is the caller's, formatted, so the filename's own spelling never reaches it. */
    public function testTheSeasonComesFromTheCallerRatherThanTheFilename(): void
    {
        $segments = $this->namer->segmentsFor('Show s1e01-e02 A and B.mkv', 1, [1, 2]);

        self::assertNotNull($segments);
        self::assertSame(['S01', 'S01'], array_column($segments, 'season'));
    }
}
