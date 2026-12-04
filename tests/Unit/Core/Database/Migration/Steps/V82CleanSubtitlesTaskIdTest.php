<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V82CleanSubtitlesTaskId;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * v81 to v82: every stored `subcleaner` task id becomes `clean-subtitles`.
 *
 * Other task ids are untouched, a missing table is skipped, and a processed-file marker
 * already stored under the new id is replaced rather than failing the step.
 */
final class V82CleanSubtitlesTaskIdTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_id TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE schedules (id INTEGER PRIMARY KEY, task_id TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_file_events (id INTEGER PRIMARY KEY, task_id TEXT)');
        $this->db->exec(
            'CREATE TABLE task_file_processed (
                task_id TEXT NOT NULL,
                media_file_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                PRIMARY KEY (task_id, media_file_id)
            )',
        );

        $this->logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($library, $this->logger);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsEightyTwo(): void
    {
        self::assertSame(82, (new V82CleanSubtitlesTaskId())->targetVersion());
    }

    public function testEveryStoredOldIdBecomesTheNewId(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'subcleaner'), (2, 'extract-subtitles')");
        $this->db->exec("INSERT INTO schedules (id, task_id) VALUES (1, 'subcleaner')");
        $this->db->exec("INSERT INTO media_file_events (id, task_id) VALUES (1, 'subcleaner'), (2, NULL)");
        $this->db->exec("INSERT INTO task_file_processed VALUES ('subcleaner', 10, 'success')");

        $result = (new V82CleanSubtitlesTaskId())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['clean-subtitles', 'extract-subtitles'], $this->column('SELECT task_id FROM jobs ORDER BY id'));
        self::assertSame(['clean-subtitles'], $this->column('SELECT task_id FROM schedules'));
        self::assertSame(['clean-subtitles', null], $this->column('SELECT task_id FROM media_file_events ORDER BY id'));
        self::assertSame(['clean-subtitles'], $this->column('SELECT task_id FROM task_file_processed'));
    }

    public function testAProcessedMarkerUnderBothIdsLeavesOneRow(): void
    {
        $this->db->exec(
            "INSERT INTO task_file_processed VALUES ('subcleaner', 10, 'success'), ('clean-subtitles', 10, 'failed')",
        );

        $result = (new V82CleanSubtitlesTaskId())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['success'], $this->column('SELECT status FROM task_file_processed'));
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row[0];
        }

        return $rows;
    }
}
