<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\MissingCountCache;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The Also Show mode match set a worker's connection keeps between requests, against a seeded
 * database file that a second connection writes as another process would.
 *
 * One title holds two season folders, and a second title holds one file. The filter matches the
 * one file whose name holds MATCH, so Whole folder shows its season folder and Whole title its
 * title.
 */
final class AdditionalFilesMatchSetCacheTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private SqliteConnection $otherProcess;
    private SpyLogger $logger;
    /** The Unix time and the monotonic time of the worker's shared sets. */
    private float $now = 1000.0;
    private MediaTableRepository $repository;
    private AdditionalFilesMaterializer $materializer;

    protected function setUp(): void
    {
        $path = $this->createTemporaryFile('fcmatchset', 'library.db');
        $this->db = new SqliteConnection($path);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $database->method('getDatabasePath')->willReturn($path);
        $this->logger = new SpyLogger();
        (new CurrentSchema($database, new SchemaDdlOperations($database, $this->logger)))->create();

        $clock = new SystemMonotonicClock();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new MissingCountCache();
        $handler = self::createStub(ResultHandler::class);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        $now = self::createStub(\App\Core\Utils\MonotonicClock::class);
        $now->method('now')->willReturnCallback(fn(): float => $this->now);
        $shared = \Tests\Support\Web\SharedQuerySetsFixture::store($database, $this->logger, null, $now, fn(): int => (int) $this->now);
        $this->materializer = new AdditionalFilesMaterializer($clock, $database, $factory, $this->logger, $handler, $builder, new ConnectionChangeProbe($database, $factory, $this->logger, $handler), $shared);
        $this->repository = new MediaTableRepository(
            $clock,
            $database,
            $this->logger,
            $builder,
            $factory,
            $hydrator,
            new FolderInterleavedPaginator($clock, $database, $this->logger, $builder, new FolderGroupQueryBuilder(), $factory, $cache, $handler, $hydrator, new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger))), self::createStub(FolderSetMaterializer::class), self::createStub(\App\Web\Query\FolderStructureKeeper::class), new \App\Web\Query\FolderCountLock(sys_get_temp_dir()), self::createStub(\App\Web\Query\KeptFolderViews::class)),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            $this->materializer,
            $cache,
            $handler,
            new \App\Web\Query\TransientCountMemo(new \App\Core\Database\Changes\ConnectionChangeProbe($database, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );

        $this->seedTitle(1, 'Show', '/lib/Show');
        $this->seedFile(101, 1, '/lib/Show/Season 01/S01E01 MATCH.mkv');
        $this->seedFile(102, 1, '/lib/Show/Season 01/S01E02.mkv');
        $this->seedFile(103, 1, '/lib/Show/Season 02/S02E01.mkv');
        $this->seedTitle(2, 'Other', '/lib/Other');
        $this->seedFile(201, 2, '/lib/Other/Other.mkv');

        $this->otherProcess = new SqliteConnection($path);
    }

    protected function tearDown(): void
    {
        $this->otherProcess->close();
        $this->db->close();
    }

    public function testAScrollPageReusesTheMatchSetItsFirstPageKept(): void
    {
        $first = $this->fetch($this->state('title'));
        $scroll = $this->state('title');
        $scroll->knownTotalRows = $first['total_rows'];
        $second = $this->fetch($scroll);

        self::assertSame([101, 102, 103], $this->rowIds($second['rows']));
        self::assertSame(1, $second['total_matches']);
        self::assertSame(['filled', 'reused'], $this->setEvents());
        self::assertSame(
            ['tbr_additional_files_groups_s1', 'tbr_additional_files_items_s1'],
            $this->tempTables(),
        );
    }

    public function testAFileChangedOnThisConnectionLeavesAndJoinsTheMatchesOnTheNextRequest(): void
    {
        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state('folder'))['rows']));

        $this->rename($this->db, 201, 'Other MATCH.mkv');
        $joined = $this->fetch($this->state('folder'));
        self::assertSame([201, 101, 102], $this->rowIds($joined['rows']));
        self::assertSame([true, true, false], $this->marks($joined['rows']));

        $this->rename($this->db, 201, 'Other.mkv');
        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state('folder'))['rows']));
        self::assertSame(['filled', 'dropped', 'filled', 'dropped', 'filled'], $this->setEvents());
    }

    public function testACommitFromAnotherConnectionDropsTheKeptSet(): void
    {
        self::assertSame([101, 102, 103], $this->rowIds($this->fetch($this->state('title'))['rows']));

        $this->rename($this->otherProcess, 201, 'Other MATCH.mkv');
        self::assertSame([201, 101, 102, 103], $this->rowIds($this->fetch($this->state('title'))['rows']));

        $this->rename($this->otherProcess, 101, 'S01E01.mkv');
        $left = $this->fetch($this->state('title'));
        self::assertSame([201], $this->rowIds($left['rows']));
        self::assertSame(1, $left['total_matches']);
        self::assertSame(['filled', 'dropped', 'filled', 'dropped', 'filled'], $this->setEvents());
    }

    /**
     * A set filled after another connection committed holds that commit, because the set reads the
     * change counts before it is filled, so the next request reuses it with the file it renamed.
     */
    public function testASetFilledAfterAnotherConnectionCommittedHoldsThatCommit(): void
    {
        $this->materializer->openRequest();
        $this->rename($this->otherProcess, 201, 'Other MATCH.mkv');
        $this->materializer->materializeForRequest($this->state('title'));
        $this->materializer->closeRequest();

        self::assertSame([201, 101, 102, 103], $this->rowIds($this->fetch($this->state('title'))['rows']));
        self::assertSame(['filled', 'reused'], $this->setEvents());
    }

    /**
     * Another connection's commit to a table the set did not read, as a scan's or a task's
     * bookkeeping is, keeps the set, and a write to a file it read drops it.
     */
    public function testACommitToATableTheSetDidNotReadKeepsIt(): void
    {
        $this->fetch($this->state('folder'));
        self::assertTrue($this->otherProcess->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('elsewhere', '1')"));

        self::assertSame([101, 102], $this->rowIds($this->fetch($this->state('folder'))['rows']));
        $this->rename($this->otherProcess, 201, 'Other MATCH.mkv');
        self::assertSame([201, 101, 102], $this->rowIds($this->fetch($this->state('folder'))['rows']));
        self::assertSame(['filled', 'reused', 'dropped', 'filled'], $this->setEvents());
    }

    public function testAConnectionOpenedAgainReadsTheStoredSetThroughNewViews(): void
    {
        $this->fetch($this->state('title'));
        // A reopened connection has lost every TEMP view, and the set stays in runtime.db.
        self::assertTrue($this->db->exec('DROP VIEW temp.tbr_additional_files_items_s1'));
        self::assertTrue($this->db->exec('DROP VIEW temp.tbr_additional_files_groups_s1'));

        self::assertSame([101, 102, 103], $this->rowIds($this->fetch($this->state('title'))['rows']));
        self::assertSame(['filled', 'reused'], $this->setEvents());
    }

    public function testAnotherFilterOrModeKeepsASetOfItsOwnUpToTheCap(): void
    {
        $this->fetch($this->state('folder'));
        $this->fetch($this->state('title'));
        $this->fetch($this->state('folder'));
        self::assertSame(['filled', 'filled', 'reused'], $this->setEvents());

        for ($i = 0; $i < SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS; $i++) {
            $this->fetch($this->state('folder', 'S0' . $i));
        }

        // Every set was read within the grace, so a request of another worker may still read it.
        self::assertSame(SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS + 2, $this->stored());

        $this->now += \App\Web\Query\SharedQuerySets::GRACE_SECONDS + 1;
        $this->logger->entries = [];
        $this->fetch($this->state('folder', 'S0' . (SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS - 1)));
        $this->fetch($this->state('folder', 'S9'));
        self::assertSame(SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS, $this->stored());
        // The title set was read longest ago, so it made room.
        $this->fetch($this->state('title'));
        self::assertSame(['reused', 'filled', 'filled'], $this->setEvents());
    }

    private function state(string $mode, string $value = 'MATCH'): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([
            ['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => [$value], 'enabled' => true],
        ]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->additionalFiles = AdditionalFiles::fromRequestValue($mode);

        return $state;
    }

    /**
     * @return array{rows: list<MediaTableRow>, total_rows: int, total_files: int, total_matches: int|null}
     */
    private function fetch(MediaQueryState $state): array
    {
        $result = $this->repository->fetchRows($state);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function rename(SqliteConnection $connection, int $fileId, string $filename): void
    {
        self::assertTrue($connection->exec('UPDATE media_files SET filename = ' . "'" . $filename . "'" . ' WHERE id = ' . $fileId));
    }

    /** @return list<string> What each request did with its match set: filled, reused or dropped. */
    private function setEvents(): array
    {
        $events = [];
        foreach ($this->logger->messagesAt(LogLevel::Debug) as $message) {
            if (preg_match('/^Additional files (?:\w+: )?(filled|reused|dropped)/', $message, $match) === 1) {
                $events[] = $match[1];
            }
        }

        return $events;
    }

    /**
     * The TEMP tables of this connection, leaving out the marker the change probe keeps beside its counts.
     *
     * @return list<string>
     */
    private function tempTables(): array
    {
        return $this->connectionSets();
    }

    /** How many match sets runtime.db holds for every worker. */
    private function stored(): int
    {
        return RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM runtime.cache_query_sets WHERE kind = 'matches'"));
    }

    /**
     * The Additional Files tables and views this connection holds.
     *
     * @return list<string>
     */
    private function connectionSets(): array
    {
        $tables = [];
        $result = $this->db->query("SELECT name FROM sqlite_temp_master WHERE type IN ('table', 'view') AND name LIKE 'tbr_additional_files_%' ORDER BY name");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $tables[] = RowCast::string($row['name'] ?? '');
        }

        return $tables;
    }

    /**
     * @param list<MediaTableRow> $rows
     * @return list<int>
     */
    private function rowIds(array $rows): array
    {
        return array_map(static fn(MediaTableRow $row): int => $row->id, $rows);
    }

    /**
     * @param list<MediaTableRow> $rows
     * @return list<bool|null>
     */
    private function marks(array $rows): array
    {
        return array_map(static fn(MediaTableRow $row): ?bool => $row->filterMatch, $rows);
    }
}
