<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Database\SqliteRunnerFactory;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\PosterFetchLane;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\ArtworkKind;
use App\MediaServer\MediaServerService;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\Web\Controllers\MediaArtworkController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;
use Tests\Support\Artwork\TinyImages;

/** Pins precedence, named-source isolation and deterministic season coordinates. */
final class TitleArtworkResolverTest extends ArtworkTest
{
    public function testTheConfiguredSourceOrderAndConnectionDisplayName(): void
    {
        $this->seedTitle();
        $this->link('plex', name: 'Home theater');
        $this->link('jellyfin', 2, name: 'Archive');
        $this->precedence = ['jellyfin', 'plex'];
        $resolved = $this->resolver->resolve(1, ArtworkKind::Poster);
        self::assertSame('Archive', $resolved?->sourceName);
        self::assertSame(['http://jellyfin.test/Items/50/Images/Primary?maxWidth=500&quality=90'], $this->requests);
    }

    /** A title's first source comes first for its poster and its season's, and no other title's. */
    public function testTheTitlesFirstSourceComesBeforeTheConfiguredOrder(): void
    {
        $this->seedTitle();
        $this->link('plex', name: 'Home theater');
        $this->link('jellyfin', 2, name: 'Archive');
        $this->precedence = ['plex', 'jellyfin'];
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, remote_id, connection_id, service) VALUES (1, 30, '700', 1, 'plex'), (2, 30, 'guid', 2, 'jellyfin')"));
        self::assertTrue($this->db->exec("INSERT INTO media_volumes (id, number, media_title_id) VALUES (30, 2, 1)"));
        self::assertTrue($this->db->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (2, 'jellyfin', '2026-11-24')"));
        self::assertSame('Home theater', $this->resolver->resolve(1, ArtworkKind::Poster)?->sourceName);
        self::assertSame('Home theater', $this->resolver->resolveTitleSeason(1, 2)?->sourceName);

        self::assertTrue($this->db->exec('UPDATE media_title_metadata_choices SET media_title_id = 1'));
        self::assertSame('Archive', $this->resolver->resolve(1, ArtworkKind::Poster)?->sourceName);
        self::assertSame('Archive', $this->resolver->resolveTitleSeason(1, 2)?->sourceName);
        self::assertSame('Home theater', $this->resolver->resolve(1, ArtworkKind::Poster, onlySource: 'plex')?->sourceName, 'A named source is asked whatever was chosen.');
    }

    public function testAMissingSourceFallsThroughAndUnrankedServersAreAppended(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->link('emby', 3);
        $this->precedence = ['plex'];
        $this->response = static fn(string $url): array => str_contains($url, 'plex') ? self::http(404) : self::http(200, TinyImages::jpeg());
        self::assertSame('Emby', $this->resolver->resolve(1, ArtworkKind::Poster)?->sourceName);
        self::assertSame(['http://plex.test/library/metadata/50', 'http://emby.test/Items/50/Images/Primary?maxWidth=500&quality=90'], $this->requests);
    }

    public function testANamedSourceHasNoFallbackToAnotherServerOrManager(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->link('jellyfin', 2);
        $this->link('sonarr', 3);
        $this->response = static fn(string $url): array => self::http(404);
        self::assertNull($this->resolver->resolve(1, ArtworkKind::Poster, onlySource: 'plex'));
        self::assertSame(['http://plex.test/library/metadata/50'], $this->requests);
    }

    /**
     * TMDB ranked first in the precedence still comes after Plex, because the source walk never
     * asks a metadata provider. Only the provider read does, at the poster's size, under a cache
     * key of its own, and a chat message's poster never carries TMDB's image.
     */
    public function testAProviderImageComesOnlyThroughTheProviderReadUnderItsOwnKey(): void
    {
        $this->seedTitle();
        $this->link('plex', flags: 0);
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 5, '/poster.jpg', '/backdrop.jpg', NULL, 5, '2026-11-13 12:00:00')"));
        $this->precedence = [TmdbModule::TYPE, 'plex'];
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $artwork = new CachedTitleArtwork($this->logger, $this->resolver, new ArtworkCacheStore($config, $this->logger));

        self::assertNull($this->resolver->resolve(1, ArtworkKind::Poster));
        self::assertNull($artwork->poster(1));
        self::assertSame([], $this->requests, 'Plex holds no poster, and neither walk asks TMDB.');

        self::assertSame('TMDB', $this->resolver->resolveFromProviders(1, ArtworkKind::Poster)?->sourceName);
        self::assertNull($this->resolver->resolveFromProviders(1, ArtworkKind::Banner));
        self::assertNotNull($artwork->providerImage(1, ArtworkKind::Fanart));
        self::assertNotNull($artwork->providerImage(1, ArtworkKind::Fanart));
        self::assertSame(['https://image.tmdb.org/t/p/w500/poster.jpg', 'https://image.tmdb.org/t/p/w1280/backdrop.jpg'], $this->requests);
        self::assertFileExists($this->root . '/cache/artwork/' . MetadataProviderImageKeys::TITLE_PREFIX . '1_fanart.cache');
    }

    /**
     * The providers answer in the merge's order, so the poster comes from the provider whose name
     * the title shows. TheTVDB alone holds a banner, which it answers whatever the order.
     */
    public function testTheProvidersAnswerInTheMergesOrder(): void
    {
        $this->seedProviders();

        $this->precedence = [TvdbModule::TYPE, TmdbModule::TYPE];
        $tvdbFirst = $this->resolver->resolveFromProviders(1, ArtworkKind::Poster);
        $this->precedence = [TmdbModule::TYPE, TvdbModule::TYPE];
        $tmdbFirst = $this->resolver->resolveFromProviders(1, ArtworkKind::Poster);
        $banner = $this->resolver->resolveFromProviders(1, ArtworkKind::Banner);
        $this->precedence = [TvdbModule::TYPE, TmdbModule::TYPE];
        self::assertTrue($this->db->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES (1, 'themoviedb', '2026-11-24')"));
        $chosenFirst = $this->resolver->resolveFromProviders(1, ArtworkKind::Poster);

        self::assertSame(['TheTVDB', 'TMDB', 'TheTVDB', 'TMDB'], [$tvdbFirst?->sourceName, $tmdbFirst?->sourceName, $banner?->sourceName, $chosenFirst?->sourceName], 'The provider a person put first for the title is asked first.');

        self::assertSame([
            'https://artworks.thetvdb.com/banners/posters/1.jpg',
            'https://image.tmdb.org/t/p/w500/poster.jpg',
            'https://artworks.thetvdb.com/banners/graphical/1.jpg',
            'https://image.tmdb.org/t/p/w500/poster.jpg',
        ], $this->requests);
    }

    /**
     * A file Tabularr writes takes no provider's image through a search match, while the pages show
     * it: with TheTVDB first, its search match's poster is what a page shows, and the poster for a
     * file comes from TMDB, whose match an app's ID gave. With both matches found by searching, no
     * provider gives a file an image.
     */
    public function testAFileTakesNoProvidersImageThroughASearchMatch(): void
    {
        $this->seedProviders();
        self::assertTrue($this->db->exec('ALTER TABLE metadataprovider_titles ADD COLUMN match_kind TEXT'));
        self::assertTrue($this->db->exec('ALTER TABLE metadataprovider_titles ADD COLUMN provider_id TEXT'));
        self::assertTrue($this->db->exec('ALTER TABLE metadataprovider_titles ADD COLUMN service TEXT'));
        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET service = CASE connection_id WHEN 5 THEN 'themoviedb' ELSE 'thetvdb' END, provider_id = CAST(connection_id * 1000 AS TEXT)"));
        self::assertTrue($this->db->exec('CREATE TABLE metadataprovider_title_choices (media_title_id INTEGER, service TEXT, provider_id TEXT, confirmed_at TEXT)'));
        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET match_kind = CASE connection_id WHEN 5 THEN 'source_id' ELSE 'search' END"));
        $this->precedence = [TvdbModule::TYPE, TmdbModule::TYPE];

        self::assertSame('TheTVDB', $this->resolver->resolveFromProviders(1, ArtworkKind::Poster)?->sourceName);
        self::assertSame('TMDB', $this->resolver->resolveFromProvidersForFiles(1, ArtworkKind::Poster)?->sourceName);
        self::assertNull($this->resolver->resolveFromProvidersForFiles(1, ArtworkKind::Banner), 'Only TheTVDB holds a banner, through its search match.');

        self::assertTrue($this->db->exec("UPDATE metadataprovider_titles SET match_kind = 'search'"));
        $this->requests = [];
        self::assertNull($this->resolver->resolveFromProvidersForFiles(1, ArtworkKind::Poster));
        self::assertSame([], $this->requests);

        // A person's Confirm of TMDB's own ID lets its image reach a file at once, and one of another ID does not.
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_title_choices VALUES (1, 'themoviedb', '4000', '2026-12-15')"));
        self::assertNull($this->resolver->resolveFromProvidersForFiles(1, ArtworkKind::Poster));
        self::assertTrue($this->db->exec("UPDATE metadataprovider_title_choices SET provider_id = '5000'"));
        self::assertSame('TMDB', $this->resolver->resolveFromProvidersForFiles(1, ArtworkKind::Poster)?->sourceName);
    }

    /** A provider that fails moves the read to the next, and a disabled one is never asked. */
    public function testAFailedProviderFallsThroughAndADisabledOneIsSkipped(): void
    {
        $this->seedProviders();
        $this->precedence = [TvdbModule::TYPE, TmdbModule::TYPE];
        $this->response = static fn(string $url): array => str_contains($url, 'thetvdb') ? self::http(404) : self::http(200, base64_decode(self::PNG));

        self::assertSame('TMDB', $this->resolver->resolveFromProviders(1, ArtworkKind::Poster)?->sourceName);

        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, false, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        $this->requests = [];
        self::assertNull($this->resolver->resolveFromProviders(1, ArtworkKind::Poster));
        self::assertSame(['https://artworks.thetvdb.com/banners/posters/1.jpg'], $this->requests);
    }

    /**
     * A season's poster and an episode's still come from the provider the episode map joins to
     * them, under keys of their own the expiry deletes by, and the proxy serves them by number. A
     * still follows the map to the provider's own number, and what the map does not join gives none.
     */
    public function testASeasonsPosterAndAnEpisodesStillComeFromTheProviderTheMapJoins(): void
    {
        $this->seedProviders();
        $this->seedSeasons();
        $this->precedence = [TvdbModule::TYPE, TmdbModule::TYPE];
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $artwork = new CachedTitleArtwork($this->logger, $this->resolver, new ArtworkCacheStore($config, $this->logger));
        $controller = new MediaArtworkController($artwork, new PosterFetchLane($this->root . '/poster-fetch.lock'));

        self::assertSame(200, self::proxyStatus($controller, ['type' => 'poster', 'season' => '2', 'source' => 'provider']));
        self::assertSame(200, self::proxyStatus($controller, ['type' => 'poster', 'season' => '2', 'episode' => '3', 'source' => 'provider']));
        self::assertSame(404, self::proxyStatus($controller, ['type' => 'poster', 'season' => '1', 'source' => 'provider']));
        self::assertSame(400, self::proxyStatus($controller, ['type' => 'poster', 'episode' => '3', 'source' => 'provider']));
        self::assertSame([
            'https://artworks.thetvdb.com/banners/seasons/2.jpg',
            'https://artworks.thetvdb.com/banners/episodes/3.jpg',
        ], $this->requests);
        self::assertFileExists($this->root . '/cache/artwork/' . MetadataProviderImageKeys::TITLE_PREFIX . '1_s2_poster.cache');
        self::assertFileExists($this->root . '/cache/artwork/' . MetadataProviderImageKeys::TITLE_PREFIX . '1_s2e3_still.cache');

        self::assertTrue($this->db->exec('UPDATE metadataprovider_volumes SET joined = 0 WHERE connection_id = 6'));
        self::assertSame('TMDB', $this->resolver->resolveSeasonFromProviders(1, 2)?->sourceName);
        self::assertTrue($this->db->exec('UPDATE metadataprovider_volumes SET joined = 0'));
        self::assertNull($this->resolver->resolveSeasonFromProviders(1, 2));
    }

    /** A media server's season poster and episode image are read by number through its own rows. */
    public function testAMediaServersSeasonAndEpisodeImagesAreFoundByNumber(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->seedSeasons();
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, remote_id, connection_id, service) VALUES (1, 20, '70', 1, 'plex')"));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_entries (id, media_entry_id, remote_id, connection_id, service) VALUES (1, 30, '80', 1, 'plex')"));

        self::assertSame('Plex', $this->resolver->resolveTitleSeason(1, 2)?->sourceName);
        self::assertSame('Plex', $this->resolver->resolveTitleEpisode(1, 2, 3)?->sourceName);
        self::assertNull($this->resolver->resolveTitleSeason(1, 9));
        self::assertSame(['http://plex.test/library/metadata/70', 'http://plex.test/library/metadata/70/thumb', 'http://plex.test/library/metadata/80', 'http://plex.test/library/metadata/80/thumb'], $this->requests);
    }

    /** @param array<string, string> $query */
    private static function proxyStatus(MediaArtworkController $controller, array $query): int
    {
        return $controller->proxy(new Request('GET', '/media/1/artwork', $query, [], [], ['id' => '1']))->getStatusCode();
    }

    /** TMDB and TheTVDB both hold title 1's poster, and TheTVDB its banner too. */
    private function seedProviders(): void
    {
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        $this->connections['tvdb'] = new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'key', '');
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb'), (6, 'tvdb', 'thetvdb')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 5, '/poster.jpg', '/backdrop.jpg', NULL, 5, '2026-11-13 12:00:00'),"
            . " (1, 6, '/banners/posters/1.jpg', NULL, '/banners/graphical/1.jpg', 3, '2026-11-13 12:00:00')"));
    }

    /** Season 2 of title 1 holds episode 3, and both providers describe it. */
    private function seedSeasons(): void
    {
        foreach ([
            'ALTER TABLE metadataprovider_titles ADD COLUMN episodes_fetched_at TEXT',
            'ALTER TABLE metadataprovider_titles ADD COLUMN service TEXT',
            'CREATE TABLE IF NOT EXISTS mediaserver_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER, remote_id TEXT, connection_id INTEGER, service TEXT, remote_library_id TEXT)',
            'CREATE TABLE metadataprovider_volumes (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, poster_path TEXT, joined INTEGER)',
            'CREATE TABLE metadataprovider_entries (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, episode_number INTEGER, provider_id TEXT, still_path TEXT, position INTEGER NOT NULL DEFAULT 1)',
            'CREATE TABLE metadataprovider_entry_matches (media_entry_id INTEGER, service TEXT, provider_id TEXT, joined INTEGER)',
            "INSERT INTO media_volumes (id, number, media_title_id) VALUES (20, 2, 1), (21, 1, 1)",
            "INSERT INTO media_entries (id, media_volume_id, number, media_title_id) VALUES (30, 20, 3, 1)",
            "UPDATE metadataprovider_titles SET episodes_fetched_at = '2026-11-13 12:00:00', service = CASE connection_id WHEN 5 THEN 'themoviedb' ELSE 'thetvdb' END",
            "INSERT INTO metadataprovider_volumes VALUES (1, 5, 2, '/season2.jpg', 1), (1, 6, 2, '/banners/seasons/2.jpg', 1)",
            "INSERT INTO metadataprovider_entries VALUES (1, 5, 2, 3, 'a', '/still3.jpg', 1), (1, 6, 1, 15, 'b', '/banners/episodes/3.jpg', 1), (1, 6, 2, 3, 'c', '/banners/episodes/wrong.jpg', 1)",
            "INSERT INTO metadataprovider_entry_matches VALUES (30, 'themoviedb', 'a', 1), (30, 'thetvdb', 'b', 1)",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    /** A chat message attaches the poster the pages show, and the second asker reads the cache. */
    public function testAMessagesPosterIsThePageArtworkThroughOneCache(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $artwork = new CachedTitleArtwork($this->logger, $this->resolver, new ArtworkCacheStore($config, $this->logger));

        $poster = $artwork->poster(1);
        $page = (new MediaArtworkController($artwork, new PosterFetchLane($this->root . '/poster-fetch.lock')))->proxy(new Request('GET', '/media/1/artwork', ['type' => 'poster'], [], [], ['id' => '1']));

        self::assertNotNull($poster);
        self::assertSame($poster->body, $page->getBody());
        self::assertSame(['http://plex.test/library/metadata/50', 'http://plex.test/library/metadata/50/thumb'], $this->requests, 'The page reads the poster the message cached.');
        self::assertNull($artwork->poster(0));
        self::assertCount(2, $this->requests);
    }

    /**
     * A message's poster read that no source answers stores no miss, so the title's pages ask
     * the sources again and a source that has not read a new title yet hides nothing. The
     * page's own read still stores its miss.
     */
    public function testAMessagesPosterReadThatFindsNothingRecordsNoMiss(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $this->response = static fn(string $url): array => self::http(404);
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $store = new ArtworkCacheStore($config, $this->logger);
        $artwork = new CachedTitleArtwork($this->logger, $this->resolver, $store);
        $key = 'v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_poster';

        self::assertNull($artwork->poster(1));
        self::assertNull($store->read($key), 'The message stored a miss.');
        self::assertNull($artwork->poster(1));
        self::assertCount(2, $this->requests, 'A second message asks the source again.');

        self::assertNull($artwork->image(1, ArtworkKind::Poster));
        $stored = (new ArtworkCacheStore($config, $this->logger))->read($key);
        self::assertNotNull($stored, 'The page stores its miss.');
        self::assertTrue($stored->isMiss());
        self::assertCount(3, $this->requests);
    }

    /** A spent budget asks no source, and a found poster is cached for the pages as before. */
    public function testASpentBudgetAsksNoSource(): void
    {
        $this->seedTitle();
        $this->link('plex');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $artwork = new CachedTitleArtwork($this->logger, $this->resolver, new ArtworkCacheStore($config, $this->logger));

        self::assertNull($artwork->poster(1, static fn(): bool => true));
        self::assertSame([], $this->requests);
        self::assertNotNull($artwork->poster(1, static fn(): bool => false));
        self::assertCount(2, $this->requests);
    }

    /** A media manager's walk of its file names stops once the budget is spent, after the request in flight. */
    public function testAMediaManagerWalkStopsWhenTheBudgetIsSpent(): void
    {
        $this->seedTitle();
        $this->link('sonarr');
        $this->response = static fn(string $url): array => self::http(404);

        self::assertNull($this->resolver->resolve(1, ArtworkKind::Poster));
        $walk = count($this->requests);
        self::assertGreaterThan(1, $walk);

        self::assertNull($this->resolver->resolve(1, ArtworkKind::Poster, outOfTime: fn(): bool => count($this->requests) > $walk));
        self::assertCount($walk + 1, $this->requests);
    }

    /**
     * Plex answers 404 for an album's own art, and the album's art field names its artist's, so
     * an album's fanart comes from the artist's rating key and its poster from its own.
     */
    public function testAnAlbumsMediaServerFanartIsItsArtists(): void
    {
        $this->seedTitle(MediaKind::Music);
        $this->link('plex', flags: 5);
        self::assertTrue($this->db->exec("UPDATE mediaserver_titles SET artist_remote_id = '77'"));

        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::Fanart));
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::Poster));
        self::assertSame(['http://plex.test/library/metadata/77', 'http://plex.test/library/metadata/77/art', 'http://plex.test/library/metadata/50', 'http://plex.test/library/metadata/50/thumb'], $this->requests);
    }

    public function testAZeroStoredFlagDoesNotHideTheNewUnflaggedKinds(): void
    {
        $this->seedTitle();
        $this->link('plex', flags: 0);
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::ClearLogo));
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::SquareArt));
        self::assertNull($this->resolver->resolve(1, ArtworkKind::Poster));
        self::assertSame(['http://plex.test/library/metadata/50/clearLogo', 'http://plex.test/library/metadata/50/squareArt'], $this->requests);
    }

    public function testAServarrZeroFlagStillAllowsTheNewLogoAndKeepsTheProxySizedFirst(): void
    {
        $this->seedTitle();
        $this->link('sonarr', flags: 0);
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::ClearLogo));
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::Poster));
        self::assertSame(['http://sonarr.test/api/v3/MediaCover/50/clearlogo.png', 'http://sonarr.test/api/v3/MediaCover/50/poster-500.jpg'], $this->requests);
    }

    public function testAnExportRequestsTheOriginalWhileTheProxyUsesTheSizedImage(): void
    {
        $this->seedTitle();
        $this->link('radarr');
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::Poster, true));
        self::assertNotNull($this->resolver->resolve(1, ArtworkKind::Poster));
        self::assertSame(['http://radarr.test/api/v3/MediaCover/50/poster.jpg', 'http://radarr.test/api/v3/MediaCover/50/poster-500.jpg'], $this->requests);
    }

    public function testSeasonWinnerUsesConnectionThenIdAndKeepsGuidRemoteIds(): void
    {
        $this->link('jellyfin', 2);
        $this->link('jellyfin', 1);
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, remote_id, connection_id, service) VALUES (1, 30, 'wrong-connection', 2, 'jellyfin'), (4, 30, 'wrong-id', 1, 'jellyfin'), (3, 30, 'abc123guid', 1, 'jellyfin'), (2, 31, 'wrong-volume', 1, 'jellyfin'), (5, 30, 'other-service', 1, 'plex')"));
        self::assertSame(['remote_id' => 'abc123guid', 'connection_id' => 1], $this->sources->resolveSeasonSource(30, MediaServerService::from('jellyfin')));
        self::assertSame('Jellyfin', $this->resolver->resolveSeason(30, 'jellyfin')?->sourceName);
        self::assertSame(['http://jellyfin.test/Items/abc123guid/Images/Primary?maxWidth=500&quality=90'], $this->requests);
        self::assertNull($this->sources->resolveSeasonSource(0, MediaServerService::from('jellyfin')));
        self::assertNull($this->sources->resolveSeasonSource(999, MediaServerService::from('jellyfin')));
    }

    public function testSeasonAutomaticFallsThroughButNamedSourceDoesNot(): void
    {
        $this->link('plex');
        $this->link('jellyfin', 2);
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, remote_id, connection_id, service) VALUES (1, 30, '700', 1, 'plex'), (2, 30, 'guid', 2, 'jellyfin')"));
        $this->response = static fn(string $url): array => str_contains($url, 'plex') ? self::http(404) : self::http(200, TinyImages::jpeg());
        self::assertNull($this->resolver->resolveSeason(30, 'plex'));
        self::assertCount(1, $this->requests);
        self::assertSame('Jellyfin', $this->resolver->resolveSeason(30)?->sourceName);
        self::assertCount(3, $this->requests);
        self::assertNull($this->resolver->resolveSeason(30, 'servarr'));
        self::assertCount(3, $this->requests);
    }

    public function testSeasonCoordinatesUseEachFilesPrimaryEntryAndPreserveTheEpisodeProjection(): void
    {
        self::assertTrue($this->db->exec('INSERT INTO media_files (id, media_item_id) VALUES (1, 10), (2, 11), (3, 12), (4, 13)'));
        self::assertTrue($this->db->exec('INSERT INTO media_entry_items VALUES (10, 20, 1), (10, 21, 2), (11, 22, 1), (13, 23, 1)'));
        self::assertTrue($this->db->exec('INSERT INTO media_entries (id, media_volume_id, number) VALUES (20, 30, 5), (21, 31, 6), (22, 32, 1), (23, 30, NULL)'));
        self::assertTrue($this->db->exec('INSERT INTO media_volumes (id, number) VALUES (30, 2), (31, 3), (32, 0)'));
        $files = new MediaFileRepository($this->main, $this->logger, new SqliteRunnerFactory());
        $seasons = $files->findPrimarySeasonsByIds([1, 2, 3, 4, 999])->log($this->results, __METHOD__);
        self::assertTrue($seasons->isSuccess());
        self::assertSame([1 => ['season' => 2, 'volume_id' => 30], 2 => ['season' => 0, 'volume_id' => 32], 4 => ['season' => 2, 'volume_id' => 30]], $seasons->getValue());
        $episodes = $files->findPrimaryEpisodeNumbersByIds([1, 2, 3, 4])->log($this->results, __METHOD__);
        self::assertTrue($episodes->isSuccess());
        self::assertSame([1 => ['season' => 2, 'episode' => 5], 2 => ['season' => 0, 'episode' => 1]], $episodes->getValue());
    }

    public function testErrorsRetainTheSourceNameAndAMissDoesNotBecomeAnError(): void
    {
        $this->seedTitle();
        $this->link('plex', name: 'Offline theater');
        $this->link('jellyfin', 2);
        $this->response = static fn(string $url): array => str_contains($url, 'plex') ? self::http(0) : self::http(404);
        $diagnostics = new ArtworkFetchDiagnostics();
        self::assertNull($this->resolver->resolve(1, ArtworkKind::Poster, diagnostics: $diagnostics));
        self::assertSame(['Offline theater: Artwork request failed'], $diagnostics->errors);
    }

    /** @return iterable<string, array{string, string}> */
    public static function routeKinds(): iterable
    {
        yield 'clear logo' => ['clearlogo', 'clearLogo'];
        yield 'square' => ['square', 'squareArt'];
    }

    #[DataProvider('routeKinds')]
    public function testTheArtworkRouteAcceptsTheNewKinds(string $kind, string $route): void
    {
        $this->seedTitle();
        $this->link('plex', flags: 0);
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $controller = new MediaArtworkController(new CachedTitleArtwork($this->logger, $this->resolver, new ArtworkCacheStore($config, $this->logger)), new PosterFetchLane($this->root . '/poster-fetch.lock'));
        $response = $controller->proxy(new Request('GET', '/media/1/artwork', ['type' => $kind], [], [], ['id' => '1']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(base64_decode(self::PNG), $response->getBody());
        self::assertStringEndsWith('/' . $route, $this->requests[0]);
    }
}
