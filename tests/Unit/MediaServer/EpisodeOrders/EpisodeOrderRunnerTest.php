<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionChange;
use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\EpisodeOrders\OrderRequest;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\OrderRunReport;
use App\MediaServer\EpisodeOrders\OrderServer;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchState;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\FakePlexmatchReader;
use Tests\Support\FakeShowOrders;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Setting, pinning, and undoing an order against the real schema and a media server in memory. */
final class EpisodeOrderRunnerTest extends EpisodeOrderDatabaseTest
{
    use CreatesTemporaryDirectories;

    public function testOnlyAnOrderTheShowOffersIsSent(): void
    {
        $report = $this->setOrder('order:nonsense');

        self::assertSame([], $this->orders->asked);
        self::assertSame(['Some Show' => 'Plex no longer lists this order.'], $report->left);
        self::assertSame(0, $this->changes()->count()->getValue());
    }

    public function testAnOrderIsReadAgainRightBeforeItIsSet(): void
    {
        // The show stops offering the order while the watch history is saved.
        $this->server->onRead = function (): void {
            $this->orders->offered = [];
        };

        $report = $this->setOrder('order:tvdbDvd', save: true);

        self::assertSame([], $this->orders->asked);
        self::assertSame(['Some Show' => 'Plex no longer lists this order.'], $report->left);
    }

    /**
     * The dialog keeps what it read, and a kept read can be older than what Plex holds now. The run
     * reads the series from Plex itself, so what it sets, what it refuses, and the order it records as
     * the one before come from Plex now and never from the kept read, and a series it sets loses its
     * kept read, which no longer holds.
     */
    public function testAStaleKeptReadOfTheDialogNeverDecidesWhatIsWritten(): void
    {
        $review = self::createStub(\App\Web\Services\EpisodeOrderReview::class);
        $review->method('linesFor')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $dialog = $this->preview($review);
        $plex = $dialog->connection('plex-1');
        self::assertNotNull($plex);
        $kept = $dialog->read($plex, 1, self::wish('order:tvdbDvd'))->getValue();
        self::assertTrue($kept->canBeSet(), 'The dialog read says the order can be set.');
        $keptRows = $this->rows('SELECT read_at, fingerprint FROM runtime.mediaserver_order_reads');

        // Someone else sets an order in Plex, and Plex stops offering TheTVDB's DVD order.
        $this->orders->order = 'tvdbAiring';
        $this->orders->offered = [new \App\MediaServer\EpisodeOrders\ShowOrder('tmdbAiring', 'The Movie Database (Aired)'), new \App\MediaServer\EpisodeOrders\ShowOrder('tvdbAiring', 'TheTVDB (Aired)')];
        self::assertTrue($dialog->read($plex, 1, self::wish('order:tvdbDvd'))->getValue()->canBeSet(), 'The kept read still says so.');

        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame([], $this->orders->asked, 'Nothing is set that Plex no longer lists.');
        self::assertSame(['Some Show' => 'Plex no longer lists this order.'], $report->left);
        self::assertSame($keptRows, $this->rows('SELECT read_at, fingerprint FROM runtime.mediaserver_order_reads'), 'A run that sets nothing neither reads nor writes the kept read.');

        $this->orders->offered[] = new \App\MediaServer\EpisodeOrders\ShowOrder('tvdbDvd', 'TheTVDB (DVD)');
        $this->setOrder('order:tvdbDvd');

        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertSame('tvdbAiring', $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->orderBefore, 'The order before is the one Plex followed, not the kept one.');
        self::assertSame([], $this->rows('SELECT read_at, fingerprint FROM runtime.mediaserver_order_reads'), 'A run that sets the order forgets the kept read, which no longer holds.');
    }

    public function testAnOrderThatMeansAnotherOneByThenIsNotSet(): void
    {
        // A pin saves the watch history of a series in a second library alone.
        $this->orders->libraryOrders = ['1' => 'tvdbAiring', '2' => 'tvdbAiring'];
        $this->orders->items = ['900' => '1', '901' => '2'];
        $this->orders->shown['901'] = [$this->shows('7101', 1, 2, 'plex://b', 'other.mkv')];
        // The libraries' default changes while the watch history is saved.
        $this->server->onRead = function (): void {
            $this->orders->libraryOrders = ['1' => 'tvdbDvd', '2' => 'tvdbDvd'];
        };

        $report = $this->setOrder('pin', save: true);

        self::assertSame([], $this->orders->asked);
        self::assertSame(['Some Show' => 'The series changed in Plex while the run was going on.'], $report->left);
    }

    /**
     * 519 4: a person matched the Plex item of the series to another show between the last read
     * and Set Order, which gives the item another GUID, so the run sets nothing on it. Plex gives the
     * same show a new GUID too, so the run says only that the ID is new, as the series' card does,
     * and keeps no change under the other show, where no Undo of this series would find it.
     */
    public function testAnItemMatchedToAnotherShowSinceTheLastReadIsLeftAndKeepsNoChange(): void
    {
        $this->knowsEnoughEpisodes();
        $this->orders->guid = 'plex://show/aaaa0874705e7a001e6ddd99';

        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame([], $this->orders->asked);
        self::assertSame(['Some Show' => 'Plex shows this series under a new ID. The next sync of Plex checks whether it is still the same show.'], $report->left);
        self::assertNull($this->changes()->find(2, 'server-a', $this->orders->guid)->getValue());
    }

    /**
     * 519 4: IDs of TMDB or TheTVDB that the item holds now and that all differ from the ones the
     * last read stored say the item was matched to another show, and one that agrees keeps it, as
     * when a provider merged the series' ID into another one of the same show.
     */
    public function testTheItemsIdsTellWhetherItStillBelongsToTheSeries(): void
    {
        $this->exec("UPDATE mediaserver_titles SET tmdb_id = 10, tvdb_id = 20 WHERE remote_id = '900'");
        $this->orders->ids = ['tmdb' => '11', 'tvdb' => '21'];

        self::assertSame(['Some Show' => 'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.'], $this->setOrder('order:tvdbDvd')->left);
        self::assertSame([], $this->orders->asked);

        $this->orders->ids = ['tmdb' => '11', 'tvdb' => '20'];
        self::assertSame(['Some Show'], $this->setOrder('order:tvdbDvd')->set);
        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
    }

    /**
     * 527 1, found on the lab: Plex 1.43 matched to another show keeps the TMDB and TVDB IDs of the
     * show before until it reads the new show's metadata, so a GUID of Plex's own agent that changed
     * says the item moved even while its IDs still agree. The run says it is another show only once
     * a sync checked the new GUID and found so.
     */
    public function testAPlexGuidOfTheSameAgentThatChangedSaysTheItemMovedWhateverItsIds(): void
    {
        $this->knowsEnoughEpisodes();
        $this->exec("UPDATE mediaserver_titles SET tmdb_id = 10, tvdb_id = 20 WHERE remote_id = '900'");
        $this->orders->ids = ['tmdb' => '10', 'tvdb' => '20'];
        $this->orders->guid = 'plex://show/bbbb0874705e7a001e6ddd99';

        self::assertSame(['Some Show' => 'Plex shows this series under a new ID. The next sync of Plex checks whether it is still the same show.'], $this->setOrder('order:tvdbDvd')->left);
        self::assertSame([], $this->orders->asked);

        self::assertSucceeded($this->sameShowAnswers()->keep(2, '900', $this->orders->guid, 'tmdb:10', \App\MediaServer\EpisodeOrders\SameShowAnswerRepository::FAILED));
        self::assertSame(['Some Show' => 'Plex shows this series under a new ID. The next sync of Plex checks whether it is still the same show.'], $this->setOrder('order:tvdbDvd')->left, 'A check that failed found no other show.');

        self::assertSucceeded($this->sameShowAnswers()->keep(2, '900', $this->orders->guid, 'tmdb:10', \App\MediaServer\EpisodeOrders\SameShowAnswerRepository::ANOTHER));
        self::assertSame(['Some Show' => 'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.'], $this->setOrder('order:tvdbDvd')->left, 'A sync checked the new ID.');
    }

    /**
     * 519 4: Jellyfin and Emby keep their own ID for an item that Identify matched to another show,
     * so its IDs of TMDB and TheTVDB alone tell it, and the run sets nothing on it.
     */
    public function testAJellyfinItemIdentifiedAsAnotherShowIsLeft(): void
    {
        $this->exec("UPDATE mediaserver_titles SET tvdb_id = 20 WHERE remote_id = '900'");
        $this->orders->numbersByFile = true;
        $this->orders->ids = ['tvdb' => '31'];

        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame([], $this->orders->asked);
        self::assertSame(['Some Show' => 'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.'], $report->left);
    }

    /**
     * m527a: a sync between the rematch and the set judged the item another work, because the server
     * gave it the other show's IDs, which Plex does when it reads the new show and Jellyfin and Emby
     * do at once. Such an item is no item of the series, so the run sets nothing and says why rather
     * than leave the series out without a word.
     */
    public function testASeriesWhoseItemTheSyncJudgedAnotherWorkIsLeftWithItsReason(): void
    {
        $this->exec("UPDATE mediaserver_titles SET matched_another_work = 1 WHERE remote_id = '900'");

        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame([], $this->orders->asked);
        self::assertSame(['Some Show' => 'Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.'], $report->left);

        $review = self::createStub(\App\Web\Services\EpisodeOrderReview::class);
        $dialog = $this->preview($review);
        $plex = $dialog->connection('plex-1');
        self::assertNotNull($plex);
        self::assertSame('Plex now matches this series to another show. If that show is wrong, choose Fix Match on the series in Plex.', $dialog->read($plex, 1, self::wish('order:tvdbDvd'))->getMessage(), 'The dialog says it too.');
    }

    /**
     * m527a: a person may connect two Plex servers, so a reason names the connection by its own name,
     * as the dialog and the run's row name it, and never by the server's type alone.
     */
    public function testAReasonNamesTheConnectionByItsOwnName(): void
    {
        $this->knowsEnoughEpisodes();
        $this->connectionName = 'Lab Plex';
        $this->orders->guid = 'plex://show/aaaa0874705e7a001e6ddd99';

        self::assertSame(['Some Show' => 'Lab Plex shows this series under a new ID. The next sync of Lab Plex checks whether it is still the same show.'], $this->setOrder('order:tvdbDvd')->left);

        $this->orders->guid = 'plex://show/5d9c0874705e7a001e6ddd35';
        self::assertSame(['Some Show' => 'Lab Plex no longer lists this order.'], $this->setOrder('order:nonsense')->left);
    }

    /**
     * m527a: Plex merged the item into another show's item, so it no longer holds the item Tabularr
     * read, and the reason says what to do, since a sync finds where the files went.
     */
    public function testAnItemTheServerNoLongerHoldsSaysToSetTheOrderAfterTheNextSync(): void
    {
        $this->connectionName = 'Lab Plex';
        $this->orders->items = [];

        self::assertSame(['Some Show' => 'Lab Plex no longer holds the item Tabularr last read for this series. Set the order again after the next sync of Lab Plex.'], $this->setOrder('order:tvdbDvd')->left);
        self::assertSame([], $this->orders->asked);
    }

    public function testAnOrderIsSetAndTheOneFromBeforeIsKept(): void
    {
        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertSame(['Some Show'], $report->set);
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame(['', 'The library\'s, The Movie Database (Aired)', 'tvdbDvd', 'TheTVDB (DVD)'], [$change?->orderBefore, $change?->orderBeforeName, $change?->orderAfter, $change?->orderAfterName]);
        self::assertSame('Some Show (2019)', $change?->title);
        self::assertSame([['/tv/Some Show']], $this->readAgain);
    }

    /**
     * Plex keeps the episode number a `.plexmatch` hint gave a file after the series' order changes,
     * so a Set to another order empties the hints Tabularr wrote and has Plex scan the folder, which
     * undoes them. Plex 1.43 on the lab showed 20 files of a series as the wrong episode in TheTVDB's
     * aired order while hints of TMDB's aired order stood, and every file right after the file was
     * emptied and the folder scanned.
     */
    public function testASetToAnotherOrderEmptiesTheHintsTabularrWroteAndHasPlexScanTheFolder(): void
    {
        $folder = $this->seriesWithHints("ep: S01E02: S01E02.mkv\n", 'tmdbAiring');

        $this->setOrder('order:tvdbDvd');

        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertSame(PlexmatchText::EMPTY, file_get_contents($folder . '/.plexmatch'), 'The hints are emptied, so Plex no longer numbers the files by them.');
        self::assertSame(PlexmatchState::Emptied, $this->plexmatchRecords()->find($folder)->getValue()?->state, 'The record says the file is emptied, so Remove .plexmatch Files deletes it later.');
        self::assertSame(['1 ' . $folder], $this->scanned(), 'Plex is asked to scan the folder, which undoes the hints.');
    }

    /**
     * Undo puts back what the Set changed, and the Set emptied the hints of the order Undo goes back
     * to, so Undo writes them again and has Plex scan the folder. Without them Plex shows the files
     * the hints fixed as the wrong episode again.
     */
    public function testUndoWritesBackTheHintsTheSetEmptied(): void
    {
        $this->orders->order = 'tmdbAiring';
        $folder = $this->seriesWithHints("ep: S01E02: S01E02.mkv\n", 'tmdbAiring', [new PlexmatchLine('S01E02.mkv', 1, 2)]);
        $this->setOrder('order:tvdbDvd');
        self::assertSame(PlexmatchText::EMPTY, file_get_contents($folder . '/.plexmatch'));
        $this->orders->asked = [];
        self::assertNotNull($this->plexmatch);
        $this->plexmatch->scanned = [];

        $this->setOrder('undo');

        self::assertSame(['set 900 tmdbAiring'], $this->orders->asked);
        $record = $this->plexmatchRecords()->find($folder)->getValue();
        self::assertSame(PlexmatchState::Written, $record?->state, 'The record says the file holds its hints again.');
        self::assertSame(PlexmatchText::of([new PlexmatchLine('S01E02.mkv', 1, 2)]), file_get_contents($folder . '/.plexmatch'), 'The hints the Set emptied are written again.');
        self::assertSame(['1 ' . $folder], $this->scanned(), 'Plex is asked to scan the folder, so it reads the hints again.');
    }

    public function testASetLeavesHintsOfTheSameOrderAndAFileSomeoneElseChanged(): void
    {
        $folder = $this->seriesWithHints("ep: S01E02: S01E02.mkv\n", 'tvdbDvd');

        $this->setOrder('order:tvdbDvd');

        self::assertSame("ep: S01E02: S01E02.mkv\n", file_get_contents($folder . '/.plexmatch'), 'Hints of the order that is set stay.');
        self::assertSame([], $this->scanned());

        $this->orders->order = '';
        $this->orders->asked = [];
        $folder = $this->seriesWithHints("ep: S01E02: S01E02.mkv\n", 'tmdbAiring');
        file_put_contents($folder . '/.plexmatch', "ep: S01E02: S01E02.mkv\n# Mine now.\n");

        $this->setOrder('order:tvdbDvd');

        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertSame("ep: S01E02: S01E02.mkv\n# Mine now.\n", file_get_contents($folder . '/.plexmatch'), 'A file someone else changed is never touched.');
        self::assertSame([], $this->scanned());
    }

    /** @return list<string> the folders Plex was asked to scan */
    private function scanned(): array
    {
        self::assertNotNull($this->plexmatch);

        return $this->plexmatch->scanned;
    }

    /** Moves the series to a folder that holds a `.plexmatch` Tabularr wrote with these hints of this order. */
    /** @param list<PlexmatchLine> $lines */
    private function seriesWithHints(string $text, string $order, array $lines = []): string
    {
        $folder = str_replace('\\', '/', $this->createTemporaryDirectory('order-hints'));
        file_put_contents($folder . '/.plexmatch', $text);
        $this->exec("UPDATE media_titles SET title_path = '" . $folder . "' WHERE id = 1");
        $this->plexmatch = new FakePlexmatchReader($folder, $folder);
        $saved = $this->plexmatchRecords()->save(new PlexmatchRecord($folder, 1, PlexmatchState::Written, PlexmatchText::hash($text), $lines, $order));
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $folder;
    }

    public function testASeriesThatFollowsTheOrderIsLeftAlone(): void
    {
        $this->orders->order = 'tvdbDvd';

        self::assertSame(['Some Show'], $this->setOrder('order:tvdbDvd')->same);
        self::assertSame([], $this->orders->asked);
    }

    public function testADryRunChangesNothing(): void
    {
        $report = $this->setOrder('order:tvdbDvd', save: true, dryRun: true);

        self::assertSame(['Some Show'], $report->set);
        self::assertSame([], $this->orders->asked);
        self::assertSame([], (new WatchHistoryStore($this->logger))->saves());
        self::assertSame(0, $this->changes()->count()->getValue());
    }

    public function testMarksTheChangeMovedArePutBackAndNothingElseIsCleared(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $this->server->mark('2', '5102', new WatchState(positionMs: 600_000));
        $this->server->mark('1', '6000', new WatchState(true, 5, 100));
        // What Plex does: S01E02's marks join S02E01's. And Robin plays S01E01 meanwhile.
        $this->orders->onSet = function (): void {
            $this->server->states['1']['5201'] = new WatchState(true, 2, 100);
            unset($this->server->states['1']['5102'], $this->server->states['2']['5102']);
            $this->server->states['2']['5201'] = new WatchState(positionMs: 600_000);
            $this->server->clock += 60;
            $this->server->states['1']['5101'] = new WatchState(true, 1, $this->server->clock);
        };

        $report = $this->setOrder('order:tvdbDvd', save: true, putBack: true);

        self::assertSame([true, 1], [$this->server->states['1']['5102']->watched, $this->server->states['1']['5102']->plays]);
        self::assertSame(1, $this->server->states['1']['5201']->plays, 'A count the change raised goes back down.');
        self::assertSame(600_000, $this->server->states['2']['5102']->positionMs);
        self::assertTrue($this->server->states['2']['5201']->isEmpty(), 'A mark that only moved there is cleared.');
        self::assertSame(1, $this->server->states['1']['5101']->plays, 'A play since the save stays.');
        self::assertSame(5, $this->server->states['1']['6000']->plays, 'Another series is not touched.');
        self::assertSame('4 marks put back, 1 mark not put back', $report->outcomes['Some Show']->text);
        self::assertSame('4 marks put back, 1 mark not put back', $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcome);
    }

    /**
     * One run that saves the watch history, reads it again, and puts it back lists the server's
     * accounts once, which on Plex is three requests to plex.tv, rather than at each step.
     */
    public function testARunListsTheAccountsOnce(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->server->reads = [];

        $report = $this->setOrder('order:tvdbDvd', save: true, putBack: true);

        self::assertSame(['Some Show'], $report->set);
        self::assertSame(1, count(array_keys($this->server->reads, 'accounts', true)));
    }

    public function testTheRepairOfOneSeriesLeavesTheOthersOfTheRunAlone(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '" . FakeShowOrders::SECOND . "', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $this->server->add('7001', '/data/Zebra/S01E01.mkv', 1, 1, 'One', series: FakeShowOrders::SECOND);
        $this->server->mark('1', '7001', new WatchState(true, 1, 100));
        // Somebody marks the other series unwatched while the first is set, and the run is canceled.
        $this->orders->onSet = function (): void {
            unset($this->server->states['1']['7001']);
        };

        $ran = $this->runner()->run(
            $this->connection(),
            new OrderRequest([1 => self::wish('order:tvdbDvd'), 2 => self::wish('order:tvdbDvd')], true, true),
            static function (): void {},
            fn(): bool => $this->orders->asked !== [],
        );

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertSame([], $this->server->writes);
    }

    /**
     * While the run saves the watch history first, the Task Monitor says that Tabularr reads what
     * each account watched and counts the accounts, the one being read first, rather than naming
     * each account in turn as if that person had watched the series.
     */
    public function testSavingTheWatchHistoryFirstCountsTheAccountsItReads(): void
    {
        $said = [];
        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd')], true, true), static function (string $line) use (&$said): void {
            $said[] = $line;
        }, static fn(): bool => false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        $reading = array_values(array_filter($said, static fn(string $line): bool => str_starts_with($line, 'Reading what each account has watched')));
        self::assertNotSame([], $reading);
        self::assertMatchesRegularExpression('/\AReading what each account has watched of this series: 1 of [1-9]\d*\z/', $reading[0], 'The first account read is 1, not 0.');
        self::assertSame([], array_values(array_filter($said, static fn(string $line): bool => str_contains($line, 'Saving the watch history of'))));
    }

    /** The dialog names only the series whose change can move watch marks, and the run saves those alone. */
    public function testOnlyTheSeriesToPreserveAreSavedAndEveryOneIsSet(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '" . FakeShowOrders::SECOND . "', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $this->server->add('7001', '/data/Zebra/S01E01.mkv', 1, 1, 'One', series: FakeShowOrders::SECOND);

        $ran = $this->runner()->run(
            $this->connection(),
            new OrderRequest([1 => self::wish('order:tvdbDvd'), 2 => self::wish('order:tvdbDvd')], true, true, preserve: [2]),
            static function (): void {},
            static fn(): bool => false,
        );

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['Some Show', 'Zebra'], $ran->getValue()->set);
        $saves = (new WatchHistoryStore($this->logger))->saves();
        self::assertCount(1, $saves);
        self::assertSame([[FakeShowOrders::SECOND], ['Zebra']], [$saves[0]->seriesIds, $saves[0]->titles]);
        self::assertSame('', $ran->getValue()->outcomes['Some Show']->text, 'A series without a save has nothing to compare.');
        self::assertSame([], $this->owedLedgers());
    }

    public function testTheLogNamesEachSeriesThatWasLeftOut(): void
    {
        $said = [];
        $ran = $this->runner()->run(
            $this->connection(),
            new OrderRequest([1 => self::wish('order:nothing')], false, false, true),
            static function (string $message) use (&$said): void {
                $said[] = $message;
            },
            static fn(): bool => false,
        );

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['Reading Some Show.', 'Some Show was left out. Plex no longer lists this order.'], $said);
    }

    /**
     * The closing line of a run says that the log of the run names the series and the files it
     * leaves out of its sentence, so the stored log keeps a line for each series, and the lab found
     * it held the closing line alone (lab guest 1159, 2026-12-11, job 17).
     */
    public function testTheStoredLogOfTheRunNamesASeriesThatWasLeftOut(): void
    {
        $this->logger = $spy = new SpyLogger();

        $this->setOrder('order:nothing');

        self::assertContains('Some Show was left out. Plex no longer lists this order.', $spy->messagesAt(LogLevel::Info));
    }

    /** The stored log names every file the server's list of the order puts at another episode, which the closing line counts. */
    public function testTheStoredLogOfTheRunNamesEveryFileTheListPutsAtAnotherEpisode(): void
    {
        $this->logger = $spy = new SpyLogger();
        $this->orders->order = 'tvdbDvd';
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://a'];

        $this->setOrder('order:tvdbAiring');

        self::assertContains("Some Show is set. Plex's list of this order puts 3 files at another episode or leaves them out: S01E02 Two, S02E01 Three, and S02E02 Four.", $spy->messagesAt(LogLevel::Info));
    }

    public function testWithoutPuttingBackTheMarksThatMovedAreCounted(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->onSet = function (): void {
            $this->server->states['1'] = ['5201' => new WatchState(true, 1, 100)];
        };

        $report = $this->setOrder('order:tvdbDvd', save: true);

        self::assertSame([], $this->server->writes);
        self::assertSame('2 marks moved', $report->outcomes['Some Show']->text);
        self::assertTrue($report->hasWarnings());
    }

    public function testARunIsOneSaveAndNamesWhoIsNotInIt(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $this->server->unread = [new UnreadWatchAccount('Alex', 'No access.')];

        $report = $this->setOrder('order:tvdbDvd', save: true, putBack: true);

        $saves = (new WatchHistoryStore($this->logger))->saves();
        self::assertCount(1, $saves);
        self::assertSame([['900'], ['Some Show'], NameMark::fromStars('*Set Episode Order in Media Servers*, before the change')], [$saves[0]->seriesIds, $saves[0]->titles, $saves[0]->reason]);
        self::assertSame(['Alex'], $report->unsaved);
    }

    /** An account that can be read and was not would have its marks moved and no save of them. */
    public function testNothingIsSetWhenAnAccountCouldNotBeRead(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Home users and friends', 'plex.tv could not be reached.', failed: true, everyone: true)];

        $ran = $this->ran('order:tvdbDvd', save: true, putBack: true);

        self::assertTrue($ran->isFailure());
        self::assertSame('The watch history was not saved, so no order was set. Home users and friends on Plex could not be read. plex.tv could not be reached. Run this again later, or run it without keeping watch history, and nobody\'s marks are put back.', $ran->getMessage());
        self::assertSame([], $this->orders->asked);
        self::assertSame([], (new WatchHistoryStore($this->logger))->saves());
    }

    /** Plex goes away after it took the order, so what it moved is put back by the task for that. */
    public function testMarksThatCouldNotBePutBackAreOwed(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->onSet = function (): void {
            $this->server->states['1'] = ['5201' => new WatchState(true, 1, 100)];
            $this->server->away = true;
        };

        $report = $this->setOrder('order:tvdbDvd', save: true, putBack: true);

        self::assertTrue($report->owed);
        $this->server->away = false;
        self::assertSame([[], false], $this->putBackOwed());
        self::assertTrue($this->server->states['1']['5102']->watched);
        self::assertTrue($this->server->states['1']['5201']->isEmpty());
    }

    /**
     * A run cut off after the change of a saved series leaves that series to Restore Watch History
     * After Renames, also when a series set without a save came before it.
     */
    public function testACutOffRunOwesTheSavedSeriesAloneAfterOneSetWithoutASave(): void
    {
        $this->zebra();
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->server->mark('1', '7001', new WatchState(true, 1, 100));
        $turn = 0;
        $this->orders->onSet = function () use (&$turn): void {
            if (++$turn === 2) {
                $this->server->states['1']['5201'] = $this->server->states['1']['5102'];
                unset($this->server->states['1']['5102']);
                $this->server->away = true;
            }
        };

        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd'), 2 => self::wish('order:tvdbDvd')], true, true, preserve: [1]), static function (): void {}, static fn(): bool => false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['A Zebra', 'Some Show'], $ran->getValue()->set);
        self::assertTrue($ran->getValue()->owed);
        $saves = (new WatchHistoryStore($this->logger))->saves();
        self::assertSame([['Some Show']], array_map(static fn($save): array => $save->titles, $saves), 'Zebra is in no save.');
        $this->server->away = false;
        self::assertSame([[], false], $this->putBackOwed());
        self::assertTrue($this->server->states['1']['5102']->watched);
        self::assertTrue($this->server->states['1']['5201']->isEmpty());
        self::assertTrue($this->server->states['1']['7001']->watched, 'Zebra is left as it is.');
    }

    /** Plex does not answer whether it took the order. */
    public function testAnOrderPlexMayHaveTakenOwesItsMarks(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->refuses = true;
        $this->orders->onSet = function (): void {
            $this->orders->away = true;
        };

        $report = $this->setOrder('order:tvdbDvd', save: true, putBack: true);

        self::assertSame(['Some Show' => 'Plex did not answer.'], $report->left);
        self::assertTrue($report->owed);
        self::assertCount(1, $this->owedLedgers());
    }

    public function testARunThatPutsEveryMarkBackOwesNone(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));

        self::assertFalse($this->setOrder('order:tvdbDvd', save: true, putBack: true)->owed);
        self::assertSame([], $this->owedLedgers());

        $this->setOrder('order:nonsense', save: true, putBack: true);
        self::assertSame([], $this->owedLedgers());
    }

    /** The marks between the two runs are on the wrong files, so they are no history to save. */
    public function testASeriesWhoseMarksAreOwedIsNotChangedAgain(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->onSet = function (): void {
            $this->server->away = true;
        };
        $this->setOrder('order:tvdbDvd', save: true, putBack: true);
        $this->server->away = false;
        $this->orders->onSet = null;
        $this->orders->asked = [];

        $ran = $this->ran('order:tvdbAiring', save: true, putBack: true);

        self::assertTrue($ran->isFailure());
        self::assertStringContainsString('is being put back', $ran->getMessage());
        self::assertSame([], $this->orders->asked);
        self::assertCount(1, $this->owedLedgers());
    }

    /** A series set without a save owes no marks when Plex does not answer after its change, because nothing of it was saved. */
    public function testASeriesSetWithoutASaveOwesNothingWhenPlexGoesAway(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->onSet = function (): void {
            $this->orders->episodesAway = true;
        };

        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd')], true, true, preserve: [2]), static function (): void {}, static fn(): bool => false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['Some Show'], $ran->getValue()->set);
        self::assertFalse($ran->getValue()->owed, 'Restore Watch History After Renames has nothing of it to put back.');
        self::assertTrue($ran->getValue()->outcomes['Some Show']->settled);
        self::assertSame('Plex did not answer after the change, so Tabularr did not see whether Plex shows each episode as it listed', $ran->getValue()->outcomes['Some Show']->text, 'No watch history of it was to be compared.');
        self::assertSame([], $this->owedLedgers());
    }

    /** A stop in the middle of a series' repair leaves the rest to the task that puts it back. */
    public function testAStopDuringTheRepairOwesTheRest(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->onSet = function (): void {
            $this->server->states['1'] = ['5201' => new WatchState(true, 1, 100)];
        };

        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd')], true, true), static function (): void {}, fn(): bool => $this->orders->asked !== []);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertTrue($ran->getValue()->owed);
        self::assertSame([], $this->server->writes);
    }

    public function testNothingIsSetWhenTheSaveFails(): void
    {
        $this->server->silent = ['1', '2'];

        $ran = $this->ran('order:tvdbDvd', save: true);

        self::assertTrue($ran->isFailure());
        self::assertStringContainsString('no order was set', $ran->getMessage());
        self::assertSame([], $this->orders->asked);
    }

    public function testAShowInTwoLibrariesIsRefreshedInTheOther(): void
    {
        $this->orders->items = ['900' => '1', '901' => '2'];
        $this->orders->shown['901'] = [$this->shows('7101', 1, 2, 'plex://b', 'other.mkv')];

        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame(['set 900 tvdbDvd', 'refresh 901'], $this->orders->asked);
        self::assertSame(['plex://c'], array_column($this->orders->shown['901'] ?? [], 'guid'));
        self::assertSame('', $report->outcomes['Some Show']->text);
    }

    public function testTheSameShowTwiceIsSetOnce(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Some Show', '/tv4k/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '901', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");

        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd'), 2 => self::wish('order:tvdbDvd')], false, false), static function (): void {}, static fn(): bool => false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertSame([1, 1], [count($ran->getValue()->set), count($ran->getValue()->same)]);
        self::assertEqualsCanonicalizing(['/tv/Some Show', '/tv4k/Some Show'], $this->readAgain[0]);
    }

    public function testUndoSetsTheOrderFromBeforeAndForgetsTheChange(): void
    {
        $this->orders->order = 'tvdbAiring';
        $this->setOrder('order:tvdbDvd');
        $this->orders->asked = [];

        $this->setOrder('undo');

        self::assertSame(['set 900 tvdbAiring'], $this->orders->asked);
        self::assertSame(0, $this->changes()->count()->getValue());
    }

    /** Plex keeps an order by GUID, which another server at the address shares for the same show. */
    public function testAnotherServerAtTheAddressKeepsItsOwnChangeAndUndoWaitsForTheFirst(): void
    {
        $this->orders->order = 'tvdbAiring';
        $this->setOrder('order:tvdbDvd');
        $this->orders->asked = [];
        $this->orders->id = 'server-b';

        self::assertSame(['Some Show' => EpisodeOrderPlanner::ELSEWHERE], $this->setOrder('undo')->left, 'It follows the order the first one was given, and was never changed by the app.');
        self::assertSame([], $this->orders->asked);
        $this->setOrder('order:tmdbAiring');
        self::assertSame(
            [['server_id' => 'server-a', 'order_before' => 'tvdbAiring', 'order_after' => 'tvdbDvd'], ['server_id' => 'server-b', 'order_before' => 'tvdbDvd', 'order_after' => 'tmdbAiring']],
            $this->rows('SELECT server_id, order_before, order_after FROM mediaserver_order_changes ORDER BY server_id'),
        );

        $this->orders->id = 'server-a';
        $this->orders->order = 'tvdbDvd';
        $this->orders->asked = [];
        $this->setOrder('undo');

        self::assertSame(['set 900 tvdbAiring'], $this->orders->asked);
        self::assertSame([['server_id' => 'server-b']], $this->rows('SELECT server_id FROM mediaserver_order_changes'));
    }

    public function testAChangeKeptBeforeItsServerWasKnownTakesTheServerOfItsFirstRun(): void
    {
        $this->orders->order = 'tvdbAiring';
        $this->setOrder('order:tvdbDvd');
        $this->exec("UPDATE mediaserver_order_changes SET server_id = ''");
        $this->orders->asked = [];

        $this->setOrder('undo');

        self::assertSame(['set 900 tvdbAiring'], $this->orders->asked);
        self::assertSame(0, $this->changes()->count()->getValue());
    }

    public function testAChangeKeptBeforeItsServerWasKnownStaysWithTheServerTheConnectionNotedItsDataCameFrom(): void
    {
        $this->orders->order = 'tvdbAiring';
        $this->setOrder('order:tvdbDvd');
        $this->exec("UPDATE mediaserver_order_changes SET server_id = ''");
        $this->exec("UPDATE connections SET properties_json = '{\"mediaserver.changed_from\":\"server-old\"}' WHERE id = 2");
        $this->orders->asked = [];

        self::assertSame(['Some Show' => EpisodeOrderPlanner::ELSEWHERE], $this->setOrder('undo')->left);
        self::assertSame([[], [['server_id' => 'server-old']]], [$this->orders->asked, $this->rows('SELECT server_id FROM mediaserver_order_changes')]);
    }

    public function testUndoLeavesAChoiceMadeInPlexSince(): void
    {
        $this->setOrder('order:tvdbDvd');
        $this->orders->asked = [];
        $this->orders->order = 'tvdbAiring';

        self::assertSame(['Some Show' => 'Changed in Plex since.'], $this->setOrder('undo')->left);
        self::assertSame([], $this->orders->asked);
        self::assertSame(1, $this->changes()->count()->getValue());
    }

    public function testPinSetsTheLibrarysTvdbOrderAndNoOther(): void
    {
        self::assertSame(['Some Show' => 'Follows TMDB today.'], $this->setOrder('pin')->left);

        $this->orders->libraryOrders = ['1' => 'tvdbAiring', '2' => 'tmdbAiring'];
        $this->orders->items = ['900' => '1', '901' => '2'];
        self::assertSame(['Some Show' => 'Its libraries follow different orders.'], $this->setOrder('pin')->left);

        $this->orders->items = ['900' => '1'];
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://a', 'S01E02' => 'plex://b', 'S02E01' => 'plex://c'];
        $this->setOrder('pin');
        self::assertSame(['set 900 tvdbAiring'], $this->orders->asked);

        self::assertSame(['Some Show' => 'Has its own order.'], $this->setOrder('pin')->left);
    }

    /**
     * A pin moves no episode, so it saves no watch history even when one is asked. A series in a
     * second library is saved, because the refresh can move its marks there, which
     * {@see testAnOrderThatMeansAnotherOneByThenIsNotSet} shows.
     */
    public function testAPinSavesNoWatchHistoryUnlessTheSeriesIsInASecondLibrary(): void
    {
        $this->orders->libraryOrders = ['1' => 'tvdbAiring', '2' => 'tvdbAiring'];
        $this->orders->items = ['900' => '1'];
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://a', 'S01E02' => 'plex://b', 'S02E01' => 'plex://c'];

        $report = $this->setOrder('pin', save: true, putBack: true);

        self::assertSame(['set 900 tvdbAiring'], $this->orders->asked);
        self::assertSame(['', []], [$report->save, (new WatchHistoryStore($this->logger))->saves()]);

    }

    public function testARunForgetsTheKeptReadOfEachSeriesItSets(): void
    {
        $this->exec("INSERT INTO runtime.mediaserver_order_reads (connection_id, media_title_id, server_id, fingerprint, remote_ids, read_at, shows_json, episodes_json, summaries_json)
                     VALUES (2, 1, 'server-a', 'f', '900', 1, '[]', '{}', '{\"best:\":{\"order\":\"order:tvdbAiring\"}}')");

        $this->setOrder('order:tvdbDvd', dryRun: true);
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'A dry run sets nothing, so what the dialog kept still holds.');

        self::assertSame(['Some Show'], $this->setOrder('order:tvdbDvd')->set);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'What the dialog drew of the series before it was set would send the order it had then.');
    }

    public function testBestIsTheOrderThatFitsTheMostFiles(): void
    {
        self::assertSame(['Some Show' => "No TMDB order is counted yet, and no episode Plex shows of this series holds a provider's ID."], $this->setOrder('best')->left);
    }

    public function testAFailedRequestThatPlexTookAnywayStaysRecorded(): void
    {
        $this->orders->refuses = true;
        $this->orders->setsAnyway = true;
        self::assertSame(['Some Show'], $this->setOrder('order:tvdbDvd')->set);
        self::assertSame(1, $this->changes()->count()->getValue());
    }

    public function testAChangePlexRefusedIsNotRecordedAndTheOneBeforeStays(): void
    {
        $this->setOrder('order:tvdbDvd');
        $before = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        $this->orders->refuses = true;

        self::assertSame(['Some Show' => 'Plex did not answer.'], $this->setOrder('order:tvdbAiring')->left);
        self::assertEquals($before, $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue());
    }

    /** The plan says whose watch marks would mix with no account read, which is how the dialog counts them. */
    public function testThePreviewSaysWhatEachFileBecomesAndWhoseMarksWouldMix(): void
    {
        $plan = $this->plan('tvdbDvd');

        self::assertSame(['One', 'Two', 'Three', 'Four'], array_map(static fn($episode): string => $episode->held->name ?? '', $plan->of()));
        self::assertSame([false, true, true, true], array_map(static fn($episode): bool => $episode->changes(), $plan->of()));
        self::assertSame([false, true, true, false], array_map(static fn($episode): bool => $episode->mixes(), $plan->of()));
        self::assertSame([], $this->server->reads, 'No account is read for a plan.');
    }

    public function testAPreviewCountsAFileThatBecomesUnmatched(): void
    {
        $this->orders->order = 'tvdbDvd';
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://a'];

        $plan = $this->plan('tvdbAiring');

        self::assertSame([OrderResult::Unknown, OrderResult::BecomesUnmatched, OrderResult::BecomesUnmatched, OrderResult::StaysUnmatched], array_map(static fn($episode): OrderResult => $episode->result, $plan->of()));
        self::assertSame(3, $plan->notRight());
    }

    public function testAMergedNameIsNoProofOfWhatAFileHolds(): void
    {
        $this->exec("UPDATE media_entries SET name = 'Title of plex://a' WHERE id = 1010");
        $this->exec('DELETE FROM mediamanager_entries');

        self::assertSame('', $this->plan('tvdbDvd')->of()[0]->held->name ?? 'none');
    }

    /**
     * @return list<string>
     *
     * @phpstan-impure
     */
    private function owedLedgers(): array
    {
        return glob(AppDataRoot::runtimeDir() . '/watch-history-owed/*.ledger') ?: [];
    }

    /** @return array{list<string>, bool} the problems and whether another try is needed */
    private function putBackOwed(): array
    {
        $this->allowed = [ConnectionChange::WatchHistory];
        self::assertCount(1, $this->owedLedgers());
        touch($this->owedLedgers()[0], time() - 60);
        $ledgers = $this->ledgers()->waiting();
        self::assertCount(1, $ledgers);
        self::assertTrue($ledgers[0]->contents()->owes());
        $put = $this->putBackService()->putBack($ledgers[0], 41, static fn(): bool => false, static fn(string $what): null => null, function (): void {
            $this->monotonic?->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
        }, \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class))->notRead());
        self::assertTrue($put->isSuccess(), $put->getMessage());

        return [$put->getValue()->problems, $put->getValue()->again];
    }

    private function plan(string $orderId): EpisodeOrderPlan
    {
        $target = $this->targets()->targets($this->connection(), [1])->getValue()[0];
        $shows = $this->planner()->shows($this->orderServer(), $target)->getValue();
        $plan = $this->planner()->plan($this->orderServer(), $target, $shows, $orderId);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());

        return $plan->getValue();
    }

    private function orderServer(): OrderServer
    {
        $server = $this->orderServers()->create($this->connection());
        self::assertNotNull($server);

        return $server;
    }

    private static function wish(string $text): OrderWish
    {
        $wish = OrderWish::of($text);
        self::assertNotNull($wish);

        return $wish;
    }

    private function setOrder(string $wish, bool $save = false, bool $putBack = false, bool $dryRun = false): OrderRunReport
    {
        $ran = $this->ran($wish, $save, $putBack, $dryRun);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());

        return $ran->getValue();
    }

    /** @return \App\Core\Models\Result<OrderRunReport> */
    private function ran(string $wish, bool $save = false, bool $putBack = false, bool $dryRun = false): \App\Core\Models\Result
    {
        return $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish($wish)], $save, $putBack, $dryRun), static function (): void {}, static fn(): bool => false);
    }

    /** A server that does not say who it is fails the run once, by its connection's name, and the log keeps the server's own words. */
    public function testAServerThatDoesNotAnswerIsSaidOnce(): void
    {
        $this->orders->away = true;

        $ran = $this->ran('order:tvdbDvd');

        self::assertTrue($ran->isFailure());
        self::assertSame(1, substr_count($ran->getMessage(), 'did not answer'), $ran->getMessage());
        self::assertSame('Plex did not answer.', $ran->getCause()?->getMessage());
    }

    /** The marks of a series are read again right before its turn, so one set since the start goes to the right file. */
    public function testAMarkSetSinceTheStartGoesToTheRightFile(): void
    {
        $this->zebra();
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $turn = 0;
        $this->orders->onSet = function () use (&$turn): void {
            if (++$turn === 1) {
                // Zebra is set first. Robin plays S01E02 of Some Show once more meanwhile.
                $this->server->clock += 600;
                $this->server->mark('1', '5102', new WatchState(true, 2, $this->server->clock));

                return;
            }
            // Plex moves the marks of S01E02 to the file that takes its episode.
            $this->server->states['1']['5201'] = $this->server->states['1']['5102'];
            unset($this->server->states['1']['5102']);
        };

        $report = $this->runBoth();

        self::assertSame([], $report->left);
        self::assertSame(2, $this->server->state('1', '5102')->plays, 'The play since the start went with its file.');
        self::assertTrue($this->server->state('1', '5201')->isEmpty(), 'It is not kept where the change moved it.');
        self::assertFalse($report->owed);
    }

    /**
     * A series whose watch history is saved is read again before its turn when any series came
     * before it, also one set without a save, because the hours that series takes are when its
     * own marks change.
     */
    public function testASavedSeriesAfterOneSetWithoutASaveIsReadAgain(): void
    {
        $this->zebra();
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $turn = 0;
        $this->orders->onSet = function () use (&$turn): void {
            if (++$turn === 1) {
                // Zebra, which is not saved, is set first. Robin plays S01E02 of Some Show once more meanwhile.
                $this->server->clock += 600;
                $this->server->mark('1', '5102', new WatchState(true, 2, $this->server->clock));

                return;
            }
            $this->server->states['1']['5201'] = $this->server->states['1']['5102'];
            unset($this->server->states['1']['5102']);
        };

        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd'), 2 => self::wish('order:tvdbDvd')], true, true, preserve: [1]), static function (): void {}, static fn(): bool => false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([], $ran->getValue()->left);
        self::assertSame(2, $this->server->state('1', '5102')->plays, 'The play since the start went with its file.');
        self::assertTrue($this->server->state('1', '5201')->isEmpty(), 'It is not kept where the change moved it.');
        self::assertSame('2 marks put back', $ran->getValue()->outcomes['Some Show']->text, 'The play on its file, and the mark the change moved away from where it landed.');
    }

    /** What is owed is put back from the marks of the turn too, where the run cannot. */
    public function testWhatIsOwedIsPutBackFromTheMarksOfTheTurn(): void
    {
        $this->zebra();
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $turn = 0;
        $this->orders->onSet = function () use (&$turn): void {
            if (++$turn === 1) {
                $this->server->clock += 600;
                $this->server->mark('1', '5102', new WatchState(true, 2, $this->server->clock));

                return;
            }
            $this->server->states['1']['5201'] = $this->server->states['1']['5102'];
            unset($this->server->states['1']['5102']);
            $this->server->away = true;
        };

        $report = $this->runBoth();

        self::assertTrue($report->owed);
        $this->server->away = false;
        self::assertSame([[], false], $this->putBackOwed());
        self::assertSame(2, $this->server->state('1', '5102')->plays);
        self::assertTrue($this->server->state('1', '5201')->isEmpty());
    }

    public function testASeriesWhoseMarksCannotBeReadAgainIsLeftAsItIs(): void
    {
        $this->zebra();
        $this->orders->onSet = function (): void {
            $this->server->silent = ['2'];
        };

        $report = $this->runBoth();

        self::assertSame(['set 950 tvdbDvd'], $this->orders->asked);
        self::assertStringStartsWith('Its watch history could not be read again. Sam on Plex could not be read.', $report->left['Some Show'] ?? '');
        self::assertFalse(array_key_exists('Zebra', $report->left));
    }

    public function testASeriesAnotherTaskWorksOnIsLeft(): void
    {
        $other = $this->writers()->claim(SeriesWriters::WRITE_PLEXMATCH, ['/tv/Some Show'])->getValue();

        $report = $this->setOrder('order:tvdbDvd', save: true, putBack: true);

        self::assertSame(['Some Show' => 'Write .plexmatch Files is working on it. Run this again when that has ended.'], $report->left);
        self::assertSame(['Some Show' => 'Write .plexmatch Files is working on it. Run this again when that has ended.'], $this->setOrder('order:tvdbDvd')->left);
        self::assertSame([], $this->orders->asked);
        $other->release();
        $this->setOrder('order:tvdbDvd', save: true, putBack: true);
        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
        self::assertTrue($this->writers()->claim(SeriesWriters::RENAME, ['/tv/Some Show'])->isSuccess(), 'It is given up after its turn.');
    }

    /** Plex keeps one set of marks for a show in two libraries. */
    public function testTheSameShowInAnotherLibraryIsTheSameSeries(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Some Show', '/tv4k/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '901', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");
        $other = $this->writers()->claim(SeriesWriters::RENAME, ['/tv4k/Some Show'])->getValue();

        self::assertSame(['Some Show' => 'Rename Files to Episode Order is working on it. Run this again when that has ended.'], $this->setOrder('order:tvdbDvd')->left);
        $other->release();
    }

    /** A run that saves nothing keeps no ledger of its own, so it asks for another's. */
    public function testAnOrderIsNotSetWhileMarksAreOwed(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->orders->onSet = function (): void {
            $this->server->away = true;
        };
        $this->setOrder('order:tvdbDvd', save: true, putBack: true);
        $this->server->away = false;
        $this->orders->onSet = null;
        $this->orders->asked = [];

        self::assertStringContainsString('its watch history is being put back', $this->setOrder('order:tvdbAiring')->left['Some Show'] ?? '');
        self::assertSame([], $this->orders->asked);
    }

    /**
     * OWNER-SET-ORDER-NO-WAIT: the run reads the series once right after the change and ends. What
     * Plex shows comes from its own list of the order, which the run read before the change, so the
     * files that list gives another episode are named and are no fault of the run.
     */
    public function testARunReadsTheSeriesOnceAfterTheChangeAndNamesTheFilesPlexsListGivesAnotherEpisode(): void
    {
        $this->orders->order = 'tvdbDvd';
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://a'];
        $setAt = null;
        $this->orders->onSet = function () use (&$setAt): void {
            $setAt = count($this->orders->reads);
        };

        $report = $this->setOrder('order:tvdbAiring');

        self::assertNotNull($setAt);
        self::assertSame(['episodes 900'], array_values(array_filter(array_slice($this->orders->reads, $setAt), static fn(string $read): bool => str_starts_with($read, 'episodes'))), 'One read after the change.');
        self::assertSame("Plex's list of this order puts 3 files at another episode or leaves them out: S01E02 Two, S02E01 Three, and S02E02 Four", $report->outcomes['Some Show']->text);
        self::assertSame('', $report->outcomes['Some Show']->kind, 'A file the list gives another episode was named before the change, so it is no warning.');
        self::assertSame(OrderOutcome::WARNING, $this->rows('SELECT outcome_kind FROM mediaserver_order_changes')[0]['outcome_kind'] ?? null, 'The row of Set in Media Servers draws the named files in the warning tone, because a person has to look at them.');
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_follow_ups'), 'Nothing waits for Plex.');
    }

    /**
     * OWNER-SET-ORDER-NO-WAIT: a server that answers another list each time it is read never settles,
     * and a run that waited for two equal reads asked it until its cap. The run reads it once and ends
     * in well under a second.
     */
    public function testARunAgainstAServerThatNeverSettlesEndsAfterOneRead(): void
    {
        $setAt = null;
        $this->orders->onSet = function () use (&$setAt): void {
            $setAt = count($this->orders->reads);
            $this->orders->restless = true;
        };
        $started = hrtime(true);

        $report = $this->setOrder('order:tmdbAiring');

        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9, 'The run ends in seconds, whatever the server does after the change.');
        self::assertNotNull($setAt);
        self::assertCount(1, array_filter(array_slice($this->orders->reads, $setAt), static fn(string $read): bool => str_starts_with($read, 'episodes')), 'One read after the change.');
        self::assertSame(['Some Show'], $report->set);
    }

    /**
     * OWNER-SET-ORDER-NO-WAIT: a server that took the order but has not moved the episodes when the
     * run reads it right after says nothing wrong yet. The run says the order is set and the files
     * wait for the server, and keeps them for Finish Media Server Reads to read again.
     */
    public function testFilesTheServerHasNotMovedYetWaitForItAndAreNoError(): void
    {
        $this->orders->lags = true;

        $report = $this->setOrder('order:tvdbDvd');

        self::assertSame(['Some Show'], $report->set);
        self::assertSame([], $report->left);
        self::assertSame('Plex is still applying the new order, so Tabularr reads the series again within a minute, and 5 and 15 minutes after the change', $report->outcomes['Some Show']->text);
        self::assertSame('', $report->outcomes['Some Show']->kind);
        self::assertSame(
            [['reads' => 0, 'files' => 3]],
            array_map(static fn(array $row): array => ['reads' => RowCast::int($row['reads'] ?? null), 'files' => RowCast::int($row['files'] ?? null)], $this->rows("SELECT reads, json_array_length(waiting_json, '$.files') AS files FROM runtime.mediaserver_order_follow_ups")),
        );
    }

    /**
     * A follow-up keeps what the run said of the files Plex's own list gives another episode, so the
     * outcome a later read records still names them once no file waits (lab guest 1085, 2026-12-08,
     * where the first read after a minute left the card with no outcome at all).
     */
    public function testAFollowUpKeepsTheFilesPlexsListGivesAnotherEpisode(): void
    {
        $this->orders->order = 'tvdbDvd';
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://new-a'];
        $this->orders->lags = true;

        $report = $this->setOrder('order:tvdbAiring');

        self::assertStringStartsWith("Plex's list of this order puts 3 files at another episode or leaves them out", $report->outcomes['Some Show']->text);
        self::assertSame(
            [['files' => 1, 'rest' => "Plex's list of this order puts 3 files at another episode or leaves them out: S01E02 Two, S02E01 Three, and S02E02 Four"]],
            array_map(static fn(array $row): array => ['files' => RowCast::int($row['files'] ?? null), 'rest' => RowCast::string($row['outcome_rest'] ?? null)], $this->rows("SELECT json_array_length(waiting_json, '$.files') AS files, outcome_rest FROM runtime.mediaserver_order_follow_ups")),
        );
    }

    private function zebra(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '" . FakeShowOrders::SECOND . "', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $this->server->add('7001', '/data/Zebra/S01E01.mkv', 1, 1, 'One', series: FakeShowOrders::SECOND);
        $this->orders->items[FakeShowOrders::SECOND] = '1';
        $this->orders->shown[FakeShowOrders::SECOND] = [];
        // The run goes by name, and this has Zebra come first.
        $this->exec("UPDATE media_titles SET title = 'A Zebra' WHERE id = 2");
    }

    private function runBoth(): OrderRunReport
    {
        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd'), 2 => self::wish('order:tvdbDvd')], true, true), static function (): void {}, static fn(): bool => false);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());

        return $ran->getValue();
    }
}
