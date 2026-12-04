<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleSourceOrder;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\TitleArtworkUrls;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds the artwork URL chooser over empty metadata provider and season tables, for a test
 * that holds no metadata provider. The caller hands in its own stubs, which this points at those
 * tables. With no provider row, the source order is never read, so it is built without its store.
 */
final class TitleArtworkUrlsFactory
{
    public static function withoutProviders(MainDatabase&Stub $main, ConnectionRegistry $registry): TitleArtworkUrls
    {
        $db = new SqliteConnection(':memory:');
        foreach ([
            'connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT)',
            'metadataprovider_titles (media_title_id INTEGER, connection_id INTEGER, poster_path TEXT, backdrop_path TEXT, banner_path TEXT, artwork_flags INTEGER, fetched_at TEXT, episodes_fetched_at TEXT, service TEXT)',
            'metadataprovider_volumes (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, poster_path TEXT, joined INTEGER)',
            'metadataprovider_entries (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, episode_number INTEGER, provider_id TEXT, still_path TEXT, position INTEGER NOT NULL DEFAULT 1)',
            'metadataprovider_entry_matches (media_entry_id INTEGER, service TEXT, provider_id TEXT, joined INTEGER)',
            'media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER)',
            'media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER, media_volume_id INTEGER, number INTEGER, absolute_number INTEGER)',
            'mediaserver_volumes (id INTEGER PRIMARY KEY, media_volume_id INTEGER, remote_id TEXT)',
            'mediaserver_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER, remote_id TEXT)',
        ] as $table) {
            $db->exec('CREATE TABLE ' . $table);
        }
        $main->method('getDb')->willReturn($db);
        $repository = new ArtworkSourceRepository($main, new SqliteRunnerFactory(), new SpyLogger());

        return new TitleArtworkUrls(
            new ArtworkProxyUrlBuilder(),
            $repository,
            new ProviderArtworkSources($repository, $registry, (new \ReflectionClass(TitleSourceOrder::class))->newInstanceWithoutConstructor()),
        );
    }
}
