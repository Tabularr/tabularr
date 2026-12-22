<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Subtitles\Embedding\AddedSubtitleTracks;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\MatroskaCovers;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteVerifier;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackProperties;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleInsertionPlanFactory;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\TrackRewriteFixtures;
use Tests\Support\UnreadSourceFactory;

#[AllowMockObjectsWithoutExpectations]
final class EmbeddedTrackRewriterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private CommandRunner&MockObject $runner;
    private ContainerLayoutReader&MockObject $reader;
    private OutputTempPathProvider&MockObject $tempPaths;
    private SubtitleHelper&MockObject $helper;
    private EmbeddedTrackRewriter $rewriter;
    private string $dir;
    private string $outputPath;
    private string $contentPath;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('rewrite');
        $this->outputPath = $this->dir . '/out.mkv';
        $this->contentPath = $this->dir . '/new.srt';
        file_put_contents($this->contentPath, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $this->runner = $this->createMock(CommandRunner::class);
        $this->reader = $this->createMock(ContainerLayoutReader::class);
        $this->tempPaths = $this->createMock(OutputTempPathProvider::class);
        $this->helper = $this->createMock(SubtitleHelper::class);
        $this->rewriter = new EmbeddedTrackRewriter(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->runner,
            $this->tempPaths,
            $this->helper,
            $this->reader,
            new RewriteCommandBuilder(ToolPaths::offPath()),
            new RewriteVerifier(),
            UnreadSourceFactory::reading(),
            new SubtitleInsertionPlanFactory(),
            new MatroskaCovers($this->runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), $this->tempPaths),
            new Mp4TrackLanguages(new LanguageUtils(), self::createStub(FfprobeClient::class)),
            \Tests\Support\Mp4DolbyVisionFactory::streamCopy(),
        );
    }

    public function testOnlyMatroskaAndTheMp4FamilyAreSupported(): void
    {
        $this->assertTrue($this->rewriter->supports('mkv'));
        $this->assertTrue($this->rewriter->supports('M4V'));
        $this->assertFalse($this->rewriter->supports('avi'));
    }

    public function testAnotherContainerIsRefusedBeforeAnythingRuns(): void
    {
        $this->reader->expects($this->never())->method('read');
        $this->runner->expects($this->never())->method('run');

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.avi'), [self::subtitleChange($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
        $this->assertStringContainsString('MKV, MP4, M4V, and MOV', $result->getMessage());
    }

    public function testAnUnreadableSourceFailsWithTheReadersAnswer(): void
    {
        $this->reader->expects($this->once())->method('read')->willReturn(Result::commandFailure('mkvmerge exploded'));
        $this->runner->expects($this->never())->method('run');

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.mkv'), [self::subtitleChange($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('mkvmerge exploded', $result->getMessage());
    }

    public function testAnMp4WithADataStreamIsRefused(): void
    {
        $json = TrackRewriteFixtures::json('mp4-mov-text.before');
        $json['chapters'] = [];
        $this->reader->method('read')->willReturn(ContainerLayout::fromFfprobeJson($json));
        $this->runner->expects($this->never())->method('run');

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.mp4'), [TrackRewrite::atSubtitleOrdinal(0)->withContent($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('data stream', $result->getMessage());
    }

    public function testAPlanForAnotherUidRunsNothing(): void
    {
        $this->reader->method('read')->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-interleaved.before')));
        $this->runner->expects($this->never())->method('run');
        $this->tempPaths->expects($this->never())->method('forSource');

        $result = $this->rewriter->rewrite(
            new TaskRunFile('/media/film.mkv'),
            [TrackRewrite::atStreamIndex(5, '1')->withContent($this->contentPath)],
        );

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('UID', $result->getMessage());
    }

    public function testAPlanThatChangesNothingIsANoOp(): void
    {
        $this->reader->method('read')->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-interleaved.before')));
        $this->runner->expects($this->never())->method('run');

        $result = $this->rewriter->rewrite(
            new TaskRunFile('/media/film.mkv'),
            [TrackRewrite::atStreamIndex(5)->withProperties(new TrackProperties(name: 'English'))],
        );

        $this->assertSame(ResultStatus::NoOp, $result->getStatus());
    }

    public function testAMissingReplacementFileFailsBeforeAnOutputIsClaimed(): void
    {
        $this->reader->method('read')->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-interleaved.before')));
        $this->tempPaths->expects($this->never())->method('forSource');

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.mkv'), [self::subtitleChange($this->dir . '/gone.srt')]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::FileNotFoundFailure, $result->getSubtype());
    }

    public function testAMatroskaRewriteWrapsRestoresAndRemuxesThenVerifiesTheOutput(): void
    {
        $this->reader->expects($this->exactly(2))->method('read')
            ->willReturnCallback(fn(string $path, ContainerFormat $format): Result => Result::successWithObject(
                TrackRewriteFixtures::layout($path === $this->outputPath ? 'mkv-interleaved.after' : 'mkv-interleaved.before'),
            ));
        $this->tempPaths->expects($this->once())->method('forSource')->with('/media/film.mkv', 'mkv')
            ->willReturn(Result::successWithString($this->outputPath));
        $this->helper->expects($this->once())->method('addTempFile')->with($this->outputPath);
        $this->helper->expects($this->once())->method('writePlaceholderIfEmpty')->with($this->contentPath)->willReturn(Result::success());
        // A run stopped by a signal removes only what is recorded, so the track file is while it is there.
        $this->tempPaths->expects($this->once())->method('recordWritten')->with($this->trackFile(5), '/media/film.mkv');
        $this->tempPaths->expects($this->once())->method('release')->with($this->trackFile(5));
        $programs = [];
        $this->runner->expects($this->exactly(3))->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$programs): Result {
                $programs[] = $command->program();
                $this->writeOutputs($command);
                return Result::success();
            });

        $video = new TaskRunFile('/media/film.mkv');
        $result = $this->rewriter->rewrite($video, [
            self::subtitleChange($this->contentPath),
            TrackRewrite::atStreamIndex(1)->withProperties(new TrackProperties(language: 'fr', default: true)),
        ]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame($this->outputPath, $result->getValue());
        $this->assertSame(['mkvmerge', 'mkvpropedit', 'mkvmerge'], $programs);
        $this->assertFileDoesNotExist($this->trackFile(5));
        // Track 5, the third subtitle track, got new text, and its text before is the same track
        // of the video the run read. Track 1 changed only its flags, so it holds no new text.
        $this->assertEquals([new WrittenSubtitleTrack(2, 'English', 'srt', 2, 'srt', true)], $video->writtenSubtitleTracks());
    }

    /** A rewrite that fails records no track, so a report never offers a track that was not written. */
    public function testAFailedRewriteRecordsNoTrack(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->readBeforeThenAfter('mkv-interleaved', 'mkv-interleaved.before');
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $this->runner->method('run')->willReturn(Result::commandFailure('exit 2'));

        $video = new TaskRunFile('/media/film.mkv');
        $this->assertTrue($this->rewriter->rewrite($video, [self::subtitleChange($this->contentPath)])->isFailure());

        $this->assertSame([], $video->writtenSubtitleTracks());
    }

    /** Blank cues never stand in for a track that could not be read. */
    public function testATrackThatCannotBeReadFailsTheVideoBeforeAnyToolRuns(): void
    {
        $this->reader->method('read')->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-interleaved.before')));
        $this->helper->expects($this->once())->method('writePlaceholderIfEmpty')->willReturn(Result::fileSystemFailure('The subtitle could not be read'));
        $this->runner->expects($this->never())->method('run');

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.mkv'), [self::subtitleChange($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertSame('The subtitle could not be read', $result->getMessage());
    }

    /** mkvmerge ends with a warning and FFmpeg with 0, and the tracks they copied are cut short. */
    #[TestWith(['mkv', 'This usually indicates a damaged file structure. The file will not be processed further.'])]
    #[TestWith(['mp4', 'Error during demuxing: Input/output error'])]
    public function testASourceThatCouldNotBeReadToItsEndDiscardsTheOutput(string $extension, string $output): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $layout = TrackRewriteFixtures::layout($extension === 'mkv' ? 'mkv-interleaved.before' : 'mp4-mov-text.before');
        $this->reader->expects($this->once())->method('read')->willReturn(Result::successWithObject($layout));
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $released = $this->releasedPaths();
        $this->runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->writeOutputs($command);
            file_put_contents($this->outputPath, 'half of the film');

            return Result::success();
        });
        $this->runner->method('output')->willReturn($output);

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.' . $extension), [TrackRewrite::atSubtitleOrdinal(0)->withContent($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('could not be read to its end', $result->getMessage());
        $this->assertFileDoesNotExist($this->outputPath);
        $this->assertSame($extension === 'mkv' ? [$this->trackFile(1), $this->outputPath] : [$this->outputPath], $released->getArrayCopy());
    }

    public function testAFailedRemuxDiscardsTheOutputAndTheTrackFile(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->reader->method('read')->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-interleaved.before')));
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $released = $this->releasedPaths();
        $this->runner->method('returnCode')->willReturn(2);
        $this->runner->method('output')->willReturn('Error: no space left');
        $this->runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->writeOutputs($command);
            return $command->argv()[2] === $this->outputPath ? Result::commandFailure('mkvmerge failed with exit code 2: Error: no space left') : Result::success();
        });

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.mkv'), [self::subtitleChange($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::CommandFailure, $result->getSubtype());
        $this->assertStringContainsString('Writing the rewritten file failed: mkvmerge failed with exit code 2: Error: no space left', $result->getMessage());
        $this->assertFileDoesNotExist($this->outputPath);
        $this->assertSame([$this->trackFile(5), $this->outputPath], $released->getArrayCopy());
        $this->assertFileDoesNotExist($this->trackFile(5));
    }

    public function testAnOutputThatFailsVerificationIsDiscarded(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->readBeforeThenAfter('mkv-interleaved', 'mkv-ass-first.after');
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $released = $this->releasedPaths();
        $this->runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->writeOutputs($command);
            return Result::success();
        });

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.mkv'), [self::subtitleChange($this->contentPath)]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::UnexpectedValueFailure, $result->getSubtype());
        $this->assertFileDoesNotExist($this->outputPath);
        $this->assertSame([$this->trackFile(5), $this->outputPath], $released->getArrayCopy());
    }

    public function testAnMp4RewriteIsOneFfmpegRunIntoAnOutputOfTheSameContainer(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->outputPath = $this->dir . '/out.mp4';
        $this->readBeforeThenAfter('mp4-mov-text');
        $this->tempPaths->expects($this->once())->method('forSource')->with('/media/film.m4v', null)
            ->willReturn(Result::successWithString($this->outputPath));
        $this->runner->expects($this->once())->method('run')
            ->with($this->callback(static fn(CommandLine $command): bool => $command->program() === 'ffmpeg'
                // The source is Dolby Vision, whose record FFmpeg writes into an MP4 only when told to.
                && ($command->argv()[(int) array_search('-strict', $command->argv(), true) + 1] ?? '') === 'unofficial'
                && array_slice($command->argv(), -3, 2) === ['-f', 'mp4']))
            ->willReturnCallback(function (CommandLine $command): Result {
                file_put_contents((string) array_last($command->argv()), 'mp4');
                return Result::success();
            });

        $result = $this->rewriter->rewrite(new TaskRunFile('/media/film.m4v'), [TrackRewrite::atSubtitleOrdinal(0)->withContent($this->contentPath)]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame($this->outputPath, $result->getValue());
    }

    /**
     * A MOV holding a track in a language QuickTime's table lacks, such as Filipino, would be written
     * with the language lost and refused by the check of the output, so the rewrite and an addition
     * skip it with the reason before an output is claimed or a tool runs, at Info, and a dry run asks
     * the same question.
     */
    public function testAMovThatWouldLoseALanguageIsSkippedBeforeAnythingIsWritten(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->reader->method('read')->willReturn(Result::successWithObject(self::movWithFilipinoAudio()));
        $this->tempPaths->expects($this->never())->method('forSource');
        $this->runner->expects($this->never())->method('run');
        $video = new TaskRunFile('/media/film.mov');

        $rewritten = $this->rewriter->rewrite($video, [TrackRewrite::atSubtitleOrdinal(0)->withContent($this->contentPath)]);
        $added = $this->rewriter->addBeside($video, [new SubtitleTrackAddition(TrackRewrite::atSubtitleOrdinal(0), $this->contentPath, 'English (Converted)')]);
        $checked = $this->rewriter->checkInADryRun($video);

        self::assertTrue($rewritten->isFailure() && $added->isFailure() && $checked->isFailure());
        foreach (['rewrite' => $rewritten, 'addition' => $added, 'dry run' => $checked] as $what => $result) {
            self::assertSame('A MOV file cannot hold the language code "fil". Convert this video to MKV first', MovLanguageRefusal::in($result)?->getMessage(), $what);
            self::assertSame(LogLevel::Info, $result->getLogLevel(), $what);
        }
    }

    /** An MP4 holds Filipino, so its dry run is asked nothing and reads nothing. */
    public function testADryRunOfAnMp4ReadsNothing(): void
    {
        $this->reader->expects($this->never())->method('read');

        self::assertTrue($this->rewriter->checkInADryRun(new TaskRunFile('/media/film.mp4'))->isSuccess());
    }

    /** A MOV whose tracks QuickTime's table holds passes the dry run's question. */
    public function testADryRunOfAMovWhoseLanguagesItHoldsPasses(): void
    {
        $this->reader->method('read')->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mp4-mov-text.before')));

        self::assertTrue($this->rewriter->checkInADryRun(new TaskRunFile('/media/film.mov'))->isSuccess());
    }

    /**
     * A Matroska file mkvmerge cannot read whole, which the reader gives back read with ffprobe, is
     * written with one ffmpeg run, after one that takes its cover out to attach it again, and its
     * output is read with ffprobe and proved against the plan. The cover's file is removed.
     */
    public function testAMatroskaFileMkvMergeCannotReadWholeIsWrittenWithFfmpegAndProvedWithFfprobe(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->reader->expects($this->once())->method('read')->with('/media/film.mkv', ContainerFormat::Matroska, true)
            ->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-dvb-ffprobe.before')));
        $this->reader->expects($this->once())->method('readWithFfprobe')->with($this->outputPath)
            ->willReturn(Result::successWithObject(TrackRewriteFixtures::layout('mkv-dvb-ffprobe.after')));
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $this->tempPaths->expects($this->once())->method('recordWritten')->with(TempDirectoryNames::besideWaiting($this->outputPath, '.cover0.jpg'), '/media/film.mkv');
        $this->tempPaths->expects($this->once())->method('release')->with(TempDirectoryNames::besideWaiting($this->outputPath, '.cover0.jpg'));
        $muxes = [];
        $this->runner->expects($this->exactly(2))->method('run')
            ->willReturnCallback(function (CommandLine $command) use (&$muxes): Result {
                $muxes[] = $command->argv();
                file_put_contents((string) array_last($command->argv()), 'written');

                return Result::success();
            });
        $video = new TaskRunFile('/media/film.mkv');

        $result = $this->rewriter->rewrite($video, [TrackRewrite::atSubtitleOrdinal(2)->withContent($this->contentPath)]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame($this->outputPath, $result->getValue());
        $cover = TempDirectoryNames::besideWaiting($this->outputPath, '.cover0.jpg');
        $this->assertSame(['ffmpeg', '-y', '-i', '/media/film.mkv', '-map', '0:6', '-c', 'copy', '-frames:v', '1', '-f', 'image2', $cover], $muxes[0]);
        $this->assertSame(['-attach', $cover, '-metadata:s:t:1', 'mimetype=image/jpeg', '-metadata:s:t:1', 'filename=cover.jpg', '-f', 'matroska', $this->outputPath], array_slice($muxes[1], -9));
        $this->assertFileDoesNotExist($cover);
        $this->assertCount(1, $video->writtenSubtitleTracks());
    }

    /** One mkvmerge run adds the new track after its source, and the output is read back against the plan. */
    public function testATrackAddedBesideItsSourceIsOneMuxThatIsVerified(): void
    {
        $this->helper->expects($this->once())->method('writePlaceholderIfEmpty')->with($this->contentPath)->willReturn(Result::success());
        $this->reader->expects($this->exactly(2))->method('read')
            ->willReturnCallback(fn(string $path): Result => Result::successWithObject(
                $path === $this->outputPath ? self::withAddedTrack('English (Converted from ASS)') : TrackRewriteFixtures::layout('mkv-interleaved.before'),
            ));
        $this->tempPaths->expects($this->once())->method('forSource')->with('/media/film.mkv', 'mkv')->willReturn(Result::successWithString($this->outputPath));
        $commands = [];
        $this->runner->expects($this->once())->method('run')->willReturnCallback(function (CommandLine $command) use (&$commands): Result {
            $commands[] = $command->argv();
            $this->writeOutputs($command);

            return Result::success();
        });

        $video = new TaskRunFile('/media/film.mkv');
        $result = $this->rewriter->addBeside($video, [
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(5, '2805634150003268186'), $this->contentPath, 'English (Converted from ASS)'),
        ]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        // Track 5 is the third subtitle track, so the new track is the fourth, right after it.
        $this->assertEquals(new AddedSubtitleTracks($this->outputPath, [['ordinal' => 3, 'sourceOrdinal' => 2]]), $result->getValue());
        $this->assertSame(['--track-order', '0:0,0:1,0:2,0:3,0:4,0:5,1:0'], array_slice($commands[0], -2));
        // The track it was made from stays beside it in the same video.
        $this->assertEquals([new WrittenSubtitleTrack(3, 'English (Converted from ASS)', 'srt', 2, 'srt', false)], $video->writtenSubtitleTracks());
    }

    /** A track read from an image-based track has no text before it, so nothing is compared with it. */
    public function testATrackAddedBesideAnImageBasedTrackHasNoTextBefore(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->reader->method('read')->willReturnCallback(fn(string $path): Result => Result::successWithObject(
            $path === $this->outputPath ? self::withAddedTrackAfter(1, 'English (Converted from PGS)') : TrackRewriteFixtures::layout('mkv-interleaved.before'),
        ));
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $this->runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->writeOutputs($command);

            return Result::success();
        });

        $video = new TaskRunFile('/media/film.mkv');
        $result = $this->rewriter->addBeside($video, [
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(1), $this->contentPath, 'English (Converted from PGS)'),
        ]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertEquals([new WrittenSubtitleTrack(1, 'English (Converted from PGS)', 'srt')], $video->writtenSubtitleTracks());
    }

    /** A mux whose output lacks the new track is discarded rather than handed on. */
    public function testAnAdditionTheOutputDoesNotHoldIsDiscarded(): void
    {
        $this->helper->method('writePlaceholderIfEmpty')->willReturn(Result::success());
        $this->readBeforeThenAfter('mkv-interleaved', 'mkv-interleaved.before');
        $this->tempPaths->method('forSource')->willReturn(Result::successWithString($this->outputPath));
        $released = $this->releasedPaths();
        $this->runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->writeOutputs($command);

            return Result::success();
        });

        $result = $this->rewriter->addBeside(new TaskRunFile('/media/film.mkv'), [
            new SubtitleTrackAddition(TrackRewrite::atStreamIndex(5), $this->contentPath, 'English (Converted from ASS)'),
        ]);

        $this->assertTrue($result->isFailure());
        $this->assertSame(ResultSubtype::UnexpectedValueFailure, $result->getSubtype());
        $this->assertFileDoesNotExist($this->outputPath);
        $this->assertSame([$this->outputPath], $released->getArrayCopy());
    }

    public function testAnAdditionWithNothingToAddIsANoOp(): void
    {
        $this->reader->expects($this->never())->method('read');
        $this->runner->expects($this->never())->method('run');

        $this->assertSame(ResultStatus::NoOp, $this->rewriter->addBeside(new TaskRunFile('/media/film.mkv'), [])->getStatus());
    }

    /** The layout of mkv-interleaved.before with an SRT track added after track 5, as mkvmerge would write it. */
    private static function withAddedTrack(string $name): ContainerLayout
    {
        $json = TrackRewriteFixtures::json('mkv-interleaved.before');
        $tracks = $json['tracks'];
        self::assertIsArray($tracks);
        $added = $tracks[5];
        self::assertIsArray($added);
        $added['id'] = 6;
        self::assertIsArray($added['properties']);
        $added['properties']['uid'] = '1234567890';
        $added['properties']['track_name'] = $name;
        $added['properties']['default_track'] = false;
        $tracks[] = $added;
        $json['tracks'] = $tracks;

        return TrackRewriteFixtures::parse($json);
    }

    /**
     * The layout of mkv-interleaved.before with an SRT track added right after track `$after`, as
     * mkvmerge would write it, every track numbered again in file order.
     */
    private static function withAddedTrackAfter(int $after, string $name): ContainerLayout
    {
        $json = TrackRewriteFixtures::json('mkv-interleaved.before');
        $tracks = $json['tracks'];
        self::assertIsArray($tracks);
        $added = $tracks[5];
        self::assertIsArray($added);
        self::assertIsArray($added['properties']);
        $added['properties']['uid'] = '1234567890';
        $added['properties']['track_name'] = $name;
        $added['properties']['default_track'] = false;
        array_splice($tracks, $after + 1, 0, [$added]);
        foreach ($tracks as $id => $track) {
            self::assertIsArray($track);
            $track['id'] = $id;
            $tracks[$id] = $track;
        }
        $json['tracks'] = $tracks;

        return TrackRewriteFixtures::parse($json);
    }

    /**
     * The names the run gave back, in their order.
     *
     * @return \ArrayObject<int, string>
     */
    private function releasedPaths(): \ArrayObject
    {
        $released = new \ArrayObject();
        $this->tempPaths->method('release')->willReturnCallback(static function (string $path) use ($released): void {
            $released->append($path);
        });

        return $released;
    }

    /** The MP4 fixture with a second audio track in Filipino, as another program can write it into a MOV. */
    private static function movWithFilipinoAudio(): ContainerLayout
    {
        $json = TrackRewriteFixtures::json('mp4-mov-text.before');
        \assert(is_array($json['streams'] ?? null));
        $json['streams'][] = ['index' => count($json['streams']), 'codec_name' => 'aac', 'codec_type' => 'audio', 'disposition' => ['default' => 0], 'tags' => ['language' => 'fil']];

        return TrackRewriteFixtures::parse($json, true);
    }

    private static function subtitleChange(string $contentPath): TrackRewrite
    {
        return TrackRewrite::atStreamIndex(5, '2805634150003268186')->withContent($contentPath);
    }

    private function readBeforeThenAfter(string $fixture, ?string $after = null): void
    {
        $this->reader->method('read')->willReturnCallback(
            fn(string $path): Result => Result::successWithObject(
                TrackRewriteFixtures::layout($path === $this->outputPath ? ($after ?? $fixture . '.after') : $fixture . '.before'),
            ),
        );
    }

    /** Writes the file an mkvmerge call names after `-o`, as the tool would. */
    private function writeOutputs(CommandLine $command): void
    {
        $argv = $command->argv();
        if ($command->program() === 'mkvmerge' && ($argv[1] ?? '') === '-o') {
            file_put_contents($argv[2], 'mkv');
        }
    }

    /** The file a replacement track is wrapped in, beside the output under a name no server reads. */
    private function trackFile(int $index): string
    {
        return TempDirectoryNames::besideWaiting($this->outputPath, '.track' . $index . '.mkv');
    }
}
