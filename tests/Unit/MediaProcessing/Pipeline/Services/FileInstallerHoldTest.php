<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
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
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\LedgeredOutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An item whose run holds output keeps its original: the verified output moves to a held
 * name the processor's cleanup cannot delete, the item records where it waits and where it
 * would install, and nothing is trashed, renamed or recorded as a replacement.
 */
final class FileInstallerHoldTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $original;
    private string $temp;
    private LedgeredOutputTempPaths $outputTemps;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('fileinstaller-hold');
        mkdir($this->dir . '/.tmp');
        $this->original = $this->dir . '/Episode.mp4';
        $this->temp = $this->dir . '/.tmp/Episode.a1b2c3d4.mkv';
        file_put_contents($this->original, 'original');
        file_put_contents($this->temp, 'converted');
        $this->outputTemps = new LedgeredOutputTempPaths('unused');
        $this->outputTemps->pretendIssued($this->temp);
    }

    public function testAHeldOutputWaitsUnderANameNoProcessorKnowsAndTheOriginalStays(): void
    {
        $sidecarFiles = $this->createMock(SidecarFiles::class);
        $sidecarFiles->expects($this->never())->method('renameWith')->willReturn(Result::successWithArray([]));
        $item = $this->holdingItem();

        $result = $this->installer($sidecarFiles)->installNewVersion($item, $this->temp, 'mkv');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $held = $this->dir . '/.tmp' . DIRECTORY_SEPARATOR . 'held.mkv';
        self::assertSame($held, $result->getValue()->installedPath, 'the result names where the output waits');
        self::assertSame('original', file_get_contents($this->original));
        self::assertFileDoesNotExist($this->temp, 'the processor deletes its temp by this name');
        self::assertSame('converted', file_get_contents($held));
        self::assertNull($item->getReplacement(), 'nothing was installed, so the reconciler has nothing to follow');
        self::assertFalse($this->outputTemps->isRecorded($this->temp));
        self::assertTrue($this->outputTemps->isRecorded($held), 'the held output keeps its ledger row until a decision');

        $output = $item->takeHeldOutput();
        self::assertNotNull($output);
        self::assertSame($held, $output->tempPath);
        self::assertSame($this->dir . '/Episode [MBv1].mkv', $output->finalPath);
        self::assertNull($item->takeHeldOutput(), 'a held output is settled exactly once');
    }

    /**
     * A second install in one processItem() read the untouched original, so holding it too
     * would discard the first output's work. It fails, and its own output goes.
     */
    public function testASecondOutputForTheSameItemIsRefusedAndDeleted(): void
    {
        $item = $this->holdingItem();
        $installer = $this->installer(FileTransferFactory::sidecarFiles());
        self::assertTrue($installer->installNewVersion($item, $this->temp, 'mkv')->isSuccess());
        $firstHeld = $this->dir . '/.tmp' . DIRECTORY_SEPARATOR . 'held.mkv';
        rename($firstHeld, $this->dir . '/.tmp/first.mkv');
        $second = $this->dir . '/.tmp/Episode.e5f6a7b8.mkv';
        file_put_contents($second, 'second pass');

        $result = $installer->installNewVersion($item, $second, 'mkv');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('A second output for ' . PathNormalizer::forDisplay($this->original) . ' cannot be held', $result->getMessage());
        self::assertStringContainsString(NameMark::fromStars('*Finished Output* set to *Install*'), $result->getMessage());
        self::assertFileDoesNotExist($firstHeld, 'the refused output is deleted');
        self::assertSame('converted', file_get_contents($this->dir . '/.tmp/first.mkv'));
        self::assertSame('original', file_get_contents($this->original));
        self::assertFalse($this->outputTemps->isRecorded($firstHeld), 'the refused output releases its ledger row');
    }

    private function holdingItem(): TaskRunFile
    {
        $item = new TaskRunFile($this->original);
        $item->setHoldsOutput(true);

        return $item;
    }

    private function installer(SidecarFiles $sidecarFiles): FileInstaller
    {
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturn(Result::successWithString($this->dir . '/trash/Episode.mp4'));
        $versionTags = self::createStub(VersionTagEditor::class);
        $versionTags->method('getNewVersionPath')->willReturn($this->dir . '/Episode [MBv1].mp4');
        $styleFactory = self::createStub(VersionTagStyleFactory::class);
        $styleFactory->method('fromConfig')->willReturn(new VersionTagStyle(true, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', ''));
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);

        return new FileInstaller(
            $sidecarFiles,
            $trash,
            $versionTags,
            $styleFactory,
            $runOptions,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            FileTransferFactory::sameDevice(),
            $this->outputTemps,
            FixedLongNameConfig::policy(),
        );
    }
}
