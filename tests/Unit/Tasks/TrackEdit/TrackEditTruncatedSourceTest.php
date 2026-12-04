<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditDisposition;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\PlanSource;

/** Exercises the saved truncated Matroska probe through the parser and Apply boundary. */
final class TrackEditTruncatedSourceTest extends TestCase
{
    #[DataProvider('applyModes')]
    public function testTruncatedSourceFailsBeforeAnyProcessorRuns(bool $remux, bool $dryRun): void
    {
        $record = $this->record();
        self::assertNotNull($record->general);
        self::assertSame('Yes', $record->general->extra['IsTruncated']);
        self::assertSame(100000, $record->general->fileSize);
        $props = self::createMock(MkvPropEditProcessor::class);
        $props->expects(self::never())->method('applyTrackProperties');
        $merge = self::createMock(MkvMergeProcessor::class);
        $merge->expects(self::never())->method('remux');
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $applier = new TrackEditApplier($props, $merge, $ffmpeg, new SpyLogger(), self::createStub(ResultHandler::class), self::trackRecorder(), new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())));

        $result = $applier->apply(new TaskRunFile('/fixtures/truncated.mkv'), $this->entry($record, $remux), $record, $dryRun);

        self::assertTrue($result->isInvalidMetadataFailure());
        self::assertSame('Source is truncated. Track edits were not applied.', $result->getMessage());
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function applyModes(): iterable
    {
        yield 'property edit' => [false, false];
        yield 'subtitle swap' => [true, false];
        yield 'property dry run' => [false, true];
        yield 'subtitle swap dry run' => [true, true];
    }

    #[DataProvider('shortClipModes')]
    public function testAValidShortClipRemainsEligible(bool $remux): void
    {
        $source = $this->record();
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(fileSize: 80000, duration: 0.5),
            videoTracks: $source->videoTracks,
            audioTracks: $source->audioTracks,
            textTracks: $source->textTracks,
        );
        $props = self::createStub(MkvPropEditProcessor::class);
        $props->method('applyTrackProperties')->willReturn(Result::success());
        $merge = self::createStub(MkvMergeProcessor::class);
        $merge->method('remux')->willReturn(Result::success());
        $applier = new TrackEditApplier($props, $merge, self::createStub(FfmpegProcessor::class), new SpyLogger(), self::createStub(ResultHandler::class), self::trackRecorder(), new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())));

        $result = $applier->apply(new TaskRunFile('/fixtures/short.mkv'), $this->entry($record, $remux), $record, false);

        self::assertTrue($result->isSuccess());
        self::assertSame(TrackEditDisposition::Changed, $result->getValue());
    }

    /** @return iterable<string, array{bool}> */
    public static function shortClipModes(): iterable
    {
        yield 'property edit' => [false];
        yield 'subtitle swap' => [true];
    }

    /** Parses the recorded probe without running any external tool. */
    private function record(): MediaInfoRecord
    {
        $path = dirname(__DIR__, 3) . '/Fixtures/MediaInfo/truncated-matroska.json';
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        $json = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertArrayHasKey('media', $json);
        $parser = new MediaInfoJsonParser(new SpyLogger(), new LanguageUtils(), new MusicTagNormalizer());
        return $parser->parse(['media' => $json['media']], 1, 0, 100000);
    }

    /** Builds the audit's audio Default edit or subtitle swap against the parsed UIDs. */
    private function entry(MediaInfoRecord $record, bool $remux): TrackEditEntry
    {
        $tracks = [];
        foreach ([[$record->videoTracks, StreamKind::Video], [$record->audioTracks, StreamKind::Audio], [$record->textTracks, StreamKind::Text]] as [$source, $kind]) {
            foreach ($source as $track) {
                self::assertNotNull($track->streamOrder);
                $tracks[] = new TrackSpec(
                    sourceStreamOrder: $track->streamOrder,
                    uid: $track->uniqueId,
                    streamKind: $kind,
                    languageEdit: null,
                    titleEdit: new TrackTitleEdit('leave'),
                    flags: $kind === StreamKind::Audio && !$remux ? ['default' => TrackFlagEdit::On] : [],
                );
            }
        }
        if ($remux) {
            [$tracks[2], $tracks[3]] = [$tracks[3], $tracks[2]];
        }
        return new TrackEditEntry(1, '/fixtures/truncated.mkv', 'mkv', array_values($tracks), PlanSource::of($record));
    }

    private static function trackRecorder(): TrackPropertyRecorder
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));

        return $recorder;
    }
}
