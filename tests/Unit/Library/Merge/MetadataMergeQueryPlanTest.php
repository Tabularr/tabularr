<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\Config;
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
 * Pins the join order of the metadata merge's `mediainfo_music_tags` lookup.
 *
 * The merge resolves each title's music tags through "the LOWEST live media_file of this
 * title carrying a mediainfo_music_tags row". Written as plain JOINs, SQLite plans it from
 * `media_files` through an index that holds every live row. For a title with no music file (every movie and
 * every series: 9,200 of the reference library's 13,800 titles) `MIN()` then had to walk all 138,000
 * live files just to answer NULL.
 *
 * Measured on that library, per 400-title chunk of the real merge statement:
 *
 *   movies  92.53s to 0.005s      series  94.58s  to  0.008s      albums  0.65s  to  0.008s
 *
 *, and a full-library merge fell from roughly three hours to about a second, with
 * byte-identical results over a 600-title sample. That merge runs inside the scan, so the
 * cost was three hours of a scan sitting on one unchanging progress line.
 *
 * `sqlite_stat1` is EMPTY on the production database, so there are no statistics to correct
 * the estimate: the order has to be STATED. `CROSS JOIN` is how SQLite spells "do not
 * reorder". Reordering plain JOINs does not work, because the planner re-derives the same
 * bad order from the same missing statistics.
 *
 * The planner's choice is visible at prepare time at any data size, so this runs against an
 * empty migrated schema. The production SQL is asserted to still contain the pinned form
 * first, so the plan under test cannot drift from the one that ships.
 */
final class MetadataMergeQueryPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmpDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('merge-plan');
        $this->db = $this->migratedSchema();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The pinned form, exactly as {@see \App\Library\Merge\MetadataMergeService} builds it. */
    private const string PINNED = 'SELECT MIN(mf.id) FROM media_items mi
                             CROSS JOIN media_files mf
                                     ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                             CROSS JOIN mediainfo_music_tags mmx ON mmx.media_file_id = mf.id
                            WHERE mi.media_title_id = 1';

    /** The plain-JOIN form it replaced, kept so this test can prove it still has teeth. */
    private const string UNPINNED = 'SELECT MIN(mf.id) FROM media_files mf
                             JOIN media_items mi ON mi.id = mf.media_item_id
                             JOIN mediainfo_music_tags mmx ON mmx.media_file_id = mf.id
                            WHERE mi.media_title_id = 1 AND mf.deleted_at IS NULL';

    public function testTheProductionMergeStillUsesThePinnedForm(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 4) . '/src/Library/Merge/MetadataMergeService.php',
        );

        self::assertStringContainsString(
            self::normalize('SELECT MIN(mf.id) FROM media_items mi CROSS JOIN media_files mf'),
            self::normalize($source),
            'The merge no longer pins its join order — the plan asserted below is not the one that ships.',
        );
    }

    public function testTheMusicLookupIsDrivenByTheTitleAndNeverScansMediaFiles(): void
    {
        $plan = $this->explain(self::PINNED);

        self::assertStringContainsString('idx_media_items_lookup', $plan, 'Plan: ' . $plan);
        self::assertDoesNotMatchRegularExpression(
            '/^(SCAN|SEARCH) mf /',
            $plan,
            'The lookup is driving from media_files again, which walks every live row: ' . $plan,
        );
        self::assertStringNotContainsString('SCAN media_files', $plan, 'Plan: ' . $plan);
        self::assertStringNotContainsString('SCAN mf', $plan, 'Plan: ' . $plan);
    }

    /**
     * The form this replaced, proving the assertion above is not vacuous: without the
     * pin, SQLite drives from the wrong table when its statistics say the tables are empty,
     * as an `ANALYZE` of a just-built schema leaves them. The pinned form keeps its order there.
     */
    public function testTheUnpinnedFormThisReplacedDrivesFromMediaFiles(): void
    {
        $this->db->exec('ANALYZE');
        $plan = $this->explain(self::UNPINNED);

        self::assertStringContainsString('idx_media_items_lookup', $this->explain(self::PINNED));

        self::assertMatchesRegularExpression(
            '/^(SCAN|SEARCH) mf /',
            $plan,
            'The unpinned form no longer reproduces the bad plan; this guard needs revisiting: ' . $plan,
        );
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
        $mainDatabase = $this->mainDatabase();

        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            $this->silentLogger(),
            new RuntimeDatabase($this->silentLogger(), $this->tmpDir),
            new CacheSchema($this->silentLogger()),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();

        return $mainDatabase->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->silentLogger());
    }

    private function silentLogger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
