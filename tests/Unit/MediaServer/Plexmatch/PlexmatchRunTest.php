<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\Config\AppDataRoot;
use App\Config\InstallationId;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Files\PrivateDataFile;
use App\Core\Files\TransferMethod;
use App\Core\Files\TransferReport;
use App\Core\Files\TransferVerification;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\NewTitleReads;
use App\MediaServer\Plexmatch\PlexmatchDisk;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchNoLine;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchRepository;
use App\MediaServer\Plexmatch\PlexmatchResult;
use App\MediaServer\Plexmatch\PlexmatchResultKind;
use App\MediaServer\Plexmatch\PlexmatchRun;
use App\MediaServer\Plexmatch\PlexmatchRunOptions;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\MediaServer\Plexmatch\PlexmatchWait;
use App\MediaServer\Plexmatch\PlexmatchWatchHistory;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchDatabaseIdentityRepository;
use App\MediaServer\WatchHistory\WatchFileRepository;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchHistoryWriter;
use App\MediaServer\WatchHistory\WatchRestoreRunFactory;
use App\MediaServer\WatchHistory\WatchState;
use App\Tasks\User\Metadata\AbstractPlexmatchTask;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\FakePlexmatchReader;
use Tests\Support\FakeWatchHistory;
use Tests\Support\FileTransferFactory;
use Tests\Support\PlexmatchDatabaseTest;
use Tests\Support\SeriesWritersFactory;
use Tests\Support\StubConnectionRegistry;

/** Writing and removing one series' file, with a Plex server that reads it as Plex does. */
final class PlexmatchRunTest extends PlexmatchDatabaseTest
{
    use PinsATemporaryDataRoot;

    private const array PLACED = ['Season 01/S01E01.mkv' => '1:1', 'Season 01/S01E02.mkv' => '1:2', 'Season 02/S02E01.mkv' => '1:3', 'Season 02/S02E02.mkv' => '1:4'];
    private const array OWN = ['Season 01/S01E01.mkv' => '1:1', 'Season 01/S01E02.mkv' => '1:2', 'Season 02/S02E01.mkv' => '2:1', 'Season 02/S02E02.mkv' => '2:2'];

    private FakeWatchHistory $watched;

    /** @var list<array<mixed>> the titles merged */
    private array $merged = [];

    private ?PlexmatchDisk $plexmatchDisk = null;

    /** @var Result<null>|null Why the series' history may not be moved, or null. */
    private ?Result $owed = null;

    private ?PlexmatchRepository $plexmatchRecords = null;

    /** @var list<string> the title folders read from the server again */
    private array $synced = [];

    /** @var list<array{string, bool}> the series folders read as a library scan reads one it finds, each with whether its providers were read */
    private array $readSeries = [];

    /** What the reads of a series no scan has read write, as a scan's Sonarr sync and TMDB pass would, or null for none. */
    private ?\Closure $scanReads = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinTemporaryDataRoot();
        $this->watched = new FakeWatchHistory();
        foreach (array_keys(self::OWN) as $index => $path) {
            $this->watched->add((string) (5000 + $index), self::SERVER . '/' . $path, 1, $index + 1, 'Episode');
        }
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        parent::tearDown();
    }

    public function testADryRunWritesNothingAndSaysWhatItWould(): void
    {
        $result = $this->plexmatchRun(dryRun: true)->write($this->folder);

        self::assertSame([PlexmatchResultKind::Would, 'Would write 2 lines for 4 files'], [$result->kind, $result->summary]);
        self::assertContains('2 files are right by their names.', $result->details);
        self::assertContains('2 files move to another season or number in Plex. Posters and locks set by hand on those episodes are lost.', $result->details);
        self::assertSame(PlexmatchText::of(self::lines()), $result->file);
        self::assertNull($this->file());
        self::assertNull($this->record());
        self::assertSame([], $this->plex->scanned);
        self::assertSame([], $this->saves());
    }

    /**
     * 904 1: a release sample beside an episode's file, which no media manager lists while Sonarr
     * lists the episode's file, gets no line and is no file of the run, and the episode keeps its line,
     * where on lab guest 1688 neither got one and Plex placed the episode by its file name.
     */
    public function testAReleaseSampleBesideAListedFileGetsNoLine(): void
    {
        $sample = $this->folder . '/Season 02/Some.Show.S02E01.sample.mkv';
        file_put_contents($sample, 'video');
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (901, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (201, 901, 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (901, 901, '{$sample}', 'Some.Show.S02E01.sample', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (201, 1, 'sonarr', '201', '" . self::NOW . "', '" . self::NOW . "')");

        $result = $this->plexmatchRun(dryRun: true)->write($this->folder);

        self::assertSame([PlexmatchResultKind::Would, 'Would write 2 lines for 4 files'], [$result->kind, $result->summary]);
        self::assertSame(PlexmatchText::of(self::lines()), $result->file);
    }

    /**
     * Where no media manager lists the episode's file or the sample, a sample of 45 seconds beside a
     * file of its episode of 23 minutes gets no line and is no file of the run, by the lengths
     * MediaInfo read, and the episode keeps its line.
     */
    public function testAShortSampleBesideALongerUnlistedFileGetsNoLine(): void
    {
        $sample = $this->folder . '/Season 02/Some.Show.S02E01.sample.mkv';
        file_put_contents($sample, 'video');
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (901, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (201, 901, 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (901, 901, '{$sample}', 'Some.Show.S02E01.sample', 'mkv', 1, 1, '" . self::NOW . "')");
        foreach ([201 => 1380.0, 901 => 45.0] as $fileId => $seconds) {
            $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, created_at, updated_at)
                VALUES ({$fileId}, 1, 1, {$seconds}, '" . self::NOW . "', '" . self::NOW . "')");
        }

        $result = $this->plexmatchRun(dryRun: true)->write($this->folder);

        self::assertSame([PlexmatchResultKind::Would, 'Would write 2 lines for 4 files'], [$result->kind, $result->summary]);
        self::assertSame(PlexmatchText::of(self::lines()), $result->file);
    }

    public function testALiveRunWritesHasPlexReadItAndPutsTheWatchHistoryBack(): void
    {
        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Done, 'Wrote 2 lines for 4 files'], [$result->kind, $result->summary]);
        self::assertSame(PlexmatchText::of(self::lines()), $this->file());
        self::assertSame(self::PLACED, $this->plex->places());
        self::assertSame(['7 ' . self::SERVER], $this->plex->scanned);
        self::assertSame([$this->folder], $this->synced, 'A moved file is another item of the server, so the app reads the series again.');
        $record = $this->record();
        self::assertSame([PlexmatchState::Written, false, 'tmdbAiring'], [$record?->state, $record?->readOwed, $record?->order]);
        self::assertEquals(self::lines(), $record?->lines);
        $saves = $this->saves();
        self::assertSame([['900'], ['Some Show'], 'why'], [$saves[0]->seriesIds, $saves[0]->titles, $saves[0]->reason]);
    }

    public function testWhatASecondFileTookOverIsPutBack(): void
    {
        $this->watched->mark('1', '5002', new WatchState(true, 2, 500_000));
        // Plex moves the state to the episode that takes the number, which is another file's.
        $this->plex = new FakePlexmatchReader($this->folder, self::SERVER, function (): void {
            $this->watched->mark('1', '5002', new WatchState());
            $this->watched->mark('1', '5003', new WatchState(true, 2, 500_000));
        });

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertContains('Watch history: 2 marks were put back.', $result->details, implode(' ', $result->details));
        self::assertSame([2, 0], [$this->watched->states['1']['5002']->plays, $this->watched->states['1']['5003']->plays]);
    }

    public function testASecondRunHasNothingToDo(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->plex->scanned = [];

        self::assertRefused(PlexmatchRefusal::Current, $this->plexmatchRun()->write($this->folder));
        self::assertSame([], $this->plex->scanned);
    }

    public function testARenamedFileGetsItsLineAgain(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->renameFile(201, 'S02E01 [1080p].mkv');

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame('Changed 1 line', $result->summary);
        self::assertStringContainsString('ep: S01E03: Season 02/S02E01 [1080p].mkv', (string) $this->file());
        self::assertStringNotContainsString('S02E01.mkv', (string) $this->file());
        self::assertSame('1:3', $this->plex->places()['Season 02/S02E01 [1080p].mkv']);
    }

    public function testALineThatIsNoLongerWantedIsTakenBackInPlexToo(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review' WHERE media_entry_id = 202");

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame('Changed 1 line', $result->summary);
        self::assertSame('2:2', $this->plex->places()['Season 02/S02E02.mkv']);
    }

    public function testSomeoneElsesFileStays(): void
    {
        file_put_contents($this->folder . '/.plexmatch', "title: Some Show\n");

        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun()->write($this->folder));
        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun()->remove($this->folder));
        self::assertSame("title: Some Show\n", $this->file());
    }

    /** The save of a large run takes minutes, and Sonarr writes its own file at any refresh. */
    public function testAFileSomeoneWritesWhileTheHistoryIsSavedStays(): void
    {
        $this->watched->onRead = function (): void {
            file_put_contents($this->folder . '/.plexmatch', "title: Some Show\n");
        };

        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun()->write($this->folder));
        self::assertSame("title: Some Show\n", $this->file());
        self::assertNull($this->record());
    }

    public function testAFileSomeoneChangesBeforeItIsEmptiedStays(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->watched->onRead = function (): void {
            file_put_contents($this->folder . '/.plexmatch', "title: Some Show\n");
        };

        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun()->remove($this->folder));
        self::assertSame("title: Some Show\n", $this->file());
        self::assertNull($this->record());
    }

    /** The process ends between the file and its record, whichever is written first. */
    /** A Write and a Remove of one series run at the same time, and the second finds the first one's file. */
    public function testAFileAnotherRunOfTheAppChangesMeanwhileStaysTheApps(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->renameFile(201, 'S02E01 [1080p].mkv');
        $this->watched->onRead = function (): void {
            file_put_contents($this->folder . '/.plexmatch', "other");
            self::assertSucceeded($this->records()->save(new PlexmatchRecord($this->folder, 1, PlexmatchState::Written, PlexmatchText::hash("other"), [], 'tmdbAiring')));
        };

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame(PlexmatchResultKind::Failed, $result->kind);
        self::assertSame("other", $this->file());
        self::assertSame(PlexmatchText::hash("other"), $this->record()?->hash, 'The app still knows it.');
    }

    public function testAFileOfARunThatWasKilledIsStillTheApps(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->renameFile(201, 'S02E01 [1080p].mkv');
        $before = $this->record();
        self::assertNotNull($before);
        $this->killedBefore('record');
        self::assertStringContainsString('[1080p]', (string) $this->file());
        self::assertSame('Wrote 2 lines for 4 files', $this->plexmatchRun()->write($this->folder)->summary);
        self::assertSame([PlexmatchState::Written, false], [$this->record()?->state, $this->record()?->readOwed]);
        self::assertRefused(PlexmatchRefusal::Current, $this->plexmatchRun()->write($this->folder));

        $this->renameFile(202, 'S02E02 [1080p].mkv');
        $this->killedBefore('file');
        self::assertStringNotContainsString('S02E02 [1080p]', (string) $this->file());
        self::assertSame('Wrote 2 lines for 4 files', $this->plexmatchRun()->write($this->folder)->summary);
        self::assertStringContainsString('S02E02 [1080p]', (string) $this->file());

        self::assertSame('Removed the file', $this->plexmatchRun()->remove($this->folder)->summary);
        self::assertNull($this->file());
    }

    public function testAWriteTheFolderRefusesLeavesTheRecordAsItWas(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $before = $this->record();
        $this->renameFile(201, 'S02E01 [1080p].mkv');
        $this->plexmatchDisk = $this->refusingDisk();

        self::assertSame(PlexmatchResultKind::Failed, $this->plexmatchRun()->write($this->folder)->kind);
        self::assertEquals($before, $this->record());

        $this->plexmatchDisk = $this->refusingDisk();
        self::assertSame(PlexmatchResultKind::Failed, $this->plexmatchRun()->remove($this->folder)->kind);
        self::assertEquals($before, $this->record());
    }

    /** A first run that was ended saved the history before Plex read the file, and a second would save what Plex made of it. */
    public function testAReadThatWasOwedIsPutBackFromTheSaveBeforeTheFile(): void
    {
        $this->watched->mark('1', '5002', new WatchState(true, 2, 100));
        $this->plex->scans = false;
        $this->plexmatchRun()->write($this->folder);
        // Plex reads the file by itself, and the mark goes to the episode that has the number now.
        $this->watched->mark('1', '5002', new WatchState());
        $this->watched->mark('1', '5003', new WatchState(true, 2, 100));
        $this->plex->scans = true;

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertContains('Watch history: 2 marks were put back.', $result->details, implode(' ', $result->details));
        self::assertSame([2, 0], [$this->watched->states['1']['5002']->plays, $this->watched->states['1']['5003']->plays]);
        self::assertCount(1, $this->saves());
    }

    /** Another server at the address numbers its series from the same counter, and its marks are in no save of the first. */
    public function testASaveOfAnotherServerAtTheAddressIsNotTheOneOfItsRun(): void
    {
        $this->watched->mark('1', '5002', new WatchState(true, 2, 100));
        $this->plex->scans = false;
        $this->plexmatchRun()->write($this->folder);
        $this->watched->id = 'server-2';
        $this->plex->scans = true;

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertCount(2, $this->saves());
        self::assertSame([[], 2], [preg_grep('/could not be put back/', $result->details), $this->watched->states['1']['5002']->plays], implode(' ', $result->details));
    }

    public function testASaveFromLongBeforeTheFileIsNotTheOneOfItsRun(): void
    {
        $this->plex->scans = false;
        $this->plexmatchRun()->write($this->folder);
        $this->exec("UPDATE plexmatch_files SET written_at = datetime('now', '+2 days')");
        $this->plex->scans = true;

        $this->plexmatchRun()->write($this->folder);

        self::assertCount(2, $this->saves());
    }

    public function testARemovalThatWasOwedIsPutBackFromTheSaveBeforeIt(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->watched->mark('1', '5002', new WatchState(true, 2, 100));
        $this->plex->scans = false;
        self::assertSame('Emptied the file, which the next run deletes', $this->plexmatchRun()->remove($this->folder)->summary);
        $this->watched->mark('1', '5002', new WatchState());
        $this->watched->mark('1', '5003', new WatchState(true, 2, 100));
        $this->plex->scans = true;

        self::assertSame('Removed the file', $this->plexmatchRun()->remove($this->folder)->summary);

        self::assertSame([2, 0], [$this->watched->states['1']['5002']->plays, $this->watched->states['1']['5003']->plays]);
    }

    /** What the account watched would be in no save. */
    public function testNothingIsWrittenWhenAnAccountCouldNotBeRead(): void
    {
        $this->watched->unread = [new UnreadWatchAccount('Home users and friends', 'plex.tv could not be reached.', failed: true, everyone: true)];

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame(PlexmatchResultKind::Failed, $result->kind);
        self::assertStringContainsString('Home users and friends on Plex could not be read. plex.tv could not be reached. Run this again later', $result->summary);
        self::assertNull($this->file());
    }

    public function testALineAddedByHandMakesTheFileTheirs(): void
    {
        $this->plexmatchRun()->write($this->folder);
        file_put_contents($this->folder . '/.plexmatch', "ep: S09E09: x.mkv\n", FILE_APPEND);
        $held = $this->file();

        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun(dryRun: true)->write($this->folder));
        self::assertNotNull($this->record(), 'A dry run forgets nothing.');
        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun()->write($this->folder));
        self::assertRefused(PlexmatchRefusal::SomeoneElses, $this->plexmatchRun()->remove($this->folder));
        self::assertSame($held, $this->file());
        self::assertNull($this->record());
    }

    public function testAFileSomeoneDeletedIsWrittenAgain(): void
    {
        $this->plexmatchRun()->write($this->folder);
        unlink($this->folder . '/.plexmatch');

        self::assertSame('Wrote 2 lines for 4 files', $this->plexmatchRun()->write($this->folder)->summary);
        self::assertNotNull($this->file());
    }

    public function testNothingIsWrittenWhilePlexDoesNotAnswer(): void
    {
        $this->plex->answers = false;

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Failed, 'Plex did not answer.'], [$result->kind, $result->summary]);
        self::assertNull($this->file());
    }

    /** A paused Plex is asked nothing by the stored id of the series, and no file is written. */
    public function testNothingIsWrittenWhilePlexIsPaused(): void
    {
        $this->paused = 'Plex answers as another server.';

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Failed, 'Plex answers as another server.'], [$result->kind, $result->summary]);
        self::assertNull($this->file());
    }

    public function testAFilePlexDidNotReadIsReadByTheNextRun(): void
    {
        $this->plex->scans = false;
        $result = $this->plexmatchRun()->write($this->folder);
        self::assertContains(NameMark::fromStars('Plex has not read the file yet. It reads it at its next scan. The watch history is saved, and *Restore Watch History* puts it back after that.'), $result->details);
        self::assertTrue($this->record()?->readOwed);
        self::assertSame([], $this->synced);

        $this->plex->scans = true;
        self::assertSame('Would have Plex read the file', $this->plexmatchRun(dryRun: true)->write($this->folder)->summary);
        self::assertSame('Asked Plex to read the file', $this->plexmatchRun()->write($this->folder)->summary);
        self::assertSame(self::PLACED, $this->plex->places());
        self::assertFalse($this->record()?->readOwed);
        self::assertRefused(PlexmatchRefusal::Current, $this->plexmatchRun()->write($this->folder));
    }

    public function testWithRefreshOffPlexIsNotAsked(): void
    {
        $result = $this->plexmatchRun(refresh: false)->write($this->folder);

        self::assertSame([], $this->plex->scanned);
        self::assertContains('Plex reads the file at its next scan.', $result->details);
        self::assertContains(NameMark::fromStars('Watch history was saved, and *Restore Watch History* puts it back after that.'), $result->details);
        self::assertTrue($this->record()?->readOwed);
        self::assertRefused(PlexmatchRefusal::Current, $this->plexmatchRun(refresh: false)->write($this->folder));
    }

    public function testEpisodesPlexHasNoneForAreCounted(): void
    {
        $this->plex->known = ['1:1', '1:2', '1:3'];

        self::assertContains('Plex has no episode for 1 file yet.', $this->plexmatchRun()->write($this->folder)->details);
    }

    public function testAConnectionThatMayNotWriteWatchHistoryLeavesTheSeriesAlone(): void
    {
        $this->allowed = [];

        $result = $this->plexmatchRun()->write($this->folder);
        self::assertSame('Plex', $result->orderName);
        self::assertRefused(PlexmatchRefusal::WatchHistoryNotAllowed, $result);
        self::assertNull($this->file());

        self::assertSame(PlexmatchResultKind::Done, $this->plexmatchRun(save: false)->write($this->folder)->kind);
        self::assertSame([], $this->saves());
    }

    public function testAWatchHistoryThatCannotBeSavedLeavesTheSeriesAlone(): void
    {
        $result = $this->plexmatchRun(series: [])->write($this->folder);

        self::assertSame(PlexmatchResultKind::Failed, $result->kind);
        self::assertStringContainsString('The watch history of Plex could not be saved', $result->summary);
        self::assertNull($this->file());
    }

    public function testAFileThatWasJustImportedIsMatchedBeforeTheLinesArePlanned(): void
    {
        $this->plexmatchRun()->write($this->folder);
        self::assertSame([], $this->merged, 'Every file was judged.');

        $this->episode(2, 3, 'S02E03.mkv');
        $this->exec("UPDATE metadataprovider_episode_orders SET members_json = replace(members_json, ']]', '],[1,5,null,\"45\"]]')");
        $this->plexmatchRun(dryRun: true)->write($this->folder);
        self::assertSame([], $this->merged, 'A dry run merges nothing.');
        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([[1]], $this->merged);
        self::assertSame('Changed 1 line', $result->summary);
        self::assertStringContainsString('ep: S01E05: Season 02/S02E03.mkv', (string) $this->file());
    }

    public function testARemovalEmptiesTheFileHasPlexReadItAndDeletesIt(): void
    {
        $this->plexmatchRun()->write($this->folder);

        $result = $this->plexmatchRun()->remove($this->folder);

        self::assertSame([PlexmatchResultKind::Done, 'Removed the file'], [$result->kind, $result->summary]);
        self::assertContains('Plex shows 2 files by their own numbers again.', $result->details);
        self::assertSame(self::OWN, $this->plex->places());
        self::assertNull($this->file());
        self::assertNull($this->record());
        self::assertRefused(PlexmatchRefusal::NoneWritten, $this->plexmatchRun()->remove($this->folder));
    }

    public function testADryRemovalChangesNothing(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $held = $this->file();

        self::assertSame('Would remove the file', $this->plexmatchRun(dryRun: true)->remove($this->folder)->summary);
        self::assertSame($held, $this->file());
    }

    public function testAFilePlexCouldNotBeAskedAboutStaysEmptyUntilTheNextRun(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->plex->scans = false;

        $result = $this->plexmatchRun()->remove($this->folder);

        self::assertSame('Emptied the file, which the next run deletes', $result->summary);
        self::assertSame('', $this->file());
        self::assertSame(PlexmatchState::Emptied, $this->record()?->state);
        self::assertSame(self::PLACED, $this->plex->places());

        $this->plex->scans = true;
        self::assertSame('Removed the file', $this->plexmatchRun()->remove($this->folder)->summary);
        self::assertSame(self::OWN, $this->plex->places());
        self::assertNull($this->file());
    }

    /**
     * A run that does not refresh Plex never sees Plex read the empty file, so it cannot delete it,
     * and a second such run leaves the file as it is and says which run deletes it.
     */
    public function testAnEmptiedFileWaitsForARunThatRefreshesPlex(): void
    {
        $this->plexmatchRun()->write($this->folder);

        $first = $this->plexmatchRun(refresh: false)->remove($this->folder);
        $record = $this->record();
        $second = $this->plexmatchRun(refresh: false)->remove($this->folder);

        self::assertSame('Emptied the file, which a run that has Plex scan the series deletes', $first->summary);
        self::assertRefused(PlexmatchRefusal::WaitsForARefresh, $second);
        self::assertSame('', $this->file());
        self::assertEquals($record, $this->record(), 'The second run writes nothing.');
        self::assertRefused(PlexmatchRefusal::WaitsForARefresh, $this->plexmatchRun(dryRun: true, refresh: false)->remove($this->folder));
        self::assertSame('Removed the file', $this->plexmatchRun()->remove($this->folder)->summary);
        self::assertNull($this->file());
    }

    public function testWhilePlexDoesNotAnswerTheFileIsEmptiedOnlyWithTheSaveOff(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->plex->answers = false;
        $held = $this->file();

        self::assertSame(PlexmatchResultKind::Failed, $this->plexmatchRun()->remove($this->folder)->kind);
        self::assertSame($held, $this->file(), 'An emptied file moves what people watched at Plex\'s next scan, and nothing was saved.');

        $result = $this->plexmatchRun(save: false)->remove($this->folder);
        self::assertSame('Emptied the file, which the next run deletes', $result->summary);
        self::assertContains('Plex did not answer. The file stays empty, because Plex keeps what a deleted one said.', $result->details);
        self::assertSame('', $this->file());
    }

    public function testAConnectionThatWasTurnedOffLeavesTheFileEmpty(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');

        $result = $this->plexmatchRun(save: false)->remove($this->folder);

        self::assertContains('No Plex server could be asked. The file stays empty, because Plex keeps what a deleted one said.', $result->details);
        self::assertSame(PlexmatchState::Emptied, $this->record()?->state);
    }

    public function testASeriesPlexNoLongerHoldsHasItsFileDeleted(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->plex->holds = false;

        self::assertSame('Removed the file', $this->plexmatchRun(save: false)->remove($this->folder)->summary);
        self::assertNull($this->file());
    }

    public function testAFileDeletedByHandIsEmptiedForPlexFirst(): void
    {
        $this->plexmatchRun()->write($this->folder);
        unlink($this->folder . '/.plexmatch');
        self::assertSame(self::PLACED, $this->plex->places(), 'Plex keeps what a deleted file said.');

        self::assertSame('Removed the file', $this->plexmatchRun()->remove($this->folder)->summary);
        self::assertSame(self::OWN, $this->plex->places());
    }

    public function testAFileThatLeftTheSeriesHoldsNoRemovalUp(): void
    {
        $this->plexmatchRun()->write($this->folder);
        unlink($this->folder . '/Season 02/S02E01.mkv');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = 201");

        self::assertSame('Removed the file', $this->plexmatchRun()->remove($this->folder)->summary);
    }

    public function testAFileThatCameAlongWithAMovedFolderIsStillTheApps(): void
    {
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]);
        $old = $this->folder;
        $this->folder = dirname($old) . '/Moved Show';
        rename($old, $this->folder);
        $this->exec("UPDATE media_titles SET title_path = '" . $this->folder . "'");
        $this->exec("UPDATE media_files SET file_path = replace(file_path, '" . $old . "/', '" . $this->folder . "/')");

        self::assertSame(PlexmatchRefusal::Current, $this->plexmatchRun(dryRun: true)->write($this->folder)->refusal);
        self::assertNull($this->record(), 'A dry run writes nothing down.');
        self::assertSame(PlexmatchRefusal::Current, $this->plexmatchRun()->write($this->folder)->refusal);
        self::assertSame($this->folder, $this->record()?->folder);
    }

    public function testAnOrderThatCameToFitSaysTheFileIsStillThere(): void
    {
        $this->plexmatchRun()->write($this->folder);
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertRefused(PlexmatchRefusal::OrderFits, $result);
        self::assertSame(['Its .plexmatch by Tabularr is still there. Remove .plexmatch Files takes it away.'], $result->details);
    }

    /** A run that finds no line writes nothing and says why, naming the cause its plan found. */
    public function testARunWithoutALineWritesNothingAndSaysWhy(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review'");

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertRefused(PlexmatchRefusal::NoLines, $result);
        self::assertSame(PlexmatchNoLine::Unsure, $result->noLine);
        self::assertNull($this->file());
    }

    /**
     * The row of a series whose files get no line for several causes counts the files of each, and
     * the card of the series is told the one cause, as before the row counted them.
     */
    public function testEachCauseIsCountedInTheRowAndTheCardIsToldOne(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'sure'");
        $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0');
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, shown_episode, created_at, updated_at) SELECT id, 2, 'plex', 'w' || id, 'another', '" . self::NOW . "', '" . self::NOW . "' FROM media_entries WHERE media_title_id = 1 ORDER BY id LIMIT 3");
        $paths = array_keys(self::OWN);
        $this->shownWrongPlaces = [$paths[0] => [1, 2], $paths[2] => null, $paths[3] => null];

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertRefused(PlexmatchRefusal::NoLines, $result);
        self::assertSame([
            '1 file gets no line, because another file has the number of the episode.',
            "2 files get no line, because Plex's list of the order has the episode at no number or at more than one.",
            '1 file is right by its name.',
        ], $result->details);
        self::assertSame([1 => [PlexmatchNoLine::TakenShownRight, 'The Movie Database (Aired)']], $this->remembered());
        self::assertNotNull($result->noLine);
        self::assertSame('No .plexmatch file was written, because each line would give a file an episode number that another file already has', AbstractPlexmatchTask::noLineSkip($result->noLine, $result->orderName)->reason);
        self::assertSame([], AbstractPlexmatchTask::noLineSkip($result->noLine, $result->orderName)->details, 'The card has no line and no count.');
    }

    /**
     * A run that finds no line remembers why for the series' card, a dry run remembers nothing, and
     * a later run that decides otherwise forgets it.
     */
    public function testARunWithoutALineIsRememberedUntilARunDecidesOtherwise(): void
    {
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review'");

        $this->plexmatchRun(dryRun: true)->write($this->folder);
        self::assertSame([], $this->remembered(), 'A dry run changes nothing.');

        $this->plexmatchRun()->write($this->folder);
        self::assertSame([1 => [PlexmatchNoLine::Unsure, 'The Movie Database (Aired)']], $this->remembered());

        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'sure'");
        $this->plexmatchRun()->write($this->folder);
        self::assertSame([], $this->remembered(), 'The run wrote lines, so the card offers the button again.');
    }

    /** @return array<int, array{PlexmatchNoLine, string}> */
    private function remembered(): array
    {
        $read = $this->noLines()->current([1]);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return array_map(static fn(array $found): array => [$found['cause'], $found['order']], $read->getValue());
    }

    /**
     * A series no Plex server lists yet, such as one Sonarr just imported, gets its file in the order
     * that the library whose folder holds the series folder gives a series it adds. That library is
     * asked for a library scan of the series folder, which adds the series and places every episode
     * by its line. The series has no watch history there, so none is saved and no permission to write
     * one is needed, and the next run that asks Plex, once a sync stored the series, sees the file read.
     */
    public function testASeriesPlexDoesNotListYetGetsItsFileFromTheLibraryWhoseFolderHoldsIt(): void
    {
        $this->exec('DELETE FROM mediaserver_titles');
        $this->walked('7');
        $this->allowed = [];

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Done, 'Wrote 2 lines for 4 files'], [$result->kind, $result->summary], implode(' ', $result->details));
        self::assertSame(PlexmatchText::of(self::lines()), $this->file());
        self::assertSame(['7 ' . self::SERVER], $this->plex->scanned);
        self::assertSame(self::PLACED, $this->plex->places());
        self::assertContains('Plex does not list the series yet. It was asked to scan the series folder, which adds the series and places each episode at the number its line gives.', $result->details);
        self::assertSame([[], []], [$this->saves(), $this->synced]);
        $record = $this->record();
        self::assertSame([PlexmatchState::Written, true, 'tmdbAiring'], [$record?->state, $record?->readOwed, $record?->order]);

        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, created_at, updated_at) VALUES (1, 2, 'plex', '7', 'series', '900', '" . self::NOW . "', '" . self::NOW . "')");
        $this->allowed = [ConnectionChange::WatchHistory];
        $this->plex->scanned = [];

        $again = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Done, 'Asked Plex to read the file'], [$again->kind, $again->summary], implode(' ', $again->details));
        self::assertSame(['7 ' . self::SERVER], $this->plex->scanned);
        self::assertFalse($this->record()?->readOwed);
    }

    /**
     * Every rule a series Plex lists has holds for one it does not list yet, by the libraries whose
     * folder holds the series folder, and a series no such library takes is still not in Plex. A
     * library no sync has read in full may list the series, as one a sync never stored, so it takes
     * none.
     */
    #[DataProvider('seriesPlexDoesNotListYet')]
    public function testASeriesPlexDoesNotListYetKeepsEveryRule(string $case, PlexmatchRefusal $refusal): void
    {
        $this->exec($case === 'another' ? 'UPDATE mediaserver_titles SET matched_another_work = 1' : 'DELETE FROM mediaserver_titles');
        $libraries = match ($case) {
            'unread-library' => [],
            'two'            => ['7', '8'],
            default          => ['7'],
        };
        foreach ($libraries as $library) {
            $this->walked($library);
        }
        match ($case) {
            'tvdb'      => $this->plex->defaultOrder = 'tvdbAiring',
            'two'       => $this->plex->moreLibraries = [['8', 'tmdbGroup-g1']],
            'nfo'       => $this->plex->readsNfo = true,
            'unread'    => $this->exec('DELETE FROM metadataprovider_episode_orders'),
            'fits'      => $this->exec('UPDATE metadataprovider_episode_orders SET at_number = 4, at_another = 0'),
            'unsure'    => $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review'"),
            'elsewhere' => $this->plex->locations = ['/other'],
            'own'       => $this->plex->locations = [self::SERVER],
            'unnamed'   => $this->libraryServers = [],
            default     => null,
        };

        self::assertRefused($refusal, $this->plexmatchRun()->write($this->folder));
        self::assertNull($this->file());
        self::assertSame([], $this->plex->scanned);
    }

    /** @return iterable<string, array{string, PlexmatchRefusal}> */
    public static function seriesPlexDoesNotListYet(): iterable
    {
        yield 'the library gives a new series TheTVDB\'s order' => ['tvdb', PlexmatchRefusal::NotTmdbOrder];
        yield 'two libraries over the folder give different orders' => ['two', PlexmatchRefusal::OrdersDiffer];
        yield 'the library reads NFO files' => ['nfo', PlexmatchRefusal::ReadsNfo];
        yield 'TMDB\'s orders were not fetched' => ['unread', PlexmatchRefusal::OrdersUnread];
        yield 'every file is at its own number' => ['fits', PlexmatchRefusal::OrderFits];
        yield 'no file has a sure episode' => ['unsure', PlexmatchRefusal::NoLines];
        yield 'no library folder holds the series folder' => ['elsewhere', PlexmatchRefusal::NotInPlex];
        yield 'the library\'s own folder is the series folder' => ['own', PlexmatchRefusal::NotInPlex];
        yield 'the library of the series names no Plex server' => ['unnamed', PlexmatchRefusal::NotInPlex];
        yield 'Plex lists the series as another work' => ['another', PlexmatchRefusal::NotInPlex];
        yield 'no sync has read the library, which may list the series' => ['unread-library', PlexmatchRefusal::NotInPlex];
    }

    /**
     * Sonarr imports a series that neither Plex nor Tabularr has read, and the trigger's run comes
     * before any library scan, so the series has no Sonarr row, no TMDB match, and no orders. The run
     * reads them as a library scan would before it plans, and writes the file itself.
     */
    public function testASeriesNoScanHasReadIsReadBeforeItsLinesArePlanned(): void
    {
        $this->exec('DELETE FROM mediaserver_titles');
        $this->walked('7');
        $this->allowed = [];
        $tables = ['metadataprovider_titles', 'metadataprovider_episode_map_titles', 'metadataprovider_episode_orders', 'metadataprovider_entry_matches'];
        $held = [];
        foreach ($tables as $table) {
            // A generated column takes no value, so the copy holds the stored columns alone.
            $stored = array_column($this->rows("SELECT name FROM pragma_table_xinfo('" . $table . "') WHERE hidden = 0"), 'name');
            $held[$table] = $this->rows('SELECT ' . implode(', ', array_map(static fn(mixed $name): string => is_string($name) ? $name : '', $stored)) . ' FROM ' . $table);
        }
        foreach (array_reverse($tables) as $table) {
            $this->exec('DELETE FROM ' . $table);
        }
        $this->scanReads = function () use ($tables, $held): void {
            foreach ($tables as $table) {
                foreach ($held[$table] as $row) {
                    $values = array_map(static fn(mixed $value): string => match (true) {
                        $value === null => 'NULL',
                        is_int($value), is_float($value) => (string) $value,
                        default => "'" . str_replace("'", "''", is_string($value) ? $value : '') . "'",
                    }, $row);
                    $this->exec('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', $values) . ')');
                }
            }
        };

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Done, 'Wrote 2 lines for 4 files'], [$result->kind, $result->summary], implode(' ', $result->details));
        self::assertSame([[$this->folder, true]], $this->readSeries);
        self::assertSame(PlexmatchText::of(self::lines()), $this->file());
    }

    /**
     * Sonarr imports the files of a series one by one and fires the trigger once for each, so the
     * first run is handed one file while the others are on the disk already. A series no Plex server
     * lists yet is read again before its lines are planned, every file in its folder, so the file holds
     * every line before Plex's first library scan of the folder adds the series, because Plex places
     * an episode only when it adds it.
     */
    public function testASeriesPlexDoesNotListYetHasEveryFileOfItsFolderReadBeforeItsLinesArePlanned(): void
    {
        $this->exec('DELETE FROM mediaserver_titles');
        $this->walked('7');
        $this->allowed = [];
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = 202");
        $this->scanReads = function (): void {
            $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 202');
        };

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertSame([PlexmatchResultKind::Done, 'Wrote 2 lines for 4 files'], [$result->kind, $result->summary], implode(' ', $result->details));
        self::assertSame([[$this->folder, false]], $this->readSeries);
        self::assertSame(PlexmatchText::of(self::lines()), $this->file());
    }

    /** A dry run reads nothing, so it plans a series Plex does not list yet with the files Tabularr holds. */
    public function testADryRunDoesNotReadTheFolderOfASeriesPlexDoesNotListYet(): void
    {
        $this->exec('DELETE FROM mediaserver_titles');
        $this->walked('7');
        $this->allowed = [];

        $this->plexmatchRun(dryRun: true)->write($this->folder);

        self::assertSame([], $this->readSeries);
    }

    /** A series a scan has read is not read again, so every other rule stays as it was, unread orders included. */
    public function testASeriesAScanHasReadIsNotReadAgain(): void
    {
        $this->exec('DELETE FROM metadataprovider_episode_orders');
        $this->scanReads = static function (): void {};

        self::assertRefused(PlexmatchRefusal::OrdersUnread, $this->plexmatchRun()->write($this->folder));
        self::assertSame([], $this->readSeries);
    }

    /** A library of the Plex connection that a sync has read in full. */
    private function walked(string $library): void
    {
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, last_walked_at, created_at, updated_at) VALUES (2, 'plex', '{$library}', 'TV', 'show', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testAFolderOfNoSeriesIsRefused(): void
    {
        self::assertRefused(PlexmatchRefusal::NotSeries, $this->plexmatchRun()->write(dirname($this->folder)));
        self::assertRefused(PlexmatchRefusal::NotSeries, $this->plexmatchRun()->remove(dirname($this->folder)));
    }

    public function testOnlyTheNewestSavesOfTheTaskAreKept(): void
    {
        for ($run = 0; $run < 12; $run++) {
            $this->written([], true);
            $this->assertNotSame(PlexmatchResultKind::Failed, $this->plexmatchRun()->write($this->folder)->kind);
        }

        self::assertCount(10, $this->saves());
    }

    /** A run whose process ends right before its file or right before its record is written. */
    private function killedBefore(string $what): void
    {
        $disk = new class (FileTransferFactory::sameDevice()) extends PlexmatchDisk {
            public bool $writes = true;

            #[\Override]
            public function write(string $titlePath, string $contents): Result
            {
                return $this->writes ? parent::write($titlePath, $contents) : Result::successWithObject(new TransferReport(TransferMethod::Write, 0, 1, TransferVerification::Size, 0, true, 'plexmatch'));
            }
        };
        $disk->writes = $what === 'record';
        $this->plexmatchDisk = $disk;
        $this->plexmatchRecords = $this->recordsKilledBeforeTheLast();
        self::assertSame(PlexmatchResultKind::Failed, $this->plexmatchRun()->write($this->folder)->kind);
        $this->plexmatchDisk = null;
        $this->plexmatchRecords = null;
    }

    private function refusingDisk(): PlexmatchDisk
    {
        return new class (FileTransferFactory::readOnlyUnder($this->folder)) extends PlexmatchDisk {};
    }

    private static function assertRefused(PlexmatchRefusal $refusal, PlexmatchResult $result): void
    {
        self::assertSame([PlexmatchResultKind::Refused, $refusal], [$result->kind, $result->refusal], $result->summary);
    }

    /** @return list<PlexmatchLine> */
    private static function lines(): array
    {
        return [new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)];
    }

    /** @return list<WatchHistorySave> */
    private function saves(): array
    {
        return (new WatchHistoryStore($this->logger))->saves();
    }

    /** @param array<string, array<array-key, string>> $series */
    private function plexmatchRun(bool $dryRun = false, bool $save = true, bool $refresh = true, array $series = ['plex-1' => ['900' => 'Some Show']]): PlexmatchRun
    {
        $registry = StubConnectionRegistry::of([$this->connection()]);
        $histories = new MediaServerWatchHistories(['plex' => $this->watched]);
        $files = new WatchFileRepository($this->main, $this->factory, $this->logger);
        $installation = self::createStub(InstallationId::class);
        $installation->method('value')->willReturn(Result::successWithString('0123456789abcdef'));
        $databases = new WatchDatabaseIdentityRepository($this->main, $this->factory, $this->logger, $installation);
        $store = new WatchHistoryStore($this->logger);
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncConnection')->willReturnCallback(function (Connection $connection, mixed $request, ?array $paths): MediaServerSyncStats {
            $this->synced = array_values(array_filter($paths ?? [], is_string(...)));

            return new MediaServerSyncStats();
        });
        $clock = new SettableMonotonicClock(0.0);
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(function (array $titleIds): Result {
            $this->merged[] = $titleIds;
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at) VALUES (203, 'themoviedb', 'sure', '45', '[\"45\"]', 1, '" . self::NOW . "', '" . self::NOW . "')");

            return Result::successWithInt(1);
        });

        return new PlexmatchRun(
            new PlexmatchRunOptions($save, $refresh, $dryRun, 'why', [$this->folder]),
            $this->decider(),
            $this->places(),
            $this->plexmatchRecords ?? $this->records(),
            $this->seriesRepository(),
            $this->plexmatchDisk ?? $this->disk(),
            $this->finder(),
            $merge,
            new PlexmatchWatchHistory(
                new WatchHistorySaver($histories, $registry, $files, $store, $databases, $this->handler()),
                new WatchHistoryRestorer($histories, $registry, $files, $store, $databases, new WatchRestoreRunFactory($this->handler()), $this->handler()),
                $store,
                $this->handler(),
                'why',
                $series,
            ),
            new PlexmatchWait($clock, static function () use ($clock): void {
                $clock->advance(1.0);
            }),
            $sync,
            $this->handler(),
            $this->writers(),
            $this->noLines(),
            $this->seriesReads(),
        );
    }

    /** The reads of a series no scan has read, which note the folder and write what {@see $scanReads} writes. */
    private function seriesReads(): NewTitleReads
    {
        $reads = self::createStub(NewTitleReads::class);
        $reads->method('read')->willReturnCallback(function (string $titlePath, bool $providers): void {
            $this->readSeries[] = [$titlePath, $providers];
            if ($this->scanReads !== null) {
                ($this->scanReads)();
            }
        });

        return $reads;
    }

    private function writers(): SeriesWriters
    {
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('free')->willReturnCallback(fn(): Result => $this->owed ?? Result::success());

        return SeriesWritersFactory::in(AppDataRoot::runtimeDir() . '/series-writers', self::createStub(SeriesTwins::class), $putBack);
    }

    /** A run over many series takes hours, and what is watched meanwhile belongs to the file it was watched from. */
    public function testAMarkSetBeforeTheSeriesTurnIsPutBackOnItsFile(): void
    {
        $this->watched->add('7001', '/data/Zebra/S01E01.mkv', 1, 1, 'Zebra', series: '950');
        $this->watched->mark('1', '5002', new WatchState(true, 1, 100));
        $run = $this->plexmatchRun(series: ['plex-1' => ['900' => 'Some Show', '950' => 'Zebra']]);
        $this->firstOf($run);
        $this->watched->clock += 600;
        $this->watched->mark('1', '5002', new WatchState(true, 2, $this->watched->clock));
        // Plex moves the state to the episode that takes the number.
        $this->plex->onScan = function (): void {
            $this->watched->mark('1', '5002', new WatchState());
            $this->watched->mark('1', '5003', new WatchState(true, 2, $this->watched->clock));
        };

        $result = $run->write($this->folder);

        self::assertSame(PlexmatchResultKind::Done, $result->kind, $result->summary);
        self::assertSame([2, 0], [$this->watched->states['1']['5002']->plays, $this->watched->states['1']['5003']->plays]);
        self::assertSame([['900'], ['900', '950']], array_map(static fn(WatchHistorySave $save): array => $save->seriesIds, $this->saves()));
    }

    public function testASeriesWhoseMarksCannotBeReadAgainIsLeftAsItIs(): void
    {
        $run = $this->plexmatchRun(series: ['plex-1' => ['900' => 'Some Show', '950' => 'Zebra']]);
        $this->firstOf($run);
        $this->watched->silent = ['2'];

        $result = $run->write($this->folder);

        self::assertSame(PlexmatchResultKind::Failed, $result->kind);
        self::assertStringStartsWith('The watch history of Plex could not be read again, so the series is left as it is. Sam on Plex could not be read.', $result->summary);
        self::assertNull($this->file());
    }

    public function testASeriesAnotherTaskWorksOnIsLeft(): void
    {
        $other = $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, [$this->folder])->getValue();

        $result = $this->plexmatchRun()->write($this->folder);

        self::assertRefused(PlexmatchRefusal::Busy, $result);
        self::assertSame(['Set Episode Order in Media Servers is working on it. Run this again when that has ended.'], $result->details);
        self::assertRefused(PlexmatchRefusal::Busy, $this->plexmatchRun()->remove($this->folder));
        self::assertNull($this->file());
        self::assertSame([], $this->saves());
        self::assertSame(PlexmatchResultKind::Would, $this->plexmatchRun(dryRun: true)->write($this->folder)->kind, 'A dry run changes nothing and waits for nobody.');
        $other->release();
        self::assertSame(PlexmatchResultKind::Done, $this->plexmatchRun()->write($this->folder)->kind);
    }

    public function testASeriesWhoseMarksAreOwedIsLeft(): void
    {
        $this->owed = Result::runtimeFailure('Another run changes Some Show.');

        self::assertRefused(PlexmatchRefusal::Busy, $this->plexmatchRun()->write($this->folder));
        self::assertNull($this->file());
    }

    public function testASeriesIsGivenUpAfterItsTurn(): void
    {
        $this->plexmatchRun()->write($this->folder);

        self::assertTrue($this->writers()->claim(SeriesWriters::RENAME, [$this->folder])->isSuccess());
    }

    /** Has the run save its server's history, as its first series does. */
    private function firstOf(PlexmatchRun $run): void
    {
        $history = new \ReflectionProperty(PlexmatchRun::class, 'history')->getValue($run);
        self::assertInstanceOf(PlexmatchWatchHistory::class, $history);
        self::assertTrue($history->save($this->connection(), '950')->isSuccess());
    }

    /** The saves of a run's later series count as that run's, so the save of a run still kept never goes before one of its own. */
    public function testTheSavesOfTheNewestRunsAreKept(): void
    {
        $runs = SettingsRegistry::PLEXMATCH_SAVES_KEPT + 1;
        for ($run = 1; $run <= $runs; $run++) {
            foreach (['why', 'why' . WatchHistorySaver::AGAIN, 'why' . WatchHistorySaver::AGAIN] as $later => $reason) {
                $opened = WatchHistoryWriter::open(AppDataRoot::watchHistoryDir(), 1_700_000_000 + 100 * $run + $later, new PrivateDataFile());
                self::assertTrue($opened->isSuccess(), $opened->getMessage());
                self::assertTrue($opened->getValue()->finish(new WatchHistorySave('', 'plex-1', 'Plex', 'plex', 1_700_000_000 + 100 * $run + $later, 0, $reason, ['Some Show'], ['900'], [], [], [], serverId: 'server-1'))->isSuccess());
            }
        }
        $opened = WatchHistoryWriter::open(AppDataRoot::watchHistoryDir(), 1_600_000_000, new PrivateDataFile());
        self::assertTrue($opened->isSuccess() && $opened->getValue()->finish(new WatchHistorySave('', 'plex-1', 'Plex', 'plex', 1_600_000_000, 0, 'why', ['Some Show'], ['900'], [], [], [], serverId: 'server-0'))->isSuccess());

        $this->plexmatchRun()->write($this->folder);

        $kept = array_map(static fn(WatchHistorySave $save): string => $save->reason, $this->saves());
        self::assertSame(SettingsRegistry::PLEXMATCH_SAVES_KEPT + 1, count(array_keys($kept, 'why', true)), 'The oldest is of another server at the address, and stays.');
        self::assertSame(2 * (SettingsRegistry::PLEXMATCH_SAVES_KEPT - 1), count(array_keys($kept, 'why' . WatchHistorySaver::AGAIN, true)));
        $saves = $this->saves();
        self::assertSame(['server-0', 'why'], [$saves[count($saves) - 1]->serverId, $saves[count($saves) - 2]->reason], 'The oldest run that is kept has its first save.');
    }
}
