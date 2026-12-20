<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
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
use App\Library\Identity\EntryPartStacks;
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
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An episode's part comes from its folder's stack, so an episode whose title names a part is
 * one item, and a true split is two whose order of arrival never matters.
 *
 * The names are the second purge's production names. Each file is resolved and then recorded,
 * the way a scan inserts it. See docs/MEDIA_IDENTITY.md "Split files".
 */
final class EntryPartStackResolutionTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private const string GILMORE = 'Willow Corner (2000) - S01E17 - [NYX3][WEBDL-1080p][EAC3 2.0][x265] - The Breakup';
    private const string SEINFELD = 'Townhall (1988) - S07E22 - [CMv1 HDTV-720p][AAC 2.0][x265] - The Garage Deposit';

    private string $tempDir;
    private string $root;
    private string $now = '2026-11-17 10:00:00';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('entry-parts');
        $this->root = str_replace('\\', '/', $this->tempDir) . '/TV';
        mkdir($this->root, 0777, true);
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    /**
     * Production stored this file as part 2 of S01E17 with no part 1. When a rename drops
     * `Part 2`, the file must stay on the episode's one item and keep its history.
     */
    public function testAnEpisodeTitledPartTwoIsTheWholeEpisodeAndARenameKeepsItsItem(): void
    {
        $season = $this->season('Willow Corner (2000) {tvdb-90001}');
        [$titleId, $folder] = $season;

        $named = $this->arrive($titleId, $folder, self::GILMORE . ' Part 2 -GroupHD.mkv', 1, [17]);
        $this->gone($folder . '/' . self::GILMORE . ' Part 2 -GroupHD.mkv');
        $renamed = $this->arrive($titleId, $folder, self::GILMORE . ' -GroupHD.mkv', 1, [17]);

        self::assertSame(1, $this->partOf($named));
        self::assertSame($named, $renamed);
    }

    /** A part a split cuts from a file is a new file, so it starts a line even where its episode has a line whose file is gone. */
    public function testAPartASplitCutsStartsALineOfItsOwn(): void
    {
        [$titleId, $folder] = $this->season('Willow Corner (2000) {tvdb-90001}');
        $old = $this->arrive($titleId, $folder, 'Willow Corner - S01E02 - Old.mkv', 1, [2]);
        $this->gone($folder . '/Willow Corner - S01E02 - Old.mkv');

        $part = $this->resolver()->resolveItemIdForEntries($titleId, MediaKind::Series, 1, [2], $this->now, 'mkv', [], $folder . '/Willow Corner - S01E02.mkv', dirname($folder), startsLine: true);
        $upgrade = $this->resolver()->resolveItemIdForEntries($titleId, MediaKind::Series, 1, [2], $this->now, 'mkv', [], $folder . '/Willow Corner - S01E02 - New.mkv', dirname($folder));

        self::assertNotSame($old, $part);
        self::assertGreaterThan(0, $part);
        self::assertSame($old, $upgrade, 'A file a scan finds continues the line whose file is gone.');
    }

    /** Townhall's two-part story is two episodes, so each is part 1 of its own episode. */
    public function testATwoPartStoryOverTwoEpisodesIsTwoWholeEpisodes(): void
    {
        [$titleId, $folder] = $this->season('Townhall (1988) {tvdb-90002}', 7);

        $first = $this->arrive($titleId, $folder, 'Townhall (1988) - S07E21 - [CMv1 HDTV-720p][AAC 2.0][x265] - The Garage Deposit Part 1.mkv', 7, [21]);
        $second = $this->arrive($titleId, $folder, self::SEINFELD . ' Part 2.mkv', 7, [22]);

        self::assertNotSame($first, $second);
        self::assertSame([1, 1], [$this->partOf($first), $this->partOf($second)]);
    }

    public function testATrueSplitEpisodeTakesOneItemForEachPart(): void
    {
        [$titleId, $folder] = $this->season('Townhall (1988) {tvdb-90002}', 7);

        $one = $this->arrive($titleId, $folder, self::SEINFELD . ' Part 1.mkv', 7, [22]);
        $two = $this->arrive($titleId, $folder, self::SEINFELD . ' Part 2.mkv', 7, [22]);

        self::assertNotSame($one, $two);
        self::assertSame([1, 2], [$this->partOf($one), $this->partOf($two)]);
        self::assertSame($this->entriesOf($one), $this->entriesOf($two));
    }

    /** The `pt2` item keeps its id and its rows as part 2 when its `pt1` arrives later. */
    public function testAPartTwoScannedFirstIsRenumberedInPlaceWhenItsPartOneArrives(): void
    {
        [$titleId, $folder] = $this->season("Grey's Anatomy (2005)");

        $early = $this->arrive($titleId, $folder, "Grey's Anatomy (2005) - s01e01 - pt2.avi", 1, [1]);
        self::assertSame(1, $this->partOf($early), 'Alone, pt2 is the whole episode.');

        $one = $this->arrive($titleId, $folder, "Grey's Anatomy (2005) - s01e01 - pt1.avi", 1, [1]);

        self::assertNotSame($early, $one);
        self::assertSame([1, 2], [$this->partOf($one), $this->partOf($early)]);
    }

    /** A side file goes with the part whose name it extends, and takes that part's number. */
    public function testASideFileGoesWithThePartWhoseStemItExtends(): void
    {
        [$titleId, $folder] = $this->season("Grey's Anatomy (2005)");
        $this->arrive($titleId, $folder, "Grey's Anatomy (2005) - s01e01 - pt1.avi", 1, [1]);
        $two = $this->arrive($titleId, $folder, "Grey's Anatomy (2005) - s01e01 - pt2.avi", 1, [1]);

        $subtitle = $this->arrive($titleId, $folder, "Grey's Anatomy (2005) - s01e01 - pt2.en.srt", 1, [1]);

        self::assertNotSame($two, $subtitle);
        self::assertSame([$two, 2], [$this->videoOf($subtitle), $this->partOf($subtitle)]);
    }

    public function testAMultiEpisodeFileSplitsByTheSameRule(): void
    {
        [$titleId, $folder] = $this->season('Elm Varo');

        $one = $this->arrive($titleId, $folder, 'Elm Varo - s01e01-e02 - pt1.mkv', 1, [1, 2]);
        $two = $this->arrive($titleId, $folder, 'Elm Varo - s01e01-e02 - pt2.mkv', 1, [1, 2]);

        self::assertSame([1, 2], [$this->partOf($one), $this->partOf($two)]);
    }

    /** Plex stacks no song, so a track is never a part, whatever its siblings are named. */
    public function testASongIsNeverAPart(): void
    {
        $album = $this->root . '/Wings/Wings Over America (1976)';
        $titleId = $this->title($album);

        $one = $this->arrive($titleId, $album, '01 - Morning Song - pt1.mp3', 1, [1], MediaKind::Music);
        $two = $this->arrive($titleId, $album, '01 - Morning Song - pt2.mp3', 1, [1], MediaKind::Music);
        $roses = $this->arrive($titleId, $album, '11 - A Dozen Roses, Part 2.mp3', 1, [11], MediaKind::Music);

        self::assertSame([1, 1, 1], [$this->partOf($one), $this->partOf($two), $this->partOf($roses)]);
    }

    /** @return array{0: int, 1: string} The title id and the season folder. */
    private function season(string $show, int $season = 1): array
    {
        $titlePath = $this->root . '/' . $show;

        return [$this->title($titlePath), $titlePath . sprintf('/Season %02d', $season)];
    }

    /**
     * Resolves a file as a scan does, then records it, and returns its item.
     *
     * @param list<int> $entries
     */
    private function arrive(int $titleId, string $folder, string $name, int $volume, array $entries, MediaKind $kind = MediaKind::Series): int
    {
        $filePath = $folder . '/' . $name;
        $itemId = $this->resolver()->resolveItemIdForEntries(
            $titleId,
            $kind,
            $volume,
            $entries,
            $this->now,
            strtolower(pathinfo($filePath, PATHINFO_EXTENSION)),
            [],
            $filePath,
            dirname($folder),
        );
        self::assertGreaterThan(0, $itemId);
        $db = $this->mainDatabase()->getDb();
        $insert = $db->prepare('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:item, :path, :name, :ext, 1, 1, :now)');
        self::assertNotFalse($insert);
        $insert->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $insert->bindValue(':path', $filePath, SQLITE3_TEXT);
        $insert->bindValue(':name', $name, SQLITE3_TEXT);
        $insert->bindValue(':ext', strtolower(pathinfo($filePath, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $insert->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());

        return $itemId;
    }

    /** The file at `$filePath` left under its old name, as the row a rename supersedes does. */
    private function gone(string $filePath): void
    {
        $update = $this->mainDatabase()->getDb()->prepare("UPDATE media_files SET deleted_at = :now, deleted_reason = 'renamed' WHERE file_path = :path");
        self::assertNotFalse($update);
        $update->bindValue(':now', $this->now, SQLITE3_TEXT);
        $update->bindValue(':path', $filePath, SQLITE3_TEXT);
        self::assertNotFalse($update->execute());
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

    /** @return list<int> */
    private function entriesOf(int $itemId): array
    {
        return self::assertSucceeded($this->repository()->findEntryIdsForItem($itemId));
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
        $parser = new MediaPartParser();

        return new MediaItemIdentityResolver(
            $this->repository(),
            new MediaTypeClassifier(self::createStub(LibraryRegistry::class)),
            new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), self::createStub(LibraryOptionsFactory::class), self::createStub(LibraryRegistry::class), self::createStub(TitlePathResolver::class), $logger)),
            new FilmFileRoleParser(),
            new FilmPartStacks($this->repository(), new FilmFileRoleParser(), $parser, new PartsReadAgain($this->repository(), $parser, $logger), $logger),
            new EntryPartStacks($this->repository(), $parser, new PartsReadAgain($this->repository(), $parser, $logger), $logger),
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
