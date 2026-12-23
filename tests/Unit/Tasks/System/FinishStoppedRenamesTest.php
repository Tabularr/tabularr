<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeMember;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\StoppedRename;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Processors\StoppedFileRecord;
use App\Tasks\Batch\Processors\StoppedFileRecords;
use App\Tasks\Batch\Processors\StoppedSidecarMoves;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\FinishStoppedRenamesSystemTask;
use App\Tasks\System\StoppedRenamesDuty;
use App\Tasks\System\StoppedRenameSentences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Library\OwedRenameRunsFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\OwedFileRecordsFactory;
use Tests\Support\Tasks\TaskKeys;

/** A run that ended in the middle of a rename is finished with nobody starting anything. */
final class FinishStoppedRenamesTest extends TestCase
{
    /** The process number the tests take for one that ended. */
    private const int GONE = 99;

    /**
     * The task starts once for a row whose process ended, at the first look after a start of Tabularr and
     * at a later one, and never for a run that still works, a row whose next attempt is not due, or while
     * one is queued or runs.
     */
    public function testTheDutyStartsTheTaskOnceAnUnfinishedRenameIsDue(): void
    {
        $clock = new SettableMonotonicClock();
        $trades = new OwedNameTradesFactory();
        $sidecars = new OwedSidecarMovesFactory();
        $records = new OwedFileRecordsFactory();
        $active = 0;
        $launches = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $request) use (&$launches): Result {
            $launches[] = $request;

            return Result::successWithInt(7);
        });
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(static function () use (&$active): Result {
            return Result::successWithInt($active);
        });
        $runs = new OwedRenameRunsFactory();
        $duty = new StoppedRenamesDuty($trades->repository, $sidecars->repository, $records->repository, $runs->repository, $runs->titleFolderMoves, $handler, new TaskRegistry(), $jobs, $clock, new ResultHandler(new SpyLogger()), static fn(ProcessIdentity $writer): ProcessPresence => $writer->pid === self::GONE ? ProcessPresence::Gone : ProcessPresence::Running);
        $look = static function () use ($duty, $clock, &$launches): int {
            $launches = [];
            $duty->tick()->log(new ResultHandler(new SpyLogger()), __METHOD__);
            self::assertTrue($duty->tick()->isNoOp(), 'a second look comes later');
            $clock->advance(SettingsRegistry::STOPPED_RENAME_LOOK_SECONDS);

            return count($launches);
        };
        self::assertSame(0, $look(), 'no run left anything');

        $id = $trades->repository->write([new NameTradeMember('/a', '/b', true), new NameTradeMember('/b', '/a', true)], new ProcessIdentity(1, 'live'), 1)->getValue();
        self::assertSame(0, $look(), 'the run is still at work');

        self::assertTrue($trades->repository->rows->takeOver($id, new ProcessIdentity(1, 'live'), new ProcessIdentity(self::GONE, ''))->getValue());
        self::assertSame(1, $look());
        self::assertSame([['task_key' => TaskKeys::of(FinishStoppedRenamesSystemTask::class), 'trigger_source' => 'auto']], $launches);
        $active = 1;
        self::assertSame(0, $look(), 'one that is queued or runs is enough');
        $active = 0;

        self::assertTrue($trades->repository->rows->waits($id, new \App\Library\Rename\OwedRenameNote(), 'the disk is away', time())->isSuccess());
        self::assertSame(0, $look(), 'the next attempt is not due yet');
        self::assertTrue($sidecars->repository->write('/a.mkv', '/b.mkv', [new SidecarMove('/a.srt', '/b.srt')], new ProcessIdentity(self::GONE, ''), 1)->isSuccess());
        self::assertSame(1, $look(), 'the files beside a video are finished the same way');

        self::assertTrue($sidecars->db->exec("DELETE FROM scan_owed_work_items"));
        self::assertSame(0, $look());
        self::assertTrue($records->repository->write([new OwedFileRecord(0, '/s', '/s/a.mkv', '/s/b.mkv', RenamedFilePlace::Held, 1, 7, ['size' => 1, 'mtime' => 1, 'inode' => 1], new ManagedFileRecord(5, [1], new FileRecordDetails()), writer: new ProcessIdentity(self::GONE, ''))])->isSuccess());
        self::assertSame(1, $look(), 'and so are the details of renamed files');

        self::assertTrue($sidecars->db->exec("DELETE FROM scan_owed_work_items"));
        self::assertTrue($records->db->exec("DELETE FROM scan_owed_work_items"));
        $run = $runs->repository->write(5, new ProcessIdentity(1, 'live'), 1)->getValue();
        self::assertSame(0, $look(), 'a run that renames files and still works');
        self::assertTrue($runs->repository->rows->takeOver($run, new ProcessIdentity(1, 'live'), new ProcessIdentity(self::GONE, ''))->getValue());
        self::assertSame(1, $look(), 'and a run that renamed files and was stopped, whose library rows may not follow them yet');

        self::assertTrue($runs->db->exec("DELETE FROM scan_owed_work_items"));
        self::assertTrue($runs->titleFolderMoves->write('/m/Show', '/m/Show (2020)', new ProcessIdentity(self::GONE, ''), time())->isSuccess());
        self::assertSame(0, $look(), 'Sonarr may still be moving the folder in the first half minute');
        self::assertTrue($runs->db->exec("DELETE FROM scan_owed_work_items"));
        self::assertTrue($runs->titleFolderMoves->write('/m/Show', '/m/Show (2020)', new ProcessIdentity(self::GONE, ''), time() - SettingsRegistry::STOPPED_RENAME_FIRST_RETRY_SECONDS)->isSuccess());
        self::assertSame(1, $look(), 'and then the title folder a stopped run had moved is followed');
    }

    /**
     * The closing line names the run that ended and its files, and the problem of one that waits is told
     * once, so a disk that is away for days does not report an error each time.
     *
     * @param list<StoppedRename> $renames
     * @param list<StoppedFileRecord> $records
     */
    #[DataProvider('passes')]
    public function testTheClosingLineSaysWhatBecameOfEachStoppedRun(array $renames, string $message, bool $notable, bool $withErrors, array $records = []): void
    {
        $moves = $this->createMock(StoppedSidecarMoves::class);
        $moves->expects(self::once())->method('finish')->with(31, true)->willReturn($renames);
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('beginRun');
        $broadcaster->expects(self::once())->method('endRun');
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::fileNotFoundFailure('pruned'));

        $fileRecords = self::createStub(StoppedFileRecords::class);
        $fileRecords->method('finish')->willReturn($records);

        $ran = (new FinishStoppedRenamesSystemTask($moves, $broadcaster, $jobs, new TaskRegistry(), $fileRecords))
            ->execute(new TaskExecutionContext(31, TaskKeys::of(FinishStoppedRenamesSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class));

        self::assertTrue($ran->isSuccess());
        $outcome = $ran->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame([$message, $notable, $withErrors], [$outcome->message, $outcome->notable, $outcome->withErrors]);
    }

    /** @return iterable<string, array{0: list<StoppedRename>, 1: string, 2: bool, 3: bool, 4?: list<StoppedFileRecord>}> */
    public static function passes(): iterable
    {
        yield 'nothing was left' => [[], 'No stopped run left a file without its file name.', false, false];
        yield 'a trade is finished' => [
            [new StoppedRename(0, ['/s/E01.mkv' => '/s/E02.mkv', '/s/E02.mkv' => '/s/E01.mkv'], 2, null, true, true)],
            'A task ended while 2 files were trading file names. Tabularr finished the trade: E01.mkv is E02.mkv now, E02.mkv is E01.mkv now.',
            true,
            false,
        ];
        yield 'a person moved one of the files out of the hidden folder' => [
            [new StoppedRename(0, ['/s/E02.mkv' => '/s/E01.mkv'], 2, null, true, true, ['/s/E01.mkv'])],
            'A task ended while 2 files were trading file names. Tabularr finished the trade: E02.mkv is E01.mkv now. Tabularr did not find these where it put them, and if you moved them, they stay where you put them: E01.mkv.',
            true,
            false,
        ];
        yield 'what waited beside videos that were not renamed is back' => [
            [new StoppedRename(0, ['/s/E01.mkv' => '/s/E02.mkv', '/s/E03.mkv' => '/s/E03.mkv', '/s/E04.mkv' => '/s/E04.mkv'], 1, null, true, false)],
            'A task ended before the subtitles and other files of a video had their new file names. Tabularr renamed them: 1 file is beside E02.mkv. A task ended before it renamed 2 videos, so the subtitles and other files beside them have their old file names again: E03.mkv, E04.mkv.',
            true,
            false,
        ];
        yield 'a new reason to wait' => [
            [new StoppedRename(0, ['/s/E01.mkv' => '/s/E01.mkv', '/s/E02.mkv' => '/s/E01.mkv'], 0, 'the folder /s is not there now', true, true)],
            'A task ended while files were trading file names, and the trade is not finished yet, because the folder /s is not there now. Tabularr tries again by itself: E01.mkv, E02.mkv.',
            true,
            true,
        ];
        yield 'a reason that was told' => [
            [new StoppedRename(0, ['/s/E01.mkv' => '/s/E02.mkv'], 0, 'the folder /s is not there now', false, true)],
            NameMark::fromStars('The files of a stopped run still wait for their file names, for the reason the *Status* page shows.'),
            false,
            false,
        ];
        yield 'the library has the new file names of files a run renamed' => [
            [new StoppedRename(0, ['/s/Old.mkv' => '/s/New.mkv', '/s/Old.en.srt' => '/s/New.en.srt'], 0, null, true, false, [], true)],
            'A task ended before the library had the new file names of 2 files. The library has them now: New.mkv, New.en.srt.',
            true,
            false,
        ];
        yield 'the library has the new file name of one file' => [
            [new StoppedRename(0, ['/s/Case Clip (2020).mkv' => '/s/CASE CLIP (2020).mkv'], 0, null, true, false, [], true)],
            'A task ended before the library had the new file name of one file. The library has it now: CASE CLIP (2020).mkv.',
            true,
            false,
        ];
        yield 'the library folder of a run\'s files is away' => [
            [new StoppedRename(0, [], 0, 'the folder /m/TV is not there now', true, false, [], true)],
            'A task ended before the library had the new file names of its files, and the library still lists them by the old ones, because the folder /m/TV is not there now. Tabularr tries again by itself.',
            true,
            true,
        ];
        yield 'the library folder of a run\'s files is still away' => [
            [new StoppedRename(0, [], 0, 'the folder /m/TV is not there now', false, false, [], true)],
            NameMark::fromStars('The library still lists the files of a stopped run by their old file names, for the reason the *Status* page shows.'),
            false,
            false,
        ];
        yield 'the details of renamed files are back' => [
            [],
            'Lab Sonarr keeps the details of 2 renamed files of Show.',
            true,
            false,
            [new StoppedFileRecord('Lab Sonarr', 'Show', 2, null, true)],
        ];
        yield 'a media manager that does not answer' => [
            [],
            'Lab Sonarr does not have the details of 1 renamed file of Show yet, because Lab Sonarr did not answer. Tabularr tries again by itself.',
            true,
            true,
            [new StoppedFileRecord('Lab Sonarr', 'Show', 1, 'Lab Sonarr did not answer', true)],
        ];
        yield 'a media manager that still does not answer' => [
            [],
            NameMark::fromStars('The details of renamed files still wait for their media manager, for the reason the *Status* page shows.'),
            false,
            false,
            [new StoppedFileRecord('Lab Sonarr', 'Show', 1, 'Lab Sonarr did not answer', false)],
        ];
    }

    public function testTheSentencesOfOneRunTellWhatWasRenamedWhatKeptItsNameAndWhatFollowed(): void
    {
        $sentences = StoppedRenameSentences::of('Rename Files #12', [
            new StoppedRename(12, ['/s/E01.mkv' => '/s/E01.mkv', '/s/E02.mkv' => '/s/E02.mkv'], 0, null, true, true),
            new StoppedRename(12, ['/s/Old.mkv' => '/s/New.mkv'], 3, null, true, false),
        ]);

        self::assertSame([
            'Rename Files #12 ended while 2 files were trading file names. No file was renamed yet, so each has its old file name: E01.mkv, E02.mkv.',
            'Rename Files #12 ended before the subtitles and other files of a video had their new file names. Tabularr renamed them: 3 files are beside New.mkv.',
        ], $sentences);
    }

    public function testALongRingNamesThreeFilesAndCountsTheRest(): void
    {
        $videos = [];
        foreach (range(1, 5) as $number) {
            $videos['/s/E0' . $number . '.mkv'] = '/s/E0' . ($number % 5 + 1) . '.mkv';
        }

        self::assertSame(
            ['Rename Files #12 ended while 5 files were trading file names. Tabularr finished the trade: E01.mkv is E02.mkv now, E02.mkv is E03.mkv now, E03.mkv is E04.mkv now, and 2 more.'],
            StoppedRenameSentences::of('Rename Files #12', [new StoppedRename(12, $videos, 0, null, true, true)]),
        );
    }
}
