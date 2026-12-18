<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Find\FindLowBitrateForResolution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * A video is listed when its bitrate is under the lowest bitrate the run sets for its resolution,
 * which is an H.264 figure, and an HEVC, AV1, or VP9 video is compared with its codec's share of it.
 * The defaults come from Apple's HLS Authoring Specification and published codec comparisons, not
 * from any library, and a figure at the floor itself is not low.
 */
final class FindLowBitrateForResolutionTest extends TestCase
{
    /**
     * The defaults the manual page names, each with where it comes from.
     */
    public function testTheDefaultsAreThePublishedFigures(): void
    {
        /** @var array<string, mixed> $defaults */
        $defaults = (new TaskRegistry())->all()[TaskKeys::of(FindLowBitrateForResolution::class)]->getDefaultOptions();

        self::assertSame(15.5, $defaults['lowest_4k_mbps'] ?? null, "Apple's lowest 4K HEVC figure, 11.6 Mbps, over HEVC's 75%.");
        self::assertSame(10.8, $defaults['lowest_1440p_mbps'] ?? null, "Apple's 1440p HEVC figure, 8.1 Mbps, over HEVC's 75%.");
        self::assertSame(6.0, $defaults['lowest_1080p_mbps'] ?? null, "Apple's lowest 1080p H.264 figure.");
        self::assertSame(3.0, $defaults['lowest_720p_mbps'] ?? null, "Apple's lowest 720p H.264 figure.");
        self::assertSame(0.73, $defaults['lowest_sd_mbps'] ?? null, "Apple's lowest 768x432 H.264 figure, the size nearest a DVD's.");
        self::assertSame(75, $defaults['hevc_share'] ?? null, "Apple's HEVC 1080p figure over its H.264 one, 4.5 over 6.0.");
        self::assertSame(50, $defaults['av1_share'] ?? null);
        self::assertSame(75, $defaults['vp9_share'] ?? null);
    }

    /** @return iterable<string, array{MediaInfoVideo, bool, string}> */
    public static function videos(): iterable
    {
        yield 'H.264 1080p under 6 Mbps' => [self::video('AVC', 1920, 1080, 5_000_000), true, '5.0 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264'];
        yield 'H.264 1080p at 6 Mbps' => [self::video('AVC', 1920, 1080, 6_000_000), false, '6.0 Mbps, at or over the lowest bitrate of 6.0 Mbps for 1080p H.264'];
        yield 'HEVC 1080p at 5 Mbps is over its 4.5' => [self::video('HEVC', 1920, 1080, 5_000_000), false, '5.0 Mbps, at or over the lowest bitrate of 4.5 Mbps for 1080p HEVC'];
        yield 'HEVC 1080p at 4 Mbps' => [self::video('HEVC', 1920, 1080, 4_000_000), true, '4.0 Mbps, under the lowest bitrate of 4.5 Mbps for 1080p HEVC'];
        yield 'AV1 1080p at 3.5 Mbps is over its 3.0' => [self::video('AV1', 1920, 1080, 3_500_000), false, '3.5 Mbps, at or over the lowest bitrate of 3.0 Mbps for 1080p AV1'];
        yield 'VP9 720p at 2 Mbps' => [self::video('VP9', 1280, 720, 2_000_000), true, '2.0 Mbps, under the lowest bitrate of 2.3 Mbps for 720p VP9'];
        yield 'a cropped film counts its 1080 lines' => [self::video('AVC', 1920, 800, 5_900_000), true, '5.9 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264'];
        yield '4K HEVC under 11.6' => [self::video('HEVC', 3840, 2160, 10_000_000), true, '10.0 Mbps, under the lowest bitrate of 11.6 Mbps for 4K HEVC'];
        yield 'MPEG-2 is compared with the H.264 figure' => [self::video('MPEG Video', 720, 480, 600_000), true, '0.60 Mbps, under the lowest bitrate of 0.73 Mbps for 480p MPEG Video'];
        yield '900p takes the 720p figure' => [self::video('AVC', 1600, 900, 3_200_000), false, '3.2 Mbps, at or over the lowest bitrate of 3.0 Mbps for 900p H.264'];
        yield '360p scales the SD figure by its lines' => [self::video('AVC', 640, 360, 400_000), true, '0.40 Mbps, under the lowest bitrate of 0.41 Mbps for 360p H.264'];
    }

    #[DataProvider('videos')]
    public function testAVideoIsComparedWithTheFigureForItsResolutionAndCodec(MediaInfoVideo $video, bool $listed, string $summary): void
    {
        $outcome = $this->decide(new MediaInfoRecord(videoTracks: [$video]));

        self::assertSame($listed, $outcome->matched);
        self::assertSame($summary, $outcome->report?->summary);
        self::assertFalse($outcome->isSkipped());
    }

    public function testEachResolutionOptionMovesItsOwnFigure(): void
    {
        $video = new MediaInfoRecord(videoTracks: [self::video('AVC', 1920, 1080, 5_000_000)]);

        self::assertFalse($this->decide($video, ['lowest_1080p_mbps' => 4.0])->matched);
        self::assertTrue($this->decide($video, ['lowest_720p_mbps' => 1.0])->matched, 'The 720p figure says nothing of a 1080p video.');
    }

    public function testTheCodecSharesAreOptions(): void
    {
        $hevc = new MediaInfoRecord(videoTracks: [self::video('HEVC', 1920, 1080, 5_000_000)]);

        self::assertTrue($this->decide($hevc, ['hevc_share' => 100])->matched);
        self::assertFalse($this->decide(new MediaInfoRecord(videoTracks: [self::video('AV1', 1920, 1080, 2_500_000)]), ['av1_share' => 40])->matched);
        self::assertTrue($this->decide(new MediaInfoRecord(videoTracks: [self::video('VP9', 1920, 1080, 5_000_000)]), ['vp9_share' => 100])->matched);
    }

    /** A track with no bitrate of its own is measured by its stream size over its duration, as MediaInfo would. */
    public function testAStreamSizeOverTheDurationGivesTheBitrate(): void
    {
        $video = new MediaInfoVideo(streamOrder: 0, format: 'AVC', duration: 100.0, width: 1920, height: 1080, streamSize: 50_000_000);
        $outcome = $this->decide(new MediaInfoRecord(videoTracks: [$video]));

        self::assertTrue($outcome->matched);
        self::assertSame('4.0 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $outcome->report?->summary);
    }

    /**
     * A file whose video has neither a bitrate nor a stream size, as an MKV that ffmpeg wrote without
     * statistics tags, is measured by the file's overall bitrate less its audio, and says so.
     */
    public function testTheOverallBitrateLessTheAudioIsAnEstimateTheReportNames(): void
    {
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(overallBitRate: 5_640_000),
            videoTracks: [self::video('AVC', 1920, 1080, null)],
            audioTracks: [new MediaInfoAudio(bitRate: 640_000)],
        );
        $outcome = $this->decide($record);

        self::assertTrue($outcome->matched);
        self::assertSame('5.0 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $outcome->report?->summary);
        self::assertContains(['Bitrate', ["The file's overall bitrate less its audio"]], self::tags($outcome));
    }

    /**
     * A video bitrate more than a tenth away from the file's overall bitrate less its audio is not
     * the stream's, as the encoder's target that MediaInfo gives a short clip, or the statistics tags
     * an ffmpeg encode copied from its source, so the run takes the overall bitrate less the audio
     * and says why. Measured on lab guest 1425: a right figure was within 1% of it, a wrong one 11%
     * or more away.
     */
    public function testAVideoBitrateFarFromTheFilesIsTakenAsUnknown(): void
    {
        // A 3-second x264 clip at -b:v 4M that ran at 16 Mbps, its AAC audio with no bitrate, as
        // MediaInfo reads an MKV that ffmpeg wrote.
        $clip = new MediaInfoRecord(
            general: new MediaInfoGeneral(overallBitRate: 16_240_000),
            videoTracks: [self::video('AVC', 1920, 1080, 4_000_000)],
            audioTracks: [new MediaInfoAudio(bitRate: null)],
        );
        $outcome = $this->decide($clip);
        self::assertFalse($outcome->matched, 'The clip runs at 16.2 Mbps, far over the 6.0 Mbps of 1080p H.264.');
        self::assertSame('16.2 Mbps, at or over the lowest bitrate of 6.0 Mbps for 1080p H.264', $outcome->report?->summary);
        self::assertContains(['Bitrate', ["The file's overall bitrate less its audio, because the video track's 4.0 Mbps is far from it"]], self::tags($outcome));

        // A source's statistics tags kept by an ffmpeg encode: 9.0 Mbps on the track of a file that runs at 3.0.
        $stale = new MediaInfoRecord(
            general: new MediaInfoGeneral(overallBitRate: 3_000_000),
            videoTracks: [self::video('AVC', 1920, 1080, 9_000_000)],
            audioTracks: [new MediaInfoAudio(bitRate: 128_000)],
        );
        self::assertSame('2.9 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $this->decide($stale)->report?->summary);
    }

    /**
     * An ffmpeg encode of a file mkvmerge wrote keeps the source's statistics tags, so MediaInfo
     * gives its streams the source's bitrates, as MediaInfo 24.01 read them on lab guest 1433: 3.07
     * Mbps for an x264 stream of 1.98 and 448 kbps for 128 kbps AAC. Every track bitrate of such a
     * file is unknown, but a constant bitrate an AC-3 stream's headers give, and the file's overall
     * bitrate stands in, with unknown audio counted as video. A file mkvmerge wrote keeps its own.
     */
    public function testAFileThatKeptAnotherFilesStatisticsTagsUsesItsOwnFigure(): void
    {
        $copied = static fn(string $application, MediaInfoAudio $audio, int $overall): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(format: 'Matroska', overallBitRate: $overall, encodedApplication: $application),
            // ffprobe read the writer of the tags and found none named.
            videoTracks: [new MediaInfoVideo(streamOrder: 0, format: 'AVC', bitRate: 3_071_294, width: 1920, height: 1080, frameRate: 23.976, streamSize: 23_057_744, duration: 60.0, statisticsWriter: '')],
            audioTracks: [$audio],
        );
        $aac = new MediaInfoAudio(format: 'AAC', bitRate: 448_000, streamSize: 3_363_584);
        $outcome = $this->decide($copied('Lavf60.16.100', $aac, 2_117_488));
        self::assertSame('2.1 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $outcome->report?->summary);
        self::assertContains(['Bitrate', ["The file's overall bitrate less its audio, because the file kept the statistics tags of the file it was made from, so MediaInfo's track bitrates are that file's"]], self::tags($outcome));

        $ac3 = new MediaInfoAudio(format: 'AC-3', bitRateMode: 'CBR', bitRate: 640_000, streamSize: 3_363_584);
        self::assertSame('2.0 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $this->decide($copied('Lavf60.16.100', $ac3, 2_627_991))->report?->summary);

        $own = $this->decide($copied("mkvmerge v82.0 ('I'm The President') 64-bit", $aac, 3_507_899));
        self::assertSame('3.1 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $own->report?->summary);
        self::assertNotContains('Bitrate', array_column(self::tags($own), 0));
    }

    /**
     * 762 3 BITRATE-WAITING-FOR-ITS-WRITER: a file whose tags another program wrote and whose writer
     * Tabularr has not read yet waits, as a file that waits for its Detailed MediaInfo does, because
     * its bitrate is the tags' own when mkvpropedit wrote them and the file's otherwise. The run names
     * it as waiting and leaves its verdict for a later run. A file mkvmerge wrote never waits.
     */
    public function testAFileWhoseWriterIsNotReadYetWaits(): void
    {
        $unread = new MediaInfoRecord(
            general: new MediaInfoGeneral(format: 'Matroska', overallBitRate: 2_117_488, encodedApplication: 'Lavf60.16.100'),
            videoTracks: [new MediaInfoVideo(streamOrder: 0, format: 'AVC', bitRate: 1_985_571, width: 1920, height: 1080, frameRate: 23.976, streamSize: 14_906_431, duration: 60.0)],
            audioTracks: [new MediaInfoAudio(format: 'AAC', bitRate: 129_170, streamSize: 969_975)],
        );

        $outcome = $this->decide($unread);

        self::assertTrue($outcome->isDeferred());
        self::assertSame(FileUseCause::StatisticsWriter, $outcome->deferredCause);
        self::assertSame(FindLowBitrateForResolution::WAITS_FOR_WRITER, $outcome->report?->summary);
        self::assertFalse($this->decide(new MediaInfoRecord(
            general: new MediaInfoGeneral(format: 'Matroska', overallBitRate: 3_507_899, encodedApplication: "mkvmerge v82.0 ('I'm The President') 64-bit"),
            videoTracks: $unread->videoTracks,
            audioTracks: $unread->audioTracks,
        ))->isDeferred());
    }

    /**
     * The track's own bitrate stands when it is within a tenth of the file's, and when the file has a
     * second picture stream, which the file's figure would count as the video too.
     */
    public function testAVideoBitrateStandsWhereTheFilesCannotBeTrusted(): void
    {
        $close = new MediaInfoRecord(
            general: new MediaInfoGeneral(overallBitRate: 4_200_000),
            videoTracks: [self::video('AVC', 1920, 1080, 4_000_000)],
            audioTracks: [new MediaInfoAudio(bitRate: 128_000)],
        );
        self::assertSame('4.0 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $this->decide($close)->report?->summary);
        self::assertNotContains('Bitrate', array_column(self::tags($this->decide($close)), 0));

        $twoPictures = new MediaInfoRecord(
            general: new MediaInfoGeneral(overallBitRate: 9_000_000),
            videoTracks: [self::video('AVC', 1920, 1080, 4_000_000), new MediaInfoVideo(streamOrder: 1, format: 'AVC', bitRate: null, width: 1920, height: 1080, frameRate: 23.976)],
            audioTracks: [new MediaInfoAudio(bitRate: 640_000)],
        );
        self::assertSame('4.0 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264', $this->decide($twoPictures)->report?->summary);
    }

    public function testAVideoWithNoBitrateAtAllWasNotChecked(): void
    {
        $outcome = $this->decide(new MediaInfoRecord(videoTracks: [self::video('AVC', 1920, 1080, null)]));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('MediaInfo gives no bitrate for the video or the file', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(FindLowBitrateForResolution::class, 'MediaInfo gives no bitrate for the video or the file'));
    }

    public function testAFileWithNoVideoStreamIsSkipped(): void
    {
        $outcome = $this->decide(new MediaInfoRecord(audioTracks: [new MediaInfoAudio(bitRate: 320_000)]));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file has no video stream', $outcome->report?->summary);
    }

    public function testAMediaInfoFailureIsReturned(): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::databaseFailure('unavailable'));

        self::assertTrue($this->task($service, [])->processItem(new TaskRunFile(__FILE__))->isFailure());
    }

    /** The search compares the same figures in SQL, so it binds each resolution's floor and each codec's share. */
    public function testTheSearchQueryBindsTheRunsFigures(): void
    {
        $query = $this->task(self::createStub(MediaInfoService::class), ['lowest_1080p_mbps' => 7.25, 'hevc_share' => 60])->getSearchQuery();
        self::assertNotNull($query);

        $values = array_column($query->bindings, 0);
        self::assertContains(7_250_000.0, $values);
        self::assertContains(0.6, $values);
    }

    /** @param array<string, mixed> $options */
    private function decide(MediaInfoRecord $record, array $options = []): ProcessOutcome
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record, 'ok'));
        $file = new TaskRunFile(__FILE__);
        $batch = new BatchContext([$file]);
        $this->task($service, $options)->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /** @param array<string, mixed> $options */
    private function task(MediaInfoService $service, array $options): FindLowBitrateForResolution
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));

        return new FindLowBitrateForResolution(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $service,
            $runOptions,
            LiveFileQueryFactory::create(),
        );
    }

    private static function video(string $format, int $width, int $height, ?int $bitRate): MediaInfoVideo
    {
        return new MediaInfoVideo(streamOrder: 0, format: $format, bitRate: $bitRate, width: $width, height: $height, frameRate: 23.976);
    }

    /** @return list<array{string, list<string>}> */
    private static function tags(ProcessOutcome $outcome): array
    {
        $tags = [];
        foreach ($outcome->report->details ?? [] as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $tags[] = [$detail->label, array_column($detail->items, 'text')];
            }
        }

        return $tags;
    }
}
