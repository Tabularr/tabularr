<?php

declare(strict_types=1);

namespace Tests\Support\Artwork;

use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Tmdb\TmdbArtwork;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\PosterFetchLane;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Artwork\FolderCoverReader;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleArtworkFactsReader;
use App\Library\Artwork\TitleArtworkResolver;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaServer\MediaServerArtworkSources;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\Web\Controllers\MediaArtworkController;
use App\Web\Http\Request;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\TitleArtworkUrls;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;

/**
 * An install whose only artwork source is TMDB, with no media manager or media server, over a
 * test's database of the current schema: the artwork authority, the artwork route, and a fake TMDB image
 * host that answers every image. A test of a page or a presenter gives the titles it shows a TMDB
 * poster and holds every image address the page gives to an answer of the route.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait ProvidersOnlyArtwork
{
    private ?MediaArtworkController $providersOnlyRoute = null;

    /** The authority over the database, whose route {@see assertEveryAddressAnswersAnImage()} asks. */
    protected function providersOnlyArtwork(MainDatabase $main, string $dataDir): TitleArtworkUrls
    {
        $logger = new SpyLogger();
        $factory = new SqliteRunnerFactory();
        $results = new ResultHandler($logger);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): Connection => new Connection($key, 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', ''));
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolveValues')->willReturn(['plex', 'jellyfin', 'emby', 'servarr', TmdbModule::TYPE]);
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => (string) base64_decode(ArtworkTest::PNG), 'error' => null, 'errno' => 0, 'content_type' => 'image/png']);
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dataDir);
        $sources = new ArtworkSourceRepository($main, $factory, $logger);
        $order = new TitleSourceOrder($precedence, new MetadataChoiceResolver(new TitleMetadataChoiceRepository($main, $logger, $factory), $config, new LibraryPathChoices(FixedLibraryRegistry::of([]))), $results);
        $providers = new ProviderArtworkSources($sources, $registry, $order);
        $facts = new TitleArtworkFactsReader($sources, $providers, $order);
        $resolver = new TitleArtworkResolver(
            $logger,
            $registry,
            new ConnectionRepository($main, $factory, $logger, new MediaServerSweepRepository($main, $factory, $logger), new ConnectionDataClearRepository($main, $logger, $factory)),
            new MediaManagerArtworkSources([]),
            new MediaServerArtworkSources([]),
            new MetadataProviderArtworkRegistry([TmdbModule::TYPE => new TmdbArtwork($http)]),
            $sources,
            $providers,
            $order,
            $facts,
            $results,
            self::createStub(FolderCoverReader::class),
        );
        $cache = new CachedTitleArtwork($logger, $resolver, new ArtworkCacheStore($config, $logger));
        $this->providersOnlyRoute = new MediaArtworkController($cache, new PosterFetchLane($dataDir . '/poster-fetch.lock'));

        return new TitleArtworkUrls(new ArtworkProxyUrlBuilder(), $facts, $sources, $providers, $cache);
    }

    /**
     * Gives each title a TMDB poster and backdrop: on its own TMDB row where it has one, else on a
     * row of a TMDB connection of its own.
     *
     * @param list<int> $titleIds
     */
    protected static function holdProviderImages(SqliteConnection $db, array $titleIds): void
    {
        $db->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type, enabled, created_at, updated_at) VALUES (950, 'tmdb-images', 'TMDB', 'themoviedb', 1, '2026-01-01', '2026-01-01')");
        foreach ($titleIds as $id) {
            $db->exec("UPDATE metadataprovider_titles SET poster_path = '/p{$id}.jpg', backdrop_path = '/b{$id}.jpg', artwork_flags = 5, fetched_at = COALESCE(fetched_at, '2026-01-01') WHERE media_title_id = {$id}");
            if ($db->changes() === 0) {
                self::assertTrue($db->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, poster_path, backdrop_path, artwork_flags, fetched_at, created_at, updated_at)
                    VALUES ({$id}, 950, 'themoviedb', '{$id}', 'search', '/p{$id}.jpg', '/b{$id}.jpg', 5, '2026-01-01', '2026-01-01', '2026-01-01')"), $db->lastErrorMsg());
            }
        }
    }

    /**
     * Every address answers an image from the route, and there is at least one.
     *
     * @param list<string> $addresses
     */
    protected function assertEveryAddressAnswersAnImage(array $addresses): void
    {
        self::assertNotNull($this->providersOnlyRoute, 'providersOnlyArtwork() builds the route first.');
        self::assertNotSame([], $addresses, 'The page gave no image address.');
        foreach ($addresses as $address) {
            self::assertSame(1, preg_match('#^/media/(\d+)/artwork\?#', $address, $id), 'Not an artwork address: ' . $address);
            parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
            $strings = [];
            foreach ($query as $key => $value) {
                $strings[(string) $key] = is_string($value) ? $value : '';
            }
            $status = $this->providersOnlyRoute->proxy(new Request('GET', (string) parse_url($address, PHP_URL_PATH), $strings, [], [], ['id' => $id[1] ?? '']))->getStatusCode();
            self::assertSame(200, $status, $address . ' answers an image.');
        }
    }
}
