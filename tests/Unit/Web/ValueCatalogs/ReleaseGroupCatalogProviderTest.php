<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaManager\Repositories\MediaManagerReleaseGroupRepository;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\ReleaseGroupCatalogProvider;
use PHPUnit\Framework\TestCase;

/** Release Groups to Tag offers the groups Sonarr and Radarr record, most used first. */
final class ReleaseGroupCatalogProviderTest extends TestCase
{
    private SqliteConnection $db;
    private ReleaseGroupCatalogProvider $provider;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE mediamanager_files (id INTEGER PRIMARY KEY, media_file_id INTEGER, connection_id INTEGER NOT NULL DEFAULT 1, service TEXT, release_group TEXT)');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL, deleted_at TEXT)');
        $this->db->exec('INSERT INTO connections (id, enabled, deleted_at) VALUES (1, 1, NULL), (2, 0, NULL), (3, 1, \'2026-11-30 00:00:00\')');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->provider = new ReleaseGroupCatalogProvider(
            new MediaManagerReleaseGroupRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
        );
    }

    public function testTheEntriesAreTheRecordedGroupsMostUsedFirstOncePerTag(): void
    {
        $this->db->exec("INSERT INTO mediamanager_files (media_file_id, service, release_group) VALUES
            (1, 'sonarr', 'NTb'), (2, 'sonarr', 'NTb'), (3, 'radarr', 'NTB'), (4, 'sonarr', 'FLUX'),
            (5, 'radarr', 'FLUX'), (6, 'sonarr', 'FLUX'), (7, 'sonarr', 'MARK'), (8, 'sonarr', NULL),
            (9, 'sonarr', '  '), (10, 'lidarr', 'Album Group')");

        $entries = array_map(static fn(CatalogEntry $entry): array => [$entry->value, $entry->label, $entry->aliases], $this->provider->supplied());

        self::assertSame(ValueCatalog::ReleaseGroup, $this->provider->catalog());
        self::assertSame([['FLUX', 'FLUX', ['-flux']], ['NTb', 'NTb', ['-ntb']], ['MARK', 'MARK', ['-mark']]], $entries);
        self::assertNull($this->provider->library());
    }

    /** A connection that is off, or deleted, gives its groups to no field. */
    public function testTheGroupsOfAConnectionThatIsOffAreLeftOut(): void
    {
        $this->db->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, release_group) VALUES
            (1, 1, 'sonarr', 'FLUX'), (2, 2, 'sonarr', 'OFF'), (3, 3, 'radarr', 'GONE')");

        self::assertSame(['FLUX'], array_map(static fn(CatalogEntry $entry): string => $entry->value, $this->provider->supplied()));
    }

    public function testAFailedReadOffersNothing(): void
    {
        $this->db->exec('DROP TABLE mediamanager_files');

        self::assertSame([], $this->provider->supplied());
    }
}
