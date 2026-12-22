<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Registry\ConnectionRunWatch;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFileRecordClient;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\FileRecords\FileRecordPlanner;
use App\Connections\Servarr\FileRecords\ServarrFileRecordLists;
use App\Connections\Servarr\FileRecords\ServarrNameReader;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrRunTitleReads;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrFileRecords;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTrades;
use App\Library\Rename\OwedRenameNote;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RecordBeforeRename;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\FakeSonarrRecords as Sonarr;
use Tests\Support\Logging\SpyLogger;

/** Renamed files have the episode, the quality, the revision, the languages, and the group in Sonarr that are theirs. */
final class ServarrFileRecordsTest extends TestCase
{
    private const string ONE = 'Show - S01E01.mkv';
    private const string TWO = 'Show - S01E02.mkv';
    private const string THREE = 'Show - S01E03.mkv';

    private Sonarr $sonarr;

    #[\Override]
    protected function setUp(): void
    {
        $this->sonarr = new Sonarr();
    }

    /**
     * Each rename is tried with Sonarr's library scan between it and the write, and with none, as a run does
     * that does not ask connections to rescan. A library scan of Sonarr's own afterwards changes nothing.
     *
     * @param array<string, string> $moves The new name of each renamed file.
     * @param array<string, array<string, mixed>> $wanted What each new name's record says in the end, where it differs from the file's own.
     */
    #[DataProvider('renames')]
    public function testEachRenamedFileKeepsItsRecord(bool $isScanned, array $moves, RenamedFilePlace $place, array $wanted): void
    {
        $before = $this->library();
        $owed = $this->written($moves, $place);
        $names = array_map(static fn(string $name): string => $moves[$name] ?? $name, array_keys($before));
        if ($isScanned) {
            $this->sonarr->scan($names);
        }

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());

        $this->sonarr->scan($names);
        $on = [];
        foreach ($before as $name => $record) {
            $now = $moves[$name] ?? $name;
            $held = $this->sonarr->record($now);
            self::assertEquals(($wanted[$now] ?? []) + $record, $held, $name . ' is ' . $now . ' now');
            array_push($on, ...array_values(array_map(Cast::toInt(...), is_array($held['on']) ? $held['on'] : [])));
        }
        self::assertSame($on, array_values(array_unique($on)), 'no two files are on one episode');
    }

    /** @return iterable<string, array{bool, array<string, string>, RenamedFilePlace, array<string, array<string, mixed>>}> */
    public static function renames(): iterable
    {
        $trade = [self::ONE => self::TWO, self::TWO => self::ONE];
        $named = RenamedFilePlace::Named;
        $held = RenamedFilePlace::Held;
        $cases = [
            'two files trade names that a template made'        => [$trade, $held, []],
            'two files trade names that a person typed'         => [$trade, $named, [self::TWO => ['on' => [102]], self::ONE => ['on' => [101]]]],
            'files follow each other'                           => [[self::ONE => self::TWO, self::TWO => 'Show - S01E04.mkv'], $named, [self::TWO => ['on' => [102]], 'Show - S01E04.mkv' => ['on' => [104]]]],
            'a file gets an unused name that states nothing'    => [[self::ONE => 'S01E01.mkv'], $named, []],
            'a name without a number leaves the episode'        => [[self::TWO => 'Holiday.mkv'], $named, []],
            'a name by its air date'                            => [[self::ONE => 'Show - 2012-02-04 - Fin.mkv'], $named, ['Show - 2012-02-04 - Fin.mkv' => ['on' => [104]]]],
            'a name by its absolute number'                     => [[self::ONE => 'Show - 24 - Fin.mkv'], $named, ['Show - 24 - Fin.mkv' => ['on' => [104]]]],
            'a special'                                         => [[self::ONE => 'Show - S00E01.mkv'], $named, ['Show - S00E01.mkv' => ['on' => [1]]]],
            'a file of two episodes'                            => [
                [self::ONE => self::THREE, self::THREE => 'Show - S01E01-E02.mkv', self::TWO => 'Show - S01E04.mkv'],
                $named,
                [self::THREE => ['on' => [103]], 'Show - S01E01-E02.mkv' => ['on' => [101, 102]], 'Show - S01E04.mkv' => ['on' => [104]]],
            ],
            'a template\'s names for a file of two episodes'    => [[self::ONE => 'Show - S01E01-E02.mkv', self::TWO => 'Show - S01E04.mkv'], $held, []],
            'a name states a quality, a proper, and a group'    => [
                [self::ONE => 'Show - S01E01 PROPER Bluray-720p-NEW.mkv'],
                $named,
                ['Show - S01E01 PROPER Bluray-720p-NEW.mkv' => ['quality' => 'Bluray-720p', 'version' => 2, 'group' => 'NEW']],
            ],
            'a name states a language, as the audio tracks say' => [[self::ONE => 'Show - S01E01 GERMAN.mkv'], $named, ['Show - S01E01 GERMAN.mkv' => ['language' => 'English']]],
            'a name states the resolution alone'                => [[self::ONE => 'Show - S01E01 1080p.mkv'], $named, []],
            'a word of the episode title is no language'        => [[self::TWO => 'Show - S01E02 - The French Connection.mkv'], $held, []],
            'a word of the episode title is no release group'   => [[self::THREE => 'Show - S01E03 - Spider-Man.mkv'], $held, []],
            'a word of the episode title is no new revision'    => [[self::ONE => 'Show - S01E04 - A Proper Burial.mkv'], $named, ['Show - S01E04 - A Proper Burial.mkv' => ['on' => [104]]]],
            'a group and a proper after such a title count'     => [[self::THREE => 'Show - S01E03 - Spider-Man PROPER-NEW.mkv'], $held, ['Show - S01E03 - Spider-Man PROPER-NEW.mkv' => ['version' => 2, 'group' => 'NEW']]],
        ];
        foreach ($cases as $name => $case) {
            yield $name . ', after a library scan' => [true, ...$case];
            yield $name . ', with no library scan asked for' => [false, ...$case];
        }
    }

    /**
     * Undo Rename gives a file the record it had before the rename it undoes, with the quality, the revision, and
     * the release group that the rename's file name stated taken back too, while its record is still the one that
     * rename gave it. A record a person changed after the rename stays as the person left it.
     */
    #[DataProvider('undoneRenames')]
    public function testUndoRenameGivesBackTheRecordTheFileHadBeforeTheRename(bool $isScanned, bool $isChanged): void
    {
        $before = $this->library();
        $new = 'Show - S01E01 PROPER Bluray-720p-NEW.mkv';
        $owed = $this->written([self::ONE => $new], RenamedFilePlace::Named);
        $this->sonarr->scan([$new, self::TWO, self::THREE]);
        $done = $this->records()->putBack(Sonarr::FOLDER, $owed);
        self::assertTrue($done->isSuccess());
        self::assertSame('NEW', $this->sonarr->record($new)['group']);
        $kept = $done->getValue();
        self::assertIsArray($kept);
        self::assertInstanceOf(RecordBeforeRename::class, $kept[Sonarr::FOLDER . '/' . $new] ?? null);
        if ($isChanged) {
            $this->sonarr->change($new, ['releaseGroup' => 'A person\'s']);
        }

        $undo = $this->written([$new => self::ONE], RenamedFilePlace::Named);
        $undo = [$undo[0]->with(['undoes' => $kept[Sonarr::FOLDER . '/' . $new]])];
        if ($isScanned) {
            $this->sonarr->scan([self::ONE, self::TWO, self::THREE]);
        }
        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $undo)->isSuccess());
        $this->sonarr->scan([self::ONE, self::TWO, self::THREE]);

        self::assertEquals($isChanged ? ['group' => 'A person\'s', 'quality' => 'Bluray-720p', 'version' => 2] + $before[self::ONE] : $before[self::ONE], $this->sonarr->record(self::ONE));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function undoneRenames(): iterable
    {
        yield 'after a library scan' => [true, false];
        yield 'with no library scan asked for' => [false, false];
        yield 'a person changed the record after the rename' => [true, true];
    }

    /** One command and one write serve the title, however many of its files were renamed. */
    public function testATradeAsksOnceForTheTitle(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE], RenamedFilePlace::Held);
        $this->sonarr->asked = [];
        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());

        self::assertSame(['GET /episodefile', 'GET /episode', 'POST /command ManualImport', 'GET /episodefile', 'GET /episode'], $this->sonarr->asked);
    }

    public function testFilesThatOnlyLoseTheirDetailsAreWrittenTogether(): void
    {
        $this->library();
        $moves = [self::ONE => 'S01E01.mkv', self::TWO => 'S01E02.mkv', self::THREE => 'S01E03.mkv'];
        $owed = $this->written($moves, RenamedFilePlace::Named);
        $this->sonarr->scan(array_values($moves));
        $this->sonarr->asked = [];
        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());

        self::assertSame(['GET /episodefile', 'GET /episode', 'PUT /episodefile/bulk'], $this->sonarr->asked);
    }

    public function testARecordSonarrKeptItselfIsLeftAlone(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => 'S01E01.mkv'], RenamedFilePlace::Held);
        $this->sonarr->change(self::ONE, ['path' => Sonarr::FOLDER . '/S01E01.mkv', 'releaseGroup' => 'A person\'s']);
        $this->sonarr->asked = [];

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());
        self::assertSame(['GET /episodefile', 'GET /episode'], $this->sonarr->asked);
        self::assertSame('A person\'s', $this->sonarr->record('S01E01.mkv')['group']);
    }

    /**
     * @param array<string, mixed> $change
     * @param array<string, mixed> $wanted
     */
    #[DataProvider('changes')]
    public function testWhatAPersonChangedWhileTheRecordWaitedIsNotWrittenOver(array $change, array $wanted): void
    {
        $own = $this->library()[self::ONE];
        $owed = $this->written([self::ONE => 'S01E01.mkv'], RenamedFilePlace::Named, isLate: true);
        $this->sonarr->scan(['S01E01.mkv', self::TWO, self::THREE]);
        $this->sonarr->change('S01E01.mkv', $change);

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());
        self::assertEquals($wanted + $own, $this->sonarr->record('S01E01.mkv'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function changes(): iterable
    {
        yield 'nothing was changed' => [[], []];
        yield 'the quality' => [['quality' => ['quality' => Sonarr::BLURAY, 'revision' => ['version' => 1]]], ['quality' => 'Bluray-1080p']];
        yield 'the quality to one with the source that Sonarr assumes' => [['quality' => ['quality' => Sonarr::SDTV, 'revision' => ['version' => 1]]], ['quality' => 'SDTV']];
        yield 'the languages' => [['languages' => [['id' => 8, 'name' => 'Japanese']]], ['language' => 'Japanese']];
        yield 'the group' => [['releaseGroup' => 'NEW'], ['group' => 'NEW']];
    }

    public function testARecordThatAPersonChangedAtATradedNameIsNotWrittenOver(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE], RenamedFilePlace::Held, isLate: true);
        $this->sonarr->change(self::TWO, ['releaseGroup' => 'A person\'s']);

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());
        self::assertSame(['A person\'s', [102]], [$this->sonarr->record(self::TWO)['group'], $this->sonarr->record(self::TWO)['on']]);
    }

    public function testAnEpisodeAPersonGaveTheFileWhileItsRecordWaitedStays(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => 'S01E01.mkv'], RenamedFilePlace::Held, isLate: true);
        $this->sonarr->scan(['S01E01.mkv', self::TWO, self::THREE]);
        $this->sonarr->on[104] = $this->sonarr->on[101];
        $this->sonarr->on[101] = 0;

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());
        self::assertSame([104], $this->sonarr->record('S01E01.mkv')['on']);
    }

    /** Sonarr was away before the rename, so what Tabularr last read stands in for a record that is gone since. */
    public function testAFileWhoseRecordCouldNotBeReadGetsWhatTabularrLastReadOfIt(): void
    {
        $this->library();
        $known = ['id' => $this->sonarr->idOf(self::ONE), 'release_group' => 'ONE', 'edition' => '', 'quality' => 'WEBDL-1080p', 'languages' => ['German']];
        $owed = [$this->owed(self::ONE, 'S01E01.mkv', RenamedFilePlace::Held, known: $known)];
        $this->sonarr->scan(['S01E01.mkv', self::TWO, self::THREE]);
        $this->sonarr->dropped = [];

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());
        self::assertEquals(['on' => [101], 'quality' => 'WEBDL-1080p', 'version' => 1, 'language' => 'German', 'group' => 'ONE'], $this->sonarr->record('S01E01.mkv'));
    }

    /** The history of Sonarr holds the whole record that its library scan dropped, so nothing Tabularr never read is lost. */
    public function testARecordDroppedBeforeItCouldBeReadComesBackFromTheHistory(): void
    {
        $own = $this->library()[self::ONE];
        $this->sonarr->change(self::ONE, ['quality' => ['quality' => Sonarr::WEBDL, 'revision' => ['version' => 2, 'real' => 0, 'isRepack' => true]], 'indexerFlags' => 1]);
        $this->sonarr->on[104] = $this->sonarr->on[101];
        $known = ['id' => $this->sonarr->idOf(self::ONE), 'release_group' => 'OLD', 'edition' => '', 'quality' => 'SDTV', 'languages' => []];
        $owed = [$this->owed(self::ONE, 'S01E01.mkv', RenamedFilePlace::Held, known: $known)];
        $this->sonarr->scan(['S01E01.mkv', self::TWO, self::THREE]);
        // An older record of the same path counts no more.
        array_unshift($this->sonarr->dropped, ['episodeId' => 103, 'date' => '2020-01-01T00:00:00Z', 'data' => ['releaseGroup' => 'ANCIENT']] + $this->sonarr->dropped[0]);

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());
        self::assertEquals(['on' => [101, 104], 'quality' => 'WEBDL-1080p', 'version' => 2] + $own, $this->sonarr->record('S01E01.mkv'));
        self::assertSame(1, $this->sonarr->files[$this->sonarr->idOf('S01E01.mkv')]['indexerFlags']);
    }

    /** Sonarr still has the record under its number when no library scan has run since. */
    public function testAFileWhoseRecordCouldNotBeReadGetsItOnceSonarrAnswersAgain(): void
    {
        $own = $this->library()[self::TWO];
        $known = ['id' => $this->sonarr->idOf(self::TWO), 'release_group' => 'OLD', 'edition' => '', 'quality' => 'SDTV', 'languages' => []];

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, [$this->owed(self::TWO, 'S01E02.mkv', RenamedFilePlace::Held, known: $known)])->isSuccess());
        self::assertEquals($own, $this->sonarr->record('S01E02.mkv'));
    }

    public function testASonarrThatIsAwaySaysSo(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => 'S01E01.mkv'], RenamedFilePlace::Held);
        $this->sonarr->isUp = false;

        self::assertTrue($this->records()->read(Sonarr::FOLDER)->isFailure());
        $back = $this->records()->putBack(Sonarr::FOLDER, $owed);
        self::assertTrue($back->isFailure());
        self::assertSame('Lab Sonarr did not answer', $back->getMessage());
    }

    public function testATitleNoSonarrHoldsHasNothingToGiveBack(): void
    {
        $records = $this->records(resolves: false);

        self::assertTrue($records->read(Sonarr::FOLDER)->isNoOp());
        self::assertTrue($records->putBack(Sonarr::FOLDER, [$this->owed('a.mkv', 'b.mkv', RenamedFilePlace::Held)])->isSuccess());
        self::assertSame([], $this->sonarr->asked);
    }

    /** The files beside a video wait in a hidden folder while the command runs, because Sonarr would delete them. */
    public function testTheFilesBesideTheVideosArePutAsideForAnImport(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE], RenamedFilePlace::Held);
        $trades = $this->createMock(NameTrades::class);
        $trades->expects(self::once())->method('hold')->with(self::callback(static function (array $paths): bool {
            sort($paths);

            return $paths === [Sonarr::FOLDER . '/' . self::ONE, Sonarr::FOLDER . '/' . self::TWO];
        }))->willReturn(Result::databaseFailure('they could not be written down'));
        $this->sonarr->asked = [];

        $back = $this->records(trades: $trades)->putBack(Sonarr::FOLDER, $owed);
        self::assertTrue($back->isFailure());
        self::assertSame('the subtitles and other files beside the videos could not be put aside for it', $back->getMessage());
        self::assertNotContains('POST /command ManualImport', $this->sonarr->asked);
    }

    /**
     * Every answer the records wait on leaves them to wait, with the reason, and writes nothing, so the next try
     * starts from the same records: a history that is not answered for a record Tabularr could not read before the
     * rename, a file name Sonarr does not read, a read after the Manual Import, a Manual Import that did not put the
     * files on their episodes, and a write that is not answered.
     *
     * @param \Closure(Sonarr): void $fault
     */
    #[DataProvider('faults')]
    public function testASonarrThatFailsPartWayLeavesTheRecordsWaiting(\Closure $fault, string $rename, string $why): void
    {
        $this->library();
        if ($rename === 'trade') {
            $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE], RenamedFilePlace::Held);
        } elseif ($rename === 'unnumbered') {
            $owed = $this->written([self::ONE => 'Holiday.mkv'], RenamedFilePlace::Named);
        } else {
            $known = ['id' => $this->sonarr->idOf(self::ONE), 'release_group' => 'ONE', 'edition' => '', 'quality' => 'WEBDL-1080p', 'languages' => ['German']];
            $owed = [$this->owed(self::ONE, 'S01E01.mkv', RenamedFilePlace::Named, known: $known)];
            $this->sonarr->scan(['S01E01.mkv', self::TWO, self::THREE]);
        }
        $fault($this->sonarr);

        $back = $this->records()->putBack(Sonarr::FOLDER, $owed);

        self::assertTrue($back->isFailure());
        self::assertSame($why, $back->getMessage());
        self::assertNotContains('PUT /episodefile/bulk', $this->sonarr->asked);
    }

    /** @return iterable<string, array{\Closure(Sonarr): void, string, string}> */
    public static function faults(): iterable
    {
        yield 'the history of a record nobody could read' => [static function (Sonarr $sonarr): void {
            $sonarr->refused = ['GET /history/series'];
        }, 'unread', 'Lab Sonarr did not answer'];
        yield 'a file name it does not read' => [static function (Sonarr $sonarr): void {
            $sonarr->refused = ['GET /parse'];
        }, 'unnumbered', 'Lab Sonarr did not answer'];
        yield 'the read after the Manual Import' => [static function (Sonarr $sonarr): void {
            $sonarr->goesAwayAfterImport = true;
        }, 'trade', 'Lab Sonarr did not answer'];
        yield 'a Manual Import that leaves the files on no episode' => [static function (Sonarr $sonarr): void {
            $sonarr->takesEpisodes = false;
        }, 'trade', 'Lab Sonarr did not take the details of ' . self::TWO];
    }

    public function testAWriteSonarrDoesNotAnswerLeavesTheRecordsWaiting(): void
    {
        $this->library();
        $owed = $this->written([self::ONE => 'S01E01.mkv'], RenamedFilePlace::Named);
        $this->sonarr->scan(['S01E01.mkv', self::TWO, self::THREE]);
        $this->sonarr->refused = ['PUT /episodefile/bulk'];

        $back = $this->records()->putBack(Sonarr::FOLDER, $owed);

        self::assertTrue($back->isFailure());
        self::assertSame('Lab Sonarr did not answer', $back->getMessage());
        self::assertSame('', $this->sonarr->record('S01E01.mkv')['group'], 'the record waits as the scan left it');
    }

    /** A connection the run holds as not answering is asked nothing more, and the records wait with the run's reason. */
    #[DataProvider('heldDown')]
    public function testAConnectionTheRunHoldsDownIsAskedNothing(string $reason, string $why): void
    {
        $this->library();
        $owed = $this->written([self::ONE => 'S01E01.mkv'], RenamedFilePlace::Named);
        $watch = self::createStub(ConnectionRunWatch::class);
        $watch->method('mayAsk')->willReturn(false);
        $watch->method('briefly')->willReturn($reason);
        $this->sonarr->asked = [];

        $back = $this->records(watch: $watch)->putBack(Sonarr::FOLDER, $owed);

        self::assertTrue($back->isFailure());
        self::assertSame($why, $back->getMessage());
        self::assertSame([], $this->sonarr->asked);
    }

    /** @return iterable<string, array{string, string}> */
    public static function heldDown(): iterable
    {
        yield 'with its reason' => ['Lab Sonarr answered 503 three times in a row.', 'Lab Sonarr answered 503 three times in a row'];
        yield 'without a reason' => ['', 'Lab Sonarr did not answer'];
    }

    /** A folder that no Sonarr, Radarr, or Lidarr connection holds has no records, and nothing is asked. */
    public function testAFolderNoConnectionHoldsHasNoRecords(): void
    {
        $records = $this->records(isHeld: false);

        self::assertTrue($records->read(Sonarr::FOLDER)->isNoOp());
        self::assertTrue($records->putBack(Sonarr::FOLDER, [$this->owed(self::ONE, 'S01E01.mkv', RenamedFilePlace::Held)])->isSuccess());
        self::assertSame([], $this->sonarr->asked);
    }

    /** A Manual Import names each file by Sonarr's own path, so one that two path mappings name is not imported. */
    public function testAFileThatTwoPathMappingsNameIsNotImported(): void
    {
        $this->library();
        $mappings = [['remote' => '/tv', 'local' => '/media'], ['remote' => '/shows', 'local' => '/media']];
        $owed = $this->written([self::ONE => self::TWO, self::TWO => self::ONE], RenamedFilePlace::Held);

        $back = $this->records(mappings: $mappings)->putBack(Sonarr::FOLDER, $owed);

        self::assertTrue($back->isFailure());
        self::assertSame('more than one path mapping of Lab Sonarr names the folder of ' . self::TWO, $back->getMessage());
        self::assertNotContains('POST /command ManualImport', $this->sonarr->asked);
    }

    /**
     * Join Video Parts installs the joined file under a name of its own and moves the parts away, and the joined file
     * gets the record of the part Sonarr listed, whichever part that was, after Sonarr's library scan made a record
     * of its own for the joined file.
     */
    #[DataProvider('listedParts')]
    public function testAJoinedFileGetsTheRecordOfThePartSonarrListed(int $listed): void
    {
        $part = 'Show - S01E01 - part' . $listed . '.mkv';
        $this->sonarr->has($part, [101], ['releaseGroup' => 'PART' . $listed]);
        $before = $this->sonarr->record($part);
        $records = $this->records()->read(Sonarr::FOLDER)->getValue();
        $owed = [new OwedFileRecord(1, Sonarr::FOLDER, Sonarr::FOLDER . '/' . $part, Sonarr::FOLDER . '/Show - S01E01.mkv', RenamedFilePlace::Held, 5, 7, ['size' => 1, 'mtime' => 1, 'inode' => 1], $records->at(Sonarr::FOLDER . '/' . $part), null, null, ProcessIdentity::current())];
        $this->sonarr->scan(['Show - S01E01.mkv']);

        self::assertTrue($this->records()->putBack(Sonarr::FOLDER, $owed)->isSuccess());

        self::assertEquals($before, $this->sonarr->record('Show - S01E01.mkv'));
    }

    /** @return iterable<string, array{int}> */
    public static function listedParts(): iterable
    {
        yield 'the first part' => [1];
        yield 'the middle part' => [2];
        yield 'the last part' => [3];
    }

    /** @return array<string, array<string, mixed>> Three files with details of their own, by name. */
    private function library(): array
    {
        $names = [1 => 'English', 4 => 'German', 8 => 'Japanese'];
        $of = static fn(array $quality, int $version, int $language, string $group): array => [
            'quality'      => ['quality' => $quality, 'revision' => ['version' => $version, 'real' => 0, 'isRepack' => false]],
            'languages'    => [['id' => $language, 'name' => $names[$language] ?? '']],
            'releaseGroup' => $group,
        ];
        $this->sonarr->has(self::ONE, [101], $of(Sonarr::WEBDL, 1, 4, 'ONE'));
        $this->sonarr->has(self::TWO, [102], $of(Sonarr::BLURAY, 2, 8, 'TWO'));
        $this->sonarr->has(self::THREE, [103], $of(Sonarr::WEBDL, 3, 1, 'THR'));

        return [self::ONE => $this->sonarr->record(self::ONE), self::TWO => $this->sonarr->record(self::TWO), self::THREE => $this->sonarr->record(self::THREE)];
    }

    /**
     * @param array<string, string> $moves
     * @return non-empty-list<OwedFileRecord>
     */
    private function written(array $moves, RenamedFilePlace $place, bool $isLate = false): array
    {
        $records = $this->records()->read(Sonarr::FOLDER)->getValue();
        $owed = [];
        foreach ($moves as $old => $new) {
            $owed[] = $this->owed($old, $new, $place, $records->at(Sonarr::FOLDER . '/' . $old), $records->at(Sonarr::FOLDER . '/' . $new), $isLate);
        }

        return $owed === [] ? self::fail('A rename moves a file.') : $owed;
    }

    /** @param array{id: int, release_group: string, edition: string, quality: string, languages: list<string>}|null $known */
    private function owed(string $old, string $new, RenamedFilePlace $place, ?ManagedFileRecord $own = null, ?ManagedFileRecord $former = null, bool $isLate = false, ?array $known = null): OwedFileRecord
    {
        return new OwedFileRecord(1, Sonarr::FOLDER, Sonarr::FOLDER . '/' . $old, Sonarr::FOLDER . '/' . $new, $place, $known === null ? 5 : 0, $known === null ? 7 : 0, ['size' => 1, 'mtime' => 1, 'inode' => 1], $own, $known, $former, ProcessIdentity::current(), new OwedRenameNote(tries: $isLate ? 1 : 0));
    }

    /**
     * Keeping the records leaves the series for the library scan, and giving them back reads it again, because it
     * comes after that scan, and leaves the new answer for the read of the title into the library.
     */
    public function testGivingTheRecordsBackReadsTheSeriesAgainAndLeavesItForTheReadAfter(): void
    {
        $this->library();
        $reads = new ServarrRunTitleReads();
        $reads->open();
        $asked = 0;
        $records = $this->records(reads: $reads, asked: $asked);
        $context = $this->context();

        $owed = [$this->owed(self::ONE, 'Show - S01E01 v2.mkv', RenamedFilePlace::Named, $records->read(Sonarr::FOLDER)->getValue()->at(Sonarr::FOLDER . '/' . self::ONE))];
        self::assertSame(['id' => 7, 'title' => 'Show', 'read' => 1], $reads->recall($context, Sonarr::FOLDER), 'the library scan takes the read of the records');
        $this->sonarr->scan(['Show - S01E01 v2.mkv', self::TWO, self::THREE]);
        self::assertTrue($records->putBack(Sonarr::FOLDER, $owed)->isSuccess());

        self::assertSame(['id' => 7, 'title' => 'Show', 'read' => 2], $reads->recall($context, Sonarr::FOLDER), 'the read after the scan takes the read of the put back');
        self::assertSame(2, $asked);
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, Sonarr::FOLDER, 'http://sonarr', 'key', 5, 'Lab Sonarr', connectionKey: 'sonarr');
    }

    /** @param list<array{remote: string, local: string}> $mappings */
    private function records(bool $resolves = true, ?NameTrades $trades = null, ?ServarrRunTitleReads $reads = null, int &$asked = 0, array $mappings = [], ?ConnectionRunWatch $watch = null, bool $isHeld = true): ServarrFileRecords
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $failures = new ServarrFetchFailureTracker();
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($isHeld ? new ServarrContext($meta, Sonarr::FOLDER, 'http://sonarr', 'key', 5, 'Lab Sonarr', $mappings, connectionKey: 'sonarr') : null);
        $titles = self::createStub(ServarrTitleResolver::class);
        $titles->method('resolve')->willReturnCallback(function (ServarrContext $context, string $titlePath) use ($resolves, $reads, &$asked): Result {
            // The resolver gives back what the run already read of the title, as ServarrTitleResolver does.
            $kept = $reads?->recall($context, $titlePath);
            if ($kept !== null) {
                return Result::successWithArray($kept);
            }
            $asked++;

            return match (true) {
                !$resolves           => Result::noOp('no series there'),
                !$this->sonarr->isUp => Result::dependencyFailure('away'),
                default              => Result::successWithArray(['id' => 7, 'title' => 'Show'] + ($reads === null ? [] : ['read' => $asked])),
            };
        });
        $commands = self::createStub(ServarrCommandProcessor::class);
        $commands->method('manualImportAndWait')->willReturnCallback(function (ServarrContext $context, int $id, array $files): Result {
            $this->sonarr->import($files);

            return Result::success();
        });
        if ($trades === null) {
            $trades = self::createStub(NameTrades::class);
            $trades->method('hold')->willReturn(Result::success());
        }
        $client = new ServarrFileRecordClient($logger, $this->sonarr, $failures);
        $lists = new ServarrFileRecordLists(
            new ServarrQualityDefinitionClient($logger, $this->sonarr, $failures),
            new ServarrLanguageClient($logger, $this->sonarr, $failures),
            new ServarrLanguageMapper(new LanguageUtils()),
            $handler,
        );

        return new ServarrFileRecords(
            $contexts,
            $titles,
            self::createStub(MediaManagerSatelliteRepository::class),
            $client,
            new FileRecordPlanner(new ServarrNameReader($client), $lists),
            self::createStub(LidarrAlbumClient::class),
            $commands,
            self::createStub(ServarrFilesClient::class),
            $trades,
            $handler,
            $logger,
            $watch,
            runReads: $reads,
        );
    }
}
