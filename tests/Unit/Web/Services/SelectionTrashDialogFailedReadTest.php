<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\Web\Http\Request;
use App\Web\Services\MediaTableService;
use App\Web\Services\SelectionTrashDialog;
use App\Web\Services\SelectionTrashResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Delete dialog's title reads against a real database, where a read fails for one title of
 * two and the dialog must refuse rather than list the other title alone.
 *
 * A read is failed for one title by putting a view in place of a table, whose column raises an
 * integer overflow on that title's rows only. Every other read of the table still answers, so
 * the failure reaches exactly the read under test.
 *
 * @phpstan-import-type Description from SelectionTrashDialog
 */
final class SelectionTrashDialogFailedReadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-27 10:00:00';

    /** The dialog's answer to a failed title read, spelled out so the test reads the text a person sees. */
    private const string UNREAD = 'The database did not answer, so the titles could not be read. Nothing was changed.';

    /** The smallest integer, whose absolute value SQLite cannot hold. */
    private const string OVERFLOW = 'abs(-9223372036854775807 - 1)';

    private string $tempDir;
    private SqliteConnection $db;

    /** @var array<int, string> media_file_id => path, the live files */
    private array $paths = [];

    private int $show;
    private int $film;
    private int $gone;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('trash-dialog-failed-read');
        $this->db = $this->mainDatabase()->getDb();
        $this->migrate();
        $this->show = $this->seedTitle('Show', '/media/Series/Show', ['E1.mkv', 'E2.mkv']);
        $this->film = $this->seedTitle('Film', '/media/Movies/Film', ['Film.mkv']);
        $this->gone = $this->seedTitle('Gone', '/media/Series/Gone', [], ['Old.mkv']);
    }

    public function testBothTitlesAreListedWhenEveryReadAnswers(): void
    {
        $description = $this->describe(array_keys($this->paths));

        self::assertTrue($description->isSuccess(), $description->getMessage());
        self::assertSame(['Film', 'Show'], array_column($description->getValue()['titles']['titles'], 'name'));
    }

    public function testAFailedReadOfOneTitlesFilesRefusesTheDialog(): void
    {
        $this->failColumnForTitle('media_files', 'deleted_at', 'media_item_id IN (SELECT id FROM media_items WHERE media_title_id = ' . $this->film . ')');

        $description = $this->describe(array_keys($this->paths));

        self::assertTrue($description->isFailure(), 'The dialog listed ' . self::listed($description));
        self::assertSame(self::UNREAD, $description->getMessage());
    }

    public function testAFailedReadOfOneTitlesNameRefusesTheDialog(): void
    {
        $this->failColumnForTitle('media_titles', 'title', 'id = ' . $this->film);

        $description = $this->describe(array_keys($this->paths));

        self::assertTrue($description->isFailure(), 'The dialog listed ' . self::listed($description));
        self::assertSame(self::UNREAD, $description->getMessage());
    }

    /** Delete Title from a title's menu selects the title alone, and its files are read first. */
    public function testAFailedReadOfASelectedTitlesFilesRefusesTheDialog(): void
    {
        $this->failColumnForTitle('media_files', 'deleted_at', 'media_item_id IN (SELECT id FROM media_items WHERE media_title_id = ' . $this->show . ')');

        $description = $this->describe([], [$this->show, $this->film]);

        self::assertTrue($description->isFailure(), 'The dialog listed ' . self::listed($description));
        self::assertSame(self::UNREAD, $description->getMessage());
    }

    /** A title whose files are all gone still drops from the list, and Titles says why. */
    public function testATitleThatHoldsNoLiveFileKeepsItsAnswer(): void
    {
        $description = $this->describe([], [$this->gone]);

        self::assertTrue($description->isSuccess(), $description->getMessage());
        self::assertSame([], $description->getValue()['titles']['titles']);
        self::assertSame('No file in this selection belongs to a title.', $description->getValue()['titles']['reason']);
    }

    /**
     * Puts a view in place of the table, whose column raises an error on the rows the condition
     * picks and reads as the table everywhere else.
     */
    private function failColumnForTitle(string $table, string $column, string $condition): void
    {
        $columns = [];
        $info = $this->db->query('PRAGMA table_info(' . $table . ')');
        self::assertNotFalse($info);
        while (is_array($row = $info->fetchArray(SQLITE3_ASSOC))) {
            $name = Cast::toString($row['name'] ?? '');
            $columns[] = $name === $column
                ? 'CASE WHEN ' . $condition . ' THEN ' . self::OVERFLOW . ' ELSE ' . $name . ' END AS ' . $name
                : $name;
        }
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = OFF'));
        self::assertTrue($this->db->exec('PRAGMA legacy_alter_table = ON'));
        self::assertTrue($this->db->exec('ALTER TABLE ' . $table . ' RENAME TO ' . $table . '_real'));
        self::assertTrue($this->db->exec('CREATE VIEW ' . $table . ' AS SELECT ' . implode(', ', $columns) . ' FROM ' . $table . '_real'));
    }

    /**
     * @param list<int> $fileIds
     * @param list<int> $titleIds
     * @return Result<Description>
     */
    private function describe(array $fileIds, array $titleIds = []): Result
    {
        return $this->dialog()->describe(new Request('GET', '/partials/ctx-dialog/trash'), $fileIds, [], $titleIds, '', false);
    }

    /**
     * The names of the titles the dialog lists, or none when it refused.
     *
     * @param Result<Description> $description
     */
    private static function listed(Result $description): string
    {
        return (string) json_encode($description->isSuccess() ? array_column($description->getValue()['titles']['titles'], 'name') : []);
    }

    private function dialog(): SelectionTrashDialog
    {
        $paths = $this->paths;
        $browser = $this->createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturn(Result::successWithArray(array_keys($paths)));
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $onFile) use ($paths): bool {
            foreach ($ids as $id) {
                if (is_int($id) && isset($paths[$id])) {
                    $onFile($id, $paths[$id]);
                }
            }
            return true;
        });
        $scope->method('streamLiveFilesByFolderPaths')->willReturn(true);
        $titlePaths = $this->createStub(TitlePathResolver::class);
        $titlePaths->method('isTitleOrBelowPath')->willReturn(true);
        $titlePaths->method('getTitlePath')->willReturnArgument(0);
        $mediaServers = $this->createStub(MediaServerNotifyOptionsResolver::class);
        $mediaServers->method('resolve')->willReturn(['names' => [], 'reason' => 'No media server.']);
        $managers = new MediaManagerUpdateOptionsResolver(
            new ServarrPathContexts($this->createStub(ServarrContextProcessor::class)),
            $titlePaths,
            new MediaManagerFileRenamers([]),
        );
        $counter = new UntrackedFileCounter(
            $scope,
            $this->createStub(UnreachableRootGuard::class),
            $this->createStub(MonotonicClock::class),
            $this->createStub(\App\Config\Registry\LibraryRegistry::class),
        );
        $logger = $this->createStub(LoggerInterface::class);

        return new SelectionTrashDialog(
            new SelectionTrashResolver($browser, $scope, $counter, $this->createStub(ResultHandler::class)),
            new MediaFileRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            $titlePaths,
            $managers,
            new AskConnectionsOptionsResolver($managers, $mediaServers),
        );
    }

    /**
     * A title with one item that holds the live files and the deleted ones.
     *
     * @param list<string> $live
     * @param list<string> $deleted
     */
    private function seedTitle(string $name, string $titlePath, array $live, array $deleted = []): int
    {
        self::assertTrue($this->db->exec(sprintf(
            "INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('%s', '%s', '%s', '%s')",
            $name,
            $titlePath,
            self::NOW,
            self::NOW,
        )));
        $titleId = (int) $this->db->lastInsertRowID();
        self::assertTrue($this->db->exec(sprintf("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES (%d, '%s', '%s')", $titleId, self::NOW, self::NOW)));
        $itemId = (int) $this->db->lastInsertRowID();
        foreach ([...array_map(static fn(string $file): array => [$file, null], $live), ...array_map(static fn(string $file): array => [$file, self::NOW], $deleted)] as [$file, $deletedAt]) {
            $path = $titlePath . '/' . $file;
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
                 VALUES (%d, '%s', '%s', 'mkv', 1, 1, '%s', %s, %s)",
                $itemId,
                $path,
                $file,
                self::NOW,
                $deletedAt === null ? 'NULL' : "'" . $deletedAt . "'",
                $deletedAt === null ? 'NULL' : "'missing'",
            )));
            if ($deletedAt === null) {
                $this->paths[(int) $this->db->lastInsertRowID()] = $path;
            }
        }

        return $titleId;
    }

    private function migrate(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);

        return new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
