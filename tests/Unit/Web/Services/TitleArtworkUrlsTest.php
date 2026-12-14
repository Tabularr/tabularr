<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\PosterFetchLane;
use App\Library\Artwork\ArtworkFrom;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Models\ArtworkFlags;
use App\Library\Models\ArtworkKind;
use App\MetadataProvider\MetadataProviderImageKeys;
use App\Tasks\Batch\Models\BatchContext;
use App\Web\Controllers\MediaArtworkController;
use App\Web\Http\Request;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\TitleArtwork;
use App\Web\Services\TitleArtworkUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Artwork\ArtworkTest;

/**
 * The one authority for the address of a title's, a season's and an episode's image, held against
 * the artwork route that answers it. Every case ends in an address the route answers with an image,
 * or in no address and the empty frame, and never in an address that answers 404.
 *
 * The sources are real: the artwork walk, the cache, and the route, over HTTP answers each case
 * gives. Title 1 is a series with season 2 and its episode 3. TMDB holds its poster, its backdrop,
 * the season's poster and the episode's still, and TheTVDB its poster and its banner, wherever a
 * case has providers.
 */
final class TitleArtworkUrlsTest extends ArtworkTest
{
    /** The kinds a page asks for, by the key its address comes under. */
    private const array KINDS = ['poster' => 'poster', 'banner' => 'banner', 'fanart' => 'fanart', 'season' => 'poster', 'episode' => 'still'];

    /**
     * Where each case's image of each kind comes from, '' for none.
     *
     * @var array<string, array<string, string>>
     */
    private const array CASES = [
        'a media server only' => ['poster' => 'sources', 'banner' => 'sources', 'fanart' => 'sources', 'season' => 'sources', 'episode' => 'sources'],
        'Sonarr or Radarr only' => ['poster' => 'sources', 'banner' => 'sources', 'fanart' => 'sources', 'season' => '', 'episode' => ''],
        'Sonarr holding the title without that image' => ['poster' => 'sources', 'banner' => 'provider', 'fanart' => 'provider', 'season' => 'provider', 'episode' => 'provider'],
        'a connection that is off' => ['poster' => 'provider', 'banner' => 'provider', 'fanart' => 'provider', 'season' => 'provider', 'episode' => 'provider'],
        'a source that does not answer' => ['poster' => 'sources', 'banner' => 'sources', 'fanart' => 'sources', 'season' => 'sources', 'episode' => 'sources'],
        'providers only' => ['poster' => 'provider', 'banner' => 'provider', 'fanart' => 'provider', 'season' => 'provider', 'episode' => 'provider'],
        'a music title no provider covers' => ['poster' => '', 'banner' => '', 'fanart' => '', 'season' => '', 'episode' => ''],
        'none' => ['poster' => '', 'banner' => '', 'fanart' => '', 'season' => '', 'episode' => ''],
    ];

    private CachedTitleArtwork $artwork;

    private TitleArtworkUrls $urls;

    private MediaArtworkController $route;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'ALTER TABLE metadataprovider_titles ADD COLUMN episodes_fetched_at TEXT',
            'ALTER TABLE metadataprovider_titles ADD COLUMN service TEXT',
            'CREATE TABLE mediaserver_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER, remote_id TEXT, connection_id INTEGER, service TEXT, remote_library_id TEXT)',
            'CREATE TABLE metadataprovider_volumes (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, poster_path TEXT, joined INTEGER)',
            'CREATE TABLE metadataprovider_entries (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, episode_number INTEGER, provider_id TEXT, still_path TEXT, position INTEGER NOT NULL DEFAULT 1)',
            'CREATE TABLE metadataprovider_entry_matches (media_entry_id INTEGER, service TEXT, provider_id TEXT, joined INTEGER)',
            'INSERT INTO media_volumes (id, number, media_title_id) VALUES (20, 2, 1)',
            'INSERT INTO media_entries (id, media_volume_id, number, media_title_id) VALUES (30, 20, 3, 1)',
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $this->artwork = new CachedTitleArtwork($this->logger, $this->resolver, new ArtworkCacheStore($config, $this->logger));
        $this->urls = new TitleArtworkUrls(new ArtworkProxyUrlBuilder(), $this->facts, $this->sources, $this->providerSources, $this->artwork);
        $this->route = new MediaArtworkController($this->artwork, new PosterFetchLane($this->root . '/poster-fetch.lock'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function cases(): iterable
    {
        foreach (self::CASES as $case => $from) {
            foreach (array_keys(self::KINDS) as $kind) {
                yield $kind . ', ' . $case => [$kind, $case, $from[$kind]];
            }
        }
    }

    #[DataProvider('cases')]
    public function testEveryCaseEndsInAnImageOrInTheEmptyFrame(string $kind, string $case, string $from): void
    {
        $this->arrange($case);

        $artwork = $this->ask($kind);
        $url = $artwork->url(self::KINDS[$kind]);

        self::assertSame($from, $artwork->from(self::KINDS[$kind])->value, 'The source of the ' . $kind . ' when ' . $case . '.');
        if ($from === '') {
            self::assertSame('', $url);

            return;
        }
        self::assertSame(200, $this->answer($url), $url . ' answers an image.');
    }

    /**
     * Sonarr cannot prove a poster absent, so the first look gives the plain address, which the
     * route answers with the provider's poster. Once the cache records that Sonarr has none, the
     * page gives the provider's address, whose version names the provider's picture.
     */
    public function testASeriesSonarrHoldsWithoutAPosterShowsTheProvidersPoster(): void
    {
        $this->arrange('Sonarr holding the title without that image');

        self::assertSame('/media/1/artwork?type=poster', $this->urls->forTitle(1, [ArtworkKind::Poster])->url('poster'));
        self::assertSame(200, $this->answer('/media/1/artwork?type=poster'));

        $after = $this->urls->forTitle(1, [ArtworkKind::Poster]);
        self::assertSame('/media/1/artwork?type=poster&source=provider', $after->url('poster'));
        self::assertSame(ArtworkFrom::Provider, $after->from('poster'));
        $card = $this->urls->cardPosters([1])[1];
        self::assertStringStartsWith('/media/1/artwork?type=poster&source=provider&v=', $card['url']);
        self::assertTrue($card['held']);
        self::assertSame(200, $this->answer($card['url']));
    }

    /**
     * The route serves the provider's image for a plain address from the provider's own key and
     * never stores it under the title's plain key, so exporting artwork and a chat message's
     * poster, which read that key and the source walk, never get a provider's image.
     */
    public function testExportAndChatNeverGetTheProvidersImageTheRouteServed(): void
    {
        $this->arrange('providers only');
        self::assertSame(200, $this->answer('/media/1/artwork?type=poster'));
        self::assertSame(200, $this->answer('/media/1/artwork?type=poster&season=2'));

        $cache = $this->root . '/cache/artwork/';
        self::assertFileExists($cache . MetadataProviderImageKeys::TITLE_PREFIX . '1_poster.cache');
        self::assertFileDoesNotExist($cache . 'v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_poster.cache');
        self::assertFileDoesNotExist($cache . 'v' . CachedTitleArtwork::SOURCE_POLICY_VERSION . '_1_s2_poster.cache');
        self::assertNull($this->artwork->poster(1), "A chat message's poster is never the provider's.");

        $this->options->initialize(['export_season_posters' => true] + $this->options->all());
        $task = $this->task();
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        $video = $this->video();
        new \ReflectionMethod($task, 'beforeBatch')->invoke($task, new BatchContext([$video]));
        self::assertTrue($task->processItem($video)->isSuccess());
        self::assertSame([], glob($this->title . '/*.{jpg,png,webp}', GLOB_BRACE), 'An export writes no provider image.');

        // The same export writes Plex's poster, so the export above ran and found nothing to write.
        $this->link('plex', flags: ArtworkFlags::POSTER);
        $again = $this->task();
        self::assertTrue($again->prepareDiscovery()->isSuccess());
        new \ReflectionMethod($again, 'beforeBatch')->invoke($again, new BatchContext([$video]));
        self::assertTrue($again->processItem($video)->isSuccess());
        self::assertNotSame([], glob($this->title . '/poster.*'));
    }

    /** A page of a hundred titles reads its images in as many statements as a page of three. */
    public function testAListOfTitlesCostsAFixedNumberOfStatements(): void
    {
        $this->arrange('providers only');
        $this->link('plex', 1, ArtworkFlags::POSTER);
        for ($id = 2; $id <= 100; $id++) {
            self::assertTrue($this->db->exec("INSERT INTO media_titles VALUES ({$id}, '/library/{$id}', 'movie')"));
            self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES ({$id}, 5, '/p{$id}.jpg', '/b{$id}.jpg', NULL, 5, '2026-11-13 12:00:00', NULL, 'themoviedb')"));
            self::assertTrue($this->db->exec("INSERT INTO mediaserver_titles (media_title_id, remote_id, connection_id, service, remote_library_id, library_type, artwork_flags) VALUES ({$id}, '{$id}', 1, 'plex', '1', 'movie', " . ($id % 2 === 0 ? 0 : 7) . ')'));
        }
        $kinds = [ArtworkKind::Poster, ArtworkKind::Banner, ArtworkKind::Fanart];

        [, $three] = $this->db->countingStatements(fn(): array => $this->urls->forTitles([1, 2, 3], $kinds));
        [$hundred, $runs] = $this->db->countingStatements(fn(): array => $this->urls->forTitles(range(1, 100), $kinds));

        self::assertCount(100, $hundred);
        self::assertSame(array_sum($three), array_sum($runs), 'Statements: ' . json_encode($runs));
        self::assertSame('/media/2/artwork?type=poster&source=provider', $hundred[2]->url('poster'), 'Plex proves the poster absent.');
        self::assertSame('/media/3/artwork?type=poster', $hundred[3]->url('poster'));
    }

    public function testTheTvdbsBannerTakesTheBannerSlotAndEachKindTakesAnyProviderThatHoldsIt(): void
    {
        $this->arrange('providers only');

        self::assertSame([
            'poster' => '/media/1/artwork?type=poster&source=provider',
            'banner' => '/media/1/artwork?type=banner&source=provider',
            'fanart' => '/media/1/artwork?type=fanart&source=provider',
        ], $this->urls->forTitle(1, [ArtworkKind::Poster, ArtworkKind::Banner, ArtworkKind::Fanart])->urls);

        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, false, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        self::assertSame(
            ['poster' => '/media/1/artwork?type=poster&source=provider', 'fanart' => '', 'clearlogo' => ''],
            $this->urls->forTitle(1, [ArtworkKind::Poster, ArtworkKind::Fanart, ArtworkKind::ClearLogo])->urls,
            'TheTVDB still gives the poster, and no provider the backdrop or a clear logo.',
        );
    }

    public function testASeasonAndAnEpisodeTheMapDoesNotJoinHaveNoProviderImage(): void
    {
        $this->arrange('providers only');
        self::assertTrue($this->db->exec('UPDATE metadataprovider_volumes SET joined = 0'));
        self::assertTrue($this->db->exec('UPDATE metadataprovider_entry_matches SET joined = 0'));

        self::assertSame(['poster' => ''], $this->urls->forSeason(1, 2)->urls);
        self::assertSame(['still' => ''], $this->urls->forEpisode(1, 2, 3)->urls);
        self::assertSame(['poster' => ''], $this->urls->forSeason(1, 7)->urls, 'A season the title lacks gives nothing.');
    }

    public function testAnIdThatNamesNoTitleGivesNoAddress(): void
    {
        self::assertSame(['poster' => ''], $this->urls->forTitle(null, [ArtworkKind::Poster])->urls);
        self::assertSame([0 => '', 7 => ''], $this->urls->posters([0, 7]));
        self::assertSame([7 => ['url' => '', 'held' => false]], $this->urls->cardPosters([7]));
    }

    private function arrange(string $case): void
    {
        $this->seedTitle($case === 'a music title no provider covers' ? MediaKind::Music : MediaKind::Series);
        $withProviders = !in_array($case, ['Sonarr or Radarr only', 'a music title no provider covers', 'none'], true);
        if ($withProviders) {
            $this->seedProviders();
        }
        match ($case) {
            'a media server only', 'a connection that is off', 'a source that does not answer' => $this->linkPlex(),
            'Sonarr or Radarr only' => $this->link('sonarr'),
            'Sonarr holding the title without that image' => $this->link('sonarr', flags: 0),
            default => null,
        };
        if ($case === 'a connection that is off') {
            self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 1'));
            $this->connections['connection_1'] = new Connection('connection_1', '', 'plex', false, 'plex.test', 80, false, '', 'token', '');
        }
        $this->response = match ($case) {
            'a source that does not answer' => static fn(string $url): array => str_contains($url, 'plex.test') ? self::http(0) : self::http(200, base64_decode(self::PNG)),
            'Sonarr holding the title without that image' => static fn(string $url): array => str_contains($url, 'sonarr.test') ? self::http(404) : self::http(200, base64_decode(self::PNG)),
            default => null,
        };
    }

    /** Plex holds the title with every image, its season, and its episode. */
    private function linkPlex(): void
    {
        $this->link('plex', flags: ArtworkFlags::POSTER | ArtworkFlags::BANNER | ArtworkFlags::FANART);
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes (id, media_volume_id, remote_id, connection_id, service, remote_library_id) VALUES (1, 20, '70', 1, 'plex', '1')"));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_entries (id, media_entry_id, remote_id, connection_id, service, remote_library_id) VALUES (1, 30, '80', 1, 'plex', '1')"));
    }

    private function seedProviders(): void
    {
        $this->connections['tmdb'] = new Connection('tmdb', 'TMDB', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '');
        $this->connections['tvdb'] = new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'key', '');
        foreach ([
            "INSERT INTO connections (id, config_key, type) VALUES (5, 'tmdb', 'themoviedb'), (6, 'tvdb', 'thetvdb')",
            "INSERT INTO metadataprovider_titles VALUES (1, 5, '/poster.jpg', '/backdrop.jpg', NULL, 5, '2026-11-13 12:00:00', '2026-11-13 12:00:00', 'themoviedb'),"
                . " (1, 6, '/banners/posters/1.jpg', NULL, '/banners/graphical/1.jpg', 3, '2026-11-13 12:00:00', NULL, 'thetvdb')",
            "INSERT INTO metadataprovider_volumes VALUES (1, 5, 2, '/season2.jpg', 1)",
            "INSERT INTO metadataprovider_entries VALUES (1, 5, 2, 3, 'a', '/still3.jpg', 1)",
            "INSERT INTO metadataprovider_entry_matches VALUES (30, 'themoviedb', 'a', 1)",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    private function ask(string $kind): TitleArtwork
    {
        return match ($kind) {
            'season'  => $this->urls->forSeason(1, 2),
            'episode' => $this->urls->forEpisode(1, 2, 3),
            default   => $this->urls->forTitle(1, [ArtworkKind::from($kind)]),
        };
    }

    /** The status the artwork route answers an address with. */
    private function answer(string $url): int
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(1, preg_match('#^/media/(\d+)/artwork$#', $path, $id), $url);
        $strings = [];
        foreach ($query as $key => $value) {
            $strings[(string) $key] = is_string($value) ? $value : '';
        }

        return $this->route->proxy(new Request('GET', $path, $strings, [], [], ['id' => $id[1] ?? '']))->getStatusCode();
    }
}
