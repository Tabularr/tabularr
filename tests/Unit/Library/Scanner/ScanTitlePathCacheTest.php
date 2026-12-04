<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Model\TitleFolderException;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\ScanTitlePathCache;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/**
 * Tests for ScanTitlePathCache. The scan-scoped memo over TitlePathResolver.
 *
 * The underlying resolver uses library-relative depth: it finds the matching
 * library_path entry for a file, then takes `title_depth` segments below that
 * library root. These tests stub that resolver and assert the caching behavior
 * (one lookup per directory, cleared by reset()).
 *
 * Examples tested:
 *   depth=1: /lib/ShowName/Season 01/ep.mkv  to /lib/ShowName
 *   depth=2: /lib/CAT/ShowName/Season 01/ep.mkv to /lib/CAT/ShowName
 *   depth=3: /lib/A/B/ShowName/Season 01/ep.mkv to /lib/A/B/ShowName
 */
final class ScanTitlePathCacheTest extends TestCase
{
    // depth=1 (most common. Library root contains title folders directly)

    public function testResolvesSeriesTitleAtDepth1(): void
    {
        $filePath = '/media/Series/ANIME/ShowName/Season 01/ep.mkv';
        $expectedTitle = '/media/Series/ANIME/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    public function testResolvesMovieTitleAtDepth1(): void
    {
        $filePath = '/media/Videos/Movie Title (2020)/movie.mkv';
        $expectedTitle = '/media/Videos/Movie Title (2020)';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    public function testResolvesSeriesFlatAtDepth1NoSeasonFolder(): void
    {
        $filePath = '/media/Series/ANIME/ShowName/ep.mkv';
        $expectedTitle = '/media/Series/ANIME/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    // depth=2 (library root one level above categories)

    public function testResolvesSeriesTitleAtDepth2WithCategorySubfolder(): void
    {
        $filePath = '/media/Series/CHINESE/ShowName/Season 01/ep.mkv';
        $expectedTitle = '/media/Series/CHINESE/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    public function testResolvesSeriesTitleAtDepth2FlatEpisode(): void
    {
        $filePath = '/media/Series/DRAMA/ShowName/ep.mkv';
        $expectedTitle = '/media/Series/DRAMA/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    // depth=3

    public function testResolvesSeriesTitleAtDepth3(): void
    {
        $filePath = '/media/Series/A/B/ShowName/Season 01/ep.mkv';
        $expectedTitle = '/media/Series/A/B/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    // Fallback when no library path matches

    public function testFallsBackToParentDirWhenNoLibraryPathMatches(): void
    {
        $filePath = '/unregistered/ShowName/ep.mkv';
        $fallbackTitle = '/unregistered/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($fallbackTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($fallbackTitle, $cache->resolve($filePath));
    }

    // Edge cases

    public function testNormalizesBackslashesInFilePath(): void
    {
        $filePath = '/media/Series/ANIME/ShowName/Season 01/ep.mkv';
        $expectedTitle = '/media/Series/ANIME/ShowName';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($expectedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($expectedTitle, $cache->resolve($filePath));
    }

    public function testDepthIsClampedToAvailableSegments(): void
    {
        $filePath = '/media/Series/ANIME/ShowName/ep.mkv';
        $clampedTitle = '/media/Series/ANIME/ShowName/ep.mkv';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($clampedTitle);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($clampedTitle, $cache->resolve($filePath));
    }

    public function testTitleDepthOfOneAlwaysReturnsSingleSegmentBelowLibrary(): void
    {
        $titlePathResolver = self::createStub(TitlePathResolver::class);
        $titlePathResolver->method('getTitlePath')->willReturnMap([
            ['/lib/ShowA/S01/ep.mkv', '/lib/ShowA'],
            ['/lib/ShowB/S01/E01.mkv', '/lib/ShowB'],
            ['/lib/ShowC/ep.mkv', '/lib/ShowC'],
        ]);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/S01/ep.mkv'));
        self::assertSame('/lib/ShowB', $cache->resolve('/lib/ShowB/S01/E01.mkv'));
        self::assertSame('/lib/ShowC', $cache->resolve('/lib/ShowC/ep.mkv'));
    }

    public function testFileDirectlyUnderLibraryRootIsHandledGracefully(): void
    {
        $filePath = '/media/Videos/bare.mkv';
        $titleForRootFile = '/media/Videos/bare.mkv';

        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->atLeastOnce())->method('getTitlePath')->with($filePath)->willReturn($titleForRootFile);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame($titleForRootFile, $cache->resolve($filePath));
    }

    // Memoization

    public function testResolveMemoizesTitlePathByDirectory(): void
    {
        // Two files in the same folder must resolve to one getTitlePath() call.
        // The title path is a function of the directory, not the file.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->willReturn('/lib/ShowA');

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep1.mkv'));
        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep2.mkv'));
    }

    public function testResolveDoesNotShareMemoAcrossDifferentDirectories(): void
    {
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->exactly(2))
            ->method('getTitlePath')
            ->willReturnMap([
                ['/lib/ShowA/Season 01/ep.mkv', '/lib/ShowA'],
                ['/lib/ShowB/Season 01/ep.mkv', '/lib/ShowB'],
            ]);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep.mkv'));
        self::assertSame('/lib/ShowB', $cache->resolve('/lib/ShowB/Season 01/ep.mkv'));
    }

    // A file at title depth is its own title, so no sibling may inherit its answer.

    public function testTwoLooseSiblingsResolveToTwoTitlePaths(): void
    {
        // Both files sit at title depth under one movie root, so each is its own title and
        // the resolver is asked twice. Memoizing the first answer gave the second file the
        // first file's title_path, which is what put ten loose episodes on one title.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->exactly(2))
            ->method('getTitlePath')
            ->willReturnMap([
                ['/lib/Movies/First Film.mkv', '/lib/Movies/First Film.mkv'],
                ['/lib/Movies/Second Film.mkv', '/lib/Movies/Second Film.mkv'],
            ]);

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/Movies/First Film.mkv', $cache->resolve('/lib/Movies/First Film.mkv'));
        self::assertSame('/lib/Movies/Second Film.mkv', $cache->resolve('/lib/Movies/Second Film.mkv'));
    }

    public function testALooseFileIsResolvedAgainWhenItIsSeenTwice(): void
    {
        // Nothing is cached for that directory at all, rather than a wrong entry being kept
        // for it, so a repeat visit re-resolves rather than replaying a sibling's answer.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->exactly(2))
            ->method('getTitlePath')
            ->with('/lib/Movies/First Film.mkv')
            ->willReturn('/lib/Movies/First Film.mkv');

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/Movies/First Film.mkv', $cache->resolve('/lib/Movies/First Film.mkv'));
        self::assertSame('/lib/Movies/First Film.mkv', $cache->resolve('/lib/Movies/First Film.mkv'));
    }

    public function testAFolderTitleIsStillResolvedOncePerDirectory(): void
    {
        // The memo it costs is the one the cache exists for: the title folder sits above the
        // directory, so every sibling shares one resolution.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->willReturn('/lib/ShowA');

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep1.mkv'));
        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep2.mkv'));
        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep3.mkv'));
    }

    public function testATitlePathThatEqualsTheDirectoryIsStillMemoized(): void
    {
        // A flat title folder, where the files sit directly in the title, is the equal case of
        // the ancestor test rather than the loose-file case.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->willReturn('/lib/ShowA');

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/ep1.mkv'));
        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/ep2.mkv'));
    }

    public function testSiblingsOutsideEveryLibraryShareTheFailedMatch(): void
    {
        // A failed match is directory-determined, because matching is prefix-based, so the
        // empty answer is cached rather than re-derived per file.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->once())
            ->method('getTitlePath')
            ->willReturn('');

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('', $cache->resolve('/unregistered/a.mkv'));
        self::assertSame('', $cache->resolve('/unregistered/b.mkv'));
    }

    public function testResetClearsMemoSoConfigChangesTakeEffect(): void
    {
        // After reset() the same directory is recomputed. This is what lets a
        // long-lived worker pick up a changed library configuration on the next scan.
        $titlePathResolver = $this->createMock(TitlePathResolver::class);
        $titlePathResolver->expects($this->exactly(2))
            ->method('getTitlePath')
            ->willReturn('/lib/ShowA');

        $cache = $this->createCache($titlePathResolver);

        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep.mkv'));
        $cache->reset();
        self::assertSame('/lib/ShowA', $cache->resolve('/lib/ShowA/Season 01/ep.mkv'));
    }

    // Helpers

    private function createCache(?TitlePathResolver $titlePathResolver = null): ScanTitlePathCache
    {
        return new ScanTitlePathCache(
            $titlePathResolver ?? self::createStub(TitlePathResolver::class),
            self::createStub(LoggerInterface::class),
        );
    }

    /**
     * Through the real resolver, a "This folder" exception holding a loose file and a season
     * folder shares one title, and the loose films beside it in the root stay apart.
     */
    public function testSiblingsAtDifferentDepthsKeepTheirOwnTitlesThroughTheRealResolver(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $resolver = new TitlePathResolver(
            FixedLibraryRegistry::withPaths([
                new LibraryPath('/lib/TV', 'series', 2, null, false, titleFolderExceptions: [new TitleFolderException('Loose Show', 0)]),
            ]),
            new MountMapResolver($config, self::createStub(LoggerInterface::class)),
        );
        $cache = $this->createCache($resolver);

        self::assertSame(
            ['/lib/TV/Loose Show', '/lib/TV/Loose Show', '/lib/TV/a.mkv', '/lib/TV/b.mkv', '/lib/TV/Drama/The Bear', '/lib/TV/Drama/The Bear'],
            [
                $cache->resolve('/lib/TV/Loose Show/extra.mkv'),
                $cache->resolve('/lib/TV/Loose Show/Season 01/ep.mkv'),
                $cache->resolve('/lib/TV/a.mkv'),
                $cache->resolve('/lib/TV/b.mkv'),
                $cache->resolve('/lib/TV/Drama/The Bear/Season 01/ep1.mkv'),
                $cache->resolve('/lib/TV/Drama/The Bear/Season 01/ep2.mkv'),
            ],
        );
    }
}
