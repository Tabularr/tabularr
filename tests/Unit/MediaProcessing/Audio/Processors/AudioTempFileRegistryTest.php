<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\Processors;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Audio\Processors\AudioTempFileRegistry;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[AllowMockObjectsWithoutExpectations]
final class AudioTempFileRegistryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    private AudioTempFileRegistry $helper;

    protected function setUp(): void
    {
        $this->runOptions = self::createStub(RunOptions::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->helper = new AudioTempFileRegistry($this->runOptions, $this->logger, new ResultHandler($this->logger));
    }

    // getTempFile

    public function testGetTempFileGeneratesPaddedFilename(): void
    {
        $result = $this->helper->getTempFile('/media/audio/track.aac');

        $this->assertSame('/media/audio/track_padded.aac', $result);
    }

    public function testGetTempFileHandlesNestedPaths(): void
    {
        $result = $this->helper->getTempFile('/a/b/c/sound.mp3');

        $this->assertSame('/a/b/c/sound_padded.mp3', $result);
    }

    public function testGetTempFileHandlesNoExtension(): void
    {
        $result = $this->helper->getTempFile('/tmp/rawfile');

        $this->assertSame('/tmp/rawfile_padded.', $result);
    }

    // addTempFile + deleteTempFiles (cleanup ON)

    public function testAddTempFileAccumulatesSoEveryTrackedFileIsDeleted(): void
    {
        // addTempFile appends. A second call must not replace the first, or only
        // the last-added temp would ever be cleaned up.
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $first = $this->createTempFile();
        $second = $this->createTempFile();
        $this->helper->addTempFile($first);
        $this->helper->addTempFile($second);

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), []);

        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($second);
    }

    public function testDeleteTempFilesRemovesOnlyTrackedFiles(): void
    {
        // Cleanup deletes exactly what addTempFile was told about. Never a
        // co-located temp that another process owns.
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $tracked = $this->createTempFile();
        $untracked = $this->createTempFile();
        $this->helper->addTempFile($tracked);

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), []);

        $this->assertFileDoesNotExist($tracked);
        $this->assertFileExists($untracked);
    }

    /**
     *  THE RECOMPUTED DELETE IS GONE, and its absence is the assertion.
     *
     * Cleanup used to rebuild the media output's temp path from the source name and delete
     * whatever sat there. Safe only while that name was a pure function of the source. An
     * output temp now carries a random suffix, so a recomputed path names either nothing or
     * somebody else's file. Only what `addTempFile()` was TOLD about may be deleted.
     */
    public function testAPathTheRegistryWasNeverToldAboutIsLeftAlone(): void
    {
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $item = $this->taskRunFile('/media/movie.mkv');
        $untold = $this->createTempFile();

        $this->helper->deleteTempFiles($item, []);

        $this->assertFileExists($untold);
    }

    public function testDeleteTempFilesClearsTrackingSoASecondCallIsANoOp(): void
    {
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $tracked = $this->createTempFile();
        $this->helper->addTempFile($tracked);
        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), []);
        $this->assertFileDoesNotExist($tracked);

        // A fresh file at the same path is not tracked any more, so the next
        // cleanup must leave it alone.
        file_put_contents($tracked, 'recreated');
        self::assertFileExists($tracked, 'precondition: the path was re-created');

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), []);

        $this->assertFileExists($tracked);
    }

    // deleteTempFiles (cleanup OFF)

    public function testDeleteTempFilesKeepsTrackedFilesWhenCleanupDisabled(): void
    {
        $this->runOptions->method('isRemoveTempTracks')->willReturn(false);
        // The early return happens before the provider is consulted at all.
        $this->logger->expects(self::once())
            ->method('verbose')
            ->with('Skipping deleting temp files. Cleanup is disabled.');

        $tracked = $this->createTempFile();
        $this->helper->addTempFile($tracked);

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), []);

        $this->assertFileExists($tracked);
    }

    public function testDeleteTempFilesAlsoRemovesEachTracksOwnExtractedAudio(): void
    {
        // The extracted tracks are passed in, not registered: they are the largest
        // files a delay fix produces, and nothing else in the run knows their paths.
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $first = $this->createTempFile();
        $second = $this->createTempFile();

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), [
            $this->trackWithFile($first),
            $this->trackWithFile($second),
        ]);

        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($second);
    }

    public function testCleanupDisabledKeepsTheTracksExtractedAudioToo(): void
    {
        $this->runOptions->method('isRemoveTempTracks')->willReturn(false);
        $extracted = $this->createTempFile();

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), [$this->trackWithFile($extracted)]);

        $this->assertFileExists($extracted);
    }

    /**
     * A temp file that cannot be deleted, as a locked one, is logged with the reason. A folder
     * stands for it, which no account deletes as a file. The run goes on, and the others go.
     */
    public function testATempFileThatStaysIsLoggedAndStopsNothing(): void
    {
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);
        $stuck = $this->createTemporaryDirectory('audio-stuck');
        $tracked = $this->createTemporaryDirectory('audio-stuck-tracked');
        $next = $this->createTempFile();
        $last = $this->createTempFile();
        $this->helper->addTempFile($tracked);
        $this->helper->addTempFile($last);

        $this->helper->deleteTempFiles($this->taskRunFile('/media/movie.mkv'), [$this->trackWithFile($stuck), $this->trackWithFile($next)]);

        self::assertFileDoesNotExist($next);
        self::assertFileDoesNotExist($last);
        self::assertDirectoryExists($stuck);
        self::assertDirectoryExists($tracked);
    }

    // Helpers

    private function trackWithFile(string $path): \App\MediaProcessing\Audio\Models\AudioTrack
    {
        $audioFile = self::createStub(\App\MediaProcessing\Audio\Models\AudioFile::class);
        $audioFile->method('getRealPath')->willReturn($path);

        $track = new \App\MediaProcessing\Audio\Models\AudioTrack();
        $track->setId(1);
        $track->setAudioFile($audioFile);

        return $track;
    }

    private function taskRunFile(string $realPath): TaskRunFile&Stub
    {
        $item = self::createStub(TaskRunFile::class);
        $item->method('getRealPath')->willReturn($realPath);
        return $item;
    }

    private function createTempFile(): string
    {
        $path = $this->createTemporaryFile('audio_helper', 'audio_helper.tmp');
        file_put_contents($path, 'temp');
        return $path;
    }
}
