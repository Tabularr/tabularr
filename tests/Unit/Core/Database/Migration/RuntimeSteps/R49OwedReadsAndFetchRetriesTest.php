<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R49OwedReadsAndFetchRetries;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Owed fetches gain their failure count, and the titles the directory sweep would have read are
 * owed a media manager read from the start.
 */
final class R49OwedReadsAndFetchRetriesTest extends TestCase
{
    public function testOwesTheTitlesTheSweepReadAndKeepsTheOwedFetches(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.metadataprovider_owed_fetches (
            connection_id INTEGER NOT NULL, media_title_id INTEGER NOT NULL, owed_at TEXT NOT NULL,
            PRIMARY KEY (connection_id, media_title_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.metadataprovider_owed_fetches VALUES (3, 9, '2026-11-15 00:00:00')"));
        self::assertTrue($main->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL)'));
        self::assertTrue($main->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)'));
        self::assertTrue($main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, deleted_at TEXT)'));
        self::assertTrue($main->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, remote_updated_at TEXT)'));
        self::assertTrue($main->exec('CREATE TABLE mediamanager_title_absences (media_title_id INTEGER PRIMARY KEY, probed_at TEXT NOT NULL)'));
        foreach ([1 => '/m/Never Read', 2 => '/m/Filled', 3 => '/m/Probed', 4 => '/m/Incomplete', 5 => '/m/Gone', 6 => ''] as $id => $path) {
            self::assertTrue($main->exec("INSERT INTO media_titles VALUES ($id, '$path')"));
            self::assertTrue($main->exec("INSERT INTO media_items VALUES ($id, $id)"));
            $deleted = $id === 5 ? "'2026-11-01 00:00:00'" : 'NULL';
            self::assertTrue($main->exec("INSERT INTO media_files VALUES ($id, $id, $deleted)"));
        }
        self::assertTrue($main->exec("INSERT INTO mediamanager_titles VALUES (1, 2, '2026-11-01 00:00:00'), (2, 4, NULL)"));
        self::assertTrue($main->exec("INSERT INTO mediamanager_title_absences VALUES (3, '2026-11-01 00:00:00')"));
        $step = new R49OwedReadsAndFetchRetries();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(49, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec("UPDATE runtime.mediamanager_owed_reads SET reads = 2 WHERE title_path = '/m/Never Read'"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame('/m/Incomplete:0,/m/Never Read:2', $main->querySingle(
            "SELECT group_concat(title_path || ':' || reads, ',') FROM (SELECT * FROM runtime.mediamanager_owed_reads ORDER BY title_path)",
        ));
        self::assertSame(1, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.metadataprovider_owed_fetches
            WHERE connection_id = 3 AND media_title_id = 9 AND failures = 0 AND next_try_at IS NULL'));
        $main->close();
    }

    public function testCreatesTheOwedReadsWithoutALibrary(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R49OwedReadsAndFetchRetries())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(0, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_owed_reads'));
        $main->close();
    }
}
