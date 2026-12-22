<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\OutputTempPaths;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** {@see FileInstaller::installBeside()}: a new file beside the item, over the real engine. */
final class FileInstallerBesideTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('fileinstaller-beside');
        mkdir($this->dir . '/trash');
        file_put_contents($this->dir . '/Episode.en.srt', 'source');
        file_put_contents($this->dir . '/output.ass', 'new');
    }

    public function testAFreeNameTakesTheFileAndLeavesTheItemAlone(): void
    {
        $item = new TaskRunFile($this->dir . '/Episode.en.srt');

        $result = $this->installer()->installBeside($item, $this->dir . '/output.ass', $this->dir . '/Episode.en.ass');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('', $result->getValue());
        self::assertSame('new', file_get_contents($this->dir . '/Episode.en.ass'));
        self::assertFileDoesNotExist($this->dir . '/output.ass');
        self::assertSame('source', file_get_contents($this->dir . '/Episode.en.srt'));
        self::assertNull($item->getReplacement());
        self::assertNull($item->getItemDataValue('__trash_files'));
        self::assertSame([], array_values(array_diff(scandir($this->dir . '/trash') ?: [], ['.', '..'])));
    }

    public function testAFileAtTheNameGoesToTheTrashAndTheItemRecordsIt(): void
    {
        file_put_contents($this->dir . '/Episode.en.ass', 'earlier');
        $item = new TaskRunFile($this->dir . '/Episode.en.srt');

        $result = $this->installer()->installBeside($item, $this->dir . '/output.ass', $this->dir . '/Episode.en.ass');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->dir . '/trash/Episode.en.ass', str_replace('\\', '/', $result->getValue()));
        self::assertSame('earlier', file_get_contents($this->dir . '/trash/Episode.en.ass'));
        self::assertSame('new', file_get_contents($this->dir . '/Episode.en.ass'));
        self::assertNull($item->getReplacement());
        self::assertSame(
            [['role' => 'replaced', 'filename' => 'Episode.en.ass', 'track' => null, 'original_path' => \App\Core\Utils\PathNormalizer::normalize($this->dir . '/Episode.en.ass'), 'track_info' => null]],
            $item->getItemDataValue('__trash_files'),
        );
    }

    /**
     * An output that waits in Staged Files, whose text a person may have corrected there, stays at its
     * temp when its install fails, as a directory at its name makes it fail, so the next Accept can
     * place it. A run that installs at once keeps nothing of its failed output.
     */
    public function testAStagedOutputStaysAtItsTempWhenItsInstallFails(): void
    {
        mkdir($this->dir . '/Episode.en.ass');
        $item = new TaskRunFile($this->dir . '/Episode.en.srt');

        $kept = $this->installer()->installBeside($item, $this->dir . '/output.ass', $this->dir . '/Episode.en.ass', keepOutput: true);

        self::assertTrue($kept->isFailure());
        self::assertSame('new', @file_get_contents($this->dir . '/output.ass'));

        self::assertTrue($this->installer()->installBeside($item, $this->dir . '/output.ass', $this->dir . '/Episode.en.ass')->isFailure());
        self::assertFileDoesNotExist($this->dir . '/output.ass');
    }

    public function testADryRunAndTheItemsOwnNameAreRefused(): void
    {
        $item = new TaskRunFile($this->dir . '/Episode.en.srt');

        $sameName = $this->installer()->installBeside($item, $this->dir . '/output.ass', $this->dir . '/Episode.en.srt');
        $dryRun = $this->installer(true)->installBeside($item, $this->dir . '/output.ass', $this->dir . '/Episode.en.ass');

        self::assertTrue($sameName->isFailure());
        self::assertTrue($dryRun->isFailure());
        self::assertSame('source', file_get_contents($this->dir . '/Episode.en.srt'));
        self::assertFileDoesNotExist($this->dir . '/Episode.en.ass');
        self::assertSame('new', file_get_contents($this->dir . '/output.ass'));
    }

    private function installer(bool $dryRun = false): FileInstaller
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $logger = self::createStub(LoggerInterface::class);

        return new FileInstaller(
            FileTransferFactory::sidecarFiles(),
            new FlatTrashPathProvider(fn(): string => $this->dir . '/trash'),
            self::createStub(VersionTagEditor::class),
            self::createStub(VersionTagStyleFactory::class),
            $runOptions,
            $logger,
            new ResultHandler($logger),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('unused'),
            FixedLongNameConfig::policy(),
        );
    }
}
