<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Unmanicured;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Library\Extensions\FileTypeService;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EpisodeParser;
use App\Library\Scanner\FilmFileRole;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\TitleMetadataParser;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnmanicuredFamily;
use UnmanicuredFixtures;

require_once __DIR__ . '/../../../Support/Unmanicured/unmanicured-fixtures.php';

/**
 * Every fixture name of `tests/Support/Unmanicured/unmanicured-fixtures.php`, through
 * every parser that reads a name, pinned to the verdict the code gives today.
 *
 * The lab measures what a scan of those names builds. This measures what the parsers under the
 * scan say about them, so a lab finding is about integration and a parser that drifts fails
 * here instead of two phases later against a tree nobody can rerun. The catalog the cases
 * come from is `tests/Support/Unmanicured/unmanicured-fixtures.php`, which is also what the generator builds
 * the tree and the manifest from, so there is one list rather than two.
 *
 * A verdict here is not an endorsement. `1x01` records a null season because the app reads no
 * such notation, and `S01E16E17` records one episode because the second is lost. A parser fix
 * that ships flips the catalog in the same commit.
 *
 * The parsers are constructed directly rather than through the container, because each one is
 * pure string logic over a basename and the container would bring a database with it.
 *
 * There is one data provider per parser rather than per family, each walking
 * every family and naming its cases `F6 56 Days/Season 1/56 Days 1x01.mkv`, which covers the
 * same names and reports a parser that drifted as one failing method rather than as thirteen.
 * No parser reads a track from a music name, because a music file's entries come from its
 * tags.
 */
final class UnmanicuredFixtureNamesTest extends TestCase
{
    /** The pattern `LibraryOptionsFactory` ships, which is what a scan runs unless a CLI define overrides it. */
    private const string RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    /** The library root the fixture tree is generated under, which only has to be absolute. */
    private const string LIBRARY_ROOT = '/media/unmanicured';

    /**
     * `EpisodeParser` over every fixture basename, in every family.
     *
     * It runs over the music and movie families too, although a scan never asks it there,
     * because the catalog records one verdict per name and a name that would parse in a
     * series library is worth knowing about wherever it sits.
     *
     * @param list<int> $episodes
     */
    #[DataProvider('everyFileProvider')]
    public function testEpisodeParserVerdict(string $path, ?int $season, array $episodes): void
    {
        $parser = new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class));

        $result = $parser->parse(basename($path));

        self::assertSame($season, $result->getSeason(), $path);
        self::assertSame($episodes, $result->getEpisodes(), $path);
    }

    /**
     * The same names under the extended notations, with the season folder above each one.
     *
     * It is a second verdict per name rather than a second catalog, so the two are read side
     * by side and a name that moves shows up as a diff of one line. Everything outside F6
     * records no extended verdict, which means "the same as strict", and that is the half of
     * this test that matters most: extended must not move a Servarr-named file, a movie, a
     * track or a junk file.
     *
     * @param list<int> $episodes
     */
    #[DataProvider('everyFileExtendedProvider')]
    public function testEpisodeParserVerdictUnderExtendedNotations(
        string $path,
        ?string $seasonFolder,
        ?int $season,
        array $episodes,
    ): void {
        $parser = new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class));

        $result = $parser->parse(
            basename($path),
            SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED,
            $seasonFolder === null ? null : self::titlePathResolver()->extractSeasonNumber($path),
        );

        self::assertSame($season, $result->getSeason(), $path);
        self::assertSame($episodes, $result->getEpisodes(), $path);
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2: int|null, 3: list<int>}> */
    public static function everyFileExtendedProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                yield $family->key . ' ' . $file->path => [
                    self::LIBRARY_ROOT . '/' . $family->root . '/' . $file->path,
                    $file->seasonFolder,
                    $file->extendedSeason(),
                    $file->extendedEpisodes(),
                ];
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: int|null, 2: list<int>}> */
    public static function everyFileProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                yield $family->key . ' ' . $file->path => [$file->path, $file->season, $file->episodes];
            }
        }
    }

    /**
     * `MediaPartParser` under the family's own media type. A file's part is its stack among
     * the videos of its folder, and a path with no kind is part 1.
     *
     * @param list<string> $siblings
     */
    #[DataProvider('everyFilePartProvider')]
    public function testMediaPartParserVerdict(string $path, string $mediaType, array $siblings, int $partNumber): void
    {
        $kind = MediaKind::fromPathType($mediaType);
        $part = $kind === null ? 1 : (new MediaPartParser())->stackPart(basename($path), $siblings, $kind);

        self::assertSame($partNumber, $part, $path);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: list<string>, 3: int}> */
    public static function everyFilePartProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                $siblings = [];
                foreach ($family->files as $other) {
                    if ($other !== $file && dirname($other->path) === dirname($file->path)
                        && FileTypeService::isPrimaryMediaExtension(pathinfo($other->path, PATHINFO_EXTENSION))) {
                        $siblings[] = basename($other->path);
                    }
                }
                yield $family->key . ' ' . $file->path => [$file->path, $family->mediaType, $siblings, $file->partNumber];
            }
        }
    }

    /**
     * `FilmFileRoleParser` over every fixture path below its title path, in every family.
     *
     * It runs outside the movie families too, the way the episode verdict runs outside the
     * series ones, so F7's `Extras` and `Featurettes` folders record what a film's would.
     */
    #[DataProvider('everyFileFilmRoleProvider')]
    public function testFilmFileRoleVerdict(string $path, string $titlePath, string $filmRole): void
    {
        self::assertSame(FilmFileRole::from($filmRole), (new FilmFileRoleParser())->parse($path, $titlePath), $path);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function everyFileFilmRoleProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                $titlePath = implode('/', array_slice(explode('/', $file->path), 0, $family->titleDepth));
                $familyRoot = self::LIBRARY_ROOT . '/' . $family->root . '/';
                yield $family->key . ' ' . $file->path => [
                    $familyRoot . $file->path,
                    $familyRoot . $titlePath,
                    $file->filmRole,
                ];
            }
        }
    }

    /**
     * What the split task would name each output segment, which is the strict episodes above
     * through `SplitSegmentNamer`.
     *
     * The task takes its episodes from the identity chain and falls back to `EpisodeParser`
     * here, so a name is read once. A file holding fewer than two episodes is never split and
     * records null.
     *
     * @param list<string>|null $splitSegments
     */
    #[DataProvider('everyFileSplitProvider')]
    public function testSplitSegmentNamerVerdict(string $path, ?array $splitSegments): void
    {
        $parser = new EpisodeParser(self::RANGE_PATTERN, self::createStub(LoggerInterface::class));
        $parsed = $parser->parse(basename($path));
        $season = $parsed->getSeason();
        $episodes = $parsed->getEpisodes();

        if (count($episodes) < 2 || $season === null) {
            self::assertNull($splitSegments, $path . ' holds no pair of episodes to split');

            return;
        }

        $namer = new SplitSegmentNamer();
        $segments = $namer->segmentsFor($path, $season, $episodes);
        self::assertNotNull($segments, $path);
        self::assertSame($splitSegments, array_map(
            static fn(array $ep): string => (new SplitSegmentNamer())->epToString($ep),
            $segments,
        ), $path);
    }

    /** @return iterable<string, array{0: string, 1: list<string>|null}> */
    public static function everyFileSplitProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                yield $family->key . ' ' . $file->path => [$file->path, $file->splitSegments];
            }
        }
    }

    /**
     * `TitlePathResolver::extractSeasonFolder()`, which decides how a batch task groups its
     * files and decides nothing about identity. `Season1` without a space matches, because the
     * pattern's `\s*` allows none, and `S01`, `Series 1`, `Staffel 1`, `Extras` and
     * `Featurettes` do not.
     */
    #[DataProvider('everyFileSeasonFolderProvider')]
    public function testSeasonFolderVerdict(string $path, ?string $seasonFolder): void
    {
        self::assertSame($seasonFolder, self::titlePathResolver()->extractSeasonFolder($path), $path);
    }

    /** @return iterable<string, array{0: string, 1: string|null}> */
    public static function everyFileSeasonFolderProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                yield $family->key . ' ' . $file->path => [
                    self::LIBRARY_ROOT . '/' . $family->root . '/' . $file->path,
                    $file->seasonFolder,
                ];
            }
        }
    }

    /**
     * `TitleMetadataParser` over every title the fixture tree produces, folder titles and loose
     * files alike. A loose file is recognized by the title path and the file path naming the
     * same thing on disk, which is the only way the cleaner ever runs.
     */
    #[DataProvider('everyTitleProvider')]
    public function testTitleMetadataVerdict(
        string $titlePath,
        string $filePath,
        string $mediaType,
        int $titleDepth,
        string $title,
        ?int $releaseYear,
        ?int $tvdbId,
        ?int $tmdbId,
        ?string $artist,
    ): void {
        $libraryRegistry = self::createStub(LibraryRegistry::class);
        $libraryRegistry->method('getMediaKindForPath')->willReturn(MediaKind::fromPathType($mediaType));
        $libraryRegistry->method('getTitleDepthForPath')->willReturn($titleDepth);
        $parser = new TitleMetadataParser(self::createStub(LoggerInterface::class), $libraryRegistry);

        $metadata = $parser->parse($titlePath, $filePath);

        self::assertSame($title, $metadata->getTitle(), $titlePath);
        self::assertSame($releaseYear, $metadata->getReleaseYear(), $titlePath);
        self::assertSame($tvdbId, $metadata->getTvdbId(), $titlePath);
        self::assertSame($tmdbId, $metadata->getTmdbId(), $titlePath);
        self::assertSame($artist, $metadata->getArtist(), $titlePath);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: int, 4: string,
     *     5: int|null, 6: int|null, 7: int|null, 8: string|null}>
     */
    public static function everyTitleProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->titles as $titleFixture) {
                $titlePath = self::LIBRARY_ROOT . '/' . $family->root . '/' . $titleFixture->path;
                yield $family->key . ' ' . $titleFixture->path => [
                    $titlePath,
                    $titleFixture->looseFile ? $titlePath : '',
                    $family->mediaType,
                    $family->titleDepth,
                    $titleFixture->title,
                    $titleFixture->releaseYear,
                    $titleFixture->tvdbId,
                    $titleFixture->tmdbId,
                    $titleFixture->artist,
                ];
            }
        }
    }

    /**
     * Every title the catalog claims is one the file list actually produces, and every file
     * lands on one of them.
     *
     * Without it a family could record a title nothing creates, or miss one, and the manifest
     * would state a title count the tree cannot reach while every per-name verdict above still
     * passed.
     */
    #[DataProvider('familyProvider')]
    public function testEveryFileLandsOnADeclaredTitle(UnmanicuredFamily $family): void
    {
        $declared = [];
        foreach ($family->titles as $titleFixture) {
            $declared[$titleFixture->path] = true;
        }

        $reached = [];
        foreach ($family->files as $file) {
            $components = explode('/', $file->path);
            $titlePath = implode('/', array_slice($components, 0, $family->titleDepth));
            $reached[$titlePath] = true;

            self::assertArrayHasKey($titlePath, $declared, $family->key . ' ' . $file->path);
        }

        $declaredPaths = array_keys($declared);
        $reachedPaths = array_keys($reached);
        sort($declaredPaths);
        sort($reachedPaths);

        self::assertSame($declaredPaths, $reachedPaths, $family->key . ' declares a title no file reaches');
    }

    /**
     * A resolver whose two dependencies are inert, because `extractSeasonFolder()` is a regex
     * over the path it is handed and touches neither the library registry nor the mount map.
     */
    private static function titlePathResolver(): TitlePathResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new TitlePathResolver(
            self::createStub(LibraryRegistry::class),
            new MountMapResolver($config, self::createStub(LoggerInterface::class)),
        );
    }

    /** @return iterable<string, array{0: UnmanicuredFamily}> */
    public static function familyProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            yield $family->key => [$family];
        }
    }
}
