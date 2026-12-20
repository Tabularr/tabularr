<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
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
 * An install replaces only the file the task's tool read, and never with an empty output. A
 * changed original stays, and the output is kept beside it under a name of its own.
 */
final class FileInstallerOriginalCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    private string $original;

    private string $output;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('installer-original-check');
        mkdir($this->dir . '/.tmp');
        mkdir($this->dir . '/trash');
        $this->original = $this->dir . '/Episode.mkv';
        $this->output = $this->dir . '/.tmp/Episode.a1b2c3d4.mkv';
        file_put_contents($this->original, 'the file the tool read');
        touch($this->original, 1_700_000_000);
        file_put_contents($this->output, 'the encode');
    }

    public function testAnOriginalReplacedWhileTheToolRanIsNotInstalledOver(): void
    {
        $item = new TaskRunFile($this->original);
        $item->noteOriginalAsRead();
        file_put_contents($this->original, 'a longer upgrade from the media manager');

        $result = $this->installer()->installNewVersion($item, $this->output);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('changed since the task read it', $result->getMessage());
        self::assertSame('a longer upgrade from the media manager', file_get_contents($this->original));
        self::assertSame([[], null], [glob($this->dir . '/trash/*'), $item->getReplacement()]);
        self::assertSame(['the encode'], $this->keptBeside());
    }

    public function testAnOriginalOfTheSameSizeAndTimeUnderAnotherIdentityIsNotInstalledOver(): void
    {
        $item = new TaskRunFile($this->original);
        $item->noteOriginalAsRead();
        if ($item->originalAsRead()?->identity === null) {
            self::markTestSkipped('This filesystem numbers no files.');
        }
        $other = $this->dir . '/restored.part';
        file_put_contents($other, 'a restored copy of it!');
        touch($other, 1_700_000_000);
        unlink($this->original);
        rename($other, $this->original);

        $result = $this->installer()->installNewVersion($item, $this->output);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('another file has its name now', $result->getMessage());
        self::assertSame('a restored copy of it!', file_get_contents($this->original));
    }

    public function testAnUnchangedOriginalIsReplacedAndTheNewVersionIsNotedAsRead(): void
    {
        $item = new TaskRunFile($this->original);
        $item->noteOriginalAsRead();

        $result = $this->installer()->installNewVersion($item, $this->output);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('the encode', file_get_contents($this->original));
        self::assertTrue((bool) $item->originalAsRead()?->matches(FileStamp::of($this->original)));
    }

    public function testASubtitleRewrittenMeanwhileIsNotReplacedInPlace(): void
    {
        $subtitle = $this->dir . '/Episode.srt';
        $rewrite = $this->dir . '/.tmp/Episode.a1b2c3d4.srt';
        file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nas read\n");
        file_put_contents($rewrite, "1\n00:00:01,000 --> 00:00:02,000\ncleaned\n");
        $item = new TaskRunFile($subtitle);
        $item->noteOriginalAsRead();
        file_put_contents($subtitle, "1\n00:00:01,000 --> 00:00:02,000\nedited by hand since\n");

        $result = $this->installer()->installInPlaceEdit($item, $rewrite);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('changed since the task read it', $result->getMessage());
        self::assertSame(["1\n00:00:01,000 --> 00:00:02,000\nedited by hand since\n", true], [file_get_contents($subtitle), is_file($rewrite)]);
    }

    public function testAnEmptyOutputIsNeverInstalled(): void
    {
        file_put_contents($this->output, '');
        $item = new TaskRunFile($this->original);

        $result = $this->installer()->installNewVersion($item, $this->output);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty', $result->getMessage());
        self::assertSame(['the file the tool read', false, []], [file_get_contents($this->original), file_exists($this->output), glob($this->dir . '/trash/*')]);
    }

    public function testAnEmptyOutputIsNeverInstalledBesideEither(): void
    {
        file_put_contents($this->output, '');
        file_put_contents($this->dir . '/Episode.ass', 'the cover script it would replace');

        $result = $this->installer()->installBeside(new TaskRunFile($this->original), $this->output, $this->dir . '/Episode.ass');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty', $result->getMessage());
        self::assertSame('the cover script it would replace', file_get_contents($this->dir . '/Episode.ass'));
    }

    /** @return list<string> What the folder holds besides the original, by contents. */
    private function keptBeside(): array
    {
        $kept = [];
        foreach (glob($this->dir . '/*.mkv') ?: [] as $path) {
            if ($path !== $this->original && str_replace('\\', '/', $path) !== str_replace('\\', '/', $this->original)) {
                $kept[] = (string) file_get_contents($path);
            }
        }

        return $kept;
    }

    private function installer(?FileTransfer $transfer = null): FileInstaller
    {
        $sidecars = self::createStub(SidecarFiles::class);
        $sidecars->method('renameWith')->willReturn(Result::successWithArray([]));
        $sidecars->method('writeDown')->willReturn(Result::successWithInt(0));
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('getTrashFile')->willReturnCallback(fn(string $path): Result => Result::successWithString($this->dir . '/trash/' . basename($path)));
        $trash->method('getTrashVariantFile')->willReturnCallback(fn(string $path): Result => Result::successWithString($this->dir . '/trash/ORIGINAL.' . basename($path)));
        $trash->method('toTrashRelative')->willReturnCallback(static fn(string $path): string => basename($path));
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
            $transfer ?? FileTransferFactory::sameDevice(),
            OutputTempPaths::under($this->dir . '/.tmp'),
            FixedLongNameConfig::policy(),
            self::createStub(HlsSessionStopper::class),
        );
    }
}
