<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V140AdditionalFiles;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/** Saved filter preferences retain their values and rules through the additional files rename. */
final class V140AdditionalFilesTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE ui_presets (id INTEGER PRIMARY KEY, kind TEXT NOT NULL, config_json TEXT NOT NULL)');
    }

    public function testTheRenamePreservesEveryModeAndOtherConfigKeys(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets VALUES
                (1, 'filter', '{"rules":[{"id":"keep"}],"filter_context":"folder","other":true}'),
                (2, 'filter', '{"rules":[],"filter_context":"title"}'),
                (3, 'filter', '{"rules":[],"filter_context":""}'),
                (4, 'filter', '{"rules":[],"additional_files":"folder","filter_context":"title"}'),
                (5, 'style', '{"filter_context":"title"}'),
                (6, 'filter', 'invalid');
            SQL);

        self::assertSame(140, (new V140AdditionalFiles())->targetVersion());
        $first = $this->runStep();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $second = $this->runStep();
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame('{"rules":[{"id":"keep"}],"other":true,"additional_files":"folder"}', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 1'));
        self::assertSame('{"rules":[],"additional_files":"title"}', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 2'));
        self::assertSame('{"rules":[],"additional_files":""}', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 3'));
        self::assertSame('{"rules":[],"additional_files":"folder"}', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 4'));
        self::assertSame('{"filter_context":"title"}', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 5'));
        self::assertSame('invalid', $this->db->querySingle('SELECT config_json FROM ui_presets WHERE id = 6'));
    }

    #[DataProvider('failures')]
    public function testFailurePreservesTheSavedPreferences(string $operation, string $statement): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO ui_presets VALUES
                (1, 'filter', '{"rules":[],"filter_context":"folder"}'),
                (2, 'filter', '{"rules":[],"filter_context":"title"}');
            SQL);
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->runStep();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failures(): iterable
    {
        yield 'prepare' => ['prepare', 'UPDATE ui_presets'];
        yield 'second row' => ['trigger', "CREATE TRIGGER reject_second BEFORE UPDATE ON ui_presets WHEN OLD.id = 2 BEGIN SELECT RAISE(ABORT, 'migration_failure_probe'); END"];
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE ui_presets');

        $result = $this->runStep();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function runStep(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V140AdditionalFiles())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
    }
}
