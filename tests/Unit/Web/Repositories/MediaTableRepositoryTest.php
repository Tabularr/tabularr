<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;

final class MediaTableRepositoryTest extends TestCase
{
    private function makeRepo(SqliteConnection $db): MediaTableRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        $libraryDb = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $d) {}

            public function getDb(): SqliteConnection
            {
                return $this->d;
            }
        };

        return new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            $logger,
            new MediaTableQueryBuilder(),
            new SqliteRunnerFactory(),
            RowHydratorFactory::withoutDiskCheck(),
            self::createStub(FolderInterleavedPaginator::class),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            new MissingCountCache(),
            self::createStub(ResultHandler::class),
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($libraryDb, new SqliteRunnerFactory(), $logger, new ResultHandler($logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
    }

    private function createMediaFilesDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY,
                file_path TEXT,
                library_id INTEGER,
                deleted_at TEXT
            )',
        );
        return $db;
    }

    /** @param array<string, mixed> $overrides */
    private function makeQueryState(array $overrides = []): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [];

        foreach ($overrides as $key => $value) {
            $state->$key = $value;
        }

        return $state;
    }

    public function testFetchSelectionCountReturnsZeroForEmptySelection(): void
    {
        $db = $this->createMediaFilesDb();
        $repo = $this->makeRepo($db);

        $result = $repo->fetchSelectionCount($this->makeQueryState(), [], []);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testFetchSelectionCountCountsExplicitFileIds(): void
    {
        $db = $this->createMediaFilesDb();
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (1, '/media/Show/e1.mkv')");
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (2, '/media/Show/e2.mkv')");
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (3, '/media/Other/e3.mkv')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchSelectionCount($this->makeQueryState(), [1, 2], []);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
    }

    public function testFetchSelectionCountCountsFilesUnderASelectedFolderAtAnyDepth(): void
    {
        $db = $this->createMediaFilesDb();
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (1, '/media/Show/e1.mkv')");
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (2, '/media/Show/S01/e2.mkv')");
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (3, '/media/Other/e3.mkv')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchSelectionCount($this->makeQueryState(), [], ['/media/Show']);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
    }

    public function testFetchSelectionCountDeduplicatesFileCoveredByBothIdAndFolder(): void
    {
        // The exact bug this endpoint exists to fix: a file that is both
        // individually selected AND inside a selected folder must count once.
        $db = $this->createMediaFilesDb();
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (1, '/media/Show/e1.mkv')");
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (2, '/media/Show/e2.mkv')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchSelectionCount($this->makeQueryState(), [1], ['/media/Show']);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
    }

    public function testFetchSelectionCountExcludesSoftDeletedFiles(): void
    {
        $db = $this->createMediaFilesDb();
        $db->exec("INSERT INTO media_files (id, file_path, deleted_at) VALUES (1, '/media/Show/e1.mkv', '2024-01-01')");
        $db->exec("INSERT INTO media_files (id, file_path) VALUES (2, '/media/Show/e2.mkv')");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchSelectionCount($this->makeQueryState(), [1, 2], []);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
    }

    public function testFetchSelectionCountRespectsActiveLibraryScope(): void
    {
        $db = $this->createMediaFilesDb();
        $db->exec("INSERT INTO media_files (id, file_path, library_id) VALUES (1, '/media/Show/e1.mkv', 7)");
        $db->exec("INSERT INTO media_files (id, file_path, library_id) VALUES (2, '/media/Show/e2.mkv', 9)");
        $repo = $this->makeRepo($db);

        $result = $repo->fetchSelectionCount($this->makeQueryState(['activeLibraryIds' => [7]]), [1, 2], []);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
    }

    public function testFetchSelectionCountReturnsFailureWhenCountQueryIsBroken(): void
    {
        // A missing media_files table makes the generated count
        // SQL invalid. Before routing through SqliteStatementRunner this surfaced as
        // (int)querySingle(false) === 0. An "empty selection" success that hid the
        // broken query. It must now be a logged databaseFailure, not a silent 0.
        $db = new SqliteConnection(':memory:');
        $repo = $this->makeRepo($db);

        // @-suppress the PHP warning SQLite3::prepare() co-emits on invalid SQL.
        // The same production path (bare connection, no enableExceptions) the runner
        // handles via its `$stmt === false` guard.
        $result = @$repo->fetchSelectionCount($this->makeQueryState(), [1, 2], []);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isDatabaseFailure());
    }
}
