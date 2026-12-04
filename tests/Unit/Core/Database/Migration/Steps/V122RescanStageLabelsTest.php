<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V122RescanStageLabels;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V122 rewrites the stored batch stage labels Update media managers and Update media servers
 * to the Rescan in wording the code writes today.
 *
 * A label is matched with its key, so the same words elsewhere in a payload stay, and
 * applying the step twice changes nothing.
 */
final class V122RescanStageLabelsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, progress_stages_json TEXT)');
    }

    public function testItTargetsOneHundredTwentyTwo(): void
    {
        self::assertSame(122, (new V122RescanStageLabels())->targetVersion());
    }

    public function testStageLabelsAreRenamedWithTheirKey(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO jobs (id, progress_stages_json) VALUES
                (1, '{"stages":[{"key":"process","label":"Process files"},{"key":"servarr","label":"Update media managers","state":"done"},{"key":"media_servers","label":"Update media servers"}]}'),
                (2, '{"stages":[{"key":"plex","label":"Update media managers"}],"tail":"Update media servers"}'),
                (3, NULL);
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '{"stages":[{"key":"process","label":"Process files"},{"key":"servarr","label":"Rescan in Media Managers","state":"done"},{"key":"media_servers","label":"Rescan in Media Servers"}]}'],
                [2, '{"stages":[{"key":"plex","label":"Update media managers"}],"tail":"Update media servers"}'],
                [3, null],
            ],
            $this->rows('SELECT id, progress_stages_json FROM jobs ORDER BY id'),
        );
    }

    /** Failed statements leave every row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO jobs (id, progress_stages_json) VALUES (1, '{"key":"servarr","label":"Update media managers"}');
            SQL);
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run122();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'prepare' => ['prepare', 'UPDATE jobs SET progress_stages_json'];
        yield 'trigger' => ['trigger', 'CREATE TRIGGER reject_stages BEFORE UPDATE ON jobs BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE jobs');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'jobs'"));
    }

    private function apply(): void
    {
        $result = $this->run122();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run122(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V122RescanStageLabels())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
