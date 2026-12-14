<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleArtworkFactsReader;
use App\Library\Artwork\TitleSourceOrder;
use App\MediaServer\MediaServerService;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\TitleArtworkUrls;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds the artwork authority over a database of the current schema, for a test of a page that
 * shows a title's images. The authority reads every source itself, so a test that wants an image
 * address seeds the source that holds it, as {@see seedMediaServer()} does.
 *
 * The source order is the shipped one, with no choice a person made, and the cache records no
 * answer of a source, so a kind a source may hold always gets the plain address.
 */
final class TitleArtworkUrlsFactory
{
    /** The order the walk asks the sources in. */
    private const array ORDER = ['plex', 'jellyfin', 'emby', MetadataSource::SERVARR];

    /** The database the last {@see withoutProviders()} built, for a test to seed. */
    public static ?SqliteConnection $database = null;

    /**
     * An authority over a fresh, empty database, so every title it is asked about has no image
     * until the test seeds one in {@see $database}.
     */
    public static function withoutProviders(MainDatabase&Stub $main, ConnectionRegistry $registry): TitleArtworkUrls
    {
        $db = new SqliteConnection(':memory:');
        $main->method('getDb')->willReturn($db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, new SpyLogger())))->create();
        self::$database = $db;

        return self::over($main, $registry);
    }

    /** An authority over the caller's database, which holds the current schema. */
    public static function over(MainDatabase $main, ConnectionRegistry $registry): TitleArtworkUrls
    {
        $repository = new ArtworkSourceRepository($main, new SqliteRunnerFactory(), new SpyLogger());
        $order = new class extends TitleSourceOrder {
            public function __construct() {}

            #[\Override]
            public function of(int $mediaTitleId): array
            {
                return self::shipped();
            }

            #[\Override]
            public function ofTitles(array $mediaTitleIds): array
            {
                return array_fill_keys(array_values(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)), self::shipped());
            }

            /** @return list<string> */
            private static function shipped(): array
            {
                return TitleArtworkUrlsFactory::order();
            }
        };
        $providers = new ProviderArtworkSources($repository, $registry, $order);

        return new TitleArtworkUrls(
            new ArtworkProxyUrlBuilder(),
            new TitleArtworkFactsReader($repository, $providers, $order),
            $repository,
            $providers,
            (new \ReflectionClass(CachedTitleArtwork::class))->newInstanceWithoutConstructor(),
        );
    }

    /** @return list<string> */
    public static function order(): array
    {
        return self::ORDER;
    }

    /**
     * Has a media server connection in use hold the title, with the images its flags name, or
     * every image for null flags.
     */
    public static function seedMediaServer(SqliteConnection $db, int $mediaTitleId, ?int $flags, string $type = 'plex'): void
    {
        $service = MediaServerService::from($type);
        $db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES (900, 'artwork-server', 'Server', '" . $service->value . "', 1, '2026-01-01', '2026-01-01')");
        $db->exec("INSERT OR IGNORE INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$mediaTitleId}, '/artwork/{$mediaTitleId}', 'movie', '2026-01-01', '2026-01-01')");
        $inserted = $db->exec('INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, artwork_flags, created_at, updated_at) VALUES ('
            . $mediaTitleId . ", 900, '" . $service->value . "', '" . (5000 + $mediaTitleId) . "', '1', 'movie', " . ($flags === null ? 'NULL' : (string) $flags) . ", '2026-01-01', '2026-01-01')");
        Assert::assertTrue($inserted, 'The media server row was not written: ' . $db->lastErrorMsg());
    }

    /** Has a media manager connection in use hold the title, with the images its flags name. */
    public static function seedMediaManager(SqliteConnection $db, int $mediaTitleId, ?int $flags): void
    {
        $db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES (901, 'artwork-manager', 'Sonarr', 'sonarr', 1, '2026-01-01', '2026-01-01')");
        $db->exec("INSERT OR IGNORE INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$mediaTitleId}, '/artwork/{$mediaTitleId}', 'series', '2026-01-01', '2026-01-01')");
        $inserted = $db->exec('INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, artwork_flags, created_at, updated_at) VALUES ('
            . $mediaTitleId . ", 901, 'sonarr', '" . (6000 + $mediaTitleId) . "', " . ($flags === null ? 'NULL' : (string) $flags) . ", '2026-01-01', '2026-01-01')");
        Assert::assertTrue($inserted, 'The media manager row was not written: ' . $db->lastErrorMsg());
    }

    /** The database the last {@see withoutProviders()} built. */
    public static function database(): SqliteConnection
    {
        Assert::assertNotNull(self::$database, 'No database was built.');

        return self::$database;
    }
}
