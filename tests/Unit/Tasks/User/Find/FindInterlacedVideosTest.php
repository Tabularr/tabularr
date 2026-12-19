<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileSnapshotRepository;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ScopedLiveFiles;
use App\Tasks\User\Find\FindInterlacedVideos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * A file matches when MediaInfo reads its main video stream as interlaced, MBAFF, or PAFF, and as
 * mixed while Include Mixed Videos is on, which it is by default. A progressive video needs nothing, and
 * a video with no scan type, or one the task does not know, was not checked, so its reason is one the
 * task monitor lists under Blocked.
 */
final class FindInterlacedVideosTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function interlacedScanTypes(): iterable
    {
        yield 'Interlaced' => ['Interlaced', 'Interlaced'];
        yield 'MBAFF' => ['MBAFF', 'Interlaced (MBAFF)'];
        yield 'PAFF' => ['PAFF', 'Interlaced (PAFF)'];
        yield 'a lower-case value with spaces' => ['  interlaced ', 'Interlaced'];
    }

    #[DataProvider('interlacedScanTypes')]
    public function testAnInterlacedVideoMatches(string $scanType, string $label): void
    {
        $outcome = $this->decide(self::record([self::video($scanType)]));

        self::assertTrue($outcome->matched);
        self::assertSame('MediaInfo reads the video as interlaced', $outcome->report?->summary);
        self::assertSame([['Scan type', FileReportTagTone::Found, [$label]]], self::tags($outcome));
    }

    public function testTheScanOrderIsNamedWhenMediaInfoGivesOne(): void
    {
        $outcome = $this->decide(self::record([self::video('Interlaced', ['ScanOrder' => 'TFF'])]));

        self::assertSame([
            ['Scan type', FileReportTagTone::Found, ['Interlaced']],
            ['Field order', FileReportTagTone::Fact, ['Top field first']],
        ], self::tags($outcome));
    }

    public function testAMixedVideoMatchesByDefault(): void
    {
        $outcome = $this->decide(self::record([self::video('Mixed')]));

        self::assertTrue($outcome->matched);
        self::assertSame('MediaInfo reads the video as mixed, partly interlaced and partly progressive', $outcome->report?->summary);
    }

    public function testListMixedVideosOffLeavesAMixedVideo(): void
    {
        $outcome = $this->decide(self::record([self::video('Mixed')]), ['include_mixed' => false]);

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame(NameMark::fromStars('The video is mixed, and *Include Mixed Videos* is off'), $outcome->report?->summary);
        self::assertTrue($this->decide(self::record([self::video('Interlaced')]), ['include_mixed' => false])->matched, 'The option leaves out mixed videos alone.');
    }

    public function testTheDefaultListsMixedVideos(): void
    {
        /** @var array<string, mixed> $defaults */
        $defaults = (new TaskRegistry())->all()[TaskKeys::of(FindInterlacedVideos::class)]->getDefaultOptions();

        self::assertTrue($defaults['include_mixed'] ?? null);
    }

    public function testAProgressiveVideoNeedsNothing(): void
    {
        $outcome = $this->decide(self::record([self::video('Progressive')]));

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame('MediaInfo reads the video as progressive', $outcome->report?->summary);
        self::assertFalse(BlockedReasons::contain(FindInterlacedVideos::class, 'MediaInfo reads the video as progressive'));
    }

    public function testAVideoWithNoScanTypeWasNotChecked(): void
    {
        $outcome = $this->decide(self::record([self::video(null)]));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('MediaInfo gives the video no scan type', $outcome->report?->summary);
        self::assertTrue(BlockedReasons::contain(FindInterlacedVideos::class, 'MediaInfo gives the video no scan type'));
    }

    /**
     * AV1, VP9, and VP8 have no interlaced form, and MediaInfo gives them no scan type, so such a
     * video is progressive rather than one nobody checked. MediaInfo 25.04 on lab guest 1398 gave an
     * AV1 and a VP9 file no scan type.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function progressiveOnlyFormats(): iterable
    {
        yield 'AV1' => ['AV1', 'AV1 has no interlaced form, so the video is progressive'];
        yield 'VP9' => ['VP9', 'VP9 has no interlaced form, so the video is progressive'];
        yield 'VP8' => ['VP8', 'VP8 has no interlaced form, so the video is progressive'];
    }

    #[DataProvider('progressiveOnlyFormats')]
    public function testAFormatWithNoInterlacedFormIsProgressive(string $format, string $summary): void
    {
        $outcome = $this->decide(self::record([new MediaInfoVideo(streamOrder: 0, format: $format, width: 1920, height: 1080)]));

        self::assertFalse($outcome->matched);
        self::assertFalse($outcome->isSkipped());
        self::assertSame($summary, $outcome->report?->summary);
    }

    /** HEVC codes interlaced video as fields, which neither MediaInfo nor FFprobe reads, so an HEVC video with no scan type was not checked. */
    public function testAnHevcVideoWithNoScanTypeWasNotChecked(): void
    {
        $outcome = $this->decide(self::record([new MediaInfoVideo(streamOrder: 0, format: 'HEVC', width: 1920, height: 1080)]));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('MediaInfo gives the video no scan type', $outcome->report?->summary);
    }

    public function testAScanTypeTheTaskDoesNotKnowWasNotChecked(): void
    {
        $outcome = $this->decide(self::record([self::video('Telecine')]));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('MediaInfo gives the video the scan type Telecine, which this task does not know', $outcome->report?->summary);
    }

    public function testAFileWithNoVideoStreamIsSkipped(): void
    {
        $outcome = $this->decide(self::record([]));

        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file has no video stream', $outcome->report?->summary);
    }

    /** A cover image attached as a video track is not the picture a person watches, so its scan type says nothing. */
    public function testTheMainVideoStreamDecidesAndACoverImageDoesNot(): void
    {
        $cover = new MediaInfoVideo(streamOrder: 0, format: 'JPEG', width: 600, height: 900, frameCount: 1, scanType: 'Interlaced');
        $main = new MediaInfoVideo(streamOrder: 1, format: 'AVC', width: 1920, height: 1080, scanType: 'Progressive');

        self::assertFalse($this->decide(self::record([$cover, $main]))->matched);
    }

    public function testAMediaInfoFailureIsReturned(): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::databaseFailure('unavailable'));

        self::assertTrue($this->task($service, [])->processItem(new TaskRunFile(__FILE__))->isFailure());
    }

    /** The search keeps every file the per-file check can list, and only the main video stream's scan type decides. */
    public function testTheSearchQueryNamesTheScanTypesItLists(): void
    {
        $query = $this->task(self::createStub(MediaInfoService::class), [])->getSearchQuery();
        self::assertNotNull($query);
        self::assertStringContainsString('scan_type', $query->sql);
        self::assertContains('mixed', array_column($query->bindings, 0));
        self::assertContains('mbaff', array_column($query->bindings, 0));

        $withoutMixed = $this->task(self::createStub(MediaInfoService::class), ['include_mixed' => false])->getSearchQuery();
        self::assertNotNull($withoutMixed);
        self::assertNotContains('mixed', array_column($withoutMixed->bindings, 0));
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
    private function task(MediaInfoService $service, array $options): FindInterlacedVideos
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with([]));

        return new FindInterlacedVideos(
            $config,
            self::createStub(LoggerInterface::class),
            new ResultHandler(FileTransferFactory::silentLogger()),
            $service,
            $runOptions,
            LiveFileQueryFactory::create(),
            new ScopedLiveFiles(LiveFileQueryFactory::create(), self::createStub(LiveFileSnapshotRepository::class), new FilterSqlCompiler(new LanguageMatcher(new LanguageUtils())), RunOptionsFactory::with()),
        );
    }

    /** @param array<string, string> $extra */
    private static function video(?string $scanType, array $extra = []): MediaInfoVideo
    {
        return new MediaInfoVideo(streamOrder: 0, format: 'AVC', width: 1920, height: 1080, frameRate: 29.97, scanType: $scanType, extra: $extra);
    }

    /** @param list<MediaInfoVideo> $video */
    private static function record(array $video): MediaInfoRecord
    {
        return new MediaInfoRecord(videoTracks: $video);
    }

    /** @return list<array{string, FileReportTagTone, list<string>}> */
    private static function tags(ProcessOutcome $outcome): array
    {
        $tags = [];
        foreach ($outcome->report->details ?? [] as $detail) {
            if ($detail->kind === FileReportDetail::TAGS) {
                $tags[] = [$detail->label, $detail->tone, array_column($detail->items, 'text')];
            }
        }

        return $tags;
    }
}
