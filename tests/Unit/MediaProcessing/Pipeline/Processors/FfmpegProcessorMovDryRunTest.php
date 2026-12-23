<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\MovLanguageRefusal;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/**
 * A dry run of a stream copy that writes a MOV asks the question the real run's copy asks before
 * it is written, whether the copy keeps a track whose language QuickTime's table lacks, so the dry
 * run says the file would be skipped and why, as the real run skips it. The source's tracks are
 * read once, and FFmpeg never runs.
 */
final class FfmpegProcessorMovDryRunTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A MOV whose second audio track holds Filipino, which another program can write and QuickTime's table lacks. */
    private const array STREAMS = [
        ['index' => 0, 'codec_type' => 'video', 'tags' => ['language' => 'und']],
        ['index' => 1, 'codec_type' => 'audio', 'tags' => ['language' => 'eng']],
        ['index' => 2, 'codec_type' => 'audio', 'tags' => ['language' => 'fil']],
        ['index' => 3, 'codec_type' => 'data', 'codec_name' => 'bin_data', 'codec_tag_string' => 'text', 'tags' => ['language' => 'fil']],
    ];

    private int $probes = 0;

    private int $runs = 0;

    private SpyLogger $logger;

    private function processor(): FfmpegProcessor
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('streamData')->willReturnCallback(function (): Result {
            $this->probes++;

            return Result::successWithArray(self::STREAMS);
        });
        $exec = self::createStub(CommandRunner::class);
        $exec->method('run')->willReturnCallback(function (): Result {
            $this->runs++;

            return Result::success();
        });
        $tempPaths = self::createStub(OutputTempPathProvider::class);
        $tempPaths->method('forSource')->willReturnCallback(
            static fn(string $source, ?string $extension = null): Result => Result::successWithString('/tmp/proc/out.' . ($extension ?? pathinfo($source, PATHINFO_EXTENSION))),
        );
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());
        // The chapters and the titles hand the command on as it is, so the languages are what is asked.
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback(static fn(CommandLine $command): Result => Result::successWithObject($command));
        $verifier = self::createStub(TrackEditOutputVerifier::class);
        $verifier->method('attachedPictures')->willReturn(Result::successWithArray([]));
        $logger = $this->logger = new SpyLogger();
        $processor = new FfmpegProcessor(
            $logger,
            new ResultHandler($logger),
            $installer,
            $tempPaths,
            TempPathProviderFactory::under($this->createTemporaryDirectory('mov-dry-run')),
            $exec,
            self::createStub(SubtitleContainerAnalyzer::class),
            ToolPaths::offPath(),
            $verifier,
            streamCopy: new Mp4StreamCopy($chapters, $titles, new Mp4TrackLanguages(new LanguageUtils(), $probe), \Tests\Support\Mp4DolbyVisionFactory::reading(), \Tests\Support\Mp4DolbyVisionFactory::finisher()),
        );
        $processor->setIsDryRun(true);
        $processor->setPreserveContainer(true);
        $processor->setFinalize(false);

        return $processor;
    }

    private static function file(string $extension): TaskRunFile
    {
        $file = self::createStub(TaskRunFile::class);
        $file->method('getRealPath')->willReturn('/media/Movie (2021).' . $extension);
        $file->method('getExtension')->willReturn($extension);

        return $file;
    }

    /** @param Result<mixed> $result */
    private static function refusal(Result $result): ?string
    {
        return MovLanguageRefusal::in($result)?->getMessage();
    }

    public function testADryRunOfATrackEditThatKeepsTheTrackSaysTheCopyWouldBeRefused(): void
    {
        $result = $this->processor()->applyTrackEdits(self::file('mov'), ['-map', '0', '-disposition:a:0', 'default']);

        self::assertTrue($result->isFailure());
        self::assertSame('A MOV file cannot hold the language code "fil". Convert this video to MKV first', self::refusal($result));
        self::assertSame([1, 0], [$this->probes, $this->runs], 'one read of the tracks, and FFmpeg never runs');
    }

    /** The chapter text track, which the copy writes again from the chapters, is not a track the copy keeps. */
    public function testADryRunOfATrackEditThatLeavesTheTrackOutWouldWriteTheCopy(): void
    {
        $result = $this->processor()->applyTrackEdits(self::file('mov'), ['-map', '0', '-map', '-0:2'], mapsIndexes: true);

        self::assertFalse($result->isFailure(), $result->getMessage());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame(0, $this->runs);
    }

    public function testADryRunOfARemuxOrATitleEditOfTheMovSaysTheCopyWouldBeRefused(): void
    {
        $processor = $this->processor();

        self::assertNotNull(self::refusal($processor->remux(self::file('mov'))));
        self::assertNotNull(self::refusal($processor->updateTrackTitles(self::file('mov'), [['streamType' => 'g', 'newTitle' => 'Movie']])));
        self::assertSame(0, $this->runs);
    }

    /**
     * The real run's copy of the MOV is refused before FFmpeg runs, and the refusal and each failure
     * that wraps it are logged at Info, because the file is skipped on purpose, so no line becomes an
     * error on the Events page.
     */
    public function testARealRunOfTheCopyLogsTheRefusalAtInfo(): void
    {
        $processor = $this->processor();
        $processor->setIsDryRun(false);

        $result = $processor->applyTrackEdits(self::file('mov'), ['-map', '0', '-disposition:a:0', 'default']);

        self::assertNotNull(self::refusal($result));
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertSame(0, $this->runs);
        self::assertSame([], array_values(array_filter($this->logger->entries, static fn(array $entry): bool => in_array($entry['level'], [LogLevel::Error, LogLevel::Warning], true))), 'no line above Info');
    }

    /** An MP4 keeps every language, so its dry run reads nothing. */
    public function testADryRunOfAnMp4ReadsNoTracks(): void
    {
        $result = $this->processor()->applyTrackEdits(self::file('mp4'), ['-map', '0']);

        self::assertFalse($result->isFailure());
        self::assertTrue($result->isDryRunNoOp());
        self::assertSame([0, 0], [$this->probes, $this->runs]);
    }
}
