<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Subtitles;

use App\Web\Http\Response;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Services\Subtitles\SubtitleFileLocator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\WaitingFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An external subtitle is read inside a library, as every file serve is, and an SRT file that
 * waits in Staged Files is read where its row says it waits, which Working File Location's Custom
 * Folder puts outside every library.
 */
final class SubtitleFileLocatorTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use CreatesTemporaryDirectories;

    public function testAWaitingFileInACustomFolderIsReadWhereItsRowSaysItWaits(): void
    {
        [$library, $waiting] = $this->folders();
        $staged = $this->createMock(StagedOutputLocator::class);
        $staged->expects(self::once())->method('waitingPath')->with(7, $waiting)->willReturn((string) realpath($waiting));
        $locator = new SubtitleFileLocator($this->sidecarLocator($library), new WaitingFiles([new WaitingSubtitleFile(7, 3, $waiting, $library . '/Show/Show.en.srt')]), $staged);

        self::assertInstanceOf(Response::class, $this->sidecarLocator($library)->locatePath($waiting, 'test'), 'The library rule alone refuses the file.');
        self::assertSame(realpath($waiting), $locator->locatePath($waiting, 'test'));
    }

    public function testAFileOutsideEveryLibraryThatNoRowNamesIsStillRefused(): void
    {
        [$library, $waiting] = $this->folders();
        $staged = $this->createMock(StagedOutputLocator::class);
        $staged->expects(self::never())->method('waitingPath');
        $locator = new SubtitleFileLocator($this->sidecarLocator($library), new WaitingFiles(), $staged);

        $refused = $locator->locatePath($waiting, 'test');

        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(403, $refused->getStatusCode());
    }

    public function testAWaitingFileThatItsRowNoLongerHoldsIsRefused(): void
    {
        [$library, $waiting] = $this->folders();
        $staged = self::createStub(StagedOutputLocator::class);
        $staged->method('waitingPath')->willReturn(null);
        $locator = new SubtitleFileLocator($this->sidecarLocator($library), new WaitingFiles([new WaitingSubtitleFile(7, 3, $waiting, $library . '/Show/Show.en.srt')]), $staged);

        $refused = $locator->locatePath($waiting, 'test');

        self::assertInstanceOf(Response::class, $refused);
        self::assertSame(403, $refused->getStatusCode());
    }

    public function testAFileInsideALibraryIsReadAsBefore(): void
    {
        [$library] = $this->folders();
        $beside = $library . '/Show/Show.en.srt';
        file_put_contents($beside, "1\n00:00:01,000 --> 00:00:02,000\nOne\n");
        $staged = $this->createMock(StagedOutputLocator::class);
        $staged->expects(self::never())->method('waitingPath');
        $locator = new SubtitleFileLocator($this->sidecarLocator($library), new WaitingFiles(), $staged);

        self::assertSame(realpath($beside), $locator->locatePath($beside, 'test'));
    }

    /** @return array{string, string} the library's folder, and a file waiting in a Custom Folder's .tmp outside it */
    private function folders(): array
    {
        $root = $this->createTemporaryDirectory('subtitle-file-locator');
        mkdir($root . '/library/Show', 0o777, true);
        mkdir($root . '/work/.tmp', 0o777, true);
        $waiting = $root . '/work/.tmp/Show.1a2b3c4d.srt';
        file_put_contents($waiting, "1\n00:00:01,000 --> 00:00:02,000\nOne\n");

        return [$root . '/library', $waiting];
    }
}
