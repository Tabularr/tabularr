<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\HeldOutput;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputProber;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\StagedReplacement;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Open pages hear about a staged output once it is recorded, and never about one that was
 * refused and deleted. An output FileInstaller held becomes a staged replacement when its
 * file succeeded, and is deleted otherwise. The recording itself is covered by the batch
 * routing tests.
 */
final class StagedOutputHolderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testARecordedOutputIsAnnounced(): void
    {
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects($this->once())->method('changed');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stage')->willReturn(Result::successWithInt(1));

        [$outcome, $source] = $this->stagedSplit();
        $held = $this->holder($repository, $notifier)->hold($outcome, $source, 5, 9, TaskKeys::of(SplitMultiEpisodeFile::class));

        self::assertTrue($held->isStaged());
    }

    /** The reason an unsure task gave reaches the row, and survives a report added after it. */
    public function testAnUnsureOutputIsRecordedWithItsReason(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->once())->method('stage')
            ->with(9, TaskKeys::of(SplitMultiEpisodeFile::class), 5, self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), self::anything(), 'No black screen near 22:31.')
            ->willReturn(Result::successWithInt(1));

        [$outcome, $source] = $this->stagedSplit();
        $unsure = $outcome->needingALook('No black screen near 22:31.')->withReport(FileReport::summary('Split into 2 parts'));
        $this->holder($repository, self::createStub(StagedOutputNotifier::class))->hold($unsure, $source, 5, 9, TaskKeys::of(SplitMultiEpisodeFile::class));
    }

    public function testARefusedOutputIsDeletedAndNotAnnounced(): void
    {
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects($this->never())->method('changed');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stage')->willReturn(Result::logicFailure('This task already holds a staged output.'));

        [$outcome, $source] = $this->stagedSplit();
        $held = $this->holder($repository, $notifier)->hold($outcome, $source, 5, 9, TaskKeys::of(SplitMultiEpisodeFile::class));

        self::assertTrue($held->isFailed());
        self::assertFileDoesNotExist($outcome->stagedFiles[0]->tempPath);
        self::assertFileExists($source, 'the original is never deleted');
    }

    /** A task that holds an output it is unsure of keeps its reason on the staged row. */
    public function testAHeldOutputKeepsTheReasonItNeedsALook(): void
    {
        $item = new TaskRunFile('/lib/Show/Episode.mp4');
        self::assertTrue($item->holdOutput(new HeldOutput('/lib/Show/.tmp/held.mkv', '/lib/Show/Episode.mkv'))->isSuccess());

        $settled = $this->holder(self::createStub(StagedOutputRepository::class), self::createStub(StagedOutputNotifier::class))
            ->settle($item, ProcessOutcome::changed()->needingALook('mkvmerge left out 1 subtitle track.'));

        self::assertSame('mkvmerge left out 1 subtitle track.', $settled?->reviewReason);
    }

    public function testAHeldOutputOfASuccessfulFileBecomesAStagedReplacementWithTheTasksReport(): void
    {
        $item = new TaskRunFile('/lib/Show/Episode.mp4');
        self::assertTrue($item->holdOutput(new HeldOutput('/lib/Show/.tmp/held.mkv', '/lib/Show/Episode [MBv1].mkv'))->isSuccess());
        $changed = ProcessOutcome::changed()->withReport(FileReport::summary('Converted to MKV'));

        $settled = $this->holder(self::createStub(StagedOutputRepository::class), self::createStub(StagedOutputNotifier::class))
            ->settle($item, $changed);

        self::assertNotNull($settled);
        self::assertTrue($settled->isStaged());
        self::assertFalse($settled->changed, 'nothing was installed, so nothing downstream treats it as changed');
        self::assertFalse($settled->needsUpdate);
        self::assertSame('Converted to MKV', $settled->report?->summary);
        self::assertNull($settled->reviewReason);
        self::assertCount(1, $settled->stagedFiles);
        $file = $settled->stagedFiles[0];
        self::assertSame(StagedFileRole::Replacement, $file->role);
        self::assertSame('/lib/Show/.tmp/held.mkv', $file->tempPath);
        self::assertSame('/lib/Show/Episode [MBv1].mkv', $file->finalPath);
        self::assertNull($item->takeHeldOutput(), 'settled exactly once');
    }

    public function testAHeldOutputOfAFailedFileIsDeleted(): void
    {
        $dir = $this->createTemporaryDirectory('staged-settle');
        $held = $dir . '/held.mkv';
        file_put_contents($held, 'converted');
        $item = new TaskRunFile($dir . '/Episode.mp4');
        self::assertTrue($item->holdOutput(new HeldOutput($held, $dir . '/Episode [MBv1].mkv'))->isSuccess());

        $settled = $this->holder(self::createStub(StagedOutputRepository::class), self::createStub(StagedOutputNotifier::class))
            ->settle($item, ProcessOutcome::failed());

        self::assertNull($settled);
        self::assertFileDoesNotExist($held, 'nothing would ever stage it');
    }

    public function testAnItemThatHeldNothingKeepsItsOutcome(): void
    {
        $settled = $this->holder(self::createStub(StagedOutputRepository::class), self::createStub(StagedOutputNotifier::class))
            ->settle(new TaskRunFile('/lib/Show/Episode.mkv'), ProcessOutcome::changed());

        self::assertNull($settled);
    }

    public function testEveryHeldFileContributesItsBytesAndOnlyMediaOutputsAreProbed(): void
    {
        [$split, $source] = $this->stagedSplit();
        $part = $split->stagedFiles[0];
        $archive = $split->stagedFiles[1];
        $inPlace = dirname($source) . '/.tmp/rewritten.srt';
        file_put_contents($inPlace, 'subtitle');
        $probe = new \App\Tasks\Staging\StagedOutputProbe('Matroska', 12.5);
        $prober = $this->createMock(StagedOutputProber::class);
        $prober->expects($this->once())->method('probe')->with($part->tempPath)->willReturn($probe);
        $files = [$archive, $part, new StagedFile($inPlace, dirname($source) . '/final.srt', StagedFileRole::InPlace)];
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->once())->method('stage')->with(
            9,
            'split',
            1,
            $source,
            8,
            self::callback(static fn(mixed $mtime): bool => is_int($mtime)),
            [$archive, $part->withProbe($probe), $files[2]],
            null,
            12,
            null,
        )->willReturn(Result::successWithInt(1));
        $logger = FileTransferFactory::silentLogger();
        $holder = new StagedOutputHolder($repository, $prober, self::createStub(StagedOutputNotifier::class), new ResultHandler($logger), $logger, OutputTempPaths::alwaysReturning('/unused'), self::createStub(StagedReplacement::class));

        self::assertTrue($holder->hold(ProcessOutcome::staged(...$files), $source, 1, 9, 'split')->isStaged());
    }

    public function testRefusedStagingDiscardsAllHeldFilesAndReleasesTheirLedgerEntries(): void
    {
        [$split, $source] = $this->stagedSplit();
        $part = $split->stagedFiles[0];
        $second = dirname($part->tempPath) . '/second.mkv';
        file_put_contents($second, 'second');
        $files = [$split->stagedFiles[1], $part, new StagedFile($second, dirname($source) . '/second.mkv', StagedFileRole::Part)];
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stage')->willReturn(Result::databaseFailure('write refused'));
        $temps = $this->createMock(\App\Core\Files\OutputTempPathProvider::class);
        $released = [];
        $temps->expects($this->exactly(2))->method('release')->willReturnCallback(static function (string $path) use (&$released): void {
            $released[] = $path;
        });
        $logger = FileTransferFactory::silentLogger();
        $holder = new StagedOutputHolder($repository, self::createStub(StagedOutputProber::class), self::createStub(StagedOutputNotifier::class), new ResultHandler($logger), $logger, $temps, self::createStub(StagedReplacement::class));

        self::assertTrue($holder->hold(ProcessOutcome::staged(...$files), $source, 1, 9, 'split')->isFailed());
        self::assertSame([$part->tempPath, $second], $released);
        self::assertFileExists($source);
        self::assertFileDoesNotExist($part->tempPath);
        self::assertFileDoesNotExist($second);
    }

    /**
     * An install made at once is recorded under the run's job and task, with the reason that says
     * it did not finish, and open pages are not told, because the row goes again a moment later.
     */
    public function testAnInstallIsRecordedUnderItsRunBeforeItMovesAnything(): void
    {
        [$split, $source] = $this->stagedSplit();
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->once())->method('stage')->with(
            9,
            'split',
            5,
            $source,
            8,
            self::callback(static fn(mixed $mtime): bool => is_int($mtime)),
            $split->stagedFiles,
            null,
            4,
            StagedOutputRepository::INSTALL_UNFINISHED,
        )->willReturn(Result::successWithInt(3));
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects($this->never())->method('changed');
        $item = new TaskRunFile($source);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);

        putenv('TASK_JOB_ID=9');
        putenv('TASK_ID=split');
        try {
            $recorded = $this->holder($repository, $notifier)->recordBeforeInstall($split->stagedFiles, $item, null);
        } finally {
            putenv('TASK_JOB_ID');
            putenv('TASK_ID');
        }

        self::assertSame(3, $recorded);
    }

    /**
     * A run that replaces a staged output and installs its own at once leaves the old row as it is
     * before the install, because an install that fails would otherwise take the person's waiting
     * output with it. The install goes ahead without a record, and the old row goes once the new
     * output is in place, {@see testAnInstallInPlaceOfAStagedOutputRetiresIt()}.
     */
    public function testAReplacingRunLeavesTheOldRowUntilItsInstallIsDone(): void
    {
        [$split, $source] = $this->stagedSplit();
        $replacement = $this->createMock(StagedReplacement::class);
        $replacement->method('replacedFor')->willReturn($this->oldRow($source));
        $replacement->expects($this->never())->method('retire');
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->never())->method('stage');
        $item = new TaskRunFile($source);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 1]);

        putenv('TASK_JOB_ID=9');
        putenv('TASK_ID=split');
        try {
            $recorded = $this->holder($repository, self::createStub(StagedOutputNotifier::class), $replacement)->recordBeforeInstall($split->stagedFiles, $item, null);
        } finally {
            putenv('TASK_JOB_ID');
            putenv('TASK_ID');
        }

        self::assertNull($recorded);
    }

    /** A run without a job has no row to record under, so its install goes ahead without one. */
    public function testARunWithoutAJobRecordsNothing(): void
    {
        [$split, $source] = $this->stagedSplit();
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->never())->method('stage');
        $item = new TaskRunFile($source);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 5]);

        putenv('TASK_JOB_ID');
        self::assertNull($this->holder($repository, self::createStub(StagedOutputNotifier::class))->recordBeforeInstall($split->stagedFiles, $item, null));
    }

    /** An unfinished install keeps its row and tells open pages, and a finished one removes it. */
    public function testAnUnfinishedInstallIsAnnouncedAndAFinishedOneForgotten(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->once())->method('delete')->with(4)->willReturn(Result::successWithInt(1));
        $notifier = $this->createMock(StagedOutputNotifier::class);
        $notifier->expects($this->once())->method('changed');
        $holder = $this->holder($repository, $notifier);

        $holder->keepUnfinished(3);
        $holder->forget(4);
    }

    /** @return array{ProcessOutcome, string} */
    private function stagedSplit(): array
    {
        $dir = $this->createTemporaryDirectory('staged-holder');
        mkdir($dir . '/.tmp');
        $source = $dir . '/Show S01E01-E02.mkv';
        $part = $dir . '/.tmp/Show S01E01.a1.mkv';
        file_put_contents($source, 'original');
        file_put_contents($part, 'part');

        return [ProcessOutcome::staged(
            new StagedFile($part, $dir . '/Show S01E01.mkv', StagedFileRole::Part, OutputKind::AddIndependent),
            new StagedFile($source, $dir . '/Originals/Show S01E01-E02.mkv', StagedFileRole::Archive, OutputKind::Trash),
        ), $source];
    }

    /**
     * A run that replaces a staged output rejects the old row only once its own output exists, and
     * before it records the new one, because the database holds one staged output per file.
     */
    public function testAReplacingRunRetiresTheOldRowBeforeItStagesTheNewOne(): void
    {
        [$split, $source] = $this->stagedSplit();
        $order = [];
        $old = $this->oldRow($source);
        $replacement = $this->createMock(StagedReplacement::class);
        $replacement->expects($this->once())->method('replacedFor')->with('split', 1)->willReturn($old);
        $replacement->expects($this->once())->method('retire')->with($old)->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'retire';

            return Result::success('Replaced.');
        });
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('stage')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'stage';

            return Result::successWithInt(2);
        });

        self::assertTrue($this->holder($repository, self::createStub(StagedOutputNotifier::class), $replacement)->hold($split, $source, 1, 9, 'split')->isStaged());
        self::assertSame(['retire', 'stage'], $order);
    }

    /** An old row that cannot go stays, and the new output is deleted rather than recorded beside it. */
    public function testAnOldRowThatCannotGoKeepsItsPlaceAndTheNewOutputIsDeleted(): void
    {
        [$split, $source] = $this->stagedSplit();
        $replacement = self::createStub(StagedReplacement::class);
        $replacement->method('replacedFor')->willReturn($this->oldRow($source));
        $replacement->method('retire')->willReturn(Result::fileSystemFailure('The trash refused.'));
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects($this->never())->method('stage');

        $outcome = $this->holder($repository, self::createStub(StagedOutputNotifier::class), $replacement)->hold($split, $source, 1, 9, 'split');

        self::assertTrue($outcome->isFailed());
        self::assertFileDoesNotExist($split->stagedFiles[0]->tempPath);
        self::assertFileExists($source);
    }

    /** A replacing run that installs its output at once removes the staged row it replaced. */
    public function testAnInstallInPlaceOfAStagedOutputRetiresIt(): void
    {
        [, $source] = $this->stagedSplit();
        $old = $this->oldRow($source);
        $replacement = $this->createMock(StagedReplacement::class);
        $replacement->method('replacesAny')->willReturn(true);
        $replacement->expects($this->once())->method('replacedFor')->with('split', 1)->willReturn($old);
        $replacement->expects($this->once())->method('retire')->with($old)->willReturn(Result::success('Replaced.'));
        $holder = $this->holder(self::createStub(StagedOutputRepository::class), self::createStub(StagedOutputNotifier::class), $replacement);

        $installed = ProcessOutcome::changed()->withReport(FileReport::summary('Split into 2 parts'));
        self::assertSame($installed, $holder->replacedByInstall($installed, 1, 'split'));
    }

    /** An unchanged file, a skipped one included, leaves the staged output it would replace. */
    public function testAnUnchangedFileLeavesTheStagedOutput(): void
    {
        $replacement = $this->createMock(StagedReplacement::class);
        $replacement->method('replacesAny')->willReturn(true);
        $replacement->expects($this->never())->method('retire');
        $holder = $this->holder(self::createStub(StagedOutputRepository::class), self::createStub(StagedOutputNotifier::class), $replacement);

        $holder->replacedByInstall(ProcessOutcome::skipped(), 1, 'split');
    }

    private function oldRow(string $source): StagedOutput
    {
        return new StagedOutput(7, 3, 'split', 1, $source, 8, 1, [], 4, '2026-12-01 10:00:00');
    }

    private function holder(StagedOutputRepository $repository, StagedOutputNotifier $notifier, ?StagedReplacement $replacement = null): StagedOutputHolder
    {
        $prober = self::createStub(StagedOutputProber::class);
        $prober->method('probe')->willReturn(null);
        $logger = FileTransferFactory::silentLogger();

        return new StagedOutputHolder($repository, $prober, $notifier, new ResultHandler($logger), $logger, OutputTempPaths::alwaysReturning('/unused'), $replacement ?? self::createStub(StagedReplacement::class));
    }
}
