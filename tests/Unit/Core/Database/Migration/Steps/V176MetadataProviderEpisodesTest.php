<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V174MetadataProviderTitles;
use App\Core\Database\Migration\Steps\V176MetadataProviderEpisodes;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V176 adds the season and episode tables, the episode order columns and the owed merges, and
 * rebuilds the choices table so a chosen order needs no confirmed match. A confirmed match it
 * held survives, and applying it twice changes nothing.
 */
final class V176MetadataProviderEpisodesTest extends TestCase
{
    public function testItTargetsOneHundredSeventySix(): void
    {
        self::assertSame(176, (new V176MetadataProviderEpisodes())->targetVersion());
    }

    public function testAV174DatabaseGainsTheTablesAndKeepsItsConfirmedMatches(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $db->exec('CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        // The V174 shape.
        $db->exec('CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL)');
        $db->exec('CREATE TABLE metadataprovider_title_choices (media_title_id INTEGER NOT NULL, service TEXT NOT NULL, provider_id TEXT NOT NULL, confirmed_at TEXT NOT NULL, PRIMARY KEY (media_title_id, service))');
        $db->exec("INSERT INTO metadataprovider_title_choices VALUES (7, 'themoviedb', '603', '2026-11-13')");
        $step = new V176MetadataProviderEpisodes();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        self::assertSame(3, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'
            AND name IN ('metadataprovider_volumes', 'metadataprovider_entries', 'owed_title_merges')"));
        self::assertTrue($ddl->columnExists('metadataprovider_titles', 'episode_order_request'));
        self::assertTrue($ddl->columnExists('mediaserver_titles', 'episode_order'));
        self::assertSame('603', $db->querySingle('SELECT provider_id FROM metadataprovider_title_choices WHERE media_title_id = 7'));
        self::assertTrue($db->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_order) VALUES (8, 'themoviedb', 'dvd')"), 'An order needs no match.');
        $db->close();
    }

    public function testAFreshV174DatabaseFromTheCurrentStatementsNeedsNoRebuild(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        $db->exec('CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER)');

        self::assertTrue((new V174MetadataProviderTitles())->apply($db, $ddl, $logger)->isSuccess());
        self::assertTrue((new V176MetadataProviderEpisodes())->apply($db, $ddl, $logger)->isSuccess());

        self::assertTrue($ddl->columnExists('metadataprovider_title_choices', 'episode_order_group'));
        $db->close();
    }
}
