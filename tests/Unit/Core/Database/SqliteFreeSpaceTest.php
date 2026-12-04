<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFreeSpace;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The freelist reading behind the reclaimable figure on Settings, Database.
 *
 * Measured against a real database that really drops a table, because the whole point of
 * the figure is what SQLite does with the pages afterwards, and a stubbed connection would
 * only assert that the test's own fake agrees with itself.
 */
final class SqliteFreeSpaceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('free-space');
        $this->db = new SqliteConnection($this->dir . '/main.db');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAFreshDatabaseHasNothingToReclaim(): void
    {
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, payload TEXT)');

        self::assertSame(0, SqliteFreeSpace::pages($this->db));
        self::assertSame(0, SqliteFreeSpace::bytes($this->db));
    }

    /**
     * A dropped table's pages are the whole mechanism behind the V72 growth. They go on the
     * freelist, the file keeps them, and only a VACUUM hands them back.
     */
    public function testADroppedTableLeavesItsPagesInTheFile(): void
    {
        $this->fillWithPages();
        $sizeBeforeDrop = (int) filesize($this->dir . '/main.db');

        $this->db->exec('DROP TABLE wide');

        $pages = SqliteFreeSpace::pages($this->db);
        self::assertNotNull($pages);
        self::assertGreaterThan(0, $pages, 'The dropped table has to leave free pages behind.');

        $pageSize = (int) $this->db->querySingle('PRAGMA page_size');
        self::assertSame($pages * $pageSize, SqliteFreeSpace::bytes($this->db));

        // The file did not shrink by a byte, which is why the size alone cannot tell a user
        // a rebuild from a leak.
        self::assertSame($sizeBeforeDrop, (int) filesize($this->dir . '/main.db'));
    }

    public function testAVacuumReturnsThePagesAndTheFigureGoesBackToZero(): void
    {
        $this->fillWithPages();
        $this->db->exec('DROP TABLE wide');
        self::assertGreaterThan(0, (int) SqliteFreeSpace::bytes($this->db));

        $this->db->exec('VACUUM');

        self::assertSame(0, SqliteFreeSpace::bytes($this->db));
    }

    public function testASchemaThatIsNotAttachedIsNoMeasurementRatherThanZero(): void
    {
        // Nothing is ATTACHed here, which is the state of a connection before the migrator
        // brings runtime.db in. Reporting 0 would claim a compact database that is not there.
        self::assertNull(SqliteFreeSpace::pages($this->db, RuntimeDatabase::SCHEMA_ALIAS));
        self::assertNull(SqliteFreeSpace::bytes($this->db, RuntimeDatabase::SCHEMA_ALIAS));
    }

    public function testAnAttachedSiblingIsMeasuredOnItsOwnPagesRatherThanTheMainOnes(): void
    {
        $this->fillWithPages();
        $this->db->exec('DROP TABLE wide');

        $this->db->exec("ATTACH DATABASE '" . $this->dir . "/runtime.db' AS runtime");
        $this->db->exec('CREATE TABLE runtime.t (id INTEGER PRIMARY KEY)');

        self::assertGreaterThan(0, (int) SqliteFreeSpace::bytes($this->db));
        self::assertSame(0, SqliteFreeSpace::bytes($this->db, RuntimeDatabase::SCHEMA_ALIAS));
    }

    /**
     * A PRAGMA's schema prefix cannot be bound, so it arrives in the statement text. The
     * allowlist is what keeps a caller from putting anything else there.
     */
    public function testAnUnknownSchemaNameIsRefusedRatherThanInterpolated(): void
    {
        self::assertNull(SqliteFreeSpace::pages($this->db, 'main; DROP TABLE t --'));
        self::assertNull(SqliteFreeSpace::bytes($this->db, 'temp'));
    }

    /** Enough rows, each wider than half a page, that dropping the table frees many pages. */
    private function fillWithPages(): void
    {
        $this->db->exec('CREATE TABLE wide (id INTEGER PRIMARY KEY, payload TEXT NOT NULL)');
        $this->db->exec('BEGIN');
        $payload = str_repeat('x', 3000);
        for ($i = 0; $i < 200; $i++) {
            $this->db->exec("INSERT INTO wide (payload) VALUES ('" . $payload . "')");
        }
        $this->db->exec('COMMIT');
    }
}
