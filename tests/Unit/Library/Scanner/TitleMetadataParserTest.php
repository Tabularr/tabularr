<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\TitleMetadataParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

final class TitleMetadataParserTest extends TestCase
{
    private function createParser(string $mediaType = 'series'): TitleMetadataParser
    {
        $logger = self::createStub(LoggerInterface::class);
        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getMediaKindForPath')->willReturn(MediaKind::fromPathType($mediaType));
        return new TitleMetadataParser($logger, $libraryRegistry);
    }

    public function testParseTitleWithYear(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/shows/Breaking Bad (2008)');

        self::assertSame('Breaking Bad', $meta->getTitle());
        self::assertSame(2008, $meta->getReleaseYear());
        self::assertNull($meta->getTvdbId());
        self::assertNull($meta->getTmdbId());
    }

    public function testParseTitleWithYearAndTvdb(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/shows/Breaking Bad (2008) {tvdb-81189}');

        self::assertSame('Breaking Bad', $meta->getTitle());
        self::assertSame(2008, $meta->getReleaseYear());
        self::assertSame(81189, $meta->getTvdbId());
        self::assertNull($meta->getTmdbId());
    }

    public function testParseTitleWithYearAndTmdb(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/movies/Inception (2010) {tmdb-27205}');

        self::assertSame('Inception', $meta->getTitle());
        self::assertSame(2010, $meta->getReleaseYear());
        self::assertNull($meta->getTvdbId());
        self::assertSame(27205, $meta->getTmdbId());
    }

    public function testParseTitleWithYearTvdbAndTmdb(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/shows/Show Name (2020) {tvdb-12345} {tmdb-67890}');

        self::assertSame('Show Name', $meta->getTitle());
        self::assertSame(2020, $meta->getReleaseYear());
        self::assertSame(12345, $meta->getTvdbId());
        self::assertSame(67890, $meta->getTmdbId());
    }

    public function testParseTitleWithoutYear(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/shows/No Year Show');

        self::assertSame('No Year Show', $meta->getTitle());
        self::assertNull($meta->getReleaseYear());
    }

    public function testParseTitleWithOnlyYearNoIds(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/movies/The Matrix (1999)');

        self::assertSame('The Matrix', $meta->getTitle());
        self::assertSame(1999, $meta->getReleaseYear());
    }

    public function testParseTitleWithYearInMiddleOfName(): void
    {
        $parser = $this->createParser();
        // Name has digits that could be mistaken for a year
        $meta = $parser->parse('/media/shows/Station 19 (2018)');

        self::assertSame('Station 19', $meta->getTitle());
        self::assertSame(2018, $meta->getReleaseYear());
    }

    public function testParseTitleCaseInsensitiveIds(): void
    {
        $parser = $this->createParser();
        $meta = $parser->parse('/media/shows/Show {TVDB-99999} {TMDB-88888} (2021)');

        self::assertSame('Show', $meta->getTitle());
        self::assertSame(2021, $meta->getReleaseYear());
        self::assertSame(99999, $meta->getTvdbId());
        self::assertSame(88888, $meta->getTmdbId());
    }

    public function testParseTitlePathIsPreserved(): void
    {
        $parser = $this->createParser();
        $path = '/media/shows/The Office (2005)';
        $meta = $parser->parse($path);

        self::assertSame($path, $meta->getTitlePath());
    }

    public function testParseResolvesKindFromLibraryMediaType(): void
    {
        self::assertSame('series', $this->createParser('series')->parse('/media/shows/Show (2020)')->getKind());
        self::assertSame('movie', $this->createParser('movie')->parse('/media/movies/Film (2020)')->getKind());
        self::assertSame('album', $this->createParser('music')->parse('/media/music/Artist/Album')->getKind());
    }

    public function testParseLeavesKindNullForUnknownMediaType(): void
    {
        self::assertNull($this->createParser('unknown')->parse('/media/misc/Thing')->getKind());
    }

    public function testDerivesArtistFromParentFolderForDepthTwoMusic(): void
    {
        $parser = $this->createMusicParser(2);
        $metadata = $parser->parse('/media/Music/M2M/The Big Room');

        self::assertSame('album', $metadata->getKind());
        self::assertSame('M2M', $metadata->getArtist(), 'The artist folder is the album folder parent at depth 2.');
    }

    public function testNoArtistForDepthOneMusic(): void
    {
        // At depth 1 the title folder is the album directly under the library root, so the
        // parent is not the artist. Leave artist to the merge layer.
        self::assertNull($this->createMusicParser(1)->parse('/media/Music/The Big Room')->getArtist());
    }

    // Loose files sitting at title depth

    // Such a file becomes its own title, so title_path IS the file path and the name
    // being parsed is a filename. The file path is what tells the parser that; a
    // folder path that merely LOOKS like a filename must stay untouched.

    public function testLooseFileDropsExtensionAndSceneTokens(): void
    {
        $parser = $this->createParser('movie');
        $path = '/media/movies/Some.Movie.2020.1080p.BluRay.x265.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Some Movie', $meta->getTitle());
        self::assertSame(2020, $meta->getReleaseYear());
    }

    public function testLooseFileWithParenthesizedYearLosesTheExtension(): void
    {
        // Regression: this previously yielded "Movie Name .mkv". The year regex fired
        // but the extension was never removed.
        $parser = $this->createParser('movie');
        $path = '/media/movies/Movie Name (2020).mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Movie Name', $meta->getTitle());
        self::assertSame(2020, $meta->getReleaseYear());
    }

    public function testLooseFileReadsABracketedYear(): void
    {
        $parser = $this->createParser('movie');
        $path = '/media/movies/Casablanca [1942].mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Casablanca', $meta->getTitle());
        self::assertSame(1942, $meta->getReleaseYear());
    }

    public function testLooseFileKeepsAYearThatIsPartOfTheTitle(): void
    {
        // The LAST bare year before the release suffix is the release year; earlier
        // year-shaped words belong to the title.
        $parser = $this->createParser('movie');
        $path = '/media/movies/Blade.Runner.2049.2017.2160p.WEB-DL.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Blade Runner 2049', $meta->getTitle());
        self::assertSame(2017, $meta->getReleaseYear());
    }

    public function testLooseFileWhoseWholeNameIsAYearKeepsIt(): void
    {
        $parser = $this->createParser('movie');
        $path = '/media/movies/2012.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('2012', $meta->getTitle());
        self::assertNull($meta->getReleaseYear());
    }

    public function testLooseFileCutsAtAnEpisodeOrdinal(): void
    {
        $parser = $this->createParser();
        $path = '/media/shows/Show.Name.S01E05.1080p.WEBRip.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Show Name', $meta->getTitle());
    }

    public function testLooseFileUnderscoreSeparators(): void
    {
        $parser = $this->createParser('movie');
        $path = '/media/movies/Another_Film_1999_720p_x264.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Another Film', $meta->getTitle());
        self::assertSame(1999, $meta->getReleaseYear());
    }

    public function testLooseFileStillCarriesTvdbAndTmdbIds(): void
    {
        $parser = $this->createParser('movie');
        $path = '/media/movies/Inception (2010) {tmdb-27205}.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Inception', $meta->getTitle());
        self::assertSame(2010, $meta->getReleaseYear());
        self::assertSame(27205, $meta->getTmdbId());
    }

    public function testLooseFileNeverProducesAnEmptyTitle(): void
    {
        $parser = $this->createParser('movie');
        $path = '/media/movies/1080p.mkv';
        $meta = $parser->parse($path, $path);

        self::assertNotSame('', $meta->getTitle());
        self::assertSame('1080p', $meta->getTitle());
    }

    public function testTitleWithARealWordThatSceneNamesAlsoUseSurvives(): void
    {
        // "opus"/"web" are deliberately NOT release tokens. Cutting there would eat
        // a real title, which is the invisible failure.
        $parser = $this->createParser('movie');
        $path = '/media/movies/Mr.Hollands.Opus.1995.1080p.BluRay.mkv';
        $meta = $parser->parse($path, $path);

        self::assertSame('Mr Hollands Opus', $meta->getTitle());
        self::assertSame(1995, $meta->getReleaseYear());
    }

    public function testAFolderNameFullOfDotsTakesTheTokenCut(): void
    {
        // No file path given, so this is a folder, and the file/folder question is still
        // answered by the two paths rather than by punctuation. What changed is what a
        // folder gets once it is one: a name with no space in it is a release string, and it
        // takes the token cut.
        $parser = $this->createParser('movie');
        $meta = $parser->parse('/media/movies/Se7en.1995');

        self::assertSame('Se7en', $meta->getTitle());
        self::assertSame(1995, $meta->getReleaseYear());
    }

    /**
     * A folder gets the token cut without the extension strip, which only a filename can
     * want. `.Robot` is a dot and four letters, which the strip reads as an extension, and a
     * folder has no extension of its own to offer it instead.
     */
    public function testAFolderKeepsALastWordShapedLikeAnExtension(): void
    {
        $parser = $this->createParser();

        self::assertSame('Mr Robot', $parser->parse('/media/shows/Mr.Robot')->getTitle());

        // The same name as a loose file, where `.mkv` is the extension and `.Robot` is not.
        $loose = '/media/shows/Mr.Robot.mkv';
        self::assertSame('Mr Robot', $parser->parse($loose, $loose)->getTitle());
    }

    /**
     * The guard on the whole mitigation. A spaced folder name carrying no release marker is
     * a name a person wrote, and a year in it is part of the title rather than a release
     * year, so nothing may touch it.
     */
    public function testASpacedFolderWithNoReleaseWordIsUntouched(): void
    {
        $parser = $this->createParser('movie');
        $meta = $parser->parse('/media/movies/Blade Runner 2049');

        self::assertSame('Blade Runner 2049', $meta->getTitle());
        self::assertNull($meta->getReleaseYear());
    }

    /**
     * A folder that is nothing but a release marker keeps its name, for the same reason a
     * filename does: a blank title names no title and groups with every other blank one.
     */
    public function testAFolderNamedOnlyByAReleaseMarkerKeepsItsName(): void
    {
        $parser = $this->createParser();

        self::assertSame('Atmos', $parser->parse('/media/shows/Atmos')->getTitle());
    }

    public function testFolderTitleIsUnaffectedWhenAFilePathIsPassed(): void
    {
        // The ordinary case: the file lives UNDER its title folder, so the two paths
        // differ and folder parsing applies untouched.
        $parser = $this->createParser();
        $meta = $parser->parse(
            '/media/shows/Breaking Bad (2008)',
            '/media/shows/Breaking Bad (2008)/Season 01/ep.1080p.mkv',
        );

        self::assertSame('Breaking Bad', $meta->getTitle());
        self::assertSame(2008, $meta->getReleaseYear());
    }

    private function createMusicParser(int $depth): TitleMetadataParser
    {
        $logger = self::createStub(LoggerInterface::class);
        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getMediaKindForPath')->willReturn(MediaKind::Music);
        $libraryRegistry->method('getTitleDepthForPath')->willReturn($depth);
        return new TitleMetadataParser($logger, $libraryRegistry);
    }
    /** @return iterable<string, array{string, ?int, ?int}> */
    public static function folderSpellings(): iterable
    {
        foreach (['{tvdb-81189}', '[tvdbid-81189]', '[tvdbid=81189]', '[TvDbId=81189]'] as $token) {
            yield $token => [$token, 81189, null];
        }
        foreach (['{tmdb-603}', '[tmdbid-603]', '[tmdbid=603]', '{TMDB-603}'] as $token) {
            yield $token => [$token, null, 603];
        }
        foreach (['{imdb-tt0133093}', '[imdbid-tt0133093]', '[imdbid=tt0133093]', '[ImDbId=TT0133093]'] as $token) {
            yield $token => [$token, null, null];
        }
    }

    #[DataProvider('folderSpellings')]
    public function testEveryFolderSpellingIsCutFromTheTitle(string $token, ?int $tvdb, ?int $tmdb): void
    {
        $meta = $this->createParser()->parse('/media/Show Name (2020) ' . $token);
        self::assertSame('Show Name', $meta->getTitle());
        self::assertSame(2020, $meta->getReleaseYear());
        self::assertSame($tvdb, $meta->getTvdbId());
        self::assertSame($tmdb, $meta->getTmdbId());
    }

    public function testAParentTokenDoesNotSupplyTitleMetadata(): void
    {
        $meta = $this->createParser()->parse('/media/{tvdb-81189}/[tmdbid=603]/Show Name');
        self::assertSame('Show Name', $meta->getTitle());
        self::assertNull($meta->getTvdbId());
        self::assertNull($meta->getTmdbId());
    }

    /**
     * The music check reads the layout, so an album under a "Directly under this folder"
     * exception names its parent as the artist and an album beside it names none.
     */
    public function testTheMusicArtistCheckReadsTitleFolderExceptions(): void
    {
        $parser = new TitleMetadataParser(
            self::createStub(LoggerInterface::class),
            FixedLibraryRegistry::withPaths([
                new LibraryPath('/media/Music', 'music', 1, null, false, titleFolderExceptions: [new TitleFolderException('Various Artists', 1)]),
            ]),
        );

        self::assertSame('Various Artists', $parser->parse('/media/Music/Various Artists/Now 48')->getArtist());
        self::assertNull($parser->parse('/media/Music/The Big Room')->getArtist());
    }

    /** @return iterable<string, array{string, string, ?int}> */
    public static function folderNames(): iterable
    {
        yield 'a plain name and year' => ['Heat (1995)', 'Heat', 1995];
        yield 'an id token after the year' => ['The Office (US) (2005) {tvdb-73244}', 'The Office (US)', 2005];
        yield 'a release name' => ['Blade.Runner.2049.2017.1080p.BluRay.x264-GROUP', 'Blade Runner 2049', 2017];
        yield 'no year' => ['Heat', 'Heat', null];
        yield 'a bracketed year' => ['Casablanca [1942]', 'Casablanca', 1942];
        yield 'a bracketed year in a release name' => ["Angel's Egg [1985] 1080p", "Angel's Egg", 1985];
        yield 'a parenthesized year wins over a bracketed one' => ['Heat (1995) [2017]', 'Heat [2017]', 1995];
        yield 'a bracket that is no year stays' => ['Mission [1080]', 'Mission [1080]', null];
        yield 'a series release name with a season range' => ['The.Office.US.S01-S09.1080p.WEB-DL.x264-GROUP', 'The Office US', null];
        yield 'a series release name with one season' => ['Absolute.Duo.S01.1080p.WEB-DL.x264-GROUP', 'Absolute Duo', null];
    }

    /** A folder name parses to the title and year the matcher searches for. */
    #[DataProvider('folderNames')]
    public function testAFolderNameGivesItsTitleAndYear(string $folder, string $title, ?int $year): void
    {
        self::assertSame(['title' => $title, 'year' => $year], TitleMetadataParser::folderTitleAndYear($folder));
    }
}
