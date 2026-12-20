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
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\PartsReadAgain;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A movie file's part comes from its folder's stack, so the order files arrive in never changes
 * where they land, and a stack that forms renumbers an item rather than parting its rows.
 *
 * Each file is resolved and then recorded, the way a scan inserts it. See
 * docs/MEDIA_IDENTITY.md "Split files".
 */
final class FilmPartStackResolutionTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $root;
    private string $now = '2026-10-29 10:00:00';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('film-parts');
        $this->root = str_replace('\\', '/', $this->tempDir) . '/Movies';
        mkdir($this->root, 0777, true);
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    public function testPartsInOrderTakeOneItemEach(): void
    {
        $title = $this->root . '/Sherlock Jr. (1924)';
        $titleId = $this->title($title);

        $one = $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd1.mkv');
        $two = $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd2.mkv');

        self::assertNotSame($one, $two);
        self::assertSame([1, 2], [$this->partOf($one), $this->partOf($two)]);
    }

    /** The `cd2` item keeps its id and its rows, replaced versions included, as part 2. */
    public function testACd2ScannedFirstIsRenumberedInPlaceWhenItsCd1Arrives(): void
    {
        $title = $this->root . '/Sherlock Jr. (1924)';
        $titleId = $this->title($title);

        $early = $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd2.mkv');
        $replaced = $this->record($early, $title . '/Sherlock Jr. (1924) - cd2.avi');
        $this->mainDatabase()->getDb()->exec("UPDATE media_files SET deleted_at = '" . $this->now . "' WHERE id = " . $replaced);
        self::assertSame(1, $this->partOf($early), 'Alone, cd2 is the whole film.');

        $one = $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd1.mkv');

        self::assertSame(2, $this->partOf($early));
        self::assertNotSame($early, $one);
        self::assertSame(1, $this->partOf($one));
        self::assertSame($early, $this->itemOfFile($replaced));
    }

    /** A side file goes with the part whose name it extends, and a poster names no part. */
    public function testASideFileGoesWithThePartWhoseStemItExtends(): void
    {
        $title = $this->root . '/Sherlock Jr. (1924)';
        $titleId = $this->title($title);
        $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd1.mkv');
        $two = $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd2.mkv');

        $subtitle = $this->arrive($titleId, $title, 'Sherlock Jr. (1924) - cd2.en.srt');
        $poster = $this->arrive($titleId, $title, 'poster.jpg');

        self::assertSame([$two, 2], [$this->videoOf($subtitle), $this->partOf($subtitle)]);
        self::assertSame([0, 1], [$this->videoOf($poster), $this->partOf($poster)]);
    }

    public function testALonePartTwoInItsTitleIsTheWholeFilm(): void
    {
        $title = $this->root . '/Harry Potter and the Deathly Hallows Part 2 (2011)';
        $titleId = $this->title($title);

        $film = $this->arrive($titleId, $title, 'Harry Potter and the Deathly Hallows Part 2 (2011) [Remux-1080p].mkv');

        self::assertSame(1, $this->partOf($film));
    }

    /**
     * A whole film and a lone part beside it are two files, so each has a line of its own, and the
     * part's line alone becomes part 2 when its first part arrives, which takes a line of its own.
     */
    public function testAWholeFilmKeepsItsLineWhenALonePartBesideItBecomesPartTwo(): void
    {
        $title = $this->root . '/Rovan Tels (1942)';
        $titleId = $this->title($title);
        $version = $this->arrive($titleId, $title, 'Rovan Tels (1942).mkv');
        $lone = $this->arrive($titleId, $title, 'Rovan Tels (1942) - cd2.mkv');
        self::assertNotSame($version, $lone);

        $one = $this->arrive($titleId, $title, 'Rovan Tels (1942) - cd1.mkv');

        self::assertCount(3, array_unique([$version, $lone, $one]));
        self::assertSame([1, 2, 1], [$this->partOf($version), $this->partOf($lone), $this->partOf($one)]);
    }

    /** Resolves a file as a scan does, then records it, and returns its item. */
    private function arrive(int $titleId, string $titlePath, string $belowTitle): int
    {
        $filePath = $titlePath . '/' . $belowTitle;
        $itemId = $this->resolver()->resolveItemIdForEntries(
            $titleId,
            MediaKind::Movie,
            null,
            [],
            $this->now,
            strtolower(pathinfo($filePath, PATHINFO_EXTENSION)),
            [],
            $filePath,
            $titlePath,
        );
        $this->record($itemId, $filePath);

        return $itemId;
    }

    private function record(int $itemId, string $filePath): int
    {
        // The file is written too, because a line whose file is gone from the disk takes the next file.
        if (!is_dir(dirname($filePath))) {
            mkdir(dirname($filePath), 0777, true);
        }
        file_put_contents($filePath, 'video');
        $db = $this->mainDatabase()->getDb();
        $insert = $db->prepare('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:item, :path, :name, :ext, 1, 1, :now)');
        self::assertNotFalse($insert);
        $insert->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $insert->bindValue(':path', $filePath, SQLITE3_TEXT);
        $insert->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $insert->bindValue(':ext', strtolower(pathinfo($filePath, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $insert->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());

        return (int) $db->lastInsertRowID();
    }

    /** The line of the video the side file's line `$itemId` names, or 0 where it names none. */
    private function videoOf(int $itemId): int
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT video_item_id FROM media_items WHERE id = ' . $itemId, true);

        return is_array($row) ? RowCast::int($row['video_item_id'] ?? 0) : 0;
    }

    private function partOf(int $itemId): int
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT part_number FROM media_items WHERE id = ' . $itemId, true);

        return is_array($row) ? RowCast::int($row['part_number'] ?? null) : 0;
    }

    private function itemOfFile(int $fileId): int
    {
        $row = $this->mainDatabase()->getDb()->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId, true);

        return is_array($row) ? RowCast::int($row['media_item_id'] ?? null) : 0;
    }

    private function title(string $titlePath): int
    {
        return self::assertSucceeded($this->repository()->createTitle(
            new TitleMetadata($titlePath, basename($titlePath), null, null, null, null),
            $this->now,
        ));
    }

    private function repository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function resolver(): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getLibraries')->willReturn([
            new Library('films', 'Films', '', [new LibraryPath($this->root, 'movie', 1, null, false)]),
        ]);
        $registry->method('getMediaKindForPath')->willReturn(MediaKind::Movie);
        $options = self::createStub(LibraryOptionsFactory::class);
        $options->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i'));

        return new MediaItemIdentityResolver(
            $this->repository(),
            new MediaTypeClassifier($registry),
            new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $options, self::createStub(LibraryRegistry::class), self::createStub(TitlePathResolver::class), $logger)),
            new FilmFileRoleParser(),
            new FilmPartStacks($this->repository(), new FilmFileRoleParser(), new MediaPartParser(), new PartsReadAgain($this->repository(), new MediaPartParser(), $logger), $logger),
            new \App\Library\Identity\EntryPartStacks($this->repository(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($this->repository(), new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            $logger,
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
