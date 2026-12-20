<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\MediaItemKind;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A side file has a line of its own and never joins the line of a video, whichever file a scan
 * walks first. A line holds the versions of one file, so a `.nfo` or a `cover.jpg` on a video's
 * line would read as a version of that video. The lab once found a release's `.mp4` sharing a line
 * with its `.nfo`, and `cover.jpg` on a track's line, so each case is run in both orders here.
 */
final class ASideFileNeverJoinsAVideosLineTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $root;
    private string $now = '2026-09-17 10:00:00';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('companion-dedicated');
        $this->root = str_replace('\\', '/', $this->tempDir) . '/Root';
        mkdir($this->root, 0777, true);
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    /**
     * An unknown-type library, which is the preparer's release folder. The video takes a line of
     * media and the `.nfo` beside it a side file's line, whichever the walk reaches first.
     *
     * @param list<string> $order
     */
    #[DataProvider('walkOrders')]
    public function testASideFileInAnUnknownLibraryHasALineOfItsOwn(array $order): void
    {
        $titleId = $this->title('/Release');
        $resolver = $this->resolver('unknown');

        $items = [];
        foreach ($order as $extension) {
            $items[$extension] = $resolver->resolveItemIdForEntries($titleId, null, null, [], $this->now, $extension);
        }

        self::assertNotSame($items['mp4'], $items['nfo'], 'The nfo does not share the film\'s identity.');
        self::assertSame(MediaItemKind::MEDIA, $this->kindOf($items['mp4']));
        self::assertSame(MediaItemKind::COMPANION, $this->kindOf($items['nfo']));
    }

    /**
     * A music library with a track whose number will not parse, so it takes a line that links no
     * track, and a `cover.jpg` beside it.
     *
     * @param list<string> $order
     */
    #[DataProvider('musicWalkOrders')]
    public function testASideFileInAMusicLibraryHasALineOfItsOwn(array $order): void
    {
        $titleId = $this->title('/Artist/Album');
        $resolver = $this->resolver('music');

        $items = [];
        foreach ($order as $extension) {
            // A track whose name yielded no number reaches the resolver with no volume and no
            // entries, which is the shape of a line that links nothing.
            $items[$extension] = $resolver->resolveItemIdForEntries($titleId, MediaKind::Music, null, [], $this->now, $extension);
        }

        self::assertNotSame($items['flac'], $items['jpg'], 'The cover does not hold the track\'s identity.');
        self::assertSame(MediaItemKind::MEDIA, $this->kindOf($items['flac']));
        self::assertSame(MediaItemKind::COMPANION, $this->kindOf($items['jpg']));
    }

    /** Two side files are two files, so each has a line of its own. */
    public function testEachSideFileOfATitleHasALineOfItsOwn(): void
    {
        $titleId = $this->title('/Release');
        $resolver = $this->resolver('unknown');

        $video = $resolver->resolveItemIdForEntries($titleId, null, null, [], $this->now, 'mkv');
        $first = $resolver->resolveItemIdForEntries($titleId, null, null, [], $this->now, 'nfo');
        $second = $resolver->resolveItemIdForEntries($titleId, null, null, [], $this->now, 'txt');

        self::assertCount(3, array_unique([$video, $first, $second]));
        self::assertSame([MediaItemKind::COMPANION, MediaItemKind::COMPANION], [$this->kindOf($first), $this->kindOf($second)]);
    }

    public function testTwoUnparsableMediaFilesTakeTwoLines(): void
    {
        $titleId = $this->title('/Release');
        $resolver = $this->resolver('unknown');

        $first = $resolver->resolveItemIdForEntries($titleId, null, null, [], $this->now, 'mkv');
        $second = $resolver->resolveItemIdForEntries($titleId, null, null, [], $this->now, 'mkv');

        self::assertNotSame($first, $second, 'A line holds the versions of one file.');
    }

    /** A film's subtitle has a line of its own too, never the film's line. */
    public function testAFilmsSideFileHasALineOfItsOwn(): void
    {
        $titleId = $this->title('/Film (2020)');
        $resolver = $this->resolver('movie');

        $film = $resolver->resolveItemIdForEntries($titleId, MediaKind::Movie, null, [], $this->now, 'mkv');
        $subtitle = $resolver->resolveItemIdForEntries($titleId, MediaKind::Movie, null, [], $this->now, 'srt');

        self::assertNotSame($film, $subtitle);
        self::assertSame([MediaItemKind::MEDIA, MediaItemKind::COMPANION], [$this->kindOf($film), $this->kindOf($subtitle)]);
    }

    public function testAnEpisodesVideoHasALineOfMedia(): void
    {
        $titleId = $this->title('/Show');
        $resolver = $this->resolver('series');

        $itemId = $resolver->resolveItemIdForEntries($titleId, MediaKind::Series, 1, [1], $this->now, 'mkv');

        self::assertSame(MediaItemKind::MEDIA, $this->kindOf($itemId));
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function walkOrders(): iterable
    {
        yield 'media first' => [['mp4', 'nfo']];
        yield 'companion first' => [['nfo', 'mp4']];
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function musicWalkOrders(): iterable
    {
        yield 'track first' => [['flac', 'jpg']];
        yield 'cover first' => [['jpg', 'flac']];
    }

    private function kindOf(int $itemId): string
    {
        $row = $this->db()->querySingle('SELECT kind FROM media_items WHERE id = ' . $itemId, true);

        return is_array($row) ? RowCast::string($row['kind'] ?? null) : '';
    }

    private function title(string $relativePath): int
    {
        $titlePath = $this->root . $relativePath;
        $repository = new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        return self::assertSucceeded($repository->createTitle(
            new TitleMetadata($titlePath, basename($titlePath), null, null, null, null),
            $this->now,
        ));
    }

    private function resolver(string $mediaType): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([
            new Library('media', 'Media', '', [new LibraryPath($this->root, $mediaType, 1, null, false)]),
        ]);
        $registry->method('getMediaKindForPath')->willReturn(MediaKind::fromPathType($mediaType));

        return new MediaItemIdentityResolver(
            new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            new MediaTypeClassifier($registry),
            new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $this->optionsFactory(), self::createStub(\App\Config\Registry\LibraryRegistry::class), self::createStub(\App\Library\Paths\TitlePathResolver::class), $logger)),
            new FilmFileRoleParser(),
            new \App\Library\Identity\FilmPartStacks(new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()), new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain(new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()), new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            new \App\Library\Identity\EntryPartStacks(new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain(new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()), new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            $logger,
        );
    }

    private function optionsFactory(): LibraryOptionsFactory
    {
        $factory = self::createStub(LibraryOptionsFactory::class);
        $factory->method('create')->willReturn(new LibraryScanOptions(
            '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i',
        ));

        return $factory;
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(
                new \App\Core\Utils\SystemMonotonicClock(),
                $config,
                self::createStub(LoggerInterface::class),
            );
        }

        return $this->mainDatabase;
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function runMigration(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
