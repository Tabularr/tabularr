<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Libraries\TopLevelFolderRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The names directly under a library path that hold live files, and the folders holding live
 * media, read against the migrated schema, because the statements name their index by hand.
 */
final class TopLevelFolderRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('top-level-folders');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /**
     * Each folder is named once whatever it holds, and a loose file in the root is listed as
     * a file. A sibling path sharing the prefix and a deleted file are not read.
     */
    public function testFoldersAndRootFilesAreReadOncePerName(): void
    {
        $library = $this->seedLibrary('/media/TV');
        foreach ([
            '/media/TV/Bluey/Season 01/e01.mkv',
            '/media/TV/Bluey/Season 01/e02.mkv',
            '/media/TV/Bluey/Season 02/e01.mkv',
            '/media/TV/Kids/Peppa Pig/e01.mkv',
            '/media/TV/loose.mkv',
            '/media/TV/Show/e01.mkv',
            // These sort beside Show, before and after its subtree.
            '/media/TV/Show-2/e01.mkv',
            '/media/TV/Show 3/e01.mkv',
            '/media/TV/Show0/e01.mkv',
            '/media/TV2/Other/e01.mkv',
        ] as $path) {
            $this->seedFile($library, $path);
        }
        $gone = $this->seedFile($library, '/media/TV/Gone/e01.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$gone}");

        $result = $this->repository()->namesUnder('/media/TV');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['folders' => ['Bluey', 'Kids', 'Show', 'Show 3', 'Show-2', 'Show0'], 'files' => ['loose.mkv']],
            self::sorted($result->getValue()),
        );
    }

    /** A path with no live file under it lists nothing. */
    public function testAnEmptyPathListsNothing(): void
    {
        $result = $this->repository()->namesUnder('/media/Empty');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['folders' => [], 'files' => []], $result->getValue());
    }

    public function testABlankPathIsRefused(): void
    {
        self::assertTrue($this->repository()->namesUnder('  ')->isFailure());
        self::assertTrue($this->repository()->mediaDirectoriesUnder('  ')->isFailure());
    }

    /**
     * Each folder holding live media is read once, relative to the path, with '' for the path
     * itself. A folder holding only companions, a deleted file and a sibling path are not
     * read, and two spellings of one name stay two.
     */
    public function testMediaDirectoriesAreTheFoldersHoldingLiveMedia(): void
    {
        $library = $this->seedLibrary('/media/TV');
        foreach ([
            '/media/TV/Bluey/Season 01/e01.mkv',
            '/media/TV/Bluey/Season 01/e02.MKV',
            '/media/TV/Bluey/Season 01/e01.en.srt',
            '/media/TV/Bluey/poster.jpg',
            '/media/TV/Kids/Peppa Pig/e01.mp4',
            '/media/TV/kids/Peppa Pig/e01.mp4',
            '/media/TV/Album/01.flac',
            '/media/TV/loose.mkv',
            '/media/TV2/Other/e01.mkv',
        ] as $path) {
            $this->seedFile($library, $path);
        }
        $gone = $this->seedFile($library, '/media/TV/Gone/e01.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$gone}");

        $result = $this->repository()->mediaDirectoriesUnder('/media/TV');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $directories = $result->getValue();
        sort($directories);
        self::assertSame(['', 'Album', 'Bluey/Season 01', 'Kids/Peppa Pig', 'kids/Peppa Pig'], $directories);
    }

    /**
     * @param array{folders: list<string>, files: list<string>} $names
     * @return array{folders: list<string>, files: list<string>}
     */
    private static function sorted(array $names): array
    {
        sort($names['folders']);
        sort($names['files']);

        return $names;
    }

    private function seedLibrary(string $path): int
    {
        $db = $this->db();
        $db->exec("INSERT INTO libraries (config_key, name, kind) VALUES ('tv', 'TV', 'library')");
        $libraryId = (int) $db->lastInsertRowID();
        $stmt = $db->prepare('INSERT INTO library_paths (library_id, path) VALUES (:id, :path)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->execute();

        return $libraryId;
    }

    private function seedFile(int $libraryId, string $filePath): int
    {
        $db = $this->db();
        $stmt = $db->prepare(
            "INSERT INTO media_files (library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (:library, :path, :name, :ext, 1000, 1748000000, '2026-01-01 00:00:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($filePath, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function repository(): TopLevelFolderRepository
    {
        return new TopLevelFolderRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
