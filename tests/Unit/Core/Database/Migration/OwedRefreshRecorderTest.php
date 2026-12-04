<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\LeavesRefreshOwed;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Database\Migration\OwedRefreshRecorder;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationV81Fixture;

/**
 * The rows the migrator writes for a step that leaves a refresh owed.
 *
 * A crash between the record and the stamp runs both again, so a second record writes
 * nothing, and a row the user dismissed is never raised again.
 */
final class OwedRefreshRecorderTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec("INSERT INTO libraries (id, name) VALUES (4, 'TV'), (5, 'Music')"));
        self::assertTrue($this->db->exec(
            "INSERT INTO library_paths (library_id, path, media_type, is_deleted) VALUES
                (4, '/media/tv', 'series', 0), (5, '/media/music', 'music', 0), (5, '/media/old', 'series', 1)",
        ));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheTableIsCreatedBeforeV129(): void
    {
        self::assertSucceeded($this->recorder()->ensureTable());

        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'notices'"));
    }

    public function testARecordWritesTheLiveLibrariesOfTheDeclaredKind(): void
    {
        $recorder = $this->recorder();
        self::assertSucceeded($recorder->ensureTable());

        self::assertSame(1, self::assertSucceeded($recorder->record(self::step())));

        self::assertSame('[4]', $this->db->querySingle("SELECT payload_json FROM notices WHERE notice_key = 'refresh.series_data'"));
    }

    public function testASecondRecordWritesNothingAndKeepsADismissal(): void
    {
        $recorder = $this->recorder();
        self::assertSucceeded($recorder->ensureTable());
        self::assertSucceeded($recorder->record(self::step()));
        self::assertTrue($this->db->exec("UPDATE notices SET dismissed_at = '2026-10-16 10:00:00'"));

        self::assertSame(0, self::assertSucceeded($recorder->record(self::step())));

        self::assertSame('2026-10-16 10:00:00', $this->db->querySingle("SELECT dismissed_at FROM notices WHERE notice_key = 'refresh.series_data'"));
    }

    public function testADeclarationNoLibraryMatchesWritesNoRow(): void
    {
        self::assertTrue($this->db->exec("DELETE FROM library_paths WHERE media_type = 'series'"));
        $recorder = $this->recorder();
        self::assertSucceeded($recorder->ensureTable());

        self::assertSame(0, self::assertSucceeded($recorder->record(self::step())));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM notices'));
    }

    private function recorder(): OwedRefreshRecorder
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        return new OwedRefreshRecorder($this->db, new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class)));
    }

    private static function step(): LeavesRefreshOwed
    {
        return new class implements LeavesRefreshOwed {
            public function owedRefreshes(): array
            {
                return [new OwedRefresh('series_data', 'scan-and-update', [MediaKind::Series], 'Series data', 'Fills series data.', OwedRefreshCost::Heavy)];
            }
        };
    }
}
