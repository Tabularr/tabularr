<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V201ConnectionDataClears;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V201 creates `connection_data_clears`, and the owed merges keep their rows under the new name. */
final class V201ConnectionDataClearsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheOwedMergesKeepTheirRowsAndApplyingItTwiceChangesNothing(): void
    {
        $this->db->exec('CREATE TABLE metadataprovider_owed_merges (media_title_id INTEGER PRIMARY KEY, owed_at TEXT NOT NULL, generation INTEGER NOT NULL DEFAULT 1)');
        $this->db->exec("INSERT INTO metadataprovider_owed_merges (media_title_id, owed_at, generation) VALUES (7, '2026-11-23 00:00:00', 3)");
        // The step that made the old table makes the new one when a database walks from before it.
        $this->db->exec('CREATE TABLE owed_title_merges (media_title_id INTEGER PRIMARY KEY)');

        $this->apply();
        $this->db->exec("INSERT INTO connection_data_clears (connection_id, reason_kind, requested_at) VALUES (1, 'deleted', '2026-11-23 00:00:00')");
        $this->apply();

        self::assertSame('7/3', $this->db->querySingle("SELECT media_title_id || '/' || generation FROM owed_title_merges"));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM connection_data_clears'));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'metadataprovider_owed_merges'"));
    }

    private function apply(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $result = (new V201ConnectionDataClears())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }
}
