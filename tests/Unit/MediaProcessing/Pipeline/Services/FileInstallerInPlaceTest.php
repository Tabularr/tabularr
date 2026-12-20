<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Streaming\HlsSessionStopper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The three install shapes {@see FileInstallerTest} does not reach: the pure in-place
 * edit (the sidecar shape), the write-once conflict `record()` translates, and the
 * remaining refusals of `installNewVersion()` / `renameInPlace()`.
 *
 * An Infection baseline over `src/MediaProcessing/Core` found
 * `recordInPlaceEdit()` had no covering test at all, so none of its three guards
 * even produced a mutant. It is the method a subtitle clean lands on, and the one whose
 * absence made `OutputFileReconciler` file every successful SubCleaner run as ERRORED.
 * "changed, with no recorded replacement" is the reconciler's definition of an error.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileInstallerInPlaceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var SidecarFiles&MockObject */ private SidecarFiles $sidecarFiles;
    /** @var FileTransfer&MockObject */ private FileTransfer $fileTransfer;
    /** @var TrashPathProvider&MockObject */ private TrashPathProvider $trashPathProvider;
    /** @var VersionTagEditor&MockObject */ private VersionTagEditor $versionTagEditor;
    /** @var RunOptions&Stub */ private RunOptions $runOptions;

    private FileInstaller $installer;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->sidecarFiles = $this->createMock(SidecarFiles::class);
        $this->sidecarFiles->method('renameWith')->willReturn(Result::successWithArray([]));
        $this->sidecarFiles->method('writeDown')->willReturn(Result::successWithInt(0));
        $this->fileTransfer = $this->createMock(FileTransfer::class);
        // The swap is doubled (this file is about what FileInstaller RECORDS, not about
        // bytes), but rename() is not: renameInPlace()'s whole subject is a file that
        // really did or did not move, so that one call goes to a real engine.
        $realTransfer = FileTransferFactory::sameDevice();
        $this->fileTransfer->method('rename')->willReturnCallback(
            static fn(string $source, string $destination): Result
                => $realTransfer->rename($source, $destination),
        );
        $this->trashPathProvider = $this->createMock(TrashPathProvider::class);
        $this->versionTagEditor = $this->createMock(VersionTagEditor::class);
        $this->runOptions = self::createStub(RunOptions::class);

        $styleFactory = self::createStub(VersionTagStyleFactory::class);
        $styleFactory->method('fromConfig')->willReturn(new VersionTagStyle(
            true,
            'MB',
            VersionTagWrap::Brackets,
            VersionTagPlacement::CustomFormats,
            '',
            '',
        ));

        $this->installer = new FileInstaller(
            $this->sidecarFiles,
            $this->trashPathProvider,
            $this->versionTagEditor,
            $styleFactory,
            $this->runOptions,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $this->fileTransfer,
            OutputTempPaths::alwaysReturning('unused'),
            FixedLongNameConfig::policy(),
            self::createStub(HlsSessionStopper::class),
        );

        $this->tempDir = $this->createTemporaryDirectory('fileinstaller-inplace');
    }

    private function item(string $realPath): TaskRunFile
    {
        return new TaskRunFile($realPath);
    }

    // recordInPlaceEdit. The sidecar shape

    public function testRecordInPlaceEditWithNoBackupRecordsNoTrashPath(): void
    {
        $path = $this->tempDir . '/Episode.en.srt';
        file_put_contents($path, 'x');
        $item = $this->item($path);

        $this->runOptions->method('isDryRun')->willReturn(false);
        // Unlike renameInPlace(), no version-tag bump is even attempted: a `.srt` is
        // named after the video it pairs with, so stamping [CMv1] into it would break
        // the pairing the whole library is indexed by.
        $this->versionTagEditor->expects($this->never())->method('getNewVersionPath');
        $this->sidecarFiles->expects($this->never())->method('renameWith')->willReturn(Result::successWithArray([]));

        $result = $this->installer->recordInPlaceEdit($item, null);

        self::assertTrue($result->isSuccess());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame($path, $replacement->originalPath);
        self::assertSame($path, $replacement->installedPath);
        self::assertNull($replacement->trashPath);
        self::assertFalse($replacement->renamed);
    }

    public function testRecordInPlaceEditRecordsTheBackupAsTheTrashPath(): void
    {
        // The reconciler writes trashPath onto the superseded row, and that row is what
        // Restore original reads. A backup named `<name>.ORIGINAL.srt` is found nowhere else.
        $path = $this->tempDir . '/Episode.en.srt';
        $backup = $this->tempDir . '/trash/Episode.en.ORIGINAL.srt';
        file_put_contents($path, 'x');
        $item = $this->item($path);

        $this->runOptions->method('isDryRun')->willReturn(false);

        $result = $this->installer->recordInPlaceEdit($item, $backup);

        self::assertTrue($result->isSuccess());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame($path, $replacement->installedPath);
        self::assertSame($backup, $replacement->trashPath);
        self::assertFalse($replacement->renamed);
    }

    public function testRecordInPlaceEditFailsLoudlyOnDryRun(): void
    {
        $path = $this->tempDir . '/Episode.en.srt';
        file_put_contents($path, 'x');
        $item = $this->item($path);

        $this->runOptions->method('isDryRun')->willReturn(true);

        $result = $this->installer->recordInPlaceEdit($item, null);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
        // A dry run rewrote nothing, so recording a replacement would be a claim the
        // reconciler goes on to act on.
        self::assertNull($item->getReplacement());
    }

    public function testRecordInPlaceEditFailsWhenTheFileIsNotThere(): void
    {
        $item = $this->item($this->tempDir . '/never-written.srt');
        $this->runOptions->method('isDryRun')->willReturn(false);

        $result = $this->installer->recordInPlaceEdit($item, null);

        self::assertTrue($result->isFailure());
        // The path is the whole content of this refusal: it says which sidecar the
        // cleaner claims to have rewritten and the installer cannot find.
        self::assertSame('File does not exist: ' . PathNormalizer::forDisplay($this->tempDir . '/never-written.srt'), $result->getMessage());
        self::assertNull($item->getReplacement());
    }

    public function testRecordInPlaceEditReadsTheEffectivePathNotTheInputPath(): void
    {
        // A remux installed the file under a new name earlier in the same
        // processItem(); a later in-place edit must record the file where it now
        // LIVES, not the path the item was constructed with.
        $original = $this->tempDir . '/Episode.mkv';
        $installed = $this->tempDir . '/Episode [CMv1].mkv';
        file_put_contents($installed, 'x');

        $item = $this->item($original);
        $item->recordReplacement(
            \App\MediaProcessing\Pipeline\Models\FileReplacement::make($original, $installed, null),
        )->log(new ResultHandler(self::createStub(LoggerInterface::class)), __METHOD__);

        $this->runOptions->method('isDryRun')->willReturn(false);

        $result = $this->installer->recordInPlaceEdit($item, null);

        self::assertTrue($result->isSuccess());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame($original, $replacement->originalPath);
        self::assertSame($installed, $replacement->installedPath);
    }

    // record(). The write-once conflict

    public function testAWriteOnceConflictIsHandedBackAsAFailureNotSwallowed(): void
    {
        // The conflict itself is TaskRunFile's to detect (two uncoordinated mutations of
        // one file. See TaskRunFileReplacementTest); what is asserted here is that the
        // installer PROPAGATES it. Reached through a double, because a real TaskRunFile
        // cannot produce one from this method: `installNewVersion()` always takes the
        // item's own effective path as the origin, which is by construction where the
        // previous install left it, so a real second call chains.
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');

        /** @var TaskRunFile&Stub $item */
        $item = self::createStub(TaskRunFile::class);
        $item->method('getEffectivePath')->willReturn($this->tempDir . '/Episode.mkv');
        $item->method('recordReplacement')->willReturn(
            Result::invalidArgumentFailure('Conflicting replacement for /lib/Episode.mkv'),
        );

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($this->tempDir . '/trash.mkv'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode [CMv1].mkv');
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::success());

        $result = $this->installer->installNewVersion($item, $temp);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Conflicting replacement', $result->getMessage());
    }

    public function testASecondInstallThatContinuesFromTheFirstChainsIntoOneRecord(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $firstInstalled = $this->tempDir . '/Episode [CMv1].mkv';
        $secondInstalled = $this->tempDir . '/Episode [CMv2].mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturnCallback(
            static fn(string $path): Result => Result::successWithString($path . '.trashed'),
        );
        // Pass 2 is handed the path pass 1 installed, and bumps it again.
        $this->versionTagEditor->method('getNewVersionPath')->willReturnCallback(
            static fn(string $path): string => $path === $original ? $firstInstalled : $secondInstalled,
        );
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::success());

        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());
        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());

        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame($original, $replacement->originalPath);
        self::assertSame($secondInstalled, $replacement->installedPath);
        // The FIRST trash path wins: it is the one that pairs with originalPath. Pass 2
        // trashed pass 1's intermediate output, which no undo of this record wants.
        self::assertSame($original . '.trashed', $replacement->trashPath);
    }

    // installNewVersion. Refusals and bookkeeping

    public function testInstallNewVersionRefusesWhenTrashIsDisabled(): void
    {
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $item = $this->item($this->tempDir . '/Episode.mkv');

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode.mkv');
        // trash_dir unset: installing would destroy the original with no way back.
        $this->trashPathProvider->method('getTrashFile')
            ->willReturn(Result::fileSystemFailure('trash_dir is not configured'));
        $this->fileTransfer->expects($this->never())
            ->method('installNewVersion');

        $result = $this->installer->installNewVersion($item, $temp);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('trash_dir', $result->getMessage());
        self::assertNull($item->getReplacement());
    }

    /** The other names of a hard-linked original are the same file, so a new time would be theirs too. */
    public function testInstallNewVersionLeavesTheTimeOfAHardLinkedOriginal(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        $trash = $this->tempDir . '/Episode.mkv.trashed';
        file_put_contents($original, 'the original');
        self::assertTrue(link($original, $this->tempDir . '/seed.mkv'));
        file_put_contents($temp, 'x');
        $longAgo = time() - 400 * 24 * 60 * 60;
        touch($original, $longAgo);

        $item = $this->item($original);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trash));
        $this->trashPathProvider->method('toTrashRelative')->willReturn('Show/Episode.mkv');
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode [CMv1].mkv');
        $this->fileTransfer->method('installNewVersion')->willReturnCallback(static function () use ($original, $trash): Result {
            rename($original, $trash);

            return Result::success();
        });

        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());

        clearstatcache();
        self::assertSame($longAgo, filemtime($this->tempDir . '/seed.mkv'));
    }

    public function testInstallNewVersionTouchesTheTrashCopySoRetentionAgesItFromNow(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        $trash = $this->tempDir . '/Episode.mkv.trashed';
        file_put_contents($temp, 'x');
        file_put_contents($trash, 'the original');
        // The mtime a plain move leaves behind is the MEDIA's, which can be years old. The
        // cleanup of a trash folder shared with Sonarr or Radarr ages from it, so without the
        // touch a file trashed today can be swept the same night.
        $longAgo = time() - 400 * 24 * 60 * 60;
        touch($trash, $longAgo);
        clearstatcache(true, $trash);
        self::assertSame($longAgo, filemtime($trash));

        $item = $this->item($original);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trash));
        $this->trashPathProvider->method('toTrashRelative')->willReturn('Show/Episode.mkv');
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode [CMv1].mkv');
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::success());

        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());

        clearstatcache(true, $trash);
        self::assertGreaterThan($longAgo, filemtime($trash));
    }

    public function testInstallNewVersionRecordsTheTrashCopyRelativeToTheTrashRoot(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        $trash = $this->tempDir . '/trash/Show/Episode.mkv';
        file_put_contents($temp, 'x');

        $item = $this->item($original);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trash));
        // Relative to the trash ROOT, not a basename: backups live in per-title
        // subfolders, so a basename can already name more than one file.
        $this->trashPathProvider->expects($this->once())
            ->method('toTrashRelative')->with($trash)->willReturn('Show/Episode.mkv');
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode [CMv1].mkv');
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::success());

        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());

        /** @var list<array{role: string, filename: string, track: int|null}> $trashFiles */
        $trashFiles = $item->getItemDataValue('__trash_files') ?? [];
        self::assertCount(1, $trashFiles);
        self::assertSame('original', $trashFiles[0]['role']);
        self::assertSame('Show/Episode.mkv', $trashFiles[0]['filename']);
    }

    // renameInPlace. The rename that fails

    public function testRenameInPlaceFailsWhenTheRenameItselfFails(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        file_put_contents($original, 'x');
        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(false);
        // A directory that does not exist. Rename() cannot land there.
        $this->versionTagEditor->method('getNewVersionPath')
            ->willReturn($this->tempDir . '/no-such-dir/Episode [CMv1].mkv');
        $this->sidecarFiles->expects($this->never())->method('renameWith')->willReturn(Result::successWithArray([]));

        $result = $this->installer->renameInPlace($item);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Failed to rename', $result->getMessage());
        self::assertNull($item->getReplacement());
        self::assertFileExists($original);
    }

    public function testRenameInPlaceFailsLoudlyOnDryRun(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        file_put_contents($original, 'x');
        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->versionTagEditor->expects($this->never())->method('getNewVersionPath');

        $result = $this->installer->renameInPlace($item);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertNull($item->getReplacement());
    }

    public function testRenameInPlaceFailsWhenTheFileIsNotThere(): void
    {
        $item = $this->item($this->tempDir . '/never-written.mkv');
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->versionTagEditor->expects($this->never())->method('getNewVersionPath');

        $result = $this->installer->renameInPlace($item);

        self::assertTrue($result->isFailure());
        self::assertSame('File does not exist: ' . PathNormalizer::forDisplay($this->tempDir . '/never-written.mkv'), $result->getMessage());
        self::assertNull($item->getReplacement());
    }

    // the dry-run refusals actually stop, they do not merely report

    public function testTheDryRunRefusalStopsInstallNewVersionEvenWhenTheOutputIsThere(): void
    {
        // A landed temp file is the state a leaked dry-run flag arrives in: the
        // refusal has to RETURN, not just build a failure and carry on into the swap.
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $item = $this->item($this->tempDir . '/Episode.mkv');

        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->trashPathProvider->expects($this->never())->method('getTrashFile');
        $this->fileTransfer->expects($this->never())
            ->method('installNewVersion');

        $result = $this->installer->installNewVersion($item, $temp);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'installNewVersion called during a dry run. The caller must short-circuit first.',
            $result->getMessage(),
        );
        self::assertNull($item->getReplacement());
    }

    public function testTheMissingOutputRefusalNamesTheTempFileItLookedFor(): void
    {
        $missing = $this->tempDir . '/never-produced.mkv_tmp';
        $this->runOptions->method('isDryRun')->willReturn(false);

        $result = $this->installer->installNewVersion($this->item('/lib/a.mkv'), $missing);

        self::assertTrue($result->isFailure());
        self::assertSame('Output file was not created: ' . PathNormalizer::forDisplay($missing), $result->getMessage());
    }
}
