<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V137LongNamesOption;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V137 turns the `shorten_long_paths` checkbox of Rename Files in Media Manager into its Long
 * names choice in every launch option store and run record.
 *
 * An on value becomes `fit_windows_paths` as `Cast::toBool()` reads it, an off value is
 * removed, other tasks keep their bytes, a second run changes nothing, and a failing
 * statement leaves the v136 database as it was.
 */
final class V137LongNamesOptionTest extends TestCase
{
    private const string TASK = 'cff71ed8';

    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec("CREATE TABLE task_presets (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL, options_json TEXT NOT NULL DEFAULT '{}')");
        $this->db->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL, options_json TEXT NOT NULL DEFAULT '{}')");
        $this->db->exec("CREATE TABLE job_preset_snapshots (job_id INTEGER NOT NULL, position INTEGER NOT NULL, task_key TEXT NOT NULL, options_json TEXT NOT NULL, PRIMARY KEY (job_id, position))");
        $this->db->exec("CREATE TABLE schedules (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL, options_json TEXT NOT NULL DEFAULT '{}')");
        $this->db->exec('CREATE TABLE job_settings (job_id INTEGER PRIMARY KEY, settings_json TEXT NOT NULL)');
    }

    public function testItTargetsOneHundredThirtySeven(): void
    {
        self::assertSame(137, (new V137LongNamesOption())->targetVersion());
    }

    public function testTheFrozenKeyIsRenameFilesInMediaManager(): void
    {
        self::assertSame(self::TASK, (new TaskRegistry())->keyFor(RenameFilesInMediaManager::class));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function storedValues(): iterable
    {
        foreach (['true', '1', '2', '0.5', '"1"', '"true"', '" Yes "', '"on"'] as $on) {
            yield 'on ' . $on => [$on, true];
        }
        foreach (['false', '0', '0.0', '""', '"0"', '"false"', '"no"', 'null', '[]'] as $off) {
            yield 'off ' . $off => [$off, false];
        }
    }

    /** Each stored spelling turns into what the checkbox meant when PHP read it. */
    #[DataProvider('storedValues')]
    public function testEachValueBecomesTheChoiceItMeant(string $json, bool $on): void
    {
        self::assertSame($on, Cast::toBool(json_decode($json, true)), 'the case must agree with Cast::toBool()');
        foreach (['task_presets', 'jobs', 'schedules'] as $table) {
            $this->db->exec(sprintf("INSERT INTO %s (id, task_key, options_json) VALUES (1, '%s', '{\"rescan_first\":true,\"shorten_long_paths\":%s}')", $table, self::TASK, $json));
        }
        $this->db->exec(sprintf("INSERT INTO job_preset_snapshots (job_id, position, task_key, options_json) VALUES (1, 0, '%s', '{\"shorten_long_paths\":%s}')", self::TASK, $json));

        $this->apply();
        $this->apply();

        $expected = $on ? '{"rescan_first":true,"long_names":"fit_windows_paths"}' : '{"rescan_first":true}';
        foreach (['task_presets', 'jobs', 'schedules'] as $table) {
            self::assertSame([[$expected]], $this->rows('SELECT options_json FROM ' . $table), $table);
        }
        self::assertSame([[$on ? '{"long_names":"fit_windows_paths"}' : '{}']], $this->rows('SELECT options_json FROM job_preset_snapshots'));
    }

    /** A run record keeps the source of the value it took, under the new key. */
    public function testARunRecordKeepsItsSource(): void
    {
        $this->db->exec(sprintf("INSERT INTO jobs (id, task_key) VALUES (1, '%1\$s'), (2, '%1\$s'), (3, 'aaaae92c')", self::TASK));
        $this->db->exec(<<<'SQL'
            INSERT INTO job_settings (job_id, settings_json) VALUES
                (1, '{"rescan_first":{"value":true,"source":"task"},"shorten_long_paths":{"value":true,"source":"preset"}}'),
                (2, '{"shorten_long_paths":{"value":false,"source":"task"}}'),
                (3, '{"shorten_long_paths":{"value":true,"source":"task"}}');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '{"rescan_first":{"value":true,"source":"task"},"long_names":{"value":"fit_windows_paths","source":"preset"}}'],
                [2, '{}'],
                [3, '{"shorten_long_paths":{"value":true,"source":"task"}}'],
            ],
            $this->rows('SELECT job_id, settings_json FROM job_settings ORDER BY job_id'),
        );
    }

    /** Another task's options, a document without the key, a chosen Long names and an unreadable document keep their bytes. */
    public function testOtherDocumentsAreLeftAlone(): void
    {
        $this->db->exec(sprintf(<<<'SQL'
            INSERT INTO task_presets (id, task_key, options_json) VALUES
                (1, 'aaaae92c', '{"shorten_long_paths":true}'),
                (2, '%1$s', '{"rescan_first":false}'),
                (3, '%1$s', '{"shorten_long_paths":true');
            SQL, self::TASK));
        $this->db->exec(sprintf("INSERT INTO schedules (id, task_key, options_json) VALUES (1, '%s', '{\"long_names\":\"refuse\",\"shorten_long_paths\":true}')", self::TASK));

        $this->apply();

        self::assertSame(
            [
                [1, '{"shorten_long_paths":true}'],
                [2, '{"rescan_first":false}'],
                [3, '{"shorten_long_paths":true'],
            ],
            $this->rows('SELECT id, options_json FROM task_presets ORDER BY id'),
        );
        self::assertSame([['{"long_names":"refuse"}']], $this->rows('SELECT options_json FROM schedules'));
    }

    /** Failed statements leave every document as it was. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        foreach (['task_presets', 'jobs', 'schedules'] as $table) {
            $this->db->exec(sprintf("INSERT INTO %s (id, task_key, options_json) VALUES (1, '%s', '{\"shorten_long_paths\":true}')", $table, self::TASK));
        }
        $this->db->exec('INSERT INTO job_settings (job_id, settings_json) VALUES (1, \'{"shorten_long_paths":{"value":true,"source":"task"}}\')');
        $this->db->failNext($operation, $statement);
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run137();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'presets' => ['prepare', 'UPDATE task_presets'];
        yield 'schedules' => ['prepare', 'UPDATE schedules'];
        yield 'run records' => ['prepare', 'UPDATE job_settings'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    private function apply(): void
    {
        $result = $this->run137();

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run137(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        return (new V137LongNamesOption())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);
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
