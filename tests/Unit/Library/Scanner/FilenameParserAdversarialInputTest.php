<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\TitleMetadataParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * What the four filename parsers do with names nobody sane would produce.
 *
 * A filename is external input in the fullest sense: it was typed by a stranger, or
 * produced by a release group, or is the residue of a half-finished rename. It reaches
 * these four parsers before anything else in the app has looked at it, and what they
 * return becomes durable identity. An episode's membership, a title row, a track's
 * ordinal, a part number. Two failure modes matter, and only one of them is visible:
 *
 *  - Dying. A `preg_match` on a pattern the user configured, a 100,000-character
 *    name, a byte sequence that is not UTF-8. Loud, and caught by the first scan.
 *  - Inventing. A thirty-digit run cast to `int` saturates at `PHP_INT_MAX` and
 *    becomes a part number, a TVDB id, a cue index that all *look* real. A range of
 *    `E0001-E9999` mints 9,999 episode members for one file. Silent, durable, and the
 *    reason these tests assert the null/fallback rather than only "did not throw".
 *
 * Shell- and SQL-hostile names are here too. The rule is that they arrive inert:
 * neither interpreted nor escaped. Escaping is the job of whoever builds the argv or the
 * statement ({@see \App\Core\Process\CommandLine}), and a parser that pre-escaped would
 * corrupt every real title carrying an apostrophe while fixing nothing.
 */
final class FilenameParserAdversarialInputTest extends TestCase
{
    /** The pattern LibraryOptionsFactory ships; the user may replace it. */
    private const string DEFAULT_RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    /** Shell and SQL metacharacters together, `%` and `!` included. Those two are the
     *  ones Windows' escapeshellarg() deletes outright. */
    private const string HOSTILE = 'A"B`C%D!E $(id) `id` ; rm -rf / \'); DROP TABLE media_files; --';

    /** The same, minus the slashes. A title path is split on those, so a folder that
     *  really carries this text cannot contain one. */
    private const string HOSTILE_SEGMENT = 'A"B`C%D!E $(id) `id` ; rm -rf \'); DROP TABLE media_files; --';

    private function episodeParser(string $pattern = self::DEFAULT_RANGE_PATTERN): EpisodeParser
    {
        return new EpisodeParser($pattern, self::createStub(LoggerInterface::class));
    }

    private function titleParser(string $mediaType = 'movie', int $titleDepth = 1): TitleMetadataParser
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getMediaKindForPath')->willReturn(MediaKind::fromPathType($mediaType));
        $registry->method('getTitleDepthForPath')->willReturn($titleDepth);

        return new TitleMetadataParser(self::createStub(LoggerInterface::class), $registry);
    }

    // EpisodeParser

    public function testAnEpisodeRangeWiderThanTheCapIsRefusedRatherThanExpanded(): void
    {
        // 9,999 episode members for one file is not a parse, it is a fabrication, and
        // with a user-widened pattern the same loop exhausts memory outright. The refused
        // range falls through to the plain SxxExx match, which knows one true episode.
        $result = $this->episodeParser()->parse('Show.S01E0001-E9999.mkv');

        self::assertSame([1], $result->getEpisodes());
        self::assertSame(1, $result->getSeason());
    }

    public function testAUserWidenedPatternCannotAllocateAHundredMillionEpisodes(): void
    {
        $parser = $this->episodeParser('/S(?P<season>\d{1,4})E(?P<start>\d{1,9})-E(?P<end>\d{1,9})/i');

        $result = $parser->parse('Show.S01E1-E99999999.mkv');

        self::assertSame([1], $result->getEpisodes());
    }

    public function testARangeAtTheCapIsStillExpanded(): void
    {
        // The cap refuses the absurd, not the merely large: a 100-episode range. A whole
        // season in one file. Is still a legitimate thing to describe.
        $result = $this->episodeParser()->parse('Show.S01E0001-E0100.mkv');

        self::assertCount(100, $result->getEpisodes());
        self::assertSame(1, $result->getEpisodes()[0]);
        self::assertSame(100, $result->getEpisodes()[99]);
    }

    public function testARangeOneWiderThanTheCapIsRefused(): void
    {
        // The exact boundary, so "at the cap" and "past it" cannot drift into each other.
        $result = $this->episodeParser()->parse('Show.S01E0001-E0101.mkv');

        self::assertSame([1], $result->getEpisodes());
    }

    public function testTheCapIsLoggedSoARefusedRangeIsNotSilent(): void
    {
        $logger = new SpyLogger();
        $parser = new EpisodeParser(self::DEFAULT_RANGE_PATTERN, $logger);

        $parser->parse('Show.S01E0001-E9999.mkv');

        $messages = array_map(
            static fn(array $entry): string => is_array($entry['message'])
                ? implode(' ', $entry['message'])
                : $entry['message'],
            $logger->entries,
        );
        self::assertNotEmpty(array_filter(
            $messages,
            static fn(string $message): bool => str_contains($message, 'Refusing episode range'),
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableRangePatterns(): iterable
    {
        yield 'not a regex' => ['not a regex'];
        yield 'empty' => [''];
        yield 'unterminated' => ['/S(?P<season>\d+'];
        yield 'unknown modifier' => ['/S(\d+)/Q'];
    }

    #[DataProvider('unusableRangePatterns')]
    public function testAnUnusableRangePatternFallsBackToTheBuiltInSingleEpisodeMatch(string $pattern): void
    {
        // The range pattern is a user-configurable define. A bad one must degrade to the
        // built-in `SxxExx` reading rather than take the scan down with it.
        $result = $this->episodeParser($pattern)->parse('Show.S03E07.mkv');

        self::assertSame([7], $result->getEpisodes());
        self::assertSame(3, $result->getSeason());
    }

    public function testACatastrophicallyBacktrackingPatternYieldsNoEpisodesRatherThanDying(): void
    {
        $parser = $this->episodeParser('/(?P<season>a+)+(?P<start>b)(?P<end>c)/');

        $result = $parser->parse(str_repeat('a', 40));

        self::assertSame([], $result->getEpisodes());
    }

    public function testAHundredThousandCharacterFilenameStillFindsItsEpisode(): void
    {
        $result = $this->episodeParser()->parse(str_repeat('a', 100_000) . '.S02E05.mkv');

        self::assertSame([5], $result->getEpisodes());
        self::assertSame(2, $result->getSeason());
    }

    public function testInvalidUtf8InAFilenameDoesNotStopTheEpisodeMatch(): void
    {
        $result = $this->episodeParser()->parse("Show.S02E05.Caf\xE9.na\xEFve.mkv");

        self::assertSame([5], $result->getEpisodes());
    }

    public function testAnEmptyFilenameYieldsNoEpisodeAndNoSeason(): void
    {
        $result = $this->episodeParser()->parse('');

        self::assertSame([], $result->getEpisodes());
        self::assertNull($result->getSeason());
        self::assertNull($result->getPrimaryEpisode());
    }

    public function testAHostileFilenameIsParsedNotInterpreted(): void
    {
        $result = $this->episodeParser()->parse(self::HOSTILE . '.S01E02.mkv');

        self::assertSame([2], $result->getEpisodes());
    }

    // MediaPartParser

    public function testAnIndexWithASecondDigitIsNoPart(): void
    {
        // The index is one digit, so a long digit run never reads as a part number and nothing
        // can saturate at PHP_INT_MAX.
        $parser = new MediaPartParser();
        $long = 'Movie.part' . str_repeat('9', 30) . '.mkv';

        self::assertSame(1, $parser->stackPart($long, ['Movie.part' . str_repeat('9', 29) . '8.mkv'], MediaKind::Movie));
        self::assertSame(1, $parser->stackPart('Movie.cd1000.mkv', ['Movie.cd1001.mkv'], MediaKind::Movie));
    }

    public function testPartZeroIsNotAPartNumber(): void
    {
        // Parts are 1-based, so `part0` is no index and gives no sibling a part ordinal.
        $parser = new MediaPartParser();

        self::assertSame(1, $parser->stackPart('Movie.part0.mkv', ['Movie.part1.mkv'], MediaKind::Movie));
        self::assertFalse($parser->mayStack('Movie.cd0.mkv', MediaKind::Series));
    }

    public function testAnEpisodeHeavySeriesNameDoesNotStallTheStack(): void
    {
        // A name carrying 20,000 SxxExx tokens is the worst case the series names hold.
        $parser = new MediaPartParser();
        $stem = str_repeat('S01E01 ', 20_000);

        self::assertSame(3, $parser->stackPart($stem . 'part3.mkv', [$stem . 'part1.mkv'], MediaKind::Series));
    }

    public function testAnEmptyNameFallsBackToPartOne(): void
    {
        $parser = new MediaPartParser();

        self::assertSame(1, $parser->stackPart('', [''], MediaKind::Movie));
        self::assertSame(1, $parser->stackPart('', [''], MediaKind::Series));
        self::assertFalse($parser->mayStack('', MediaKind::Series));
    }

    public function testAHundredThousandCharacterNameStillStacks(): void
    {
        $parser = new MediaPartParser();
        $stem = str_repeat('x', 100_000);

        self::assertSame(2, $parser->stackPart($stem . '.part2.mkv', [$stem . '.part1.mkv'], MediaKind::Movie));
    }

    public function testInvalidUtf8AndHostileCharactersDoNotDisturbTheStack(): void
    {
        $parser = new MediaPartParser();

        self::assertSame(2, $parser->stackPart("Movie\xFF\xFE.cd2.mkv", ["Movie\xFF\xFE.cd1.mkv"], MediaKind::Movie));
        self::assertSame(2, $parser->stackPart(self::HOSTILE . '.cd2.mkv', [self::HOSTILE . '.cd1.mkv'], MediaKind::Series));
    }

    // TitleMetadataParser

    public function testAnImplausibleTvdbIdIsNotStoredAsARealOne(): void
    {
        // A forty-digit run cast to `int` becomes 9223372036854775807, and every later
        // Sonarr lookup would chase that number. No id is the honest answer.
        $metadata = $this->titleParser()->parse('/lib/Movie {tvdb-' . str_repeat('9', 40) . '}');

        self::assertNull($metadata->getTvdbId());
        self::assertSame('Movie', $metadata->getTitle());
    }

    public function testAnImplausibleTmdbIdIsNotStoredAsARealOne(): void
    {
        $metadata = $this->titleParser()->parse('/lib/Movie {tmdb-' . str_repeat('9', 40) . '}');

        self::assertNull($metadata->getTmdbId());
    }

    public function testAPlausibleExternalIdIsStillRead(): void
    {
        $metadata = $this->titleParser()->parse('/lib/Movie (2020) {tvdb-121361}');

        self::assertSame(121361, $metadata->getTvdbId());
        self::assertSame(2020, $metadata->getReleaseYear());
        self::assertSame('Movie', $metadata->getTitle());
    }

    public function testAnExternalIdAtTheDigitBoundIsStillRead(): void
    {
        // The exact boundary. TMDB ids are seven digits today; the bound is set well clear
        // of that so the cap is only ever about `(int)` saturation, and this holds it there
        // instead of letting it creep down onto real ids.
        $metadata = $this->titleParser()->parse('/lib/Movie {tmdb-999999999999}');

        self::assertSame(999999999999, $metadata->getTmdbId());

        // A TheTVDB id has its own bound, below the stand-ins a Sonarr that serves another
        // source's data writes, so its largest is 99,999,999 and the next number is none.
        self::assertSame(99999999, $this->titleParser()->parse('/lib/Movie {tvdb-99999999}')->getTvdbId());
        self::assertNull($this->titleParser()->parse('/lib/Movie {tvdb-100000000}')->getTvdbId());
    }

    public function testAZeroExternalIdIsNoIdAtAll(): void
    {
        // `{tvdb-0}`, and `{tvdb-0000}`, is not an id, and storing 0 would have every
        // later lookup chase a row that cannot exist.
        self::assertNull($this->titleParser()->parse('/lib/Movie {tvdb-0}')->getTvdbId());
        self::assertNull($this->titleParser()->parse('/lib/Movie {tmdb-0000}')->getTmdbId());
    }

    public function testALeadingZeroedExternalIdStillReadsAsItsNumber(): void
    {
        $metadata = $this->titleParser()->parse('/lib/Movie {tvdb-0000121361}');

        self::assertSame(121361, $metadata->getTvdbId());
    }

    public function testAFolderThatCleansAwayToNothingKeepsItsOwnName(): void
    {
        // `(2020)` is entirely made of the parts this parser strips. An empty title names
        // nothing, groups with every other empty title, and cannot be searched for. The
        // same reason cleanLooseFileName() already refuses to return one.
        $metadata = $this->titleParser()->parse('/lib/Shows/(2020)');

        self::assertSame('(2020)', $metadata->getTitle());
        self::assertSame(2020, $metadata->getReleaseYear());
    }

    public function testAFolderOfNothingButAnExternalIdKeepsItsOwnName(): void
    {
        $metadata = $this->titleParser()->parse('/lib/Shows/{tvdb-121361}');

        self::assertSame('{tvdb-121361}', $metadata->getTitle());
        self::assertSame(121361, $metadata->getTvdbId());
    }

    public function testAHundredThousandCharacterFolderNameIsCarriedWhole(): void
    {
        $name = str_repeat('a', 100_000);

        $metadata = $this->titleParser()->parse('/lib/' . $name . ' (2020)');

        self::assertSame($name, $metadata->getTitle());
        self::assertSame(2020, $metadata->getReleaseYear());
    }

    public function testAHundredThousandCharacterLooseFileNameIsCleanedWithoutDying(): void
    {
        $path = '/lib/' . str_repeat('word.', 20_000) . 'mkv';

        $metadata = $this->titleParser()->parse($path, $path);

        self::assertNotSame('', $metadata->getTitle());
    }

    public function testInvalidUtf8InAFolderNameSurvivesByteForByte(): void
    {
        $metadata = $this->titleParser()->parse("/lib/Caf\xE9 na\xEFve (2020)");

        self::assertSame("Caf\xE9 na\xEFve", $metadata->getTitle());
        self::assertSame(2020, $metadata->getReleaseYear());
    }

    public function testHostileFolderCharactersArriveInertAndUnescaped(): void
    {
        $metadata = $this->titleParser()->parse('/lib/' . self::HOSTILE_SEGMENT);

        self::assertSame(self::HOSTILE_SEGMENT, $metadata->getTitle());
        // Spelled out as well: nothing was escaped, quoted or stripped on the way through.
        self::assertStringContainsString('"', $metadata->getTitle());
        self::assertStringContainsString('`', $metadata->getTitle());
        self::assertStringContainsString('%', $metadata->getTitle());
        self::assertStringContainsString('!', $metadata->getTitle());
        self::assertStringContainsString('$(id)', $metadata->getTitle());
        self::assertStringContainsString('DROP TABLE media_files', $metadata->getTitle());
    }

    public function testAYearShapedNumberOutsideTheYearFormIsNotAReleaseYear(): void
    {
        $metadata = $this->titleParser()->parse('/lib/Movie (99999)');

        self::assertNull($metadata->getReleaseYear());
        self::assertSame('Movie (99999)', $metadata->getTitle());
    }
}
