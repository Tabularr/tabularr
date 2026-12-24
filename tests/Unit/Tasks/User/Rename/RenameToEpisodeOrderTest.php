<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Exceptions\FileNotFoundException;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\Merge\MetadataMergeService;
use App\Library\Rename\SidecarFiles;
use App\MediaManager\MediaManagerTitleListing;
use App\MediaManager\MediaManagerTitleListings;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Plexmatch\PlexmatchNumbers;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackStart;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ListedRunTitles;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\FollowingSidecars;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\EpisodeRenameRun;
use App\Tasks\User\Rename\EpisodeRenameRunFactory;
use App\Tasks\User\Rename\JoinAfterRename;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\SeriesRenameGroup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\EpisodeRenameDatabaseTest;
use Tests\Support\FileTransferFactory;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\SeriesWritersFactory;

#[CoversClass(RenameToEpisodeOrder::class)]
#[CoversClass(EpisodeRenameRun::class)]
#[CoversClass(EpisodeRenameRunFactory::class)]
#[CoversClass(SeriesRenameGroup::class)]
#[UsesClass(RenameMoveList::class)]
final class RenameToEpisodeOrderTest extends EpisodeRenameDatabaseTest
{
    /** Whether the run starts the task with its title folders, as a run by pages does, or with its whole list. */
    private bool $byTitles = false;

    /** @var array<string, array<string, mixed>> The job's groups by key. */
    private array $groups = [];

    /** @var list<array<string, mixed>> The job's moves. */
    private array $moves = [];

    /** @var array<int, int> When the run that wrote each move of {@see $moves} began writing its list, by the move's index. */
    private array $movesSince = [];

    /** @var list<array{0: list<string>, 1: bool, 2: list<string>}> */
    private array $told = [];

    /** @var list<bool> Whether each merge of the run judged what the media servers show. */
    private array $judged = [];

    private bool $asksToRescan = true;

    private ?FileTransfer $transfer = null;

    /** The queue a run claims its files through, when a test watches the claims. */
    private ?\App\Tasks\Jobs\TaskQueueRepository $claims = null;

    private string $closingNote = '';

    /** @var Result<bool>|null What Sonarr answers when the task asks whether it holds the series, null for that it does not. */
    private ?Result $sonarr = null;

    /** @var list<list<string>> The series folders the task asked Sonarr about, one list per question. */
    private array $asked = [];

    /** Whether the job's move list takes no entry, as when the data folder's disk is full. */
    private bool $undoListRefuses = false;

    /** @var array{places: array<string, string>, foreign: bool} */
    private array $plexmatch = ['places' => [], 'foreign' => false];

    /**
     * A series whose only match is one TMDB found by searching its name keeps every file name,
     * because the order and its episode titles are that guess's, and each file says that the match
     * must be confirmed first and where.
     */
    public function testASeriesMatchedOnlyBySearchKeepsItsFileNames(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([1 => ['TMDB']]);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        $first = $outcomes['Show - S02E01 - Title 21.mkv'];
        self::assertSame('The title\'s TMDB match must be confirmed first', $first->report?->summary);
        self::assertSame(\App\MetadataProvider\SearchMatchHolds::CONFIRM_WHERE, ($first->report->details[0] ?? null)?->text);
        self::assertFalse($first->changed);
        self::assertSame('Skipped. The title\'s TMDB match must be confirmed first.', $this->groups['series:' . $this->show]['summary']);
    }

    /**
     * 637 EPISODE-CARD-HELD-SERIES-RENAME: the Files on Disk panel of an Episode Matching card reads
     * the plan the run reads, so for a series matched only by search it offers no rename and says
     * why, while the run leaves the files as they are, and once nothing holds the series back both
     * rename it again.
     */
    public function testTheCardAndTheRunAgreeOnASeriesMatchedOnlyBySearch(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([1 => ['TMDB']]);

        $card = RenameToEpisodeOrder::planAlone($this->planner(), 1)->getValue();
        self::assertSame([], $card->moves);
        self::assertSame(
            NameMark::fromStars('The series\' TMDB match must be confirmed before its files are renamed. Confirm it in the *Metadata Matches* dialog, which the *Edit* menu of the series\' right-click menu in the *Media Table* opens.'),
            \App\Web\Presenters\EpisodeRenameStopWords::of($card),
        );
        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertSame($before, $this->onDisk());

        $this->searchMatchHolds = null;
        $card = RenameToEpisodeOrder::planAlone($this->planner(), 1)->getValue();
        self::assertSame('', \App\Web\Presenters\EpisodeRenameStopWords::of($card));
        self::assertCount(2, $card->moves);
        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertNotSame($before, $this->onDisk());
    }

    public function testASeriesIsRenamedWithItsSubtitlesAndItsEmptiedFolderGoes(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21.en.srt', 'subtitle');

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([
            'Season 01/Show - S01E01 - Title 11.mkv' => 'bytes of Season 01/Show - S01E01 - Title 11.mkv',
            'Season 01/Show - S01E02 - Title 12.mkv' => 'bytes of Season 01/Show - S01E02 - Title 12.mkv',
            'Season 01/Show - S01E03 - Title 21.en.srt' => 'subtitle',
            'Season 01/Show - S01E03 - Title 21.mkv' => 'bytes of Season 02/Show - S02E01 - Title 21.mkv',
            'Season 01/Show - S01E04 - Title 22.mkv' => 'bytes of Season 02/Show - S02E02 - Title 22.mkv',
        ], $this->onDisk());
        self::assertDirectoryDoesNotExist($this->show . '/Season 02');
        $first = $outcomes['Show - S02E01 - Title 21.mkv'];
        self::assertSame('Renamed, with 1 sidecar file, and moved to Season 01', $first->report?->summary);
        self::assertSame([OutputKind::Move, OutputKind::MoveAuxiliary], array_map(static fn(OutputFile $output): OutputKind => $output->kind, $first->outputs));
        self::assertSame('Renamed and moved to Season 01', $outcomes['Show - S02E02 - Title 22.mkv']->report?->summary);
        self::assertSame('The file already has its number in the order', $outcomes['Show - S01E01 - Title 11.mkv']->report?->summary);
        self::assertSame(
            ['Show - S02E01 - Title 21.en.srt', 'Show - S02E01 - Title 21.mkv', 'Show - S02E02 - Title 22.mkv'],
            array_map(static fn(array $move): string => basename(Cast::toString($move['old_path'] ?? '')), $this->moves),
        );
        self::assertSame(
            '4 of 4 files stand in TMDB Aired. 2 changed their numbers, and 2 moved from Season 02 to Season 01.',
            $this->groups['series:' . $this->show]['summary'],
        );
    }

    /**
     * A run that works a page of titles at a time starts the task with the run's title folders,
     * which plans each series with its own files and renames the same files as a run with the
     * whole list.
     */
    public function testARunStartedWithItsTitleFoldersRenamesAsTheWholeList(): void
    {
        $this->byTitles = true;
        $this->testASeriesIsRenamedWithItsSubtitlesAndItsEmptiedFolderGoes();
    }

    public function testADryRunChangesNothingAndSaysWhatItWould(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();

        $outcomes = $this->runTask([], dryRun: true);

        self::assertSame($before, $this->onDisk());
        $outcome = $outcomes['Show - S02E01 - Title 21.mkv'];
        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would be renamed and moved to Season 01', $outcome->report?->summary);
        self::assertStringContainsString('Show - S01E03 - Title 21.mkv', (string) json_encode($outcome->report->toJson()));
        self::assertSame('4 of 4 files stand in TMDB Aired. 2 change their numbers, and 2 move from Season 02 to Season 01.', $this->groups['series:' . $this->show]['summary']);
        self::assertSame([], $this->told);
    }

    public function testASkippedSeriesSaysWhyOnItsLineAndOnEveryFile(): void
    {
        $this->twoSeasonsIntoOne();
        $this->episode('Season 02/Show - S02E11 - The Long Tide.mkv', 2, [11], ['']);
        $this->episode('Season 02/Show - S02E12 - Salt.mkv', 2, [12], ['x'], 'review');
        $this->order[] = [1, 9, 'x'];

        $outcomes = $this->runTask([]);

        $group = $this->groups['series:' . $this->show];
        self::assertSame(['Skipped. The order does not hold 2 of 6 files.', 'skipped', 'S02E11 has no place in it. Tabularr is not sure which episode S02E12 holds.', 1], [
            $group['summary'], $group['result'], $group['detail'], $group['compare'],
        ]);
        self::assertArrayNotHasKey('service', $group, 'Compare Episodes opens on no order, so the line keeps none for it.');
        foreach ($outcomes as $outcome) {
            self::assertSame([ItemResolution::Skipped, 'The order does not hold 2 of 6 files'], [$outcome->resolution, $outcome->report?->summary]);
        }
        self::assertSame([], $this->moves);
    }

    public function testASeriesSonarrHoldsSaysSo(): void
    {
        $this->twoSeasonsIntoOne();
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 4, 'sonarr', '7', '" . self::NOW . "', '" . self::NOW . "')");

        $outcomes = $this->runTask([]);

        self::assertSame('Sonarr manages this series and would rename its files back', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertSame('Skipped. Sonarr manages this series and would rename its files back.', $this->groups['series:' . $this->show]['summary']);
    }

    /**
     * The records say a series is free of Sonarr only after Sonarr's next read, and a person may add
     * it to Sonarr again, so the task asks Sonarr once before it renames: a series Sonarr holds now is
     * left whole as one the records name, and one Sonarr does not answer for is left whole too.
     */
    public function testTheTaskAsksSonarrOnceWhetherItHoldsTheSeriesBeforeItRenames(): void
    {
        $this->twoSeasonsIntoOne();
        $this->sonarr = Result::successWithBool(true);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame('Sonarr manages this series and would rename its files back', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertSame([[$this->show]], $this->asked, 'Asked once for the series, though the run plans it twice.');
        self::assertSame([], $this->moves);

        $this->asked = [];
        $this->sonarr = Result::dependencyFailure('Sonarr did not answer whether it holds "Show".');
        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame('Sonarr did not answer, so Tabularr cannot tell whether it still manages this series', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertSame('Skipped. Sonarr did not answer, so Tabularr cannot tell whether it still manages this series.', $this->groups['series:' . $this->show]['summary']);
        self::assertSame([], $this->moves);

        $this->sonarr = Result::successWithBool(false);
        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertNotSame([], $this->moves, 'A series Sonarr does not hold is renamed.');
    }

    /** The task only asks a media manager about a series, so nothing it holds can take a series out of Sonarr or Radarr. */
    public function testTheTaskCanNeverRemoveASeriesFromItsMediaManager(): void
    {
        $constructor = (new \ReflectionClass(RenameToEpisodeOrder::class))->getConstructor();
        self::assertNotNull($constructor);
        $types = array_map(static fn(\ReflectionParameter $parameter): string => (string) $parameter->getType(), $constructor->getParameters());

        self::assertNotContains(\App\MediaManager\MediaManagerTitleRemovers::class, $types);
        self::assertSame([], array_values(array_filter($types, static fn(string $type): bool => str_contains($type, 'Remov'))));
    }

    /**
     * A series Sonarr let go keeps a row of what Sonarr's lookup knows of it, without Sonarr's id
     * for it, so that row names no manager and the series is renamed.
     */
    public function testASeriesSonarrOnlyLooksUpIsRenamed(): void
    {
        $this->twoSeasonsIntoOne();
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (1, 4, 'sonarr', NULL, '" . self::NOW . "', '" . self::NOW . "')");

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertNotSame([], $this->moves);
    }

    public function testRenameInPartRenamesTheRest(): void
    {
        $this->twoSeasonsIntoOne();
        $this->episode('Season 02/Show - S02E11.mkv', 2, [11], ['']);

        $outcomes = $this->runTask([RenameToEpisodeOrder::IN_PART => true, RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertTrue($outcomes['Show - S02E01 - Title 21.mkv']->changed);
        self::assertSame('The order gives the file no number', $outcomes['Show - S02E11.mkv']->report?->summary);
        self::assertFileExists($this->show . '/Season 02/Show - S02E11.mkv');
    }

    public function testNothingIsRenamedWhenWatchHistoryCannotBeSaved(): void
    {
        $this->twoSeasonsIntoOne();
        $this->onPlex();
        $before = $this->onDisk();
        $service = self::createStub(WatchPutBackService::class);
        $service->method('begin')->willReturn(Result::dependencyFailure('Plex was not saved. It does not answer.'));

        $outcomes = $this->runTask([], watchHistory: $service);

        self::assertSame($before, $this->onDisk());
        self::assertSame('Watch history could not be saved', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
    }

    public function testWatchHistoryIsSavedForTheSeriesThatChangeAndTheMediaServersAreTold(): void
    {
        $this->twoSeasonsIntoOne();
        $this->onPlex();
        $service = $this->createMock(WatchPutBackService::class);
        $service->expects(self::once())->method('begin')
            ->with([$this->show], ['plex-1' => ['900' => 'Show']], 'Rename Files to Episode Order')
            ->willReturn(Result::successWithObject(new WatchPutBackStart(['Plex'])));

        $this->runTask([], watchHistory: $service);

        self::assertSame([[[$this->show], true, [
            $this->show . '/Season 01/Show - S01E03 - Title 21.mkv',
            $this->show . '/Season 01/Show - S01E04 - Title 22.mkv',
        ]]], $this->told);
        self::assertSame(['episodes' => 2, 'dry_run' => false, 'asked' => true], $this->groups[SeriesRenameGroup::SERVER_KEY]);
        self::assertSame([false], $this->judged, 'The servers have not read the files under their new numbers, so the series keeps its wrong episode marks.');
    }

    /** A run that asks no connection to rescan has no server read again, so its own merge judges what each showed before. */
    public function testARunThatAsksNoServerJudgesTheServersInItsMerge(): void
    {
        $this->twoSeasonsIntoOne();
        $this->onPlex();
        $this->asksToRescan = false;

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([true], $this->judged);
        self::assertSame([false], array_column($this->told, 1));
    }

    public function testASeriesThatStaysIsNotSaved(): void
    {
        $this->twoSeasonsIntoOne();
        $this->onPlex();
        $this->order = [[1, 1, 'e11'], [1, 2, 'e12'], [2, 1, 'e21'], [2, 2, 'e22']];
        $service = $this->createMock(WatchPutBackService::class);
        $service->expects(self::never())->method('begin');

        $this->runTask([], watchHistory: $service);

        self::assertSame('4 of 4 files stand in TMDB Aired. None changes its number.', $this->groups['series:' . $this->show]['summary']);
    }

    public function testAFileThatAppearsAtANewNameIsNeverOverwrittenAndWhatWaitsForItStays(): void
    {
        // S01E02 waits for S01E03 to leave its name, and a stranger takes the name S01E03 goes to.
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->episode('Season 01/Show S01E03.mkv', 1, [3], ['c']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b'], [1, 4, 'c']];
        $taken = $this->show . '/Season 01/Show S01E04.mkv';

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], afterPlan: static function () use ($taken): void {
            file_put_contents($taken, 'stranger');
        });

        self::assertSame('stranger', file_get_contents($taken));
        self::assertSame([
            'Season 01/Show S01E01.mkv' => 'bytes of Season 01/Show S01E01.mkv',
            'Season 01/Show S01E02.mkv' => 'bytes of Season 01/Show S01E02.mkv',
            'Season 01/Show S01E03.mkv' => 'bytes of Season 01/Show S01E03.mkv',
            'Season 01/Show S01E04.mkv' => 'stranger',
        ], $this->onDisk());
        self::assertSame('A file with the new name already exists', $outcomes['Show S01E03.mkv']->report?->summary);
        self::assertSame('Another file still has the new number', $outcomes['Show S01E02.mkv']->report?->summary);
        self::assertSame('Another file still has the new number', $outcomes['Show S01E01.mkv']->report?->summary);
    }

    /**
     * A step that throws ends the file in the batch engine without a word to the task, so the file
     * that waits for its number asks whether that file was renamed, not whether it stayed.
     */
    public function testAFileWaitsForANumberWhoseFileAStepThatThrewLeftInPlace(): void
    {
        // The names differ, so only the number S01E02 ties the two files together. The first renames
        // in its folder and its step throws, and the second moves from another folder.
        $this->episode('Season 01/Show S01E02 - Bar.mkv', 1, [2], ['b']);
        $this->episode('Season 02/Show S02E01 - Foo.mkv', 2, [1], ['a']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];
        $real = FileTransferFactory::sameDevice();
        $transfer = self::createStub(FileTransfer::class);
        $transfer->method('rename')->willThrowException(new FileNotFoundException('The share went away.'));
        $transfer->method('move')->willReturnCallback($real->move(...));
        $transfer->method('createDirectory')->willReturnCallback($real->createDirectory(...));
        $this->transfer = $transfer;

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([
            'Season 01/Show S01E02 - Bar.mkv' => 'bytes of Season 01/Show S01E02 - Bar.mkv',
            'Season 02/Show S02E01 - Foo.mkv' => 'bytes of Season 02/Show S02E01 - Foo.mkv',
        ], $this->onDisk());
        self::assertSame('Another file still has the new number', $outcomes['Show S02E01 - Foo.mkv']->report?->summary);
    }

    public function testAShareThatRefusesLeavesEveryFileAtItsName(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $this->transfer = FileTransferFactory::readOnlyUnder($this->root);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        self::assertSame(ItemResolution::Failed, $outcomes['Show - S02E01 - Title 21.mkv']->resolution);
        self::assertSame([], $this->moves);
    }

    /** The claim holds every sidecar a file takes to its new number, so no other run changes a subtitle while it moves. */
    public function testTheClaimHoldsEverySidecarTheRenameTakes(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21.en.srt', 'mine');
        $claimed = [];
        $this->claims = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $this->claims->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $jobId, int $mediaFileId, ?string $path, array $along = []) use (&$claimed): Result {
            $claimed[basename((string) $path)] = array_map(static fn(mixed $file): string => basename(is_string($file) ? $file : ''), $along);

            return Result::successWithBool(true);
        });
        $this->claims->method('releaseFileClaim')->willReturn(Result::successWithInt(1));

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame(['Show - S02E01 - Title 21.en.srt'], $claimed['Show - S02E01 - Title 21.mkv'] ?? null);
        self::assertFileExists($this->show . '/Season 01/Show - S01E03 - Title 21.en.srt');
    }

    public function testASidecarNameThatIsTakenKeepsItsVideo(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21.en.srt', 'mine');
        file_put_contents($this->show . '/Season 01/Show - S01E03 - Title 21.en.srt', 'stranger');

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame('The sidecar name Show - S01E03 - Title 21.en.srt is taken', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertSame('stranger', file_get_contents($this->show . '/Season 01/Show - S01E03 - Title 21.en.srt'));
        self::assertFileExists($this->show . '/Season 02/Show - S02E01 - Title 21.mkv');
    }

    /** A dry run says what the real run does, so a file whose sidecar name is taken is not one it would rename. */
    public function testADryRunSaysThatASidecarNameIsTaken(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21.en.srt', 'mine');
        file_put_contents($this->show . '/Season 01/Show - S01E03 - Title 21.en.srt', 'stranger');

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], dryRun: true);

        self::assertSame('The sidecar name Show - S01E03 - Title 21.en.srt is taken', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertTrue($outcomes['Show - S02E02 - Title 22.mkv']->wouldChange);
        self::assertSame('stranger', file_get_contents($this->show . '/Season 01/Show - S01E03 - Title 21.en.srt'));
    }

    /** A sidecar name that a rename earlier in the same plan frees is free in a dry run too, as it is when the real run gets there. */
    public function testADryRunCountsASidecarNameAnEarlierRenameFreesAsFree(): void
    {
        $this->episode('Season 01/Show - S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show - S01E02.mkv', 1, [2], ['b']);
        file_put_contents($this->show . '/Season 01/Show - S01E01.en.srt', 'one');
        file_put_contents($this->show . '/Season 01/Show - S01E02.en.srt', 'two');
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];

        $dry = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], dryRun: true);
        $real = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertTrue($dry['Show - S01E01.mkv']->wouldChange);
        self::assertTrue($dry['Show - S01E02.mkv']->wouldChange);
        self::assertTrue($real['Show - S01E01.mkv']->changed);
        self::assertSame('one', file_get_contents($this->show . '/Season 01/Show - S01E02.en.srt'));
        self::assertSame('two', file_get_contents($this->show . '/Season 01/Show - S01E03.en.srt'));
    }

    /** The library shows a renamed file at its new number, with its item, and its matches go along, before the run is over. */
    public function testEachFilesItemAndMatchesTakeItsNewNumberAtOnce(): void
    {
        $this->twoSeasonsIntoOne();
        $this->episode('Season 02/Show - S02E03-E04 - Two.mkv', 2, [3, 4], ['e23', 'e24']);
        $this->order = [[1, 1, 'e11'], [1, 2, 'e12'], [1, 3, 'e21'], [1, 4, 'e22'], [1, 5, 'e23'], [1, 6, 'e24']];
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person' WHERE provider_id = 'e21'");
        $held = [];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], beforeEnd: function () use (&$held): void {
            $held = $this->rows("SELECT mei.media_item_id - 100 AS item, mv.number AS season, me.number, m.provider_id, m.state FROM media_entry_items mei
                JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id
                JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id ORDER BY mei.media_item_id, mei.position");
        });

        self::assertSame([
            [1, 1, 1, 'e11', 'sure'], [2, 1, 2, 'e12', 'sure'], [3, 1, 3, 'e21', 'person'], [4, 1, 4, 'e22', 'sure'],
            [5, 1, 5, 'e23', 'sure'], [5, 1, 6, 'e24', 'sure'],
        ], array_map(array_values(...), $held));
        self::assertSame([], $this->rows('SELECT m.id FROM metadataprovider_entry_matches m WHERE NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_entry_id = m.media_entry_id)'));
    }

    /**
     * Two files a person chose for one episode in Reorder Files are named as its parts,
     * part 2 from part 1, with its subtitle, beside a swap of two other files, and every file is
     * kept. The library has both on the episode as its parts 1 and 2, so Join Video Parts finds them.
     */
    public function testFilesChosenAsPartsAreNamedAsPartsBesideASwapAndKeepEveryFile(): void
    {
        $this->episode('Season 01/Show - S01E01 - One.mkv', 1, [1], ['b']);
        $this->episode('Season 01/Show - S01E02 - Two.mkv', 1, [2], ['a']);
        $this->episode('Season 01/Show - S01E03 - Pilot.mkv', 1, [3], ['c']);
        $this->episode('Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], ['c']);
        file_put_contents($this->show . '/Season 01/Show - S01E05 - Pilot Continued.en.srt', 'second');
        $this->order = [[1, 1, 'a'], [1, 2, 'b'], [1, 3, 'c']];
        $bytes = array_map(file_get_contents(...), glob($this->show . '/Season 01/*') ?: []);
        sort($bytes);

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false, RenameToEpisodeOrder::CHOSEN_PARTS => (new ChosenEpisodes(parts: [[103, 104]]))->toText()]);

        self::assertSame([
            'Show - S01E01 - Two.mkv', 'Show - S01E02 - One.mkv',
            'Show - S01E03 - Pilot - part1.mkv', 'Show - S01E03 - Pilot - part2.en.srt', 'Show - S01E03 - Pilot - part2.mkv',
        ], array_map(basename(...), glob($this->show . '/Season 01/*') ?: []));
        $after = array_map(file_get_contents(...), glob($this->show . '/Season 01/*') ?: []);
        sort($after);
        self::assertSame($bytes, $after, 'every file is kept, none written over');
        self::assertSame([[103, 3, 1], [104, 3, 2]], array_map(array_values(...), $this->rows('SELECT mi.id, me.number, mi.part_number FROM media_items mi
            JOIN media_entry_items mei ON mei.media_item_id = mi.id JOIN media_entries me ON me.id = mei.media_entry_id WHERE mi.id IN (103, 104) ORDER BY mi.id')));
    }

    /**
     * Join into One File: once the run has named the files of a group as parts, it queues Join Video
     * Parts on part 1, so the join starts after the parts have their names, and a dry run or a run
     * the person did not ask to join queues none.
     */
    public function testARunAskedToJoinQueuesTheJoinOnPartOneOnceThePartsAreNamed(): void
    {
        $this->episode('Season 01/Show - S01E03 - Pilot.mkv', 1, [3], ['c']);
        $this->episode('Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], ['c']);
        $this->order = [[1, 3, 'c']];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false, RenameToEpisodeOrder::CHOSEN_PARTS => (new ChosenEpisodes(parts: [[101, 102]], join: true))->toText()], dryRun: true);
        self::assertSame([], $this->joined, 'a dry run joins nothing');

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false, RenameToEpisodeOrder::CHOSEN_PARTS => (new ChosenEpisodes(parts: [[101, 102]], join: true))->toText()]);
        self::assertSame(['Show - S01E03 - Pilot - part1.mkv', 'Show - S01E03 - Pilot - part2.mkv'], array_map(basename(...), glob($this->show . '/Season 01/*') ?: []));
        self::assertSame([[101]], $this->joined, 'the join is queued on part 1, after the rename named it');
    }

    /** A run that keeps the parts but was not asked to join them queues no join. */
    public function testARunThatKeepsThePartsQueuesNoJoin(): void
    {
        $this->episode('Season 01/Show - S01E03 - Pilot.mkv', 1, [3], ['c']);
        $this->episode('Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], ['c']);
        $this->order = [[1, 3, 'c']];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false, RenameToEpisodeOrder::CHOSEN_PARTS => (new ChosenEpisodes(parts: [[101, 102]]))->toText()]);

        self::assertSame([], $this->joined);
    }

    /** @var list<list<int>> The files each queued join was asked for. */
    private array $joined = [];

    private function joins(): JoinAfterRename
    {
        $joins = self::createStub(JoinAfterRename::class);
        $joins->method('queue')->willReturnCallback(function (array $ids): Result {
            if ($ids !== []) {
                $this->joined[] = Cast::toUniquePositiveIntList($ids);
            }

            return Result::success();
        });

        return $joins;
    }

    /** The same two files without the person's choice stop the series, which keeps every name. */
    public function testFilesOfOneNumberNobodyChoseAsPartsKeepTheirNames(): void
    {
        $this->episode('Season 01/Show - S01E03 - Pilot.mkv', 1, [3], ['c']);
        $this->episode('Season 01/Show - S01E05 - Pilot Continued.mkv', 1, [5], ['c']);
        $this->order = [[1, 3, 'c']];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame(['Show - S01E03 - Pilot.mkv', 'Show - S01E05 - Pilot Continued.mkv'], array_map(basename(...), glob($this->show . '/Season 01/*') ?: []));
    }

    /** Numbers that go around in a circle have no file that could go first. */
    public function testFilesThatSwapTheirNumbersKeepTheirOwnMatches(): void
    {
        $this->episode('Season 01/Show - S01E01 - One.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show - S01E02 - Two.mkv', 1, [2], ['b']);
        $this->episode('Season 01/Show - S01E03 - Three.mkv', 1, [3], ['c']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b'], [1, 1, 'c']];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([[1, 'c', 103], [2, 'a', 101], [3, 'b', 102]], array_map(array_values(...), $this->rows('SELECT me.number, m.provider_id, mei.media_item_id FROM metadataprovider_entry_matches m
            JOIN media_entries me ON me.id = m.media_entry_id JOIN media_entry_items mei ON mei.media_entry_id = me.id ORDER BY me.number')));
    }

    /**
     * Two files that get each other's file names trade them in one step, each with its subtitle, so
     * each video ends at the other's old name with its own bytes and its own subtitle beside it, and
     * the job's Undo list names every move.
     */
    public function testFilesThatTradeNamesEndAtEachOthersNamesWithTheirSubtitles(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        file_put_contents($this->show . '/Season 01/Show S01E01.en.srt', 'subtitle of one');
        file_put_contents($this->show . '/Season 01/Show S01E02.en.srt', 'subtitle of two');
        $this->order = [[1, 2, 'a'], [1, 1, 'b']];

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([
            'Season 01/Show S01E01.en.srt' => 'subtitle of two',
            'Season 01/Show S01E01.mkv'    => 'bytes of Season 01/Show S01E02.mkv',
            'Season 01/Show S01E02.en.srt' => 'subtitle of one',
            'Season 01/Show S01E02.mkv'    => 'bytes of Season 01/Show S01E01.mkv',
        ], $this->onDisk());
        self::assertTrue($outcomes['Show S01E01.mkv']->changed);
        self::assertTrue($outcomes['Show S01E02.mkv']->changed);
        self::assertEqualsCanonicalizing(
            ['Show S01E01.mkv', 'Show S01E01.en.srt', 'Show S01E02.mkv', 'Show S01E02.en.srt'],
            array_map(static fn(array $move): string => basename(Cast::toString($move['old_path'] ?? '')), $this->moves),
        );
        self::assertSame([[1, 'b'], [2, 'a']], array_map(array_values(...), $this->rows('SELECT me.number, m.provider_id FROM metadataprovider_entry_matches m JOIN media_entries me ON me.id = m.media_entry_id ORDER BY me.number')));
    }

    /** A file that takes the number of one renamed before it does not keep that one's match. */
    public function testANumberThatIsPassedOnPassesItsMatchOnToo(): void
    {
        $this->episode('Season 01/Show - S01E01 - One.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show - S01E02 - Two.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([[2, 'a'], [3, 'b']], array_map(array_values(...), $this->rows('SELECT me.number, m.provider_id FROM metadataprovider_entry_matches m JOIN media_entries me ON me.id = m.media_entry_id ORDER BY me.number')));
    }

    /** Two versions of an episode share one item, so a run that ends between them leaves the item at the first one's new number. */
    public function testAVersionThatKeptItsNameIsRenamedByTheNextRun(): void
    {
        $this->twoSeasonsIntoOne();
        $this->version(103, 'Season 02/Show - S02E01 - Title 21 - 2160p.mkv');
        $taken = $this->show . '/Season 01/Show - S01E03 - Title 21 - 2160p.mkv';

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], afterPlan: static function () use ($taken): void {
            file_put_contents($taken, 'stranger');
        });
        self::assertFileExists($this->show . '/Season 02/Show - S02E01 - Title 21 - 2160p.mkv');
        self::assertFileExists($this->show . '/Season 01/Show - S01E03 - Title 21.mkv');
        // The library learns the new names, as the run's reconciler has it, and the stranger goes.
        $this->exec("UPDATE media_files SET file_path = '{$this->show}/Season 01/Show - S01E03 - Title 21.mkv' WHERE id = 103");
        $this->exec("UPDATE media_files SET file_path = '{$this->show}/Season 01/Show - S01E04 - Title 22.mkv' WHERE id = 104");
        unlink($taken);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertTrue($outcomes['Show - S02E01 - Title 21 - 2160p.mkv']->changed, $outcomes['Show - S02E01 - Title 21 - 2160p.mkv']->report->summary ?? '');
        self::assertFileExists($taken);
    }

    /** A subtitle that could not follow stays at the old name, so no other video may take that name. */
    public function testAFileWhoseSidecarStayedKeepsItsNameFromTheNext(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];
        $subtitle = $this->show . '/Season 01/Show S01E02.en.srt';
        file_put_contents($subtitle, 'of the second');
        $this->transfer = FileTransferFactory::refusingToMoveFrom($subtitle);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertFileExists($this->show . '/Season 01/Show S01E03.mkv');
        self::assertFileExists($subtitle);
        self::assertSame("Another file's Show S01E02.en.srt is at the new name", $outcomes['Show S01E01.mkv']->report?->summary);
        self::assertFileDoesNotExist($this->show . '/Season 01/Show S01E02.mkv');
    }

    /**
     * The moves the task wrote down show whose subtitle stayed behind, so a later run moves it to its
     * video at the new number and the next video takes the name it held.
     */
    public function testALaterRunMovesASubtitleThatStayedBehindToItsVideo(): void
    {
        $this->subtitleStaysBehind();

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([
            'Season 01/Show S01E02.mkv' => 'bytes of Season 01/Show S01E01.mkv',
            'Season 01/Show S01E03.en.srt' => 'of the second',
            'Season 01/Show S01E03.mkv' => 'bytes of Season 01/Show S01E02.mkv',
        ], $this->onDisk());
        self::assertTrue($outcomes['Show S01E01.mkv']->changed, $outcomes['Show S01E01.mkv']->report->summary ?? '');
        $subtitleMove = array_values(array_filter($this->moves, static fn(array $move): bool => str_ends_with(Cast::toString($move['old_path'] ?? ''), '.srt')));
        self::assertSame([[
            'old_path' => $this->show . '/Season 01/Show S01E02.en.srt',
            'new_path' => $this->show . '/Season 01/Show S01E03.en.srt',
            RenameMoveList::SIDECAR_OF_KEY => $this->show . '/Season 01/Show S01E03.mkv',
        ]], $subtitleMove);
    }

    /** A subtitle no written move names stays where it is, and keeps the video that would take its name. */
    public function testASubtitleNoRecordNamesStillKeepsTheNextVideoFromItsName(): void
    {
        $this->subtitleStaysBehind();
        $this->moves = [];

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertFileExists($this->show . '/Season 01/Show S01E02.en.srt');
        self::assertFileExists($this->show . '/Season 01/Show S01E01.mkv');
        self::assertSame("Another file's Show S01E02.en.srt is at the new name", $outcomes['Show S01E01.mkv']->report?->summary);
    }

    /**
     * A subtitle written at the old name after the earlier rename, such as one a video that took the
     * name and was deleted since left behind, is not the moved video's, so it stays where it is and
     * still keeps the next video from the name.
     */
    public function testASubtitleWrittenAfterTheMoveIsNotCarriedOn(): void
    {
        $this->subtitleStaysBehind();
        $subtitle = $this->show . '/Season 01/Show S01E02.en.srt';
        touch($subtitle, time() + 120);
        clearstatcache();

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertFileExists($subtitle);
        self::assertFileDoesNotExist($this->show . '/Season 01/Show S01E03.en.srt');
        self::assertFileExists($this->show . '/Season 01/Show S01E01.mkv');
        self::assertSame("Another file's Show S01E02.en.srt is at the new name", $outcomes['Show S01E01.mkv']->report?->summary);
    }

    /** A first run renames S01E02 to S01E03, its subtitle cannot follow, and the library learns the new name. */
    private function subtitleStaysBehind(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];
        $subtitle = $this->show . '/Season 01/Show S01E02.en.srt';
        file_put_contents($subtitle, 'of the second');
        $this->transfer = FileTransferFactory::refusingToMoveFrom($subtitle);
        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertFileExists($this->show . '/Season 01/Show S01E03.mkv');
        self::assertFileExists($subtitle);
        $this->exec("UPDATE media_files SET file_path = '{$this->show}/Season 01/Show S01E03.mkv', filename = 'Show S01E03.mkv' WHERE file_path = '{$this->show}/Season 01/Show S01E02.mkv'");
        $this->transfer = null;
    }

    public function testTheClosingLineCountsTheNfoFilesThatMovedAlong(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21.nfo', 'x');
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21-thumb.jpg', 'x');
        file_put_contents($this->show . '/Season 01/Show - S01E01 - Title 11.nfo', 'of a file that keeps its number');

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], dryRun: true);
        self::assertSame('1 NFO file would move along and keep its old number. A media server that reads NFO files goes by it.', $this->closingNote);

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertSame('1 NFO file moved along and keeps its old number. A media server that reads NFO files goes by it.', $this->closingNote);

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertSame('', $this->closingNote);
    }

    /** The process may end right after the rename, and the undo needs the entry then. */
    public function testAMoveIsWrittenDownBeforeItIsMade(): void
    {
        $this->twoSeasonsIntoOne();
        $seen = [];
        $this->transfer = $this->transferThat(function (string $from) use (&$seen): void {
            $seen[basename($from)] = array_map(static fn(array $move): string => basename(Cast::toString($move['old_path'] ?? '')), $this->moves);
        });

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame(['Show - S02E01 - Title 21.mkv'], $seen['Show - S02E01 - Title 21.mkv'] ?? null);
    }

    /**
     * A worker killed right after a video moved leaves its subtitle's move in the list for Undo, because the
     * subtitle is written down in the same write as the video's move, before it, and Finish Stopped Renames
     * then moves the subtitle to the name the list gives it.
     */
    public function testASidecarIsWrittenDownWithItsVideoBeforeTheVideoMoves(): void
    {
        $this->twoSeasonsIntoOne();
        file_put_contents($this->show . '/Season 02/Show - S02E01 - Title 21.en.srt', 'subtitle');
        $seen = [];
        $this->transfer = $this->transferThat(function (string $from) use (&$seen): void {
            $seen[basename($from)] ??= array_map(static fn(array $move): string => basename(Cast::toString($move['old_path'] ?? '')), $this->moves);
        });

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame(['Show - S02E01 - Title 21.en.srt', 'Show - S02E01 - Title 21.mkv'], $seen['Show - S02E01 - Title 21.mkv'] ?? null, 'the subtitle is in the list before its video moves');
        self::assertSame(
            ['Show - S02E01 - Title 21.en.srt', 'Show - S02E01 - Title 21.mkv', 'Show - S02E02 - Title 22.mkv'],
            array_map(static fn(array $move): string => basename(Cast::toString($move['old_path'] ?? '')), $this->moves),
            'each move is in the list once',
        );
        self::assertSame($this->show . '/Season 01/Show - S01E03 - Title 21.mkv', $this->moves[0][RenameMoveList::SIDECAR_OF_KEY] ?? null);
    }

    /**
     * Files that trade names are written down with every subtitle beside them before the first of them is
     * renamed, so a worker killed in the middle of the trade leaves every subtitle in the list for Undo.
     */
    public function testTheSidecarsOfATradeAreWrittenDownBeforeTheFirstFileIsRenamed(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        file_put_contents($this->show . '/Season 01/Show S01E01.en.srt', 'subtitle of one');
        file_put_contents($this->show . '/Season 01/Show S01E02.en.srt', 'subtitle of two');
        $this->order = [[1, 2, 'a'], [1, 1, 'b']];
        $first = null;
        $this->transfer = $this->transferThat(function () use (&$first): void {
            $first ??= array_map(static fn(array $move): string => basename(Cast::toString($move['old_path'] ?? '')), $this->moves);
        });

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertIsArray($first);
        self::assertEqualsCanonicalizing(['Show S01E01.mkv', 'Show S01E01.en.srt', 'Show S01E02.mkv', 'Show S01E02.en.srt'], $first, 'every file and subtitle is in the list before the first rename');
        self::assertCount(4, $this->moves, 'each move is in the list once');
    }

    /** A rename the undo could not find again is not made, because Undo is what the task promises. */
    public function testAFileWhoseUndoEntryCannotBeWrittenKeepsItsName(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $this->undoListRefuses = true;

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        self::assertFalse($outcomes['Show - S02E01 - Title 21.mkv']->changed);
        self::assertSame([], $this->moves);
    }

    /**
     * A move that throws before the file reached its new number takes its entry away, so the undo
     * lists no rename that was never made.
     */
    public function testAMoveThatThrowsLeavesNoEntryForAnUndo(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $this->transfer = FileTransferFactory::recordingMoves(static function (): never {
            // @phpstan-ignore throw.outsideBootstrap (the throw stands in for a step that ends before the move)
            throw new \RuntimeException('The disk went away.');
        });

        try {
            $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
            // @phpstan-ignore catch.swallowedException (the throw is the step under test, and the entry is what it checks)
        } catch (\RuntimeException) {
            // Whether the batch ends the run or only the file, the entry is gone.
        }

        self::assertSame($before, $this->onDisk());
        self::assertSame([], $this->moves);
    }

    public function testEachMoveSaysWhichFileItWas(): void
    {
        $this->twoSeasonsIntoOne();

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([103, 104], array_column($this->moves, 'item_id'));
    }

    /** An undo after another change: a file that was there no more at the rename has a number an undone file had. */
    public function testAnUndoGivesNoNumberAnotherFileHas(): void
    {
        $one = $this->episode('Season 01/Show - S01E13 - One.mkv', 1, [13], ['a']);
        $two = $this->episode('Season 01/Show - S01E14 - Two.mkv', 1, [14], ['b']);
        $this->episode('Season 01/Show - S01E15 - Three.mkv', 1, [15], ['c']);
        $this->episode('Season 02/Show - S02E01 - New.mkv', 2, [1], ['d']);
        $service = self::createStub(WatchPutBackService::class);
        $service->method('free')->willReturn(Result::success());
        $run = $this->runs($service, self::createStub(LibraryChangeBroadcaster::class))->create();
        self::assertTrue($run->begin([$this->show], false, 'Undo Rename')->isSuccess());

        self::assertSame([$one => 'S02E01'], $run->keptByNumber([
            $one => $this->show . '/Season 02/Show - S02E01 - One.mkv',
            $two => $this->show . '/Season 02/Show - S02E02 - Two.mkv',
        ]));
        // Two takes the number One leaves, and One stays.
        self::assertSame([$one => 'S02E01', $two => 'S01E13'], $run->keptByNumber([
            $one => $this->show . '/Season 02/Show - S02E01 - One.mkv',
            $two => $this->show . '/Season 01/Show - S01E13 - Two.mkv',
        ]));
        // Files that trade numbers are free of each other once both are done.
        self::assertSame([], $run->keptByNumber([
            $one => $this->show . '/Season 01/Show - S01E14 - One.mkv',
            $two => $this->show . '/Season 01/Show - S01E13 - Two.mkv',
        ]));
    }

    /** @param \Closure(string): void $onMove Called right before a file moves to another folder. */
    private function transferThat(\Closure $onMove): FileTransfer
    {
        $real = FileTransferFactory::sameDevice();
        $transfer = self::createStub(FileTransfer::class);
        $transfer->method('move')->willReturnCallback(static function (string $from, string $to, TransferOptions $options) use ($real, $onMove): Result {
            $onMove($from);

            return $real->move($from, $to, $options);
        });
        $transfer->method('rename')->willReturnCallback(static function (string $from, string $to) use ($real, $onMove): Result {
            $onMove($from);

            return $real->rename($from, $to);
        });
        $transfer->method('createDirectory')->willReturnCallback($real->createDirectory(...));

        return $transfer;
    }

    private function version(int $itemId, string $name): void
    {
        $path = $this->show . '/' . $name;
        file_put_contents($path, 'bytes of ' . $name);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (190, {$itemId}, '{$path}', '" . basename($path) . "', 'mkv', 1, 1, '" . self::NOW . "')");
    }

    private function runs(WatchPutBackService $watchHistory, LibraryChangeBroadcaster $broadcaster): EpisodeRenameRunFactory
    {
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback(function (array $titleIds, ?callable $onChunk = null, ?ChangedRows $changes = null, bool $judgeServers = true): Result {
            $this->judged[] = $judgeServers;

            return Result::success();
        });

        return new EpisodeRenameRunFactory($this->renameRepository(), $this->renumberedItems(), $this->map(), $merge, $watchHistory, $broadcaster, new ResultHandler($this->logger), $this->planner(), $this->writers(), $this->plexmatchNumbers());
    }

    private function writers(): SeriesWriters
    {
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('free')->willReturn(Result::success());

        return SeriesWritersFactory::in($this->root . '/series-writers', self::createStub(SeriesTwins::class), $putBack);
    }

    private function plexmatchNumbers(): PlexmatchNumbers
    {
        $numbers = self::createStub(PlexmatchNumbers::class);
        $numbers->method('of')->willReturnCallback(fn(): array => $this->plexmatch);

        return $numbers;
    }

    private function onPlex(): void
    {
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES (1, 2, 'plex', '900', 'Show', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** Sonarr's answer to whether it holds the series, as {@see $sonarr} sets it, which records each question. */
    private function sonarrListing(): MediaManagerTitleListing
    {
        $listing = self::createStub(MediaManagerTitleListing::class);
        $listing->method('holdsTitle')->willReturnCallback(function (string $titlePath): Result {
            $this->asked[] = [$titlePath];

            return $this->sonarr ?? Result::successWithBool(false);
        });

        return $listing;
    }

    /**
     * @param array<string, mixed> $options
     * @param (\Closure(): void)|null $afterPlan Called after the run's plan and before its first rename.
     * @param (\Closure(): void)|null $afterStart Called after the run planned every series.
     * @param (\Closure(): void)|null $beforeEnd Called after the last batch, as the reconciler would be.
     * @return array<string, ProcessOutcome> By the file's old name.
     */
    private function runTask(array $options, bool $dryRun = false, ?WatchPutBackService $watchHistory = null, ?\Closure $afterPlan = null, ?\Closure $beforeEnd = null, ?\Closure $afterStart = null): array
    {
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isAskConnectionsToRescan')->willReturn($this->asksToRescan);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('afterRenumber')->willReturnCallback(function (array $titles, bool $ask, array $files): void {
            $this->told[] = [Cast::toNonEmptyStringList($titles), $ask, Cast::toNonEmptyStringList($files)];
        });
        $results = self::createStub(TaskResultRepository::class);
        $results->method('upsertGroup')->willReturnCallback(function (int $jobId, string $key, ?string $label, array $values): Result {
            $this->groups[$key] = Cast::toStringKeyedArray($values);

            return Result::successWithInt(1);
        });
        $results->method('appendToGroupList')->willReturnCallback(function (int $jobId, string $key, string $list, array $item): Result {
            if ($this->undoListRefuses) {
                return Result::databaseFailure('database or disk is full');
            }
            // The run's other lists, such as whether it asked connections to rescan, are not moves.
            if ($list !== RenameMoveList::LIST_KEY) {
                return Result::successWithInt(1);
            }
            $this->moves[] = Cast::toStringKeyedArray($item);
            $this->movesSince[count($this->moves) - 1] = time();

            return Result::successWithInt(1);
        });
        $results->method('rewriteGroupListItem')->willReturnCallback(function (int $jobId, string $group, string $list, int $position, ?array $item): Result {
            if ($item === null) {
                $this->moves = array_values(array_diff_key($this->moves, [$position => true]));
                $this->movesSince = array_values(array_diff_key($this->movesSince, [$position => true]));
            }

            return Result::successWithInt(1);
        });
        $results->method('dropLastOfGroupList')->willReturnCallback(function (): Result {
            array_pop($this->moves);

            return Result::successWithInt(1);
        });
        // Every run of a test writes job 7's list, so the list holds the moves of the earlier runs too.
        $results->method('groupListItemsStartingWith')->willReturnCallback(function (string $groupKey, string $listKey, string $field, string $prefix): Result {
            $rows = [];
            foreach ($this->moves as $index => $move) {
                if (str_starts_with(Cast::toString($move[$field] ?? ''), $prefix)) {
                    $rows[] = ['job_id' => 7, 'index' => $index, 'item' => $move, 'since' => $this->movesSince[$index] ?? null];
                }
            }

            return Result::successWithArray($rows);
        });
        $handler = new ResultHandler($this->logger);
        $this->trades = new \Tests\Support\Library\OwedNameTradesFactory();
        $transfer = $this->transfer ?? FileTransferFactory::sameDevice();
        $sidecars = new SidecarFiles($transfer, $handler, FixedLongNameConfig::policy('refuse'), \Tests\Support\Library\OwedSidecarMovesFactory::repository());
        if ($watchHistory === null) {
            $watchHistory = self::createStub(WatchPutBackService::class);
            $watchHistory->method('free')->willReturn(Result::success());
        }
        $task = new class ($config, $this->logger, $handler, $taskOptions, $this->planner(), $this->renameRepository(), $this->runs($watchHistory, $broadcaster), $transfer, $sidecars, new FollowingSidecars($sidecars, $transfer, $handler, FixedLongNameConfig::policy('refuse')), $this->plexmatchNumbers(), MediaManagerPorts::pathContexts(), new MediaManagerTitleListings(['sonarr' => $this->sonarrListing()]), $this->joins(), $this->trades->recorded($transfer)) extends RenameToEpisodeOrder {
            public ?\Closure $afterPlan = null;

            #[\Override]
            protected function beforeBatch(BatchContext $batch): void
            {
                parent::beforeBatch($batch);
                if ($this->afterPlan !== null) {
                    ($this->afterPlan)();
                }
            }
        };
        $task->afterPlan = $afterPlan;
        $paths = Cast::toNonEmptyStringList(array_column($this->rows('SELECT file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path'), 'file_path'));
        $paths = array_values(array_diff($paths, [$this->heldBack]));
        $files = array_map(static fn(string $path): TaskRunFile => new TaskRunFile($path), $paths);
        $batch = new BatchContext($files);
        $batch->setLeftOut($this->leftOut);
        $batch->setItemReconciler(function (array $items): void {
            $this->settled[] = count($items);
        });
        $batch->setResultRecorder(new TaskResultRecorder($results, self::createStub(TaskJobLifecycleRepository::class), $this->logger, 7));
        if ($this->claims !== null) {
            $batch->setFileMutationClaim(new \App\Tasks\Batch\Locking\FileMutationClaim($this->claims, $this->logger, 7, new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock())));
        }
        if ($this->byTitles) {
            $titleOf = array_column($this->rows('SELECT mf.file_path, mt.title_path FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id JOIN media_titles mt ON mt.id = mi.media_title_id'), 'title_path', 'file_path');
            $task->beforeRunOfTitles(ListedRunTitles::of($paths, static fn(string $path): string => Cast::toString($titleOf[$path] ?? '')));
        } else {
            $task->beforeRun($paths);
        }
        if ($afterStart !== null) {
            $afterStart();
        }
        $task->processBatch($batch);
        if ($beforeEnd !== null) {
            $beforeEnd();
        }
        $task->afterRun();
        $this->closingNote = $task->closingNote();

        $outcomes = [];
        foreach ($files as $file) {
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome, $file->getRealPath());
            $outcomes[basename($file->getRealPath())] = $outcome;
        }

        return $outcomes;
    }

    public function testAVideosOwnFoldersGoAlong(): void
    {
        $this->twoSeasonsIntoOne();
        $season = $this->show . '/Season 02';
        $this->folder($season . '/Show - S02E01 - Title 21.trickplay/320 - 10x10', '0.jpg');
        $this->folder($season . '/Subs/Show - S02E01 - Title 21', '2_English.srt');

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertFileExists($this->show . '/Season 01/Show - S01E03 - Title 21.trickplay/320 - 10x10/0.jpg');
        self::assertFileExists($this->show . '/Season 01/Subs/Show - S01E03 - Title 21/2_English.srt');
        self::assertDirectoryDoesNotExist($season, 'The emptied Subs goes with its season.');
        $outcome = $outcomes['Show - S02E01 - Title 21.mkv'];
        self::assertSame('Renamed, with 2 sidecar folders, and moved to Season 01', $outcome->report?->summary);
        self::assertContains(
            [$this->show . '/Season 01/Subs/Show - S01E03 - Title 21/2_English.srt', OutputKind::MoveAuxiliary, $season . '/Subs/Show - S02E01 - Title 21/2_English.srt'],
            array_map(static fn(OutputFile $output): array => [$output->path, $output->kind, $output->fromPath], $outcome->outputs),
            'The library follows a subtitle in the folder.',
        );
        self::assertContains([$season . '/Subs/Show - S02E01 - Title 21', $this->show . '/Season 01/Subs/Show - S01E03 - Title 21', $this->show . '/Season 01/Show - S01E03 - Title 21.mkv'], array_map(
            static fn(array $move): array => [$move['old_path'] ?? '', $move['new_path'] ?? '', $move['sidecar_of'] ?? ''],
            $this->moves,
        ), 'Undo knows the folder.');
    }

    /** A folder of a name two videos have is nobody's own, whichever of them goes first. */
    public function testAFolderSeveralVideosShareStaysAndNoOtherVideoTakesItOver(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->version(102, 'Season 01/Show S01E02.mp4');
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];
        $shared = $this->show . '/Season 01/Show S01E02.trickplay';
        $this->folder($shared, '0.jpg');
        $this->folder($this->show . '/Season 01/Subs/Show S01E02', '1.srt');

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertFileExists($this->show . '/Season 01/Show S01E03.mkv');
        self::assertFileExists($this->show . '/Season 01/Show S01E03.mp4');
        self::assertFileExists($shared . '/0.jpg');
        self::assertFileExists($this->show . '/Season 01/Subs/Show S01E02/1.srt');
        self::assertFileExists($this->show . '/Season 01/Show S01E01.mkv');
        self::assertSame("Another file's Show S01E02.trickplay is at the new name", $outcomes['Show S01E01.mkv']->report?->summary);
    }

    public function testAFolderThatCannotMoveIsNamedAndKeepsItsName(): void
    {
        $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 3, 'b']];
        $folder = $this->show . '/Season 01/Show S01E02.trickplay';
        $this->folder($folder, '0.jpg');
        $this->transfer = FileTransferFactory::refusingToMoveFrom($folder);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertFileExists($this->show . '/Season 01/Show S01E03.mkv');
        self::assertStringContainsString('Show S01E02.trickplay', (string) json_encode($outcomes['Show S01E02.mkv']->report?->toJson()));
        self::assertSame("Another file's Show S01E02.trickplay is at the new name", $outcomes['Show S01E01.mkv']->report?->summary);
    }

    public function testADryRunNamesTheFolders(): void
    {
        $this->twoSeasonsIntoOne();
        $this->folder($this->show . '/Season 02/Show - S02E01 - Title 21.trickplay', '0.jpg');

        $outcomes = $this->runTask([], dryRun: true);

        self::assertSame('Would be renamed, with 1 sidecar folder, and moved to Season 01', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertDirectoryExists($this->show . '/Season 02/Show - S02E01 - Title 21.trickplay');
    }

    public function testASeriesAnotherTaskWorksOnIsLeftWhole(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $other = $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, [$this->show])->getValue();

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        self::assertSame('Another task is working on the series', $outcomes['Show - S02E01 - Title 21.mkv']->report?->summary);
        self::assertStringContainsString('Set Episode Order in Media Servers is working on it.', (string) json_encode($outcomes['Show - S02E01 - Title 21.mkv']->report->toJson()));
        self::assertSame('Another task is working on the series', $outcomes['Show - S02E02 - Title 22.mkv']->report?->summary);
        $other->release();
        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        self::assertTrue($this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, [$this->show])->isSuccess(), 'It is given up with the run.');
    }

    /** Until the run has told the servers, what they show of the series is no longer so. */
    public function testASeriesIsHeldUntilTheRunsEnd(): void
    {
        $this->twoSeasonsIntoOne();
        $held = null;

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], beforeEnd: function () use (&$held): void {
            $held = $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, [$this->show])->getMessage();
        });

        self::assertSame('Rename Files to Episode Order is working on it. Run this again when that has ended.', $held);
    }

    public function testNothingIsRenamedWhileMarksAreOwedThoughNoneAreSaved(): void
    {
        $this->twoSeasonsIntoOne();
        $service = self::createStub(WatchPutBackService::class);
        $service->method('free')->willReturn(Result::runtimeFailure('Another run changes Show.'));
        $before = $this->onDisk();

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], watchHistory: $service);

        self::assertSame($before, $this->onDisk());
    }

    /** A run over several series reads the marks of each again right before its first rename. */
    public function testASeriesWhoseMarksCannotBeReadAgainIsLeftWhole(): void
    {
        $this->twoSeasonsIntoOne();
        $this->onPlex();
        $before = $this->onDisk();
        $service = $this->createMock(WatchPutBackService::class);
        $start = new WatchPutBackStart(['Plex']);
        $service->method('begin')->willReturn(Result::successWithObject($start));
        $service->expects(self::once())->method('readAgain')->with($start, $this->show, ['plex-1' => ['900' => 'Show']])
            ->willReturn(Result::dependencyFailure('Plex was not read again. Kim on Plex could not be read.'));
        $run = $this->runs($service, self::createStub(LibraryChangeBroadcaster::class))->create();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Other', '{$this->root}/Other', 'series', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertTrue($run->begin([$this->show, $this->root . '/Other'], true, SeriesWriters::RENAME)->isSuccess());
        self::assertSame('Plex was not read again. Kim on Plex could not be read.', $run->turn($this->show)->getMessage());
        self::assertFalse($run->turn($this->show)->isRuntimeFailure(), 'The answer stays, and the servers are not asked for every file.');
        self::assertTrue($run->turn($this->root . '/Third')->isFailure(), 'A series the run saved nothing of is not renamed.');
        $run->release();
        self::assertSame($before, $this->onDisk());
    }

    /** A series the run did not expect to rename is in none of its saves. */
    public function testARefusedTurnSkipsEveryFileAndSaysWhy(): void
    {
        $this->twoSeasonsIntoOne();
        $before = $this->onDisk();
        $order = $this->order;
        $this->order = [[1, 1, 'e11'], [1, 2, 'e12'], [2, 1, 'e21'], [2, 2, 'e22']];

        $outcomes = $this->runTask([], afterStart: function () use ($order): void {
            $this->order = $order;
        });

        self::assertSame($before, $this->onDisk());
        foreach (['Show - S02E01 - Title 21.mkv', 'Show - S02E02 - Title 22.mkv'] as $name) {
            self::assertSame('The series changed after the run began', $outcomes[$name]->report?->summary);
        }
    }

    /** The app's .plexmatch names the new files and numbers, those of files that keep their names too, and the undo knows what it said. */
    public function testTheAppsPlexmatchTakesTheNewNumbers(): void
    {
        $this->twoSeasonsIntoOne();
        $this->plexmatch = ['places' => [
            $this->show . '/Season 01/Show - S01E02 - Title 12.mkv' => '5:2',
            $this->show . '/Season 02/Show - S02E01 - Title 21.mkv' => '5:3',
        ], 'foreign' => false];

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame([
            $this->show . '/Season 01/Show - S01E03 - Title 21.mkv' => '1:3',
            $this->show . '/Season 01/Show - S01E02 - Title 12.mkv' => '1:2',
        ], $outcomes['Show - S02E01 - Title 21.mkv']->outputs[0]->plexPlaces);
        self::assertSame([], $outcomes['Show - S02E02 - Title 22.mkv']->outputs[0]->plexPlaces, 'A file no line names gets none.');
        self::assertSame([
            $this->show . '/Season 01/Show - S01E02 - Title 12.mkv' => '5:2',
            $this->show . '/Season 02/Show - S02E01 - Title 21.mkv' => '5:3',
        ], $this->moves[0][RenameMoveList::LINES_KEY] ?? null);
        self::assertArrayNotHasKey(RenameMoveList::LINES_KEY, $this->moves[1]);
        self::assertSame('', $this->closingNote);
    }

    public function testAPlexmatchOfSomeoneElseStaysAndTheResultNamesTheSeries(): void
    {
        $this->twoSeasonsIntoOne();
        $this->plexmatch = ['places' => [], 'foreign' => true];

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], dryRun: true);
        self::assertSame('The .plexmatch of Show (2019) was not written by Tabularr and stays as it is.', $this->closingNote);

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);
        // @phpstan-ignore staticMethod.alreadyNarrowedType (the task's result callback writes closingNote, which PHPStan does not follow)
        self::assertSame('The .plexmatch of Show (2019) was not written by Tabularr and stays as it is.', $this->closingNote);
        self::assertSame('Its .plexmatch was not written by Tabularr and stays as it is, so Plex goes by what it says.', $this->groups['series:' . $this->show]['detail']);
    }

    private ?\Tests\Support\Library\OwedNameTradesFactory $trades = null;

    /** @var array<string, string> Why the run left a file out, by path. */
    private array $leftOut = [];

    /** @var list<int> How many files each settling of the run's files took. */
    private array $settled = [];

    /** @return iterable<string, array{array<string, int>}> */
    public static function rings(): iterable
    {
        yield 'two files' => [['Season 01/Show S01E01.mkv' => 2, 'Season 01/Show S01E02.mkv' => 1]];
        yield 'a ring of three' => [['Season 01/Show S01E01.mkv' => 2, 'Season 01/Show S01E02.mkv' => 3, 'Season 01/Show S01E03.mkv' => 1]];
        yield 'a ring of five' => [['Season 01/Show S01E01.mkv' => 3, 'Season 01/Show S01E02.mkv' => 1, 'Season 01/Show S01E03.mkv' => 5, 'Season 01/Show S01E04.mkv' => 2, 'Season 01/Show S01E05.mkv' => 4]];
        yield 'two rings beside files that follow each other' => [[
            'Season 01/Show S01E01.mkv' => 2, 'Season 01/Show S01E02.mkv' => 1, 'Season 01/Show S01E03.mkv' => 4, 'Season 01/Show S01E04.mkv' => 3,
            'Season 01/Show S01E05.mkv' => 6, 'Season 01/Show S01E06.mkv' => 7,
        ]];
        yield 'files of two extensions' => [['Season 01/Show S01E01.mkv' => 2, 'Season 01/Show S01E02.mp4' => 1]];
        yield 'files in two season folders' => [['Season 01/Show S01E01.mkv' => 201, 'Season 02/Show S02E01.mkv' => 101]];
    }

    /**
     * Files whose names hold no episode title get each other's names, each with what is beside it, and
     * the episode, the match, the line of the app's `.plexmatch`, and the move for Undo of each follow.
     *
     * @param array<string, int> $to The number each file gets, with the season in the hundreds where it changes.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rings')]
    public function testFilesThatTradeNamesGetThemWithWhatIsBesideThem(array $to): void
    {
        $this->order = [];
        $names = [];
        foreach ($to as $name => $number) {
            [$seasonNow, $episodeNow] = array_map(Cast::toInt(...), sscanf(basename($name), 'Show S%dE%d') ?? [0, 0]);
            [$season, $episode] = $number > 100 ? [intdiv($number, 100), $number % 100] : [$seasonNow, $number];
            $path = $this->episode($name, $seasonNow, [$episodeNow], [$name]);
            file_put_contents(substr($path, 0, -4) . '.en.srt', 'subtitle of ' . $name);
            file_put_contents(substr($path, 0, -4) . '.nfo', 'NFO file of ' . $name);
            $this->folder(substr($path, 0, -4) . '.trickplay', '1.jpg');
            file_put_contents(substr($path, 0, -4) . '.trickplay/1.jpg', 'pictures of ' . $name);
            $this->order[] = [$season, $episode, $name];
            $names[$name] = sprintf('Season %02d/Show S%02dE%02d.%s', $season, $season, $episode, pathinfo($name, PATHINFO_EXTENSION));
            $this->plexmatch['places'][$path] = $seasonNow . ':' . $episodeNow;
        }
        $items = array_column($this->rows('SELECT id, media_item_id FROM media_files'), 'media_item_id', 'id');

        $plan = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], dryRun: true);
        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        foreach ($names as $from => $name) {
            $outcome = $outcomes[basename($from)];
            self::assertTrue($plan[basename($from)]->wouldChange, (string) $plan[basename($from)]->report?->summary);
            self::assertTrue($outcome->changed, (string) $outcome->report?->summary);
            $stem = $this->show . '/' . substr($name, 0, -4);
            self::assertSame('bytes of ' . $from, file_get_contents($this->show . '/' . $name));
            self::assertSame('subtitle of ' . $from, file_get_contents($stem . '.en.srt'));
            self::assertSame('NFO file of ' . $from, file_get_contents($stem . '.nfo'));
            self::assertSame('pictures of ' . $from, file_get_contents($stem . '.trickplay/1.jpg'));
            self::assertSame(sscanf(basename($name), 'Show S%dE%d'), array_map(intval(...), explode(':', $outcome->outputs[0]->plexPlaces[$this->show . '/' . $name] ?? '')));
            self::assertCount(4, $outcome->outputs, 'The video, its subtitle, its NFO file, and its folder.');
        }
        self::assertSame(0, $this->trades?->count());
        self::assertSame([], glob($this->show . '/Season 0*/.*', GLOB_BRACE) === [] ? [] : array_diff(array_map(basename(...), glob($this->show . '/Season 0*/.*') ?: []), ['.', '..']));
        $moves = array_values(array_filter($this->moves, static fn(array $move): bool => !isset($move[RenameMoveList::SIDECAR_OF_KEY])));
        self::assertCount(count($names), $moves);
        foreach ($moves as $move) {
            $from = substr(Cast::toString($move['old_path']), strlen($this->show) + 1);
            self::assertSame($this->show . '/' . $names[$from], $move['new_path']);
            self::assertSame($this->plexmatch['places'][$this->show . '/' . $from], Cast::toStringKeyedArray($move[RenameMoveList::LINES_KEY] ?? [])[$this->show . '/' . $from] ?? null);
        }
        self::assertSame($items, array_column($this->rows('SELECT id, media_item_id FROM media_files'), 'media_item_id', 'id'), 'Each file keeps its item.');
        foreach ($this->rows('SELECT me.number, m.provider_id, mv.number AS season FROM metadataprovider_entry_matches m JOIN media_entries me ON me.id = m.media_entry_id JOIN media_volumes mv ON mv.id = me.media_volume_id') as $row) {
            self::assertContains([Cast::toInt($row['season'] ?? 0), Cast::toInt($row['number'] ?? 0), $row['provider_id']], $this->order, 'Each match follows its file.');
        }
    }

    /** The files of a ring are settled as one, so a run that stops right after leaves no file the library lists wrongly. */
    public function testATradeIsSettledAsOne(): void
    {
        $this->pair();

        $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame(2, $this->settled[0]);
    }

    /** A name beside the files that a third file has keeps both as they are, and both say why. */
    public function testASubtitleNameThatIsTakenKeepsBothFiles(): void
    {
        $this->pair();
        file_put_contents($this->show . '/Season 01/Show S01E01.en.srt', 'subtitle');
        mkdir($this->show . '/Season 01/Show S01E02.en.srt');
        $before = $this->onDisk();

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        self::assertSame('The sidecar name Show S01E02.en.srt is taken', $outcomes['Show S01E01.mkv']->report?->summary);
        $report = $outcomes['Show S01E02.mkv']->report;
        self::assertSame(['It would trade file names with Show S01E01.mkv, which cannot be renamed', 'The sidecar name Show S01E02.en.srt is taken'], [$report?->summary, $report?->details[0]->text]);
        self::assertSame([], $this->moves);
    }

    /** A file the run left out stops the series, and the report names it with the reason it was left out for. */
    public function testAFileOfTheRingTheRunLeavesOutIsNamedWithItsReason(): void
    {
        $first = $this->pair();
        $this->leftOut = [$first => 'Protected by the safety policy "Keepers"'];
        $this->heldBack = $first;

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        $report = $outcomes['Show S01E02.mkv']->report;
        self::assertSame('The run does not hold every file of the series', $report?->summary);
        self::assertSame(['Show S01E01.mkv', 'Protected by the safety policy "Keepers"'], array_map(static fn(\App\Tasks\Batch\Results\FileReportDetail $detail): string => $detail->text, $report->details));

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false, RenameToEpisodeOrder::IN_PART => true]);

        $report = $outcomes['Show S01E02.mkv']->report;
        self::assertSame(['It would take the place of Show S01E01.mkv, which is not renamed', 'Protected by the safety policy "Keepers"'], [$report?->summary, $report?->details[0]->text]);
    }

    /** A trade the data folder cannot write down renames no file of the ring, and each file says why. */
    public function testATradeTheDatabaseCannotWriteDownRenamesNoFile(): void
    {
        $this->pair();
        $before = $this->onDisk();

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false], afterStart: function (): void {
            self::assertTrue($this->trades?->db->exec("CREATE TEMP TRIGGER refuse_trade BEFORE INSERT ON scan_owed_work_items WHEN NEW.reason = 'name-trade' BEGIN SELECT RAISE(ABORT, 'the disk is full'); END"));
        });

        self::assertSame($before, $this->onDisk());
        self::assertSame(['Could not rename the file', 'The trade of names could not be written down, so no file was renamed'], [$outcomes['Show S01E01.mkv']->report?->summary, strtok((string) ($outcomes['Show S01E01.mkv']->report?->details[0] ?? null)?->text, "\n")]);
        self::assertSame('It would trade file names with Show S01E01.mkv, which cannot be renamed', $outcomes['Show S01E02.mkv']->report?->summary);
        self::assertFalse($outcomes['Show S01E01.mkv']->changed || $outcomes['Show S01E02.mkv']->changed);
        self::assertSame([], $this->moves);
        self::assertSame(0, $this->trades?->count());
    }

    /** A share that goes away in the middle of a trade leaves it written down for Finish Stopped Renames, and every file says so. */
    public function testATradeAShareLeftHalfDoneWaitsForTheNextRun(): void
    {
        $this->pair();
        $this->transfer = FileTransferFactory::failingAfterMoves(2, staysAway: true);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        foreach ($outcomes as $name => $outcome) {
            self::assertSame('A file it trades file names with could not be given its file name yet', $outcome->report?->summary, $name);
            self::assertSame(\App\Core\Utils\PathNormalizer::forDisplay($this->show . '/Season 01/Show S01E01.mkv') . ' could not be renamed now. another program has it open', (string) ($outcome->report?->details[0] ?? null)?->text, $name);
            self::assertFalse($outcome->changed, $name);
        }
        $waiting = $this->trades?->repository->all()->getValue() ?? [];
        self::assertCount(1, $waiting, 'the trade stays written down for the next run');
        self::assertTrue($this->trades?->trades()->finish($waiting[0])->finished);
        self::assertSame([
            'Season 01/Show S01E01.mkv' => 'bytes of Season 01/Show S01E02.mkv',
            'Season 01/Show S01E02.mkv' => 'bytes of Season 01/Show S01E01.mkv',
        ], $this->onDisk());
    }

    /** Where the first file of a ring cannot wait in the hidden folder, every file keeps its name and says it was not renamed. */
    public function testATradeWhoseFirstFileCannotWaitLeavesEveryFileItsName(): void
    {
        $this->pair();
        $before = $this->onDisk();
        $this->transfer = FileTransferFactory::failingAfterMoves(0);

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        foreach ($outcomes as $name => $outcome) {
            self::assertSame(['Could not rename the file', 'another program has it open'], [$outcome->report?->summary, (string) ($outcome->report?->details[0] ?? null)?->text], $name);
            self::assertSame(ItemResolution::Failed, $outcome->resolution, $name);
        }
        self::assertSame([], $this->moves, 'Undo has nothing to put back');
        self::assertSame(0, $this->trades?->count());
    }

    /** A file of the ring that another run has in work keeps every file of the ring at its name until a later run. */
    public function testARingAnotherRunHoldsAFileOfKeepsEveryName(): void
    {
        $this->pair();
        $before = $this->onDisk();
        $this->claims = self::createStub(\App\Tasks\Jobs\TaskQueueRepository::class);
        $this->claims->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(false));
        $this->claims->method('releaseFileClaim')->willReturn(Result::successWithInt(1));

        $outcomes = $this->runTask([RenameToEpisodeOrder::SAVE_WATCH_HISTORY => false]);

        self::assertSame($before, $this->onDisk());
        self::assertSame('It cannot be renamed now', $outcomes['Show S01E01.mkv']->report?->summary);
        self::assertSame('It would trade file names with Show S01E01.mkv, which cannot be renamed', $outcomes['Show S01E02.mkv']->report?->summary);
        foreach ($outcomes as $name => $outcome) {
            self::assertStringStartsWith('Another task kept the file locked', (string) ($outcome->report?->details[0] ?? null)?->text, $name);
            self::assertFalse($outcome->changed, $name);
        }
        self::assertSame([], $this->moves);
        self::assertSame(0, $this->trades?->count());
    }

    /** Two files whose names hold no episode title and that the order gives each other's numbers. */
    private function pair(): string
    {
        $first = $this->episode('Season 01/Show S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show S01E02.mkv', 1, [2], ['b']);
        $this->order = [[1, 2, 'a'], [1, 1, 'b']];

        return $first;
    }

    /** The path of a file the batch does not hold, though the series has it. */
    private string $heldBack = '';

    private function folder(string $path, string $file): void
    {
        mkdir($path, 0o777, true);
        file_put_contents($path . '/' . $file, 'x');
    }

    /** The task carries the Experimental label, with the reason its tooltip shows. */
    public function testTheTaskIsLabeledExperimental(): void
    {
        $definition = (new \App\Tasks\Execution\TaskRegistry())->get(\Tests\Support\Tasks\TaskKeys::of(RenameToEpisodeOrder::class));

        self::assertNotNull($definition);
        self::assertStringContainsString('Sonarr', $definition->experimentalReason());
    }
}
