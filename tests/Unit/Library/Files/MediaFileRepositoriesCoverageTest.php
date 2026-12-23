<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;
use Tests\Support\Web\SeedsMediaTableRows;

/** Pins file transitions, scoped reads, and failure outcomes against a migrated temporary database. */
final class MediaFileRepositoriesCoverageTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;
    use SeedsMediaTableRows;

    private const string NOW = '2026-10-06 12:00:00';
    private string $root;
    private SqliteConnection $db;
    private MainDatabase $main;
    private SpyLogger $logger;
    private MediaFileRepository $files;
    private MediaFileLifecycleRepository $lifecycle;
    private MediaFileRemovalRepository $removal;
    private LiveFileSnapshotRepository $snapshots;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('file-repositories-coverage'));
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->root);
        $this->logger = new SpyLogger();
        $this->main = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->logger);
        $this->db = $this->main->getDb();
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new RuntimeDatabase($this->logger, $this->root),
            new CacheSchema($this->logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $factory = new SqliteRunnerFactory();
        $this->files = new MediaFileRepository($this->main, $this->logger, $factory);
        $this->lifecycle = new MediaFileLifecycleRepository(
            $this->main,
            $this->logger,
            $factory,
            new MediaWriteTransaction($this->main, $this->logger, $factory),
            $this->files,
        );
        $this->removal = new MediaFileRemovalRepository($this->main, $this->logger, $factory);
        $this->snapshots = new LiveFileSnapshotRepository($this->main, $this->logger, $factory);
        $this->seedTitle(1, 'Example', $this->root . '/Library/Example');
        $this->seedFile(1, 1, $this->root . '/Library/Example/episode.mkv');
        $this->insert('libraries', ['id' => 1, 'name' => 'First']);
        $this->insert('library_paths', ['library_id' => 1, 'path' => $this->root . '/Library']);
    }

    protected function tearDown(): void
    {
        $this->db->setAuthorizer(null);
        $this->db->close();
    }

    /** A matching missing file revives its row and retains its durable title and item. */
    public function testMissingFileReturnsWithItsIdentityAndFingerprint(): void
    {
        $path = $this->root . '/Library/Example/episode.mkv';
        $stmt = $this->db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = 1');
        if ($stmt === false) {
            $this->logger->error('Fixture hash prepare failed: ' . $this->db->lastErrorMsg());
            self::fail('The fixture hash statement fails.');
        }
        $stmt->bindValue(':hash', "\x00\xffsignature", SQLITE3_BLOB);
        $stmt->execute();
        self::assertSame(1, self::assertSucceeded($this->snapshots->markMissingLivePathsDeleted([$path], self::NOW)));
        self::assertSame(1, $this->lifecycle->tryRestoreDeletedFile($path, 1024, 1, "\x00\xffsignature")->getValue());
        self::assertSame(
            [10, null, DeleteReason::RESTORED_FROM_MISSING, [1], [$path => 1]],
            [
                $this->files->findFileById(1)->getValue()?->mediaItemId,
                $this->files->findMediaFileById(1)->getValue()['deleted_at'] ?? null,
                $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = 1'),
                self::assertSucceeded($this->files->collectTitleIdsForFiles([1])),
                $this->snapshots->getLiveFileSnapshot()->pathToIdMap(),
            ],
        );
    }

    /**
     * A source row the database did not answer about stops the write with the database's own
     * failure, rather than saying the row is not there.
     */
    public function testAWriteWhoseSourceReadFailsSaysTheDatabaseDidNotAnswer(): void
    {
        $destination = $this->root . '/Library/Example/New name.mkv';
        mkdir(dirname($destination), 0777, true);
        file_put_contents($destination, 'renamed bytes');
        $this->db->exec('ALTER TABLE media_files RENAME TO unreadable_media_files');

        $moved = $this->lifecycle->recordFileMoved(1, $destination, self::NOW, static fn(): ?string => null);
        $produced = $this->lifecycle->registerProducedFile(1, $destination, self::NOW, null);

        self::assertSame(
            [false, true, true, false],
            [$moved['ok'], str_contains(Cast::toString($moved['error'] ?? ''), 'did not answer'), $produced->isDatabaseFailure(), str_contains($produced->getMessage(), 'not found')],
        );
    }

    /**
     * A produced file whose destination the database did not answer about is not registered,
     * because a second live row would list the path twice.
     */
    public function testAProducedFileWhoseDestinationReadFailsWritesNoSecondRow(): void
    {
        $destination = $this->root . '/Library/Example/episode.en.srt';
        mkdir(dirname($destination), 0777, true);
        file_put_contents($destination, 'subtitle');
        $this->seedFile(2, 1, $destination);

        $produced = $this->lifecycleWithoutPathAnswers()->registerProducedFile(1, $destination, self::NOW, null);

        self::assertSame([true, 1], [$produced->isDatabaseFailure(), $this->liveRowsAt($destination)]);
    }

    /**
     * A replacement whose installed path the database did not answer about records nothing, so
     * the source row stays live and no second live row lists the installed path.
     */
    public function testAReplacementWhoseInstalledPathReadFailsRecordsNothing(): void
    {
        $destination = $this->root . '/Library/Example/episode [CMv1].mkv';
        mkdir(dirname($destination), 0777, true);
        file_put_contents($destination, 'installed');
        $this->seedFile(2, 1, $destination);

        $replaced = $this->lifecycleWithoutPathAnswers()->replaceProcessedFile($this->root . '/Library/Example/episode.mkv', $destination, DeleteReason::PROCESSED, self::NOW, null, 1);

        self::assertSame([null, 1, 1], [$replaced, $this->liveRowsAt($destination), $this->liveRowsAt($this->root . '/Library/Example/episode.mkv')]);
    }

    /** The lifecycle repository over a file repository whose read of a live row by path gets no answer. */
    private function lifecycleWithoutPathAnswers(): MediaFileLifecycleRepository
    {
        $factory = new SqliteRunnerFactory();
        $files = $this->getMockBuilder(MediaFileRepository::class)
            ->setConstructorArgs([$this->main, $this->logger, $factory])
            ->onlyMethods(['findLiveFileByPath'])
            ->getMock();
        $files->expects(self::atLeastOnce())->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());

        return new MediaFileLifecycleRepository($this->main, $this->logger, $factory, new MediaWriteTransaction($this->main, $this->logger, $factory), $files);
    }

    private function liveRowsAt(string $path): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($path) . "'");
    }

    /** Renaming appends a new file row under the source identity. */
    public function testRenameKeepsIdentityAndRetiresOnlyTheSourceRow(): void
    {
        $destination = $this->root . '/Library/Example/New name.mkv';
        mkdir(dirname($destination), 0777, true);
        file_put_contents($destination, 'renamed bytes');
        $moved = $this->lifecycle->recordFileMoved(1, $destination, self::NOW, static fn(): ?string => null);
        $newId = Cast::toInt($moved['new_id'] ?? 0);
        self::assertSame(
            [true, 1, 10, $destination, self::NOW, [1]],
            [
                $moved['ok'], $moved['old_id'] ?? null,
                $this->files->findFileById($newId)->getValue()?->mediaItemId,
                $this->files->findFileById($newId)->getValue()?->filePath,
                $this->files->findMediaFileById(1)->getValue()['deleted_at'] ?? null,
                self::assertSucceeded($this->files->collectTitleIdsForFiles([1, $newId])),
            ],
        );
    }

    /**
     * A rename keeps the bytes, so the new row keeps the source row's edge hash, and a later
     * move outside the app can be matched by it. A size or a modification time that changed
     * reads it afresh, because the bytes may have changed with them.
     */
    public function testARenameCarriesTheEdgeHashAndChangedStatsReadItAfresh(): void
    {
        mkdir($this->root . '/Library/Example', 0777, true);
        $renamed = $this->root . '/Library/Example/New name.mkv';
        file_put_contents($renamed, 'renamed bytes');
        $this->db->exec("UPDATE media_files SET edge_hash = X'00ff01', file_size = 13, file_mtime = " . (int) filemtime($renamed) . ' WHERE id = 1');
        $edited = $this->root . '/Library/Example/Edited.mkv';
        file_put_contents($edited, 'another bytes');
        touch($edited, (int) filemtime($renamed) + 60);
        $grown = $this->root . '/Library/Example/Grown.mkv';
        file_put_contents($grown, 'a different length');
        $asked = [];
        $read = static function (string $path) use (&$asked): string {
            $asked[] = $path;

            return 'read ' . basename($path);
        };

        $firstId = Cast::toInt($this->lifecycle->recordFileMoved(1, $renamed, self::NOW, $read)['new_id'] ?? 0);
        $secondId = Cast::toInt($this->lifecycle->recordFileMoved($firstId, $edited, self::NOW, $read)['new_id'] ?? 0);
        $thirdId = Cast::toInt($this->lifecycle->recordFileMoved($secondId, $grown, self::NOW, $read)['new_id'] ?? 0);

        self::assertSame("\x00\xff\x01", $this->files->findFileById($firstId)->getValue()?->edgeHash);
        self::assertSame('read Edited.mkv', $this->files->findFileById($secondId)->getValue()?->edgeHash);
        self::assertSame('read Grown.mkv', $this->files->findFileById($thirdId)->getValue()?->edgeHash);
        self::assertSame([$edited, $grown], $asked, 'Only a move whose stats changed reads the file.');
    }

    /** A move of a row with no edge hash reads the file at its new path. */
    public function testAMoveOfARowWithNoEdgeHashReadsTheFile(): void
    {
        $destination = $this->root . '/Library/Example/New name.mkv';
        mkdir(dirname($destination), 0777, true);
        file_put_contents($destination, 'renamed bytes');
        $this->db->exec('UPDATE media_files SET edge_hash = NULL, file_size = 13, file_mtime = ' . (int) filemtime($destination) . ' WHERE id = 1');

        $moved = $this->lifecycle->recordFileMoved(1, $destination, self::NOW, static fn(): string => 'read');

        self::assertSame('read', $this->files->findFileById(Cast::toInt($moved['new_id'] ?? 0))->getValue()?->edgeHash);
    }

    /**
     * An empty edge hash is filled once, on a live row that still records the stats it was read
     * for, and nothing else about the row changes.
     */
    public function testAnEmptyEdgeHashIsFilledOnceAndNothingElseChanges(): void
    {
        $this->db->exec('UPDATE media_files SET edge_hash = NULL, file_size = 13, file_mtime = 77 WHERE id = 1');
        $before = $this->db->querySingle('SELECT * FROM media_files WHERE id = 1', true);

        self::assertSame(0, self::assertSucceeded($this->lifecycle->fillEmptyEdgeHash(1, 14, 77, 'hash')), 'another size');
        self::assertSame(0, self::assertSucceeded($this->lifecycle->fillEmptyEdgeHash(1, 13, 78, 'hash')), 'another time');
        $this->db->exec("UPDATE media_files SET deleted_at = 'x', deleted_reason = 'missing' WHERE id = 1");
        self::assertSame(0, self::assertSucceeded($this->lifecycle->fillEmptyEdgeHash(1, 13, 77, 'hash')), 'a deleted row');
        $this->db->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 1');
        self::assertSame(1, self::assertSucceeded($this->lifecycle->fillEmptyEdgeHash(1, 13, 77, 'hash')));
        self::assertSame(0, self::assertSucceeded($this->lifecycle->fillEmptyEdgeHash(1, 13, 77, 'another')), 'a stored hash is kept');

        self::assertSame([...(array) $before, 'edge_hash' => 'hash'], $this->db->querySingle('SELECT * FROM media_files WHERE id = 1', true));
        self::assertSame([0, 1], [
            $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'),
            $this->db->querySingle('SELECT COUNT(*) FROM media_files'),
        ]);
    }

    /** A processed output and a produced file carry the edge hash their caller read. */
    public function testAProcessedAndAProducedFileCarryTheEdgeHashTheyAreGiven(): void
    {
        mkdir($this->root . '/Library/Example', 0777, true);
        $original = $this->root . '/Library/Example/episode.mkv';
        file_put_contents($original, 'original bytes');
        $output = $this->root . '/Library/Example/episode.remux.mkv';
        file_put_contents($output, 'processed bytes');
        $sidecar = $this->root . '/Library/Example/episode.en.srt';
        file_put_contents($sidecar, 'subtitle');

        $replaced = $this->lifecycle->replaceProcessedFile($original, $output, 'processed', self::NOW, "\x01\x02", 1);
        $produced = $this->lifecycle->registerProducedFile(1, $sidecar, self::NOW, "\x03\x04");

        self::assertSame("\x01\x02", $this->files->findFileById(Cast::toInt($replaced['new_media_file_id'] ?? 0))->getValue()?->edgeHash);
        self::assertSame("\x03\x04", $this->files->findFileById(self::assertSucceeded($produced)['new_media_file_id'])->getValue()?->edgeHash);
    }

    /**
     * A file without a title that a task replaces, such as a subtitle whose film is not there, is
     * replaced by a row without a title. Before it, the replacement was not recorded and the run
     * counted the file as failed.
     */
    public function testAFileWithoutATitleIsReplacedByARowWithoutATitle(): void
    {
        mkdir($this->root . '/Library/Example', 0777, true);
        $original = $this->root . '/Library/Example/episode.mkv';
        file_put_contents($original, 'original bytes');
        $output = $this->root . '/Library/Example/episode.fixed.mkv';
        file_put_contents($output, 'processed bytes');
        $this->db->exec('UPDATE media_files SET media_item_id = NULL WHERE id = 1');

        $replaced = $this->lifecycle->replaceProcessedFile($original, $output, DeleteReason::PROCESSED, self::NOW, null, 1);

        self::assertIsArray($replaced);
        self::assertArrayHasKey('media_item_id', $replaced);
        self::assertNull($replaced['media_item_id']);
        $newId = Cast::toInt($replaced['new_media_file_id'] ?? 0);
        self::assertGreaterThan(1, $newId);
        self::assertSame([null, null], [
            $this->db->querySingle("SELECT media_item_id FROM media_files WHERE id = {$newId}"),
            $this->db->querySingle("SELECT deleted_at FROM media_files WHERE id = {$newId}"),
        ]);
        self::assertSame(DeleteReason::PROCESSED, $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = 1'));
    }

    /**
     * A rename to a share path past MAX_PATH is recorded, because the moved file is stat'ed
     * in the device spelling. Before it, the rename task's reconciler reported the moved file
     * missing at a destination that held it.
     */
    #[Group('long-share-path')]
    public function testARenameToALongSharePathIsRecorded(): void
    {
        $long = self::longFolderName('r') . '/' . self::longFolderName('n');
        $this->requireLongShareSpelling($this->root);
        $folder = $this->longShareFolder($this->root, $long);
        file_put_contents($this->root . '/' . $long . '/New name.mkv', 'renamed bytes');

        $moved = $this->lifecycle->recordFileMoved(1, $folder . '/New name.mkv', self::NOW, static fn(): ?string => null);

        self::assertTrue($moved['ok'], Cast::toString($moved['error'] ?? ''));
        self::assertSame($folder . '/New name.mkv', $this->files->findFileById(Cast::toInt($moved['new_id'] ?? 0))->getValue()?->filePath);
    }

    /** The source row of a new name in its folder ends renamed, and of a new folder moved. */
    #[DataProvider('relocations')]
    public function testARelocationRecordsWhetherTheFolderChanged(string $destination, string $reason): void
    {
        $destination = $this->root . $destination;
        if (!is_dir(dirname($destination))) {
            mkdir(dirname($destination), 0777, true);
        }
        file_put_contents($destination, 'renamed bytes');

        $moved = $this->lifecycle->recordFileMoved(1, $destination, self::NOW, static fn(): ?string => null);

        self::assertSame([true, $reason], [$moved['ok'], $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = 1')]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function relocations(): iterable
    {
        yield 'same folder' => ['/Library/Example/New name.mkv', DeleteReason::RENAMED];
        yield 'child folder' => ['/Library/Example/Season 01/episode.mkv', DeleteReason::MOVED];
        yield 'other folder' => ['/Library/Other/New name.mkv', DeleteReason::MOVED];
    }

    /** Path removal includes descendants and excludes a neighboring prefix. */
    #[DataProvider('pathSeparators')]
    public function testPathRemovalKeepsOtherPathsAndIdentity(string $separator): void
    {
        $path = $this->root . '/Library/Café 東京';
        $this->seedFile(2, 1, $path . '/Part 1.mkv');
        $this->seedFile(3, 1, $path . '/Season 01/Part 2.mkv');
        $this->seedFile(4, 1, $path . ' Extras/Bonus.mkv');
        $scope = str_replace('/', $separator, $path);
        $removed = self::assertSucceeded($this->removal->softDeleteFilesUnderPath($scope, self::NOW, DeleteReason::LIBRARY_PATH_DELETED));
        sort($removed);
        self::assertSame([2, 3], $removed);
        self::assertSame(
            [10, self::NOW, DeleteReason::LIBRARY_PATH_DELETED, [1, 4]],
            [
                $this->files->findFileById(2)->getValue()?->mediaItemId,
                $this->files->findMediaFileById(2)->getValue()['deleted_at'] ?? null,
                $this->db->querySingle('SELECT deleted_reason FROM media_files WHERE id = 2'),
                $this->files->findLiveFileIdsByTitleIds([1])->getValue(),
            ],
        );
    }

    /** @return array<string, array{string}> */
    public static function pathSeparators(): array
    {
        // On Linux and macOS a backslash is part of a name, so it separates none there.
        return ['forward' => ['/'], ...(DIRECTORY_SEPARATOR === '\\' ? ['backward' => ['\\']] : [])];
    }

    /** Library collection follows active path ownership even for stale deleted rows. */
    public function testLibraryScopeIgnoresStaleAffinityAndKeepsAnotherLibrary(): void
    {
        $this->insert('libraries', ['id' => 2, 'name' => 'Second']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/Other']);
        $this->seedFile(2, 1, $this->root . '/Library/Example/history.mkv', self::NOW);
        $this->seedFile(3, 1, $this->root . '/Other/episode.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 2 WHERE id = 2');
        $ids = self::assertSucceeded($this->removal->collectFileIdsForLibrary(1));
        sort($ids);
        self::assertSame([1, 2], $ids);
        self::assertSame([3], self::assertSucceeded($this->removal->collectFileIdsForLibrary(2)));
    }

    /** Companion reads exclude media, deleted files, unknown extensions, and entry-linked items, keyed by title. */
    public function testSideFilesWithoutAVideoAreLiveNonMediaFilesByTitle(): void
    {
        $this->seedTitle(2, 'Other', $this->root . '/Other');
        // The side files of each title are on a line of their own that names no video.
        $this->db->exec("UPDATE media_items SET kind = 'companion' WHERE id IN (10, 20)");
        $this->seedFile(2, 1, $this->root . '/Library/Example/subtitle.SRT');
        $this->seedFile(3, 1, $this->root . '/Library/Example/unknown');
        $this->seedFile(4, 1, $this->root . '/Library/Example/deleted.srt', self::NOW);
        $this->seedFile(5, 2, $this->root . '/Other/subtitle.srt');
        $this->insert('media_volumes', ['id' => 1, 'media_title_id' => 1, 'number' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('media_entries', ['id' => 1, 'media_title_id' => 1, 'media_volume_id' => 1, 'number' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('media_items', ['id' => 11, 'media_title_id' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('media_entry_items', ['media_item_id' => 11, 'media_entry_id' => 1, 'media_title_id' => 1, 'position' => 1, 'created_at' => self::NOW]);
        $this->seedFile(6, 1, $this->root . '/Library/Example/episode.srt');
        $this->db->exec('UPDATE media_files SET media_item_id = 11 WHERE id = 6');
        self::assertSame(
            [1 => [['id' => 2, 'file_path' => $this->root . '/Library/Example/subtitle.SRT', 'media_item_id' => 10]]],
            self::assertSucceeded($this->files->findLiveSideFilesWithoutVideo([1], ['mkv'])),
        );
        self::assertSame([1, 2], array_keys(self::assertSucceeded($this->files->findLiveSideFilesWithoutVideo([2, 1, 1, 0], ['mkv']))));
        self::assertSame([], self::assertSucceeded($this->files->findLiveSideFilesWithoutVideo([0], ['mkv'])));
    }

    /** The title lookup deduplicates identities across chunks and includes deleted rows. */
    public function testTitleCollectionIncludesDeletedRowsAcrossChunks(): void
    {
        $this->seedTitle(2, 'Other', $this->root . '/Other');
        $this->seedFile(2, 2, $this->root . '/Other/history.mkv', self::NOW);
        $ids = array_merge(array_fill(0, 500, 1), [2, 1, 999]);
        self::assertSame([1, 2], self::assertSucceeded($this->files->collectTitleIdsForFiles($ids)));
        self::assertSame([], self::assertSucceeded($this->files->collectTitleIdsForFiles([])));
    }

    /** Custom snapshot queries bind values and omit empty, null, and non-string projections. */
    public function testCustomQueryUsesBindingsAndFiltersInvalidPaths(): void
    {
        $query = new BuiltQuery(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL AND id = :id
             UNION ALL SELECT file_path FROM (SELECT \'\' AS file_path, NULL AS deleted_at) WHERE deleted_at IS NULL
             UNION ALL SELECT file_path FROM (SELECT NULL AS file_path, NULL AS deleted_at) WHERE deleted_at IS NULL
             UNION ALL SELECT file_path FROM (SELECT 42 AS file_path, NULL AS deleted_at) WHERE deleted_at IS NULL',
            [':id' => [1, SQLITE3_INTEGER]],
        );
        self::assertSame([$this->root . '/Library/Example/episode.mkv'], self::assertSucceeded($this->snapshots->getLiveFilePathsFromQuery($query)));
    }

    /** Empty custom queries use the live paths and exclude soft-deleted history. */
    #[DataProvider('emptyQueries')]
    public function testEmptyCustomQueryUsesOnlyLivePaths(?BuiltQuery $query): void
    {
        $this->seedFile(2, 1, $this->root . '/Library/Example/history.mkv', self::NOW);
        self::assertSame([$this->root . '/Library/Example/episode.mkv'], self::assertSucceeded($this->snapshots->getLiveFilePathsFromQuery($query)));
    }

    /** @return array<string, array{?BuiltQuery}> */
    public static function emptyQueries(): array
    {
        return ['null' => [null], 'blank' => [new BuiltQuery(" \n\t")]];
    }

    /** Blank scope entries fall back to the full snapshot after normalization. */
    public function testBlankScopeEntriesUseTheFullSnapshot(): void
    {
        self::assertSame([$this->root . '/Library/Example/episode.mkv' => 1], $this->snapshots->getLiveFileSnapshotForScope([' '], [''])->pathToIdMap());
    }

    /** Invalid arguments produce typed failures before any database operation. */
    #[DataProvider('invalidArguments')]
    public function testInvalidArgumentsReturnFailures(string $operation): void
    {
        $result = match ($operation) {
            'companion extensions' => $this->files->findLiveSideFilesWithoutVideo([1], []),
            'delete path' => $this->removal->softDeleteFilesUnderPath(' ', self::NOW, DeleteReason::MISSING),
            'collect path' => $this->removal->collectFileIdsUnderPath(' '),
            'delete normalized path' => $this->removal->softDeleteFilesUnderPath('/', self::NOW, DeleteReason::MISSING),
            'collect normalized path' => $this->removal->collectFileIdsUnderPath('/'),
            'collect library' => $this->removal->collectFileIdsForLibrary(0),
            'restore id' => $this->lifecycle->restoreTrashedVersion(0, self::NOW),
            'query' => $this->snapshots->getLiveFilePathsFromQuery(new BuiltQuery('DELETE FROM media_files')),
            default => self::fail('Unknown invalid argument case.'),
        };
        self::assertSame([true, ResultSubtype::InvalidArgumentFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** @return array<string, array{string}> */
    public static function invalidArguments(): array
    {
        $cases = [];
        foreach (['companion extensions', 'delete path', 'collect path', 'delete normalized path', 'collect normalized path', 'collect library', 'restore id', 'query'] as $operation) {
            $cases[$operation] = [$operation];
        }
        return $cases;
    }

    /** SQLite authorization failures propagate through each Result-valued query and write. */
    #[DataProvider('databaseFailures')]
    public function testDatabaseFailuresReturnTypedResults(string $operation, int $action, string $table): void
    {
        $this->deny($action, $table);
        $result = match ($operation) {
            'fingerprint' => $this->files->findProducedFingerprintByPath('known'),
            'titles' => $this->files->collectTitleIdsForFiles([1]),
            'companions' => $this->files->findLiveSideFilesWithoutVideo([1], ['mkv']),
            'path delete read', 'path delete update' => $this->removal->softDeleteFilesUnderPath($this->root . '/Library', self::NOW, DeleteReason::LIBRARY_DELETED),
            'path ids' => $this->removal->collectFileIdsUnderPath($this->root . '/Library'),
            'library ids' => $this->removal->collectFileIdsForLibrary(1),
            'title ids' => $this->removal->collectFileIdsForTitles([1]),
            'orphan scope', 'orphan ids' => $this->removal->collectOrphanedFileIds(),
            'orphan count scope', 'orphan count' => $this->removal->countOrphanedFiles(),
            'live orphans' => $this->removal->countLiveOrphanedFiles(5),
            'claimed count' => $this->removal->countClaimedFilesForTitles([1]),
            'file delete prepare' => $this->removal->deleteFilesByIds([1]),
            'item ids' => $this->removal->getDistinctMediaItemIdsForFiles([1]),
            'restore update', 'restore transaction' => $this->lifecycle->restoreTrashedVersion(1, self::NOW),
            'relink' => $this->lifecycle->relinkMediaFileItem(1, 10),
            'custom query' => $this->snapshots->getLiveFilePathsFromQuery(new BuiltQuery('SELECT file_path FROM media_files WHERE deleted_at IS NULL')),
            default => self::fail('Unknown database failure case.'),
        };
        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** @return array<string, array{string, int, string}> */
    public static function databaseFailures(): array
    {
        $cases = [];
        foreach (['fingerprint', 'titles', 'companions', 'path delete read', 'path ids', 'library ids', 'title ids', 'orphan ids', 'orphan count', 'live orphans', 'claimed count', 'item ids', 'custom query'] as $operation) {
            $cases[$operation] = [$operation, SQLite3::READ, 'media_files'];
        }
        foreach (['orphan scope', 'orphan count scope'] as $operation) {
            $cases[$operation] = [$operation, SQLite3::READ, 'library_paths'];
        }
        foreach (['path delete update', 'restore update', 'relink'] as $operation) {
            $cases[$operation] = [$operation, SQLite3::UPDATE, 'media_files'];
        }
        $cases['restore transaction'] = ['restore transaction', SQLite3::TRANSACTION, 'BEGIN'];
        $cases['file delete prepare'] = ['file delete prepare', SQLite3::DELETE, 'media_files'];
        return $cases;
    }

    /** Delete execution failures retain the file and propagate the database failure. */
    #[DataProvider('deleteTables')]
    public function testDeleteExecutionFailureKeepsTheFile(string $table): void
    {
        $this->insert('media_file_trash_entries', ['media_file_id' => 1, 'trashed_path' => $this->root . '/trash.mkv']);
        $this->db->exec("CREATE TRIGGER refuse_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'delete refused'); END");
        $result = $this->removal->deleteFilesByIds([1]);
        self::assertSame([true, ResultSubtype::DatabaseFailure, 1], [$result->isFailure(), $result->getSubtype(), $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE id = 1')]);
    }

    /** @return array<string, array{string}> */
    public static function deleteTables(): array
    {
        return ['files' => ['media_files']];
    }

    /** Produced-file registration rejects missing sources, purged identity, and absent bytes. */
    #[DataProvider('producedFailures')]
    public function testProducedFileFailures(string $case, ResultSubtype $subtype): void
    {
        $destination = $this->root . '/produced.srt';
        $sourceId = $case === 'missing source' ? 999 : 1;
        if ($case === 'purged identity') {
            $this->db->exec('UPDATE media_files SET media_item_id = NULL WHERE id = 1');
        }
        if ($case === 'insert' || $case === 'transaction') {
            file_put_contents($destination, 'subtitle');
            $this->deny($case === 'insert' ? SQLite3::INSERT : SQLite3::TRANSACTION, $case === 'insert' ? 'media_files' : 'BEGIN');
        }
        $result = $this->lifecycle->registerProducedFile($sourceId, $destination, self::NOW, null);
        self::assertSame([true, $subtype], [$result->isFailure(), $result->getSubtype()]);
    }

    /** @return array<string, array{string, ResultSubtype}> */
    public static function producedFailures(): array
    {
        return [
            'missing source' => ['missing source', ResultSubtype::DatabaseFailure],
            'purged identity' => ['purged identity', ResultSubtype::DatabaseFailure],
            'missing bytes' => ['missing bytes', ResultSubtype::FileSystemFailure],
            'insert' => ['insert', ResultSubtype::DatabaseFailure],
            'transaction' => ['transaction', ResultSubtype::DatabaseFailure],
        ];
    }

    /** Failed snapshot reads return empty projections and an incomplete child list. */
    public function testSnapshotReadFailuresDoNotOfferAnIncompleteScope(): void
    {
        $this->deny(SQLite3::READ, 'media_files');
        self::assertSame(
            [0, 0, [], 0, 0, ['directories' => [], 'files' => [], 'truncated' => true]],
            [
                $this->snapshots->getLiveFileSnapshot()->count(),
                $this->snapshots->getLiveFileSnapshotForScope([$this->root . '/Library'], [])->count(),
                $this->snapshots->getLiveFilePaths(), $this->snapshots->getLiveFileCount(),
                $this->snapshots->countLiveFilesUnderDirectory($this->root . '/Library'),
                $this->snapshots->liveChildEntriesUnderDirectory($this->root . '/Library', 5),
            ],
        );
    }

    /** Denies one SQLite operation while every other statement uses the real database. */
    private function deny(int $action, string $table): void
    {
        $this->db->setAuthorizer(static fn(int $op, ?string $target): int => $op === $action && $target === $table ? SQLite3::DENY : SQLite3::OK);
    }
}
