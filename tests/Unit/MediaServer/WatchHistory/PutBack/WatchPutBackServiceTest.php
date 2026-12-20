<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory\PutBack;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionsNotRead;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\Notify\LibraryScanAnswer;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackContents;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackOutcome;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackPart;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackStart;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchState;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\WatchHistoryDatabaseTest;

/** Saves and puts back around a rename, against the real schema, real ledgers, and a media server in memory. */
#[CoversClass(WatchPutBackService::class)]
#[CoversClass(WatchPutBackLedger::class)]
#[CoversClass(WatchPutBackLedgers::class)]
#[CoversClass(WatchPutBackContents::class)]
#[CoversClass(WatchPutBackPart::class)]
final class WatchPutBackServiceTest extends WatchHistoryDatabaseTest
{
    /** Why the connection is paused now, '' while it is not. */
    private string $paused = '';

    private const string SHOW = '/tv/Some Show';

    private SettableMonotonicClock $clock;

    private MediaServerNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SettableMonotonicClock();
        $this->notifier = self::createStub(MediaServerNotifier::class);
        $this->allowed = [ConnectionChange::WatchHistory];
    }

    public function testAMarkFollowsItsFileAndTheOneTheNumberHeldIsCleared(): void
    {
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::never())->method('askToScanTitles');
        $this->notifier = $notifier;
        // S02E01 was watched twice and S01E02 was started. After the rename the server shows the
        // marks of the numbers, so the file that takes S01E02 looks started.
        $this->server->mark('1', '5201', new WatchState(true, 2, 100));
        $this->server->mark('1', '5102', new WatchState(positionMs: 600_000));
        $ledger = $this->begun();
        $this->rename($ledger, 'S01E02.mkv', 'S01E04.mkv', '5102', '5104', 4);
        $this->rename($ledger, 'S02E01.mkv', 'S01E02.mkv', '5201', '5102', 2);
        self::assertEquals(new WatchState(positionMs: 600_000), $this->server->states['1']['5102']);
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 2, 0], [$this->server->states['1']['5102']->watched, $this->server->states['1']['5102']->plays, $this->server->states['1']['5102']->positionMs]);
        self::assertSame(600_000, $this->server->states['1']['5104']->positionMs);
        self::assertSame([], $this->ledgers()->waiting(), 'What is put back is owed no more.');
    }

    /**
     * A series folder renamed whole, which Jellyfin 10.11.11 and Emby 4.9.5 take as a new series item
     * with new episode items, is put back through the series the server holds at the new folder, as
     * on lab guest 1558, where the put-back read only the series item the save named, which was gone,
     * and waited 30 minutes for files it could not see (806).
     */
    public function testAFolderTheServerTookAsANewSeriesIsPutBackThroughTheSeriesAtItsNewFolder(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 3, 100));
        $this->server->mark('1', '5102', new WatchState(positionMs: 600_000));
        $ledger = $this->begun();
        self::assertTrue($ledger->title(self::SHOW . ' (2002)') && $ledger->movingFolder(self::SHOW, self::SHOW . ' (2002)'));
        foreach (array_keys($this->server->items) as $id) {
            $item = $this->server->items[$id];
            unset($this->server->items[$id]);
            $this->server->add('9' . $id, str_replace('/data/Some Show/', '/data/Some Show (2002)/', $item['paths'][0]), (int) $item['season'], (int) $item['episode'], $item['name'], series: '950');
        }
        $this->server->seriesFolders['950'] = '/data/Some Show (2002)';
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 3], [$this->server->state('1', '95101')->watched, $this->server->state('1', '95101')->plays]);
        self::assertSame(600_000, $this->server->state('1', '95102')->positionMs);
        self::assertSame([], $this->ledgers()->waiting(), 'What is put back is owed no more.');
    }

    public function testAMarkTheServerDropsAfterwardsIsPutBackAgain(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $dropped = false;

        $this->putBack(pause: function () use (&$dropped): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if (!$dropped && isset($this->server->states['1']['5105'])) {
                $dropped = true;
                unset($this->server->states['1']['5105']);
            }
        });

        self::assertTrue($dropped);
        self::assertTrue($this->server->states['1']['5105']->watched);
        self::assertSame(['Robin 5105', 'Robin 5105'], $this->server->writes);
    }

    public function testAMarkOnANumberNoFileHeldAnyMoreIsCleared(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        // The file that was watched leaves, and an unwatched one takes its number and its mark.
        $this->rename($ledger, 'S01E01.mkv', 'S01E09.mkv', '5101', '5109', 9);
        $this->rename($ledger, 'S02E02.mkv', 'S01E01.mkv', '5202', '5101', 1);
        $ledger->release();

        $this->putBack();

        self::assertTrue($this->server->states['1']['5109']->watched);
        self::assertFalse($this->server->states['1']['5101']->watched);
    }

    public function testAnotherSeriesIsNotTouched(): void
    {
        $this->server->add('7001', '/data/Other/Other S01E01.mkv', 1, 1, 'Other', series: '901');
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $this->server->mark('1', '7001', new WatchState(true, 1, 100));
        $ledger->release();

        $this->putBack();

        self::assertTrue($this->server->states['1']['7001']->watched);
    }

    public function testItWaitsUntilTheServerListsTheFilesAndHoldsStillAndAsksForAScanOnce(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $this->notifier = $notifier;
        $notifier->expects(self::once())->method('askToScanTitles')->with('plex-1', [self::SHOW])->willReturn([self::SHOW => LibraryScanAnswer::Sent]);
        $looks = 0;

        $outcome = $this->putBack(pause: function () use (&$looks): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if (++$looks === 40) {
                $this->server->add('5201', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed', key: '5105');
            }
        }, moved: true);

        self::assertSame([], $outcome->problems);
        self::assertGreaterThan(40 + SettingsRegistry::WATCH_PUT_BACK_ALIKE_ANSWERS, $looks);
        self::assertTrue($this->server->states['1']['5105']->watched);
    }

    /**
     * The line that says the server is asked again is written only when the request went out, so a
     * library scan that a server in an outage did not take is not told as one that was sent.
     *
     * @return iterable<string, array{LibraryScanAnswer, bool}>
     */
    public static function askedAgain(): iterable
    {
        yield 'sent' => [LibraryScanAnswer::Sent, true];
        yield 'the server is away' => [LibraryScanAnswer::ServerAway, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('askedAgain')]
    public function testTheLineThatAsksAgainIsWrittenOnlyWhenTheRequestWentOut(LibraryScanAnswer $asked, bool $written): void
    {
        $spy = new \Tests\Support\Logging\SpyLogger();
        $this->logger = $spy;
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $this->notifier = $notifier;
        $notifier->expects(self::once())->method('askToScanTitles')->willReturn([self::SHOW => $asked]);
        $looks = 0;

        $this->putBack(pause: function () use (&$looks): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if (++$looks === 40) {
                $this->server->add('5201', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed', key: '5105');
            }
        }, moved: true);

        $lines = array_map(static fn(array $entry): string => is_array($entry['message']) ? implode(' ', $entry['message']) : $entry['message'], $spy->entries);
        self::assertSame($written, in_array('Asking Plex for a library scan of the renamed series again.', $lines, true), implode("\n", $lines));
    }

    /**
     * A server that waits longer before it reads a folder is asked again only after that wait and a
     * margin, because Emby starts its wait over on each request, and the marks are compared again
     * only after it, because Jellyfin reads the series again about its wait after they are written.
     */
    public function testAServerThatWaitsLongerIsAskedAgainAndComparedAgainOnlyAfterItsWait(): void
    {
        $this->exec("UPDATE connections SET properties_json = '{\"mediaserver.folder_read_wait\": 300}' WHERE config_key = 'plex-1'");
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $began = $this->clock->now();
        $askedAt = null;
        $notifier = $this->createMock(MediaServerNotifier::class);
        $this->notifier = $notifier;
        $notifier->expects(self::once())->method('askToScanTitles')->willReturnCallback(function () use (&$askedAt): array {
            $askedAt = $this->clock->now();

            return [self::SHOW => LibraryScanAnswer::Sent];
        });
        $looks = 0;
        $writtenAt = [];

        $this->putBack(pause: function () use (&$looks, &$writtenAt): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if (++$looks === 80) {
                $this->server->add('5201', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed', key: '5105');
            }
            if (count($this->server->writes) > count($writtenAt)) {
                $writtenAt[] = $this->clock->now();
            }
        }, moved: true);

        self::assertNotNull($askedAt);
        self::assertGreaterThanOrEqual(300 + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $askedAt - $began);
        self::assertGreaterThanOrEqual(300 + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $this->clock->now() - ($writtenAt[0] ?? $this->clock->now()), 'The marks are compared again after the wait.');
    }

    /** Emby goes by an NFO that says an old number, and shows two files as one episode. */
    public function testAFileTheServerListsNoMoreHoldsTheOthersUpForAWhileAlone(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->moving(self::SHOW . '/S01E02.mkv', self::SHOW . '/S01E06.mkv');
        unset($this->server->items['5102'], $this->server->states['1']['5102']);
        $ledger->release();
        $began = $this->clock->now();

        $outcome = $this->putBack(moved: true);

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertTrue($this->server->states['1']['5105']->watched);
        self::assertSame(1, $outcome->reports[0]['report']->total('not_found'));
        self::assertGreaterThanOrEqual(SettingsRegistry::WATCH_PUT_BACK_PARTIAL_SECONDS, $this->clock->now() - $began);
        self::assertLessThan(2 * SettingsRegistry::WATCH_PUT_BACK_PARTIAL_SECONDS, $this->clock->now() - $began);
    }

    /** A server that reads the series anew lists nothing of it for a while. */
    public function testAServerThatListsNothingIsNotOneThatListsTheRest(): void
    {
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $this->server->items = [];

        self::assertSame(['Plex did not list the files in time.'], $this->putBack(moved: true)->problems);
    }

    public function testAServerThatNeverListsTheFilesIsTriedAgainAndThenLeftToAPerson(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $pause = function (): void {
            $this->clock->advance(60);
        };

        for ($try = 1; $try < SettingsRegistry::WATCH_PUT_BACK_TRIES; $try++) {
            $outcome = $this->putBack(pause: $pause, moved: true);
            self::assertSame([['Plex did not list the files in time.'], true], [$outcome->problems, $outcome->again]);
        }
        self::assertFalse($this->putBack(pause: $pause, moved: true)->again);

        self::assertSame([], $this->ledgers()->waiting());
        self::assertSame([], $this->server->writes);
        self::assertCount(1, (new WatchHistoryStore($this->logger))->saves(), 'The save is still there to restore.');
    }

    /**
     * A server Tabularr does not ask for a library scan, as where Scan Requests is off, is not waited
     * for past the one look that would ask it again. The message says that its marks are saved and
     * what to do, the ledger stays for it however many tasks took it up, no other run on the series
     * has to wait, and the marks go back once the server lists the files. Before 818 each of three
     * tries waited 30 minutes (811 on lab guest 1565), and then the ledger went.
     */
    public function testAServerThatIsNotAskedIsNotWaitedForAndGetsItsMarksOnceItListsTheFiles(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $this->answering([self::SHOW => LibraryScanAnswer::ScanRequestsOff]);
        $sentence = 'Plex does not list the renamed files of Some Show, because ' . NameMark::fromStars('*Scan Requests* is set to *Off*') . ' in its connection. The watch history is saved. Scan the library in Plex, and Tabularr puts the watch history back once the files are listed.';
        $began = $this->clock->now();

        $outcome = $this->putBack(moved: true);

        self::assertSame([[$sentence], false, []], [$outcome->problems, $outcome->again, $outcome->reports]);
        self::assertLessThanOrEqual(SettingsRegistry::WATCH_PUT_BACK_ASK_AFTER_SECONDS + SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS, $this->clock->now() - $began);
        for ($run = 1; $run <= SettingsRegistry::WATCH_PUT_BACK_TRIES; $run++) {
            $began = $this->clock->now();
            self::assertSame([$sentence], $this->putBackParked()->problems, 'A later run names the server again.');
            self::assertEqualsWithDelta(0, $this->clock->now() - $began, 0.1, 'and does not wait for it.');
        }
        self::assertTrue($this->service()->free([self::SHOW])->isSuccess(), 'Nothing else has to wait for a server nobody asks.');
        self::assertSame([], $this->server->writes);
        self::assertFalse($this->service()->listsWhatItWaitedFor($this->parked()));

        unset($this->server->items['5201']);
        $this->server->add('5105', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed');
        self::assertTrue($this->service()->listsWhatItWaitedFor($this->parked()));
        $outcome = $this->putBackParked();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertTrue($this->server->states['1']['5105']->watched);
        self::assertSame([], $this->ledgers()->waiting());
    }

    /**
     * Emby names no key of a mark, so each item stands under its own id, and the one file of a series
     * that two libraries hold stands under another key in each, which says nothing about their episode orders. Its marks go back
     * by file in both libraries (Emby 4.9.5, guest 1572, 2026-12-20).
     */
    public function testASeriesInTwoLibrariesThatEachKeepTheirOwnStateIsPutBackByFile(): void
    {
        foreach (['5101' => 'S01E01', '5102' => 'S01E02', '5201' => 'S02E01'] as $key => $name) {
            $this->server->add('6' . substr((string) $key, 1), '/data/Some Show/' . $name . '.mkv', (int) $name[2], (int) $name[5], 'Episode', series: '901', library: '2');
        }
        $this->server->mark('1', '5201', new WatchState(true, 2, 100));
        $this->server->mark('1', '6201', new WatchState(true, 3, 100));
        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show', '901' => 'Some Show']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());
        $ledger = $begun->getValue()->ledger;
        self::assertNotNull($ledger);
        $ledger->moving(self::SHOW . '/S02E01.mkv', $this->real('S01E05.mkv'));
        $ledger->release();
        unset($this->server->items['5201'], $this->server->items['6201']);
        $this->server->add('5105', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed');
        $this->server->add('6105', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed', series: '901', library: '2');

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame(0, $outcome->reports[0]['report']->total('not_found'));
        self::assertSame([2, 3], [$this->server->states['1']['5105']->plays, $this->server->states['1']['6105']->plays]);
    }

    /**
     * A library that had not read an earlier rename when the marks were saved lists other file names than
     * the other library, so each file was one item then and is two now. Each mark goes to the file's item
     * in its own library (Emby 4.9.5, guest 1572, 2026-12-20).
     */
    public function testAMarkGoesToTheItemOfItsOwnLibraryWhereTheOtherListedTheFileElsewhere(): void
    {
        $this->server->add('6105', '/data/Some Show/S01E05.mkv', 1, 5, 'Listed ahead', series: '901', library: '2');
        $this->server->mark('1', '5201', new WatchState(true, 2, 100));
        $this->server->mark('1', '6105', new WatchState(true, 3, 100));
        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show', '901' => 'Some Show']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());
        $ledger = $begun->getValue()->ledger;
        self::assertNotNull($ledger);
        $ledger->moving(self::SHOW . '/S02E01.mkv', $this->real('S01E05.mkv'));
        $ledger->release();
        unset($this->server->items['5201']);
        $this->server->add('5105', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed');

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame(0, $outcome->reports[0]['report']->total('not_found'));
        self::assertSame([2, 3], [$this->server->states['1']['5105']->plays, $this->server->states['1']['6105']->plays]);
    }

    /**
     * A server of which one library lists the new names and another still the old ones has not read the
     * rename to its end, so the task is not started for it again (Plex, guest 1572, 2026-12-20).
     */
    public function testAServerWhoseOtherLibraryStillListsTheOldNamesIsWaitedForOn(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $this->answering([self::SHOW => LibraryScanAnswer::HoldsLibraryFolder]);
        self::assertCount(1, $this->putBack(moved: true)->problems);

        $this->server->add('5105', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed');
        self::assertFalse($this->service()->listsWhatItWaitedFor($this->parked()));
        unset($this->server->items['5201']);
        self::assertTrue($this->service()->listsWhatItWaitedFor($this->parked()));
    }

    /**
     * Of two series of one run, one in a folder the server is asked to scan and one it is not, the
     * first is waited for and put back, and the second alone is kept. A later run puts back the second
     * alone, so a mark a person took away from the first since then stays away.
     */
    public function testTheTitlesTheServerWasAskedAboutArePutBackWhileTheOthersWait(): void
    {
        $this->twoSeries();
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->beginBoth()->ledger;
        self::assertNotNull($ledger);
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->moving(self::OTHER . '/Other S01E01.mkv', self::OTHER . '/Other S01E02.mkv');
        $ledger->release();
        $this->answering([self::SHOW => LibraryScanAnswer::HoldsLibraryFolder, self::OTHER => LibraryScanAnswer::Sent]);
        $looks = 0;

        $outcome = $this->putBack(pause: function () use (&$looks): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if (++$looks === 60) {
                unset($this->server->items['7001']);
                $this->server->add('7002', '/data/Other/Other S01E02.mkv', 1, 2, 'Other', series: '901');
            }
        }, moved: true);

        self::assertCount(1, $outcome->problems);
        self::assertStringContainsString('the renamed files of Some Show, because another folder of the same library lies inside the series folder, and Tabularr does not ask for a library scan of such a folder. The watch history is saved.', $outcome->problems[0]);
        self::assertTrue($this->server->states['1']['7002']->watched, 'The series the server was asked about is put back.');
        self::assertGreaterThan(60, $looks);

        unset($this->server->states['1']['7002'], $this->server->items['5201']);
        $this->server->add('5105', '/data/Some Show/S01E05.mkv', 1, 5, 'Renamed');
        self::assertTrue($this->service()->listsWhatItWaitedFor($this->parked()));
        self::assertSame([], $this->putBackParked()->problems);

        self::assertTrue($this->server->states['1']['5105']->watched);
        self::assertArrayNotHasKey('7002', $this->server->states['1'], 'What was put back before is not put back again.');
        self::assertSame([], $this->ledgers()->waiting());
    }

    /** A server that could not be reached when it was to be asked is waited for as before, and tried again. */
    public function testAServerThatWasAwayWhenItWasToBeAskedIsWaitedFor(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $this->answering([self::SHOW => LibraryScanAnswer::ServerAway]);
        $began = $this->clock->now();

        $outcome = $this->putBack(moved: true);

        self::assertSame([['Plex did not list the files in time.'], true], [$outcome->problems, $outcome->again]);
        self::assertGreaterThanOrEqual(SettingsRegistry::WATCH_PUT_BACK_WAIT_SECONDS, $this->clock->now() - $began);
    }

    /** A rename of a series whose history waits for such a server takes that history over, as any other that is owed. */
    public function testARenameTakesOverAHistoryThatWaitsForAServerThatIsNotAsked(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $this->answering([self::SHOW => LibraryScanAnswer::NoLibrary]);
        $this->putBack(moved: true);
        self::assertTrue($this->parked()->isParked());

        $undo = $this->begin();
        self::assertNotNull($undo->ledger);
        self::assertSame([], $undo->saved, 'The first save is still what people watched.');
        $undo->ledger->moving(self::SHOW . '/S01E05.mkv', self::SHOW . '/S02E01.mkv');
        self::assertFalse($undo->ledger->contents()->isParked(), 'A new rename is put back by a task of its own.');
        $undo->ledger->release();
        $this->putBack(moved: true);

        self::assertTrue($this->server->states['1']['5201']->watched);
        self::assertSame([], $this->ledgers()->waiting());
    }

    /**
     * Plex lists every file of a series renamed whole at its new folder and one of them at the old folder
     * too, for good, because that video has an identical copy elsewhere. The put-back has Plex drop the
     * old path once two looks in a row saw it so, and does not wait out its 30 minutes (806, 818).
     */
    public function testAnOldPathTheServerKeepsBesideTheNewOneIsDropped(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $begun = $this->service()->begin([self::SHOW, '/tv/Renamed Show'], ['plex-1' => ['900' => 'Some Show']], 'Rename Title Folders from Template');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());
        $ledger = $begun->getValue()->ledger;
        self::assertNotNull($ledger);
        $ledger->movingFolder(self::SHOW, '/tv/Renamed Show');
        $ledger->release();
        foreach ($this->server->items as $id => $item) {
            $this->server->items[$id]['paths'] = array_map(static fn(string $path): string => str_replace('/Some Show/', '/Renamed Show/', $path), $item['paths']);
        }
        $this->server->items['5201']['paths'][] = '/data/Some Show/S02E01.mkv';
        $asked = [];
        $looks = 0;
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::never())->method('askToScanTitles');
        $notifier->method('dropLeftFolder')->willReturnCallback(function (string ...$ask) use (&$asked, &$looks): bool {
            $asked[] = [...$ask, $looks];

            return true;
        });
        $this->notifier = $notifier;

        $outcome = $this->putBack(pause: function () use (&$looks): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if (++$looks === 4) {
                $this->server->items['5201']['paths'] = ['/data/Renamed Show/S02E01.mkv'];
            }
        }, moved: true);

        self::assertSame([['plex-1', self::SHOW, '/tv/Renamed Show', 1]], $asked);
        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertTrue($this->server->states['1']['5201']->watched);
    }

    /** @param array<string, LibraryScanAnswer> $answers what the server answers for each title it is asked to scan */
    private function answering(array $answers): void
    {
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('askToScanTitles')->willReturnCallback(static fn(string $connectionId, array $titlePaths): array => array_filter($answers, static fn(string $title): bool => in_array($title, $titlePaths, true), ARRAY_FILTER_USE_KEY));
        $this->notifier = $notifier;
    }

    /** What the one ledger says. */
    private function parked(): WatchPutBackContents
    {
        foreach (glob($this->directory() . '/*.ledger') ?: [] as $path) {
            $this->age($path);
        }
        $ledgers = $this->ledgers()->waiting();
        self::assertCount(1, $ledgers);
        $contents = $ledgers[0]->contents();
        $ledgers[0]->release();

        return $contents;
    }

    /** Another task takes the one ledger up, with nothing written to it in between. */
    private function putBackParked(): WatchPutBackOutcome
    {
        self::assertTrue($this->parked()->isParked());
        $put = $this->service()->putBack($this->ledgers()->waiting()[0], 42, static fn(): bool => false, static fn(string $what): null => null, function (): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
        }, $this->reach()->notRead());
        self::assertTrue($put->isSuccess());

        return $put->getValue();
    }

    public function testAStoppedPutBackIsKeptForNothing(): void
    {
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();

        $outcome = $this->putBack(stop: static fn(): bool => true, moved: true);

        self::assertSame([[], false], [$outcome->reports, $outcome->again]);
        self::assertSame([], $this->ledgers()->waiting());
    }

    public function testWithoutThePermissionHistoryIsSavedAndNothingIsOwed(): void
    {
        $this->allowed = [];
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));

        $start = $this->begin();

        self::assertNull($start->ledger);
        self::assertSame([['Plex'], ['Plex']], [$start->saved, $start->notPermitted]);
        self::assertCount(1, (new WatchHistoryStore($this->logger))->saves());
    }

    public function testAPermissionTurnedOffWhileItRanSaysWhoseItIs(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');
        $ledger->release();
        $this->allowed = [];

        self::assertSame(
            ["Allow Writing Watch History was turned off in Tabularr's Plex connection. The saved history is in " . NameMark::of(SettingsPath::Backups->value) . "."],
            $this->putBack(moved: true)->problems,
        );
    }

    public function testAServerThatDoesNotAnswerStopsTheRun(): void
    {
        $this->server->silent = ['1', '2'];

        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show']], 'Rename Files to Episode Order');

        self::assertTrue($begun->isFailure());
        self::assertSame([], $this->ledgers()->waiting());
    }

    /** Robin, whom the server lists first, sees another library alone. */
    public function testASeriesIsReadAsAnAccountThatSeesIt(): void
    {
        $this->server->hides = ['1' => ['900']];
        $this->server->mark('2', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([], $outcome->problems);
        self::assertTrue($this->server->states['2']['5105']->watched);
    }

    /** What the account has watched would go to other episodes and be in no save. */
    public function testAnAccountThatCouldNotBeReadStopsTheRun(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Home users and friends', 'plex.tv could not be reached.', failed: true, everyone: true)];

        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show']], 'Rename Files to Episode Order');

        self::assertTrue($begun->isFailure());
        self::assertSame('Plex was not saved. Home users and friends on Plex could not be read. plex.tv could not be reached. Run this again later, or run it without keeping watch history, and nobody\'s marks are put back.', $begun->getMessage());
        self::assertSame([], $this->ledgers()->waiting());
        self::assertSame([], (new WatchHistoryStore($this->logger))->saves());
    }

    /** One no run can read is named, and the others are saved. */
    public function testAnAccountNoRunCanReadIsNamed(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Kim', 'The server is not shared with this Home user.')];

        $start = $this->begin();

        self::assertSame(['Kim on Plex'], $start->unsaved);
        self::assertNotNull($start->ledger);
        $start->ledger->finish();
    }

    /** Three tries in a minute would be over before a server that restarts is back. */
    public function testAServerThatIsAwayIsWaitedFor(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->server->away = true;
        $looks = 0;

        $outcome = $this->putBack(pause: function () use (&$looks): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            $this->server->away = ++$looks < 60;
        });

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertTrue($this->server->states['1']['5105']->watched);
    }

    /**
     * A server that does not answer for the whole wait is one the run could not read: it is named
     * once in the sentence that leads the task's message, with why, rather than in a problem of its
     * own, and what it owes is tried again.
     */
    public function testAServerThatNeverAnswersIsNamedAsNotReadAndTriedAgain(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->server->away = true;
        $notRead = $this->reach()->notRead();

        $outcome = $this->putBack(notRead: $notRead);

        self::assertSame([[], true], [$outcome->problems, $outcome->again]);
        self::assertSame('Plex did not answer, so its watch history was not put back. Nothing is accepting connections at 127.0.0.1:32400.', $notRead->sentences('its watch history was not put back', 'their watch history was not put back'));
    }

    /** A server the connection monitor holds unavailable is asked nothing, and what it owes is tried again. */
    public function testAServerTheMonitorHoldsUnavailableIsAskedNothingAndTriedAgain(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->outages = ['plex-1' => new ConnectionOutage('2026-12-10 09:00:00', 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.')];
        $this->server->reads = [];
        $notRead = $this->reach()->notRead();

        $outcome = $this->putBack(notRead: $notRead);

        self::assertSame([[], true, []], [$outcome->problems, $outcome->again, $this->server->reads]);
        self::assertSame(['Plex'], $notRead->names());
    }

    /** A paused connection's series ids are the earlier server's: nothing is renamed, and an owed put back waits and writes nothing. */
    public function testAPausedConnectionTakesNoRenameAndNoPutBack(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $this->paused = 'Plex answers as another server.';

        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isFailure());
        self::assertSame(['Plex answers as another server. Nothing was renamed.', []], [$begun->getMessage(), $this->ledgers()->waiting()]);

        $this->paused = '';
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->server->writes = [];
        $this->paused = 'Plex answers as another server.';

        $outcome = $this->putBack();

        self::assertSame([['Plex answers as another server.'], true, []], [$outcome->problems, $outcome->again, $this->server->writes]);
    }

    /** A connection pointed at another server, or a Plex installed anew at the address, holds series of the same ids. */
    public function testAnotherServerAtTheAddressIsAskedNothingAndWaitedOutAsOneThatIsAway(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->server->id = 'server-2';
        $this->server->writes = [];

        $outcome = $this->putBack(pause: function (): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
        });

        self::assertTrue($outcome->again);
        self::assertStringContainsString('answers as another server than the one the watch history was saved from', implode(' ', $outcome->problems));
        self::assertSame([], $this->server->writes);

        $looks = 0;
        $back = $this->putBack(pause: function () use (&$looks): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            $this->server->id = ++$looks < 3 ? 'server-2' : 'server-1';
        });

        self::assertSame([[], false], [$back->problems, $back->again]);
        self::assertTrue($this->server->states['1']['5105']->watched);
    }

    /** The server goes away once the first account is done. */
    public function testAnAccountThatWasNotPutBackIsTriedAgain(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $this->server->mark('2', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->server->silent = ['2'];

        $outcome = $this->putBack();

        self::assertTrue($outcome->again);
        self::assertTrue($this->server->states['1']['5105']->watched);

        $this->server->silent = [];
        self::assertFalse($this->putBack()->again);
        self::assertTrue($this->server->states['2']['5105']->watched);
    }

    /**
     * A server that refused the marks leaves them where the rename put them, so the put-back is
     * owed again and the next try puts them back.
     */
    public function testMarksTheServerRefusedAreTriedAgain(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        $this->server->refuses = true;

        $outcome = $this->putBack();

        self::assertTrue($outcome->again);
        self::assertFalse($this->server->state('1', '5105')->watched);

        $this->server->refuses = false;
        self::assertFalse($this->putBack()->again);
        self::assertTrue($this->server->states['1']['5105']->watched);
    }

    /** A server that has not read a series to its end lists none of its episodes for a while. */
    public function testASeriesTheServerShowsNoEpisodeOfStopsTheRun(): void
    {
        $this->server->add('7001', '/data/Other/Other S01E01.mkv', 1, 1, 'Other', series: '901');
        unset($this->server->items['7001']);

        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show', '901' => 'Other']], 'Rename Files to Episode Order');

        self::assertTrue($begun->isFailure());
        self::assertSame('Plex did not list the series. It shows no episode of Other yet.', $begun->getMessage());
        self::assertSame([], $this->ledgers()->waiting());
    }

    /** Its library was taken away since the last sync, or never covered the folder. */
    public function testASeriesTheServerNoLongerHoldsStopsNothing(): void
    {
        $this->server->gone = ['901'];
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));

        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show', '901' => 'Other']], 'Rename Files to Episode Order');

        self::assertTrue($begun->isSuccess(), $begun->getMessage());
        self::assertNotNull($begun->getValue()->ledger);
        $begun->getValue()->ledger->finish();

        $this->server->gone = ['900', '901'];
        $none = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show', '901' => 'Other']], 'Rename Files to Episode Order');
        self::assertTrue($none->isSuccess(), $none->getMessage());
        self::assertNull($none->getValue()->ledger, 'Nothing is owed to a server that holds none of it.');
    }

    /** What is watched of a file the server did not list when the history was saved is in no save. */
    public function testAFileTheServerDidNotListThenKeepsItsMark(): void
    {
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $this->server->add('5301', '/data/Some Show/S03E01.mkv', 3, 1, 'Late');
        $this->server->mark('1', '5301', new WatchState(true, 1, 100));
        $ledger->release();

        $this->putBack();

        self::assertTrue($this->server->states['1']['5301']->watched);
    }

    public function testASecondRunTakesOverWhatTheFirstStillOwes(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $ledger = $this->begun();
        $this->rename($ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $ledger->release();
        // Nothing was put back yet, so the server shows the file as unwatched.
        self::assertArrayNotHasKey('5105', $this->server->states['1']);

        $undo = $this->begin();
        self::assertNotNull($undo->ledger);
        self::assertSame([], $undo->saved, 'What the first run saved is what people watched.');
        $this->rename($undo->ledger, 'S01E05.mkv', 'S02E01.mkv', '5105', '5201', 1, season: 2);
        $undo->ledger->release();
        unset($this->server->states['1']['5201']);
        $this->server->mark('1', '5105', new WatchState(true, 1, 100));

        $this->putBack();

        self::assertTrue($this->server->states['1']['5201']->watched);
        self::assertSame([], $this->ledgers()->waiting());
    }

    public function testARunIsRefusedWhileHistoryIsPutBack(): void
    {
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');

        $second = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show']], 'Undo Rename');

        self::assertTrue($second->isRuntimeFailure());
        self::assertStringContainsString('is being put back', $second->getMessage());
        $ledger->finish();
    }

    public function testALedgerOfAnotherSeriesIsLeftAlone(): void
    {
        $other = $this->ledgers()->start();
        self::assertNotNull($other);
        $other->title('/tv/Other');

        self::assertNotNull($this->begin()->ledger);
        $other->finish();
    }

    public function testARenameTheProcessDiedBeforeIsNotCounted(): void
    {
        $ledger = $this->begun();
        $ledger->moving(self::SHOW . '/S02E01.mkv', self::SHOW . '/S01E05.mkv');

        self::assertFalse($ledger->contents()->owes(), 'The new name is not on disk.');
        $ledger->stayed();
        $ledger->moving($this->onDisk('a.mkv'), $this->onDisk('b.mkv'));
        self::assertTrue($ledger->contents()->owes());
        self::assertSame($this->onDisk('b.mkv'), $ledger->contents()->parts[0]->now($this->onDisk('a.mkv')));
        self::assertSame(self::SHOW . '/S02E01.mkv', $ledger->contents()->parts[0]->now(self::SHOW . '/S02E01.mkv'));
        $ledger->finish();
    }

    public function testAHalfWrittenLineSaysNothing(): void
    {
        $ledger = $this->begun();
        $ledger->moving($this->onDisk('a.mkv'), $this->onDisk('b.mkv'));
        $path = $ledger->path;
        $ledger->release();
        file_put_contents($path, '["move","/tv/x', FILE_APPEND);
        $this->age($path);

        [$kept] = $this->ledgers()->waiting();

        self::assertCount(1, $kept->contents()->parts[0]->moves);
        $kept->finish();
        self::assertFileDoesNotExist($path);
    }

    public function testAFreshLedgerIsLeftForAMoment(): void
    {
        $ledger = $this->begun();
        $ledger->release();

        self::assertFalse($this->ledgers()->anyWaiting());
        self::assertSame([], $this->ledgers()->waiting());
        $this->age($ledger->path);
        self::assertTrue($this->ledgers()->anyWaiting());
    }

    private function begun(): WatchPutBackLedger
    {
        $ledger = $this->begin()->ledger;
        self::assertNotNull($ledger);

        return $ledger;
    }

    private function begin(): WatchPutBackStart
    {
        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());

        return $begun->getValue();
    }

    /** Renames a file as a run and then the server would: the item it was goes, and one of the new number has the file. */
    private function rename(WatchPutBackLedger $ledger, string $from, string $to, string $item, string $newItem, int $episode, int $season = 1): void
    {
        $ledger->moving(self::SHOW . '/' . $from, $this->real($to));
        unset($this->server->items[$item]);
        $this->server->add($newItem, '/data/Some Show/' . $to, $season, $episode, 'Renamed');
    }

    /** A path under the show that counts as on disk, since the last line of a ledger is checked there. */
    private function real(string $name): string
    {
        return self::SHOW . '/' . $name;
    }

    private function onDisk(string $name): string
    {
        $path = str_replace('\\', '/', AppDataRoot::runtimeDir()) . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        touch($path);

        return $path;
    }

    /**
     * @param (\Closure(): void)|null $pause
     * @param (\Closure(): bool)|null $stop
     * @phpstan-impure
     */
    private function putBack(?\Closure $pause = null, ?\Closure $stop = null, bool $moved = false, ?ConnectionsNotRead $notRead = null): WatchPutBackOutcome
    {
        foreach (glob($this->directory() . '/*.ledger') ?: [] as $path) {
            // The show is not on this disk, so the last rename is written a second time, which changes nothing.
            file_put_contents($path, json_encode(['move', $this->onDisk('last'), $this->onDisk('last')]) . "\n", FILE_APPEND);
            $this->age($path);
        }
        $ledgers = $this->ledgers()->waiting();
        self::assertCount(1, $ledgers);
        $put = $this->service()->putBack($ledgers[0], 41, $stop ?? static fn(): bool => false, static fn(string $what): null => null, $pause ?? function (): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
        }, $notRead ?? $this->reach()->notRead());
        self::assertTrue($put->isSuccess());

        return $put->getValue();
    }

    private function age(string $path): void
    {
        touch($path, time() - 60);
    }

    private function directory(): string
    {
        return AppDataRoot::runtimeDir() . '/watch-history-owed';
    }

    private function ledgers(): WatchPutBackLedgers
    {
        return new WatchPutBackLedgers($this->directory(), $this->logger);
    }

    private function service(): WatchPutBackService
    {
        return new WatchPutBackService(
            $this->ledgers(),
            $this->servers(),
            $this->histories(),
            StubConnectionRegistry::of([$this->connection()]),
            $this->saver(),
            new WatchHistoryStore($this->logger),
            $this->restorer(),
            $this->notifier,
            $this->clock,
            $this->logger,
            new ResultHandler($this->logger),
            new \Tests\Support\StubMediaServerPause(fn(): string => $this->paused),
            $this->reach(),
            $this->folderReadWait(),
        );
    }

    /** A title whose name is not UTF-8 is written down, and another such title's ledger is not taken for its own. */
    public function testALedgerKeepsTheBytesOfATitleThatIsNotUtf8(): void
    {
        $ledgers = new WatchPutBackLedgers($this->directory(), $this->logger);
        $ledger = $ledgers->start();
        self::assertNotNull($ledger);
        self::assertTrue($ledger->title("/media/Show \xE9"));
        self::assertTrue($ledger->moving("/media/Show \xE9/a.mkv", "/media/Show \xE9/b.mkv"));

        self::assertSame(["/media/Show \xE9"], $ledger->contents()->titlePaths);
        self::assertSame(["/media/Show \xE9"], $ledgers->touching(["/media/Show \xE9"])['busy']);
        self::assertSame([], $ledgers->touching(["/media/Show \xE8"])['busy']);
        $ledger->finish();
    }

    /** The message says whose history it is and what to do about it. */
    public function testAnAccountThatCouldNotBeReadIsNamedWithWhatToDo(): void
    {
        $this->server->silent = ['2'];

        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show']], 'Rename Files to Episode Order');

        self::assertTrue($begun->isFailure());
        self::assertSame("Plex was not saved. Sam on Plex could not be read. The server went away. Run this again later. If it stays so, disable or remove the account on the server, or run this without keeping watch history, and nobody's marks are put back.", $begun->getMessage());
    }

    /** A run over many series takes hours. What is watched of one before its turn belongs to the file it was watched from. */
    public function testAMarkSetAfterTheStartAndBeforeASeriesTurnGoesWithItsFile(): void
    {
        $this->twoSeries();
        $start = $this->beginBoth();
        self::assertNotNull($start->ledger);
        // Before the turn of Some Show, S02E01 is watched, and what was watched of S01E01 is taken back.
        $this->server->clock += 600;
        $this->server->mark('1', '5201', new WatchState(true, 1, $this->server->clock));
        unset($this->server->states['1']['5101']);

        self::assertTrue($this->service()->readAgain($start, self::SHOW, ['plex-1' => ['900' => 'Some Show']])->isSuccess());
        self::assertTrue($this->service()->readAgain($start, self::OTHER, ['plex-1' => ['901' => 'Other']])->isSuccess());
        self::assertCount(2, (new WatchHistoryStore($this->logger))->saves(), 'A series whose marks are as saved is not saved anew.');
        $this->rename($start->ledger, 'S02E01.mkv', 'S01E05.mkv', '5201', '5105', 5);
        $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'Two');
        $start->ledger->release();

        $outcome = $this->putBack();

        self::assertSame([], $outcome->problems);
        self::assertTrue($this->server->states['1']['5105']->watched, 'The mark set before the turn follows its file.');
        self::assertTrue($this->server->state('1', '5101')->isEmpty(), 'The mark that was taken back stays away.');
        self::assertNotContains('Robin 5101', $this->server->writes, 'The marks of the start are put back nowhere.');
        self::assertTrue($this->server->states['1']['7001']->watched);
        self::assertSame(['Plex'], array_column($outcome->reports, 'server'), 'Both saves are one server.');
        self::assertSame(0, $outcome->reports[0]['report']->total('not_found'), 'A mark the later save holds is not asked for twice.');
    }

    public function testASeriesWhoseMarksCannotBeReadAgainIsNotChanged(): void
    {
        $this->twoSeries();
        $start = $this->beginBoth();
        $this->server->silent = ['2'];

        $read = $this->service()->readAgain($start, self::SHOW, ['plex-1' => ['900' => 'Some Show']]);

        self::assertTrue($read->isFailure());
        self::assertStringStartsWith('Plex was not read again. Sam on Plex could not be read.', $read->getMessage());
        self::assertCount(1, (new WatchHistoryStore($this->logger))->saves(), 'A save that was not made whole is none.');
    }

    /** Someone the server was shared with after the start has marks of their own. */
    public function testAnAccountThatCameLaterIsInTheSaveOfItsSeries(): void
    {
        $start = $this->begin();
        $this->server->names['3'] = 'Kim';
        $this->server->mark('3', '5201', new WatchState(true, 1, 100));

        $again = $this->service()->readOneAgain($start->ledger, $this->connection(), $start->saves['plex-1'], [self::SHOW], ['900' => 'Some Show']);

        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(['Kim'], array_column(array_filter($again->getValue()->accounts, static fn(array $account): bool => $account['marks'] > 0), 'name'));
    }

    public function testASeriesIsNotFreeWhileAnotherRunHasItOrItsMarksAreOwed(): void
    {
        self::assertTrue($this->service()->free([self::SHOW])->isSuccess());
        $ledger = $this->begun();

        $busy = $this->service()->free([self::SHOW]);
        self::assertTrue($busy->isRuntimeFailure());
        self::assertSame('Another run changes Some Show, or its watch history is being put back. Run this again when that has ended.', $busy->getMessage());
        self::assertTrue($this->service()->free([self::OTHER])->isSuccess());

        $ledger->release();
        self::assertTrue($this->service()->free([self::SHOW])->isSuccess(), 'A run that changed nothing owes nothing.');
        $ledger = $this->begun();
        $ledger->changing();
        $ledger->release();
        self::assertTrue($this->service()->free([self::SHOW])->isRuntimeFailure());
    }

    /**
     * After an order change in one of two libraries of the same files, Plex shows each file of the
     * other library as the episode it held before, until that library refreshes the series, which
     * Plex does not do by itself. A put-back then would give one episode the marks of two files.
     * It asks the server to refresh the series and waits until both libraries show each file as
     * the same episode, so every mark comes back as it was saved (REVIEW-MATCHES-AND-ORDER-READS R1,
     * 60 more watched marks and partial plays turned into watched on the lab).
     */
    public function testAnOrderChangeInOneOfTwoLibrariesIsPutBackOnceBothShowEachFileAsOneEpisode(): void
    {
        $this->server->libraries = ['1', '2'];
        foreach (['5101' => 'S01E01', '5102' => 'S01E02', '5201' => 'S02E01', '5202' => 'S02E02'] as $key => $name) {
            $this->server->add('6' . substr((string) $key, 1), '/data/Some Show/' . $name . '.mkv', (int) $name[2], (int) $name[5], 'Episode', (string) $key, series: '901', library: '2');
        }
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $this->server->mark('1', '5102', new WatchState(positionMs: 600_000));
        $save = $this->saver()->save($this->connection(), 'Set Episode Order in Plex, before the change', [], ['900' => 'Some Show', '901' => 'Some Show'], whole: true);
        self::assertTrue($save->isSuccess(), $save->getMessage());
        $kept = $this->service()->keep([self::SHOW], $this->connection(), $save->getValue());
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        $ledger = $kept->getValue();
        $ledger->changing();
        // The first library takes the new order: its S01E01 and S01E02 swap episodes.
        $this->server->showAs('5101', '5102');
        $this->server->showAs('5102', '5101');
        $ledger->release();
        $refreshed = [];
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('rescanTitlesFor')->willReturnCallback(function (string $connectionId, array $titlePaths) use (&$refreshed): array {
            $refreshed = [...$refreshed, ...$titlePaths];
            $this->server->showAs('6101', '5102');
            $this->server->showAs('6102', '5101');

            return $titlePaths;
        });
        $this->notifier = $notifier;

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([self::SHOW], $refreshed, 'The series is sent a library scan once, and no metadata refresh.');
        self::assertSame([true, 1, 0], [$this->server->state('1', '5102')->watched, $this->server->state('1', '5102')->plays, $this->server->state('1', '5102')->positionMs], 'S01E01 is watched in both libraries.');
        self::assertSame([false, 0, 600_000], [$this->server->state('1', '5101')->watched, $this->server->state('1', '5101')->plays, $this->server->state('1', '5101')->positionMs], 'S01E02 is stopped partway in both libraries, not watched.');
        self::assertTrue($this->server->state('1', '5201')->isEmpty());
    }

    /**
     * Two libraries over one folder that number the series in two orders show the renamed files as
     * other episodes for good, and neither a library scan nor a metadata refresh changes that. After
     * the one library scan of the series, the put-back stops waiting and puts each mark on its own
     * episode, by the key the server keeps the episode's state under, in each library that shows
     * that episode, and says which library holds which order (796, after 783 measured three tries of
     * 30 minutes that put nothing back on Plex).
     */
    public function testLibrariesInTwoOrdersGetEachMarkBackOnItsOwnEpisodeAfterOneLibraryScan(): void
    {
        $ledger = $this->renamedInTwoOrders();
        $ledger->release();
        $scans = 0;
        $notifier = self::createStub(MediaServerNotifier::class);
        $notifier->method('rescanTitlesFor')->willReturnCallback(static function (string $connectionId, array $titlePaths) use (&$scans): array {
            $scans++;

            return $titlePaths;
        });
        $this->notifier = $notifier;
        $began = $this->clock->now();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame(1, $scans, 'The series is sent one library scan, and no metadata refresh.');
        self::assertLessThan(SettingsRegistry::WATCH_PUT_BACK_WAIT_SECONDS / 4, $this->clock->now() - $began, 'No try waits out its time on libraries that never agree.');
        self::assertSame([true, 2], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays], 'The Train Job is watched again where a library shows it.');
        self::assertTrue($this->server->state('1', 'reynolds')->isEmpty(), 'Our Mrs. Reynolds, which nobody watched, loses the mark the rename gave it.');
        self::assertSame(600_000, $this->server->state('2', 'bushwhacked')->positionMs, 'A partial play stays on its own episode.');
        self::assertTrue($this->server->state('1', '7005')->watched, 'A series whose libraries agree is put back by its file, as before.');
        self::assertNotContains('Robin 5102', $this->server->writes, 'Bushwhacked, which Robin never watched, takes no mark.');
        self::assertSame(['Plex shows Some Show in one episode order in the library Library 1 and in another in the library Library 2, so each mark was put back on its own episode wherever a library shows that episode: 1 mark in Library 2 and none in Library 1.'], $outcome->notes);
    }

    /**
     * The case of 796: library 1 numbers the series in the aired order and library 2 in the DVD order,
     * which puts Serenity first, and a run renames the files to the DVD order and the other series'
     * file to another number. Each library keeps its episodes and gives each the file of its number
     * in that library's order, and Our Mrs. Reynolds takes a mark from the rename, as Plex showed on
     * the lab. The ledger is returned still held, so a test can change the save or the server first.
     * With $agreeAfter, library 1 takes the DVD order too, as Plex did on the lab for a series whose
     * order was set in the other library, so both libraries show each file as the same episode.
     */
    private function renamedInTwoOrders(bool $agreeAfter = false, bool $jaynestown = false): WatchPutBackLedger
    {
        $this->server->items = [];
        $this->server->libraries = ['1', '2'];
        // Library 1 numbers the series in the aired order, library 2 in the DVD order, which puts Serenity first.
        $this->server->add('5101', '/data/Some Show/S01E01.mkv', 1, 1, 'The Train Job', 'train-job', '900', '1');
        $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'Bushwhacked', 'bushwhacked', '900', '1');
        $this->server->add('6101', '/data/Some Show/S01E01.mkv', 1, 1, 'Serenity', 'serenity', '901', '2');
        $this->server->add('6102', '/data/Some Show/S01E02.mkv', 1, 2, 'The Train Job', 'train-job', '901', '2');
        $this->server->add('7001', '/data/Other/S01E01.mkv', 1, 1, 'Pilot', '', '950', '1');
        $this->server->mark('1', 'train-job', new WatchState(true, 2, 100));
        $this->server->mark('2', 'bushwhacked', new WatchState(positionMs: 600_000));
        $this->server->mark('1', '7001', new WatchState(true, 1, 100));
        if ($jaynestown) {
            $this->server->add('5104', '/data/Some Show/S01E04.mkv', 1, 4, 'Jaynestown', 'jaynestown', '900', '1');
            $this->server->mark('1', 'jaynestown', new WatchState(true, 1, 100));
        }
        $begun = $this->service()->begin([self::SHOW, self::OTHER], ['plex-1' => ['900' => 'Some Show', '901' => 'Some Show', '950' => 'Other']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());
        $ledger = $begun->getValue()->ledger;
        self::assertNotNull($ledger);
        // The run renames the files to the DVD order, and the other series' file to another number.
        $ledger->moving(self::SHOW . '/S01E02.mkv', self::SHOW . '/S01E03.mkv');
        $ledger->moving(self::SHOW . '/S01E01.mkv', self::SHOW . '/S01E02.mkv');
        $ledger->moving(self::OTHER . '/S01E01.mkv', self::OTHER . '/S01E05.mkv');
        if ($jaynestown) {
            $ledger->moving(self::SHOW . '/S01E04.mkv', self::SHOW . '/S01E07.mkv');
        }
        // Each library keeps its episodes and gives each the file of its number in that library's order.
        $this->server->items = [];
        $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'Bushwhacked', 'bushwhacked', '900', '1');
        $this->server->add('5103', '/data/Some Show/S01E03.mkv', 1, 3, 'Our Mrs. Reynolds', 'reynolds', '900', '1');
        $this->server->add('6102', '/data/Some Show/S01E02.mkv', 1, 2, 'The Train Job', 'train-job', '901', '2');
        $this->server->add('6103', '/data/Some Show/S01E03.mkv', 1, 3, 'Bushwhacked', 'bushwhacked', '901', '2');
        $this->server->add('7005', '/data/Other/S01E05.mkv', 1, 5, 'Pilot', '', '950', '1');
        if ($jaynestown) {
            // Plex took the item of S01E04 away and made a new one for the file at its new number,
            // and Jaynestown lost its mark.
            $this->server->add('5107', '/data/Some Show/S01E07.mkv', 1, 7, 'Jaynestown', 'jaynestown', '900', '1');
            $this->server->add('6107', '/data/Some Show/S01E07.mkv', 1, 7, 'Jaynestown', 'jaynestown', '901', '2');
            unset($this->server->states['1']['jaynestown']);
        }
        if ($agreeAfter) {
            $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'The Train Job', 'train-job', '900', '1');
            $this->server->add('5103', '/data/Some Show/S01E03.mkv', 1, 3, 'Bushwhacked', 'bushwhacked', '900', '1');

            return $ledger;
        }
        // What Plex showed on the lab after such a rename: The Train Job lost its mark, and Our Mrs. Reynolds took one.
        unset($this->server->states['1']['train-job']);
        $this->server->mark('1', 'reynolds', new WatchState(true, 1, 100));

        return $ledger;
    }

    /** Takes these fields out of every mark of every save, as a save made before they were kept lacks them. */
    private function withoutInSaves(string ...$fields): void
    {
        foreach (glob(AppDataRoot::watchHistoryDir() . '/*/' . WatchHistoryStore::MARKS) ?: [] as $marks) {
            $lines = array_filter(explode("\n", (string) gzdecode((string) file_get_contents($marks))));
            $older = array_map(static function (string $line) use ($fields): string {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($row);
                foreach ($fields as $field) {
                    self::assertArrayHasKey($field, $row);
                    unset($row[$field]);
                }

                return json_encode($row, JSON_THROW_ON_ERROR);
            }, $lines);
            file_put_contents($marks, gzencode(implode("\n", $older) . "\n"));
        }
    }

    /**
     * Two libraries that showed the series in two episode orders when the history was saved, and in
     * one order after the rename, as Plex did on the lab, put each mark back on its own episode. By
     * file, the file that was Bushwhacked in one library and The Train Job in the other gave
     * Bushwhacked the two plays of The Train Job, and 0.2.0 did that on the lab (801).
     */
    public function testLibrariesThatShowedTwoOrdersWhenSavedAndOneNowGetEachMarkBackOnItsOwnEpisode(): void
    {
        $ledger = $this->renamedInTwoOrders(agreeAfter: true);
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 2, 0], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays, $this->server->state('1', 'train-job')->positionMs]);
        self::assertTrue($this->server->state('1', 'bushwhacked')->isEmpty(), 'Robin never watched Bushwhacked.');
        self::assertSame([false, 0, 600_000], [$this->server->state('2', 'bushwhacked')->watched, $this->server->state('2', 'bushwhacked')->plays, $this->server->state('2', 'bushwhacked')->positionMs], 'Sam stopped Bushwhacked at ten minutes.');
        self::assertTrue($this->server->state('2', 'train-job')->isEmpty(), 'Sam never watched The Train Job.');
        self::assertSame([], $outcome->notes, 'The libraries show one order now, so nothing is said of two.');
    }

    /**
     * A save made before the key and the library of each mark were kept, as one that 0.2.0 made and a
     * put-back took up after the update, tells nothing of two orders by itself. The library and the
     * key of each saved item are read from the server before the put-back, where the item is still
     * there, so two libraries that showed two orders when the save was made and one order now still
     * put each mark back on its own episode, and Bushwhacked does not get the two plays of The Train
     * Job, as it did on the lab under 0.2.0 (801).
     */
    /**
     * A mark of a 0.2.0 save whose item Plex replaced in the rename goes to the item that shows the
     * same episode now, told by the series title and the episode title of its label, as Jaynestown's
     * play did on lab guest 1558 after the update from 0.2.0, where it was left out (806).
     */
    public function testAMarkFrom020WhoseItemWasReplacedGoesToTheItemOfItsEpisodeNow(): void
    {
        $ledger = $this->renamedInTwoOrders(agreeAfter: true, jaynestown: true);
        $this->withoutInSaves('key', 'lib');
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 1], [$this->server->state('1', 'jaynestown')->watched, $this->server->state('1', 'jaynestown')->plays]);
        self::assertTrue($this->server->state('1', 'bushwhacked')->isEmpty());
        self::assertSame([true, 2], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays]);
    }

    public function testASaveFrom020ReadsTheLibraryOfEachItemAndPutsEachMarkOnItsOwnEpisode(): void
    {
        $ledger = $this->renamedInTwoOrders(agreeAfter: true);
        $this->withoutInSaves('key', 'lib');
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 2, 0], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays, $this->server->state('1', 'train-job')->positionMs]);
        self::assertTrue($this->server->state('1', 'bushwhacked')->isEmpty(), 'Robin never watched Bushwhacked.');
        self::assertSame([false, 0, 600_000], [$this->server->state('2', 'bushwhacked')->watched, $this->server->state('2', 'bushwhacked')->plays, $this->server->state('2', 'bushwhacked')->positionMs], 'Sam stopped Bushwhacked at ten minutes.');
        self::assertTrue($this->server->state('2', 'train-job')->isEmpty(), 'Sam never watched The Train Job.');
    }

    /**
     * A save made before the key was kept goes by the item each mark was saved from, but an item that
     * shows another episode now takes nothing, because Plex keeps an item for each number of a
     * library and gives it the episode of that number when the library's order changes (801).
     */
    public function testAMarkSavedWithoutItsKeyTakesNoItemThatShowsAnotherEpisodeNow(): void
    {
        $ledger = $this->renamedInTwoOrders();
        $this->withoutInSaves('key', 'lib');
        // Library 1's S01E02, from which Sam's Bushwhacked was saved, shows Our Mrs. Reynolds now, and
        // the two libraries still show the series in two orders.
        $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'Our Mrs. Reynolds', 'reynolds', '900', '1');
        $this->server->add('5103', '/data/Some Show/S01E03.mkv', 1, 3, 'The Train Job', 'train-job', '900', '1');
        $ledger->release();

        $this->putBack();

        self::assertTrue($this->server->state('2', 'reynolds')->isEmpty(), 'Sam\'s mark of Bushwhacked does not go to Our Mrs. Reynolds.');
        self::assertNotContains('Sam 5102', $this->server->writes);
    }

    /**
     * A save made before the key of each mark's episode was kept, as one a put-back that waited across
     * an update holds, goes by the item each mark was saved from. Plex keeps an episode's item when
     * its file changes, so the item names the same episode, and a mark whose item lost its file is
     * put back through the item of the other library that shows the same episode (801).
     */
    public function testASaveMadeBeforeTheKeyWasKeptGoesByTheItemEachMarkWasSavedFrom(): void
    {
        $ledger = $this->renamedInTwoOrders();
        $this->withoutInSaves('key', 'lib');
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 2], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays], 'The Train Job is watched, through the item of library 2 that still shows it.');
        self::assertSame(600_000, $this->server->state('2', 'bushwhacked')->positionMs);
        self::assertTrue($this->server->state('1', 'reynolds')->isEmpty());
        self::assertNotContains('Robin 5102', $this->server->writes, 'Bushwhacked, which Robin never watched, takes no mark.');
    }

    /**
     * A put-back by episode clears only a mark the rename gave: one a person set after the rename
     * stays, and so does the mark of a file the run did not move and the save did not list (801).
     */
    public function testAPutBackByEpisodeKeepsAMarkAPersonSetAfterTheRenameAndOneOnAFileTheRunDidNotTouch(): void
    {
        $ledger = $this->renamedInTwoOrders();
        $this->server->mark('1', 'reynolds', new WatchState(true, 1, $this->server->clock + 60));
        $this->server->add('5109', '/data/Some Show/S01E09 - Trash.mkv', 1, 9, 'Trash', 'trash', '900', '1');
        $this->server->mark('1', 'trash', new WatchState(true, 1, 100));
        $ledger->release();

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertTrue($this->server->state('1', 'reynolds')->watched, 'Our Mrs. Reynolds, watched after the rename, stays watched.');
        self::assertTrue($this->server->state('1', 'trash')->watched, 'A file the run did not move and the save did not list keeps its mark.');
        self::assertSame([true, 2], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays]);
        self::assertNotContains('Robin 5103', $this->server->writes);
        self::assertNotContains('Robin 5109', $this->server->writes);
    }

    /**
     * A library that has not read the rename yet, as one whose library scan waits behind a long
     * scan of its other series, still lists the files under the names they left. The other library
     * lists every file where it is now, so the files are all listed, but nothing tells yet whether
     * the two libraries show the series in two episode orders. The put-back waits until no library
     * lists a name the files left, and so finds the two orders and puts each mark on its own
     * episode, rather than putting the marks back by file through the library that read the rename
     * first, which gave Bushwhacked the watched mark of The Train Job (801).
     */
    public function testALibraryThatHasNotReadTheRenameYetIsWaitedForBeforeAnyMarkIsPutBack(): void
    {
        $this->server->items = [];
        $this->server->libraries = ['1', '2'];
        // Library 1 numbers the series in the aired order, library 2 in the DVD order, which puts Serenity first.
        $this->server->add('5101', '/data/Some Show/S01E01 - The Train Job.mkv', 1, 1, 'The Train Job', 'train-job', '900', '1');
        $this->server->add('5102', '/data/Some Show/S01E02 - Bushwhacked.mkv', 1, 2, 'Bushwhacked', 'bushwhacked', '900', '1');
        $this->server->add('6101', '/data/Some Show/S01E01 - The Train Job.mkv', 1, 1, 'Serenity', 'serenity', '901', '2');
        $this->server->add('6102', '/data/Some Show/S01E02 - Bushwhacked.mkv', 1, 2, 'The Train Job', 'train-job', '901', '2');
        $this->server->mark('1', 'train-job', new WatchState(true, 2, 100));
        $this->server->mark('1', 'bushwhacked', new WatchState(positionMs: 600_000));
        $begun = $this->service()->begin([self::SHOW], ['plex-1' => ['900' => 'Some Show', '901' => 'Some Show']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());
        $ledger = $begun->getValue()->ledger;
        self::assertNotNull($ledger);
        $ledger->moving(self::SHOW . '/S01E02 - Bushwhacked.mkv', self::SHOW . '/S01E03 - Bushwhacked.mkv');
        $ledger->moving(self::SHOW . '/S01E01 - The Train Job.mkv', self::SHOW . '/S01E02 - The Train Job.mkv');
        // Library 1 reads the rename at once, and Our Mrs. Reynolds takes the mark of the file at its number.
        unset($this->server->items['5101']);
        $this->server->add('5102', '/data/Some Show/S01E02 - The Train Job.mkv', 1, 2, 'Bushwhacked', 'bushwhacked', '900', '1');
        $this->server->add('5103', '/data/Some Show/S01E03 - Bushwhacked.mkv', 1, 3, 'Our Mrs. Reynolds', 'reynolds', '900', '1');
        $this->server->mark('1', 'reynolds', new WatchState(true, 1, 100));
        $ledger->release();
        // Library 2 reads it only after 20 minutes, longer than the first look and the look two minutes after.
        $began = $this->clock->now();
        $caughtUp = null;
        $writesBefore = [];

        $outcome = $this->putBack(pause: function () use ($began, &$caughtUp, &$writesBefore): void {
            $this->clock->advance(SettingsRegistry::WATCH_PUT_BACK_LOOK_SECONDS);
            if ($caughtUp === null && $this->clock->now() - $began >= 1200) {
                $caughtUp = $this->clock->now();
                $writesBefore = $this->server->writes;
                unset($this->server->items['6101']);
                $this->server->add('6102', '/data/Some Show/S01E02 - The Train Job.mkv', 1, 2, 'The Train Job', 'train-job', '901', '2');
                $this->server->add('6103', '/data/Some Show/S01E03 - Bushwhacked.mkv', 1, 3, 'Bushwhacked', 'bushwhacked', '901', '2');
            }
        });

        self::assertNotNull($caughtUp, 'The put-back was still waiting when library 2 read the rename.');
        self::assertSame([], $writesBefore, 'No mark is written while a library still lists the files under the names they left.');
        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertSame([true, 2, 0], [$this->server->state('1', 'train-job')->watched, $this->server->state('1', 'train-job')->plays, $this->server->state('1', 'train-job')->positionMs], 'The Train Job is watched.');
        self::assertSame([false, 0, 600_000], [$this->server->state('1', 'bushwhacked')->watched, $this->server->state('1', 'bushwhacked')->plays, $this->server->state('1', 'bushwhacked')->positionMs], 'Bushwhacked is stopped partway, not watched.');
        self::assertTrue($this->server->state('1', 'reynolds')->isEmpty(), 'Our Mrs. Reynolds, which nobody watched, loses the mark the rename gave it.');
    }

    /**
     * The put-back reads the series of several accounts in one read, a few at a time, as the save
     * does, and each account's series once, so a server with dozens of accounts is not asked for
     * them one after another (REVIEW-MATCHES-AND-ORDER-READS R2).
     */
    public function testThePutBackReadsTheSeriesOfSeveralAccountsTogetherAndEachOnce(): void
    {
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));
        $this->server->mark('2', '5102', new WatchState(positionMs: 600_000));
        $ledger = $this->begun();
        $this->rename($ledger, 'S01E02.mkv', 'S01E04.mkv', '5102', '5104', 4);
        $this->rename($ledger, 'S02E01.mkv', 'S01E02.mkv', '5201', '5102', 2);
        $ledger->release();
        $this->server->reads = [];

        $outcome = $this->putBack();

        self::assertSame([[], false], [$outcome->problems, $outcome->again]);
        self::assertTrue($this->server->states['1']['5102']->watched);
        self::assertSame(600_000, $this->server->states['2']['5104']->positionMs);
        // The wait reads the series as the first account; every restore of the step reads the two
        // accounts' series together, and neither account's again on its own.
        $restoring = array_values(array_filter($this->server->reads, static fn(string $read): bool => $read !== 'accounts' && $read !== 'readSeries 1'));
        self::assertNotSame([], $restoring);
        self::assertSame(['readSeriesOfEach 1,2'], array_values(array_unique($restoring)));
    }

    private const string OTHER = '/tv/Other';

    private function twoSeries(): void
    {
        $this->server->add('7001', '/data/Other/Other S01E01.mkv', 1, 1, 'Other', series: '901');
        $this->server->mark('1', '7001', new WatchState(true, 1, 100));
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
    }

    private function beginBoth(): WatchPutBackStart
    {
        $begun = $this->service()->begin([self::SHOW, self::OTHER], ['plex-1' => ['900' => 'Some Show', '901' => 'Other']], 'Rename Files to Episode Order');
        self::assertTrue($begun->isSuccess(), $begun->getMessage());

        return $begun->getValue();
    }
}
