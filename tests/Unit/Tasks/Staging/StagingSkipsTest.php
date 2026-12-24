<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\User\Audio\AddAc3TrackFromDtsOrTrueHd;
use App\Tasks\User\Audio\AddStereoAacTrack;
use App\Tasks\User\Audio\ExtractAudio;
use App\Tasks\User\Manage\AcceptStagedOutput;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Staging skips retain successful reads when the other read fails. */
final class StagingSkipsTest extends TestCase
{
    public function testStagedAndRejectedFilesKeepIndependentReasons(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->once())->method('stagedFileIdsForTask')->with('split')->willReturn(Result::successWithArray([1 => true]));
        $repository->expects($this->once())->method('rejectionsForTask')->with('split')->willReturn(Result::successWithArray([1 => '2026-01-01', 2 => '2026-01-02 00:00:00', 3 => 'invalid']));
        $set = $this->skips($repository)->forTask('split');

        self::assertFalse($set->isEmpty());
        self::assertSame(FileReport::REASON_STAGED, $set->reportFor(1)?->summary);
        self::assertSame('Rejected on 2026-01-02, so this task skips it', $set->reportFor(2)?->summary);
        self::assertSame(FileReport::CODE_REJECTED, $set->reportFor(2)->code);
        self::assertSame('Rejected on -, so this task skips it', $set->reportFor(3)?->summary);
        self::assertNull($set->reportFor(4));
    }

    public function testFailedReadsLeaveOnlyThatHalfEmpty(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedFileIdsForTask')->willReturnOnConsecutiveCalls(
            Result::databaseFailure('staged refused'),
            Result::successWithArray([1 => true]),
            Result::databaseFailure('staged refused'),
        );
        $repository->method('rejectionsForTask')->willReturnOnConsecutiveCalls(
            Result::successWithArray([2 => '2026-01-02 00:00:00']),
            Result::databaseFailure('rejection refused'),
            Result::databaseFailure('rejection refused'),
        );
        $skips = $this->skips($repository);
        $rejected = $skips->forTask('split');
        $staged = $skips->forTask('split');
        $empty = $skips->forTask('split');

        self::assertNull($rejected->reportFor(1));
        self::assertNotNull($rejected->reportFor(2));
        self::assertNotNull($staged->reportFor(1));
        self::assertNull($staged->reportFor(2));
        self::assertTrue($empty->isEmpty());
    }

    public function testARunThatReplacesAStagedOutputLetsOnlyThatTasksFileThrough(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedFileIdsForTask')->willReturn(Result::successWithArray([1 => true, 2 => true, 3 => true]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('findMany')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray([
            new StagedOutput(7, 1, 'split', 1, '/a.mkv', 1, 1, [], 1, '2026-12-01 10:00:00'),
            new StagedOutput(8, 1, 'join', 2, '/b.mkv', 1, 1, [], 1, '2026-12-01 10:00:00'),
        ]));
        $set = $this->skips($repository)->forTask('split', [7, 8]);

        self::assertNull($set->reportFor(1), 'The replaced row of this task lets its file through.');
        self::assertNotNull($set->reportFor(2), 'A row of another task lets nothing through.');
        self::assertNotNull($set->reportFor(3));
    }

    public function testAFailedReadOfTheReplacedRowsLetsNothingThrough(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedFileIdsForTask')->willReturn(Result::successWithArray([1 => true]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('findMany')->willReturn(Result::databaseFailure('refused'));

        self::assertNotNull($this->skips($repository)->forTask('split', [7])->reportFor(1));
    }

    /**
     * A task that changes the files it is given skips a file whose output from another task waits,
     * naming that task, because the change would give the original a new row and leave the waiting
     * output with no original to replace. Its own waiting output keeps its own reason.
     */
    public function testATaskThatChangesFilesSkipsAFileWhoseOutputFromAnotherTaskWaits(): void
    {
        $aac = TaskKeys::of(AddStereoAacTrack::class);
        $ac3 = TaskKeys::of(AddAc3TrackFromDtsOrTrueHd::class);
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedTaskKeysByFile')->willReturn(Result::successWithArray([1 => [$aac], 2 => [$ac3], 3 => [$ac3, $aac]]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));
        $set = $this->skips($repository)->forTask($ac3);

        self::assertSame(NameMark::fromStars('The output of Add Stereo AAC Track is waiting in *Staged Files*, so accept or reject it first'), $set->reportFor(1)?->summary);
        self::assertSame('Add Stereo AAC Track', $set->waitingFor(1), 'The run\'s own line names the task too.');
        self::assertSame(FileReport::CODE_STAGED_BY_OTHER_TASK, $set->reportFor(1)->code);
        self::assertSame(FileReport::REASON_STAGED, $set->reportFor(2)?->summary, 'its own output keeps its own reason');
        self::assertSame(FileReport::REASON_STAGED, $set->reportFor(3)?->summary);
        self::assertNull($set->reportFor(4));
    }

    /** A task that leaves the files it reads as they are passes over only its own waiting output. */
    public function testATaskThatChangesNoFileSkipsOnlyItsOwnWaitingOutput(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->never())->method('stagedTaskKeysByFile');
        $repository->method('stagedFileIdsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));

        self::assertTrue($this->skips($repository)->forTask(TaskKeys::of(ExtractAudio::class))->isEmpty());
    }

    /** Accept Staged Output installs the waiting outputs of every task, so none of them stops it. */
    public function testAcceptStagedOutputIsNeverStoppedByTheOutputItInstalls(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedTaskKeysByFile')->willReturn(Result::successWithArray([1 => [TaskKeys::of(AddStereoAacTrack::class)]]));
        $repository->method('stagedFileIdsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));

        self::assertNull($this->skips($repository)->forTask(TaskKeys::of(AcceptStagedOutput::class))->reportFor(1));
    }

    /**
     * A rerun that replaces its own task's row lets that file through, but not past another
     * task's output for the same file.
     */
    public function testARerunLetsItsOwnFileThroughButNotPastAnotherTasksOutput(): void
    {
        $aac = TaskKeys::of(AddStereoAacTrack::class);
        $ac3 = TaskKeys::of(AddAc3TrackFromDtsOrTrueHd::class);
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedTaskKeysByFile')->willReturn(Result::successWithArray([1 => [$aac], 2 => [$aac, $ac3]]));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([]));
        $repository->method('findMany')->willReturn(Result::successWithArray([
            new StagedOutput(7, 1, $aac, 1, '/a.mkv', 1, 1, [], 1, '2026-12-01 10:00:00'),
            new StagedOutput(8, 1, $aac, 2, '/b.mkv', 1, 1, [], 1, '2026-12-01 10:00:00'),
        ]));
        $set = $this->skips($repository)->forTask($aac, [7, 8]);

        self::assertNull($set->reportFor(1));
        self::assertSame(FileReport::CODE_STAGED_BY_OTHER_TASK, $set->reportFor(2)?->code);
    }

    /** A failed read of every waiting output lets the files through, as the read of this task's own does. */
    public function testAFailedReadOfEveryWaitingOutputLeavesThatHalfEmpty(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stagedTaskKeysByFile')->willReturn(Result::databaseFailure('refused'));
        $repository->method('rejectionsForTask')->willReturn(Result::successWithArray([2 => '2026-01-02 00:00:00']));
        $set = $this->skips($repository)->forTask(TaskKeys::of(AddStereoAacTrack::class));

        self::assertNull($set->reportFor(1));
        self::assertNotNull($set->reportFor(2));
    }

    private function skips(StagedOutputRepository $repository): StagingSkips
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([['general.date_format', 'iso'], ['general.timezone', 'UTC']]);

        return new StagingSkips($repository, new DateFormatterFactory($config, new AutomaticSettings()), new ResultHandler(self::createStub(LoggerInterface::class)), new TaskRegistry());
    }
}
