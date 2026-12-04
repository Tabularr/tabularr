<?php

declare(strict_types=1);

namespace Tests\Unit\Library;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\AbsoluteEpisodeName;
use App\Library\Scanner\EpisodeParser;
use App\Library\ValueObjects\EpisodeParseResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpisodeParserTest extends TestCase
{
    private const string RANGE_PATTERN = '/S(?P<season>\d{2})E(?P<start>\d{2})-E(?P<end>\d{2})/i';

    private EpisodeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class));
    }

    // -------------------------------------------------------------------------
    // Single episode (fallback regex)
    // -------------------------------------------------------------------------

    public function testParseSingleEpisodeStandardFormat(): void
    {
        $result = $this->parser->parse('Show - S01E05.mkv');
        $this->assertSame(1, $result->getSeason());
        $this->assertSame([5], $result->getEpisodes());
    }

    public function testParseSingleEpisodeCaseInsensitive(): void
    {
        $result = $this->parser->parse('show.s03e12.mkv');
        $this->assertSame(3, $result->getSeason());
        $this->assertSame([12], $result->getEpisodes());
    }

    public function testParseSingleEpisodeWithLongEpisodeNumber(): void
    {
        $result = $this->parser->parse('Show.S01E1001.mkv');
        $this->assertSame(1, $result->getSeason());
        $this->assertSame([1001], $result->getEpisodes());
    }

    public function testParseSingleEpisodeWithYearBasedSeason(): void
    {
        // Year-based seasons (e.g. daily shows) use 4-digit season numbers.
        $result = $this->parser->parse('Pawn Stars (2009) - S2009E01 - Pilot.mkv');
        $this->assertSame(2009, $result->getSeason());
        $this->assertSame([1], $result->getEpisodes());
    }

    public function testParseSingleEpisodeWithSingleDigitSeason(): void
    {
        $result = $this->parser->parse('Show - S1E3.mkv');
        $this->assertSame(1, $result->getSeason());
        $this->assertSame([3], $result->getEpisodes());
    }

    // -------------------------------------------------------------------------
    // Episode range (custom range pattern)
    // -------------------------------------------------------------------------

    public function testParseEpisodeRange(): void
    {
        $result = $this->parser->parse('Show - S02E03-E05.mkv');
        $this->assertSame(2, $result->getSeason());
        $this->assertSame([3, 4, 5], $result->getEpisodes());
    }

    public function testParseEpisodeRangeSingleItem(): void
    {
        // Range where start == end. Single episode
        $result = $this->parser->parse('Show - S01E07-E07.mkv');
        $this->assertSame(1, $result->getSeason());
        $this->assertSame([7], $result->getEpisodes());
    }

    public function testParseEpisodeRangePreferredOverSingleMatch(): void
    {
        // "S01E03-E05" matches the range pattern first; single pattern is skipped
        $result = $this->parser->parse('Show - S01E03-E05.mkv');
        $this->assertSame([3, 4, 5], $result->getEpisodes());
    }

    public function testReadsAnAbsoluteNumberAfterASeasonEpisodeToken(): void
    {
        $result = $this->parser->parse('Show - S01E06 - 006.mkv');

        self::assertSame(1, $result->getSeason());
        self::assertSame([6], $result->getEpisodes());
        self::assertSame([6], $result->getAbsoluteNumbers());
    }

    public function testAbsoluteCaptureUsesTheCaseInsensitiveEpisodeTokenAndOnlyItsSuffix(): void
    {
        $result = $this->parser->parse('Show - 999 - s01e06 - 006.mkv');

        self::assertSame([6], $result->getEpisodes());
        self::assertSame([6], $result->getAbsoluteNumbers());
    }

    public function testReadsAbsoluteRangePositionally(): void
    {
        $result = $this->parser->parse('Show - S01E01-E03 - 001-003.mkv');

        self::assertSame([1, 2, 3], $result->getEpisodes());
        self::assertSame([1, 2, 3], $result->getAbsoluteNumbers());
    }

    public function testAbsoluteRangeHonorsDirectionAndTheSharedRangeCap(): void
    {
        $reversed = $this->parser->parse('Show - S01E01-E03 - 003-001.mkv');
        self::assertSame([], $reversed->getAbsoluteNumbers());

        $single = $this->parser->parse('Show - S01E01 - 001-001.mkv');
        self::assertSame([1], $single->getAbsoluteNumbers());

        $maximum = $this->parser->parse('Show - S01E01-E100 - 050-149.mkv');
        self::assertSame(range(50, 149), $maximum->getAbsoluteNumbers());

        $overMaximum = $this->parser->parse('Show - S01E01-E100 - 050-150.mkv');
        self::assertSame([], $overMaximum->getAbsoluteNumbers());
    }

    public function testKeepsAMismatchedAbsoluteCountVisibleToTheStorageGuard(): void
    {
        $result = $this->parser->parse('Show - S01E01-E03 - 001.mkv');

        self::assertSame([1, 2, 3], $result->getEpisodes());
        self::assertSame([1], $result->getAbsoluteNumbers());
    }

    /**
     * A range wider than MAX_RANGE_EPISODES is refused, and the plain `SxxExx` match takes over
     * with the one episode the name states.
     *
     * The cap bounds the expansion loop, which materializes every ordinal between the two
     * captures, and it bounds what Split Multi-Episode Files will cut, because that task takes
     * its episodes from here. `E0001-E9999` is 9,999 entries and 9,998 ffmpeg cuts without it.
     *
     * It uses the shipped pattern rather than this class's two-digit one, because a four-digit
     * ordinal is what makes a range that wide expressible at all.
     */
    public function testParseRefusesARangeWiderThanTheCap(): void
    {
        $result = $this->shippedPatternParser()->parse('Show - S01E0001-E9999.mkv');

        $this->assertSame(1, $result->getSeason());
        $this->assertSame([1], $result->getEpisodes(), 'the refused range falls back to the single match');
    }

    /** One episode short of the cap is a plausible whole-season name and is expanded in full. */
    public function testParseAcceptsARangeJustInsideTheCap(): void
    {
        $result = $this->shippedPatternParser()->parse('Show - S01E01-E100.mkv');

        $this->assertCount(100, $result->getEpisodes());
        $this->assertSame(1, $result->getEpisodes()[0]);
        $this->assertSame(100, $result->getEpisodes()[99]);
    }

    /** The pattern `LibraryOptionsFactory` ships, which is what a scan runs. */
    private function shippedPatternParser(): EpisodeParser
    {
        return new EpisodeParser(
            '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i',
            self::createStub(LoggerInterface::class),
        );
    }

    // -------------------------------------------------------------------------
    // No match
    // -------------------------------------------------------------------------

    public function testParseReturnsEmptyEpisodesWhenNoPatternMatches(): void
    {
        $result = $this->parser->parse('Random.File.Without.Episode.Info.mkv');
        $this->assertEmpty($result->getEpisodes());
        $this->assertNull($result->getSeason());
    }

    public function testParseEmptyStringReturnsEmpty(): void
    {
        $result = $this->parser->parse('');
        $this->assertEmpty($result->getEpisodes());
        $this->assertNull($result->getSeason());
    }

    // -------------------------------------------------------------------------
    // Returns EpisodeParseResult
    // -------------------------------------------------------------------------

    public function testParseReturnsEpisodeParseResult(): void
    {
        $result = $this->parser->parse('Show.S01E01.mkv');
        $this->assertInstanceOf(EpisodeParseResult::class, $result);
    }

    // -------------------------------------------------------------------------
    // Invalid range pattern is handled gracefully (@ suppresses warning)
    // -------------------------------------------------------------------------

    public function testInvalidRangePatternDoesNotThrow(): void
    {
        $parser = new EpisodeParser('/[invalid/', self::createStub(LoggerInterface::class));
        $result = $parser->parse('Show.S01E01.mkv');

        // Range pattern fails, falls through to the single-episode fallback
        $this->assertInstanceOf(EpisodeParseResult::class, $result);
        $this->assertSame([1], $result->getEpisodes());
    }
    // -------------------------------------------------------------------------
    // Extended notations, which a library path reads only when it asks for them
    // -------------------------------------------------------------------------

    /**
     * Strict is what this parser did before the extended notations existed, name for name.
     *
     * It is the floor under the whole feature: every install that upgrades reads exactly what
     * it read yesterday, whatever a season folder says, because nothing turns on until a
     * library path opts in. The names are the ones the extended notations would read, so a
     * default that quietly became extended fails here rather than in a library.
     */
    #[DataProvider('extendedOnlyNameProvider')]
    public function testStrictReadsNoneOfTheExtendedNotations(string $filename): void
    {
        $result = $this->parser->parse($filename);
        self::assertNull($result->getSeason(), $filename);
        self::assertSame([], $result->getEpisodes(), $filename);

        // The default argument is strict, so a caller that passes neither gets it, and a
        // season folder does not change that.
        $explicit = $this->parser->parse($filename, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, 1);
        self::assertNull($explicit->getSeason(), $filename);
        self::assertSame([], $explicit->getEpisodes(), $filename);
    }

    /** @return iterable<string, array{0: string}> */
    public static function extendedOnlyNameProvider(): iterable
    {
        foreach (['Show 1x01.mkv', 'Show E07.mkv', 'Show Ep06.mkv', 'Show - 08 - Name.mkv'] as $name) {
            yield $name => [$name];
        }
    }

    /** The one extended notation that names its own season. */
    public function testExtendedReadsOneXOneWithItsOwnSeason(): void
    {
        $result = $this->parser->parse('Show 3x07.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);

        // The name's season wins over the folder's, because the name states one.
        self::assertSame(3, $result->getSeason());
        self::assertSame([7], $result->getEpisodes());

        // And it is the one notation that needs no folder at all.
        $noFolder = $this->parser->parse('Show 3x07.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, null);
        self::assertSame(3, $noFolder->getSeason());
        self::assertSame([7], $noFolder->getEpisodes());
    }

    /** A resolution is not a season and an episode. */
    public function testExtendedDoesNotReadAResolutionAsOneXOne(): void
    {
        $result = $this->parser->parse('Show 1920x1080.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);

        self::assertNull($result->getSeason());
        self::assertSame([], $result->getEpisodes());
    }

    /** The two that take their season from the folder, because they name none. */
    #[DataProvider('eNotationProvider')]
    public function testExtendedReadsENotationWithTheFoldersSeason(string $filename, int $episode): void
    {
        $result = $this->parser->parse($filename, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 4);

        self::assertSame(4, $result->getSeason(), $filename);
        self::assertSame([$episode], $result->getEpisodes(), $filename);
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function eNotationProvider(): iterable
    {
        yield 'E07' => ['Show E07.mkv', 7];
        yield 'Ep06' => ['Show Ep06.mkv', 6];
        yield 'lowercase after a dot' => ['Show s01.e13.mkv', 13];
    }

    /**
     * The E of a quality tag is not an episode ordinal, which is what the word boundary is
     * for. EAC3 and WEBDL sit in the name of almost every file a media manager writes.
     */
    #[DataProvider('qualityTagProvider')]
    public function testExtendedDoesNotReadAQualityTagAsAnEpisode(string $filename): void
    {
        $result = $this->parser->parse($filename, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);

        self::assertSame([], $result->getEpisodes(), $filename);
    }

    /** @return iterable<string, array{0: string}> */
    public static function qualityTagProvider(): iterable
    {
        yield 'EAC3' => ['Show [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv'];
        yield 'an underscore is a word character' => ['Show S01_E14.mkv'];
    }

    /** The anime shape, delimited by a spaced hyphen and whitespace or the end of the name. */
    #[DataProvider('hyphenNotationProvider')]
    public function testExtendedReadsTheSpacedHyphenNotation(string $filename, int $episode): void
    {
        $result = $this->parser->parse($filename, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 2);

        self::assertSame(2, $result->getSeason(), $filename);
        self::assertSame([$episode], $result->getEpisodes(), $filename);
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function hyphenNotationProvider(): iterable
    {
        yield 'between two hyphens' => ['Show - 08 - Name.mkv', 8];
        yield 'before a bracketed tag' => ['[Group] Show - 09 [1080p][ABCD1234].mkv', 9];
        yield 'at the end of the name' => ['Show - 07.mkv', 7];
    }

    /**
     * Three digits are refused, and that refusal is the whole guard on this notation.
     *
     * `56 Days - 104.mkv` is a title with an absolute number in it. Reading it as episode 104
     * of whatever season the folder says is a fabrication, and an empty column is better.
     */
    #[DataProvider('absoluteNumberProvider')]
    public function testExtendedRefusesTheNumbersThatNameNoEpisode(string $filename): void
    {
        $result = $this->parser->parse($filename, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);

        self::assertNull($result->getSeason(), $filename);
        self::assertSame([], $result->getEpisodes(), $filename);
    }

    /**
     * A name in absolute numbers gives them under both notations, with a season folder or without, and
     * never an episode, so it joins only an episode Sonarr gave that absolute number.
     */
    public function testAnAbsoluteNumberIsReadUnderEitherNotationAndNamesNoEpisode(): void
    {
        foreach ([
            [SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, 1],
            [SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, null],
            [SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, null],
            [SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1],
        ] as [$notations, $folder]) {
            $result = $this->parser->parse('56 Days - 104.mkv', $notations, $folder);
            self::assertSame([null, [], [104]], [$result->getSeason(), $result->getEpisodes(), $result->getAbsoluteNumbers()], $notations . ' ' . var_export($folder, true));

            $titled = $this->parser->parse("Hajime no Ippo (2000) - 076 - The Boxer's Fist.mkv", $notations, $folder);
            self::assertSame([null, [], [76]], [$titled->getSeason(), $titled->getEpisodes(), $titled->getAbsoluteNumbers()], $notations . ' ' . var_export($folder, true));
        }
        self::assertSame([76, 77], $this->parser->parse('Show - 076-077 - Two Parts.mkv')->getAbsoluteNumbers());
    }

    /**
     * Names that number their episode another way before a title that begins with three digits, and
     * names whose number has four digits, which the parser never reads because they are as often a
     * year or a resolution. AbsoluteEpisodeNameTest covers the four digits a long series uses past
     * 999, which join only an episode Sonarr gave that absolute number.
     *
     * @return iterable<string, array{string}>
     */
    public static function namesWithNoAbsoluteNumber(): iterable
    {
        yield 'a date before a title that begins with a number' => ['The Daily Show - 2019-05-01 - 100 Days In.mkv'];
        yield 'a dotted date before a title that begins with a number' => ['The Daily Show - 2019.05.01 - 100 Days In.mkv'];
        yield 'a season and episode joined by x' => ['Show - 1x05 - 220 Volts.mkv'];
        yield 'an episode word and number' => ['Show - Episode 5 - 100 Days.mkv'];
        yield 'a short episode word and number' => ['Show - Ep05 - 100 Days.mkv'];
        yield 'a year' => ['Show - 2019 - Title.mkv'];
        yield 'a year at the end' => ['Show - 1999.mkv'];
        yield 'a resolution of four digits' => ['Show - 1080 - Title.mkv'];
        yield 'a resolution with its letter' => ['Show - 720p - Title.mkv'];
        yield 'a number of four digits' => ['Show - 1001 - Title.mkv'];
    }

    /** A number that is not the name's own numbering joins no episode, under either notation. */
    #[DataProvider('namesWithNoAbsoluteNumber')]
    public function testANameNumberedAnotherWayGivesNoAbsoluteNumber(string $filename): void
    {
        foreach ([SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED] as $notations) {
            foreach ([null, 1] as $folder) {
                $result = $this->parser->parse($filename, $notations, $folder);
                if ($result->getEpisodes() === []) {
                    self::assertSame([], $result->getAbsoluteNumbers(), $filename . ' ' . $notations . ' ' . var_export($folder, true));
                }
            }
        }
        self::assertSame([], AbsoluteEpisodeName::of($filename), $filename);
    }

    /** A title after the absolute number may hold any numbering of its own, and a year before it is the show's. */
    public function testANumberingAfterTheAbsoluteNumberIsPartOfTheTitle(): void
    {
        self::assertSame([76], AbsoluteEpisodeName::of('Show - 076 - Episode 76.mkv'));
        self::assertSame([76], AbsoluteEpisodeName::of('Show - 076 - 2019-05-01.mkv'));
        self::assertSame([101], AbsoluteEpisodeName::of('Show - 2019 - 101 - Title.mkv'));
        self::assertSame([76], AbsoluteEpisodeName::of('Naruto - Shippuden - 076 - Title.mkv'));
    }

    #[DataProvider('absoluteFalsePositiveProvider')]
    public function testDoesNotReadTechnicalOrYearTokensAsAbsolute(string $filename): void
    {
        $result = $this->parser->parse(
            $filename,
            SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED,
            1,
        );

        self::assertSame([], $result->getAbsoluteNumbers(), $filename);
    }

    /** @return iterable<string, array{0: string}> */
    public static function absoluteFalsePositiveProvider(): iterable
    {
        yield 'resolution' => ['Show S01E01 1920x1080.mkv'];
        yield 'quality tags' => ['Show S01E01 [WEBDL][EAC3].mkv'];
        yield 'title year' => ['Show (2026) S01E01.mkv'];
    }

    /** @return iterable<string, array{0: string}> */
    public static function absoluteNumberProvider(): iterable
    {
        yield 'an absolute number' => ['56 Days - 104.mkv'];
        yield 'a padded number' => ['56 Days - 010.mkv'];
        yield 'a date' => ['56 Days 2026-01-15.mkv'];
        yield 'a bare number' => ['11.mkv'];
        yield 'a spelled-out episode' => ['Episode 5.mkv'];
    }

    /**
     * Without a season folder there is no season to give a notation that names none, so the
     * file stays unparsed rather than being assigned a season nothing states.
     */
    #[DataProvider('seasonlessNotationProvider')]
    public function testExtendedParsesNothingWithoutASeasonFolder(string $filename): void
    {
        $result = $this->parser->parse($filename, SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, null);

        self::assertNull($result->getSeason(), $filename);
        self::assertSame([], $result->getEpisodes(), $filename);
    }

    /** @return iterable<string, array{0: string}> */
    public static function seasonlessNotationProvider(): iterable
    {
        yield 'E07' => ['Show E07.mkv'];
        yield 'Ep06' => ['Show Ep06.mkv'];
        yield 'spaced hyphen' => ['Show - 08 - Name.mkv'];
    }

    /**
     * The order the notations are tried in, which is the design rather than a convenience.
     *
     * `SxxExx` outranks every extended one, and `1x01` outranks the two that need the folder,
     * so a name carrying more than one form is read by the most specific of them.
     */
    public function testTheStrictNotationsStillWinOverTheExtendedOnes(): void
    {
        // Both an SxxExx and a spaced-hyphen number. SxxExx wins.
        $strictFirst = $this->parser->parse('Show S05E02 - 09 - Name.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);
        self::assertSame(5, $strictFirst->getSeason());
        self::assertSame([2], $strictFirst->getEpisodes());

        // Both a 1x01 and an E-notation. 1x01 wins, and brings its own season.
        $ownSeasonFirst = $this->parser->parse('Show 3x07 E11.mkv', SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED, 1);
        self::assertSame(3, $ownSeasonFirst->getSeason());
        self::assertSame([7], $ownSeasonFirst->getEpisodes());
    }
    /**
     * A range past the cap, such as a year or a resolution after a hyphen, is refused with a
     * warning when the scan reads the name, and a quiet read, which the span check makes on every
     * later scan of the unchanged file, refuses it without saying it again.
     */
    public function testARefusedRangeIsSaidOnlyByAReadThatIsNotQuiet(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('Refusing episode range'));
        // The link `-` and a number, as the shipped pattern reads `S01E04-05`.
        $parser = new EpisodeParser('/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-(?P<end>\d{1,4})(?!\d)/i', $logger);

        foreach (['Show - S01E04-2019.mkv', 'Show - S01E04-1080.mkv'] as $name) {
            self::assertSame([4], $parser->parse($name, quiet: true)->getEpisodes(), $name);
        }
        self::assertSame([4], $parser->parse('Show - S01E04-2019.mkv')->getEpisodes());
    }
}
