<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V191JobOrigin;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** A run from before origins keeps its label as its origin, and the step runs twice safely. */
final class V191JobOriginTest extends TestCase
{
    use AssertsResults;

    public function testEveryExistingRunTakesItsLabelAsItsOrigin(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("CREATE TABLE jobs (id INTEGER PRIMARY KEY, trigger_source TEXT NOT NULL DEFAULT 'manual')");
        $db->exec("INSERT INTO jobs (id, trigger_source) VALUES (1, 'manual'), (2, 'sonarr'), (3, 'external')");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V191JobOrigin();

        self::assertSame(191, $step->targetVersion());
        self::assertSucceeded($step->apply($db, $ddl, $logger));
        $db->exec("UPDATE jobs SET origin = 'external' WHERE id = 1");
        self::assertSucceeded($step->apply($db, $ddl, $logger));

        self::assertSame('external,sonarr,external', $db->querySingle('SELECT group_concat(origin) FROM (SELECT origin FROM jobs ORDER BY id)'));
        $db->close();
    }
}
