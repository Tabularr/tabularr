<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagStyle;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Metadata\VersionTagWrap;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Streaming\HlsSessionStopper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FailsReads;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Exercises the single install choke point: it must compute the trash + new-version
 * paths, delegate the swap to FileUtils, record the transition on the TaskRunFile, and
 * fail loudly on a dry run or a temp-file that never landed.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileInstallerTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    /** @var SidecarFiles&MockObject */ private SidecarFiles $sidecarFiles;
    /** @var list<SidecarMove> The moves the doubled renameWith() answers. */
    private array $sidecarMoves = [];
    /** @var FileTransfer&MockObject */ private FileTransfer $fileTransfer;
    /** @var TrashPathProvider&MockObject */ private TrashPathProvider $trashPathProvider;
    /** @var VersionTagEditor&MockObject */ private VersionTagEditor $versionTagEditor;
    /** @var RunOptions&Stub */ private RunOptions $runOptions;
    private LedgeredOutputTempPaths $outputTempPaths;

    private FileInstaller $installer;
    private string $tempDir;

    /** @var list<int> The videos whose conversions were ended, in order. */
    private array $freed = [];

    protected function setUp(): void
    {
        $this->sidecarFiles = $this->createMock(SidecarFiles::class);
        $this->sidecarFiles->method('renameWith')->willReturnCallback(fn(): Result => Result::successWithArray($this->sidecarMoves));
        $this->sidecarFiles->method('writeDown')->willReturn(Result::successWithInt(0));
        $this->fileTransfer = $this->createMock(FileTransfer::class);
        // The disk of every test here has room for the copy of the original kept in the trash, which
        // OutputRoomTest and the lab check of a nearly full disk cover.
        $this->fileTransfer->method('roomToCopy')->willReturn(Result::success());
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

        // A ledger the test can read back, because one of the things this class now owes
        // is giving the output temp path back once the engine has consumed or discarded it.
        $this->outputTempPaths = new LedgeredOutputTempPaths('unused');

        $playback = self::createStub(HlsSessionStopper::class);
        $playback->method('freeForReplacement')->willReturnCallback(function (int $id): void {
            $this->freed[] = $id;
        });
        $this->installer = new FileInstaller(
            $this->sidecarFiles,
            $this->trashPathProvider,
            $this->versionTagEditor,
            $styleFactory,
            $this->runOptions,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $this->fileTransfer,
            $this->outputTempPaths,
            FixedLongNameConfig::policy(),
            $playback,
        );

        $this->tempDir = $this->createTemporaryDirectory('fileinstaller');
    }

    private function item(string $realPath): TaskRunFile
    {
        return new TaskRunFile($realPath);
    }

    /** @return iterable<string, array{bool,?string}> */
    public static function unusableStagedFiles(): iterable
    {
        yield 'missing original' => [false, 'processed'];
        yield 'missing output' => [true, null];
        yield 'empty output' => [true, ''];
        yield 'both missing' => [false, null];
    }

    #[DataProvider('unusableStagedFiles')]
    public function testInPlaceInstallationRefusesMissingOrEmptyFiles(bool $hasOriginal, ?string $output): void
    {
        $original = $this->tempDir . '/Episode.srt';
        $temp = $this->tempDir . '/Episode.fixed.srt';
        if ($hasOriginal) {
            file_put_contents($original, 'original');
        }
        if ($output !== null) {
            file_put_contents($temp, $output);
        }
        $this->trashPathProvider->expects(self::never())->method('getTrashVariantFile');
        $this->fileTransfer->expects(self::never())->method('copy');
        $this->fileTransfer->expects(self::never())->method('move');
        $item = $this->item($original);

        $result = $this->installer->installInPlaceEdit($item, $temp);

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertNull($item->getReplacement());
    }

    /**
     * A trash that cannot take the original's copy, whether its folder refuses or the copy fails,
     * says so with a reason Accept Staged Output reads, so its row says the trash refused rather
     * than that a file could not be moved into place.
     *
     * @return iterable<string, array{bool}>
     */
    public static function trashRefusals(): iterable
    {
        yield 'the trash folder was found unwritable' => [true];
        yield 'the copy into the trash failed' => [false];
    }

    #[DataProvider('trashRefusals')]
    public function testAnInPlaceInstallTheTrashRefusesSaysTheTrashRefused(bool $folderRefused): void
    {
        $original = $this->tempDir . '/Episode.srt';
        $temp = $this->tempDir . '/Episode.fixed.srt';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'processed');
        $this->trashPathProvider->method('getTrashVariantFile')->willReturn($folderRefused
            ? Result::fileSystemFailure('The trash folder cannot be written: /srv/trash2: Read-only file system. Nothing can be moved to the trash until that is fixed.')
            : Result::successWithString($this->tempDir . '/trash/Episode.ORIGINAL.srt'));
        $this->fileTransfer->method('roomToCopy')->willReturn(Result::success());
        $this->fileTransfer->method('copy')->willReturn(Result::fileSystemFailure('The drive that holds the folder /srv/trash2 is read-only.'));
        $this->fileTransfer->expects(self::never())->method('move');

        $result = $this->installer->installInPlaceEdit($this->item($original), $temp);

        self::assertTrue($result->isFailure());
        self::assertSame(\App\Library\Cleanup\TrashFailure::CopyRefused, $result->getFailureReason());
        self::assertSame('original', file_get_contents($original));
    }

    public function testInPlaceInstallationRecordsBackupAndReleasesOutputWithoutAProgressCallback(): void
    {
        $original = $this->tempDir . '/Episode.srt';
        $temp = $this->tempDir . '/Episode.fixed.srt';
        $trash = $this->tempDir . '/Episode.ORIGINAL.srt';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'processed');
        $this->outputTempPaths->pretendIssued($temp);
        $this->trashPathProvider->method('getTrashVariantFile')->willReturn(Result::successWithString($trash));
        $this->trashPathProvider->method('toTrashRelative')->willReturn('Episode.ORIGINAL.srt');
        $this->fileTransfer->expects(self::once())->method('copy')->with($original, $trash, self::callback(
            static fn(\App\Core\Files\TransferOptions $options): bool => !$options->overwrite
                && $options->progress === null && $options->label === 'trash-original-subtitle',
        ))->willReturn(Result::success());
        $this->fileTransfer->expects(self::once())->method('move')->with($temp, $original, self::callback(
            static fn(\App\Core\Files\TransferOptions $options): bool => $options->overwrite
                && $options->progress === null && $options->label === 'install-in-place',
        ))->willReturn(Result::success());
        $item = $this->item($original);

        $result = $this->installer->installInPlaceEdit($item, $temp);

        self::assertTrue($result->isSuccess());
        self::assertSame($trash, $result->getValue()->trashPath);
        self::assertSame($original, $item->getEffectivePath());
        self::assertSame([
            ['role' => 'original_subtitle', 'filename' => 'Episode.ORIGINAL.srt', 'track' => null, 'original_path' => \App\Core\Utils\PathNormalizer::normalize($original), 'track_info' => null],
        ], $item->getItemDataValue('__trash_files'));
        self::assertFalse($this->outputTempPaths->isRecorded($temp));
    }

    /** @return iterable<string, array{bool}> */
    public static function failedTransferHops(): iterable
    {
        yield 'archive failure' => [true];
        yield 'install failure' => [false];
    }

    #[DataProvider('failedTransferHops')]
    public function testInPlaceTransferFailureRecordsNoReplacement(bool $archiveFails): void
    {
        $original = $this->tempDir . '/Episode.srt';
        $temp = $this->tempDir . '/Episode.fixed.srt';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'processed');
        $this->trashPathProvider->method('getTrashVariantFile')->willReturn(Result::successWithString($this->tempDir . '/trash.srt'));
        $this->fileTransfer->expects(self::once())->method('copy')->willReturn(
            $archiveFails ? Result::fileSystemFailure('Archive refused.') : Result::success(),
        );
        $this->fileTransfer->expects($archiveFails ? self::never() : self::once())->method('move')
            ->willReturn(Result::fileSystemFailure('Install refused.'));
        $item = $this->item($original);

        $result = $this->installer->installInPlaceEdit($item, $temp);

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringContainsString($archiveFails ? 'Archive refused.' : 'Install refused.', $result->getMessage());
        self::assertNull($item->getReplacement());
        self::assertSame('original', file_get_contents($original));
    }

    public function testInstallNewVersionRecordsRenameTransition(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $installed = $this->tempDir . '/Episode [CMv1].mkv';
        $trash = $this->tempDir . '/trash/Episode.mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');

        $item = $this->item($original);

        $progress = static function (string $label, int $bytesDone, int $bytesTotal): void {};
        $item->setTransferProgressCallback($progress);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->expects($this->atLeastOnce())->method('getTrashFile')->with($original)->willReturn(Result::successWithString($trash));
        $this->versionTagEditor->expects($this->atLeastOnce())->method('getNewVersionPath')->with($original, self::anything())->willReturn($installed);
        $this->fileTransfer->expects($this->once())
            ->method('installNewVersion')
            ->with($original, $temp, $trash, $installed, $progress)
            ->willReturn(Result::success());
        $moves = [new SidecarMove($this->tempDir . '/Episode.en.srt', $this->tempDir . '/Episode [CMv1].en.srt')];
        $this->sidecarMoves = $moves;

        $result = $this->installer->installNewVersion($item, $temp);

        self::assertTrue($result->isSuccess());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertSame($original, $replacement->originalPath);
        self::assertSame($installed, $replacement->installedPath);
        self::assertSame($trash, $replacement->trashPath);
        self::assertTrue($replacement->renamed);
        self::assertSame($moves, $replacement->sidecarMoves);
        self::assertSame($installed, $item->getEffectivePath());
    }

    /** On Windows a video that Tabularr's own player converts cannot be moved, so the conversions end first. */
    public function testTheConversionsOfTheVideoEndBeforeItMoves(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $item = $this->item($original);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7]);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.mkv'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($original);
        $this->fileTransfer->expects(self::once())->method('installNewVersion')->willReturnCallback(function (): Result {
            self::assertSame([7], $this->freed);

            return Result::success();
        });

        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());
    }

    /** A run that ends between the two steps of the swap leaves the name empty, so the record says which file was to take it. */
    public function testTheOriginalIsRecordedAsSetAsideForTheFileThatTakesItsName(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $installed = $this->tempDir . '/Episode.mp4';
        $temp = $this->tempDir . '/Episode.mp4_tmp';
        file_put_contents($temp, 'x');
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($installed);
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::success());
        $hints = [];
        $this->trashPathProvider->method('getTrashFile')->willReturnCallback(
            function (string $path, \App\Library\Cleanup\TrashFolder $folder, ?TrashRecordHint $hint = null) use (&$hints): Result {
                $hints[] = $hint === null ? null : get_object_vars($hint);

                return Result::successWithString($this->tempDir . '/trash/Episode.mkv');
            },
        );

        self::assertTrue($this->installer->installNewVersion($this->item($original), $temp)->isSuccess());

        self::assertCount(1, $hints);
        self::assertSame(TrashCopyRole::REPLACED, $hints[0]['role'] ?? null);
        self::assertSame($original, $hints[0]['originalPath'] ?? null);
        self::assertSame($installed, $hints[0]['takenBy'] ?? null);
    }

    /** Only its owner may set a file's time. Windows refuses it for a read-only file too, so one stands for another account's. */
    public function testATrashCopyWhoseTimeCannotBeSetIsStillInstalledAndRecorded(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('An account may set the time of its own read-only file here.');
        }
        $original = $this->tempDir . '/Episode.mkv';
        $trash = $this->tempDir . '/trashed.mkv';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        file_put_contents($trash, 'original');
        chmod($trash, 0444);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trash));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode [CMv1].mkv');
        $this->fileTransfer->expects(self::once())->method('installNewVersion')->willReturn(Result::success());
        $item = $this->item($original);

        $result = $this->installer->installNewVersion($item, $temp);

        chmod($trash, 0666);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($trash, $item->getReplacement()?->trashPath);
    }


    /** A library file that was a link goes to the trash as a link, and its target keeps its time. */
    public function testAnInstallOverALinkLeavesTheLinksTargetAlone(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $outside = $this->tempDir . '/outside.mkv';
        $trash = $this->tempDir . '/Episode.mkv.trashed';
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($outside, 'outside');
        touch($outside, 946_684_800);
        file_put_contents($temp, 'x');
        if (!@symlink($outside, $original)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trash));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($original);
        $this->fileTransfer->method('installNewVersion')->willReturnCallback(
            static function (string $from, string $output, string $trashFile, string $installed): Result {
                // A rename moves the link itself, which is what the swap does with it.
                rename($from, $trashFile);
                rename($output, $installed);

                return Result::success();
            },
        );

        $result = $this->installer->installNewVersion($this->item($original), $temp);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertTrue(is_link($trash));
        clearstatcache();
        self::assertSame(946_684_800, filemtime($outside));
        self::assertStringEqualsFile($outside, 'outside');
    }

    public function testInstallInPlaceEditArchivesOriginalAndRecordsTheRewrite(): void
    {
        $original = $this->tempDir . '/Episode.srt';
        $temp = $this->tempDir . '/Episode.fixed.srt';
        $trash = $this->tempDir . '/Episode.ORIGINAL.srt';
        file_put_contents($original, 'old subtitle');
        file_put_contents($temp, 'fixed subtitle');
        $this->outputTempPaths->pretendIssued($temp);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->expects($this->once())->method('getTrashVariantFile')
            ->with($original, $original, 'ORIGINAL')
            ->willReturn(Result::successWithString($trash));
        $this->trashPathProvider->method('toTrashRelative')->willReturn(basename($trash));
        $transfer = FileTransferFactory::sameDevice();
        $this->fileTransfer->method('copy')->willReturnCallback(
            static fn(string $from, string $to, \App\Core\Files\TransferOptions $options): Result => $transfer->copy($from, $to, $options),
        );
        $this->fileTransfer->method('move')->willReturnCallback(
            static fn(string $from, string $to, \App\Core\Files\TransferOptions $options): Result => $transfer->move($from, $to, $options),
        );
        $item = $this->item($original);

        $result = $this->installer->installInPlaceEdit($item, $temp);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('old subtitle', file_get_contents($trash));
        self::assertSame('fixed subtitle', file_get_contents($original));
        self::assertFileDoesNotExist($temp);
        self::assertSame($original, $item->getReplacement()?->installedPath);
        self::assertSame($trash, $item->getReplacement()->trashPath, 'The archive is what Restore original puts back.');
        self::assertFalse($this->outputTempPaths->isRecorded($temp));
    }

    public function testInstallNewVersionAppliesForcedExtension(): void
    {
        $original = $this->tempDir . '/Episode.avi';
        $computed = $this->tempDir . '/Episode.avi';
        $temp = $this->tempDir . '/Episode.avi_tmp';
        file_put_contents($temp, 'x');

        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.avi'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($computed);
        // Forced extension replaces the extension on the new-version path.
        $this->fileTransfer->expects($this->once())
            ->method('installNewVersion')
            ->with($original, $temp, $this->anything(), $this->tempDir . '/Episode.mp4')
            ->willReturn(Result::success());

        $result = $this->installer->installNewVersion($item, $temp, 'mp4');

        self::assertTrue($result->isSuccess());
        self::assertSame($this->tempDir . '/Episode.mp4', $item->getReplacement()?->installedPath);
    }

    public function testInPlaceInstallationReportsBothSlowHopsThroughTheItemCallback(): void
    {
        $original = $this->tempDir . '/Episode.srt';
        $temp = $this->tempDir . '/Episode.fixed.srt';
        $trash = $this->tempDir . '/Episode.ORIGINAL.srt';
        file_put_contents($original, 'old subtitle');
        file_put_contents($temp, 'fixed subtitle');
        $this->trashPathProvider->method('getTrashVariantFile')->willReturn(Result::successWithString($trash));
        $this->trashPathProvider->method('toTrashRelative')->willReturn(basename($trash));
        $clock = new class implements \App\Core\Utils\MonotonicClock {
            public float $time = 1000.0;

            public function now(): float
            {
                return $this->time;
            }
        };
        $device = self::createStub(\App\Core\Files\DeviceIdentity::class);
        $device->method('sameDevice')->willReturn(false);
        $transfer = new FileTransfer(
            $device,
            $clock,
            self::createStub(LoggerInterface::class),
            self::createStub(\App\Config\Config::class),
            new \Tests\Support\FakeTempFileRegistry(),
            \Tests\Support\Files\FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            static function ($handle, string $chunk) use ($clock): int|false {
                $clock->time += 6.0;
                return fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        );
        $this->fileTransfer->method('copy')->willReturnCallback(
            static fn(string $from, string $to, \App\Core\Files\TransferOptions $options): Result => $transfer->copy($from, $to, $options),
        );
        $this->fileTransfer->method('move')->willReturnCallback(
            static fn(string $from, string $to, \App\Core\Files\TransferOptions $options): Result => $transfer->move($from, $to, $options),
        );
        $item = $this->item($original);
        $reports = [];
        $item->setTransferProgressCallback(static function (string $label, int $done, int $total) use (&$reports): void {
            $reports[] = [$label, $done, $total];
        });

        $result = $this->installer->installInPlaceEdit($item, $temp);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['trash-original-subtitle', strlen('old subtitle'), strlen('old subtitle')],
            ['install-in-place', strlen('fixed subtitle'), strlen('fixed subtitle')],
        ], $reports);
        self::assertSame('old subtitle', file_get_contents($trash));
        self::assertSame('fixed subtitle', file_get_contents($original));
        self::assertFileDoesNotExist($temp);
    }

    /**
     * Matroska bytes are never installed under another container's name. The check reads
     * the EBML signature, so it holds for every processor, including one that forgot to
     * force the extension.
     *
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function containerAndExtensionPairs(): iterable
    {
        $ebml = "\x1A\x45\xDF\xA3" . 'rest-of-matroska';
        yield 'matroska as mp4 is refused' => [$ebml, null, false];
        yield 'matroska as avi is refused' => [$ebml, 'avi', false];
        yield 'matroska forced to mkv installs' => [$ebml, 'mkv', true];
        yield 'matroska forced to uppercase mkv installs' => [$ebml, 'MKV', true];
        yield 'matroska forced to webm installs' => [$ebml, 'webm', true];
        yield 'mp4 bytes as mp4 install' => ["\x00\x00\x00\x20ftypisom", null, true];
        yield 'a short file installs' => ['xy', null, true];
    }

    #[DataProvider('containerAndExtensionPairs')]
    public function testMatroskaBytesAreInstalledOnlyUnderAMatroskaName(string $bytes, ?string $forced, bool $installs): void
    {
        $original = $this->tempDir . '/Episode.mp4';
        $temp = $this->tempDir . '/Episode.1a2b3c4d.out';
        file_put_contents($temp, $bytes);
        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(false);
        // A refused output is refused before the trash is asked for a path, so no trash
        // folder is created for an install that never happens.
        $this->trashPathProvider->expects($installs ? $this->once() : $this->never())->method('getTrashFile')
            ->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.mp4'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($original);
        $this->fileTransfer->expects($installs ? $this->once() : $this->never())
            ->method('installNewVersion')
            ->willReturn(Result::success());

        $result = $this->installer->installNewVersion($item, $temp, $forced);

        self::assertSame($installs, $result->isSuccess());
        if (!$installs) {
            self::assertStringContainsString('output is Matroska', $result->getMessage());
            self::assertNull($item->getReplacement());
            self::assertFileExists($temp, 'a refused output stays where the processor can clean it up');
        }
    }

    public function testInstallNewVersionFailsLoudlyOnDryRun(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(true);
        $this->fileTransfer->expects($this->never())
            ->method('installNewVersion');

        $result = $this->installer->installNewVersion($this->item('/lib/a.mkv'), '/tmp/x');

        self::assertTrue($result->isFailure());
        self::assertNull($this->item('/lib/a.mkv')->getReplacement());
    }

    public function testInstallNewVersionFailsWhenTempMissing(): void
    {
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->fileTransfer->expects($this->never())
            ->method('installNewVersion');

        $result = $this->installer->installNewVersion($this->item('/lib/a.mkv'), $this->tempDir . '/missing_tmp');

        self::assertTrue($result->isFailure());
    }

    public function testInstallNewVersionPropagatesSwapFailureAndRecordsNothing(): void
    {
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $item = $this->item($this->tempDir . '/Episode.mkv');

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.mkv'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode.mkv');
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::fileSystemFailure('boom'));

        $result = $this->installer->installNewVersion($item, $temp);

        self::assertTrue($result->isFailure());
        self::assertNull($item->getReplacement());
    }

    /**
     * The record written before the original moves to the trash is taken back when the install moved
     * nothing there, so no later task looks for a file that never left. It stays while the original
     * is in the trash, because the record is then the one thing that says so.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([false, 1])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 0])]
    public function testAFailedInstallTakesBackTheRecordOfAMoveThatNeverHappened(bool $movedToTrash, int $forgotten): void
    {
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $trashFile = $this->tempDir . '/Episode.mkv.trashed';
        if ($movedToTrash) {
            file_put_contents($trashFile, 'original');
        }
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trashFile));
        $this->trashPathProvider->expects(self::exactly($forgotten))->method('forgetMove')->with($trashFile);
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode.mkv');
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::fileSystemFailure('boom'));

        self::assertTrue($this->installer->installNewVersion($this->item($this->tempDir . '/Episode.mkv'), $temp)->isFailure());
    }

    /** An output held for Staged Files leaves the original where it is, so no move into the trash is on record. */
    public function testAHeldOutputTakesBackTheRecordOfTheMoveItPutOff(): void
    {
        $temp = $this->tempDir . '/Episode.mkv_tmp';
        file_put_contents($temp, 'x');
        $trashFile = $this->tempDir . '/Episode.mkv.trashed';
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::successWithString($trashFile));
        $this->trashPathProvider->expects(self::once())->method('forgetMove')->with($trashFile);
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($this->tempDir . '/Episode.mkv');
        $item = $this->item($this->tempDir . '/Episode.mkv');
        $item->setHoldsOutput(true);

        self::assertTrue($this->installer->installNewVersion($item, $temp)->isSuccess());
    }

    public function testRenameInPlaceRecordsTransitionWithoutTrash(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $installed = $this->tempDir . '/Episode [CMv1].mkv';
        file_put_contents($original, 'x');
        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->versionTagEditor->expects($this->atLeastOnce())->method('getNewVersionPath')->with($original, self::anything())->willReturn($installed);
        $moves = [new SidecarMove($this->tempDir . '/Episode.nfo', $this->tempDir . '/Episode [CMv1].nfo')];
        $this->sidecarMoves = $moves;

        $result = $this->installer->renameInPlace($item);

        self::assertTrue($result->isSuccess());
        self::assertTrue(file_exists($installed));
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertNull($replacement->trashPath);
        self::assertTrue($replacement->renamed);
        self::assertSame($moves, $replacement->sidecarMoves);
    }

    public function testRenameInPlaceWithRenameOffStillRecordsSamePathTransition(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        file_put_contents($original, 'x');
        $item = $this->item($original);

        $this->runOptions->method('isDryRun')->willReturn(false);
        // Rename disabled. New-version path equals the original.
        $this->versionTagEditor->expects($this->atLeastOnce())->method('getNewVersionPath')->with($original, self::anything())->willReturn($original);
        $this->sidecarFiles->expects($this->never())->method('renameWith')->willReturn(Result::successWithArray([]));

        $result = $this->installer->renameInPlace($item);

        self::assertTrue($result->isSuccess());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);
        self::assertFalse($replacement->renamed);
        self::assertSame($original, $replacement->installedPath);
    }

    // The output temp path goes back to the ledger, here and nowhere else

    /**
     *  Seven classes ask {@see \App\Core\Files\OutputTempPathProvider} for a path and two
     * of them used to give it back, so five ledger rows survived every successful install.
     * The sweeper will not clear one until the issuing PID is dead AND a day has passed, so
     * under a long-lived worker they simply pile up, and `outstandingBytes()` stats every
     * one of them on each Settings / Trash render.
     *
     * Released HERE rather than in each processor because this is the one place all seven
     * paths converge, and because the engine has by then either installed the temp file or
     * discarded it: on both outcomes the path is gone from disk, so the row is a lie either
     * way.
     */
    public function testASuccessfulInstallGivesTheOutputTempPathBackToTheLedger(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $installed = $this->tempDir . '/Episode [CMv1].mkv';
        $temp = $this->tempDir . '/Episode.a1b2c3d4.mkv';
        file_put_contents($temp, 'x');
        $this->outputTempPaths->pretendIssued($temp);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')
            ->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.mkv'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($installed);
        $this->fileTransfer->method('installNewVersion')->willReturn(Result::success());

        self::assertTrue($this->outputTempPaths->isRecorded($temp));

        $result = $this->installer->installNewVersion($this->item($original), $temp);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFalse($this->outputTempPaths->isRecorded($temp));
    }

    /** And on a failed install too. The engine discarded the temp file, so it is gone either way. */
    public function testAFailedInstallAlsoGivesTheOutputTempPathBack(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/Episode.a1b2c3d4.mkv';
        file_put_contents($temp, 'x');
        $this->outputTempPaths->pretendIssued($temp);

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')
            ->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.mkv'));
        $this->versionTagEditor->method('getNewVersionPath')
            ->willReturn($this->tempDir . '/Episode [CMv2].mkv');
        $this->fileTransfer->method('installNewVersion')
            ->willReturn(Result::fileSystemFailure(
                'install: destination already exists: ' . $this->tempDir . '/Episode [CMv2].mkv',
            ));

        $result = $this->installer->installNewVersion($this->item($original), $temp);

        self::assertTrue($result->isFailure());
        self::assertFalse($this->outputTempPaths->isRecorded($temp));
    }

    /**
     * The engine's refusal has to survive this hop intact, path and all.
     *
     * A leftover `[CMv2]` from a run that failed between its two hops now stops the install
     * rather than being silently overwritten. The safer behavior, but only if the person
     * reading the item's error can see which file is in the way.
     */
    public function testTheEnginesRefusalReachesTheCallerWithThePathInIt(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $leftover = $this->tempDir . '/Episode [CMv2].mkv';
        $temp = $this->tempDir . '/Episode.a1b2c3d4.mkv';
        file_put_contents($temp, 'x');

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')
            ->willReturn(Result::successWithString($this->tempDir . '/trash/Episode.mkv'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($leftover);
        $this->fileTransfer->method('installNewVersion')
            ->willReturn(Result::fileSystemFailure('install: destination already exists: ' . $leftover));

        $result = $this->installer->installNewVersion($this->item($original), $temp);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('destination already exists', $result->getMessage());
        self::assertStringContainsString($leftover, $result->getMessage());
    }

    /**
     * A trash folder the share refuses ends the item with both files kept, as Convert to MP4 of
     * the 518-character trap file met on the lab's Samba share.
     */
    public function testARefusedTrashFolderKeepsTheOriginalAndTheOutputBesideIt(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/.tmp-Episode.a1b2c3d4.mp4';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'converted');
        $this->outputTempPaths->pretendIssued($temp);
        $refusal = 'Could not create the trash folder //nas/Trash/ConvertToMp4/Show/Season 01, because the system refused //nas/Trash/ConvertToMp4/Show: No such file or directory.';

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')
            ->willReturn(Result::fileSystemFailure($refusal)->withFailureReason(TrashFailure::FolderRefused));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($original);
        $this->fileTransfer->expects($this->never())->method('installNewVersion');
        $this->keepBesideForReal();

        $item = $this->item($original);
        $result = $this->installer->installNewVersion($item, $temp, 'mp4');

        $kept = $this->tempDir . '/Episode.mp4';
        self::assertTrue($result->isFailure());
        self::assertSame(PathNormalizer::forDisplay($refusal) . ' The original stays at ' . PathNormalizer::forDisplay($original) . ', and the new file was kept beside it as ' . PathNormalizer::forDisplay($kept) . '.', $result->getMessage());
        self::assertSame('original', file_get_contents($original));
        self::assertSame('converted', file_get_contents($kept));
        self::assertFileDoesNotExist($temp);
        self::assertFalse($this->outputTempPaths->isRecorded($temp));
        self::assertNull($item->getReplacement());
    }

    /** The output kept beside the original really moves, through a real engine. */
    private function keepBesideForReal(): void
    {
        $realTransfer = FileTransferFactory::sameDevice();
        $this->fileTransfer->method('move')->willReturnCallback(
            static fn(string $source, string $destination, \App\Core\Files\TransferOptions $options): Result
                => $realTransfer->move($source, $destination, $options),
        );
    }

    /** An output whose new name is the original's own takes a numbered name beside it. */
    public function testAKeptOutputNamedLikeTheOriginalTakesTheNextFreeName(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/.tmp-Episode.a1b2c3d4.mkv';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'remuxed');

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')
            ->willReturn(Result::fileSystemFailure('Could not create the trash folder.')->withFailureReason(TrashFailure::FolderRefused));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($original);
        $this->keepBesideForReal();

        $result = $this->installer->installNewVersion($this->item($original), $temp);

        self::assertTrue($result->isFailure());
        self::assertStringEndsWith('kept beside it as ' . PathNormalizer::forDisplay($this->tempDir . '/Episode_1.mkv') . '.', $result->getMessage());
        self::assertSame('remuxed', file_get_contents($this->tempDir . '/Episode_1.mkv'));
        self::assertSame('original', file_get_contents($original));
    }

    /** An unavailable trash root keeps nothing, because a run would leave a second copy of every file. */
    public function testAnUnavailableTrashRootKeepsNoSecondCopy(): void
    {
        $original = $this->tempDir . '/Episode.mkv';
        $temp = $this->tempDir . '/.tmp-Episode.a1b2c3d4.mkv';
        file_put_contents($original, 'original');
        file_put_contents($temp, 'remuxed');

        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->trashPathProvider->method('getTrashFile')->willReturn(Result::fileSystemFailure('The trash folder does not answer.'));
        $this->versionTagEditor->method('getNewVersionPath')->willReturn($original);

        $result = $this->installer->installNewVersion($this->item($original), $temp);

        self::assertTrue($result->isFailure());
        self::assertSame('The trash folder does not answer.', $result->getMessage());
        self::assertFileExists($temp, 'The processor removes its own temp, as before.');
        self::assertFileDoesNotExist($this->tempDir . '/Episode_1.mkv');
    }

    /** An output whose first bytes cannot be read may be Matroska, so it is not installed as another container. */
    public function testAnOutputWhoseSignatureCannotBeReadIsRefused(): void
    {
        $path = $this->createTemporaryDirectory('installer-signature') . '/output.tmp';
        $this->failReads($path);
        $installer = (new \ReflectionClass(FileInstaller::class))->newInstanceWithoutConstructor();

        $checked = (new \ReflectionMethod(FileInstaller::class, 'checkContainerMatchesExtension'))->invoke($installer, $path, '/library/a.mp4');
        $this->letReadsThrough();

        self::assertInstanceOf(Result::class, $checked);
        self::assertTrue($checked->isFailure());
        self::assertStringStartsWith("The output could not be read\n" . PathNormalizer::forDisplay($path) . ': Read of ', $checked->getMessage());
    }
}
