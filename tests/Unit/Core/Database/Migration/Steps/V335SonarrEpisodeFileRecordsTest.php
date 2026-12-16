<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\Steps\V335SonarrEpisodeFileRecords;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;

/**
 * The step gives each episode row of a media manager the record of the file Sonarr has on it. A row read
 * before the step names no record until the next sync of Sonarr reads the series' episodes, and a
 * second run changes nothing.
 */
final class V335SonarrEpisodeFileRecordsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('CREATE TABLE mediamanager_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER NOT NULL, title TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO mediamanager_entries (id, media_entry_id, title) VALUES (1, 102, 'Destination')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachEpisodeRowKeepsTheRecordOfItsFileAndAnOldRowNamesNone(): void
    {
        self::assertSame(335, (new V335SonarrEpisodeFileRecords())->targetVersion());
        self::assertTrue($this->apply()->isSuccess());

        self::assertNull($this->db->querySingle('SELECT remote_file_id FROM mediamanager_entries WHERE id = 1'), 'A row read before the step names no record.');
        self::assertTrue($this->db->exec('UPDATE mediamanager_entries SET remote_file_id = 2026 WHERE id = 1'));

        self::assertTrue($this->apply()->isSuccess(), 'A second run succeeds.');
        self::assertSame(2026, $this->db->querySingle('SELECT remote_file_id FROM mediamanager_entries WHERE id = 1'), 'A second run keeps what the sync wrote.');
    }

    /** Only a full read of Sonarr fills the rows, so the libraries of series are told so once. */
    public function testTheStepLeavesAFullReadOfSonarrOwedForSeriesAlone(): void
    {
        $owed = (new V335SonarrEpisodeFileRecords())->owedRefreshes();
        self::assertSame(['force-populate-servarr'], array_map(static fn(OwedRefresh $refresh): string => $refresh->preset, $owed));
        self::assertSame([true, false], [$owed[0]->affectsPathType('series'), $owed[0]->affectsPathType('movie')]);
    }

    /** @return Result<null> */
    private function apply(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V335SonarrEpisodeFileRecords())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }
}
