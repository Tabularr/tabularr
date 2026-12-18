<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Paths;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Library\Paths\TitlePathResolver;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class TitlePathResolverTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $trashDir;
    private string $seriesDir;
    private string $moviesDir;
    private string $musicDir;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('titlepathresolver') . '/titlepathresolver';
        $this->trashDir = $this->tempRoot . '/Trash';
        $this->seriesDir = $this->tempRoot . '/Series';
        $this->moviesDir = $this->tempRoot . '/Movies';
        $this->musicDir = $this->tempRoot . '/Music';

        mkdir($this->trashDir, 0777, true);
        mkdir($this->seriesDir, 0777, true);
        mkdir($this->moviesDir, 0777, true);
        mkdir($this->musicDir, 0777, true);
    }

    public function testGetTitlePathReturnsAlbumFolderForMusicFile(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('library_scan');
        $realPath = $this->musicDir . '/Artist/Album/01 - Track.flac';

        $this->assertSame(str_replace('\\', '/', $this->musicDir . '/Artist/Album'), $titlePathResolver->getTitlePath($realPath));
    }

    /** The title below its library root keeps every level, so an album keeps its artist. */
    public function testGetTitlePathBelowRootKeepsTheArtistOfAnAlbum(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('library_scan');

        $this->assertSame([
            'Artist/Album',
            'Artist/Album',
            '',
        ], [
            $titlePathResolver->getTitlePathBelowRoot($this->musicDir . '/Artist/Album/01 - Track.flac'),
            $titlePathResolver->getTitlePathBelowRoot($this->musicDir . '/Artist/Album/CD 2/01 - Track.flac'),
            $titlePathResolver->getTitlePathBelowRoot($this->tempRoot . '/Elsewhere/Artist/Album/01 - Track.flac'),
        ]);
    }

    public function testGetTitlePathKeepsExternalIdFolderWhenDepthWouldStopAtCategory(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('library_scan');
        $realPath = $this->moviesDir . '/Movies/Animal Farm (2025) {tmdb-539745}/Animal Farm.mkv';

        $this->assertSame(
            str_replace('\\', '/', $this->moviesDir . '/Movies/Animal Farm (2025) {tmdb-539745}'),
            $titlePathResolver->getTitlePath($realPath),
        );
    }

    /**
     * A work folder file resolves a title inside the work folder, a release folder or a loose
     * file at its root. Without it the file has an empty title path and is skipped as outside
     * every library.
     */
    public function testAWorkFolderFileResolvesATitleInsideTheWorkFolder(): void
    {
        $downloads = str_replace('\\', '/', $this->tempRoot . '/Downloads');
        $resolver = new TitlePathResolver(
            FixedLibraryRegistry::of([
                new Library('media', 'Media', '', [new LibraryPath(str_replace('\\', '/', $this->seriesDir), 'series', 2, null, false)]),
                new Library('downloads', 'Downloads', '', [new LibraryPath($downloads, 'unknown', 1, null, false)], LibraryKind::WorkFolder),
            ]),
            $this->createMountMapResolver($this->createConfigMock('any')),
        );

        $this->assertSame($downloads . '/Show.S01.1080p', $resolver->getTitlePath($downloads . '/Show.S01.1080p/Sub/Show.S01E01.en.srt'));
        $this->assertSame($downloads . '/loose.en.srt', $resolver->getTitlePath($downloads . '/loose.en.srt'));
        $this->assertTrue($resolver->isTitlePath($downloads . '/Show.S01.1080p'));
        $this->assertSame('', $resolver->getTitlePath($this->tempRoot . '/Elsewhere/file.srt'));
    }

    /**
     * A library's own folder and a work folder's own folder are library roots, while a folder below
     * one, or a folder outside every library, is not.
     */
    public function testALibraryRootIsTheConfiguredFolderItself(): void
    {
        $series = str_replace('\\', '/', $this->seriesDir);
        $downloads = str_replace('\\', '/', $this->tempRoot . '/Downloads');
        $resolver = new TitlePathResolver(
            FixedLibraryRegistry::of([
                new Library('media', 'Media', '', [new LibraryPath($series, 'series', 2, null, false)]),
                new Library('downloads', 'Downloads', '', [new LibraryPath($downloads, 'unknown', 1, null, false)], LibraryKind::WorkFolder),
            ]),
            $this->createMountMapResolver($this->createConfigMock('any')),
        );

        self::assertSame(
            [true, true, true, false, false, false],
            [
                $resolver->isLibraryRoot($series),
                $resolver->isLibraryRoot($series . '/'),
                $resolver->isLibraryRoot($downloads),
                $resolver->isLibraryRoot($series . '/Drama'),
                $resolver->isLibraryRoot($series . '/Drama/The Bear'),
                $resolver->isLibraryRoot($this->tempRoot . '/Elsewhere'),
            ],
        );
    }

    /**
     * The directory memo: sibling files (same parent dir, title folder above it)
     * must share one resolution. Proven by pinning the library registry to a
     * single lookup, and still each get the correct title path.
     */
    public function testSiblingFilesShareOneResolutionThroughTheDirectoryMemo(): void
    {
        $registry = $this->createLibraryRegistryMock();
        $registry->expects($this->once())->method('getLibrariesAndWorkFolders');
        $resolver = new TitlePathResolver($registry, $this->createMountMapResolver($this->createConfigMock('any')));

        $seasonDir = $this->seriesDir . '/ANIME/Show (2020)/Season 01';
        $expected = str_replace('\\', '/', $this->seriesDir . '/ANIME/Show (2020)');

        $this->assertSame($expected, $resolver->getTitlePath($seasonDir . '/ep01.mkv'));
        $this->assertSame($expected, $resolver->getTitlePath($seasonDir . '/ep02.mkv'), 'second sibling must serve from the directory memo');
    }

    /**
     * A file sitting exactly AT title depth resolves a title path containing its
     * own filename. Siblings there must each resolve independently, never
     * inherit the previous file's answer through the directory memo.
     */
    public function testFilesExactlyAtTitleDepthNeverInheritASiblingsTitlePath(): void
    {
        $resolver = $this->createTitlePathResolver('any');
        $category = $this->seriesDir . '/LOOSE';
        $prefix = str_replace('\\', '/', $category);

        // series depth is 2: LOOSE + filename = 2 components. The file IS the title.
        $this->assertSame($prefix . '/a.mkv', $resolver->getTitlePath($category . '/a.mkv'));
        $this->assertSame($prefix . '/b.mkv', $resolver->getTitlePath($category . '/b.mkv'), 'the memo must not replay a.mkv\'s answer for b.mkv');
    }

    /**
     * A failed library match is directory-determined too (matching is
     * prefix-based, so no sibling can succeed where another failed). The memo
     * must serve it without re-matching, still answering ''.
     */
    public function testSiblingsOutsideEveryLibraryShareTheFailedMatchThroughTheMemo(): void
    {
        $registry = $this->createLibraryRegistryMock();
        $registry->expects($this->once())->method('getLibrariesAndWorkFolders');
        $resolver = new TitlePathResolver($registry, $this->createMountMapResolver($this->createConfigMock('any')));

        $outside = $this->tempRoot . '/NotALibrary/Show/Season 01';
        $this->assertSame('', $resolver->getTitlePath($outside . '/ep01.mkv'));
        $this->assertSame('', $resolver->getTitlePath($outside . '/ep02.mkv'), 'second sibling must serve the failed match from the directory memo');
    }

    /**
     *  The 2026-08-16 VM defect, at the layer that produced the empty title path.
     *
     * The scan's walk root goes through `realpath()`, which on Windows re-cases it;
     * every file then arrived here spelled differently from the library that owns it,
     * resolved to '', "no configured library owns this path", and was refused. The
     * answer must be the CONFIGURED spelling, so that the title path a re-cased file
     * resolves to is byte-identical to the one its correctly-cased siblings get, and
     * the two never fork into two title rows.
     */
    public function testARecasedPathStillResolvesTheConfiguredTitlePath(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Case-folding ownership only applies on a case-insensitive filesystem.');
        }

        $resolver = $this->createTitlePathResolver('library_scan');
        $expected = str_replace('\\', '/', $this->moviesDir . '/Movies/Your Name. (2016)');

        $asConfigured = $this->moviesDir . '/Movies/Your Name. (2016)/Your Name. (2016).mkv';
        $asRealpathSpellsIt = strtoupper(str_replace('\\', '/', $this->moviesDir)) . '/Movies/Your Name. (2016)/Your Name. (2016).mkv';

        $this->assertSame($expected, $resolver->getTitlePath($asConfigured));
        $this->assertSame($expected, $resolver->getTitlePath($asRealpathSpellsIt));
    }

    /**
     * The knock-on the same mismatch caused: with the title path spelled one way and
     * the file path the other, the byte-wise prefix strip fell through to the fallback
     * and handed back the whole absolute path as if it were a relative one.
     */
    public function testRelativePathIsStillTheTailWhenTheSpellingsDiffer(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Case-folding ownership only applies on a case-insensitive filesystem.');
        }

        $resolver = $this->createTitlePathResolver('library_scan');
        $recased = strtoupper(str_replace('\\', '/', $this->seriesDir)) . '/ANIME/Show (2020)/Season 01/ep01.mkv';

        $this->assertSame('Season 01/ep01.mkv', $resolver->getRelativePath($recased));
    }

    public function testExtractSeasonFolderReturnsSeasonToken(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('any');

        $this->assertSame('Season 15', $titlePathResolver->extractSeasonFolder('/media/Series/Show/Season 15/ep.mkv'));
        $this->assertSame('Season 1', $titlePathResolver->extractSeasonFolder('/media/Series/Show/Season 1/ep.mkv'));
        $this->assertSame('Specials', $titlePathResolver->extractSeasonFolder('/media/Series/Show/Specials/ep.mkv'));
    }

    public function testExtractSeasonFolderIsCaseInsensitiveAndAllowsNoSpace(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('any');

        $this->assertSame('season02', $titlePathResolver->extractSeasonFolder('/media/Series/Show/season02/ep.mkv'));
        $this->assertSame('SEASON 3', $titlePathResolver->extractSeasonFolder('/media/Series/Show/SEASON 3/ep.mkv'));
    }

    public function testExtractSeasonFolderReadsTheHandCuratedSynonyms(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('any');

        self::assertSame('S01', $titlePathResolver->extractSeasonFolder('/media/Series/Show/S01/ep.mkv'));
        self::assertSame('s1', $titlePathResolver->extractSeasonFolder('/media/Series/Show/s1/ep.mkv'));
        self::assertSame('Series 1', $titlePathResolver->extractSeasonFolder('/media/Series/Show/Series 1/ep.mkv'));
        self::assertSame('Series2', $titlePathResolver->extractSeasonFolder('/media/Series/Show/Series2/ep.mkv'));
        self::assertSame('Staffel 1', $titlePathResolver->extractSeasonFolder('/media/Series/Show/Staffel 1/ep.mkv'));
    }

    public function testExtractSeasonFolderNeedsAWholeComponent(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('any');

        // The `Series` every series library is rooted at, a folder whose name starts with a
        // season token without being one, and the two synonyms without their number.
        self::assertNull($titlePathResolver->extractSeasonFolder('/media/Series/Show/ep.mkv'));
        self::assertNull($titlePathResolver->extractSeasonFolder('/media/Series/Show/S01E01/ep.mkv'));
        self::assertNull($titlePathResolver->extractSeasonFolder('/media/Series/Show/Seasonal/ep.mkv'));
        self::assertNull($titlePathResolver->extractSeasonFolder('/media/Series/Staffel/ep.mkv'));
    }

    public function testExtractSeasonFolderTakesTheDeepestMatchingComponent(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('any');

        // A library root spelled like a season folder, which `S\d+` newly makes reachable.
        self::assertSame('Season 1', $titlePathResolver->extractSeasonFolder('/mnt/S3/Show/Season 1/ep.mkv'));
        self::assertSame('Season 2', $titlePathResolver->extractSeasonFolder('/mnt/S3/Show/S01/Season 2/ep.mkv'));
    }

    public function testExtractSeasonFolderReturnsNullWhenNoSeasonFolder(): void
    {
        $titlePathResolver = $this->createTitlePathResolver('any');

        $this->assertNull($titlePathResolver->extractSeasonFolder('/media/Movies/Some Movie (2020)/movie.mkv'));
        $this->assertNull($titlePathResolver->extractSeasonFolder('/media/Series/Show/ep.mkv'));
    }

    public function testIsTitleOrBelowPathScopesToTitleAndDeeper(): void
    {
        // The series library is configured with title_depth = 2.
        $titlePathResolver = $this->createTitlePathResolver('any');

        self::assertFalse($titlePathResolver->isTitleOrBelowPath($this->seriesDir), 'library root');
        self::assertFalse($titlePathResolver->isTitleOrBelowPath($this->seriesDir . '/DOCUMENTARY-SD'), 'category above title level');
        self::assertTrue($titlePathResolver->isTitleOrBelowPath($this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009)'), 'title folder');
        self::assertTrue($titlePathResolver->isTitleOrBelowPath($this->seriesDir . '/DOCUMENTARY-SD/Hoarders (2009)/Season 15'), 'season below title level');
        self::assertFalse($titlePathResolver->isTitleOrBelowPath($this->tempRoot . '/NotALibrary/Whatever'), 'outside any library');
        self::assertFalse($titlePathResolver->isTitleOrBelowPath(''), 'empty path');
    }

    /**
     * @return Config&Stub
     */
    private function createConfigMock(string $scriptName): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $config->method('getScriptName')->willReturn($scriptName);
        // Empty map. ResolveForMatch is a plain canonical normalize (test paths
        // are already Unix), and mapServerToClient is the identity.
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return $config;
    }

    private function createMountMapResolver(Config $config): MountMapResolver
    {
        return new MountMapResolver($config, self::createStub(LoggerInterface::class));
    }

    /**
     * @return LibraryRegistry&MockObject
     */
    private function createLibraryRegistryMock(): LibraryRegistry
    {
        $registry = $this->createMock(LibraryRegistry::class);
        $configured = [
            new Library('media', 'Media', '', [
                new LibraryPath(str_replace('\\', '/', $this->seriesDir), 'series', 2, null, false),
                new LibraryPath(str_replace('\\', '/', $this->moviesDir), 'movie', 2, null, false),
                new LibraryPath(str_replace('\\', '/', $this->musicDir), 'music', 2, null, false),
            ]),
        ];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);
        $registry->method('getMediaKindForPath')->willReturnCallback(function (string $path): ?MediaKind {
            $normalized = str_replace('\\', '/', $path);
            if (str_starts_with($normalized, str_replace('\\', '/', $this->seriesDir) . '/')) {
                return MediaKind::Series;
            }
            if (str_starts_with($normalized, str_replace('\\', '/', $this->moviesDir) . '/')) {
                return MediaKind::Movie;
            }
            if (str_starts_with($normalized, str_replace('\\', '/', $this->musicDir) . '/')) {
                return MediaKind::Music;
            }

            return null;
        });

        return $registry;
    }

    private function createTitlePathResolver(string $scriptName): TitlePathResolver
    {
        $config = $this->createConfigMock($scriptName);

        return new TitlePathResolver($this->createLibraryRegistryMock(), $this->createMountMapResolver($config));
    }

    /** `Kids` with titles directly under it, on a path whose titles sit directly under it too. */
    public function testAKidsExceptionPutsItsTitlesOneFolderDeeper(): void
    {
        $resolver = $this->exceptionResolver(1, [new TitleFolderException('Kids', 1)]);

        $this->assertSame('/media/TV/Kids/Bluey', $resolver->getTitlePath('/media/TV/Kids/Bluey/Season 01/Bluey - S01E01.mkv'));
        $this->assertSame('/media/TV/Show A', $resolver->getTitlePath('/media/TV/Show A/Season 01/Show A - S01E01.mkv'));
        $this->assertSame('Kids/Bluey', $resolver->getTitlePathBelowRoot('/media/TV/Kids/Bluey/Season 01/Bluey - S01E02.mkv'));
        $this->assertSame('Season 01/Bluey - S01E01.mkv', $resolver->getRelativePath('/media/TV/Kids/Bluey/Season 01/Bluey - S01E01.mkv'));
        $this->assertSame(
            [false, true, false, true, false, true, true],
            [
                $resolver->isTitlePath('/media/TV/Kids'),
                $resolver->isTitlePath('/media/TV/Kids/Bluey'),
                $resolver->isTitlePath('/media/TV/Kids/Bluey/Season 01'),
                $resolver->isTitlePath('/media/TV/Show A'),
                $resolver->isTitleOrBelowPath('/media/TV/Kids'),
                $resolver->isTitleOrBelowPath('/media/TV/Kids/Bluey'),
                $resolver->isTitleOrBelowPath('/media/TV/Kids/Bluey/Season 01'),
            ],
        );
    }

    /** `Collections` with titles one folder down skips the collection name. */
    public function testACollectionsExceptionSkipsTheCollectionName(): void
    {
        $resolver = $this->exceptionResolver(1, [new TitleFolderException('Collections', 2)], '/media/Movies', 'movie');

        $this->assertSame(
            '/media/Movies/Collections/Star Wars/Star Wars (1977)',
            $resolver->getTitlePath('/media/Movies/Collections/Star Wars/Star Wars (1977)/Star Wars (1977).mkv'),
        );
        $this->assertSame('/media/Movies/Film One (2000)', $resolver->getTitlePath('/media/Movies/Film One (2000)/Film One (2000).mkv'));
        $this->assertFalse($resolver->isTitlePath('/media/Movies/Collections/Star Wars'));
        $this->assertTrue($resolver->isTitlePath('/media/Movies/Collections/Star Wars/Empire (1980)'));
        $this->assertFalse($resolver->isTitleOrBelowPath('/media/Movies/Collections/Star Wars'));
    }

    /** A loose show under a path set one folder down is its own title with "This folder". */
    public function testThisFolderMakesALooseShowItsOwnTitleOnADeeperPath(): void
    {
        $resolver = $this->exceptionResolver(2, [new TitleFolderException('Loose Show', 0)]);

        $this->assertSame('/media/TV/Loose Show', $resolver->getTitlePath('/media/TV/Loose Show/Season 01/Loose Show - S01E01.mkv'));
        $this->assertSame('/media/TV/Drama/The Bear', $resolver->getTitlePath('/media/TV/Drama/The Bear/Season 01/The Bear - S01E01.mkv'));
        $this->assertTrue($resolver->isTitlePath('/media/TV/Loose Show'));
        $this->assertFalse($resolver->isTitlePath('/media/TV/Loose Show/Season 01'));
        $this->assertFalse($resolver->isTitlePath('/media/TV/Drama'));
    }

    /**
     * Siblings that resolve at different depths never share a memoized answer.
     *
     * A loose file in a "This folder" exception, files directly in the root and an ordinary
     * title are resolved in walk order through one resolver, so each directory memo is tried.
     */
    public function testTheDirectoryMemoHoldsWhenSiblingsResolveAtDifferentDepths(): void
    {
        $resolver = $this->exceptionResolver(2, [new TitleFolderException('Loose Show', 0)]);

        $this->assertSame(
            [
                '/media/TV/Loose Show',
                '/media/TV/Loose Show',
                '/media/TV/Loose Show',
                '/media/TV/a.mkv',
                '/media/TV/b.mkv',
                '/media/TV/Drama/The Bear',
                '/media/TV/Drama/stray.mkv',
            ],
            [
                $resolver->getTitlePath('/media/TV/Loose Show/extra.mkv'),
                $resolver->getTitlePath('/media/TV/Loose Show/trailer.mkv'),
                $resolver->getTitlePath('/media/TV/Loose Show/Season 01/Loose Show - S01E01.mkv'),
                $resolver->getTitlePath('/media/TV/a.mkv'),
                $resolver->getTitlePath('/media/TV/b.mkv'),
                $resolver->getTitlePath('/media/TV/Drama/The Bear/The Bear - S01E01.mkv'),
                $resolver->getTitlePath('/media/TV/Drama/stray.mkv'),
            ],
        );
    }

    /** @param list<TitleFolderException> $exceptions */
    private function exceptionResolver(int $titleDepth, array $exceptions, string $root = '/media/TV', string $mediaType = 'series'): TitlePathResolver
    {
        return new TitlePathResolver(
            FixedLibraryRegistry::withPaths([new LibraryPath($root, $mediaType, $titleDepth, null, false, titleFolderExceptions: $exceptions)]),
            $this->createMountMapResolver($this->createConfigMock('any')),
        );
    }
}
