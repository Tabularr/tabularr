<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleExtractorUsingFfmpegTest extends TestCase
{
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SubtitleHelper&MockObject */
    private SubtitleHelper $subtitleHelper;

    /** @var CommandRunner&MockObject */
    private CommandRunner $execCommand;

    private SubtitleExtractorUsingFfmpeg $extractor;

    protected function setUp(): void
    {
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->subtitleHelper = $this->createMock(SubtitleHelper::class);
        $this->execCommand = $this->createMock(CommandRunner::class);
        $this->extractor = new SubtitleExtractorUsingFfmpeg(
            $this->resultHandler,
            $this->subtitleHelper,
            $this->execCommand,
            EmbeddedSubtitleReaderFactory::with($this->execCommand),
        );
    }

    // Empty tracks

    public function testExtractReturnsFailureForEmptyTracks(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $tracks = new SubtitleTrackCollection([]);

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
    }

    // execCommand failure

    public function testExtractReturnsFailureWhenExecCommandFails(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $track = $this->createTrack('/tmp/sub.srt');
        $tracks = new SubtitleTrackCollection([$track]);

        $this->execCommand->expects($this->once())->method('run')
            ->willReturn(Result::commandFailure('ffmpeg error'));
        $this->execCommand->method('output')->willReturn('Error details');

        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isCommandFailure());
    }

    public function testASourceThatCouldNotBeReadToItsEndIsAFailure(): void
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');
        $this->execCommand->method('run')->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('Error during demuxing: Input/output error');
        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([$this->createTrack('/tmp/sub.srt')]));

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('could not be read to its end', $result->getMessage());
    }

    /** The streams are read through the reader, whose log line says ffmpeg reads the whole file and why. */
    public function testTheStreamsAreReadThroughTheReader(): void
    {
        $logger = new SpyLogger();
        $extractor = new SubtitleExtractorUsingFfmpeg($this->resultHandler, $this->subtitleHelper, $this->execCommand, EmbeddedSubtitleReaderFactory::with($this->execCommand, $logger));
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');
        $this->execCommand->expects($this->once())->method('run')->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn('');

        $this->assertTrue($extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([$this->createTrack('/tmp/sub.srt')]))->isSuccess());
        $this->assertSame(
            ['Reading 1 subtitle track of /media/video.mp4 with ffmpeg over the whole file, because it is not a Matroska file.'],
            array_map(static fn(array $entry): mixed => $entry['message'], $logger->entries),
        );
    }

    // Successful extraction

    public function testExtractReturnsSuccessOnSuccessfulExec(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $track = $this->createTrack('/tmp/sub.srt');
        $tracks = new SubtitleTrackCollection([$track]);

        $this->execCommand->expects($this->once())->method('run')
            ->willReturn(Result::success());

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isSuccess());
    }

    // The argv, whole

    /**
     * The command is asserted as one argv list, not as fragments.
     *
     * A `stringContains('0:s:')` style check passes just as happily for `$index . '0:s:'`
     * as for `'0:s:' . $index`, both were surviving mutants here, and says nothing about
     * the ORDER of `-map`, the selector and the output path, which is the whole content of
     * an ffmpeg command line.
     */
    public function testArgvMapsEachTrackByItsOwnStreamIndex(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $tracks = new SubtitleTrackCollection([
            $this->createTrack('/tmp/sub_en.srt', 0),
            $this->createTrack('/tmp/sub_fr.srt', 2),
        ]);

        $argv = null;
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, $tracks)->isSuccess());

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', '/media/video.mp4',
            '-map', '0:s:0', '-c:s', 'copy', '/tmp/sub_en.srt',
            '-map', '0:s:2', '-c:s', 'copy', '/tmp/sub_fr.srt',
        ], $argv);
    }

    /**
     * The timed text of an MP4 and of a MOV, which MediaInfo calls `tx3g` in one and `text` in the
     * other, is converted to SubRip, because ffmpeg's SRT muxer refuses a copy of it.
     */
    #[TestWith(['tx3g'])]
    #[TestWith(['text'])]
    public function testTimedTextIsConvertedToSubRipAndOtherTracksAreCopied(string $timedText): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');
        $movText = $this->createTrack('/tmp/sub_en.srt', 0);
        $movText->setCodecId($timedText);
        $copied = $this->createTrack('/tmp/sub_fr.ass', 1);
        $copied->setCodecId('S_TEXT/ASS');

        $argv = null;
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([$movText, $copied]))->isSuccess());

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', '/media/video.mp4',
            '-map', '0:s:0', '-c:s', 'srt', '/tmp/sub_en.srt',
            '-map', '0:s:1', '-c:s', 'copy', '/tmp/sub_fr.ass',
        ], $argv);
    }

    /**
     * The regression the id read exists for: a FILTERED collection.
     *
     * `ExtractSubtitles` narrows by language and format before extracting, and
     * `SubtitleTrackCollection::filter()` reindexes. So the surviving track's position is
     * 0 while its stream is the file's third. Mapping by position extracted the first
     * subtitle stream into a filename carrying the third one's language, with ffmpeg
     * exiting 0 and nothing anywhere reporting a problem.
     */
    public function testArgvMapsTheRequestedStreamAfterTheCollectionWasFiltered(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $all = new SubtitleTrackCollection([
            $this->createTrack('/tmp/sub_en.srt', 0, 'en'),
            $this->createTrack('/tmp/sub_de.srt', 1, 'de'),
            $this->createTrack('/tmp/sub_fr.srt', 2, 'fr'),
        ]);
        $french = $all->filter(static fn(SubtitleTrack $t): bool => $t->getLanguage() === 'fr');
        $this->assertSame(1, $french->count());

        $argv = null;
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, $french)->isSuccess());

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', '/media/video.mp4',
            '-map', '0:s:2', '-c:s', 'copy', '/tmp/sub_fr.srt',
        ], $argv);
    }

    /**
     * `SubtitleTrackFromStreamsFactory` numbers each track by its place among the subtitle
     * streams and leaves out a stream it cannot write, so the collection it returns can begin
     * at a non-zero id with nothing filtered at all. That alignment is the reason the id is
     * authoritative, and reading the loop position discarded it.
     */
    public function testArgvHonorsAnIdGapLeftByASkippedTextTrack(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        // Stream 0 was an unresolvable text track; the factory skipped it and kept counting.
        $tracks = new SubtitleTrackCollection([$this->createTrack('/tmp/sub_en.srt', 1, 'en')]);

        $argv = null;
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, $tracks)->isSuccess());

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', '/media/video.mp4',
            '-map', '0:s:1', '-c:s', 'copy', '/tmp/sub_en.srt',
        ], $argv);
    }

    public function testFailureDeletesTempFilesBeforeReporting(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $tracks = new SubtitleTrackCollection([$this->createTrack('/tmp/sub.srt', 0)]);

        $this->execCommand->method('run')->willReturn(Result::commandFailure('boom'));
        $this->execCommand->method('output')->willReturn(str_repeat('x', 2_000));

        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles')
            ->with($taskRunFile, $tracks);

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isCommandFailure());
    }

    // Helpers

    private function createTrack(string $subtitlePath, int $id = 0, string $language = ''): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setLanguage($language);
        $track->setSubtitleFile(new \App\MediaProcessing\Subtitles\SubtitleFile(
            $subtitlePath,
            new \App\MediaProcessing\Subtitles\SubtitleCleanerFileData(),
        ));
        return $track;
    }
}
