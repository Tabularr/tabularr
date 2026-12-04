<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins the join order of the title-scoped live-file lookups.
 *
 * `MediaFileRepository::findLiveFileIdsByTitleIds()` and
 * `GeneralSearchRepository::fetchTitlesWithFiles()` filter `mi.media_title_id IN (...)`
 * together with `mf.deleted_at IS NULL`. Written as a plain JOIN with no statistics, SQLite
 * drives from media_files through an index that holds every live row. On the production library that
 * took about 3 minutes for 4,400 title ids in one Scan & Update, against about 0.06 s pinned.
 *
 * The plan is visible at prepare time at any data size, so this runs against an empty
 * migrated schema, with one full chunk of ids. The production SQL is asserted to still
 * contain the pinned form, so the plan under test cannot drift from the one that ships.
 */
final class MediaFileTitleIdsQueryPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmpDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('title-ids-plan');
        $this->db = $this->migratedSchema();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheProductionLookupsStillUseThePinnedForm(): void
    {
        $root = dirname(__DIR__, 4);
        $repository = self::normalize((string) file_get_contents($root . '/src/Library/Files/MediaFileRepository.php'));
        $search = self::normalize((string) file_get_contents($root . '/src/Web/Repositories/GeneralSearchRepository.php'));

        self::assertStringContainsString(
            'SELECT mf.id FROM media_items mi CROSS JOIN media_files mf ON mf.media_item_id = mi.id',
            $repository,
            'findLiveFileIdsByTitleIds() no longer pins its join order.',
        );
        self::assertStringContainsString(
            'FROM media_items mi CROSS JOIN media_files mf ON mf.media_item_id = mi.id',
            $search,
            'fetchTitlesWithFiles() no longer pins its join order.',
        );
    }

    public function testThePinnedLookupIsDrivenByTheTitle(): void
    {
        $plan = $this->explain('SELECT mf.id FROM media_items mi
             CROSS JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id IN (' . $this->idList() . ')
               AND mf.deleted_at IS NULL');

        self::assertStringStartsWith('SEARCH mi USING COVERING INDEX idx_media_items_lookup', $plan, 'Plan: ' . $plan);
    }

    /** The two lookups a scan announces changed episodes and seasons through are driven the same way. */
    public function testThePinnedEntryAndVolumeLookupsAreDrivenByTheirIds(): void
    {
        $repository = self::normalize((string) file_get_contents(dirname(__DIR__, 4) . '/src/Library/Files/MediaFileRepository.php'));
        $entries = 'SELECT DISTINCT mf.id FROM media_entry_items mei CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id WHERE mei.media_entry_id IN (';
        $volumes = 'SELECT DISTINCT mf.id FROM media_entries me CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id WHERE me.media_volume_id IN (';
        self::assertStringContainsString($entries, $repository);
        self::assertStringContainsString($volumes, $repository);

        foreach (['mei' => $entries, 'me' => $volumes] as $alias => $sql) {
            $plan = $this->explain($sql . $this->idList() . ') AND mf.deleted_at IS NULL');
            self::assertStringStartsWith('SEARCH ' . $alias . ' USING', $plan, 'Plan: ' . $plan);
            self::assertStringNotContainsString('SCAN', $plan, 'Plan: ' . $plan);
        }
    }

    /**
     * The plain-JOIN form it replaced, proving the assertion above is not vacuous. It drives
     * from media_files when the statistics say the tables are empty, as an `ANALYZE` of a
     * just-built schema leaves them, and the pinned form keeps its order there.
     */
    public function testTheUnpinnedFormDrivesFromMediaFiles(): void
    {
        $this->db->exec('ANALYZE');
        self::assertStringStartsWith('SEARCH mi USING COVERING INDEX idx_media_items_lookup', $this->explain('SELECT mf.id FROM media_items mi
             CROSS JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id IN (' . $this->idList() . ')
               AND mf.deleted_at IS NULL'));
        $plan = $this->explain('SELECT mf.id FROM media_files mf
             JOIN media_items mi ON mi.id = mf.media_item_id
             WHERE mi.media_title_id IN (' . $this->idList() . ')
               AND mf.deleted_at IS NULL');

        self::assertMatchesRegularExpression(
            '/^(SCAN|SEARCH) mf /',
            $plan,
            'The unpinned form no longer reproduces the bad plan; this guard needs revisiting: ' . $plan,
        );
    }

    private function idList(): string
    {
        return implode(',', range(1, SettingsRegistry::METADATA_MERGE_CHUNK));
    }

    private function explain(string $sql): string
    {
        $stmt = $this->db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($stmt, 'EXPLAIN prepare failed: ' . $this->db->lastErrorMsg());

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
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function migratedSchema(): SqliteConnection
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);
        $logger = self::createStub(LoggerInterface::class);
        $mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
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
