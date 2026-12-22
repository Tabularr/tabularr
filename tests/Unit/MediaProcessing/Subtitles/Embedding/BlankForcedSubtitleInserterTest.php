<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Embedding\BlankForcedSubtitleInserter;
use App\MediaProcessing\Subtitles\Embedding\BlankSubtitleFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayout;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerLayoutReader;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerTrack;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\MatroskaCovers;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteCommandBuilder;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\RewriteVerifier;
use App\MediaProcessing\Subtitles\Embedding\SubtitleInsertionPlanFactory;
use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;
use Tests\Support\TrackRewriteFixtures;
use Tests\Support\UnreadSourceFactory;

/** Covers verified output ownership and cleanup when the mux or verification fails. */
final class BlankForcedSubtitleInserterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * A warning exit reaches the inserter as a success, because CommandRunner reports
     * MKVToolNix's exit 1 that way.
     *
     * @return iterable<string, array{bool, bool, int, bool, 4?: string}>
     */
    public static function outcomes(): iterable
    {
        yield 'verified mux' => [true, true, 0, true];
        yield 'verified warning' => [true, true, 1, true];
        yield 'failed mux' => [false, true, 2, false];
        yield 'dropped track' => [true, false, 0, false];
        yield 'source that could not be read to its end' => [true, true, 1, false, 'This usually indicates a damaged file structure. The file will not be processed further.'];
    }

    #[DataProvider('outcomes')]
    public function testOutputIsReturnedOnlyAfterVerification(bool $muxSuccess, bool $matches, int $exitCode, bool $expectedSuccess, string $toolOutput = 'tool message'): void
    {
        $dir = $this->createTemporaryDirectory('blank-forced');
        $output = $dir . '/output.mkv';
        $layout = TrackRewriteFixtures::layout('mkv-interleaved.before');
        $temp = self::createStub(TempPathProvider::class);
        $temp->method('getProcessTempDir')->willReturn($dir);
        $outputPaths = self::createMock(OutputTempPathProvider::class);
        $outputPaths->expects(self::once())->method('forSource')->willReturn(Result::successWithString($output));
        $outputPaths->expects($expectedSuccess ? self::never() : self::once())->method('release')->with($output);
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($output, $muxSuccess): Result {
            $paths = array_values(array_filter($command->argv(), static fn(string $arg): bool => str_ends_with($arg, '.srt')));
            self::assertCount(1, $paths);
            self::assertSame(BlankSubtitleFormat::Srt->contents(), file_get_contents($paths[0]));
            file_put_contents($output, 'mux output');

            return $muxSuccess ? Result::success() : Result::commandFailure('mux failed');
        });
        $runner->method('returnCode')->willReturn($exitCode);
        $runner->method('output')->willReturn($toolOutput);
        $plan = (new SubtitleInsertionPlanFactory())->blankForced($layout, '/blank.srt', 'Forced', 'eng');
        $written = [];
        foreach ($plan->tracks as $position => $track) {
            $source = $track->source;
            $written[] = new ContainerTrack(
                $position,
                $source->kind,
                $source->codecId,
                $source->uid,
                $track === $plan->additions[0] ? 'eng' : $source->isoLanguage,
                $track->properties,
                $source->zlibCompressed,
            );
        }
        $reader = self::createStub(ContainerLayoutReader::class);
        $reader->method('read')->willReturn(Result::successWithObject($matches
            ? new ContainerLayout(ContainerFormat::Matroska, $written, $layout->segmentUid, $layout->attachmentCount, $layout->chapterCount)
            : $layout));
        $subject = new BlankForcedSubtitleInserter(
            $temp,
            $outputPaths,
            new RewriteCommandBuilder(ToolPaths::offPath()),
            $runner,
            $reader,
            new RewriteVerifier(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new SubtitleInsertionPlanFactory(),
            UnreadSourceFactory::reading(),
            new MatroskaCovers($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), self::createStub(OutputTempPathProvider::class)),
            \Tests\Support\Mp4DolbyVisionFactory::streamCopy(),
        );
        $video = new TaskRunFile('/media/episode.mkv');
        $result = $subject->insert($video, $layout, BlankSubtitleFormat::Srt, 'Forced', 'eng');
        self::assertSame($expectedSuccess, $result->isSuccess(), $result->getMessage());
        // The blank track stands first among the subtitle tracks and was made from no text, so it
        // is recorded only once the output is proved, with nothing to compare it with.
        self::assertEquals($expectedSuccess ? [new WrittenSubtitleTrack(0, 'Forced', 'srt')] : [], $video->writtenSubtitleTracks());
        self::assertSame([], glob($dir . '/*.srt'));
        self::assertSame($expectedSuccess, is_file($output));
        if ($expectedSuccess) {
            self::assertSame($output, $result->getValue());
        }
    }

    public function testMovIsRefusedBeforeTheMux(): void
    {
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $subject = new BlankForcedSubtitleInserter(
            self::createStub(TempPathProvider::class),
            self::createStub(OutputTempPathProvider::class),
            new RewriteCommandBuilder(ToolPaths::offPath()),
            $runner,
            self::createStub(ContainerLayoutReader::class),
            new RewriteVerifier(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new SubtitleInsertionPlanFactory(),
            UnreadSourceFactory::reading(),
            new MatroskaCovers($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), self::createStub(OutputTempPathProvider::class)),
            \Tests\Support\Mp4DolbyVisionFactory::streamCopy(),
        );
        $result = $subject->insert(new TaskRunFile('/media/episode.mov'), TrackRewriteFixtures::layout('mp4-mov-text.before'), BlankSubtitleFormat::Srt, 'Forced', 'eng');
        self::assertTrue($result->isFailure());
    }

    /** FFmpeg writes the record of a Dolby Vision source into an MP4 only when told to, so the mux of one says so. */
    public function testAnMp4WithABlankTrackKeepsItsDolbyVisionRecord(): void
    {
        $dir = $this->createTemporaryDirectory('blank-forced');
        $temp = self::createStub(TempPathProvider::class);
        $temp->method('getProcessTempDir')->willReturn($dir);
        $outputPaths = self::createStub(OutputTempPathProvider::class);
        $outputPaths->method('forSource')->willReturn(Result::successWithString($dir . '/output.mp4'));
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::commandFailure('stopped here');
        });
        $subject = new BlankForcedSubtitleInserter(
            $temp,
            $outputPaths,
            new RewriteCommandBuilder(ToolPaths::offPath()),
            $runner,
            self::createStub(ContainerLayoutReader::class),
            new RewriteVerifier(),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
            new SubtitleInsertionPlanFactory(),
            UnreadSourceFactory::reading(),
            new MatroskaCovers($runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class), self::createStub(OutputTempPathProvider::class)),
            \Tests\Support\Mp4DolbyVisionFactory::streamCopy(),
        );

        $result = $subject->insert(new TaskRunFile('/media/episode.mp4'), TrackRewriteFixtures::layout('mp4-mov-text.before'), BlankSubtitleFormat::Srt, 'Forced', 'eng');

        self::assertTrue($result->isFailure());
        self::assertSame($dir . '/output.mp4', array_last($argv));
        self::assertSame('unofficial', $argv[(int) array_search('-strict', $argv, true) + 1]);
    }
}
