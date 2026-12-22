<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction;

use Tests\Support\Subtitles\EmbeddedSubtitleReaderFactory;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

#[AllowMockObjectsWithoutExpectations]
final class SubtitleExtractorUsingMkvMergeTest extends TestCase
{
    /** @var ResultHandler&Stub */
    private ResultHandler $resultHandler;

    /** @var SubtitleHelper&MockObject */
    private SubtitleHelper $subtitleHelper;

    /** @var CommandRunner&MockObject */
    private CommandRunner $execCommand;

    private SubtitleExtractorUsingMkvMerge $extractor;

    protected function setUp(): void
    {
        $this->resultHandler = self::createStub(ResultHandler::class);
        $this->subtitleHelper = $this->createMock(SubtitleHelper::class);
        $this->execCommand = $this->createMock(CommandRunner::class);
        $this->extractor = new SubtitleExtractorUsingMkvMerge(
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

    #[\PHPUnit\Framework\Attributes\TestWith(['S_TEXT/UTF8', 'This usually indicates a damaged file structure. The file will not be processed further.'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['D_WEBVTT/SUBTITLES', 'Error during demuxing: Input/output error'])]
    public function testASourceThatCouldNotBeReadToItsEndIsAFailure(string $codec, string $output): void
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');
        $this->execCommand->method('run')->willReturn(Result::success());
        $this->execCommand->method('output')->willReturn($output);
        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([$this->createTrack(1, $codec, '/tmp/sub')]));

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('could not be read to its end', $result->getMessage());
    }

    // WebVTT codec routes to ffmpeg path

    public function testExtractUsesFfmpegPathForWebVttCodec(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mp4');

        $track = $this->createTrack(1, 'D_WEBVTT/SUBTITLES', '/tmp/sub.vtt');
        $tracks = new SubtitleTrackCollection([$track]);

        // ffmpeg path includes -map 0:s:... option, not mkvextract
        $this->execCommand->expects($this->once())->method('run')
            ->with($this->commandRunning('ffmpeg'))
            ->willReturn(Result::success());

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isSuccess());
    }

    // Non-WebVTT codec routes to mkvextract path

    public function testExtractUsesMkvExtractPathForNonWebVttCodec(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $track = $this->createTrack(1, 'S_TEXT/UTF8', '/tmp/sub.srt');
        $tracks = new SubtitleTrackCollection([$track]);

        $this->execCommand->expects($this->once())->method('run')
            ->with($this->commandRunning('mkvextract'))
            ->willReturn(Result::success());

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isSuccess());
    }

    // execCommand failure

    public function testExtractReturnsFailureWhenExecFails(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $track = $this->createTrack(1, 'S_TEXT/UTF8', '/tmp/sub.srt');
        $tracks = new SubtitleTrackCollection([$track]);

        $this->execCommand->expects($this->once())->method('run')
            ->willReturn(Result::commandFailure('extraction error'));
        $this->execCommand->method('output')->willReturn('Error output');

        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles');

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isCommandFailure());
    }

    // The argv, whole

    /**
     * mkvextract's argv, asserted as one list.
     *
     * `<id>:<path>` is a single argument built from three fragments, and every
     * `ConcatOperandRemoval`/`Concat` mutant of it. `':' . $path`, `$id . ':'`,
     * `$id . $path`. Survived a `program() === 'mkvextract'` check, which is all this
     * file used to claim about the command.
     */
    public function testMkvExtractArgvNamesEachTrackByIdAndDestination(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $tracks = new SubtitleTrackCollection([
            $this->createTrack(2, 'S_TEXT/UTF8', '/tmp/sub_en.srt'),
            $this->createTrack(4, 'S_TEXT/ASS', '/tmp/sub_de.ass'),
        ]);

        $argv = $this->captureArgv($taskRunFile, $tracks);

        $this->assertSame([
            'mkvextract',
            'tracks', '/media/video.mkv',
            '2:/tmp/sub_en.srt',
            '4:/tmp/sub_de.ass',
        ], $argv);
    }

    /**
     * The ffmpeg fallback addresses the stream by the track's own id.
     *
     * These tracks carry mkvmerge's container-global track id, and on Matroska that id IS
     * ffmpeg's absolute stream index. Measured on a three-subtitle file whose subtitles
     * are ids 2/3/4: `-map 0:3` yields the same track `mkvextract tracks 3:` does. Reading
     * the loop position instead made the selector mean "the Nth subtitle stream", which is
     * a different number the moment the collection has been filtered.
     */
    public function testFfmpegFallbackArgvMapsTheStreamTheTrackNames(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $tracks = new SubtitleTrackCollection([
            $this->createTrack(2, 'D_WEBVTT/SUBTITLES', '/tmp/sub_en.vtt'),
            $this->createTrack(4, 'D_WEBVTT/SUBTITLES', '/tmp/sub_de.vtt'),
        ]);

        $argv = $this->captureArgv($taskRunFile, $tracks);

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', '/media/video.mkv',
            '-map', '0:2', '-c:s', 'copy', '/tmp/sub_en.vtt',
            '-map', '0:4', '-c:s', 'copy', '/tmp/sub_de.vtt',
        ], $argv);
    }

    /**
     * The regression: `ExtractSubtitles` filters by language before extracting, and
     * `SubtitleTrackCollection::filter()` reindexes. Position 0 then addressed the file's
     * first subtitle stream while the filename said the third one's language.
     */
    public function testFfmpegFallbackArgvSurvivesAFilteredCollection(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $all = new SubtitleTrackCollection([
            $this->createTrack(2, 'D_WEBVTT/SUBTITLES', '/tmp/sub_en.vtt', 'en'),
            $this->createTrack(3, 'D_WEBVTT/SUBTITLES', '/tmp/sub_de.vtt', 'de'),
            $this->createTrack(4, 'D_WEBVTT/SUBTITLES', '/tmp/sub_fr.vtt', 'fr'),
        ]);
        $french = $all->filter(static fn(SubtitleTrack $t): bool => $t->getLanguage() === 'fr');

        $argv = $this->captureArgv($taskRunFile, $french);

        $this->assertSame([
            'ffmpeg',
            '-y', '-i', '/media/video.mkv',
            '-map', '0:4', '-c:s', 'copy', '/tmp/sub_fr.vtt',
        ], $argv);
    }

    /**
     * A mixed collection runs mkvextract over the non-WebVTT tracks and ffmpeg over the
     * WebVTT ones. ffmpeg has no VobSub muxer, so routing the whole collection through it
     * failed every extraction that also held an `.idx` track.
     */
    public function testAMixedCollectionRunsEachToolOverItsOwnTracks(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $tracks = new SubtitleTrackCollection([
            $this->createTrack(2, 'S_VOBSUB', '/tmp/sub_en.idx'),
            $this->createTrack(3, 'D_WEBVTT/SUBTITLES', '/tmp/sub_de.vtt'),
            $this->createTrack(4, 'S_TEXT/UTF8', '/tmp/sub_fr.srt'),
        ]);

        $argvs = [];
        $this->execCommand->expects($this->exactly(2))->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argvs): Result {
                $argvs[] = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, $tracks)->isSuccess());
        $this->assertSame([
            [
                'mkvextract',
                'tracks', '/media/video.mkv',
                '2:/tmp/sub_en.idx',
                '4:/tmp/sub_fr.srt',
            ],
            [
                'ffmpeg',
                '-y', '-i', '/media/video.mkv',
                '-map', '0:3', '-c:s', 'copy', '/tmp/sub_de.vtt',
            ],
        ], $argvs);
    }

    /** A failed first tool stops the second and removes every track's temp file. */
    public function testAMixedCollectionStopsAfterTheFirstFailure(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $tracks = new SubtitleTrackCollection([
            $this->createTrack(2, 'S_TEXT/UTF8', '/tmp/sub_en.srt'),
            $this->createTrack(3, 'D_WEBVTT/SUBTITLES', '/tmp/sub_de.vtt'),
        ]);

        $this->execCommand->expects($this->once())->method('run')
            ->with($this->commandRunning('mkvextract'))
            ->willReturn(Result::commandFailure('boom'));
        $this->execCommand->method('output')->willReturn('mkvextract said no');
        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles')
            ->with($taskRunFile, $tracks);

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, $tracks)->isCommandFailure());
    }

    public function testFfmpegFallbackFailureDeletesTempFiles(): void
    {
        /** @var TaskRunFile&MockObject $taskRunFile */
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/video.mkv');

        $tracks = new SubtitleTrackCollection([
            $this->createTrack(2, 'D_WEBVTT/SUBTITLES', '/tmp/sub.vtt'),
        ]);

        $this->execCommand->method('run')->willReturn(Result::commandFailure('boom'));
        $this->execCommand->method('output')->willReturn('ffmpeg said no');
        $this->subtitleHelper->expects($this->once())->method('deleteTempFiles')
            ->with($taskRunFile, $tracks);

        $result = $this->extractor->extractSubtitles($taskRunFile, $tracks);

        $this->assertTrue($result->isCommandFailure());
    }

    /**
     * @return list<string>
     */
    private function captureArgv(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): array
    {
        $argv = [];
        $this->execCommand->expects($this->once())->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$argv): Result {
                $argv = $command->argv();
                return Result::success();
            });

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, $tracks)->isSuccess());

        return $argv;
    }

    // Helpers

    /**
     * 694 7: the tracks of an MKV whose clock starts at 10:00 are written from 0 for a file beside
     * the video. mkvmerge copies the chosen tracks into a temporary MKV, each moved back by the start
     * in whole milliseconds, which lab guest 1374's mkvmerge 82 took for line 1 from 10:03.000 to
     * 0:03.021, and mkvextract reads them from it under the numbers mkvmerge gave them there.
     */
    public function testTheTracksOfAClockThatStartsLateAreWrittenFromZero(): void
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/cut.mkv');
        $commands = [];
        $this->execCommand->method('run')->willReturnCallback(static function (CommandLine $command) use (&$commands): Result {
            $commands[] = [$command->program(), ...$command->argv()];

            return Result::success();
        });
        $this->execCommand->method('output')->willReturn('');

        $result = $this->extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([
            $this->createTrack(5, 'S_TEXT/ASS', '/tmp/cut_track5.ass'),
            $this->createTrack(2, 'S_TEXT/UTF8', '/tmp/cut_track2.srt'),
        ]), 599.979);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(2, $commands);
        $this->assertSame('mkvmerge', $commands[0][0]);
        $this->assertSame(['-q', '-o', '/tmp/cut_track5.ass.from-zero.mkv', '-D', '-A', '-B', '-M', '--no-chapters', '--no-global-tags', '--subtitle-tracks', '2,5', '--sync', '2:-599979', '--sync', '5:-599979', '/media/cut.mkv'], array_slice($commands[0], 2));
        $this->assertSame('mkvextract', $commands[1][0]);
        $this->assertSame(['tracks', '/tmp/cut_track5.ass.from-zero.mkv', '1:/tmp/cut_track5.ass', '0:/tmp/cut_track2.srt'], array_slice($commands[1], 2));
    }

    /** A track whose MKV clock starts at 0 is extracted from the MKV as it is. */
    public function testATrackOfAClockFromZeroIsExtractedFromTheMkv(): void
    {
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn('/media/film.mkv');
        $this->execCommand->expects($this->once())->method('run')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->program() === 'mkvextract' && in_array('/media/film.mkv', $command->argv(), true)))
            ->willReturn(Result::success());

        $this->assertTrue($this->extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([$this->createTrack(2, 'S_TEXT/UTF8', '/tmp/film_track2.srt')]))->isSuccess());
    }

    /**
     * The track is read through the reader, which takes it by the MKV's index, so mkvextract never
     * runs and the file is what mkvextract wrote on the lab guest.
     */
    public function testAnMkvTrackIsReadThroughTheReaderByItsIndex(): void
    {
        $fixtures = __DIR__ . '/../../../../Fixtures/EmbeddedSubtitles/';
        $folder = sys_get_temp_dir() . '/reader-' . bin2hex(random_bytes(4));
        mkdir($folder);
        $file = $folder . '/track2.sup';
        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn($fixtures . 'fixture.mkv');
        $this->execCommand->expects($this->never())->method('run');

        try {
            $result = $this->extractor->extractSubtitles($taskRunFile, new SubtitleTrackCollection([$this->createTrack(2, 'S_HDMV/PGS', $file)]));

            $this->assertTrue($result->isSuccess(), $result->getMessage());
            $this->assertSame(file_get_contents($fixtures . 't2.sup'), file_get_contents($file));
        } finally {
            @unlink($file);
            @rmdir($folder);
        }
    }

    private function createTrack(int $id, string $codecId, string $subtitlePath, string $language = ''): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setId($id);
        $track->setCodecId($codecId);
        $track->setLanguage($language);
        $track->setSubtitleFile(new SubtitleFile($subtitlePath, new SubtitleCleanerFileData()));
        return $track;
    }

    /**
     * Matches a {@see CommandLine} whose program is $tool.
     *
     * Replaces `stringContains('mkvextract')` on the command string, which could no
     * longer apply (the argument is a CommandLine) and was also the weaker claim: it
     * matched the name appearing anywhere at all, including inside a file path.
     *
     * @return Callback<CommandLine>
     */
    private function commandRunning(string $tool): Callback
    {
        return self::callback(
            static fn(CommandLine $command): bool => $command->program() === $tool,
        );
    }

}
