<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\RowReference;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Web\ValueCatalogs\ConnectionCatalogProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\References\ReferenceDirectories;
use Tests\Support\RemoteTagPushFixture;

final class ConnectionCatalogProviderTest extends TestCase
{
    private SqliteConnection $db;
    private ConnectionCatalogProvider $provider;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, name TEXT NOT NULL, type TEXT NOT NULL, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        $this->provider = new ConnectionCatalogProvider(
            new TitleTagIntegrationService(
                $mainDatabase,
                $logger,
                $factory,
                new MediaWriteTransaction($mainDatabase, $logger, $factory),
                new TitleTagOwedPushRepository($mainDatabase, $logger, $factory),
                RemoteTagPushFixture::registry(),
            ),
            ReferenceDirectories::holding([RowReference::Connection->value => [
                ['id' => 1, 'key' => 'sonarr', 'name' => 'Sonarr Main'],
                ['id' => 5, 'key' => 'radarr', 'name' => 'Radarr Old'],
            ]]),
            new ResultHandler($logger),
        );
    }

    public function testTheEntriesAreTheConnectionsATagSyncCoversValuedByTheirIds(): void
    {
        $this->db->exec("INSERT INTO connections (id, name, type, enabled, deleted_at) VALUES
            (1, 'Sonarr Main', 'sonarr', 1, NULL),
            (3, 'Tdarr Main', 'tdarr', 1, NULL),
            (4, 'Plex Main', 'plex', 1, NULL),
            (5, 'Radarr Old', 'radarr', 0, NULL),
            (6, 'Lidarr Gone', 'lidarr', 1, '2026-10-01')");

        $entries = array_map(static fn($entry): array => $entry->toArray(), $this->provider->supplied());

        self::assertSame(ValueCatalog::Connection, $this->provider->catalog());
        self::assertSame([
            ['value' => '4', 'label' => 'Plex Main', 'aliases' => ['plex']],
            ['value' => '1', 'label' => 'Sonarr Main', 'aliases' => ['sonarr']],
            // A disabled connection is not offered, and an option that holds it still shows its name.
            ['value' => '5', 'label' => 'Radarr Old', 'aliases' => [], 'offered' => false],
        ], $entries);
        self::assertNull($this->provider->library());
    }

    public function testAFailedReadOffersNothing(): void
    {
        $this->db->exec('DROP TABLE connections');

        self::assertSame([], $this->provider->supplied());
    }
}
