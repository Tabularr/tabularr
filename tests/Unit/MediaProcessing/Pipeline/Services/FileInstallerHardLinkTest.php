<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileTransfer;
use App\Core\Files\HardLinkCount;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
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
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What {@see FileInstaller} records about hard links on real linked files: a replacement
 * counts the link it breaks, an unlinked file counts nothing, and a copy that fails leaves
 * the link standing with no temp file behind.
 */
final class FileInstallerHardLinkTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private string $file;

    private string $otherName;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('installer-hard-link');
        mkdir($this->dir . '/.tmp');
        mkdir($this->dir . '/trash');
        $this->file = $this->dir . '/Movie.mp4';
        $this->otherName = $this->dir . '/seeding.mp4';
        file_put_contents($this->file, 'original');
        if (!@link($this->file, $this->otherName)) {
            self::markTestSkipped('This filesystem makes no hard links.');
        }
    }

    public function testAReplacementCountsTheLinkItBreaks(): void
    {
        $item = new TaskRunFile($this->file);
        $output = $this->dir . '/.tmp/Movie.out.mp4';
        file_put_contents($output, 'replacement');

        $result = $this->installer(FileTransferFactory::sameDevice())->installNewVersion($item, $output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('replacement', file_get_contents($this->file));
        self::assertSame('original', file_get_contents($this->otherName));
        self::assertSame(strlen('replacement'), $item->getBrokenHardLinkBytes());
    }

    public function testAReplacementOfAnUnlinkedFileCountsNothing(): void
    {
        unlink($this->otherName);
        $item = new TaskRunFile($this->file);
        $output = $this->dir . '/.tmp/Movie.out.mp4';
        file_put_contents($output, 'replacement');

        $result = $this->installer(FileTransferFactory::sameDevice())->installNewVersion($item, $output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($item->getBrokenHardLinkBytes());
    }

    public function testAFailedInstallOfTheCopyLeavesTheLinkStandingAndNoTempFile(): void
    {
        $item = new TaskRunFile($this->file);
        $copy = $this->dir . '/.tmp' . DIRECTORY_SEPARATOR . 'Movie.1.mp4';

        $result = $this->installer(FileTransferFactory::refusingToMoveFrom($copy))->breakHardLink($item);

        self::assertTrue($result->isFileSystemFailure(), $result->getMessage());
        self::assertSame('original', file_get_contents($this->file));
        self::assertSame(2, HardLinkCount::of($this->file));
        self::assertSame([], glob($this->dir . '/.tmp/*'));
        self::assertNull($item->getBrokenHardLinkBytes());
    }

    private function installer(FileTransfer $transfer): FileInstaller
    {
        $sidecars = self::createStub(SidecarFiles::class);
        $sidecars->method('renameWith')->willReturn(Result::successWithArray([]));
        $sidecars->method('writeDown')->willReturn(Result::successWithInt(0));
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturn(Result::successWithString($this->dir . '/trash/Movie.mp4'));
        $trash->method('toTrashRelative')->willReturn('Movie.mp4');
        $versionTags = self::createStub(VersionTagEditor::class);
        $versionTags->method('getNewVersionPath')->willReturnArgument(0);
        $styles = self::createStub(VersionTagStyleFactory::class);
        $styles->method('fromConfig')->willReturn(new VersionTagStyle(false, 'MB', VersionTagWrap::Brackets, VersionTagPlacement::CustomFormats, '', ''));
        $logger = self::createStub(LoggerInterface::class);

        return new FileInstaller(
            $sidecars,
            $trash,
            $versionTags,
            $styles,
            self::createStub(RunOptions::class),
            $logger,
            new ResultHandler($logger),
            $transfer,
            OutputTempPaths::under($this->dir . '/.tmp'),
            FixedLongNameConfig::policy(),
            self::createStub(HlsSessionStopper::class),
        );
    }
}
