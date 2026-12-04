<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Metadata\Analyzers\SubtitleContainerAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/** A refused install name prevents every FFmpeg output operation. */
final class FfmpegProcessorNamePreflightTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool, ?string, ?string}> */
    public static function operations(): iterable
    {
        yield 'remux preserving MP4' => ['remux', 'mp4', true, null, null];
        yield 'remux to MKV' => ['remux', 'mp4', false, null, 'mkv'];
        yield 'forced MP4' => ['remux', 'mkv', false, 'mp4', 'mp4'];
        yield 'forced MKV' => ['remux', 'mp4', true, 'mkv', 'mkv'];
        yield 'titles' => ['titles', 'mkv', true, null, null];
        yield 'track edits' => ['edits', 'mp4', true, null, null];
        yield 'AAC encode' => ['aac', 'mp4', true, null, null];
        yield 'trim with claimed output' => ['trim', 'mkv', true, null, null];
        yield 'trim with supplied output' => ['supplied-trim', 'mkv', true, null, null];
    }

    /** @param 'remux'|'titles'|'edits'|'aac'|'trim'|'supplied-trim' $operation */
    #[DataProvider('operations')]
    public function testNameRefusalPreventsAllToolsAndTempAllocation(string $operation, string $extension, bool $preserve, ?string $forced, ?string $expected): void
    {
        $item = new TaskRunFile('/media/episode.' . $extension);
        $installer = self::createMock(FileInstaller::class);
        $message = 'The new version cannot be installed';
        $installer->expects(self::once())->method('planNewVersionPath')->with($item, $expected)
            ->willReturn(Result::fileSystemFailure($message));
        $runner = self::createMock(CommandRunner::class);
        $runner->expects(self::never())->method('run');
        $temps = self::createMock(OutputTempPathProvider::class);
        $temps->expects(self::never())->method('forSource');
        $processor = new FfmpegProcessor(
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $installer,
            $temps,
            self::createStub(TempPathProvider::class),
            $runner,
            self::createStub(SubtitleContainerAnalyzer::class),
            ToolPaths::offPath(),
            self::createStub(TrackEditOutputVerifier::class),
            streamCopy: \Tests\Support\Mp4StreamCopyFactory::unchanged(),
        );
        $processor->setFinalize(false);
        $processor->setPreserveContainer($preserve);
        $processor->setForcedOutputContainer($forced);
        $result = match ($operation) {
            'remux' => $processor->remux($item),
            'titles' => $processor->updateTrackTitles($item, [['streamType' => 'g', 'newTitle' => 'Title']]),
            'edits' => $processor->applyTrackEdits($item, ['-map', '0']),
            'aac' => $processor->fixAac6ChannelLayout($item, []),
            'trim' => $processor->trimToVideoDuration($item, 60.0, null),
            'supplied-trim' => $processor->trimToVideoDuration($item, 60.0, '/tmp/supplied.mkv'),
        };

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame($message, $result->getMessage());
    }
}
