<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/** Each step of the episode order chain, first answer wins: a person, Sonarr, Plex, the NFO file, the library path, Aired. */
final class EpisodeOrderChainTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-13 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/anime/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testWithNoStepAnsweringTheOrderIsAired(): void
    {
        self::assertSame(['aired', 'default', 'aired'], $this->resolved());
    }

    public function testTheLibraryPathsOrderAnswersBeforeTheDefault(): void
    {
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute'));
    }

    /** A path's order can be told before it is saved, and Sonarr's still answers first. */
    public function testAnOrderStandsInForThePaths(): void
    {
        $chain = fn(): EpisodeOrderChain => new EpisodeOrderChain(
            new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            FixedLibraryRegistry::withPaths([new LibraryPath('/anime', 'series', 1, null, false, episodeOrder: 'absolute')]),
            new MetadataProviderTitlesRegistry([]),
            new EpisodeOrderRepository($this->main, $this->logger, $this->factory),
        );
        $order = static fn(EpisodeOrderChain $chain, ?string $order): ?string => ($chain->resolve('themoviedb', [1], libraryOrder: $order)->getValue()[1] ?? null)?->requestKey();

        self::assertSame(['absolute', 'dvd', 'aired'], [$order($chain(), null), $order($chain(), 'dvd'), $order($chain(), '')]);

        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, created_at, updated_at) VALUES (1, 1, 'sonarr', 'official', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame('aired', $order($chain(), 'dvd'));
    }

    /** The active group of the series' file says what its files are numbered in, where no manager and no server does. */
    public function testTheNfoFilesActiveGroupAnswersAfterTheMediaServerAndBeforeTheLibrary(): void
    {
        $this->nfo('dvd');
        self::assertSame(['dvd', 'nfo_file', 'dvd'], $this->resolved('absolute'));
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute', readsNfo: false), 'A path that reads no files takes none of them.');

        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, episode_order, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'aired', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(['aired', 'media_server', 'aired'], $this->resolved('absolute'));
        $this->exec('DELETE FROM mediaserver_titles');

        $this->exec('UPDATE nfo_titles SET is_winner = 0');
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute'), 'A file that speaks for nothing, as one Tabularr wrote.');
        $this->exec("UPDATE nfo_titles SET is_winner = 1, episode_group = 'display'");
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute'), 'A group that is none of the orders.');
        $this->exec("UPDATE nfo_titles SET episode_group = 'alternate'");
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute'), 'An alternate without a name.');
        $this->exec("UPDATE nfo_titles SET episode_group_name = 'Netflix'");
        self::assertSame(['alternate', 'nfo_file', 'alternate:Netflix'], $this->resolved('absolute'));
        self::assertSame('library', $this->chained('absolute')->fallback?->source->value, 'It names no provider, so one that offers no such order asks the rest of the chain.');
        $this->exec("UPDATE nfo_files SET deleted_at = 'n'");
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute'));
    }

    public function testAMediaServersOwnOrderAnswersBeforeTheLibrary(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, episode_order, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'dvd', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame(['dvd', 'media_server', 'dvd'], $this->resolved('absolute'));
    }

    /**
     * A series Plex holds in two sections takes its order from the item that wins the title,
     * the lowest section, as every other Plex field does, and not from the row written first.
     */
    public function testASeriesInTwoSectionsTakesTheOrderOfTheItemThatWinsIt(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, episode_order, created_at, updated_at) VALUES
            (1, 2, 'plex', '5', 'series', '174302', 'absolute', '" . self::NOW . "', '" . self::NOW . "'),
            (1, 2, 'plex', '4', 'series', '1291597', 'dvd', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame(['dvd', 'media_server', 'dvd'], $this->resolved());
    }

    public function testSonarrsOrderAnswersBeforeTheMediaServerWithItsAlternatesName(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, episode_order, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'dvd', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, episode_order_name, created_at, updated_at) VALUES (1, 1, 'sonarr', 'alternate', '2009 Series', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame(['alternate', 'media_manager', 'alternate:2009 Series'], $this->resolved('absolute'));
    }

    public function testAPersonsChoiceAnswersFirstAndClearingItHandsTheTitleBack(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, created_at, updated_at) VALUES (1, 1, 'sonarr', 'official', '" . self::NOW . "', '" . self::NOW . "')");
        $choices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
        self::assertTrue($choices->chooseOrder(1, 'themoviedb', new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'USA Blu-ray', 'g-usa'))->isSuccess());

        self::assertSame(['dvd', 'user', 'id:g-usa'], $this->resolved());

        self::assertTrue($choices->chooseOrder(1, 'themoviedb', null)->isSuccess());

        self::assertSame(['aired', 'media_manager', 'aired'], $this->resolved());
    }

    /**
     * A TMDB group a media server sets names TMDB's own arrangement by its id, so on TMDB it leads
     * Sonarr's order, which is TheTVDB's. On another provider the id means nothing.
     */
    public function testATmdbGroupLeadsTheMediaManagerOnTmdbAndIsSkippedOnAnotherProvider(): void
    {
        $this->serverOrder('alternate', 'The Movie Database (Seasons)', 'g-seasons');
        self::assertSame(['alternate', 'media_server', 'id:g-seasons'], $this->resolved('dvd'));
        self::assertSame(['dvd', 'library', 'dvd'], $this->resolved('dvd', ExternalIdScheme::Tvdb));

        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, created_at, updated_at) VALUES (1, 1, 'sonarr', 'official', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(['alternate', 'media_server', 'id:g-seasons'], $this->resolved());
        self::assertSame(['aired', 'media_manager', 'aired'], $this->resolved('', ExternalIdScheme::Tvdb));
        self::assertSame('media_manager', $this->chained()->fallback?->source->value, 'A group TMDB does not offer leaves Sonarr\'s order.');
    }

    /**
     * A Sonarr 5 behind a proxy that serves TMDB's data stores the TMDB episode group a series is
     * numbered by as its `seasonType`, by the group's id, which is none of Sonarr's own words. It
     * is not taken for one of TheTVDB's orders on either provider, so the steps after Sonarr answer.
     */
    public function testASonarrOrderNamedByATmdbGroupIdIsNotTakenForTheTvdbsOrder(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, episode_order_name, created_at, updated_at) VALUES (1, 1, 'sonarr', '5b11ba820e0a265abe001e2e', 'DVD Order', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertSame(['dvd', 'library', 'dvd'], $this->resolved('dvd', ExternalIdScheme::Tvdb));
        self::assertSame(['aired', 'default', 'aired'], $this->resolved('', ExternalIdScheme::Tvdb));
        self::assertSame(['aired', 'default', 'aired'], $this->resolved());
    }

    /** TheTVDB's named orders are found by their own name, which Plex puts in brackets after the provider's. */
    public function testANamedOrderOfAMediaServerIsAskedForByItsOwnName(): void
    {
        $this->serverOrder('alternate', 'TheTVDB (2009 Series)', null);

        self::assertSame(['alternate', 'media_server', 'alternate:2009 Series'], $this->resolved('absolute', ExternalIdScheme::Tvdb));
        self::assertSame(['absolute', 'library', 'absolute'], $this->resolved('absolute'), 'TMDB holds none of TheTVDB\'s named orders.');
    }

    /** An order Plex lists under no name stores its id as the name, which no provider offers. */
    public function testAnOrderNamedOnlyByItsIdIsNotAskedFor(): void
    {
        $this->serverOrder('alternate', 'tvdbNetflix', null);
        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = 'tvdbNetflix'");

        self::assertSame(['dvd', 'library', 'dvd'], $this->resolved('dvd', ExternalIdScheme::Tvdb));
    }

    /**
     * A source never moves a series to an order that has none of its files at their own episode
     * numbers. Plex set to TheTVDB's Absolute asks TMDB for its Absolute from Aired, which here holds
     * no file at its number, so the steps after Plex answer, while TheTVDB's own Absolute, which has
     * files at their numbers, still answers from Plex. An order not counted yet still answers.
     */
    public function testASourceDoesNotMoveTheSeriesToAnOrderWithNoFileAtItsNumber(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb')");
        $this->serverOrder('absolute', 'TheTVDB (Absolute)', null);
        self::assertSame(['absolute', 'media_server', 'absolute'], $this->resolved('dvd'), 'An order whose files were not counted yet answers.');

        $this->storedOrder('absolute', '', 'Absolute from Aired', same: 0, other: 12);
        self::assertSame(['dvd', 'library', 'dvd'], $this->resolved('dvd'));
        self::assertSame(['aired', 'default', 'aired'], $this->resolved());

        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 3, at_another = 9');
        self::assertSame(['absolute', 'media_server', 'absolute'], $this->resolved('dvd'), 'One file at its number is enough.');
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 0, at_another = 12');

        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, episode_order, created_at, updated_at) VALUES (1, 1, 'sonarr', 'absolute', '" . self::NOW . "', '" . self::NOW . "')");
        self::assertSame(['dvd', 'library', 'dvd'], $this->resolved('dvd'), 'Sonarr\'s Absolute holds none of the files either.');
        $this->exec('DELETE FROM mediamanager_titles');

        $this->exec('DELETE FROM mediaserver_titles');
        $this->serverOrder('alternate', 'The Movie Database (g-abs)', 'g-abs');
        $this->storedOrder('absolute', 'g-abs', 'Absolute Order', same: 0, other: 12);
        self::assertSame(['dvd', 'library', 'dvd'], $this->resolved('dvd'), 'A TMDB group a server names by its id is passed over too.');

        $choices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
        self::assertTrue($choices->chooseOrder(1, 'themoviedb', new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute Order', 'g-abs'))->isSuccess());
        self::assertSame(['absolute', 'user', 'id:g-abs'], $this->resolved('dvd'), 'A person\'s own choice is theirs.');
    }

    private function storedOrder(string $order, string $id, string $name, int $same, int $other): void
    {
        $this->exec("INSERT INTO metadataprovider_episode_orders (media_title_id, connection_id, service, episode_order, order_id, name, seasons_json, at_number, at_another, needs_review, without_match, fetched_at, created_at, updated_at, members_json)
            VALUES (1, 3, 'themoviedb', '{$order}', '{$id}', '{$name}', '{\"1\":12}', {$same}, {$other}, 0, 0, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "', '[]')");
    }

    private function serverOrder(string $order, string $name, ?string $group): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, episode_order, remote_episode_order_name, episode_order_group, created_at, updated_at)
            VALUES (1, 2, 'plex', '7', '{$order}', '{$name}', " . ($group === null ? 'NULL' : "'{$group}'") . ", '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return array{0: string, 1: string, 2: string} The order, its source and its request key. */
    private function resolved(string $libraryOrder = '', ExternalIdScheme $scheme = ExternalIdScheme::Tmdb, bool $readsNfo = true): array
    {
        $order = $this->chained($libraryOrder, $scheme, $readsNfo);

        return [$order->order->value, $order->source->value, $order->requestKey()];
    }

    private function nfo(string $group): void
    {
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, created_at, updated_at) VALUES (1, '/anime/Show/tvshow.nfo', 'series', 1, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, episode_group, created_at, updated_at) VALUES (1, 1, 1, '{$group}', 'n', 'n')");
    }

    private function chained(string $libraryOrder = '', ExternalIdScheme $scheme = ExternalIdScheme::Tmdb, bool $readsNfo = true): ResolvedEpisodeOrder
    {
        $titles = new FakeMetadataProviderTitles();
        $titles->scheme = $scheme;
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getEpisodeOrderForPath')->willReturn($libraryOrder);
        $libraries->method('getLibraries')->willReturn([new Library('lib', 'Lib', '', [new LibraryPath('/anime', 'series', 1, null, false, readNfo: $readsNfo)])]);
        $chain = new EpisodeOrderChain(
            new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            $libraries,
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $titles]),
            new EpisodeOrderRepository($this->main, $this->logger, $this->factory),
        );
        $result = $chain->resolve('themoviedb', [1]);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $order = $result->getValue()[1] ?? null;
        self::assertInstanceOf(ResolvedEpisodeOrder::class, $order);

        return $order;
    }
}
