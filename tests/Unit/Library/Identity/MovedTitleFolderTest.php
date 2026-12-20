<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\EntryPartStacks;
use App\Library\Identity\FilePlace;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\PartsReadAgain;
use App\Library\Identity\ReturnedTitle;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\MediaPartParser;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A title folder moved outside the app keeps its title, as docs/MEDIA_IDENTITY.md "A title
 * folder moved outside the app keeps its title" states, and every other case makes a new one.
 * Real repository over a migrated database, real folders on disk.
 */
final class MovedTitleFolderTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-21 10:00:00';
    private const string FOLDER = 'The Laid-Off Mage (2026) {tvdb-473642}';

    private string $root = '';
    private string $dbDir = '';
    private ?MainDatabase $main = null;

    protected function setUp(): void
    {
        $base = $this->createTemporaryDirectory('moved-title-folder');
        $this->root = $base . '/media/Series';
        $this->dbDir = $base . '/db';
        mkdir($this->dbDir);
        foreach (['ANIME/Other Show (2020) {tvdb-1}', 'ANIME-DUB/' . self::FOLDER] as $folder) {
            mkdir($this->root . '/' . $folder, 0777, true);
        }
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->main = null;
    }

    /** The episode's item is found again on the moved title, so its history stays one line. */
    public function testATitleWhoseFolderMovedToAnotherLibraryKeepsItsIdAndItems(): void
    {
        $repository = $this->repository();
        $oldId = $this->createSeries($repository, $this->root . '/ANIME/' . self::FOLDER);
        $volumeId = $repository->findOrCreateMediaVolume($oldId, 1, self::NOW);
        $entryId = $repository->findOrCreateMediaEntry($oldId, $volumeId, 1, self::NOW);
        self::assertNotNull($entryId);
        $itemId = self::assertSucceeded($repository->lineOf(FilePlace::entries($oldId, [$entryId]), self::NOW));

        $newPath = $this->root . '/ANIME-DUB/' . self::FOLDER;
        $resolution = $this->resolver($repository)->resolveTitleId($newPath, $this->metadata($newPath), self::NOW);

        self::assertSame($oldId, $resolution->id);
        self::assertFalse($resolution->existedBefore, 'The move sits in the open transaction, so it is not cached.');
        self::assertSame([$newPath], $this->titlePaths());
        self::assertSame($volumeId, $repository->findOrCreateMediaVolume($resolution->id, 1, self::NOW));
        self::assertSame($itemId, self::assertSucceeded($repository->lineOf(FilePlace::entries($resolution->id, [$entryId]), self::NOW)));
    }

    public function testATitleWhoseOldFolderIsStillOnDiskStaysAndTheNewFolderGetsItsOwn(): void
    {
        mkdir($this->root . '/ANIME/' . self::FOLDER);
        $repository = $this->repository();
        $oldId = $this->createSeries($repository, $this->root . '/ANIME/' . self::FOLDER);

        $newPath = $this->root . '/ANIME-DUB/' . self::FOLDER;
        $resolution = $this->resolver($repository)->resolveTitleId($newPath, $this->metadata($newPath), self::NOW);

        self::assertNotSame($oldId, $resolution->id);
        self::assertCount(2, $this->titlePaths());
    }

    /** A library folder that does not open may be a share that dropped, so its title stays. */
    public function testATitleUnderAFolderThatDoesNotAnswerStays(): void
    {
        $repository = $this->repository();
        $oldId = $this->createSeries($repository, $this->root . '/UNMOUNTED/' . self::FOLDER);

        $newPath = $this->root . '/ANIME-DUB/' . self::FOLDER;
        $resolution = $this->resolver($repository)->resolveTitleId($newPath, $this->metadata($newPath), self::NOW);

        self::assertNotSame($oldId, $resolution->id);
        self::assertCount(2, $this->titlePaths());
    }

    public function testAFolderNameWithNoIdAnotherNameOrAnotherKindMakesANewTitle(): void
    {
        $repository = $this->repository();
        $plain = 'Plain Show (2026)';
        mkdir($this->root . '/ANIME-DUB/' . $plain);
        $this->createSeries($repository, $this->root . '/ANIME/' . $plain);
        $this->createSeries($repository, $this->root . '/ANIME/The Laid-Off Mage (2025) {tvdb-473642}');
        self::assertSucceeded($repository->createTitle(new TitleMetadata(
            $this->root . '/ANIME/' . self::FOLDER,
            'The Laid-Off Mage',
            2026,
            473642,
            null,
            MediaKind::Movie->titleKind(),
        ), self::NOW));
        $resolver = $this->resolver($repository);

        $plainPath = $this->root . '/ANIME-DUB/' . $plain;
        $newPath = $this->root . '/ANIME-DUB/' . self::FOLDER;
        $resolver->resolveTitleId($plainPath, $this->metadata($plainPath), self::NOW);
        $resolver->resolveTitleId($newPath, $this->metadata($newPath), self::NOW);

        $paths = $this->titlePaths();
        self::assertCount(5, $paths);
        self::assertContains($plainPath, $paths);
        self::assertContains($newPath, $paths);
        self::assertContains($this->root . '/ANIME/' . self::FOLDER, $paths);
    }

    /** Two gone folders of the same name could each be the one that moved, so neither moves. */
    public function testTwoGoneFoldersOfTheSameNameMoveNeither(): void
    {
        $repository = $this->repository();
        $first = $this->createSeries($repository, $this->root . '/ANIME/' . self::FOLDER);
        mkdir($this->root . '/KIDS');
        touch($this->root . '/KIDS/keep.txt');
        $second = $this->createSeries($repository, $this->root . '/KIDS/' . self::FOLDER);

        $newPath = $this->root . '/ANIME-DUB/' . self::FOLDER;
        $resolution = $this->resolver($repository)->resolveTitleId($newPath, $this->metadata($newPath), self::NOW);

        self::assertNotContains($resolution->id, [$first, $second]);
        self::assertCount(3, $this->titlePaths());
    }

    /** A title moved out of every library names a folder there, until its files come back. */
    public function testATitleThatLeftEveryLibraryComesBackWithItsFiles(): void
    {
        $repository = $this->repository();
        [$titleId, $itemId] = $this->seriesWithItem($repository, '/outside/Plain Show (2026)');
        $back = $this->root . '/ANIME/Plain Show (2026)';

        self::assertTrue($this->returnedTitle($repository)->follow($itemId, $back));
        self::assertSame([$back], $this->titlePaths());
        self::assertFalse($this->returnedTitle($repository)->follow($itemId, $back), 'It is there already.');
        self::assertSame($titleId, RowCast::int(self::assertSucceeded($repository->findTitleByPath($back))['id'] ?? null));
    }

    /** Its folder may hold files, so a title in a library stays where it is. */
    public function testATitleInALibraryStaysWhenOneFileIsElsewhere(): void
    {
        $repository = $this->repository();
        $held = $this->root . '/ANIME-DUB/Plain Show (2026)';
        [, $itemId] = $this->seriesWithItem($repository, $held);

        self::assertFalse($this->returnedTitle($repository)->follow($itemId, $this->root . '/ANIME/Plain Show (2026)'));
        self::assertSame([$held], $this->titlePaths());
    }

    /** A title's path is unique, and another title has the folder already. */
    public function testATitleDoesNotComeBackToAFolderAnotherTitleHolds(): void
    {
        $repository = $this->repository();
        [, $itemId] = $this->seriesWithItem($repository, '/outside/Plain Show (2026)');
        $taken = $this->root . '/ANIME/Plain Show (2026)';
        $this->createSeries($repository, $taken);

        self::assertFalse($this->returnedTitle($repository)->follow($itemId, $taken));
        self::assertSame(['/outside/Plain Show (2026)', $taken], $this->titlePaths());
    }

    /** @return array{int, int} the title and an item of it */
    private function seriesWithItem(MediaIdentityRepository $repository, string $titlePath): array
    {
        $titleId = $this->createSeries($repository, $titlePath);
        $entryId = $repository->findOrCreateMediaEntry($titleId, $repository->findOrCreateMediaVolume($titleId, 1, self::NOW), 1, self::NOW);
        self::assertNotNull($entryId);

        return [$titleId, self::assertSucceeded($repository->lineOf(FilePlace::entries($titleId, [$entryId], 1), self::NOW))];
    }

    /** The libraries are the folders in {@see $root}, with a title folder in each. */
    private function returnedTitle(MediaIdentityRepository $repository): ReturnedTitle
    {
        $logger = self::createStub(LoggerInterface::class);
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnCallback(fn(string $path): string => str_starts_with($path, $this->root . '/') ? $path : '');

        return new ReturnedTitle($repository, $paths, new MediaWriteTransaction($this->main(), $logger, new SqliteRunnerFactory()), new ResultHandler($logger), $logger);
    }

    private function createSeries(MediaIdentityRepository $repository, string $titlePath): int
    {
        return self::assertSucceeded($repository->createTitle($this->metadata($titlePath), self::NOW));
    }

    private function metadata(string $titlePath): TitleMetadata
    {
        $ids = FolderIdParser::parse($titlePath);

        return new TitleMetadata($titlePath, basename($titlePath), 2026, $ids['tvdb'], $ids['tmdb'], MediaKind::Series->titleKind());
    }

    /** @return list<string> */
    private function titlePaths(): array
    {
        $paths = [];
        $rows = $this->db()->query('SELECT title_path FROM media_titles ORDER BY id');
        self::assertNotFalse($rows);
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = RowCast::string($row['title_path'] ?? null);
        }
        $rows->finalize();

        return $paths;
    }

    private function resolver(MediaIdentityRepository $repository): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MediaItemIdentityResolver(
            $repository,
            self::createStub(MediaTypeClassifier::class),
            self::createStub(MediaKindEntryParsers::class),
            new FilmFileRoleParser(),
            new FilmPartStacks($repository, new FilmFileRoleParser(), new MediaPartParser(), new PartsReadAgain($repository, new MediaPartParser(), $logger), $logger),
            new EntryPartStacks($repository, new MediaPartParser(), new PartsReadAgain($repository, new MediaPartParser(), $logger), $logger),
            $logger,
        );
    }

    private function repository(): MediaIdentityRepository
    {
        return new MediaIdentityRepository($this->main(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function db(): SqliteConnection
    {
        return $this->main()->getDb();
    }

    private function main(): MainDatabase
    {
        if ($this->main === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->dbDir);
            $this->main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->main;
    }

    private function runMigration(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->main(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
