<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\FileRecords;

use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\NameTradeMember;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\MediaManagerFileRecordPorts;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RecordBeforeRename;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\FileRecords\RenamedFileRecordJournal;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\Models\MediaManagerFileRecord;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\FakeFileRecords;
use Tests\Support\MediaManager\OwedFileRecordsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** What Sonarr, Radarr, or Lidarr records for a file is written down before its rename and given back after it. */
final class KeptFileRecordsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The process number the tests take for one that ended. */
    private const int GONE = 99;

    private string $library;
    private string $title;
    private OwedFileRecordsFactory $owed;
    private FakeFileRecords $manager;
    private MediaManagerSatelliteRepository $satellites;

    #[\Override]
    protected function setUp(): void
    {
        $this->library = PathNormalizer::normalize($this->createTemporaryDirectory('kept-records'));
        $this->title = $this->library . '/Show';
        mkdir($this->title);
        $this->owed = new OwedFileRecordsFactory();
        $this->manager = new FakeFileRecords();
        $this->satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $this->satellites->method('findMediaFileIdByPath')->willReturn(Result::successWithInt(0));
    }

    public function testARenamedFileGetsItsRecordBackOnceItsTitleIsScanned(): void
    {
        $old = $this->file('E01.mkv', 1);
        $records = $this->records();
        $records->beginRun();

        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isSuccess());

        self::assertSame([], $this->manager->putBack, 'nothing is given back before the file has its name');
        self::assertSame(1, $this->owed->count(), 'it is in the database before the file is renamed');
        rename($old, $this->title . '/One.mkv');
        self::assertTrue($records->waitsFor($this->title));
        self::assertNull($records->settle($this->title));
        self::assertSame([[1, $old, $this->title . '/One.mkv', RenamedFilePlace::Named]], $this->given(0));
        self::assertSame(0, $this->owed->count());
        self::assertFalse($records->waitsFor($this->title));
        $records->endRun();
        self::assertCount(1, $this->manager->putBack, 'the end of the run gives back only what is left');
    }

    /**
     * The run is told each title whose records it wrote down, once they are written, because Finish Stopped
     * Renames asks the media manager to rescan that title before it gives them back.
     */
    public function testTheRunIsToldOfEachTitleWhoseRecordsAreWrittenDown(): void
    {
        $old = $this->file('E01.mkv', 1);
        $notifier = $this->createMock(\App\MediaServer\Notify\MediaServerNotifier::class);
        $notifier->expects(self::once())->method('recordsKept')->with($this->title)->willReturnCallback(function (): void {
            self::assertSame(1, $this->owed->count(), 'the records are written down first');
        });
        $records = $this->records(notifier: $notifier);
        $records->beginRun();

        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isSuccess());
    }

    /**
     * A task that installs its output at another path, as Convert to MKV installs an MP4 as an MKV, leaves the media
     * manager a record at the old path and a new file at the new one, so the record is written down by the new
     * file and given back to it once the title is scanned.
     */
    public function testAFileATaskInstalledAtAnotherPathGetsTheRecordOfTheFileItReplaced(): void
    {
        $old = $this->file('E01.mp4', 1);
        $new = $this->title . '/E01.mkv';
        $records = $this->records();
        $records->beginRun();
        unlink($old);
        file_put_contents($new, 'the converted file');

        self::assertTrue($records->keepReplaced($old, $new)->isSuccess());

        self::assertTrue($records->waitsFor($this->title));
        self::assertNull($records->settle($this->title));
        self::assertSame([[1, $old, $new, RenamedFilePlace::Held]], $this->given(0));
        self::assertFalse($this->manager->putBack[0][1][0]->isChanged, 'the converted file is the one written down, not a file that came after it');
        self::assertSame(0, $this->owed->count());
    }

    /**
     * Join Video Parts replaces every part with the joined file, and Sonarr and Radarr list at most one of them, so
     * the joined file gets the record of whichever part they list, the first, a middle, or the last one, also when
     * the joined file takes the first part's own path.
     */
    #[DataProvider('listedParts')]
    public function testAJoinedFileGetsTheRecordOfThePartTheMediaManagerLists(int $listed, bool $atTheFirstPartsPath): void
    {
        $parts = [];
        foreach ([1, 2, 3] as $part) {
            $parts[] = $this->file('E01 - part' . $part . '.mkv', $part === $listed ? 7 : 0);
        }
        $joined = $atTheFirstPartsPath ? $parts[0] : $this->title . '/E01.mkv';
        $records = $this->records();
        $records->beginRun();
        array_map(unlink(...), $parts);
        file_put_contents($joined, 'the joined file');

        self::assertTrue($records->keepReplaced($parts[0], $joined, [$parts[1], $parts[2]])->isSuccess());

        self::assertNull($records->settle($this->title));
        self::assertSame([[7, $parts[$listed - 1], $joined, RenamedFilePlace::Held]], $this->given(0));
    }

    /**
     * Sonarr keeps the record of a part it took off its episode, as when a person imported a later part
     * for the episode, so the joined file gets the record of the part Sonarr shows on the episode, the
     * one the person set, and not the first part Sonarr holds any record of.
     */
    #[DataProvider('laterListedParts')]
    public function testAJoinedFileGetsTheRecordOfThePartOnTheEpisodeOverAPartOnNone(int $listed): void
    {
        $parts = [];
        foreach ([1, 2, 3] as $part) {
            $parts[] = $this->file('E01 - part' . $part . '.mkv', match ($part) {
                1       => 5,
                $listed => 7,
                default => 0,
            });
        }
        $this->manager->onNothing = [5];
        $joined = $this->title . '/E01.mkv';
        $records = $this->records();
        $records->beginRun();
        array_map(unlink(...), $parts);
        file_put_contents($joined, 'the joined file');

        self::assertTrue($records->keepReplaced($parts[0], $joined, [$parts[1], $parts[2]])->isSuccess());

        self::assertNull($records->settle($this->title));
        self::assertSame([[7, $parts[$listed - 1], $joined, RenamedFilePlace::Held]], $this->given(0));
    }

    /** @return iterable<string, array{int}> */
    public static function laterListedParts(): iterable
    {
        yield 'the middle part' => [2];
        yield 'the last part' => [3];
    }

    /** @return iterable<string, array{int, bool}> */
    public static function listedParts(): iterable
    {
        foreach (['the first' => 1, 'a middle' => 2, 'the last' => 3] as $name => $part) {
            yield $name . ' part, joined at a new path' => [$part, false];
            if ($part > 1) {
                yield $name . ' part, joined at the first part\'s path' => [$part, true];
            }
        }
    }

    /** A file a task replaced at its own path keeps its record there, so nothing is written down. */
    public function testAFileReplacedAtItsOwnPathNeedsNothingWrittenDown(): void
    {
        $old = $this->file('E01.mkv', 1);
        $records = $this->records();
        $records->beginRun();

        self::assertTrue($records->keepReplaced($old, $old)->isNoOp());
        self::assertSame(0, $this->owed->count());
    }

    /**
     * A run keeps, with itself, what each file's record was before the rename and after it, and Undo Rename of
     * that run hands the media manager the earlier record of each file it renames back.
     */
    public function testAnUndoGetsTheRecordEachFileHadBeforeTheRunItUndoes(): void
    {
        $journal = new class implements RenamedFileRecordJournal {
            /** @var array<int, array<string, RecordBeforeRename>> */
            public array $kept = [];

            public function keep(int $jobId, string $path, RecordBeforeRename $record): void
            {
                $this->kept[$jobId][$path] = $record;
            }

            public function of(int $jobId, string $path): ?RecordBeforeRename
            {
                return $this->kept[$jobId][$path] ?? null;
            }
        };
        $old = $this->file('E01.mkv', 1);
        $new = $this->title . '/One.mkv';
        $this->owed->process->beginRun(41, true);
        $records = $this->records(journal: $journal);
        $records->beginRun();
        self::assertTrue($records->keep([$old => $new], RenamedFilePlace::Named)->isSuccess());
        rename($old, $new);
        self::assertNull($records->settle($this->title));
        $records->endRun();
        self::assertSame(['G1'], array_values(array_map(static fn(RecordBeforeRename $record): string => $record->before->releaseGroup, $journal->kept[41])));
        self::assertSame('given', $journal->kept[41][$new]->after->releaseGroup);

        $this->owed->process->beginRun(42, true);
        $this->manager->records = [$new => 1];
        $records->beginRun();
        self::assertTrue($records->keep([$new => $old], RenamedFilePlace::Named, undoes: 41)->isSuccess());
        rename($new, $old);
        self::assertNull($records->settle($this->title));

        self::assertSame('G1', $this->manager->putBack[1][1][0]->undoes?->before->releaseGroup);
        self::assertSame('given', $this->manager->putBack[1][1][0]->undoes->after->releaseGroup);
    }

    public function testTheRecordsOfATitleAreReadOnceForAllItsFiles(): void
    {
        $records = $this->records();
        $records->beginRun();
        $files = array_map(fn(int $number): string => $this->file('E0' . $number . '.mkv', $number), [1 => 1, 2, 3, 4]);
        foreach ($files as $number => $old) {
            self::assertTrue($records->keep([$old => $this->title . '/N' . $number . '.mkv'], RenamedFilePlace::Named)->isSuccess());
            rename($old, $this->title . '/N' . $number . '.mkv');
        }
        $records->endRun();

        self::assertSame([$this->title], $this->manager->reads);
        self::assertCount(1, $this->manager->putBack);
        self::assertCount(4, $this->manager->putBack[0][1]);
        self::assertSame(0, $this->owed->count());
    }

    /**
     * A batch writes the records of its files down together before the first of them moves, with one sync,
     * so each file's own step finds its record written and writes it again only for another new path, as a
     * file that got another name at its new folder has.
     */
    public function testARecordABatchWroteDownAheadIsNotWrittenAgainForItsFile(): void
    {
        $files = array_map(fn(int $number): string => $this->file('E0' . $number . '.mkv', $number), [1 => 1, 2, 3]);
        $moves = [];
        foreach ($files as $number => $old) {
            $moves[$old] = $this->title . '/N' . $number . '.mkv';
        }
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep($moves, RenamedFilePlace::Held)->isSuccess());
        $ahead = $this->rows();
        self::assertCount(3, $ahead);

        self::assertTrue($records->keep([$files[1] => $this->title . '/N1.mkv'], RenamedFilePlace::Held)->isSuccess());
        self::assertSame($ahead, $this->rows(), 'the record of the first file is not written again');
        self::assertTrue($records->keep([$files[2] => $this->title . '/N2 (1).mkv'], RenamedFilePlace::Held)->isSuccess());
        self::assertContains($this->title . '/N2 (1).mkv', $this->rows(), 'the second file is written down at the path it gets');
        self::assertNotContains($this->title . '/N2.mkv', $this->rows());
        $records->endRun();

        $records->beginRun();
        self::assertTrue($records->keep([$files[3] => $this->title . '/N3.mkv'], RenamedFilePlace::Held)->isSuccess());
        self::assertContains($this->title . '/N3.mkv', $this->rows(), 'a later run writes its own');
    }

    /** @return array<int, string> The new path of each written record, by its row. */
    private function rows(): array
    {
        $rows = [];
        $found = $this->owed->db->query('SELECT id, subject_path FROM scan_owed_work_items ORDER BY id');
        while ($found !== false && ($row = $found->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['id'] ?? null)] = RowCast::string($row['subject_path'] ?? null);
        }

        return $rows;
    }

    public function testFilesThatTradeNamesEachKeepTheRecordTheyHadBeforeAndTheOneThatWasAtTheirNewPath(): void
    {
        $one = $this->file('E01.mkv', 1);
        $two = $this->file('E02.mkv', 2);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$one => $two, $two => $one], RenamedFilePlace::Held)->isSuccess());
        $this->swap($one, $two);
        $records->landed([$one => $two, $two => $one]);
        $records->endRun();

        self::assertSame([[1, $one, $two, RenamedFilePlace::Held], [2, $two, $one, RenamedFilePlace::Held]], $this->given(0));
        self::assertSame([2, 1], array_map(static fn(OwedFileRecord $file): ?int => $file->former?->id, $this->manager->putBack[0][1]));
    }

    public function testAFileWithoutARecordAndATitleOfNoMediaManagerNeedNothing(): void
    {
        $unknown = $this->file('E01.mkv');
        mkdir($this->library . '/Other');
        $elsewhere = $this->library . '/Other/E01.mkv';
        file_put_contents($elsewhere, 'x');

        self::assertTrue($this->records()->keep([$unknown => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isSuccess());
        self::assertTrue($this->records(manager: false)->keep([$elsewhere => $this->library . '/Other/One.mkv'], RenamedFilePlace::Named)->isSuccess());
        self::assertSame(0, $this->owed->count());
    }

    /** The file is not renamed then, because its library scan would lose the record for good. */
    public function testAFailureToWriteTheRecordDownIsToldToTheCaller(): void
    {
        $old = $this->file('E01.mkv', 1);
        self::assertTrue($this->owed->db->exec('DROP TABLE scan_owed_work_items'));

        self::assertTrue($this->records()->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isFailure());
    }

    /** What Tabularr last read of the record stands in for it, because the media manager can still have it later. */
    public function testAMediaManagerThatDoesNotAnswerBeforeTheRenameIsAskedAgainAfterIt(): void
    {
        $old = $this->file('E01.mkv', 1);
        $this->satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $this->satellites->method('findMediaFileIdByPath')->willReturn(Result::successWithInt(31));
        $this->satellites->method('findFileByMediaFileId')->willReturn(self::listed());
        $this->manager->silent = 'Lab Sonarr did not answer';
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isSuccess());
        rename($old, $this->title . '/One.mkv');
        $records->endRun();

        $left = $this->left();
        self::assertSame(['Lab Sonarr did not answer', 1, 0], [$left->note->why, $left->note->tries, $left->writer->pid]);
        self::assertNull($left->own);
        self::assertSame(['id' => 812, 'release_group' => 'GRP', 'edition' => 'Extended', 'quality' => 'WEBDL-1080p', 'languages' => ['German']], $left->known);

        $this->manager->silent = '';
        self::assertNull($this->records()->settle($this->title), 'a later attempt of another process finishes it');
        self::assertSame(0, $this->owed->count());
    }

    /** The rename that runs goes on, and Finish Stopped Renames gives back what it could not. */
    public function testWhatCannotBeGivenBackIsLeftWithItsReasonAndNotAskedAgainAtTheEndOfTheRun(): void
    {
        $old = $this->file('E01.mkv', 1);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isSuccess());
        rename($old, $this->title . '/One.mkv');
        $this->manager->silent = 'Lab Sonarr did not answer';
        self::assertSame('Lab Sonarr did not answer', $records->settle($this->title));
        $records->endRun();

        self::assertCount(1, $this->manager->putBack);
        $left = $this->left();
        self::assertSame(['Lab Sonarr did not answer', 1], [$left->note->why, $left->note->tries]);
        self::assertFalse($left->note->isDue(time()));
        self::assertTrue($records->isLeft($left));
        self::assertSame(1, $left->own?->id);
    }

    public function testARowOfARunThatIsStillAtWorkIsNotGivenBackByAnother(): void
    {
        $old = $this->file('E01.mkv', 1);
        self::assertTrue($this->records()->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named)->isSuccess());
        rename($old, $this->title . '/One.mkv');
        $row = $this->left();
        self::assertTrue($this->owed->repository->rows->takeOver($row->id, $row->writer, new ProcessIdentity(1, 'live'))->getValue());

        self::assertNull($this->records()->settle($this->title));
        self::assertSame([], $this->manager->putBack);
        self::assertSame(1, $this->owed->count());
        self::assertFalse($this->records()->isLeft($this->left()));

        self::assertTrue($this->owed->repository->rows->takeOver($row->id, new ProcessIdentity(1, 'live'), new ProcessIdentity(self::GONE, ''))->getValue());
        self::assertNull($this->records()->settle($this->title));
        self::assertCount(1, $this->manager->putBack, 'the run that wrote it has ended');
    }

    public function testAFileRenamedTwiceInARunKeepsTheRecordItHadFirst(): void
    {
        $old = $this->file('E01.mkv', 1);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Held)->isSuccess());
        rename($old, $this->title . '/One.mkv');
        self::assertTrue($records->keep([$this->title . '/One.mkv' => $this->title . '/Two.mkv'], RenamedFilePlace::Named)->isSuccess());
        rename($this->title . '/One.mkv', $this->title . '/Two.mkv');
        $records->endRun();

        self::assertSame([[1, $this->title . '/One.mkv', $this->title . '/Two.mkv', RenamedFilePlace::Named]], $this->given(0));
        self::assertSame(0, $this->owed->count());
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function ends(): iterable
    {
        yield 'it kept its old name' => ['kept', false, false];
        yield 'another file is at its new path and it is nowhere' => ['changed', true, true];
        yield 'it is at neither path' => ['away', false, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ends')]
    public function testARecordIsGivenBackOnlyToTheFileAtTheNewPath(string $end, bool $isGiven, bool $isChanged): void
    {
        $old = $this->file('E01.mkv', 1);
        $new = $this->title . '/One.mkv';
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$old => $new], RenamedFilePlace::Named)->isSuccess());
        if ($end !== 'kept') {
            rename($old, $this->library . '/away.mkv');
        }
        if ($end === 'changed') {
            file_put_contents($new, 'a file that a task wrote anew');
        }
        $records->endRun();

        self::assertSame($isGiven, $this->manager->putBack !== []);
        if ($isGiven) {
            self::assertSame($isChanged, $this->manager->putBack[0][1][0]->isChanged);
        }
        self::assertSame(0, $this->owed->count());
    }

    public function testTheRecordsOfAnUnfinishedTradeWaitForItsFiles(): void
    {
        $one = $this->file('E01.mkv', 1);
        $two = $this->file('E02.mkv', 2);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$one => $two, $two => $one], RenamedFilePlace::Held)->isSuccess());
        $trade = $this->owed->trades->repository->write([new NameTradeMember($one, $two, true), new NameTradeMember($two, $one, true)], ProcessIdentity::current(), 1)->getValue();
        mkdir($this->title . '/.0a1b2c3d.trading-names');
        rename($one, $this->title . '/.0a1b2c3d.trading-names/E01.mkv');
        rename($two, $this->title . '/.0a1b2c3d.trading-names/E02.mkv');
        $records->endRun();

        self::assertSame([], $this->manager->putBack);
        self::assertSame(2, $this->owed->count());
        self::assertSame('a file of the rename still waits for its name', $this->left()->note->why);

        rename($this->title . '/.0a1b2c3d.trading-names/E01.mkv', $two);
        rename($this->title . '/.0a1b2c3d.trading-names/E02.mkv', $one);
        self::assertTrue($this->owed->trades->repository->rows->delete($trade)->isSuccess());
        self::assertNull($this->records()->settle($this->title));
        self::assertCount(2, $this->given(0));
    }

    /** A trade that ended with the old names needs no record given back, and one that ended elsewhere follows its file. */
    public function testWhatIsWrittenDownFollowsWhereATradeLeftItsFiles(): void
    {
        $one = $this->file('E01.mkv', 1);
        $two = $this->file('E02.mkv', 2);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$one => $two, $two => $this->title . '/E03.mkv'], RenamedFilePlace::Held)->isSuccess());
        rename($two, $this->title . '/E02 (2).mkv');
        $records->landed([$one => $one, $two => $this->title . '/E02 (2).mkv']);
        $records->endRun();

        self::assertSame([[2, $two, $this->title . '/E02 (2).mkv', RenamedFilePlace::Held]], $this->given(0));
        self::assertSame(0, $this->owed->count());
    }

    public function testWhatIsWrittenDownFollowsItsTitleFolder(): void
    {
        $old = $this->file('E01.mkv', 1);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Held)->isSuccess());
        rename($old, $this->title . '/One.mkv');
        rename($this->title, $this->library . '/New Show');
        $records->folderMoved($this->title, $this->library . '/New Show');

        self::assertTrue($records->waitsFor($this->library . '/New Show'));
        self::assertNull($records->settle($this->library . '/New Show'));
        self::assertSame($this->library . '/New Show', $this->manager->putBack[0][0]);
        self::assertSame([[1, $this->library . '/New Show/E01.mkv', $this->library . '/New Show/One.mkv', RenamedFilePlace::Held]], $this->given(0));
    }

    /** Lidarr reads every file of an album as new once one is, so each other file keeps its record the same way. */
    public function testEveryFileOfAnAlbumIsWrittenDownWithTheFirstThatIsRenamed(): void
    {
        $this->manager = new FakeFileRecords(changesTogether: true);
        $one = $this->file('01.mp3', 1);
        $this->file('02.mp3', 2);
        $three = $this->file('03.mp3', 3);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$one => $this->title . '/First.mp3'], RenamedFilePlace::Named)->isSuccess());
        rename($one, $this->title . '/First.mp3');
        self::assertSame(3, $this->owed->count());
        self::assertTrue($records->keep([$three => $this->title . '/Third.mp3'], RenamedFilePlace::Named)->isSuccess());
        rename($three, $this->title . '/Third.mp3');
        self::assertSame(3, $this->owed->count(), 'the third file has its row already');
        $records->endRun();

        $given = array_map(static fn(OwedFileRecord $file): string => $file->own?->id . ' ' . basename($file->newPath), $this->manager->putBack[0][1]);
        sort($given);
        self::assertSame(['1 First.mp3', '2 02.mp3', '3 Third.mp3'], $given);
    }

    public function testAFileThatGoesWhereNoMediaManagerHoldsItLeavesNothingWrittenDown(): void
    {
        $old = $this->file('E01.mkv', 1);
        $outside = dirname($this->library) . '/outside-' . basename($this->library) . '.mkv';
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Held)->isSuccess());
        rename($old, $this->title . '/One.mkv');
        self::assertSame(1, $this->owed->count());

        self::assertTrue($records->keep([$this->title . '/One.mkv' => $outside], RenamedFilePlace::Held)->isSuccess());
        self::assertSame(0, $this->owed->count());
    }

    /** @return list<array{int|null, string, string, RenamedFilePlace}> */
    private function given(int $call): array
    {
        return array_map(static fn(OwedFileRecord $file): array => [$file->own?->id, $file->oldPath, $file->newPath, $file->place], $this->manager->putBack[$call][1]);
    }

    private function left(): OwedFileRecord
    {
        $rows = $this->owed->repository->all()->getValue();
        self::assertNotSame([], $rows);

        return $rows[0];
    }

    /** A file of the title, which the media manager has under the record `$id` when it is above 0. */
    private function file(string $name, int $id = 0): string
    {
        $path = $this->title . '/' . $name;
        file_put_contents($path, str_repeat('x', 10 + $id));
        touch($path, 1_700_000_000 + $id);
        if ($id > 0) {
            $this->manager->records[$path] = $id;
        }

        return $path;
    }

    private function swap(string $one, string $two): void
    {
        rename($one, $one . '.tmp');
        rename($two, $one);
        rename($one . '.tmp', $two);
    }

    private static function listed(): MediaManagerFileRecord
    {
        return MediaManagerFileRecord::fromRow(['media_file_id' => 31, 'remote_file_id' => 812, 'release_group' => 'GRP', 'edition' => 'Extended', 'quality_name' => 'WEBDL-1080p', 'languages_json' => '["German"]'])->getValue();
    }

    private function records(bool $manager = true, ?RenamedFileRecordJournal $journal = null, ?\App\MediaServer\Notify\MediaServerNotifier $notifier = null): KeptFileRecords
    {
        $contexts = new class ($manager, $this->library) implements MediaManagerPathContexts {
            public function __construct(private readonly bool $covers, private readonly string $library) {}

            #[\Override]
            public function contextFor(string $titlePath): ?MediaManagerPathContext
            {
                return $this->covers && str_starts_with($titlePath, $this->library) ? new MediaManagerPathContext('sonarr', 'Lab Sonarr', true, 'sonarr') : null;
            }

            #[\Override]
            public function libraryPathsOf(string $type): array
            {
                return [$this->library];
            }
        };
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(fn(string $path): string => preg_match('~^' . preg_quote($this->library, '~') . '/[^/]+~', $path, $found) === 1 ? $found[0] : '');
        $logger = new SpyLogger();

        return new KeptFileRecords(
            $this->owed->repository,
            new MediaManagerFileRecordPorts(['sonarr' => $this->manager]),
            $contexts,
            $titles,
            $this->satellites,
            $this->owed->trades->repository,
            new ResultHandler($logger),
            $logger,
            static fn(ProcessIdentity $writer): ProcessPresence => in_array($writer->pid, [0, self::GONE], true) ? ProcessPresence::Gone : ProcessPresence::Running,
            $journal,
            $notifier,
        );
    }

    public function testEveryRecordedFileOfARenamedSeasonFolderIsWrittenDown(): void
    {
        mkdir($this->title . '/Season 1');
        $one = $this->file('Season 1/E01.mkv', 1);
        $two = $this->file('Season 1/E02.mkv', 2);
        $this->file('Season 1/E02.srt');
        $this->file('Season 10.mkv', 3);
        $records = $this->records();
        $records->beginRun();
        self::assertTrue($records->keepFolder($this->title . '/Season 1', $this->title . '/Season 01')->isSuccess());
        rename($this->title . '/Season 1', $this->title . '/Season 01');
        $records->endRun();

        self::assertSame([[1, $one, $this->title . '/Season 01/E01.mkv', RenamedFilePlace::Held], [2, $two, $this->title . '/Season 01/E02.mkv', RenamedFilePlace::Held]], $this->given(0));
    }

    public function testATitleFolderThatIsRenamedWholeNeedsNoRecordWrittenDown(): void
    {
        $this->file('E01.mkv', 1);

        self::assertTrue($this->records()->keepFolder($this->title, $this->library . '/New Show')->isSuccess());
        self::assertSame([], $this->manager->reads);
    }

    /**
     * A season folder renamed while the media manager does not answer has the files below it found on the disk, and
     * each whose record Tabularr read before is written down with what it read, so the record follows the file.
     */
    public function testEveryFileOfASeasonFolderIsWrittenDownFromTheDiskWhenTheMediaManagerDoesNotAnswer(): void
    {
        mkdir($this->title . '/Season 1/Disc 1', 0o777, true);
        $one = $this->file('Season 1/Disc 1/E01.mkv', 1);
        $extra = $this->file('Season 1/Behind the Scenes.mkv');
        $this->manager->silent = 'Lab Sonarr did not answer';
        $this->satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $this->satellites->method('findMediaFileIdByPath')->willReturnCallback(static fn(string $path): Result => Result::successWithInt($path === $one ? 31 : 0));
        $this->satellites->method('findFileByMediaFileId')->willReturn(self::listed());
        $records = $this->records();
        $records->beginRun();

        self::assertTrue($records->keepFolder($this->title . '/Season 1', $this->title . '/Season 01')->isSuccess());

        $written = array_map(static fn(OwedFileRecord $row): array => [$row->oldPath, $row->newPath], $this->owed->repository->all()->getValue());
        usort($written, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        self::assertSame([[$one, $this->title . '/Season 01/Disc 1/E01.mkv']], $written, 'a file in a folder below is found, and one whose record nobody read either is left out');
        self::assertFileExists($extra);
    }

    /** What the database cannot write down renames no file, and a title whose rows cannot be read says why. */
    public function testADatabaseThatDoesNotAnswerSaysSo(): void
    {
        $old = $this->file('E01.mkv', 1);
        $records = $this->records();
        $records->beginRun();
        $this->owed->db->exec("CREATE TEMP TRIGGER refuse_records BEFORE INSERT ON scan_owed_work_items WHEN NEW.reason = 'file-record' BEGIN SELECT RAISE(ABORT, 'the disk is full'); END");

        $kept = $records->keep([$old => $this->title . '/One.mkv'], RenamedFilePlace::Named);

        self::assertTrue($kept->isFailure());
        self::assertSame('What the media manager records for the files could not be written down, so no file was renamed', $kept->getMessage());
        $this->owed->db->exec("DROP TABLE scan_owed_work_items");
        self::assertSame('the database did not answer', $records->settle($this->title));
    }
}
