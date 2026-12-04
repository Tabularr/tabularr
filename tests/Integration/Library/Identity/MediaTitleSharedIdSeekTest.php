<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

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
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Identity\MediaTitleMovePairRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The read of the titles that share an id seeks each id's index once per title, whatever the
 * planner statistics say about that index, and reads only the pairs of a title that holds a live
 * file and a title that holds none, because only those can be offered.
 *
 * A library that no source has named yet holds no TheTVDB, TMDB, or MusicBrainz id, so true
 * statistics record every title under one value of each id index. The planner then rates the
 * index as useless and builds an index on the kind instead, which reads every title of that
 * kind once per title, so a first scan of 82,000 titles spent 6 minutes here. The tests run
 * over a migrated database with those statistics.
 */
final class MediaTitleSharedIdSeekTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-27 10:00:00';
    private const int TITLES_WITHOUT_AN_ID = 12000;

    /** Copies of one title, each of which holds a live file. */
    private const int COPIES = 400;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('shared-id-seek');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testALibraryWithNoIdsIsReadByOneIndexSeekPerTitle(): void
    {
        $this->titlesWithoutAnId(self::TITLES_WITHOUT_AN_ID);
        $this->db()->exec('ANALYZE main.media_titles');

        $plan = $this->planOfTheSharedIdRead();

        self::assertStringNotContainsString('AUTOMATIC', $plan, 'An index built during the read means every title of a kind is read once per title.');
        // `s` and `p` are the two names media_titles has in the read, so neither may be scanned,
        // and the lists the read builds, such as `seed`, have names of their own.
        self::assertDoesNotMatchRegularExpression('/^SCAN (s|p)(\s|$)/m', $plan);
        foreach (['idx_media_titles_tvdb_id (tvdb_id=?)', 'idx_media_titles_tmdb_id (tmdb_id=?)', 'idx_media_titles_musicbrainz_release_group (musicbrainz_release_group_id=?)'] as $seek) {
            self::assertStringContainsString('SEARCH p USING INDEX ' . $seek, $plan);
        }
    }

    public function testThePairsAreThoseASimpleComparisonOfEveryTwoTitlesFinds(): void
    {
        $this->titlesWithoutAnId(self::TITLES_WITHOUT_AN_ID);
        $held = [
            $this->title('/m/a', 'series', 424242, null, null, live: false),
            $this->title('/m/b', 'series', 424242, 99, null, live: true),
            $this->title('/m/c', 'movie', 424242, 99, null, live: true),
            $this->title('/m/d', 'movie', null, 99, null, live: false),
            $this->title('/m/e', 'album', null, null, 'ABC-def', live: true),
            $this->title('/m/f', 'album', null, null, 'abc-DEF', live: false),
            $this->title('/m/g', 'album', null, null, 'other', live: false),
            $this->title('/m/h', 'series', 7, 99, null, live: true),
            $this->title('/m/i', 'series', 424242, null, null, live: true),
            $this->title('/m/j', 'movie', null, 99, null, live: false),
            $this->title('/m/k', 'album', null, null, 'Abc-Def', live: true),
        ];
        $this->db()->exec('ANALYZE main.media_titles');

        foreach ([[...$held, 1, 2, 3], [$held[0], $held[5]], [$held[1], $held[4], $held[8]], [$held[2], $held[3]]] as $seeds) {
            $found = self::assertSucceeded($this->pairs()->findTitlesSharingAnId($seeds));

            $expected = $this->pairsByComparingEveryTwoTitles($seeds);
            self::assertNotSame([], $expected);
            self::assertSame($expected, self::sorted($found));
        }
    }

    public function testManyCopiesOfATitleThatAllHoldFilesMakeNoPairToRead(): void
    {
        $copies = [];
        for ($copy = 1; $copy <= self::COPIES; $copy++) {
            $copies[] = $this->title(sprintf('/m/c%03d/Show (2008) {tvdb-83322}', $copy), 'series', 83322, null, null, live: true);
        }
        $this->db()->exec('ANALYZE main.media_titles');

        $found = self::assertSucceeded($this->pairs()->findTitlesSharingAnId($copies));

        // A count, because a failure that printed every pair would take minutes to show.
        self::assertCount(0, $found, 'Two titles that both hold live files are never offered as a pair, so the read gives none of the ' . (self::COPIES * (self::COPIES - 1)) . ' pairs they make.');
    }

    public function testACopyWithNoFileLeftPairsWithEveryCopyThatHoldsFilesFromEitherSide(): void
    {
        $copies = [];
        for ($copy = 1; $copy <= 50; $copy++) {
            $copies[] = $this->title(sprintf('/m/c%03d/Show (2008) {tvdb-83322}', $copy), 'series', 83322, null, null, live: true);
        }
        $gone = $this->title('/m/old/Show (2008) {tvdb-83322}', 'series', 83322, null, null, live: false);

        $fromTheGoneTitle = self::assertSucceeded($this->pairs()->findTitlesSharingAnId([$gone]));
        $fromTheCopies = self::assertSucceeded($this->pairs()->findTitlesSharingAnId($copies));

        self::assertSame(self::sorted(array_map(static fn(int $copy): array => [$gone, $copy], $copies)), self::sorted($fromTheGoneTitle));
        self::assertSame(self::sorted(array_map(static fn(int $copy): array => [$copy, $gone], $copies)), self::sorted($fromTheCopies));
    }

    /**
     * @param list<array{0: int, 1: int}> $pairs
     * @return list<string>
     */
    private static function sorted(array $pairs): array
    {
        $keys = array_map(static fn(array $pair): string => $pair[0] . ':' . $pair[1], $pairs);
        sort($keys);

        return $keys;
    }

    /**
     * Each seed with each other title of its kind that holds one of its ids, when one of the two
     * holds a live file and the other holds none, found by reading every title and comparing in
     * PHP.
     *
     * @param list<int> $seeds
     * @return list<string>
     */
    private function pairsByComparingEveryTwoTitles(array $seeds): array
    {
        $titles = [];
        $rows = $this->db()->query(
            'SELECT t.id, t.kind, t.tvdb_id, t.tmdb_id, lower(t.musicbrainz_release_group_id) AS mb,
                    (SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                      WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL) AS live_files
               FROM media_titles t WHERE tvdb_id IS NOT NULL OR tmdb_id IS NOT NULL OR musicbrainz_release_group_id IS NOT NULL',
        );
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $titles[RowCast::int($row['id'] ?? null)] = $row;
        }
        $pairs = [];
        foreach ($seeds as $seed) {
            foreach ($titles as $id => $other) {
                $own = $titles[$seed] ?? null;
                if ($own === null || $id === $seed || $own['kind'] !== $other['kind'] || ($own['live_files'] > 0) === ($other['live_files'] > 0)) {
                    continue;
                }
                foreach (['tvdb_id', 'tmdb_id', 'mb'] as $column) {
                    if ($own[$column] !== null && $own[$column] === $other[$column]) {
                        $pairs[$seed . ':' . $id] = true;
                    }
                }
            }
        }
        $keys = array_map('strval', array_keys($pairs));
        sort($keys);

        return $keys;
    }

    /** The plan of the read, over every title as a first scan asks it, as one text. */
    private function planOfTheSharedIdRead(): string
    {
        $sql = (new \ReflectionClassConstant(MediaTitleMovePairRepository::class, 'SHARING_AN_ID_SQL'))->getValue();
        self::assertIsString($sql);
        $statement = $this->db()->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($statement);
        $statement->bindValue(':ids', '[1,2,3]', SQLITE3_TEXT);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $lines = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $lines[] = RowCast::string($row['detail'] ?? null);
        }

        return implode("\n", $lines);
    }

    private function titlesWithoutAnId(int $count): void
    {
        $this->db()->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < $count)
             INSERT INTO media_titles (title, title_path, kind, created_at, updated_at)
             SELECT 'Title ' || i, '/library/Title ' || i, CASE i % 2 WHEN 0 THEN 'movie' ELSE 'series' END, '" . self::NOW . "', '" . self::NOW . "' FROM n",
        );
    }

    /**
     * A title with one file, live or removed as missing when `$live` is false, or with no file
     * when `$live` is null.
     */
    private function title(string $path, string $kind, ?int $tvdbId, ?int $tmdbId, ?string $releaseGroupId, ?bool $live = null): int
    {
        $statement = $this->db()->prepare(
            'INSERT INTO media_titles (title, title_path, kind, tvdb_id, tmdb_id, musicbrainz_release_group_id, created_at, updated_at)
             VALUES (:title, :path, :kind, :tvdb, :tmdb, :mb, :now, :now)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':title', basename($path), SQLITE3_TEXT);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $statement->bindValue(':kind', $kind, SQLITE3_TEXT);
        $statement->bindValue(':tvdb', $tvdbId, $tvdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':tmdb', $tmdbId, $tmdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':mb', $releaseGroupId, $releaseGroupId === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $titleId = $this->db()->lastInsertRowID();
        if ($live !== null) {
            $this->db()->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ($titleId, '" . self::NOW . "', '" . self::NOW . "')");
            $itemId = $this->db()->lastInsertRowID();
            $deleted = $live ? 'NULL' : "'" . self::NOW . "'";
            $reason = $live ? 'NULL' : "'missing'";
            $this->db()->exec(
                "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
                 VALUES ($itemId, '$path/a.mkv', 'a.mkv', 'mkv', 100, 1, '" . self::NOW . "', $deleted, $reason)",
            );
        }

        return $titleId;
    }

    private function pairs(): MediaTitleMovePairRepository
    {
        return new MediaTitleMovePairRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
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
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
