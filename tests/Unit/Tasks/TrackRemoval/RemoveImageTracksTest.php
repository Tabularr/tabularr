<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackRemoval;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\LongNameFailure;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackRemoval\ImageTrackRemovalSelection;
use App\Tasks\User\Convert\RemoveImageTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Exercises admission, current identities, dry runs and the attachment option at the task boundary. */
final class RemoveImageTracksTest extends TestCase
{
    /**
     * What the writer answers when a dry run asks whether the copy would lose a language, or null for nothing lost.
     *
     * @var Result<mixed>|null
     */
    private ?Result $dryRunAnswer = null;
    /** @var list<array{string, list<?int>, list<int>}> */
    private array $writes = [];

    /**
     * @param Result<array<array-key, mixed>>|null $current
     * @param Result<mixed>|null $planned what the installer answers for the new version's name
     * @return Result<ProcessOutcome>
     */
    private function runTask(MediaInfoRecord $record, ?Result $current, bool $attachments = false, bool $dry = true, string $extension = 'mkv', ?Result $planned = null): Result
    {
        $logger = new SpyLogger();
        $handler = new ResultHandler($logger);
        $run = self::createStub(RunOptions::class);
        $run->method('isDryRun')->willReturn($dry);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($run);
        $media = self::createStub(MediaInfoService::class);
        $media->method('getMediaInfoWithInMemoryFallback')->willReturn(Result::successWithObject($record));
        $mkvmerge = $this->createMock(MkvMergeProvider::class);
        $ffprobe = $this->createMock(FfprobeClient::class);
        $mkvmerge->expects($current !== null && $extension === 'mkv' ? self::once() : self::never())->method('readFresh')->willReturn($current ?? Result::successWithArray([]));
        $ffprobe->expects($current !== null && $extension !== 'mkv' ? self::once() : self::never())->method('streamData')->willReturn($current ?? Result::successWithArray([]));
        $writer = self::createStub(TrackRemovalWriter::class);
        $writer->method('checkInADryRun')->willReturnCallback(fn(): Result => $this->dryRunAnswer ?? Result::success());
        $writer->method('remove')->willReturnCallback($this->recordWrite(...));
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn($planned ?? Result::success());
        $options = new TaskRunOptions();
        $options->initialize(['remove_image_attachments' => $attachments]);
        $task = new RemoveImageTracks($config, $logger, $handler, $media, new ImageTrackRemovalSelection($mkvmerge, $ffprobe, $handler), $writer, $installer, $options, \Tests\Support\Tasks\LiveFileQueryFactory::create());
        return $task->processItem(new TaskRunFile('/unopened/Movie.' . $extension));
    }

    /**
     * @param list<?int> $orders
     * @param list<int> $ids
     * @return Result<null>
     */
    private function recordWrite(TaskRunFile $file, string $kind, array $orders, array $ids): Result
    {
        $this->writes[] = [$kind, $orders, $ids];
        return Result::success();
    }

    private function record(string $format = 'V_MJPEG', ?MediaInfoGeneral $general = null): MediaInfoRecord
    {
        return new MediaInfoRecord(general: $general, videoTracks: [new MediaInfoVideo(streamOrder: 0, format: 'AVC'), new MediaInfoVideo(streamOrder: 7, format: $format)]);
    }

    /** @return array{tracks: list<array{id: int, type: string, codec: string, properties?: array<string, mixed>}>, attachments: list<array{id: int, content_type: string, file_name: string}>} */
    private function current(): array
    {
        return [
            'tracks' => [
                ['id' => 0, 'type' => 'video', 'codec' => 'AVC/H.264/MPEG-4p10'],
                ['id' => 1, 'type' => 'video', 'codec' => 'V_MJPEG', 'properties' => ['track_name' => 'Cover']],
                ['id' => 2, 'type' => 'audio', 'codec' => 'AAC'],
            ],
            'attachments' => [
                ['id' => 1, 'content_type' => 'image/jpeg', 'file_name' => 'picture'],
                ['id' => 2, 'content_type' => 'font/ttf', 'file_name' => 'misleading.jpg'],
                ['id' => 3, 'content_type' => 'application/x-truetype-font', 'file_name' => 'font.ttf'],
                ['id' => 4, 'content_type' => 'text/plain', 'file_name' => 'notes.txt'],
            ],
        ];
    }

    public function testDeclarationAndDefaultAttachmentOption(): void
    {
        $definition = (new TaskRegistry())->forClass(RemoveImageTracks::class);
        self::assertNotNull($definition);
        self::assertSame(['include_extensions' => ['@video'], 'remove_image_attachments' => false], $definition->getDefaultOptions());
        $option = $definition->getOptionsSchema()[0];
        self::assertIsArray($option);
        self::assertSame('Remove Image Attachments', $option['label']);
        self::assertTrue($definition->writesFiles());
        self::assertTrue($definition->stagesOutput());
        self::assertTrue($definition->mutatesFiles());
        self::assertSame('edited', $definition->getChangeVerb());
    }

    public function testNoImageTracksNeverOpensTheFileEvenWithAttachmentsEnabled(): void
    {
        $result = $this->runTask($this->record('HEVC'), null, true);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertFalse($result->getValue()->changed);
        self::assertNotEmpty($result->getValue()->report?->summary);
        self::assertSame([], $this->writes);
    }

    public function testAttachmentOnlyFileIsNotOpenedWhenOptionIsOff(): void
    {
        $record = $this->record('HEVC', new MediaInfoGeneral(extra: ['Attachments' => 'cover.jpg / font.ttf']));
        $result = $this->runTask($record, null);
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
    }

    public function testDryRunNamesTheCurrentTrackAndDoesNotWrite(): void
    {
        $result = $this->runTask($this->record(), Result::successWithArray($this->current()));
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertNotNull($outcome->report);
        self::assertSame('Would remove 1 image track', $outcome->report->summary);
        self::assertSame('Track 1, V_MJPEG', $outcome->report->details[0]->items[0]['text']);
        self::assertSame('Cover', $outcome->report->details[0]->items[0]['title']);
        self::assertSame(FileReportTagTone::Removed, $outcome->report->details[0]->tone);
        self::assertSame([], $this->writes);
    }

    /** A shortened name another file holds fails the file, as in the other tasks that write a new version. */
    public function testAShortenedNameAnotherFileHoldsFailsTheFile(): void
    {
        $conflict = Result::fileSystemFailure('Another file already has the shortened name Movie~1.mkv');
        $result = $this->runTask($this->record(), Result::successWithArray($this->current()), dry: false, planned: $conflict);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame('Could not name the edited file', $result->getMessage());
        self::assertSame($conflict, $result->getCause());
        self::assertSame([], $this->writes);
    }

    public function testANameLongNamesRefusesCarriesTheRefusalForTheSkip(): void
    {
        $refusal = Result::fileSystemFailure('The new name is too long')->withFailureReason(LongNameFailure::Refused);
        $result = $this->runTask($this->record(), Result::successWithArray($this->current()), planned: $refusal);

        self::assertTrue($result->isFailure());
        self::assertSame(LongNameFailure::Refused, $result->getCause()?->getFailureReason());
    }

    public function testLiveRunRemovesCurrentIdsAndRequestsMediaInfoRefresh(): void
    {
        $result = $this->runTask($this->record(), Result::successWithArray($this->current()), true, false);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->changed);
        self::assertTrue($result->getValue()->needsUpdate);
        self::assertSame([['video', [1], [1]]], $this->writes);
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        self::assertSame('Removed 1 image track and 1 image attachment', $report->summary);
        self::assertSame('picture', $report->details[0]->items[1]['text']);
    }

    public function testAttachmentMimeTypeWinsOverTheFilename(): void
    {
        $current = $this->current();
        array_pop($current['tracks']);
        array_pop($current['tracks']);
        $result = $this->runTask($this->record('HEVC', new MediaInfoGeneral(extra: ['Attachments' => 'picture / misleading.jpg / font.ttf / notes.txt'])), Result::successWithArray($current), true);
        self::assertTrue($result->isSuccess());
        $report = $result->getValue()->report;
        self::assertNotNull($report);
        self::assertSame('Would remove 1 image attachment', $report->summary);
        self::assertCount(1, $report->details[0]->items);
    }

    /** @return iterable<string, array{MediaInfoGeneral}> */
    public static function coverHints(): iterable
    {
        yield 'image count' => [new MediaInfoGeneral(imageCount: 1)];
        yield 'Cover flag' => [new MediaInfoGeneral(misc: ['Cover' => 'Yes'])];
    }

    #[DataProvider('coverHints')]
    public function testMp4CoverUsesTheFfprobeIndex(MediaInfoGeneral $general): void
    {
        $streams = [['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'], ['index' => 9, 'codec_type' => 'video', 'codec_name' => 'mjpeg', 'disposition' => ['attached_pic' => 1]]];
        $result = $this->runTask($this->record('HEVC', $general), Result::successWithArray($streams), false, false, 'mp4');
        self::assertTrue($result->isSuccess());
        self::assertSame([['video', [9], []]], $this->writes);
    }

    public function testImageOnlyFileIsSkippedBeforeWriting(): void
    {
        $current = $this->current();
        $current['tracks'] = [$current['tracks'][1]];
        $result = $this->runTask($this->record(), Result::successWithArray($current), false, false);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertSame('No real video track would remain', $result->getValue()->report?->summary);
        self::assertSame([], $this->writes);
    }

    public function testStaleStoredImageDoesNotCauseARemux(): void
    {
        $current = $this->current();
        $current['tracks'] = [$current['tracks'][0]];
        $result = $this->runTask($this->record(), Result::successWithArray($current));
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->getValue()->wouldChange);
        self::assertSame([], $this->writes);
    }

    public function testStoredImageFormatUsesTheCurrentUidWhenTheMuxerHasNoCodecName(): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamOrder: 0, format: 'AVC'), new MediaInfoVideo(streamOrder: 7, uniqueId: '123', format: 'GIF')]);
        $current = $this->current();
        $current['tracks'][1] = ['id' => 1, 'type' => 'video', 'codec' => 'Unrecognized', 'properties' => ['uid' => 123]];
        $result = $this->runTask($record, Result::successWithArray($current));
        self::assertTrue($result->isSuccess());
        self::assertSame('Would remove 1 image track', $result->getValue()->report?->summary);
        $current['tracks'][1]['properties']['uid'] = 456;
        $stale = $this->runTask($record, Result::successWithArray($current));
        self::assertTrue($stale->isSuccess());
        self::assertFalse($stale->getValue()->wouldChange);
    }

    public function testFailedProbeLeavesTheFileAlone(): void
    {
        $result = $this->runTask($this->record(), Result::commandFailure('probe refused'));
        self::assertTrue($result->isFailure());
        self::assertSame([], $this->writes);
    }

    public function testInvalidImageIdLeavesTheFileAlone(): void
    {
        $current = $this->current();
        $current['tracks'][1]['id'] = -1;
        $result = $this->runTask($this->record(), Result::successWithArray($current));
        self::assertTrue($result->isFailure());
        self::assertSame([], $this->writes);
    }

    /** A dry run over a MOV whose copy would lose a language gives the reason the real run skips it with. */
    public function testADryRunOverAMovWhoseCopyWouldLoseALanguageGivesTheReason(): void
    {
        $this->dryRunAnswer = Result::commandFailure('Could not remove the tracks')->withCause(Result::invalidArgumentFailure(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::sentence('the language code "fil"'), \App\Core\Models\LogLevel::Info, \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld));

        $streams = [['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'], ['index' => 9, 'codec_type' => 'video', 'codec_name' => 'mjpeg', 'disposition' => ['attached_pic' => 1]]];
        $result = $this->runTask($this->record('HEVC', new MediaInfoGeneral(imageCount: 1)), Result::successWithArray($streams), extension: 'mov');

        self::assertNotNull(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::in($result));
        self::assertSame([], $this->writes);
    }
}
