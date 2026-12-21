<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V373PlanEntriesAsRows;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V373PlanEntriesAsRows.php
 *
 * The update moves the entries of every stored plan into rows of their own, with the folder each
 * entry of a Move Files run goes into, and leaves a plan whose entries are no list as it is.
 */
final class PlanEntriesAsRowsMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheEntriesOfEachPlanBecomeRowsAndThePlanKeepsTheRest(): void
    {
        $dir = $this->createTemporaryDirectory('plan-entries-as-rows');
        $db = new SqliteConnection($dir . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        (new CurrentSchema($main, $ddl))->create();
        self::assertTrue($db->exec('DROP TABLE job_plan_entries'));
        $move = ['version' => 1, 'destination_dir' => '/d', 'prune_roots' => ['/m'], 'entries' => [
            ['media_file_id' => 1, 'path' => '/m/s/b.mkv', 'new_path' => '/n/s/b.mkv'],
            ['media_file_id' => 2, 'path' => '/m/a.mkv'],
        ]];
        $other = ['version' => 1, 'entries' => [['media_file_id' => 3, 'path' => '/x/c.mkv']]];
        self::assertTrue($db->exec("INSERT INTO jobs (id, task_key) VALUES (1, '61183c70'), (2, 'b985d9d8'), (3, '61183c70'), (4, '61183c70')"));
        self::assertTrue($db->exec("INSERT INTO job_inputs (job_id, plan_json) VALUES (1, '" . Json::encodeValue($move) . "'), (2, '" . Json::encodeValue($other) . "'), (3, '{\"entries\": \"no list\"}'), (4, '{\"entries\": []}')"));

        $step = new V373PlanEntriesAsRows();
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess(), 'A second start finds nothing left to move.');

        self::assertSame(['version' => 1, 'destination_dir' => '/d', 'prune_roots' => ['/m']], Json::decodeArrayOrEmpty(\App\Core\Utils\Cast::toString($db->querySingle('SELECT plan_json FROM job_inputs WHERE job_id = 1'))));
        self::assertSame(
            [[1, 0, '/m/s/b.mkv', '/n/s', '{"media_file_id":1,"path":"/m/s/b.mkv","new_path":"/n/s/b.mkv"}'], [1, 1, '/m/a.mkv', '/d', '{"media_file_id":2,"path":"/m/a.mkv"}'], [2, 0, '/x/c.mkv', null, '{"media_file_id":3,"path":"/x/c.mkv"}']],
            self::rows($db),
        );
        self::assertSame('{"entries": "no list"}', $db->querySingle('SELECT plan_json FROM job_inputs WHERE job_id = 3'), 'A plan whose entries are no list keeps them, so its run says it is damaged.');
        self::assertSame('{"entries": []}', $db->querySingle('SELECT plan_json FROM job_inputs WHERE job_id = 4'));
        $db->close();
    }

    /** @return list<list<mixed>> */
    private static function rows(SqliteConnection $db): array
    {
        $read = $db->query('SELECT job_id, seq, path_key, to_folder_key, entry_json FROM job_plan_entries ORDER BY job_id, seq');
        self::assertNotFalse($read);
        $rows = [];
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }
}
