<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUp;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\EpisodeOrders\SameShowCheck;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Logging\SpyLogger;

/**
 * When Plex gives a series' item a new GUID of the same show and the year changes
 * too, a sync keeps the GUID, title, and year it held, because a move to another show of the same
 * title looks the same, so Set Episode Order refuses the series. A sync now reads Plex's list of the
 * order the item follows and writes the new GUID, title, and year where that list holds the episode
 * IDs of the series, as `EpisodeOrderPlanner::listsSeriesEpisodes()` tells it, and every
 * reader of the stored GUID then agrees that the item is still the series'.
 */
final class SameShowCheckTest extends EpisodeOrderDatabaseTest
{
    private const string OLD = 'plex://show/5d9c0874705e7a001e6d0001';

    private const string NEW = 'plex://show/5d9c0874705e7a001e6d0002';

    protected function setUp(): void
    {
        parent::setUp();
        // The last sync stored the show before, with the IDs Plex keeps under the new GUID too.
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::OLD . "', title = 'Some Show', year = 2018, tmdb_id = 4545 WHERE remote_id = '900'");
        $this->orders->guid = self::NEW;
        $this->orders->ids = ['tmdb' => '4545'];
        // The series has six episodes at TMDB, T1 to T6, and Tabularr knows the TMDB episode of
        // each of the four single-episode files, T1 to T4.
        foreach (range(1, 6) as $number) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, air_date, fetched_at, created_at, updated_at)
                VALUES (1, 0, 'themoviedb', 1, {$number}, 'T{$number}', 'Episode T{$number}', '2019-01-0{$number}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([1010 => 'T1', 1020 => 'T2', 2010 => 'T3', 2020 => 'T4'] as $entry => $id) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, proofs_json, created_at, updated_at)
                VALUES ({$entry}, 'themoviedb', 'sure', '{$id}', '[\"{$id}\"]', 1, '[\"Name\"]', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testANewGuidWhoseOrderListsTheKnownEpisodesIsWrittenAndTheSeriesIsSetAgain(): void
    {
        $this->listsTmdb(['T2', 'T1', 'T3', 'T4']);
        self::assertSame(self::OLD, $this->syncWrite(), 'The sync keeps the GUID before, as a move to another show of the same title would.');
        self::assertSucceeded($this->changes()->record(2, 'server-a', new ServerShow('900', self::OLD, 'Some Show', 2018, '1', 'Library 1', 'tmdbAiring', [], 'tmdbAiring', null, 4), 'tvdbDvd'));
        self::assertSucceeded($this->followUps()->owe(new OrderFollowUp(2, 1, 'server-a', self::OLD, 0, [], '', '')));

        self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'The list is the same show\'s, so the sync takes the new GUID.');

        self::assertSame([self::NEW, 'Some Show (US)', 2019], $this->stored());
        self::assertContains('inOrder 900 tmdbAiring', $this->orders->reads, 'The list read is that of the order the item follows.');
        self::assertNotNull(self::assertSucceeded($this->changes()->find(2, 'server-a', self::NEW)), 'Undo finds the change Tabularr made under the new GUID.');
        self::assertSame([self::NEW], array_map(static fn(OrderFollowUp $followUp): string => $followUp->guid, $this->allFollowUps()), 'A follow-up owed reads the show by its new GUID.');
        $target = self::assertSucceeded($this->targets()->targets($this->connection(), [1]))[0];
        self::assertInstanceOf(OrderTarget::class, $target);
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        self::assertTrue($this->planner()->shows($server, $target)->isSuccess(), 'Set Episode Order holds the item as the series again.');
    }

    /**
     * A sync stopped after it moved the changes, or after it moved the follow-ups too, leaves the row
     * on the GUID it held, so the series stays refused, Undo finds the change by the GUID Plex shows,
     * and the next sync moves what is left and writes the row.
     */
    public function testASyncStoppedBetweenTheStepsIsFinishedByTheNextSync(): void
    {
        foreach (['after the changes' => [self::NEW, self::OLD], 'after the follow-ups' => [self::NEW, self::NEW]] as $stop => [$change, $followUp]) {
            $this->exec('DELETE FROM mediaserver_order_changes');
            $this->exec('DELETE FROM runtime.mediaserver_order_follow_ups');
            $this->exec("UPDATE mediaserver_titles SET guid = '" . self::OLD . "', title = 'Some Show', year = 2018 WHERE remote_id = '900'");
            $this->listsTmdb(['T2', 'T1', 'T3', 'T4']);
            self::assertSucceeded($this->changes()->record(2, 'server-a', new ServerShow('900', $change, 'Some Show', 2018, '1', 'Library 1', 'tmdbAiring', [], 'tmdbAiring', null, 4), 'tvdbDvd'));
            self::assertSucceeded($this->followUps()->owe(new OrderFollowUp(2, 1, 'server-a', $followUp, 0, [], '', '')));
            $this->syncWrite();
            self::assertNotNull(self::assertSucceeded($this->changes()->find(2, 'server-a', self::NEW)), "Stopped {$stop}, Undo finds the change by the GUID Plex shows.");
            $this->assertRefused(checked: false);

            self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), "Stopped {$stop}, the next sync settles the GUID.");

            self::assertSame([self::NEW, 'Some Show (US)', 2019], $this->stored(), "Stopped {$stop}.");
            self::assertSame([self::NEW], array_map(static fn(OrderFollowUp $owed): string => $owed->guid, $this->allFollowUps()), "Stopped {$stop}, the follow-up reads the new GUID.");
            self::assertSame(0, (int) $this->main->getDb()->querySingle("SELECT COUNT(*) FROM mediaserver_order_changes WHERE guid = '" . self::OLD . "'"), "Stopped {$stop}, no change keeps the old GUID.");
        }
    }

    public function testANewGuidWhoseOrderListsOtherEpisodesStaysRefused(): void
    {
        $this->listsTmdb(['X1', 'X2', 'X3', 'X4']);
        $this->syncWrite();

        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'The list is another show\'s.');

        self::assertSame([self::OLD, 'Some Show', 2018], $this->stored());
        $this->assertRefused();
    }

    public function testAShortListOfTheSameShowIsTheSameShowThoughNoFileHoldsItsEpisodes(): void
    {
        // An order that lists only some seasons, as a DVD order can, lists none of the files' episodes.
        $this->listsTmdb(['T5', 'T6']);
        $this->syncWrite();

        self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'The list holds episodes of the series, so it is the same show.');

        self::assertSame([self::NEW, 'Some Show (US)', 2019], $this->stored());
    }

    public function testFewerThanThreeEpisodesOfTheSeriesTellNothingSoPlexIsAskedNothing(): void
    {
        $this->exec("DELETE FROM metadataprovider_entries WHERE media_title_id = 1 AND provider_id NOT IN ('T1', 'T2')");
        $this->listsTmdb(['T1', 'T2', 'T3', 'T4']);
        $this->syncWrite();

        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'Two episodes of the series are too few to tell.');

        self::assertSame([], $this->orders->reads, 'A list that could tell nothing is not read.');
        self::assertSame([self::OLD, 'Some Show', 2018], $this->stored());
        $this->assertRefused(checked: false, tells: false);
    }

    public function testAListPlexCannotGiveKeepsTheGuidAndSaysWhy(): void
    {
        $this->orders->lists = [];
        $this->syncWrite();
        $spy = new SpyLogger();

        self::assertFalse($this->check($spy)->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));

        self::assertSame([self::OLD, 'Some Show', 2018], $this->stored());
        $lines = array_map(static fn(array $entry): string => $entry['level']->name . ' ' . (is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message']), $spy->entries);
        $line = 'Tabularr could not tell whether Plex gave "Some Show (US)" a new GUID of the same show, so it keeps the GUID it held and asks again at the next sync: Plex\'s metadata service lists no episodes of this series in the order.';
        self::assertContains('Warning ' . $line, $lines, 'A failed check is a warning, so the Events page names it (544 6).');

        $again = new SpyLogger();
        self::assertFalse($this->check($again)->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
        $lines = array_map(static fn(array $entry): string => $entry['level']->name . ' ' . (is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message']), $again->entries);
        self::assertContains('Info ' . $line, $lines, 'The next sync asks again, and the same failure is a warning once.');
        self::assertSame(['shows', 'shows'], array_values(array_filter($this->orders->reads, static fn(string $read): bool => $read === 'shows')), 'A failed check is no answer, so every sync asks again.');
    }

    /**
     * 544 5 SAME-SHOW-SYNC-COST: a series held back because it really moved to another show had Plex's
     * list read again on every Get Latest, about 0.2 s of Plex's metadata service each. A sync keeps
     * that the GUID names another show with the GUID and IDs it checked, and a later sync reads the
     * list again only once Plex gives the item another GUID or other IDs.
     */
    public function testAGuidFoundToNameAnotherShowIsNotReadAgainUntilPlexChangesItsGuidOrIds(): void
    {
        $this->listsTmdb(['X1', 'X2', 'X3', 'X4']);
        $this->syncWrite();
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
        self::assertContains('inOrder 900 tmdbAiring', $this->orders->reads);

        $this->orders->reads = [];
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
        self::assertSame([], $this->orders->reads, 'The next sync asks Plex nothing, because Plex changed nothing.');

        $this->orders->guid = 'plex://show/5d9c0874705e7a001e6d0003';
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, ['guid' => 'plex://show/5d9c0874705e7a001e6d0003'] + $this->incoming(), self::NOW));
        self::assertContains('inOrder 900 tmdbAiring', $this->orders->reads, 'Another GUID is checked again.');

        $this->orders->reads = [];
        $this->listsTmdb(['T1', 'T2', 'T3', 'T4']);
        self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, ['guid' => 'plex://show/5d9c0874705e7a001e6d0003', 'tmdb_id' => 4546] + $this->incoming(), self::NOW), 'Other IDs are checked again, and this time the list is the series\'.');
        self::assertSame(0, (int) $this->main->getDb()->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_same_show_checks'), 'A GUID taken leaves nothing kept.');
    }

    /**
     * The answer rests on the episode IDs Tabularr keeps of the series too, so a sync reads the list
     * again once they change, as after a person matched the series to the right show at TMDB, and
     * once the answer is old, because Plex's list can change while the GUID and the IDs stay.
     */
    public function testAnOldAnswerOrOtherEpisodesOfTheSeriesAreCheckedAgain(): void
    {
        $this->listsTmdb(['X1', 'X2', 'X3', 'X4']);
        $this->syncWrite();
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
        $this->exec("UPDATE metadataprovider_entries SET provider_id = 'X1' WHERE provider_id = 'T1'");
        self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'The series now holds an episode of the list.');

        $this->exec("UPDATE metadataprovider_entries SET provider_id = 'T1' WHERE provider_id = 'X1'");
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::OLD . "', title = 'Some Show', year = 2018 WHERE remote_id = '900'");
        $this->syncWrite();
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
        $this->listsTmdb(['T1', 'T2', 'T3', 'T4']);
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'The answer is new, so the list is not read.');
        $this->exec("UPDATE runtime.mediaserver_same_show_checks SET checked_at = datetime('now', '-8 days')");
        self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW), 'An answer over a week old is checked again.');
    }

    /** The dialog promises that the next sync takes a new ID of the same show, so no kept answer stands in its way. */
    public function testTheNextSyncTakesAGuidTheDialogFoundToBeTheSameShow(): void
    {
        $this->listsTmdb(['X1', 'X2', 'X3', 'X4']);
        $this->syncWrite();
        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
        $target = self::assertSucceeded($this->targets()->targets($this->connection(), [1]))[0];
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);

        $this->listsTmdb(['T1', 'T2', 'T3', 'T4']);
        $shows = self::assertSucceeded($server->orders->shows($server->connection, $server->baseUrl, $target->remoteIds));
        self::assertStringContainsString('The next sync of Plex takes the new ID', (string) $this->check()->dialogSentence(2, $server, $target, $shows));

        self::assertTrue($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));
    }

    /**
     * 544 6 FAILED-SAME-SHOW-READ-SAYS-MOVED-AWAY: where the row holds a GUID a sync held back, the Set
     * dialog said the series moved to another show even where the sync could not check. The dialog
     * reads Plex's list itself, by the same test, and says which it is, and it writes nothing.
     */
    public function testTheDialogSaysWhatTheListOfAHeldBackGuidTells(): void
    {
        $this->syncWrite();
        $target = self::assertSucceeded($this->targets()->targets($this->connection(), [1]))[0];
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $shows = self::assertSucceeded($server->orders->shows($server->connection, $server->baseUrl, $target->remoteIds));

        $this->listsTmdb(['X1', 'X2', 'X3', 'X4']);
        self::assertSame('Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.', $this->check()->dialogSentence(2, $server, $target, $shows));
        $this->listsTmdb(['T5', 'T6']);
        self::assertSame('Plex gave this series a new ID of the same show. The next sync of Plex takes the new ID, and then the order can be set.', $this->check()->dialogSentence(2, $server, $target, $shows));
        $this->orders->lists = [];
        self::assertSame('Plex shows this series under a new ID, and Tabularr could not check whether it is still the same show: Plex\'s metadata service lists no episodes of this series in the order.', $this->check()->dialogSentence(2, $server, $target, $shows));

        self::assertSame([self::OLD, 'Some Show', 2018], $this->stored(), 'The dialog writes nothing.');
        self::assertSame(0, (int) $this->main->getDb()->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_same_show_checks'), 'The dialog keeps no answer.');
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NEW . "' WHERE remote_id = '900'");
        $target = self::assertSucceeded($this->targets()->targets($this->connection(), [1]))[0];
        self::assertNull($this->check()->dialogSentence(2, $server, $target, $shows), 'A series Tabularr holds under the GUID Plex shows says what it said before.');
    }

    public function testAWriteThatKeptNothingReadsNoList(): void
    {
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NEW . "' WHERE remote_id = '900'");

        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));

        self::assertSame([], $this->orders->reads, 'A GUID the sync wrote needs no list, so Plex is asked nothing.');
    }

    public function testAServerThatNumbersEpisodesByFileHasNoGuidToSettle(): void
    {
        $this->orders->numbersByFile = true;
        $this->syncWrite();

        self::assertFalse($this->check()->settle($this->connection(), 2, 'http://plex:32400', 1, $this->incoming(), self::NOW));

        self::assertSame([], $this->orders->reads);
    }

    /**
     * What a sync of Plex writes for the item now: the new GUID, a title and a year Plex changed with
     * it, and the IDs Plex kept.
     *
     * @return array{remote_id: string, guid: string, slug: string, title: string, title_sort: string, original_title: null, year: int, tmdb_id: int}
     */
    private function incoming(): array
    {
        return ['remote_id' => '900', 'guid' => self::NEW, 'slug' => 'some-show-us', 'title' => 'Some Show (US)', 'title_sort' => 'Some Show (US)', 'original_title' => null, 'year' => 2019, 'tmdb_id' => 4545];
    }

    /** Writes the incoming item as a sync does, and answers the GUID the row keeps. */
    private function syncWrite(): string
    {
        self::assertSucceeded($this->titleRows()->upsertTitle(2, MediaServerService::from('plex'), 1, $this->incoming(), self::NOW));

        return $this->stored()[0];
    }

    /** @param list<string> $ids The TMDB episode ID at each number of the order the item follows. */
    private function listsTmdb(array $ids): void
    {
        $this->orders->lists = ['tmdbAiring' => []];
        foreach ($ids as $index => $id) {
            $guid = 'plex://episode/' . $id;
            $this->orders->lists['tmdbAiring'][sprintf('S01E%02d', $index + 1)] = $guid;
            $this->orders->listed[$guid] = ['date' => '', 'ids' => ['tmdb' => [$id]]];
        }
    }

    private const string TOO_FEW = 'Plex shows this series under a new ID, and Tabularr could not check whether it is still the same show, because it knows the episode IDs of too few episodes of the series. Look at the series in Plex to see which show it is.';

    /**
     * @param bool $checked Whether a sync read the list of the new GUID and found another show, so the refusal says so and not only that the ID is new.
     * @param bool $tells Whether Tabularr knows enough episodes of the series for a sync to check the GUID.
     */
    private function assertRefused(bool $checked = true, bool $tells = true): void
    {
        $target = self::assertSucceeded($this->targets()->targets($this->connection(), [1]))[0];
        self::assertInstanceOf(OrderTarget::class, $target);
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);
        $shows = $this->planner()->shows($server, $target);
        self::assertFailed($shows);
        self::assertSame($checked
            ? 'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.'
            : ($tells ? 'Plex shows this series under a new ID. The next sync of Plex checks whether it is still the same show.' : self::TOO_FEW), $shows->getMessage());
    }

    /** @return list<OrderFollowUp> */
    private function allFollowUps(): array
    {
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET next_read_at = '2000-01-01 00:00:00'");

        return self::assertSucceeded($this->followUps()->due(2));
    }

    /** @return array{string, string, int} */
    private function stored(): array
    {
        $row = $this->main->getDb()->querySingle("SELECT guid, title, year FROM mediaserver_titles WHERE remote_id = '900'", true);
        self::assertIsArray($row);

        return [\App\Core\Utils\RowCast::string($row['guid'] ?? null), \App\Core\Utils\RowCast::string($row['title'] ?? null), \App\Core\Utils\RowCast::int($row['year'] ?? null)];
    }

    private function titleRows(): MediaServerTitleRepository
    {
        return new MediaServerTitleRepository($this->main, $this->factory, $this->logger);
    }

    private function check(?SpyLogger $spy = null): SameShowCheck
    {
        return $this->sameShow(new ResultHandler($spy ?? $this->logger));
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        $tmdb = self::createStub(MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }
}
