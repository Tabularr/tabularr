<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\FolderCountLock;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\FolderSetMaterializer;
use App\Web\Query\FolderStructureKeeper;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\PreparedSortFiles;
use App\Web\Query\SharedQuerySets;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Repositories\SearchFileEstimate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\RowHydratorFactory;
use Tests\Support\Web\SeedsMediaTableRows;
use Tests\Support\Web\SharedQuerySetsFixture;

/**
 * Mirrors: src/Web/Query/SharedQuerySets.php
 *
 * Two web workers, each with a connection of its own to one database file and one runtime.db, as
 * FrankenPHP's workers hold them. A filter set, a rule over its key cap, and a rollup that one
 * worker built are read by the other, which builds none of them again; a worker that cannot get
 * the lock of a set another worker is building reads its rule without the set and builds nothing;
 * a restore's new journal token, or a write to what a set read, makes the next worker build it again.
 *
 * Files 101 and 102 run under thirty seconds, in two season folders of one title. Files 103 and
 * 201 run longer. Files 101 and 102 share a signature, so a rule on Duplicate Group Size reads them.
 */
final class SharedQuerySetsTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsMediaTableRows;

    private SqliteConnection $db;
    private SqliteConnection $other;
    private string $path;
    private string $runtimePath;
    private string $locks;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryFile('shared-sets', 'library.db');
        $this->runtimePath = $this->createTemporaryFile('shared-sets', 'runtime.db');
        $this->locks = $this->createTemporaryDirectory('shared-sets-locks');
        $this->db = $this->connection();
        $logger = new SpyLogger();
        (new CurrentSchema($this->main($this->db), new SchemaDdlOperations($this->main($this->db), $logger)))->create();
        foreach (MediaChangeJournal::statements() as $sql) {
            $this->db->exec($sql);
        }
        self::assertTrue((new CacheSchema($logger))->ensure($this->db)->isSuccess());

        $this->seedTitle(1, 'Show', '/lib/Show');
        $this->seedFile(101, 1, '/lib/Show/Season 01/S01E01.mkv');
        $this->seedGeneral(101, 'Matroska', 10.0);
        $this->seedFile(102, 1, '/lib/Show/Season 02/S02E01.mkv');
        $this->seedGeneral(102, 'Matroska', 20.0);
        $this->seedFile(103, 1, '/lib/Show/Season 02/S02E02.mkv');
        $this->seedGeneral(103, 'Matroska', 600.0);
        $this->seedTitle(2, 'Other', '/lib/Other');
        $this->seedFile(201, 2, '/lib/Other/Other.mkv');
        $this->seedGeneral(201, 'Matroska', 900.0);
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = x'aa', file_size = 7 WHERE id IN (101, 102)"));
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = x'bb', file_size = 8 WHERE id = 103"));
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = x'cc', file_size = 9 WHERE id = 201"));

        $this->other = $this->connection();
    }

    protected function tearDown(): void
    {
        $this->other->close();
        $this->db->close();
    }

    public function testASetOneWorkerBuiltIsReadByTheOtherWorker(): void
    {
        [$first, $firstLog] = $this->worker($this->db);
        [$second, $secondLog] = $this->worker($this->other);

        self::assertSame([101, 102], $this->ids($first, self::shortFiles()));
        self::assertSame([101, 102], $this->ids($second, self::shortFiles()));

        self::assertSame(['filled'], self::setEvents($firstLog));
        self::assertSame(['reused'], self::setEvents($secondLog), 'The second worker built the set again.');
        self::assertSame(1, $this->stored(SharedQuerySets::FILTER));
    }

    public function testARuleOverItsCapOnOneWorkerIsKnownToTheOther(): void
    {
        [$first, $firstLog] = $this->worker($this->db, maxKeys: 1);
        [$second, $secondLog] = $this->worker($this->other, maxKeys: 1);

        self::assertSame([101, 102], $this->ids($first, self::shortFiles()));
        self::assertSame([101, 102], $this->ids($second, self::shortFiles()));

        self::assertSame(['over'], self::setEvents($firstLog));
        self::assertSame(['known'], self::setEvents($secondLog), 'The second worker read the rule past its cap again.');
    }

    public function testARollupOneWorkerBuiltIsReadByTheOtherWorker(): void
    {
        [$first, $firstLog] = $this->worker($this->db);
        [$second, $secondLog] = $this->worker($this->other);

        self::assertSame([101, 102], $this->ids($first, self::duplicates()));
        self::assertSame([101, 102], $this->ids($second, self::duplicates()));

        self::assertSame([0], self::rollupsFound($firstLog));
        self::assertSame([1], self::rollupsFound($secondLog), 'The second worker built the rollup again.');
        self::assertSame(['reused'], self::setEvents($secondLog));
    }

    /**
     * A rollup stored for both workers is written once, as a table keyed on its join columns, and
     * no index is built for it in TEMP or in runtime.db: on the large library's Duplicate Group Size
     * rollup the TEMP index and the runtime.db index took 80 ms each, and the copy's commit half of
     * what it takes now. A group of no key joins no file, so it is not stored.
     */
    public function testARollupIsStoredOnceKeyedOnItsJoinColumnsWithNoIndexToBuild(): void
    {
        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = NULL WHERE id = 201"));
        [$first] = $this->worker($this->db);

        [$ids, $statements] = $this->db->recordingStatements(fn(): array => $this->ids($first, self::duplicates()));

        self::assertSame([101, 102], $ids);
        self::assertSame([], array_values(array_filter($statements, static fn(string $sql): bool => str_contains($sql, 'CREATE INDEX') && str_contains($sql, 'calc_rollup'))), 'A rollup stored for both workers built an index.');
        $table = RowCast::string($this->db->querySingle("SELECT json_extract(meta_json, '$.table') FROM runtime.cache_query_sets WHERE kind = '" . SharedQuerySets::ROLLUP . "'"));
        $sql = RowCast::string($this->db->querySingle("SELECT sql FROM runtime.sqlite_master WHERE name = '" . $table . "'"));
        self::assertStringContainsString('PRIMARY KEY ("edge_hash", "file_size")', $sql);
        self::assertStringEndsWith('WITHOUT ROWID', $sql);
        self::assertSame(0, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'index' AND tbl_name = '" . $table . "' AND sql IS NOT NULL")));
        self::assertSame(2, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM runtime."' . $table . '"')), 'The groups of x\'aa\' and x\'bb\' are stored, and the file of no sample is not.');
    }

    /**
     * A worker that finds another holding the lock of a set it needs waits up to the lock's limit,
     * and then reads the rule in its correlated form, so the set is never built twice.
     */
    public function testAWorkerThatWaitedPastTheLimitReadsWithoutTheSetAndBuildsNothing(): void
    {
        [$second, $secondLog] = $this->worker($this->other, waitSeconds: 0.05);
        $state = self::shortFiles();
        $rules = (new FilterConditionBuilder())->collectFilterSetSources($state->filterRules, false);
        $key = hash('sha256', (string) json_encode([$rules[0]->keyColumn, $rules[0]->keySelectSql, $rules[0]->bindings, $rules[0]->negated], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $held = (new FolderCountLock($this->locks))->hold('shared ' . SharedQuerySets::FILTER . ' ' . $key);
        self::assertNotNull($held);
        self::assertTrue($held->locked);

        self::assertSame([101, 102], $this->ids($second, self::shortFiles()));
        $held->release();

        self::assertMatchesRegularExpression('/^Filter sets: 0 reused, 0 filled, 0 over their key cap, 0 known to be over it, 1 read without a set /', self::decisions($secondLog)[0] ?? '');
        self::assertSame(0, $this->stored(SharedQuerySets::FILTER));
    }

    public function testAWriteToWhatASetReadMakesTheOtherWorkerBuildItAgain(): void
    {
        [$first] = $this->worker($this->db);
        [$second, $secondLog] = $this->worker($this->other);
        self::assertSame([101, 102], $this->ids($first, self::shortFiles()));

        self::assertTrue($this->db->exec('UPDATE mediainfo_general_tracks SET duration = 5 WHERE media_file_id = 201'));

        self::assertSame([201, 101, 102], $this->ids($second, self::shortFiles()));
        self::assertSame(['dropped', 'filled'], self::setEvents($secondLog));
    }

    /** A Folder view by name reads the folders one worker read, and reads none of them again. */
    public function testAFolderStructureOneWorkerReadIsReadByTheOtherWorker(): void
    {
        [$first, $firstLog] = $this->worker($this->db, folders: true);
        [$second, $secondLog] = $this->worker($this->other, folders: true);

        $ids = $this->ids($first, self::folders(self::shortFiles(), ''));
        self::assertSame([101, 102], $ids);
        self::assertSame($ids, $this->ids($second, self::folders(self::shortFiles(), '')));

        self::assertGreaterThan(0, self::structureReadNow($firstLog));
        self::assertSame(0, self::structureReadNow($secondLog), 'The second worker read the folders again.');
        self::assertSame(1, $this->stored(SharedQuerySets::STRUCTURE));
    }

    /**
     * A Folder view by a column reads the order one worker put its folders in, until a write to a
     * table the order read makes the next worker put them in order again.
     */
    public function testAFolderOrderOneWorkerFilledIsReadByTheOtherWorker(): void
    {
        [$first, $firstLog] = $this->worker($this->db, folders: true);
        [$second, $secondLog] = $this->worker($this->other, folders: true);

        $ids = $this->ids($first, self::folders(self::shortFiles(), 'file.file_size'));
        self::assertSame([101, 102], $ids);
        self::assertSame($ids, $this->ids($second, self::folders(self::shortFiles(), 'file.file_size')));
        self::assertSame(1, self::logged($firstLog, 'Folder order of 2 folders in'));
        self::assertSame(0, self::logged($secondLog, 'Folder order of 2 folders in'), 'The second worker put the folders in order again.');
        self::assertSame(1, self::logged($secondLog, 'Folder order of 2 folders read from runtime.db'));
        self::assertSame(1, $this->stored(SharedQuerySets::FOLDER_ORDER));

        self::assertTrue($this->db->exec('UPDATE media_files SET file_size = 99 WHERE id = 102'));
        self::assertSame([102, 101], $this->ids($second, self::folders(self::shortFiles(), 'file.file_size')));
        self::assertSame(1, self::logged($secondLog, 'Folder order of 2 folders in'));
    }

    /**
     * A worker reads a set the other stored on every request that finds it, so each statement that
     * finds a set and reads its rows searches the set tables by their indexes, and none reads every
     * set the store holds.
     */
    public function testAWorkerReadsAStoredSetWithoutScanningTheSetTables(): void
    {
        [$first] = $this->worker($this->db, folders: true);
        [$second] = $this->worker($this->other, folders: true);
        $this->ids($first, self::shortFiles());
        $this->ids($first, self::folders(self::shortFiles(), 'file.file_size'));

        [, $statements] = $this->other->recordingStatements(function () use ($second): void {
            $this->ids($second, self::shortFiles());
            $this->ids($second, self::folders(self::shortFiles(), 'file.file_size'));
        });

        $read = 0;
        $scans = [];
        foreach ($statements as $sql) {
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) !== 1) {
                continue;
            }
            $plan = $this->other->query('EXPLAIN QUERY PLAN ' . $sql);
            self::assertNotFalse($plan, $sql);
            while (is_array($line = $plan->fetchArray(SQLITE3_ASSOC))) {
                $detail = RowCast::string($line['detail'] ?? null);
                if (preg_match('/^(SCAN|SEARCH) runtime\.cache_query_set/', $detail) === 1) {
                    $read++;
                }
                if (preg_match('/^SCAN runtime\.cache_query_set/', $detail) === 1) {
                    $scans[] = $detail . ' in ' . $sql;
                }
            }
        }
        self::assertGreaterThan(0, $read, 'No statement of the second worker read the set tables.');
        self::assertSame([], $scans, 'A read of a stored set scanned a set table.');
    }

    /**
     * The browser asks for a view's first two blocks at once, one on each worker. A count of a
     * filtered Flat view that one worker runs while the other waits for its lock is read by the
     * other from `cache_folder_counts`, which never counts it too.
     */
    public function testAFlatCountOneWorkerRunsWhileTheOtherWaitsIsReadByTheOther(): void
    {
        [$first] = $this->worker($this->db);
        $whileWaiting = function () use ($first): void {
            self::assertSame(2, $first->countRows(self::shortFiles())->getValue());
        };
        $lock = new class ($this->locks, $whileWaiting) extends FolderCountLock {
            /** @param \Closure(): void $whileWaiting */
            public function __construct(string $directory, private readonly \Closure $whileWaiting)
            {
                parent::__construct($directory);
            }

            public function run(string $countKey, \Closure $work): mixed
            {
                ($this->whileWaiting)();

                return parent::run($countKey, $work);
            }
        };
        [$second, $secondLog] = $this->worker($this->other, countLock: $lock);

        [$count, $statements] = $this->other->recordingStatements(static fn() => $second->countRows(self::shortFiles()));
        self::assertSame(2, $count->getValue());
        self::assertSame(1, self::logged($secondLog, 'Flat count read in'), 'The second worker did not wait for the count.');
        self::assertSame([], array_values(array_filter($statements, static fn(string $sql): bool => str_starts_with(ltrim($sql), 'SELECT COUNT('))), 'The second worker counted the view too.');
    }

    /**
     * A request that needs two rollups looks for each one just before it reads it, because storing
     * the first can remove the second, when nobody read the second for the grace and newer rollups
     * fill the cap, and a view of a removed table fails the request's query.
     */
    public function testARollupThatStoringAnotherRemovedIsBuiltRatherThanReadFromItsRemovedTable(): void
    {
        [$first] = $this->worker($this->db);
        self::assertSame([], $this->ids($first, self::completed()));
        self::assertSame(2, $this->stored(SharedQuerySets::ROLLUP));

        $this->now += SharedQuerySets::GRACE_SECONDS + 1;
        for ($i = 1; $i <= 4; $i++) {
            self::assertTrue($this->db->exec(
                "INSERT INTO runtime.cache_query_sets (kind, set_key, journal_token, watched_json, meta_json, built_at, read_at) VALUES ('" . SharedQuerySets::ROLLUP . "', 'other " . $i . "',"
                    . " (SELECT COALESCE((SELECT token FROM main.media_change_marks WHERE id = 1), '')), '{}', '{\"table\":\"\"}', " . (int) $this->now . ', ' . (int) $this->now . ')',
            ));
        }
        self::assertTrue($this->db->exec("DELETE FROM runtime.cache_query_sets WHERE kind = '" . SharedQuerySets::ROLLUP . "' AND set_key LIKE 'title_entries %'"));

        [$second, $secondLog] = $this->worker($this->other);
        self::assertSame([], $this->ids($second, self::completed()));
        self::assertSame([0], self::rollupsFound($secondLog), 'The second worker read a rollup the request had removed.');
    }

    /**
     * A request with two filter sets looks for each one just before it reads it, because storing
     * the set of the first rule can remove the set of the second, when nobody read the second for
     * the grace and newer sets fill the cap, and the second rule would then match no file.
     */
    public function testAFilterSetThatStoringAnotherRemovedIsBuiltRatherThanReadFromItsRemovedRows(): void
    {
        [$first] = $this->worker($this->db);
        self::assertSame([102], $this->ids($first, self::shortAndLongerFiles()));
        self::assertSame(2, $this->stored(SharedQuerySets::FILTER));

        $this->now += SharedQuerySets::GRACE_SECONDS + 1;
        for ($i = 1; $i <= SettingsRegistry::FILTER_SET_KEPT_SETS; $i++) {
            self::assertTrue($this->db->exec(
                "INSERT INTO runtime.cache_query_sets (kind, set_key, journal_token, watched_json, meta_json, built_at, read_at) VALUES ('" . SharedQuerySets::FILTER . "', 'other " . $i . "',"
                    . " (SELECT COALESCE((SELECT token FROM main.media_change_marks WHERE id = 1), '')), '{}', '{\"column\":\"id\",\"keys\":0}', " . (int) $this->now . ', ' . (int) $this->now . ')',
            ));
        }
        // The first rule's set is gone, so the next request builds it, and storing it removes the
        // second rule's set, which nobody read for the grace.
        $firstRule = RowCast::int($this->db->querySingle("SELECT MIN(id) FROM runtime.cache_query_sets WHERE kind = '" . SharedQuerySets::FILTER . "'"));
        self::assertTrue($this->db->exec('DELETE FROM runtime.cache_query_set_keys WHERE set_id = ' . $firstRule));
        self::assertTrue($this->db->exec('DELETE FROM runtime.cache_query_sets WHERE id = ' . $firstRule));

        [$second] = $this->worker($this->other);
        self::assertSame([102], $this->ids($second, self::shortAndLongerFiles()), 'The second rule read a set the request had removed.');
    }

    /** A restore gives the change journal a new token, and a set stored under the old one is not read. */
    public function testASetStoredBeforeARestoreIsBuiltAgain(): void
    {
        [$first] = $this->worker($this->db);
        [$second, $secondLog] = $this->worker($this->other);
        self::assertSame([101, 102], $this->ids($first, self::shortFiles()));

        self::assertTrue($this->db->exec(MediaChangeJournal::RENEW_TOKEN));

        self::assertSame([101, 102], $this->ids($second, self::shortFiles()));
        self::assertSame(['filled'], self::setEvents($secondLog));
    }

    /**
     * A newer build of a key leaves the older one in runtime.db until nobody read it for the
     * grace, so a request of another worker that read the older one reads its rows to the end.
     */
    public function testAnOlderBuildStaysUntilNobodyReadItForTheGrace(): void
    {
        [$first] = $this->worker($this->db);
        [$second] = $this->worker($this->other);
        self::assertSame([101, 102], $this->ids($first, self::shortFiles()));
        self::assertTrue($this->db->exec('UPDATE mediainfo_general_tracks SET duration = 5 WHERE media_file_id = 201'));
        self::assertSame([201, 101, 102], $this->ids($second, self::shortFiles()));
        self::assertSame(2, $this->stored(SharedQuerySets::FILTER), 'The older build went while a request may still read it.');
        self::assertSame('101,102', $this->db->querySingle('SELECT GROUP_CONCAT(id) FROM (SELECT id FROM tbr_filter_set_id_s1 ORDER BY id)'));

        $this->now += SharedQuerySets::GRACE_SECONDS + 1;
        self::assertTrue($this->db->exec('UPDATE mediainfo_general_tracks SET duration = 6 WHERE media_file_id = 103'));
        self::assertSame([201, 101, 102, 103], $this->ids($first, self::shortFiles()));
        self::assertSame(1, $this->stored(SharedQuerySets::FILTER));
    }

    /**
     * A read that could not write its time because another connection held runtime.db writes it
     * at the next read, rather than {@see SharedQuerySets::touch()}'s spacing keeping it unwritten
     * for half a minute more, in which a cap could remove the set a request still reads.
     */
    public function testAReadWhoseTimeARuntimeDatabaseHeldElsewhereKeptOutIsWrittenAtTheNextRead(): void
    {
        self::assertSame('wal', $this->db->querySingle('PRAGMA runtime.journal_mode = WAL'));
        [$worker] = $this->worker($this->db);
        self::assertSame([101, 102], $this->ids($worker, self::shortFiles()));
        $this->now += 31;
        $holder = new SqliteConnection($this->runtimePath);
        self::assertTrue($holder->exec('BEGIN IMMEDIATE'));
        try {
            self::assertSame([101, 102], $this->ids($worker, self::shortFiles()));
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }
        $this->now += 1;
        self::assertSame([101, 102], $this->ids($worker, self::shortFiles()));

        self::assertSame((int) $this->now, $this->db->querySingle("SELECT MAX(read_at) FROM runtime.cache_query_sets WHERE kind = 'filter'"), 'The read time left out while runtime.db was held was never written.');
    }

    /**
     * The people and roles each file counts are stored for every worker, and each is counted again
     * once anything it counts changed, whichever worker wrote it: a credit of the title or of an
     * episode, the connection a credit came from, the episodes of the file, the title it stands on,
     * and Metadata Priority and the source put first for a title, which decide whose cast it shows.
     *
     * File 101 holds episode 1 and file 102 episode 2. TheTVDB credits person 1 as the actor and
     * person 2 as the director of the series, and person 1 also directs episode 1, so they count once.
     * TMDB credits person 3 alone, and a Plex that is turned off person 4, whose casts do not count.
     *
     * @param list<string> $changes
     * @param array<int, array{int, int}> $counts the people and the roles of each file afterward
     */
    #[DataProvider('peopleChanges')]
    public function testAStoredPeopleCountIsCountedAgainAfterAChange(array $changes, array $counts): void
    {
        $now = "'2026-08-31 00:00:00'";
        foreach ([
            "INSERT INTO connections (id, config_key, name, type, enabled) VALUES (5, 'tvdb', 'TheTVDB', 'thetvdb', 1), (6, 'tmdb', 'TMDB', 'themoviedb', 1), (7, 'plex', 'Plex', 'plex', 0)",
            "INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'A', {$now}, {$now}), (2, 'B', {$now}, {$now}), (3, 'C', {$now}, {$now}), (4, 'D', {$now}, {$now})",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (11, 1, {$now}, {$now})",
            'UPDATE media_files SET media_item_id = 11 WHERE id = 102',
            'UPDATE media_files SET deleted_at = ' . $now . ' WHERE id = 103',
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, {$now}, {$now})",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, {$now}, {$now}), (2, 1, 1, 2, {$now}, {$now})",
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 10, 1, 1, {$now}), (2, 11, 1, 1, {$now})",
            "INSERT INTO media_title_people (id, media_title_id, person_id, role_kind, provider_connection_id, server_connection_id, created_at, updated_at) VALUES (1, 1, 1, 'actor', 5, NULL, {$now}, {$now}), (2, 1, 2, 'director', 5, NULL, {$now}, {$now}), (3, 2, 4, 'actor', NULL, NULL, {$now}, {$now}), (4, 1, 3, 'actor', 6, NULL, {$now}, {$now}), (5, 1, 4, 'writer', NULL, 7, {$now}, {$now})",
            "INSERT INTO media_entry_people (id, media_entry_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 1, 'director', {$now}, {$now}), (2, 1, 3, 'writer', {$now}, {$now})",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
        [$first] = $this->worker($this->db);
        [$second, $secondLog] = $this->worker($this->other);
        $before = [101 => [3, 3], 102 => [2, 2], 201 => [1, 1]];
        self::assertSame($before, $this->peopleCounts($first));
        self::assertSame($before, $this->peopleCounts($second));
        self::assertSame([2], array_values(array_unique(self::rollupsFound($secondLog))), 'The second worker counted the people again with nothing changed.');

        foreach ($changes as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }

        self::assertSame($counts, $this->peopleCounts($second));
        self::assertSame($counts, $this->peopleCounts($first));
    }

    /** A setting that decides no cast, and a choice for a title that names no source, leave the stored counts. */
    public function testAnUnrelatedSettingLeavesAStoredPeopleCount(): void
    {
        [$first] = $this->worker($this->db);
        $this->peopleCounts($first);
        self::assertTrue($this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('scan.other', '1')"), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec("UPDATE app_settings SET setting_value = '2' WHERE setting_key = 'scan.other'"), $this->db->lastErrorMsg());
        [$second, $secondLog] = $this->worker($this->other);
        $this->peopleCounts($second);

        self::assertSame([2], array_values(array_unique(self::rollupsFound($secondLog))), 'A setting no cast depends on threw the stored counts away.');
    }

    /** @return iterable<string, array{list<string>, array<int, array{int, int}>}> */
    public static function peopleChanges(): iterable
    {
        $now = "'2026-09-01 00:00:00'";
        $credit = "INSERT INTO media_title_people (media_title_id, person_id, role_kind, provider_connection_id, created_at, updated_at) VALUES (1, 4, 'composer', 5, {$now}, {$now})";
        $episodeCredit = "INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES (2, 4, 'composer', {$now}, {$now})";
        yield 'a credit added to a title' => [[$credit], [101 => [4, 4], 102 => [3, 3], 201 => [1, 1]]];
        yield 'a credit removed from a title' => [['DELETE FROM media_title_people WHERE id = 3'], [101 => [3, 3], 102 => [2, 2], 201 => [0, 0]]];
        yield 'a credit of a title given to another person' => [['UPDATE media_title_people SET person_id = 3 WHERE id = 1'], [101 => [3, 3], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a credit of a title given another role' => [["UPDATE media_title_people SET role_kind = 'director' WHERE id = 1"], [101 => [3, 2], 102 => [2, 1], 201 => [1, 1]]];
        yield 'a credit added to an episode' => [[$episodeCredit], [101 => [3, 3], 102 => [3, 3], 201 => [1, 1]]];
        yield 'a credit removed from an episode' => [['DELETE FROM media_entry_people WHERE id = 2'], [101 => [2, 2], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a credit of an episode given to a person of the title' => [['UPDATE media_entry_people SET person_id = 2 WHERE id = 2'], [101 => [2, 3], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a connection turned off' => [['UPDATE connections SET enabled = 0 WHERE id = 5'], [101 => [2, 3], 102 => [1, 1], 201 => [1, 1]]];
        yield 'a connection turned off and on' => [['UPDATE connections SET enabled = 0 WHERE id = 5', 'UPDATE connections SET enabled = 1 WHERE id = 5'], [101 => [3, 3], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a connection removed' => [["UPDATE connections SET deleted_at = {$now} WHERE id = 5"], [101 => [2, 3], 102 => [1, 1], 201 => [1, 1]]];
        $castOfTmdb = [101 => [2, 3], 102 => [1, 1], 201 => [1, 1]];
        $priority = static fn(string $order): string => "INSERT INTO app_settings (setting_key, setting_value) VALUES ('metadata.source_precedence', '{$order}') ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, deleted_at = NULL";
        $choice = "INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', {$now})";
        yield 'a media server turned on' => [['UPDATE connections SET enabled = 1 WHERE id = 7'], [101 => [3, 2], 102 => [1, 1], 201 => [1, 1]]];
        yield 'a media server added with its cast' => [[
            "INSERT INTO connections (id, config_key, name, type) VALUES (8, 'jellyfin', 'Jellyfin', 'jellyfin')",
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, server_connection_id, created_at, updated_at) VALUES (1, 4, 'producer', 8, {$now}, {$now})",
        ], [101 => [3, 3], 102 => [1, 1], 201 => [1, 1]]];
        yield 'Metadata Priority saved' => [[$priority('["themoviedb","thetvdb"]')], $castOfTmdb];
        yield 'Metadata Priority saved twice' => [[$priority('["thetvdb","themoviedb"]'), $priority('["themoviedb","thetvdb"]')], $castOfTmdb];
        yield 'Metadata Priority saved and reset' => [[$priority('["themoviedb","thetvdb"]'), "UPDATE app_settings SET deleted_at = {$now} WHERE setting_key = 'metadata.source_precedence'"], [101 => [3, 3], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a source put first for a title' => [[$choice], $castOfTmdb];
        yield 'another source put first for a title' => [[$choice, "UPDATE media_title_metadata_choices SET first_source = 'thetvdb' WHERE media_title_id = 1"], [101 => [3, 3], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a source no longer first for a title' => [[$choice, 'DELETE FROM media_title_metadata_choices WHERE media_title_id = 1'], [101 => [3, 3], 102 => [2, 2], 201 => [1, 1]]];
        yield 'a file that gets another episode' => [["INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 11, 1, 2, {$now})"], [101 => [3, 3], 102 => [3, 3], 201 => [1, 1]]];
        yield 'a title merged into another' => [['UPDATE media_items SET media_title_id = 1 WHERE media_title_id = 2'], [101 => [3, 3], 102 => [2, 2], 201 => [2, 2]]];
    }

    /**
     * The people and the roles each file counts, read back through a rule for each count up to 5.
     *
     * @return array<int, array{int, int}>
     */
    private function peopleCounts(MediaTableRepository $repository): array
    {
        $counts = [];
        foreach (['credit_count', 'role_count'] as $place => $field) {
            for ($count = 0; $count <= 5; $count++) {
                foreach ($this->ids($repository, self::flat([['source' => 'calc_people', 'field' => $field, 'operator' => 'eq', 'values' => [(string) $count], 'enabled' => true]])) as $id) {
                    $counts[$id][$place] = $count;
                }
            }
        }
        ksort($counts);

        return array_map(static fn(array $pair): array => [$pair[0] ?? -1, $pair[1] ?? -1], $counts);
    }

    private function connection(): SqliteConnection
    {
        $db = new SqliteConnection($this->path);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->busyTimeout(5000);
        SharedQuerySetsFixture::attach($db, $this->runtimePath);

        return $db;
    }

    private function main(SqliteConnection $db): MainDatabase
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($this->path);

        return $main;
    }

    /**
     * The Media table of a web worker that reads `$db`, with its log.
     *
     * @return array{0: MediaTableRepository, 1: SpyLogger}
     */
    private function worker(SqliteConnection $db, int $maxKeys = 20000, float $waitSeconds = FolderCountLock::WAIT_SECONDS, bool $folders = false, ?FolderCountLock $countLock = null): array
    {
        $main = $this->main($db);
        $logger = new SpyLogger();
        $clock = new SystemMonotonicClock();
        $builder = new MediaTableQueryBuilder();
        $factory = new SqliteRunnerFactory();
        $cache = new FolderGroupCountCacheRepository($main, $logger, $factory);
        $handler = new ResultHandler($logger);
        $hydrator = RowHydratorFactory::withoutDiskCheck();
        $probe = new ConnectionChangeProbe($main, $factory, $logger, $handler);
        $now = self::createStub(MonotonicClock::class);
        $now->method('now')->willReturnCallback(fn(): float => $this->now);
        $shared = SharedQuerySetsFixture::store($main, $logger, $this->locks, $now, fn(): int => (int) $this->now, $waitSeconds);
        $memo = new TransientCountMemo($probe);
        $folderSets = $folders
            ? new FolderSetMaterializer($now, $main, $factory, $logger, $handler, $builder, $probe, $cache, new PreparedSortFiles($this->createTemporaryDirectory('shared-sets-sorts'), $logger, $cache, $now), $shared)
            : self::createStub(FolderSetMaterializer::class);
        $structures = $folders
            ? new FolderStructureKeeper($now, $main, $factory, $logger, $handler, $probe, $shared, self::createStub(\App\Core\Database\Changes\RunningWriters::class))
            : self::createStub(FolderStructureKeeper::class);

        $repository = new MediaTableRepository(
            $clock,
            $main,
            $logger,
            $builder,
            $factory,
            $hydrator,
            new FolderInterleavedPaginator($clock, $main, $logger, $builder, new FolderGroupQueryBuilder(), $factory, $cache, $handler, $hydrator, $memo, $folderSets, $structures, new FolderCountLock($this->locks), self::createStub(KeptFolderViews::class)),
            new CalculatedRollupMaterializer($clock, $main, $factory, $logger, $handler, $builder, $probe, $shared),
            new FilterSetMaterializer($clock, $main, $factory, $logger, $handler, new FilterConditionBuilder(), $probe, $shared, $maxKeys),
            new AdditionalFilesMaterializer($clock, $main, $factory, $logger, $handler, $builder, $probe, $shared),
            $cache,
            $handler,
            $memo,
            self::createStub(SearchFileEstimate::class),
            countLock: $countLock ?? new FolderCountLock($this->locks),
        );

        return [$repository, $logger];
    }

    /**
     * @return list<int>
     *
     * @phpstan-impure
     */
    private function ids(MediaTableRepository $repository, MediaQueryState $state): array
    {
        $result = $repository->fetchRows($state);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn(MediaTableRow $row): int => $row->id, $result->getValue()['rows']);
    }

    private function stored(string $kind): int
    {
        return RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM runtime.cache_query_sets WHERE kind = '" . $kind . "'"));
    }

    private static function shortFiles(): MediaQueryState
    {
        return self::flat([['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['30'], 'enabled' => true]]);
    }

    /** The files shorter than 30 seconds and longer than 15, which needs two filter sets. */
    private static function shortAndLongerFiles(): MediaQueryState
    {
        return self::flat([
            ['source' => 'general', 'field' => 'duration', 'operator' => 'lt', 'values' => ['30'], 'enabled' => true],
            ['source' => 'general', 'field' => 'duration', 'operator' => 'gt', 'values' => ['15'], 'enabled' => true],
        ]);
    }

    private static function duplicates(): MediaQueryState
    {
        return self::flat([['source' => 'calc_file', 'field' => 'duplicate_group_size', 'operator' => 'gt', 'values' => ['1'], 'enabled' => true]]);
    }

    /** The files of a title whose completion is known, which needs the title's two rollups. */
    private static function completed(): MediaQueryState
    {
        return self::flat([['source' => 'calc_title', 'field' => 'completion_percent', 'operator' => 'is_not_null', 'values' => [], 'enabled' => true]]);
    }

    /** The Folder view of `$state`'s filter, by name when `$sort` is empty, else by that column, largest first. */
    private static function folders(MediaQueryState $state, string $sort): MediaQueryState
    {
        $state->view = 'folder';
        $state->folderSort = $sort;
        $state->folderDirection = 'desc';

        return $state;
    }

    /** How many folders the requests read for the kept structure, by what their log lines say. */
    private static function structureReadNow(SpyLogger $logger): int
    {
        $read = 0;
        foreach ($logger->messagesAt(LogLevel::Debug) as $message) {
            if (preg_match('/^Folder structure kept \([\d,]+ folders, ([\d,]+) read now/', $message, $match) === 1) {
                $read += (int) $match[1];
            }
        }

        return $read;
    }

    private static function logged(SpyLogger $logger, string $start): int
    {
        return count(array_filter($logger->messagesAt(LogLevel::Debug), static fn(string $message): bool => str_starts_with($message, $start)));
    }

    /** @param list<array<string, mixed>> $rules */
    private static function flat(array $rules): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules($rules);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = 'flat';

        return $state;
    }

    /** @return list<string> */
    private static function decisions(SpyLogger $logger): array
    {
        return array_values(array_filter($logger->messagesAt(LogLevel::Debug), static fn(string $message): bool => str_starts_with($message, 'Filter sets: ')));
    }

    /**
     * What each request did with its filter sets, one word per nonzero count: filled, reused,
     * over, known, and dropped when what a stored set read changed.
     *
     * @return list<string>
     */
    private static function setEvents(SpyLogger $logger): array
    {
        $events = [];
        foreach ($logger->messagesAt(LogLevel::Debug) as $message) {
            if (str_starts_with($message, 'Filter sets dropped')) {
                $events[] = 'dropped';
                continue;
            }
            if (preg_match('/^Filter sets: (\d+) reused, (\d+) filled, (\d+) over their key cap, (\d+) known/', $message, $match) !== 1) {
                continue;
            }
            foreach (['reused' => 1, 'filled' => 2, 'over' => 3, 'known' => 4] as $event => $group) {
                if ((int) $match[$group] > 0) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    /**
     * How many rollups each request found built, by this worker or another.
     *
     * @return list<int>
     */
    private static function rollupsFound(SpyLogger $logger): array
    {
        $found = [];
        foreach ($logger->messagesAt(LogLevel::Debug) as $message) {
            if (preg_match('/^Materialized \d+ rollups? \([^)]*\), and found (\d+) stored/', $message, $match) === 1) {
                $found[] = (int) $match[1];
            }
        }

        return $found;
    }
}
