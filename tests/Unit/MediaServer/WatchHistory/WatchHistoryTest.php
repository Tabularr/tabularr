<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\PrivateDataFile;
use App\MediaServer\WatchHistory\RunWatchAccounts;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchHistoryWriter;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchRestoreRequest;
use App\MediaServer\WatchHistory\WatchState;
use Tests\Support\WatchHistoryDatabaseTest;

/** Save and restore against the real schema and a media server in memory. */
final class WatchHistoryTest extends WatchHistoryDatabaseTest
{
    /** @var list<WatchRestoreLine> */
    private array $lines = [];

    public function testAMarkComesBackAndWhatIsSoIsNotWritten(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 2, 100));
        $this->server->mark('2', '5201', new WatchState(positionMs: 600_000));
        $save = $this->save();
        self::assertSame(2, $save->marks());

        $this->server->states['1'] = [];
        $report = $this->restore($save);

        self::assertSame(['Robin 5101'], $this->server->writes);
        self::assertEquals(new WatchState(true, 2, $this->server->clock), $this->server->states['1']['5101'], 'The server dates what is written as today\'s.');
        self::assertSame([1, 1], [$report->total('changed'), $report->total('same')]);
        self::assertSame([WatchRestoreAction::Change], array_map(static fn(WatchRestoreLine $line): ?WatchRestoreAction => $line->action, $this->lines));
    }

    public function testADatabaseThatNumbersItsItemsAnotherWayTakesTheMarkOnItsOwnFile(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        // Another database of the same library: item 101 is the file of S01E02 there, and 102 of S01E01.
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/swap', filename = 'swap' WHERE id = 101");
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E01.mkv', filename = 'S01E01.mkv' WHERE id = 102");
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E02.mkv', filename = 'S01E02.mkv' WHERE id = 101");
        $this->exec("UPDATE mediaserver_files SET remote_id = CASE media_file_id WHEN 101 THEN '5102' ELSE '5101' END WHERE media_file_id IN (101, 102)");
        $this->exec("UPDATE mediaserver_entries SET remote_id = 'x' WHERE media_entry_id = 1010");
        $this->exec("UPDATE mediaserver_entries SET remote_id = '5101' WHERE media_entry_id = 1020");
        $this->exec("UPDATE mediaserver_entries SET remote_id = '5102' WHERE media_entry_id = 1010");
        $this->exec('UPDATE media_entries SET number = 9 WHERE id = 1010');
        $this->exec('UPDATE media_entries SET number = 1 WHERE id = 1020');
        $this->exec('UPDATE media_entries SET number = 2 WHERE id = 1010');
        $this->server->states = [];

        $this->restore($save);

        self::assertSame(['Robin 5101'], $this->server->writes, 'The mark is of S01E01, whose file still stands at its path.');
    }

    /**
     * A new database numbers the files another way, and a server that read the library again names
     * its items anew, so neither number of the save finds the mark's file. The mark goes by its path.
     */
    public function testANewDatabaseOnAServerThatNamesItsItemsAnewTakesTheMarkByItsPath(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->installation = 'fedcba9876543210';
        // Item 101 is the file of S01E02 in the new database, and 102 of S01E01. The server names them 6102 and 6101.
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/swap', filename = 'swap' WHERE id = 101");
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E01.mkv', filename = 'S01E01.mkv' WHERE id = 102");
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E02.mkv', filename = 'S01E02.mkv' WHERE id = 101");
        $this->exec('UPDATE media_entries SET number = 9 WHERE id = 1010');
        $this->exec('UPDATE media_entries SET number = 1 WHERE id = 1020');
        $this->exec('UPDATE media_entries SET number = 2 WHERE id = 1010');
        $this->exec("UPDATE mediaserver_files SET remote_id = CASE media_file_id WHEN 101 THEN '6102' ELSE '6101' END WHERE media_file_id IN (101, 102)");
        $this->exec("UPDATE mediaserver_entries SET remote_id = CASE media_entry_id WHEN 1010 THEN '6102' ELSE '6101' END WHERE media_entry_id IN (1010, 1020)");
        $this->server->items['6101'] = ['key' => '6101'] + $this->server->items['5101'];
        $this->server->items['6102'] = ['key' => '6102'] + $this->server->items['5102'];
        unset($this->server->items['5101'], $this->server->items['5102']);
        $this->server->states = [];

        $this->restore($save);

        self::assertSame(['Robin 6101'], $this->server->writes, 'The mark is of S01E01, whose file stands at its path.');
    }

    /**
     * The titles of a save are numbers of the database it was made from, so a restore of chosen
     * titles on another database is refused, and a restore of every title still works.
     */
    public function testChosenTitlesOfASaveFromAnotherDatabaseAreRefused(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->installation = 'fedcba9876543210';

        $refused = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(titleIds: [1], exact: true));

        self::assertTrue($refused->isInvalidArgumentFailure(), $refused->getMessage());
        self::assertSame(WatchHistoryRestorer::OTHER_DATABASE, $refused->getMessage());
        self::assertSame([], $this->server->writes);
        $this->restore($save);
        self::assertSame(['Robin 5101'], $this->server->writes);
    }

    public function testADryRunWritesNothingAndSaysWhatItWould(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];

        $report = $this->restore($save, new WatchRestoreRequest(dryRun: true));

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('changed'));
    }

    public function testARestoreGoesToTheEpisodeTheMapSaysTheFileHeld(): void
    {
        $this->match(101, 'A');
        $this->match(201, 'B');
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();

        // The two files trade places: the episode the mark is of is now at S02E01's path.
        $this->match(101, 'B');
        $this->match(201, 'A');
        $this->server->states = [];
        $this->restore($save);

        self::assertSame(['Robin 5201'], $this->server->writes);
    }

    public function testAFileThatWasReplacedTakesTheMarkOfItsEpisode(): void
    {
        $this->match(101, 'A');
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();

        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'changed' WHERE id = 101");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (199, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1010, 199, 1, 1, '" . self::NOW . "')");
        $this->dbFile(199, 199, 'S01E01 better.mkv', 6101);
        unset($this->server->items['5101']);
        $this->server->add('6101', '/data/Some Show/S01E01 better.mkv', 1, 1, 'One');
        $this->restore($save);

        self::assertSame(['Robin 6101'], $this->server->writes);
    }

    public function testAMovedFileIsFoundByItsItemAndNotByWhatStandsAtItsOldPath(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();

        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/Season 1/S01E01.mkv' WHERE id = 101");
        $this->exec("UPDATE media_files SET file_path = '/tv/Some Show/S01E01.mkv' WHERE id = 102");
        $this->server->add('5101', '/data/Some Show/Season 1/S01E01.mkv', 1, 1, 'Episode 1');
        $this->server->add('5102', '/data/Some Show/S01E01.mkv', 1, 2, 'Episode 2');
        $this->server->states = [];
        $this->restore($save);

        self::assertSame(['Robin 5101'], $this->server->writes);
    }

    public function testAFileThatHoldsAnotherEpisodeNowTakesNothing(): void
    {
        $this->match(101, 'A');
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->match(101, 'C');
        $this->server->states = [];

        $report = $this->restore($save);

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('not_found'));
        self::assertSame('The file holds another episode now.', $this->lines[0]->problem);
    }

    public function testTheSecondEpisodeOfAFileKeepsItsPlaceWhenOnlyItIsMarked(): void
    {
        $this->server->mark('1', '5302', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->restore($save);

        self::assertSame(['Robin 5302'], $this->server->writes);
    }

    public function testAFileTheServerSplitsAnotherWayTakesNothing(): void
    {
        $this->server->mark('1', '5302', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        unset($this->server->items['5301'], $this->server->items['5302']);
        $this->server->add('7301', '/data/Some Show/S03E01-E02.mkv', 3, 1, 'Both');
        $this->exec("UPDATE mediaserver_files SET remote_id = '7301' WHERE remote_id = '5301'");

        $report = $this->restore($save);

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('not_found'));
    }

    public function testAFileWhoseMarksCouldNotBePlacedIsNotCleared(): void
    {
        $this->server->mark('1', '5302', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        unset($this->server->items['5301'], $this->server->items['5302']);
        $this->server->add('7301', '/data/Some Show/S03E01-E02.mkv', 3, 1, 'Both');
        $this->exec("UPDATE mediaserver_files SET remote_id = '7301' WHERE remote_id = '5301'");
        $this->server->mark('1', '7301', new WatchState(true, 1, 100));

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes, 'The mark that stands on it may be the one that was not placed.');
    }

    public function testClearingForChosenTitlesLeavesTheMarksTheSaveHoldsUnderAnotherTitle(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $save = $this->save();
        // The series was made one of two, so its files are of another title now.
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Some Show 2', '/tv/Some Show 2', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE media_items SET media_title_id = 2');
        $this->server->mark('1', '5201', new WatchState(true, 1, 100));

        $this->restore($save, new WatchRestoreRequest(titleIds: [2], exact: true));

        self::assertSame(['Robin 5201'], $this->server->writes, 'It holds two marks of those files, under the title they were of.');
    }

    public function testAnItemWhoseMarkCouldNotBePlacedIsNotClearedWhereverItsFileWent(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $save = $this->save();
        // The server scanned the renamed file and the app did not yet.
        $this->server->items['5101']['paths'] = ['/data/Some Show/S01E01 renamed.mkv'];

        $report = $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('not_found'));
    }

    public function testAMarkThatIsSoIsNotClearedWhenAListingNamesItsStateByAnotherKey(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $save = $this->save();
        $this->server->listedKeys = ['5101' => '603'];

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes, 'Jellyfin names it by its own id in one read and by an id of a provider in the next.');
    }

    public function testAnItemWithNoFileIsNotClearedBecauseNoSaveHoldsIt(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $this->server->items['5102']['paths'] = [];
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $save = $this->save();
        self::assertSame(1, $save->marks());

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes);
    }

    public function testTwoMarksThatMeetOnOneItemAreBothPutBack(): void
    {
        $this->server->mark('1', '5101', new WatchState(positionMs: 300_000, lastPlayedAt: 100, rating: 8.0));
        $this->server->mark('1', '5102', new WatchState(true, 2, 200));
        $save = $this->save();
        // The server made one item of the two files.
        $this->server->add('5101', '/data/Some Show/S01E01.mkv', 1, 1, 'Episode 1', 'plex://episode/a');
        $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'Episode 2', 'plex://episode/a');
        $this->server->states = ['1' => ['plex://episode/a' => new WatchState(true, 2, 200, 0, 8.0)]];

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertEquals(new WatchState(true, 2, 200, 0, 8.0), $this->server->states['1']['plex://episode/a'], 'Neither mark takes the other away.');
        self::assertSame([], $this->server->writes);

        $this->server->states = [];
        $this->restore($save);
        $state = $this->server->state('1', 'plex://episode/a');
        self::assertSame([true, 2, 8.0], [$state->watched, $state->plays, $state->rating]);
    }

    public function testAMarkOfOneEpisodeIsNotPutOnAnItemOfTwo(): void
    {
        $this->match(301, 'A');
        $this->server->mark('1', '5301', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        // The server holds the second item too, and the app knows the first alone.
        unset($this->server->items['5301']);
        $this->exec("DELETE FROM mediaserver_entries WHERE remote_id = '5301'");
        $this->exec("DELETE FROM mediaserver_files WHERE remote_id = '5301'");

        $report = $this->restore($save);

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('not_found'));
    }

    public function testAnAccountThatIsAnotherPersonNowTakesNothing(): void
    {
        $this->server->persons = ['1' => 'person-1'];
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->persons = ['1' => 'person-2'];

        $report = $this->restore((new WatchHistoryStore($this->logger))->find($save->name) ?? $save);

        self::assertSame([], $this->server->writes);
        self::assertSame(['The connection signs in as another person than when this history was saved.'], array_map(static fn(UnreadWatchAccount $account): string => $account->reason, $report->unread()));

        $this->server->persons = [];
        $this->restore($save);
        self::assertSame(['Robin 5101'], $this->server->writes, 'Where nobody could be asked, the id alone says it.');
    }

    public function testAListOfAccountsThatWasNotReadSaysSoAndNotThatTheAccountIsGone(): void
    {
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $save = $this->save();
        unset($this->server->names['2']);
        $this->server->unread = [new UnreadWatchAccount('Home users', 'plex.tv could not be reached.', failed: true, everyone: true)];

        self::assertSame(['plex.tv could not be reached.'], array_map(static fn(UnreadWatchAccount $account): string => $account->reason, $this->restore($save)->unread()));
    }

    /** A write nobody noted would look like a play of the person's own to a later run. */
    public function testNothingIsWrittenThatCannotBeNoted(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $path = AppDataRoot::watchHistoryDir() . '/written-' . substr(hash('sha256', 'plex-1'), 0, 16) . '-' . substr(hash('sha256', 'server-1'), 0, 16) . '.jsonl';
        $lock = null;
        if (DIRECTORY_SEPARATOR === '/') {
            symlink('/dev/full', $path);
        } else {
            // Windows refuses a write to a range another handle has locked.
            $this->server->onRead = static function () use ($path, &$lock): void {
                $lock ??= fopen($path, 'cb');
                self::assertIsResource($lock);
                flock($lock, LOCK_EX);
            };
        }

        $report = $this->restore($save);
        if (is_resource($lock)) {
            fclose($lock);
        }

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('failed'));
    }

    public function testAStateTwoLibrariesShareIsWrittenOnce(): void
    {
        $this->server->add('5101', '/data/Some Show/S01E01.mkv', 1, 1, 'Episode 1', 'plex://episode/a');
        $this->server->add('8101', '/data/Some Show/S01E01.mkv', 1, 1, 'One', 'plex://episode/a');
        $this->server->mark('1', 'plex://episode/a', new WatchState(true, 3));
        $save = $this->save();
        $this->server->states = [];
        $this->restore($save);

        self::assertCount(1, $this->server->writes);
    }

    public function testOnlyAnExactRestoreClearsAndOnlyWhatTheAccountDidNotPlaySince(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $save = $this->save(['900' => 'Some Show']);
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->server->mark('1', '5201', new WatchState(true, 1, $save->serverTime + 60));

        $this->restore($save);
        self::assertSame([], $this->server->writes);

        $report = $this->restore($save, new WatchRestoreRequest(exact: true));
        self::assertSame(['Robin 5102'], $this->server->writes);
        self::assertSame(1, $report->total('played_since'));
    }

    /**
     * A save of a series, such as Set Episode Order in Plex makes, reads the accounts sixteen at a
     * time rather than one after another, because a server with 64 accounts took 25 seconds read
     * one by one, and each account still gets its own marks.
     */
    public function testASaveOfASeriesReadsTheAccountsSixteenAtATime(): void
    {
        $this->server->names = [];
        foreach (range(1, 18) as $id) {
            $this->server->names[(string) $id] = 'Person ' . $id;
        }
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $this->server->mark('17', '5102', new WatchState(true, 1, 100));

        $save = $this->save(['900' => 'Some Show']);

        $batches = array_values(array_filter($this->server->reads, static fn(string $read): bool => str_starts_with($read, 'readSeriesOfEach')));
        self::assertSame(['readSeriesOfEach ' . implode(',', range(1, 16)), 'readSeriesOfEach 17,18'], $batches);
        self::assertSame([1 => 1, 17 => 1], array_filter(array_map(static fn(array $account): int => $account['marks'], $save->accounts)));
        self::assertSame(2, $save->marks());
    }

    public function testAnExactRestoreOfOneSeriesLeavesAnotherAlone(): void
    {
        $this->server->add('5901', '/data/Other/S01E01.mkv', 1, 1, 'Other', '', '901');
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $save = $this->save(['900' => 'Some Show']);
        $this->server->mark('1', '5901', new WatchState(true, 1, 100));

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes);
    }

    public function testACanceledRunClearsNothingMore(): void
    {
        $save = $this->save();
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $restored = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(exact: true), null, static fn(): bool => true);

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame([], $this->server->writes);
    }

    public function testClearingLeavesALibraryThatIsNotInTheSave(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $save = $this->save();
        $this->server->libraries = ['1', '2'];
        $this->server->add('8001', '/data/New/S01E01.mkv', 1, 1, 'New', '', '800', '2');
        $this->server->mark('1', '8001', new WatchState(true, 1, 100));
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame(['Robin 5102'], $this->server->writes);
    }

    public function testClearingLeavesAStateThatALibraryOutsideTheSaveSharesAndSaysSo(): void
    {
        $save = $this->saveWith(['1' => ['1']]);
        $this->server->libraries = ['1', '2'];
        $this->server->add('5102', '/data/Some Show/S01E02.mkv', 1, 2, 'Episode 2', 'plex://episode/b');
        $this->server->add('8002', '/data/Some Show 4K/S01E02.mkv', 1, 2, 'Two', 'plex://episode/b', '801', '2');
        $this->server->mark('1', 'plex://episode/b', new WatchState(true, 1, 100));

        $report = $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes);
        self::assertSame(1, $report->total('outside'));
    }

    public function testALibraryTheAccountDidNotSeeWhenItWasSavedIsNotCleared(): void
    {
        $this->server->libraries = ['1', '2'];
        $this->server->sees = ['1' => ['2']];
        $save = $this->save();
        $this->server->sees = [];
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame([], $this->server->writes);
    }

    public function testClearingForChosenTitlesLeavesTheOthersAlone(): void
    {
        $save = $this->save();
        $this->server->mark('1', '5101', new WatchState(true, 1, 100));
        $this->server->add('5901', '/data/Other/S01E01.mkv', 1, 1, 'Other', '', '901');
        $this->server->mark('1', '5901', new WatchState(true, 1, 100));

        $this->restore($save, new WatchRestoreRequest(titleIds: [1], exact: true));

        self::assertSame(['Robin 5101'], $this->server->writes);
    }

    public function testAWriteCutOffPartwayIsFinishedByTheNextRun(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 3, 100));
        $save = $this->save();
        $this->server->states = [];
        $this->server->clock += 3_600;
        $this->server->diesAfterPlays = 1;
        self::assertSame(1, $this->restore($save)->total('failed'));

        $this->server->diesAfterPlays = null;
        $report = $this->restore($save);

        self::assertSame([1, 0], [$report->total('changed'), $report->total('played_since')]);
        self::assertSame(3, $this->server->states['1']['5101']->plays);
    }

    /** Another server at the address has an item of the same id, and a play there at that moment is a person's. */
    public function testAWriteNotedOnAnotherServerAtTheAddressIsNotThisOnesOwn(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 3, 100));
        $save = $this->save();
        $this->server->states = [];
        $this->server->clock += 3_600;
        $this->server->diesAfterPlays = 1;
        $this->restore($save);
        $this->server->diesAfterPlays = null;
        $this->server->id = 'server-2';

        $report = $this->restore($save);

        self::assertSame([0, 1], [$report->total('changed'), $report->total('played_since')]);
        self::assertSame(1, $this->server->states['1']['5101']->plays);
    }

    public function testAPlayTheAppDidNotWriteIsPlayedSince(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 3, 100));
        $save = $this->save();
        $this->server->states = [];
        $this->server->clock += 3_600;
        $this->server->diesAfterPlays = 1;
        $this->restore($save);
        $this->server->diesAfterPlays = null;
        $this->server->mark('1', '5101', new WatchState(true, 2, $this->server->clock + 900));

        self::assertSame(1, $this->restore($save)->total('played_since'));
    }

    public function testWhatTheAppRestoredIsItsOwnForALaterRestoreToo(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 2, 100));
        $save = $this->save();
        $this->server->states = [];
        $this->server->clock += 3_600;
        $this->restore($save);
        $this->server->mark('1', '5101', new WatchState(true, 3, $this->server->clock));

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame(2, $this->server->states['1']['5101']->plays);
    }

    public function testTheServersClockDecidesWhatIsNewer(): void
    {
        $this->server->clock = 5_000;
        $save = $this->save();
        self::assertSame(5_000, $save->serverTime);
        $this->server->mark('1', '5101', new WatchState(true, 1, 5_001));
        $this->server->mark('1', '5102', new WatchState(true, 1, 4_999));

        $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame(['Robin 5102'], $this->server->writes, 'This machine has a later time, so it would have cleared both.');
    }

    public function testWhatWasPlayedLastIsWrittenLast(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1, 300));
        $this->server->mark('1', '5102', new WatchState(true, 1, 100));
        $this->server->mark('1', '5201', new WatchState(true, 1, 200));
        $save = $this->save();
        $this->server->states = [];
        $this->restore($save);

        self::assertSame(['Robin 5102', 'Robin 5201', 'Robin 5101'], $this->server->writes);
    }

    public function testTheNewestSavesOfEverythingAreKeptAndASaveOfTitlesDoesNotCount(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $titles = $this->save(['900' => 'Some Show']);
        $names = [];
        for ($i = 0; $i < 4; $i++) {
            $names[] = $this->save()->name;
        }
        $one = $this->saver()->save($this->connection(), 'Test', ['2']);
        self::assertTrue($one->isSuccess(), $one->getMessage());

        $store = new WatchHistoryStore($this->logger);
        self::assertCount(2, $store->prune('plex-1', 2));

        $left = array_map(static fn(WatchHistorySave $save): string => $save->name, $store->saves());
        sort($left);
        $expected = [$titles->name, $names[2], $names[3], $one->getValue()->name];
        sort($expected);
        self::assertSame($expected, $left);
        self::assertSame([], $store->prune('plex-1', 0), '0 keeps all.');
    }

    /**
     * Saves made within one second list newest first by their number, so the tenth comes before
     * the second, and a new save never takes the name of one that was deleted in that second,
     * because a name is how the Save Watch History page, a restore, and its report know a save.
     */
    public function testSavesOfOneSecondListByTheirNumberAndNoNameIsGivenTwice(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $first = $this->save();
        $store = new WatchHistoryStore($this->logger);
        $make = function () use ($first): string {
            $writer = WatchHistoryWriter::open(AppDataRoot::watchHistoryDir(), $first->savedAt, new PrivateDataFile());
            self::assertTrue($writer->isSuccess(), $writer->getMessage());
            $finished = $writer->getValue()->finish($first);
            self::assertTrue($finished->isSuccess(), $finished->getMessage());

            return $finished->getValue()->name;
        };
        $base = preg_replace('/-\d{1,3}\z/', '', $first->name) ?? $first->name;
        self::assertSame($base, $first->name, 'the first save of its second has no number');
        $names = [$first->name];
        for ($i = 2; $i <= 12; $i++) {
            $names[] = $make();
        }
        self::assertSame($base . '-12', end($names));

        self::assertSame(array_reverse($names), array_map(static fn(WatchHistorySave $save): string => $save->name, $store->saves()), '-10 lists before -2');

        foreach ([$names[11], $names[4], $names[0]] as $gone) {
            $save = $store->find($gone);
            self::assertNotNull($save);
            self::assertTrue($store->delete($save)->isSuccess());
        }
        $next = $make();
        self::assertSame($base . '-13', $next, 'neither the newest name deleted nor a name in between is given again');
        self::assertSame($base . '-14', $make());
    }

    public function testTheSavesOfAnotherServerAtTheAddressAreCountedApart(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $first = $this->save();
        $this->server->id = 'server-2';
        for ($i = 0; $i < 3; $i++) {
            $this->save();
        }

        $deleted = (new WatchHistoryStore($this->logger))->prune('plex-1', 1);

        self::assertSame([2, ['server-2', 'server-2']], [count($deleted), array_map(static fn(WatchHistorySave $save): string => $save->serverId, $deleted)]);
        self::assertContains($first->name, array_map(static fn(WatchHistorySave $save): string => $save->name, (new WatchHistoryStore($this->logger))->saves()));
    }

    public function testTheLastSaveOfAnAccountStaysWhenTheServerNamesFewerForAWhile(): void
    {
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $full = $this->save();
        unset($this->server->names['2']);
        for ($i = 0; $i < 3; $i++) {
            $this->save();
        }

        $store = new WatchHistoryStore($this->logger);
        $store->prune('plex-1', 1);

        self::assertContains($full->name, array_map(static fn(WatchHistorySave $save): string => $save->name, $store->saves()));
    }

    /**
     * A server that lost its watch history saves nearly nothing from then on, and those saves do not
     * push out the last full save of an account while a newer one holds less than half of its marks.
     * Once the newer saves hold half or more, the full save goes as any other.
     */
    public function testTheFullestSaveOfAnAccountStaysWhileANewerOneHoldsLessThanHalfOfItsMarks(): void
    {
        foreach (['5101', '5102', '5201', '5202'] as $key) {
            $this->server->mark('1', $key, new WatchState(true, 1));
        }
        $full = $this->saveAt(1);
        $this->server->states['1'] = ['5101' => new WatchState(true, 1)];
        for ($i = 2; $i < 5; $i++) {
            $this->saveAt($i);
        }
        $store = new WatchHistoryStore($this->logger);
        $names = static fn(): array => array_map(static fn(WatchHistorySave $save): string => $save->name, $store->saves());

        self::assertCount(2, $store->prune('plex-1', 1));
        self::assertContains($full->name, $names(), 'One mark of four is less than half.');

        $this->server->states['1'] = ['5101' => new WatchState(true, 1), '5102' => new WatchState(true, 1)];
        $this->saveAt(5);
        $this->server->states['1'] = [];
        $this->saveAt(6);
        self::assertContains($full->name, $names());
        $store->prune('plex-1', 1);
        self::assertContains($full->name, $names(), 'The save of no marks is newer and holds less than half.');

        $this->server->states['1'] = ['5101' => new WatchState(true, 1), '5102' => new WatchState(true, 1)];
        $this->saveAt(7);
        $store->prune('plex-1', 1);
        self::assertNotContains($full->name, $names(), 'Two marks of four is half, and no newer save holds less.');
    }

    public function testAnAccountThatCannotBeReadIsNamedAndNoneOfItIsSaved(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $this->server->silent = ['2'];
        $this->server->unread = [new UnreadWatchAccount('Alex', 'Friends outside the Plex Home are left alone.')];

        $save = $this->save();

        self::assertSame(['1'], array_map(strval(...), array_keys($save->accounts)));
        self::assertSame(['Alex', 'Sam'], array_map(static fn(UnreadWatchAccount $account): string => $account->name, $save->unread));
        $this->server->silent = [];
        $this->restore($save, new WatchRestoreRequest(exact: true));
        self::assertSame([], $this->server->writes, 'What was not read is not taken for what was not watched.');
    }

    /**
     * A run that saves and restores with the accounts it listed once asks the server for them once,
     * and an account that left the server after that listing, whose reads then fail, is named as
     * gone rather than as an account that failed, because the failure has the restore list the
     * accounts again.
     */
    public function testARunListsTheAccountsOnceAndStillNoticesAnAccountThatLeft(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $listed = new RunWatchAccounts();
        $save = $this->saver()->save($this->connection(), 'test', listed: $listed)->getValue();
        $this->server->states = [];
        $this->server->reads = [];
        unset($this->server->names['2']);
        $this->server->silent = ['2'];

        $restored = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, null, null, $listed);

        self::assertTrue($restored->isSuccess());
        self::assertSame(['Sam The server no longer has this account.'], array_map(static fn(UnreadWatchAccount $account): string => $account->name . ' ' . $account->reason, $restored->getValue()->unread()));
        self::assertSame(1, count(array_keys($this->server->reads, 'accounts', true)), 'The restore lists the accounts again only when the marks of Sam fail.');
    }

    public function testAnAccountWhosePersonCannotBeCheckedTakesNoneOfTheSavedPersonsMarks(): void
    {
        $this->server->persons = ['1' => 'robin'];
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->unchecked = ['1' => 'Nothing can say who this is now.'];

        $report = $this->restore($save);

        self::assertSame(['Sam 5101'], $this->server->writes);
        self::assertSame([['Robin', 'Nothing can say who this is now.']], array_map(static fn(UnreadWatchAccount $account): array => [$account->name, $account->reason], $report->unread()));
    }

    /**
     * A save made while nobody could be asked who the account is names nobody, so a later restore
     * would put its marks on whoever signs in then. The save records it, and a restore takes none of them.
     */
    public function testASaveMadeWhileThePersonCouldNotBeCheckedPutsItsMarksOnNobody(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $this->server->unchecked = ['1' => 'Nothing can say who this is now.'];
        $save = $this->save();
        self::assertSame(['Robin' => true, 'Sam' => false], array_column($save->accounts, 'unchecked', 'name'));
        $this->server->states = [];
        $this->server->unchecked = [];
        $this->server->persons = ['1' => 'someone-else'];

        $report = $this->restore((new WatchHistoryStore($this->logger))->find($save->name) ?? self::fail('The save is listed.'));

        self::assertSame(['Sam 5101'], $this->server->writes);
        self::assertSame(
            [['Robin', 'When this history was saved, Tabularr could not check which person this account signs in as, so its saved marks may be another person\'s, and none of them are put on the account that signs in now. To restore this account, choose a save made at another time, when the check worked.']],
            array_map(static fn(UnreadWatchAccount $account): array => [$account->name, $account->reason], $report->unread()),
        );
    }

    /** The closing line names each account as its row in the save does, though the server calls it otherwise now. */
    public function testTheReportNamesEachAccountByTheNameInTheSave(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $this->server->unchecked = ['1' => 'Nothing can say who this is now.'];
        $save = $this->save();
        $this->server->states = [];
        $this->server->unchecked = [];
        $this->server->names = ['1' => 'Plex Main', '2' => 'Samantha'];

        $report = $this->restore((new WatchHistoryStore($this->logger))->find($save->name) ?? self::fail('The save is listed.'));

        // The stand-in server notes each write under the name the restore gives the account.
        self::assertSame(['Sam 5101'], $this->server->writes);
        self::assertSame(['Robin'], array_map(static fn(UnreadWatchAccount $account): string => $account->name, $report->unread()));
        self::assertSame(['Sam'], array_values(array_column($report->counts(), 'name')));
    }

    public function testAnAccountThatLeftIsNamedAndTheOthersAreRestored(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        unset($this->server->names['2']);

        $report = $this->restore($save);

        self::assertSame(['Robin 5101'], $this->server->writes);
        self::assertSame(['Sam'], array_map(static fn(UnreadWatchAccount $account): string => $account->name, $report->unread()));
    }

    public function testOneAccountAlone(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5101', new WatchState(true, 1));
        $saved = $this->saver()->save($this->connection(), 'Test', ['2']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $save = $saved->getValue();
        self::assertSame(['Sam'], array_column($save->accounts, 'name'));

        $this->server->states = [];
        $this->restore($this->save(), new WatchRestoreRequest(accountIds: ['1']));
        $this->restore($save, new WatchRestoreRequest(accountIds: ['1']));
        self::assertSame([], $this->server->writes);
        $this->restore($save);
        self::assertSame(['Sam 5101'], $this->server->writes);
    }

    public function testAWriteTheServerDoesNotKeepIsAFailureAndNoChange(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->forgets = true;

        $report = $this->restore($save);

        self::assertSame([0, 1], [$report->total('changed'), $report->total('failed')]);
    }

    /**
     * Plex was seen to show two of ten marks as they were 1 ms after the last write, and as written
     * at the next read. Only the marks that differ are read again, and one the second read finds is
     * put back in the report too.
     */
    public function testAMarkTheServerShowsLateIsReadAgainAndIsPutBack(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('1', '5102', new WatchState(true, 2));
        $save = $this->save();
        $this->server->states = [];
        $this->server->late = ['5102'];
        $this->onWait = $this->server->catchUp(...);
        $this->server->itemReads = [];

        $report = $this->restore($save);

        self::assertSame([2, 0], [$report->total('changed'), $report->total('failed')]);
        self::assertSame(['5102'], end($this->server->itemReads), 'Only the mark that differed is read again.');
        self::assertSame(SettingsRegistry::WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS * 1000, $this->waitedUs);
    }

    /**
     * A server that takes a mark three seconds after it answered the write, as one behind a slow disk
     * or a proxy does, shows it at a read after the first. The mark is put back, and the run says no
     * mark failed.
     */
    public function testAMarkTheServerTakesLaterThanTheFirstReadIsPutBack(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('1', '5102', new WatchState(true, 2));
        $save = $this->save();
        $this->server->states = [];
        $this->server->late = ['5102'];
        $this->onWait = function (): void {
            if ($this->waitedUs >= 3_000_000) {
                $this->server->catchUp();
            }
        };

        $report = $this->restore($save);

        self::assertSame([2, 0], [$report->total('changed'), $report->total('failed')]);
        self::assertGreaterThanOrEqual(3_000_000, $this->waitedUs);
        self::assertLessThan(SettingsRegistry::WATCH_HISTORY_READ_AGAIN_FOR_MILLISECONDS * 1000, $this->waitedUs, 'The run stops waiting once every mark holds.');
    }

    /**
     * The marks of every account that differ are read again together once the run wrote them all, so
     * two accounts wait as long as one.
     */
    public function testTheMarksOfEveryAccountThatDifferAreReadAgainAfterOneWait(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5102', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->late = ['5101', '5102'];
        $this->onWait = $this->server->catchUp(...);

        $report = $this->restore($save);

        self::assertSame([2, 0], [$report->total('changed'), $report->total('failed')]);
        self::assertSame(SettingsRegistry::WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS * 1000, $this->waitedUs);
    }

    public function testAnAccountWhoseMarksAllReadBackRightWaitsForNothing(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];

        self::assertSame(1, $this->restore($save)->total('changed'));
        self::assertSame(0, $this->waitedUs);
    }

    /**
     * The marks of an account are written in batches, and what is cleared after them in batches of its
     * own. The run waits for the marks of every account at once, as long as a server may take to show
     * a mark, and says then that the server did not take them.
     */
    public function testAServerThatKeepsNoMarkIsWaitedForOnceForTheRun(): void
    {
        $marks = SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE + 2;
        for ($episode = 1; $episode <= $marks; $episode++) {
            $this->server->add((string) (6000 + $episode), '/data/Other/S05E' . $episode . '.mkv', 5, $episode, 'Episode ' . $episode);
            $this->server->mark('1', (string) (6000 + $episode), new WatchState(true, 1));
            $this->server->mark('2', (string) (6000 + $episode), new WatchState(true, 1));
        }
        $save = $this->save();
        $this->server->states = ['1' => ['5201' => new WatchState(true, 1)]];
        $this->server->forgets = true;

        $report = $this->restore($save, new WatchRestoreRequest(exact: true));

        self::assertSame(2 * $marks + 1, $report->total('failed'));
        self::assertSame(SettingsRegistry::WATCH_HISTORY_READ_AGAIN_FOR_MILLISECONDS * 1000, $this->waitedUs);
    }

    public function testACanceledRunIsNotKeptWaitingForAMarkThatDiffers(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->forgets = true;
        $stopped = false;
        $this->onWait = static function () use (&$stopped): void {
            $stopped = true;
        };

        $report = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, static function () use (&$stopped): bool {
            return $stopped;
        })->getValue();

        self::assertSame([1, 0, 1], [$report->total('unseen'), $report->total('failed'), $report->total('written')], 'The mark is told as written and not seen yet, which the server may still keep.');
        self::assertLessThan(SettingsRegistry::WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS * 1000, $this->waitedUs);
        self::assertSame([WatchRestoreLine::NOT_SEEN_YET], array_column(array_map(static fn(WatchRestoreLine $line): array => $line->toArray(), $this->linesOf($save, $stopped)), 'problem'));
    }

    /**
     * Write .plexmatch Files restores each series on its own, and a server that keeps no mark held
     * each of those restores for the whole wait, about 100 minutes for 100 series. The restores of one
     * run share the wait, so the second restore reads its marks once and waits for nothing.
     */
    public function testTheRestoresOfOneRunWaitOnceForAServerThatKeepsNoMark(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->forgets = true;
        $run = new RunWatchAccounts();

        $first = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, null, null, $run)->getValue();
        $waited = $this->waitedUs;
        $second = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, null, null, $run)->getValue();

        self::assertSame(SettingsRegistry::WATCH_HISTORY_READ_AGAIN_FOR_MILLISECONDS * 1000, $waited);
        self::assertSame($waited, $this->waitedUs, 'The second restore of the run waits for nothing.');
        self::assertSame([1, 1], [$first->total('failed'), $second->total('failed')], 'Each still reads its mark once more and tells it.');

        self::assertTrue($this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, null, null, new RunWatchAccounts())->isSuccess());
        self::assertSame(2 * $waited, $this->waitedUs, 'Another run waits again.');
    }

    /**
     * A server that takes a mark seconds late keeps it, so a later restore of the run waits for its
     * marks too, rather than calling them not taken.
     */
    public function testARunWaitsAgainOnAServerThatTookItsMarksLate(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();
        $this->server->states = [];
        $this->server->late = ['5101'];
        $this->onWait = $this->server->catchUp(...);
        $run = new RunWatchAccounts();

        $first = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, null, null, $run)->getValue();
        $this->server->states = [];
        $this->server->late = ['5101'];
        $second = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), null, null, null, $run)->getValue();

        self::assertSame([1, 1], [$first->total('changed'), $second->total('changed')]);
        self::assertSame([0, 0], [$first->total('failed'), $second->total('failed')]);
        self::assertSame(2 * SettingsRegistry::WATCH_HISTORY_READ_AGAIN_AFTER_MILLISECONDS * 1000, $this->waitedUs, 'Each restore waited for its mark.');
    }

    /** The account stops being read between two batches, so the marks of the first one are still told. */
    public function testAMarkThatDiffersIsToldWhereTheAccountFailsAfterIt(): void
    {
        $marks = SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE + 1;
        for ($episode = 1; $episode <= $marks; $episode++) {
            $this->server->add((string) (6000 + $episode), '/data/Other/S05E' . $episode . '.mkv', 5, $episode, 'Episode ' . $episode);
            $this->server->mark('1', (string) (6000 + $episode), new WatchState(true, 1));
        }
        $save = $this->save();
        $this->server->states = [];
        $this->server->forgets = true;
        $reads = 0;
        $this->server->onRead = function () use (&$reads): void {
            $this->server->silent = ++$reads > 2 ? ['1'] : [];
        };

        $report = $this->restore($save);

        self::assertSame(SettingsRegistry::WATCH_HISTORY_RESTORE_BATCH_SIZE, $report->total('failed'));
        self::assertNotSame([], $report->unread());
    }

    public function testTheFileHoldsNoAccessAndIsTheAppsAlone(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $save = $this->save();

        $dir = AppDataRoot::watchHistoryDir() . '/' . $save->name;
        $text = file_get_contents($dir . '/manifest.json') . gzdecode((string) file_get_contents($dir . '/marks.jsonl.gz'));
        self::assertStringContainsString('Robin', $text);
        self::assertStringNotContainsString('access-of-Robin', $text);
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame([0700, 0600, 0600], array_map(
                static fn(string $path): int => fileperms($path) & 0777,
                [$dir, $dir . '/manifest.json', $dir . '/marks.jsonl.gz'],
            ));
        }
    }

    public function testTheListIsNewestFirstAndADeletedSaveIsGone(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $first = $this->save();
        $second = $this->save();
        $store = new WatchHistoryStore($this->logger);
        self::assertSame([$second->name, $first->name], array_map(static fn(WatchHistorySave $save): string => $save->name, $store->saves()));

        self::assertTrue($store->delete($second)->isSuccess());
        self::assertSame([$first->name], array_map(static fn(WatchHistorySave $save): string => $save->name, $store->saves()));
        rename(AppDataRoot::watchHistoryDir() . '/' . $first->name, AppDataRoot::resolve() . '/elsewhere');
        self::assertNull($store->find('../elsewhere'), 'A name from a request reaches nothing but a save.');
    }

    public function testADamagedSaveRestoresNothing(): void
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('1', '5102', new WatchState(true, 1));
        $save = $this->save();
        $path = AppDataRoot::watchHistoryDir() . '/' . $save->name . '/marks.jsonl.gz';
        $lines = explode("\n", (string) gzdecode((string) file_get_contents($path)));
        file_put_contents($path, (string) gzencode($lines[0] . "\n"));
        $this->server->states = [];

        $restored = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest());

        self::assertTrue($restored->isFailure());
        self::assertSame([], $this->server->writes);
    }

    /** @param array<array-key, string> $series */
    private function save(array $series = []): WatchHistorySave
    {
        $saved = $this->saver()->save($this->connection(), 'Test', [], $series);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue();
    }

    /** A save dated the given seconds after the first, so saves made within one second keep their order. */
    private function saveAt(int $seconds): WatchHistorySave
    {
        $save = $this->save();
        $manifest = AppDataRoot::watchHistoryDir() . '/' . $save->name . '/' . WatchHistoryStore::MANIFEST;
        $read = json_decode((string) file_get_contents($manifest), true);
        self::assertIsArray($read);
        $read['saved_at'] = 1_700_000_000 + $seconds;
        file_put_contents($manifest, (string) json_encode($read));

        return $save;
    }

    /** @param array<array-key, list<string>> $sees the libraries each account sees while it is saved */
    private function saveWith(array $sees): WatchHistorySave
    {
        $this->server->sees = $sees;
        $save = $this->save();
        $this->server->sees = [];

        return $save;
    }

    /**
     * The lines of a restore that is canceled as it first waits.
     *
     * @return list<WatchRestoreLine>
     */
    private function linesOf(WatchHistorySave $save, bool &$stopped): array
    {
        $this->server->states = [];
        $stopped = false;
        $lines = [];
        $restored = $this->restorer()->restore($save, $this->connection(), new WatchRestoreRequest(), static function (WatchRestoreLine $line) use (&$lines): void {
            $lines[] = $line;
        }, static function () use (&$stopped): bool {
            return $stopped;
        });
        self::assertTrue($restored->isSuccess(), $restored->getMessage());

        return $lines;
    }

    /** @phpstan-impure */
    private function restore(WatchHistorySave $save, ?WatchRestoreRequest $request = null): WatchRestoreReport
    {
        $this->lines = [];
        $restored = $this->restorer()->restore($save, $this->connection(), $request ?? new WatchRestoreRequest(), function (WatchRestoreLine $line): void {
            $this->lines[] = $line;
        });
        self::assertTrue($restored->isSuccess(), $restored->getMessage());

        return $restored->getValue();
    }
}
