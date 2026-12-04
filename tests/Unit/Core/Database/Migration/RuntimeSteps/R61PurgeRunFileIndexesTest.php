<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R61PurgeRunFileIndexes;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/** The run tables gain the two indexes a purge seeks, keep their rows, and a second run changes nothing. */
final class R61PurgeRunFileIndexesTest extends TestCase
{
    private SqliteConnection $main;

    protected function setUp(): void
    {
        $this->main = new SqliteConnection(':memory:');
        self::assertTrue($this->main->exec("ATTACH DATABASE ':memory:' AS runtime"));
    }

    protected function tearDown(): void
    {
        $this->main->close();
    }

    private function apply(): void
    {
        self::assertTrue((new R61PurgeRunFileIndexes())->apply($this->main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function plan(string $sql): string
    {
        $result = $this->main->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);
        $details = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail']);
        }

        return implode(' | ', $details);
    }

    public function testAPurgeSeeksBothTablesAndTheRowsStay(): void
    {
        self::assertSame(61, (new R61PurgeRunFileIndexes())->targetVersion());
        $this->main->exec('CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, job_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, new_media_file_id INTEGER)');
        $this->main->exec('CREATE TABLE runtime.job_listed_files (job_id INTEGER NOT NULL, seq INTEGER NOT NULL, media_file_id INTEGER NOT NULL, job_file_id INTEGER, PRIMARY KEY (job_id, seq)) WITHOUT ROWID');
        $this->main->exec('INSERT INTO runtime.job_files VALUES (1, 1, 10, 11), (2, 1, 12, NULL)');
        $this->main->exec('INSERT INTO runtime.job_listed_files VALUES (1, 1, 10, 1), (1, 2, 12, 2), (1, 3, 13, NULL)');

        $this->apply();
        $this->apply();

        self::assertSame(
            'SEARCH runtime.job_listed_files USING INDEX idx_job_listed_files_job_file (job_file_id=?)'
            . ' | LIST SUBQUERY 1 | SEARCH runtime.job_files USING COVERING INDEX idx_job_files_new_media (new_media_file_id=?)',
            $this->plan('UPDATE runtime.job_listed_files SET job_file_id = NULL
                WHERE job_file_id IN (SELECT id FROM runtime.job_files WHERE new_media_file_id IN (11, 14))'),
        );
        self::assertSame(2, $this->main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'index' AND sql IS NOT NULL"));
        self::assertSame('1:1,2:2,3:', $this->main->querySingle("SELECT group_concat(seq || ':' || COALESCE(job_file_id, ''), ',') FROM runtime.job_listed_files"));
        self::assertSame(2, $this->main->querySingle('SELECT COUNT(*) FROM runtime.job_files'));
    }

    public function testARuntimeDatabaseWithoutTheTablesIsLeftToTheSweep(): void
    {
        $this->apply();

        self::assertSame(0, $this->main->querySingle('SELECT COUNT(*) FROM runtime.sqlite_master'));
    }
}
