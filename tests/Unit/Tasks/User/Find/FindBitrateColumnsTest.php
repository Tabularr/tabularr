<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\FindAbnormalEpisodeBitrate;
use App\Tasks\User\Find\FindAbnormalEpisodeDuration;
use App\Tasks\User\Find\FindAbnormalEpisodeSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\RunOptionsFactory;

/** Pins the episode finders' bitrate, size and duration column text with the real formatters. */
final class FindBitrateColumnsTest extends TestCase
{
    use ProvidesBatchLogPresenter;

    /** @return iterable<string, array{class-string<AbstractBatchProcessor>, list<string>}> */
    public static function columns(): iterable
    {
        $episodeColumns = [
            'info: The file has a bitrate of 129 kb/s, a size of 1.00 MB, and a duration of 1 minute.',
            'verbose: Average:  565 kb/s       Average:  5.50 MB        Average:  31m            ',
        ];
        yield 'episode bitrate and average' => [FindAbnormalEpisodeBitrate::class, $episodeColumns];
        yield 'episode size and average' => [FindAbnormalEpisodeSize::class, $episodeColumns];
        yield 'episode duration and average' => [FindAbnormalEpisodeDuration::class, $episodeColumns];
    }

    /**
     * @param class-string<AbstractBatchProcessor> $taskClass
     * @param list<string> $expected
     */
    #[DataProvider('columns')]
    public function testFindColumnsPreserveTheirText(string $taskClass, array $expected): void
    {
        $short = new TaskRunFile('/library/Show/S01E01.mkv');
        $long = new TaskRunFile('/library/Show/S01E02.mkv');
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            static fn(TaskRunFile $file): Result => Result::successWithObject(new MediaInfoRecord(
                general: new MediaInfoGeneral(
                    overallBitRate: $file === $short ? 128501 : 1000501,
                    fileSize: $file === $short ? 1048576 : 10485760,
                    duration: $file === $short ? 60.0 : 3600.0,
                ),
                videoTracks: [new MediaInfoVideo(
                    format: 'AVC',
                    formatLevel: '4.1',
                    formatSettingsCabac: 'Yes',
                    formatSettingsRefFrames: 4,
                    bitRate: 750501,
                    duration: 60.0,
                )],
                audioTracks: [new MediaInfoAudio(format: 'AAC', formatCommercialIfAny: 'HE-AAC', formatSettingsSbr: 'Yes (Explicit)')],
            )),
        );
        $lines = [];
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('info')->willReturnCallback(
            static function (string $message) use (&$lines): void {
                $lines[] = 'info: ' . $message;
            },
        );
        $logger->method('verbose')->willReturnCallback(
            static function (string $message) use (&$lines): void {
                $lines[] = 'verbose: ' . $message;
            },
        );
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['formatting' => false]));
        $handler = new ResultHandler(FileTransferFactory::silentLogger());
        $byteFormatter = new ByteFormatter();
        $options = new TaskRunOptions();
        $options->initialize(['bitrate_threshold_kbps' => 0, 'min_season_size' => 1]);
        $arguments = [
            $config, $logger, $handler, $service, $byteFormatter,
            self::createStub(DisplayUtils::class), $this->silentBatchLogPresenter(), $options,
        ];
        $task = new $taskClass(...$arguments);
        $batch = new BatchContext([$short, $long]);
        $task->processBatch($batch);
        self::assertTrue($batch->getOutcome($short)?->matched);
        foreach ($expected as $line) {
            self::assertContains($line, $lines);
        }
    }
}
