<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Database\TitleSearch;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\PersonDecision;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Hiding a title from Metadata Matches over a real schema: it is per provider type, leaves every
 * other decision as it was, survives a cleared decision, and only Unhide ends it.
 */
final class MetadataProviderTitleChoiceRepositoryTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Heat', '/movies/Heat (1995)', 'movie', 'now', 'now'),
            (2, 'Dark', '/tv/Dark', 'series', 'now', 'now')");
    }

    public function testHidingIsPerProviderAndKeepsTheOtherDecisions(): void
    {
        $choices = $this->repository();
        self::assertTrue($choices->markNotOnProvider(1, 'thetvdb', 'Heat (1995)')->isSuccess());

        self::assertTrue($choices->setHidden(1, 'thetvdb', true)->isSuccess());
        self::assertTrue($choices->setHidden(2, 'thetvdb', true)->isSuccess());

        self::assertSame([1, 2], $choices->hiddenIds('thetvdb', [1, 2])->getValue());
        self::assertSame([], $choices->hiddenIds('themoviedb', [1, 2])->getValue());
        self::assertSame([1 => 'Heat (1995)'], $choices->notOnProvider('thetvdb', [1, 2])->getValue());
    }

    public function testAClearedDecisionKeepsTheTitleHiddenUntilItIsUnhidden(): void
    {
        $choices = $this->repository();
        self::assertTrue($choices->confirm(2, 'thetvdb', '334824')->isSuccess());
        self::assertTrue($choices->setHidden(2, 'thetvdb', true)->isSuccess());

        self::assertTrue($choices->clearMatch(2, 'thetvdb')->isSuccess());
        self::assertSame([2], $choices->hiddenIds('thetvdb', [2])->getValue());

        self::assertTrue($choices->setHidden(2, 'thetvdb', false)->isSuccess());
        self::assertSame([], $choices->hiddenIds('thetvdb', [2])->getValue());
    }

    public function testUnhidingATitleWithNoChoicesWritesNothing(): void
    {
        self::assertTrue($this->repository()->setHidden(1, 'themoviedb', false)->isSuccess());

        self::assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM metadataprovider_title_choices'));
    }

    /**
     * Set by You lists every match a person confirmed and every Not on they chose, for the
     * providers asked about, newest first, with the record's name where Tabularr fetched it. An
     * episode order or a Hide alone is no decision of a match, and a cleared decision leaves.
     */
    public function testTheDecisionsOfAPersonAreListedNewestFirstAndCounted(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (3, 'שעת נעילה', '/tv/Neilah', 'series', 'now', 'now'),
            (4, 'Ozark', '/tv/Ozark', 'series', 'now', 'now')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'tmdb-1', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at)
            VALUES (1, 7, 'themoviedb', '949', 'user', 'Heat', 'now', 'now', 'now')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (1, 'themoviedb', '949', '2026-12-01 10:00:00')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (2, 'thetvdb', '2026-12-03 09:00:00', 'Dark')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (3, 'thetvdb', '123', '2026-12-02 08:00:00')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_order, hidden_at) VALUES (4, 'themoviedb', 'aired', '2026-12-04 00:00:00')");
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (4, 'themoviedb_off', '5', '2026-12-05 00:00:00')");
        $choices = $this->repository();
        $both = ['themoviedb', 'thetvdb'];
        $kinds = [MediaKind::Movie, MediaKind::Series];

        $page = $choices->decisionsPage($both, $kinds, 10, 0)->getValue();

        self::assertSame([[2, 'thetvdb', '', true, '2026-12-03 09:00:00', ''], [3, 'thetvdb', '123', false, '2026-12-02 08:00:00', ''], [1, 'themoviedb', '949', false, '2026-12-01 10:00:00', 'Heat']], array_map(
            static fn(PersonDecision $decision): array => [$decision->titleId, $decision->service, $decision->providerId, $decision->notOn, $decision->decidedAt, $decision->recordName],
            $page,
        ));
        self::assertSame(['Dark', 'שעת נעילה', 'Heat'], array_map(static fn(PersonDecision $decision): string => $decision->title, $page));
        self::assertSame(3, $choices->decisionsCount($both, $kinds)->getValue());
        self::assertSame(2, $choices->decisionsCount($both, [MediaKind::Series])->getValue());
        self::assertSame(1, $choices->decisionsCount(['themoviedb'], $kinds)->getValue());
        self::assertSame([3], array_map(static fn(PersonDecision $decision): int => $decision->titleId, $choices->decisionsPage($both, $kinds, 1, 1)->getValue()), 'A page starts at its offset.');
        self::assertSame(1, $choices->decisionsCount($both, $kinds, TitleSearch::of('heat'))->getValue());

        self::assertTrue($choices->clearMatch(3, 'thetvdb')->isSuccess());
        self::assertSame(2, $choices->decisionsCount($both, $kinds)->getValue(), 'A cleared decision leaves the list.');
        self::assertSame(0, $choices->decisionsCount([], $kinds)->getValue());
    }

    /**
     * Set in Tabularr of Episode Matching lists each series whose episode order a person set in
     * Tabularr on one provider, newest first, with the order's name and when it was set, and a
     * series whose choice was cleared leaves it.
     */
    public function testTheOrdersAPersonSetAreListedNewestFirstAndCounted(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (4, 'Ozark', '/tv/Ozark', 'series', 'now', 'now')");
        $choices = $this->repository();
        self::assertTrue($choices->chooseOrder(2, 'themoviedb', new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Seasons', '62e3'))->isSuccess());
        self::assertTrue($choices->chooseOrder(4, 'themoviedb', new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, ''))->isSuccess());
        self::assertTrue($choices->chooseOrder(4, 'thetvdb', new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, ''))->isSuccess());
        $this->exec("UPDATE metadataprovider_title_choices SET episode_order_chosen_at = '2026-12-01 10:00:00' WHERE media_title_id = 2");
        $this->exec("UPDATE metadataprovider_title_choices SET episode_order_chosen_at = '2026-12-02 10:00:00' WHERE media_title_id = 4");

        $page = $choices->chosenOrdersPage(['themoviedb'], 10, 0)->getValue();

        self::assertSame([[4, 'Ozark', 'aired', '', '', '2026-12-02 10:00:00'], [2, 'Dark', 'alternate', '62e3', 'Seasons', '2026-12-01 10:00:00']], array_map(
            static fn(PersonOrderChoice $choice): array => [$choice->titleId, $choice->title, $choice->order->value, $choice->groupId, $choice->name, $choice->chosenAt],
            $page,
        ));
        self::assertSame(2, $choices->chosenOrdersCount(['themoviedb'])->getValue());
        self::assertSame(1, $choices->chosenOrdersCount(['themoviedb'], TitleSearch::of('dark'))->getValue());
        self::assertSame([2], array_map(static fn(PersonOrderChoice $choice): int => $choice->titleId, $choices->chosenOrdersPage(['themoviedb'], 1, 1)->getValue()), 'A page starts at its offset.');

        self::assertSame([4, 4, 2], array_map(static fn(PersonOrderChoice $choice): int => $choice->titleId, $choices->chosenOrdersPage(['themoviedb', 'thetvdb'], 10, 0)->getValue()), 'TheTVDB\'s orders a person set are listed beside TMDB\'s.');
        self::assertSame(3, $choices->chosenOrdersCount(['themoviedb', 'thetvdb'])->getValue());

        self::assertTrue($choices->chooseOrder(4, 'themoviedb', null)->isSuccess());
        self::assertSame(1, $choices->chosenOrdersCount(['themoviedb'])->getValue(), 'A cleared choice leaves the list.');
    }

    /**
     * OWNER-ORDER-MARKS-LAG-SET: Set by You says while Tabularr fetches the episodes of an order a
     * person set, and why the fetch failed when it did after the order was set, from the provider's
     * row the episodes are stored in.
     */
    public function testAnOrderAPersonSetSaysWhileItsEpisodesAreFetchedAndWhyTheFetchFailed(): void
    {
        $choices = $this->repository();
        self::assertTrue($choices->chooseOrder(2, 'themoviedb', new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Seasons', '62e3'))->isSuccess());
        $this->exec("UPDATE metadataprovider_title_choices SET episode_order_chosen_at = '2026-12-01 10:00:00'");
        $state = static fn(): array => array_map(static fn(PersonOrderChoice $choice): array => [$choice->fetchState(), $choice->failure], $choices->chosenOrdersPage(['themoviedb'], 10, 0)->getValue());

        self::assertSame([[PersonOrderChoice::FETCHING, '']], $state(), 'No episodes are stored for the series yet.');

        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'tmdb-1', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, episodes_fetched_at, episode_order, episode_order_request, created_at, updated_at)
            VALUES (2, 7, 'themoviedb', '70523', 'source_id', 'Dark', 'now', '2026-11-30 10:00:00', 'aired', 'aired', '2026-11-30 10:00:00', '2026-11-30 10:00:00')");
        self::assertSame([[PersonOrderChoice::FETCHING, '']], $state(), 'The episodes are stored in the order from before.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = NULL, episode_order_request = NULL, episodes_fetched_at = NULL, episodes_failure = 'TMDB did not answer.', updated_at = '2026-12-01 10:01:00'");
        self::assertSame([[PersonOrderChoice::FAILED, 'TMDB did not answer.']], $state());

        $this->exec("UPDATE metadataprovider_title_choices SET episode_order_chosen_at = '2026-12-01 10:02:00'");
        self::assertSame([[PersonOrderChoice::FETCHING, 'TMDB did not answer.']], $state(), 'An order set again after the failure waits for its own fetch.');

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'alternate', episode_order_request = 'id:62e3', episodes_fetched_at = '2026-12-01 10:03:00', episodes_failure = NULL");
        self::assertSame([['', '']], $state());
    }

    private function repository(): MetadataProviderTitleChoiceRepository
    {
        return new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
    }
}
