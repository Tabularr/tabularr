<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\EpisodeOrders\OrderRequest;
use App\MediaServer\EpisodeOrders\OrderSoonReads;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercureTopics;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Realtime\RecordingMercurePublisher;

/**
 * OWNER-SET-ORDER-NO-WAIT: a series whose new order the server had not shown yet when the run read it
 * right after the change is read again by Finish Media Server Reads at the owed reads' times. A file
 * the server shows as its list of the order gives it leaves the wait, and a file the server still
 * shows otherwise is reported as a warning, at the first owed read that finds the same files waiting
 * as the read before, or else at the last read.
 */
final class OrderFollowUpsTest extends EpisodeOrderDatabaseTest
{
    /** @var list<list<string>> the folders each follow-up read had the app read again */
    private array $synced = [];

    private RecordingMercurePublisher $publisher;

    public function testAServerThatShowsTheOrderByTheNextReadEndsTheWaitWithNoWarning(): void
    {
        $this->setLagging();
        $this->orders->catchUp();

        self::assertSame(1, $this->service()->run());

        self::assertSame(0, $this->owed(), 'Nothing waits any more.');
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame(['', ''], [$change?->outcome, $change?->outcomeKind]);
        self::assertSame([['/tv/Some Show']], $this->synced, 'The app reads what the server shows, so the card follows.');
    }

    /**
     * 523-FIX-ORDER-PREVIEW-STAYS-RIGHT, 2026-12-11: the read a minute after Set in Plex
     * found Plex showed the 12 files of Happy Endings in the new order, and the card on Episode Matching
     * kept "12 wrong" until the page was loaded again, because only the run that set the order told
     * the open pages to draw the card again. The follow-up read tells them too, naming the series it read.
     */
    public function testAFollowUpReadHasOpenPagesDrawTheSeriesCardAgain(): void
    {
        $this->setLagging();
        $this->orders->catchUp();

        $this->service()->run();

        self::assertSame([['topic' => MercureTopics::tasks(), 'event' => (new ProviderMatchesChangedEvent([1], redraw: true))->toArray()]], $this->publisher->events);
    }

    public function testARunWithNothingDueTellsNoPage(): void
    {
        $this->service()->run();

        self::assertSame([], $this->publisher->events);
    }

    /**
     * A server still moving files when each read is made keeps the series' card Updating until the
     * last read, and a file it still shows otherwise then is named in the series' outcome as a warning.
     * Until then the outcome says when the reads still to come are made, and no read already made.
     */
    public function testAFileTheServerStillShowsOtherwiseAfterTheLastReadIsAWarningThatNamesIt(): void
    {
        $this->setLagging();

        foreach ([['5102', '5 and 15 minutes after the change'], ['5201', '15 minutes after the change']] as $read => [$moved, $again]) {
            $this->moveFiles([$moved]);
            self::assertSame(1, $this->service()->run());
            self::assertSame(1, $this->owed(), 'The files still wait after read ' . ($read + 1) . '.');
            self::assertSame([1], array_keys($this->applying()), 'The server moved a file since the read before, so the card says Updating.');
            self::assertSame(
                'Plex is still applying the new order, so Tabularr reads the series again ' . $again,
                $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcome,
            );
            $this->due();
        }
        self::assertSame(1, $this->service()->run());

        self::assertSame(0, $this->owed());
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertNotNull($change);
        self::assertSame('Plex still shows 1 file elsewhere than its list of this order puts it: S02E02 Four', $change->outcome);
        self::assertSame('warning', $change->outcomeKind);
    }

    /**
     * The warning a person reads on the Events page names the series by its title and year, as
     * every other line about it does, and not by the GUID the server keeps it under (lab guest 1159,
     * 2026-12-11: "the series with the GUID 7031"). It is written once, at the read that finds the
     * server showing the same files otherwise as the read before, and the later reads that find the
     * same files add no row of their own to the Events page.
     */
    public function testTheWarningNamesTheSeriesByItsTitleOnceForTheSameFiles(): void
    {
        $this->logger = $spy = new SpyLogger();
        $this->setLagging();
        foreach ([1, 2, 3] as $read) {
            self::assertSame(1, $this->service()->run(), 'Read ' . $read . ' is made.');
            $this->due();
        }

        self::assertSame(0, $this->owed());
        self::assertSame(
            ['Plex still shows 3 files of Some Show otherwise than its list of the order Tabularr set: S01E02 Two, S02E01 Three, S02E02 Four.'],
            $spy->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * A file the server never moves, such as one renamed on disk that the server has not scanned yet,
     * ends the Updating of its series' card at the read a minute after the change, because the server
     * showed the same files otherwise at the read before it. The card counts the files again, the
     * series' outcome names them as a warning, and the reads 5 and 15 minutes after the change still
     * look for them.
     */
    public function testFilesTheServerDidNotMoveBetweenTwoReadsEndTheUpdatingAfterAMinute(): void
    {
        $this->setLagging(due: false);
        $clock = $this->soonClock();
        $this->logger = $spy = new SpyLogger();
        $warning = ['Plex still shows 3 files elsewhere than its list of this order puts them: S01E02 Two, S02E01 Three, and S02E02 Four', 'warning'];

        $done = $this->service()->readSoon($this->connection(), [1], static function (): void {}, static fn(): bool => false, $clock['now'], $clock['wait']);

        self::assertSame([], $done->shown);
        self::assertSame([1 => $warning[0]], $done->stopped, 'The run\'s closing line names the files the follow-up keeps, not a wait.');
        self::assertSame([], $this->applying(), 'The card counts the files again.');
        self::assertSame(1, $this->owed(), 'The reads 5 and 15 minutes after the change are still owed.');
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame($warning, [$change?->outcome, $change?->outcomeKind]);
        self::assertSame(
            ['Plex still shows 3 files of Some Show otherwise than its list of the order Tabularr set: S01E02 Two, S02E01 Three, S02E02 Four.'],
            $spy->messagesAt(LogLevel::Warning),
        );

        foreach ([1, 0] as $owed) {
            $this->due();
            self::assertSame(1, $this->service()->run());
            self::assertSame($owed, $this->owed());
            self::assertSame([], $this->applying());
            $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
            self::assertSame($warning, [$change?->outcome, $change?->outcomeKind]);
        }
        self::assertCount(1, $spy->messagesAt(LogLevel::Warning), 'The Events page gets one row for the files, not one at each read.');
    }

    /**
     * A later read that finds every file the card stopped waiting for shown in the new order ends the
     * wait with what the run said of the series, and every open page draws its card again.
     */
    public function testALaterReadThatFindsTheStoppedFilesShownEndsTheWaitWithTheRunsOutcome(): void
    {
        $this->setLagging();
        self::assertSame(1, $this->service()->run());
        self::assertSame([], $this->applying(), 'The server showed the same files otherwise as the run read them.');
        self::assertSame('warning', $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcomeKind);
        $this->due();
        $this->orders->catchUp();

        self::assertSame(1, $this->service()->run());

        self::assertSame(0, $this->owed());
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame(['', ''], [$change?->outcome, $change?->outcomeKind]);
        self::assertSame([['topic' => MercureTopics::tasks(), 'event' => (new ProviderMatchesChangedEvent([1], redraw: true))->toArray()]], $this->publisher->events);
    }

    /**
     * A server that moves no file in the first minute after the change and then moves them all has the
     * series' card count them at the next read between the owed reads 1 and 5 minutes after the
     * change, 2, 3, and 4 minutes after it, rather than at the read 5 minutes after it. A read between
     * that finds nothing new counts no owed read, changes neither the card nor its outcome, and tells
     * no page, and the card still names the owed read as the next one.
     */
    public function testASeriesTheServerMovesAfterTheFirstMinuteIsCountedWithinAMinute(): void
    {
        $this->setLagging();
        self::assertSame(1, $this->service()->run(), 'The read a minute after the change finds the files not moved.');
        self::assertSame('warning', $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcomeKind);
        self::assertSame(120, $this->nextReadAfterChange(), 'The next read is 2 minutes after the change.');
        $owedAt = time() + \App\Config\SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[1];

        $this->publisher->events = [];
        $this->betweenDue(120);
        self::assertSame(1, $this->service()->run());
        self::assertSame(1, (int) $this->db->querySingle('SELECT reads FROM runtime.mediaserver_order_follow_ups'), 'A read between counts no owed read.');
        self::assertSame(180, $this->nextReadAfterChange(), 'The next read is 3 minutes after the change.');
        self::assertSame([], $this->publisher->events, 'A read that finds nothing new tells no page.');
        self::assertSame('warning', $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcomeKind);
        $card = parent::followUps()->nextReads([1])->getValue();
        self::assertSame([], $card, 'The stopped follow-up gives the card no next read, as before.');

        $this->betweenDue(180);
        $this->orders->catchUp();
        self::assertSame(1, $this->service()->run());

        self::assertSame(0, $this->owed(), 'The server shows every file in the new order, so the follow-up ends.');
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame(['', ''], [$change?->outcome, $change?->outcomeKind]);
        self::assertSame([['topic' => MercureTopics::tasks(), 'event' => (new ProviderMatchesChangedEvent([1], redraw: true))->toArray()]], $this->publisher->events);
        self::assertLessThanOrEqual($owedAt, time(), 'The test ran before the owed read 5 minutes after the change.');
    }

    /**
     * A series that holds a copy of an episode, a second file Plex plays on the episode's item, is
     * counted at a read between the owed reads as at an owed read: both find the same files still
     * waiting, and the copy adds no file to them, because it waits or moves with the item that plays it.
     */
    public function testASeriesWithACopyCountsTheSameAtAReadBetweenAsAtAnOwedRead(): void
    {
        $this->dbFile(1022, 102, 'S01E02 - 720p.mkv', 5102);
        $shown = $this->orders->shown['900'];
        $shown[1] = new ServerEpisode('5102', 1, 2, 'plex://b', 'Title of plex://b', paths: ['/data/Some Show/S01E02.mkv', '/data/Some Show/S01E02 - 720p.mkv']);
        $this->orders->shown['900'] = array_values($shown);
        $this->setLagging();
        self::assertSame(1, $this->service()->run(), 'The read a minute after the change finds the files not moved.');
        $first = $this->waitingLabels();
        self::assertNotSame([], $first);
        self::assertSame(count($first), count(array_unique($first)), 'The copy adds no file to those that wait.');
        $this->exec('CREATE TABLE runtime.kept_follow_up AS SELECT * FROM runtime.mediaserver_order_follow_ups');
        $this->moveFiles(['5102']);

        $this->betweenDue(120);
        self::assertSame(1, $this->service()->run());
        $between = $this->waitingLabels();

        $this->exec('DELETE FROM runtime.mediaserver_order_follow_ups');
        $this->exec('INSERT INTO runtime.mediaserver_order_follow_ups SELECT * FROM runtime.kept_follow_up');
        $this->due();
        self::assertSame(1, $this->service()->run());

        self::assertSame($this->waitingLabels(), $between, 'A read between and an owed read find the same files waiting.');
        self::assertNotContains('S01E02 Two', $between, 'The episode whose item plays the copy moved, with both its files.');
        self::assertSame(count($first) - 1, count($between));
    }

    /**
     * The files of the series' follow-up that still wait, by their labels.
     *
     * @return list<string>
     */
    private function waitingLabels(): array
    {
        $text = $this->db->querySingle('SELECT waiting_json FROM runtime.mediaserver_order_follow_ups');
        self::assertIsString($text);
        $kept = json_decode($text, true);
        self::assertIsArray($kept);
        self::assertIsArray($kept['files'] ?? null);

        return array_values(array_map(static fn(mixed $file): string => is_array($file) ? RowCast::string($file['label'] ?? null) : '', $kept['files']));
    }

    /** While the server is still applying the order, the card names the owed read 5 minutes after the change, not a read between. */
    public function testTheCardNamesTheOwedReadNotAReadBetween(): void
    {
        $this->setLagging();
        $this->moveFiles(['5102']);
        self::assertSame(1, $this->service()->run());
        self::assertSame(120, $this->nextReadAfterChange());

        $next = $this->applying()[1] ?? [];

        self::assertNotSame([], $next);
        foreach ($next as $at) {
            self::assertGreaterThanOrEqual(time() + \App\Config\SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[1] - 5, $at);
        }
    }

    /** A server that moves files again after the card stopped waiting for them has the card say Updating again. */
    public function testFilesTheServerMovesAfterTheCardStoppedWaitingShowUpdatingAgain(): void
    {
        $this->setLagging();
        $this->service()->run();
        self::assertSame([], $this->applying());
        $this->due();
        $this->moveFiles(['5102']);

        self::assertSame(1, $this->service()->run());

        self::assertSame([1], array_keys($this->applying()));
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame(
            ['Plex is still applying the new order, so Tabularr reads the series again 15 minutes after the change', ''],
            [$change?->outcome, $change?->outcomeKind],
        );
    }

    /**
     * A server whose list of waiting files shrinks between the reads Set Episode Order makes soon
     * after its change is still applying the order, so the card says Updating after the read a
     * minute after the change.
     */
    public function testASeriesWhoseWaitingFilesShrinkBetweenTheSoonReadsStaysUpdating(): void
    {
        $this->setLagging(due: false);
        $clock = $this->soonClock();
        $wait = function (float $seconds) use ($clock): void {
            $clock['wait']($seconds);
            if ($clock['waited']() >= 45.0) {
                $this->moveFiles(['5102']);
            }
        };

        $done = $this->service()->readSoon($this->connection(), [1], static function (): void {}, static fn(): bool => false, $clock['now'], $wait);

        self::assertEquals(new OrderSoonReads(), $done, 'The server is still applying the order, as the run\'s line says.');
        self::assertSame([1], array_keys($this->applying()));
    }

    /**
     * The files the server's own list of the order puts at another episode stay named after the
     * last file that waited shows, and so does the warning tone that Set in Media Servers draws their
     * row in, because a person has to look at those files whatever the reads found.
     */
    public function testTheNamedFilesKeepTheirWarningToneAfterTheWaitEnds(): void
    {
        $this->orders->order = 'tvdbDvd';
        $this->orders->lists['tvdbAiring'] = ['S01E01' => 'plex://new-a'];
        $this->orders->lags = true;
        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbAiring')], false, false), static function (): void {}, static fn(): bool => false);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame('warning', $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue()?->outcomeKind, 'The run draws the named files in the warning tone.');
        $this->due();
        $this->orders->catchUp();

        self::assertSame(1, $this->service()->run());

        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertNotNull($change);
        self::assertStringStartsWith("Plex's list of this order puts 3 files at another episode or leaves them out", $change->outcome);
        self::assertSame('warning', $change->outcomeKind);
    }

    /**
     * A server that stops answering after it took the order ends the wait at the last owed read, as a
     * read of its episodes that fails does, because the card says the server is still applying the order
     * while a follow-up waits, and a server that never answers again would keep it saying so for good.
     */
    public function testAServerThatDoesNotAnswerEndsTheWaitAtTheLastRead(): void
    {
        $this->setLagging();
        $this->orders->away = true;

        foreach ([1, 2] as $read) {
            self::assertSame(0, $this->service()->run());
            self::assertSame(1, $this->owed(), 'The series waits for the next read after read ' . $read . '.');
            $this->due();
        }
        $this->service()->run();

        self::assertSame(0, $this->owed(), 'The last owed read ends the wait.');
        self::assertSame([['topic' => MercureTopics::tasks(), 'event' => (new ProviderMatchesChangedEvent([1], redraw: true))->toArray()]], $this->publisher->events, 'The card counts the files again.');
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertNotNull($change);
        self::assertSame('Plex still shows 3 files elsewhere than its list of this order puts them: S01E02 Two, S02E01 Three, and S02E02 Four', $change->outcome);
        self::assertSame('warning', $change->outcomeKind);
    }

    /**
     * The Updating spinner clears as soon as the server is done, not at the first owed read a minute
     * later. Set Episode Order reads the series again 5 seconds after its change, and a
     * server done by then ends the wait at that read, which has every open page draw the card again.
     */
    public function testASeriesTheServerShowsBy5SecondsEndsItsWaitAtTheReadThen(): void
    {
        $this->setLagging(due: false);
        $this->orders->catchUp();
        $clock = $this->soonClock();
        $this->logger = $spy = new SpyLogger();

        $done = $this->service()->readSoon($this->connection(), [1], static function (): void {}, static fn(): bool => false, $clock['now'], $clock['wait']);

        self::assertSame([1], $done->shown);
        self::assertSame(0, $this->owed(), 'Nothing waits any more.');
        self::assertEqualsWithDelta(5.0, $clock['waited'](), 1.0, 'The run read the series 5 seconds after its change.');
        self::assertSame([
            ['topic' => MercureTopics::tasks(), 'event' => (new ProviderMatchesChangedEvent([1], redraw: true, applying: true))->toArray()],
            ['topic' => MercureTopics::tasks(), 'event' => (new ProviderMatchesChangedEvent([1], redraw: true))->toArray()],
        ], $this->publisher->events, 'Every page, the one that started the run too, draws the card into Updating, and draws it again at the read that finds the server done.');
        $change = $this->changes()->find(2, 'server-a', $this->orders->guid)->getValue();
        self::assertSame('', $change?->outcome, 'The kept outcome names no wait.');
        self::assertContains('Plex shows Some Show in the new order 5 seconds after the change.', $spy->messagesAt(LogLevel::Info), 'The run\'s log says which read found the server done.');
    }

    /**
     * A server that does not show the new order by the read a minute after the change keeps the reads 5
     * and 15 minutes after it, which Finish Media Server Reads makes, and the run reads it no more.
     */
    public function testASeriesStillUpdatingAfterAMinuteKeepsTheOwedReads(): void
    {
        $this->setLagging(due: false);
        $clock = $this->soonClock();

        $done = $this->service()->readSoon($this->connection(), [1], static function (): void {}, static fn(): bool => false, $clock['now'], $clock['wait']);

        self::assertSame([], $done->shown);
        self::assertEqualsWithDelta(60.0, $clock['waited'](), 1.0, 'The last read is a minute after the change.');
        self::assertSame([1, 1], [$this->owed(), (int) $this->db->querySingle('SELECT reads FROM runtime.mediaserver_order_follow_ups')], 'The read a minute after the change is the first owed read.');
        self::assertSame(0, $this->service()->run(), 'Finish Media Server Reads reads it next 5 minutes after the change, not now.');
    }

    /**
     * A run asked to stop, because another Set Episode Order waits, it was canceled, or its time ran
     * out, leaves the series to Finish Media Server Reads, and moves the first owed read back from the
     * hold to a minute after the change, so the read comes when the run's line says it does.
     */
    public function testARunThatStopsLeavesTheSeriesToFinishMediaServerReadsAMinuteAfterTheChange(): void
    {
        $this->setLagging(due: false);
        $clock = $this->soonClock();
        $setAt = DbClock::parse(RowCast::string($this->db->querySingle('SELECT set_at FROM runtime.mediaserver_order_follow_ups'))) ?? 0;

        $done = $this->service()->readSoon($this->connection(), [1], static function (): void {}, static fn(): bool => true, $clock['now'], $clock['wait']);

        self::assertEquals(new OrderSoonReads(), $done);
        self::assertSame(1, $this->owed());
        self::assertSame(0, (int) $this->db->querySingle('SELECT reads FROM runtime.mediaserver_order_follow_ups'), 'No read was made.');
        self::assertSame(
            DbClock::fromTimestamp($setAt + 60),
            RowCast::string($this->db->querySingle('SELECT next_read_at FROM runtime.mediaserver_order_follow_ups')),
            'Finish Media Server Reads reads the series a minute after its change, not 90 seconds after it.',
        );
    }

    /**
     * While Set Episode Order reads a series soon after its change, the card names the run's next
     * read, not the first owed read the run holds past the minute, and once the run stopped, the
     * first owed read a minute after the change.
     */
    public function testTheCardNamesTheRunsNextReadWhileTheRunReads(): void
    {
        $setAt = 1_000_000;
        $held = $setAt + 60 + SettingsRegistry::MEDIASERVER_ORDER_FOLLOW_UP_HOLD_SECONDS;

        self::assertSame($setAt + 5, OrderFollowUps::readAgainAt($setAt, $held, 0, $setAt + 1));
        self::assertSame($setAt + 15, OrderFollowUps::readAgainAt($setAt, $held, 0, $setAt + 6));
        self::assertSame($setAt + 60, OrderFollowUps::readAgainAt($setAt, $held, 0, $setAt + 31));
        self::assertSame($setAt + 60, OrderFollowUps::readAgainAt($setAt, $held, 0, $setAt + 75), 'A run past its last read names that read.');
        self::assertSame($setAt + 60, OrderFollowUps::readAgainAt($setAt, $setAt + 60, 0, $setAt + 10), 'A run that stopped leaves the first owed read.');
        self::assertSame($setAt + 300, OrderFollowUps::readAgainAt($setAt, $setAt + 300, 1, $setAt + 70), 'After the first owed read, the next one.');
    }

    /**
     * A clock that starts now and moves only when the run waits.
     *
     * @return array{now: \Closure(): float, wait: \Closure(float): void, waited: \Closure(): float}
     */
    private function soonClock(): array
    {
        $start = (float) time();
        $at = $start;

        return [
            'now'    => static function () use (&$at): float {
                return $at;
            },
            'wait'   => static function (float $seconds) use (&$at): void {
                $at += $seconds;
            },
            'waited' => static function () use (&$at, $start): float {
                return $at - $start;
            },
        ];
    }

    public function testNothingIsReadBeforeItsTime(): void
    {
        $this->setLagging(due: false);

        self::assertSame(0, $this->service()->run(), 'The first read falls due a minute after the change.');
        self::assertSame(1, $this->owed());
    }

    /** Sets the order on a server that has not moved the episodes when the run reads them, and makes its first read due. */
    private function setLagging(bool $due = true): void
    {
        $this->orders->lags = true;
        $ran = $this->runner()->run($this->connection(), new OrderRequest([1 => self::wish('order:tvdbDvd')], false, false), static function (): void {}, static fn(): bool => false);
        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(1, $this->owed());
        if ($due) {
            $this->due();
        }
    }

    /**
     * The series' next reads by connection while the card says Updating, as the Episode Matching card
     * reads them.
     *
     * @return array<int, array<int, int>>
     */
    private function applying(): array
    {
        $next = $this->followUps()->nextReads([1]);
        self::assertTrue($next->isSuccess(), $next->getMessage());

        return $next->getValue();
    }

    /**
     * Has the lagging server show these files in the order it took, and every other file as it
     * shows it now.
     *
     * @param list<string> $remoteIds
     */
    private function moveFiles(array $remoteIds): void
    {
        $before = $this->orders->shown['900'];
        $this->orders->catchUp();
        $this->orders->shown['900'] = array_map(
            static fn(ServerEpisode $now, ServerEpisode $moved): ServerEpisode => in_array($now->remoteId, $remoteIds, true) ? $moved : $now,
            $before,
            $this->orders->shown['900'],
        );
    }

    /** Makes the next owed read due, as the time of it passing does, past every read between. */
    private function due(): void
    {
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET next_read_at = '2000-01-01 00:00:00', waiting_json = json_remove(waiting_json, '$.owedAt')");
    }

    /**
     * Makes the read between two owed reads `$seconds` after the change due, as the time of it passing
     * does, by moving the change that far back, while the owed read is still to come.
     */
    private function betweenDue(int $seconds): void
    {
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET next_read_at = '2000-01-01 00:00:00', set_at = '" . DbClock::fromTimestamp(time() - $seconds) . "'");
    }

    /** How many seconds after the change the follow-up's next read is due. */
    private function nextReadAfterChange(): int
    {
        $row = $this->db->querySingle('SELECT set_at, next_read_at FROM runtime.mediaserver_order_follow_ups', true);
        self::assertIsArray($row);

        return (int) (DbClock::parse(RowCast::string($row['next_read_at'] ?? null)) - DbClock::parse(RowCast::string($row['set_at'] ?? null)));
    }

    private function owed(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_follow_ups');
    }

    private function service(): OrderFollowUps
    {
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturnCallback(function (mixed $service, array $paths, MediaServerSyncRequest $request): array {
            $this->synced[] = $request->pendingTitlePaths['plex-1'] ?? [];

            return [];
        });

        return new OrderFollowUps(
            parent::followUps(),
            $this->orderServers(),
            $this->targets(),
            $this->planner(),
            $this->changes(),
            $this->connectionRows(),
            $sync,
            new ResultHandler($this->logger),
            $this->publisher = new RecordingMercurePublisher(),
        );
    }

    private static function wish(string $text): OrderWish
    {
        $wish = OrderWish::of($text);
        self::assertNotNull($wish);

        return $wish;
    }
}
