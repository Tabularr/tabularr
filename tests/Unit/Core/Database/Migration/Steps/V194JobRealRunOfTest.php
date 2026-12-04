<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V194JobRealRunOf;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Every run keeps its row and arrives with no dry run named, and the step runs twice safely. */
final class V194JobRealRunOfTest extends TestCase
{
    use AssertsResults;

    public function testTheColumnArrivesEmptyIndexedAndLinkedToItsDryRun(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT NOT NULL, options_json TEXT NOT NULL DEFAULT '{}')");
        $db->exec("INSERT INTO jobs (id, task_key, options_json) VALUES (1, 'a', '{\"dry_run\":true}'), (2, 'a', '{}')");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V194JobRealRunOf();

        self::assertSame(194, $step->targetVersion());
        self::assertSucceeded($step->apply($db, $ddl, $logger));
        self::assertSucceeded($step->apply($db, $ddl, $logger));

        self::assertSame([2, 0], [$db->querySingle('SELECT COUNT(*) FROM jobs'), $db->querySingle('SELECT COUNT(*) FROM jobs WHERE real_run_of_job_id IS NOT NULL')]);
        self::assertSame('{"dry_run":true},{}', $db->querySingle('SELECT group_concat(options_json) FROM (SELECT options_json FROM jobs ORDER BY id)'));
        self::assertSame('jobs', $db->querySingle("SELECT \"table\" FROM pragma_foreign_key_list('jobs') WHERE \"from\" = 'real_run_of_job_id'"));
        self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM pragma_index_list('jobs') WHERE name = 'idx_jobs_real_run_of'"));

        $db->exec('UPDATE jobs SET real_run_of_job_id = 1 WHERE id = 2');
        $db->exec('DELETE FROM jobs WHERE id = 1');
        self::assertNull($db->querySingle('SELECT real_run_of_job_id FROM jobs WHERE id = 2'), 'Pruning the dry run leaves the real run with no link.');
        $db->close();
    }
}
