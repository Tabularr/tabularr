<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\Artwork\ProviderArtworkSources;
use App\Library\Artwork\TitleSourceOrder;
use App\Library\Models\ArtworkFlags;
use App\Web\Services\ArtworkProxyUrlBuilder;
use App\Web\Services\TitleArtworkUrls;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The one choice of a title's, a season's and an episode's artwork URLs: the source walk
 * wherever a media manager or media server may hold the kind, the metadata provider's URL only
 * where every such source proves the kind absent, and nothing where no enabled provider holds it
 * either.
 */
final class TitleArtworkUrlsTest extends TestCase
{
    private SqliteConnection $db;

    private bool $tmdbEnabled = true;

    /** @var list<string> */
    private array $precedence = [TvdbModule::TYPE, TmdbModule::TYPE];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach ([
            'CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)',
            'CREATE TABLE metadataprovider_titles (media_title_id INTEGER, connection_id INTEGER, poster_path TEXT, backdrop_path TEXT, banner_path TEXT, artwork_flags INTEGER, fetched_at TEXT, episodes_fetched_at TEXT, service TEXT)',
            'CREATE TABLE metadataprovider_volumes (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, poster_path TEXT, joined INTEGER)',
            'CREATE TABLE metadataprovider_entries (media_title_id INTEGER, connection_id INTEGER, season_number INTEGER, episode_number INTEGER, provider_id TEXT, still_path TEXT, position INTEGER NOT NULL DEFAULT 1)',
            'CREATE TABLE metadataprovider_entry_matches (media_entry_id INTEGER, service TEXT, provider_id TEXT, joined INTEGER)',
            'CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER)',
            'CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER, media_volume_id INTEGER, number INTEGER, absolute_number INTEGER)',
            'CREATE TABLE mediaserver_volumes (id INTEGER PRIMARY KEY, media_volume_id INTEGER, remote_id TEXT, connection_id INTEGER)',
            'CREATE TABLE mediaserver_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER, remote_id TEXT, connection_id INTEGER)',
            "INSERT INTO connections (id, config_key, type, deleted_at) VALUES (5, 'tmdb', 'themoviedb', NULL), (6, 'tvdb', 'thetvdb', NULL), (7, 'plex', 'plex', NULL)",
            "INSERT INTO metadataprovider_titles VALUES (1, 5, '/poster.jpg', '/backdrop.jpg', NULL, 5, '2026-11-13 12:00:00', '2026-11-13 12:00:00', 'themoviedb'),"
                . " (2, 6, '/banners/posters/2.jpg', NULL, '/banners/graphical/2.jpg', 3, '2026-11-13 12:00:00', NULL, 'thetvdb')",
            'INSERT INTO media_volumes VALUES (20, 1, 2)',
            'INSERT INTO media_entries VALUES (30, 1, 20, 3, 13)',
            "INSERT INTO metadataprovider_volumes VALUES (1, 5, 2, '/season2.jpg', 1)",
            "INSERT INTO metadataprovider_entries VALUES (1, 5, 1, 13, 'a', '/still3.jpg', 1)",
            "INSERT INTO metadataprovider_entry_matches VALUES (30, 'themoviedb', 'a', 1)",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $sql);
        }
    }

    public function testATitleNoOtherSourceHoldsTakesTheProvidersImages(): void
    {
        $artwork = $this->urls()->forTitle(1, ['poster', 'banner', 'fanart'], false, null, []);

        self::assertSame([
            'poster' => '/media/1/artwork?type=poster&source=provider',
            'banner' => '',
            'fanart' => '/media/1/artwork?type=fanart&source=provider',
        ], $artwork->urls);
    }

    public function testTheTvdbsBannerTakesTheBannerSlot(): void
    {
        $artwork = $this->urls()->forTitle(2, ['poster', 'banner', 'fanart'], false, null, []);

        self::assertSame([
            'poster' => '/media/2/artwork?type=poster&source=provider',
            'banner' => '/media/2/artwork?type=banner&source=provider',
            'fanart' => '',
        ], $artwork->urls);
    }

    /** Each kind takes whichever enabled provider holds it, so two providers fill one title. */
    public function testEachKindTakesAnyEnabledProviderThatHoldsIt(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (1, 6, '/banners/posters/1.jpg', NULL, NULL, 1, '2026-11-13 12:00:00', NULL, 'thetvdb')"));

        self::assertSame(
            ['poster' => '/media/1/artwork?type=poster&source=provider', 'fanart' => '/media/1/artwork?type=fanart&source=provider'],
            $this->urls()->forTitle(1, ['poster', 'fanart'], false, null, [])->urls,
            'TheTVDB answers the poster and TMDB the backdrop.',
        );

        $this->tmdbEnabled = false;
        self::assertSame(
            ['poster' => '/media/1/artwork?type=poster&source=provider', 'fanart' => ''],
            $this->urls()->forTitle(1, ['poster', 'fanart'], false, null, [])->urls,
        );
    }

    public function testAKindAMediaServerMayHoldKeepsTheSourceWalk(): void
    {
        $artwork = $this->urls()->forTitle(1, ['poster', 'fanart'], false, null, [['present' => true, 'flags' => ArtworkFlags::POSTER]]);

        self::assertSame(['poster' => '/media/1/artwork?type=poster', 'fanart' => '/media/1/artwork?type=fanart&source=provider'], $artwork->urls);
    }

    /** Sonarr cannot prove a poster absent, so its title keeps the walk however the provider stands. */
    public function testAMediaManagersUnprovablePosterKeepsTheSourceWalk(): void
    {
        $artwork = $this->urls()->forTitle(1, ['poster'], true, 0, []);

        self::assertSame(['poster' => '/media/1/artwork?type=poster'], $artwork->urls);
    }

    public function testADisabledProviderGivesNothing(): void
    {
        $this->tmdbEnabled = false;

        $artwork = $this->urls()->forTitle(1, ['poster'], false, null, []);

        self::assertSame(['poster' => ''], $artwork->urls);
        self::assertSame(['poster' => ''], $this->urls()->forSeason(1, 2)->urls);
    }

    public function testNoTitleIdGivesNoUrl(): void
    {
        self::assertSame(['poster' => ''], $this->urls()->forTitle(null, ['poster'], false, null, [])->urls);
    }

    /** A season or an episode a media server holds keeps the media server's image. */
    public function testASeasonAndAnEpisodeAMediaServerHoldsKeepTheMediaServersImage(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes VALUES (1, 20, '70', 7)"));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_entries VALUES (1, 30, '80', 7)"));

        $season = $this->urls()->forSeason(1, 2);
        $episode = $this->urls()->forEpisode(1, 2, 3);

        self::assertSame(['poster' => '/media/1/artwork?type=poster&season=2'], $season->urls);
        self::assertSame(['still' => '/media/1/artwork?type=poster&season=2&episode=3'], $episode->urls);
    }

    /** A season or an episode that only a media server that is off holds takes the provider's image. */
    public function testASeasonAndAnEpisodeOfAMediaServerThatIsOffTakeTheProviders(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_volumes VALUES (1, 20, '70', 7)"));
        self::assertTrue($this->db->exec("INSERT INTO mediaserver_entries VALUES (1, 30, '80', 7)"));
        self::assertTrue($this->db->exec('UPDATE connections SET enabled = 0 WHERE id = 7'));

        self::assertSame(['poster' => '/media/1/artwork?type=poster&season=2&source=provider'], $this->urls()->forSeason(1, 2)->urls);
    }

    public function testASeasonAndAnEpisodeNoMediaServerHoldsTakeTheProviders(): void
    {
        $season = $this->urls()->forSeason(1, 2);
        $episode = $this->urls()->forEpisode(1, 2, 3);

        self::assertSame(['poster' => '/media/1/artwork?type=poster&season=2&source=provider'], $season->urls);
        self::assertSame(['still' => '/media/1/artwork?type=poster&season=2&episode=3&source=provider'], $episode->urls);
    }

    /** A season and an episode the episode map does not join have no provider image. */
    public function testASeasonAndAnEpisodeTheMapDoesNotJoinHaveNoProviderImage(): void
    {
        self::assertTrue($this->db->exec('UPDATE metadataprovider_volumes SET joined = 0'));
        self::assertTrue($this->db->exec('UPDATE metadataprovider_entry_matches SET joined = 0'));

        self::assertSame(['poster' => ''], $this->urls()->forSeason(1, 2)->urls);
        self::assertSame(['still' => ''], $this->urls()->forEpisode(1, 2, 3)->urls);
        self::assertSame(['poster' => ''], $this->urls()->forSeason(1, 7)->urls, 'A season the title lacks gives nothing.');
    }

    private function urls(): TitleArtworkUrls
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(fn(?string $key): ?Connection => match ($key) {
            'tmdb'  => new Connection('tmdb', 'TMDB', TmdbModule::TYPE, $this->tmdbEnabled, '', 443, true, '', 'aaaa.bbbb.cccc', ''),
            'tvdb'  => new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'key', ''),
            default => null,
        });
        $order = self::createStub(TitleSourceOrder::class);
        $order->method('of')->willReturnCallback(fn(): array => $this->precedence);
        $repository = new ArtworkSourceRepository($main, new SqliteRunnerFactory(), new SpyLogger());

        return new TitleArtworkUrls(new ArtworkProxyUrlBuilder(), $repository, new ProviderArtworkSources($repository, $registry, $order));
    }
}
