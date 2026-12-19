<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaManager\MediaManagerUnlistedFileReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the plan of the scan's two set reads under any planner statistics.
 *
 * `MediaFileRepository::findLiveSideFilesWithoutVideo()` and
 * `MediaManagerSatelliteRepository::findTitlesWithUnlistedFiles()` take their ids as one JSON
 * array, pin each join with `CROSS JOIN` and pin how they read `media_files`. Each plan is
 * checked with no statistics, with the zero counts `ANALYZE` records for an empty schema, as a
 * fresh install holds, with the statistics a finished scan records, and with statistics shaped
 * to invite the wrong start.
 *
 * The plan is visible at prepare time at any data size, so this runs against an empty migrated
 * schema. The production SQL is asserted to still contain the pinned form, so the plan under
 * test cannot drift from the one that ships.
 */
final class ScanSetReadQueryPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string COMPANIONS = 'FROM json_each(:title_ids) changed
             CROSS JOIN media_items mi INDEXED BY idx_media_items_lookup ON mi.media_title_id = changed.value
             CROSS JOIN media_files mf INDEXED BY idx_media_files_media_item_id ON mf.media_item_id = mi.id
             WHERE mf.deleted_at IS NULL
               AND mi.kind = \'companion\' AND mi.video_item_id IS NULL';

    private const string UNLISTED = 'FROM json_each(:file_ids) changed
              CROSS JOIN media_files mf NOT INDEXED ON mf.id = changed.value
              CROSS JOIN media_items mi ON mi.id = mf.media_item_id
              CROSS JOIN media_titles t ON t.id = mi.media_title_id
              CROSS JOIN mediamanager_titles s ON s.media_title_id = t.id
              CROSS JOIN connections c ON c.id = s.connection_id
              WHERE mf.deleted_at IS NULL';

    /** Keeps the rows `ANALYZE` writes for the empty schema instead of replacing them. */
    private const string EMPTY_SCHEMA_ANALYZED = 'analyzed while empty';

    private string $tmpDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('scan-set-plan');
        $this->db = $this->migratedSchema();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheProductionReadsStillUseThePinnedForm(): void
    {
        $root = dirname(__DIR__, 4);
        $files = self::normalize((string) file_get_contents($root . '/src/Library/Files/MediaFileRepository.php'));
        $satellites = self::normalize((string) file_get_contents($root . '/src/MediaManager/Repositories/MediaManagerSatelliteRepository.php'));

        foreach ([[$files, self::COMPANIONS], [$satellites, self::UNLISTED]] as [$source, $fragment]) {
            self::assertStringContainsString(self::normalize($fragment), $source);
        }
    }

    #[DataProvider('statistics')]
    public function testTheCompanionReadDrivesFromTheTitleIds(string $statistics): void
    {
        $this->loadStatistics($statistics);

        $plan = $this->explain('SELECT mi.media_title_id, mf.id, mf.file_path, mf.media_item_id ' . self::COMPANIONS
            . " AND lower(mf.file_extension) NOT IN ('mkv', 'mp4') ORDER BY mi.media_title_id, mf.id");

        self::assertMatchesRegularExpression(
            '/^SCAN changed VIRTUAL TABLE.*\| SEARCH mi USING (COVERING )?INDEX idx_media_items_lookup \(media_title_id=\?\)'
            . '.*\| SEARCH mf USING INDEX idx_media_files_media_item_id \(media_item_id=\?\)/',
            $plan,
        );
    }

    #[DataProvider('statistics')]
    public function testTheUnlistedReadDrivesFromTheFileIds(string $statistics): void
    {
        $this->loadStatistics($statistics);

        $plan = $this->explain('SELECT DISTINCT t.title_path, c.config_key ' . self::UNLISTED
            . " AND lower(mf.file_extension) IN ('mkv') AND s.service IN ('sonarr')
                AND NOT EXISTS (SELECT 1 FROM mediamanager_files f WHERE f.media_file_id = mf.id AND f.connection_id = s.connection_id)
                AND (" . MediaManagerUnlistedFileReason::sql()->sql . ") IS NULL
              ORDER BY t.title_path", );

        self::assertMatchesRegularExpression(
            '/^SCAN changed VIRTUAL TABLE.*\| SEARCH mf USING INTEGER PRIMARY KEY \(rowid=\?\)'
            . ' \| SEARCH mi USING INTEGER PRIMARY KEY \(rowid=\?\) \| SEARCH t USING INTEGER PRIMARY KEY \(rowid=\?\)'
            . ' \| SEARCH s USING INDEX /',
            $plan,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function statistics(): iterable
    {
        yield 'none' => [''];
        yield 'the zero counts of an empty schema, as a fresh install has' => [self::EMPTY_SCHEMA_ANALYZED];
        yield 'a finished first scan' => ["('media_files', 'idx_media_files_media_item_id', '691655 1'),
            ('media_files', 'idx_media_files_deleted_at', '96 4'),
            ('media_items', 'idx_media_items_lookup', '650000 10 1'),
            ('mediamanager_titles', 'idx_mediamanager_titles_connection', '64472 10746')"];
        yield 'empty media manager tables, as maintenance recorded mid-scan' => ["('media_files', 'idx_media_files_media_item_id', '691655 691655'),
            ('media_items', 'idx_media_items_lookup', '650000 650000 650000'),
            ('mediamanager_titles', 'idx_mediamanager_titles_connection', '1 1'),
            ('mediamanager_files', 'idx_mediamanager_files_media_file_id', '1 1')"];
    }

    private function loadStatistics(string $rows): void
    {
        $this->db->exec('ANALYZE');
        if ($rows === self::EMPTY_SCHEMA_ANALYZED) {
            self::assertGreaterThan(0, $this->db->querySingle("SELECT count(*) FROM sqlite_stat1 WHERE tbl = 'media_files' AND CAST(stat AS INTEGER) = 0"));
            $this->db->exec('ANALYZE sqlite_master');

            return;
        }
        $this->db->exec('DELETE FROM sqlite_stat1');
        if ($rows !== '') {
            $this->db->exec('INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES ' . $rows);
        }
        $this->db->exec('ANALYZE sqlite_master');
    }

    private function explain(string $sql): string
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($stmt, 'EXPLAIN prepare failed: ' . $this->db->lastErrorMsg());
        $stmt->bindValue(str_contains($sql, ':title_ids') ? ':title_ids' : ':file_ids', '[1,2,3]', SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result);
        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $details[] = Cast::toString($row['detail'] ?? '');
        }
        $result->finalize();

        return implode(' | ', $details);
    }

    private static function normalize(string $text): string
    {
        // The source quotes a word in its single-quoted string with a backslash, and the pinned
        // form is the string's value.
        return trim((string) preg_replace('/\s+/', ' ', str_replace("\\'", "'", $text)));
    }

    private function migratedSchema(): SqliteConnection
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);
        $logger = self::createStub(LoggerInterface::class);
        $mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, $logger);

        $migrator = new SchemaMigrator(
            new SystemMonotonicClock(),
            $mainDatabase,
            $logger,
            new RuntimeDatabase($logger, $this->tmpDir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        return $mainDatabase->getDb();
    }
}
