<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Convert;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Conversion\MkvConversion;
use App\MediaProcessing\Conversion\MkvConverted;
use App\MediaProcessing\Conversion\MkvTrackChanges;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\MkvSourceTracks;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Plans\TrackEditPresetSkip;
use App\Tasks\Plans\TrackEditRepeatCheck;
use App\Tasks\Plans\TrackSpec;
use App\Tasks\Plans\TrackTitleEdit;
use App\Tasks\Staging\StagingSkips;
use App\Tasks\Staging\StagingSkipSet;
use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditApplier;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\TrackEdit\TrackEditConverter;
use App\Tasks\TrackEdit\TrackEditSecondRun;
use App\Tasks\TrackEdit\TrackEditStartPlanner;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\PlanSource;
use Tests\Support\Tasks\TrackEditConversionFactory;
use Tests\Support\Tasks\TrackEditLeftStatesFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrackRecipes;

final class EditTracksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private bool $dryRun = false;
    private TaskRunOptions $taskRunOptions;
    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    private TaskPlanRegistry $registry;
    private MediaInfoService&Stub $mediainfoService;
    private Config&Stub $config;
    private TrackEditLeftStatesFactory $leftStates;

    protected function setUp(): void
    {
        $this->registry = new TaskPlanRegistry();
        $this->taskRunOptions = new TaskRunOptions();
        $this->leftStates = new TrackEditLeftStatesFactory();
        $this->mediainfoService = self::createStub(MediaInfoService::class);
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturnCallback(fn(): bool => $this->dryRun);
    }

    private function task(?TrackEditApplier $applier = null, ?TrackEditConverter $converter = null, ?LoggerInterface $logger = null, ?StagingSkips $skips = null): EditTracks
    {
        return new EditTracks(
            $this->config,
            $logger ?? self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->registry,
            $applier ?? $this->applier(),
            $this->mediainfoService,
            $this->leftStates->guard(new TrackRecipes()),
            self::createStub(TrackEditStartPlanner::class),
            $converter ?? self::createStub(TrackEditConverter::class),
            TrackEditConversionFactory::create(),
            $this->taskRunOptions,
            $skips ?? self::createConfiguredStub(StagingSkips::class, ['forTask' => new StagingSkipSet()]),
            self::createStub(TaskRunHistory::class),
        );
    }

    /**
     * A real applier whose mkvpropedit/mkvmerge/ffmpeg sub-processors are stubbed
     * to return a success Result. Enough for the applier to reach its Changed
     * disposition without touching the filesystem.
     */
    private function applier(): TrackEditApplier
    {
        $mkvPropEdit = self::createStub(MkvPropEditProcessor::class);
        $mkvPropEdit->method('applyTrackProperties')->willReturn(Result::success());
        return new TrackEditApplier(
            $mkvPropEdit,
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
    }

    private function item(string $path): TaskRunFile
    {
        return new TaskRunFile($path);
    }

    private function conformingRecord(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: true, forced: false)],
        );
    }

    private function leaveSpec(int $id, StreamKind $kind, bool $default): TrackSpec
    {
        return new TrackSpec(
            sourceStreamOrder: $id,
            uid: (string) (1000 + $id),
            streamKind: $kind,
            languageEdit: $kind === StreamKind::Video ? null : 'en',
            titleEdit: new TrackTitleEdit('leave'),
            flags: [
                'default' => $default ? TrackFlagEdit::On : TrackFlagEdit::Off,
                'forced' => TrackFlagEdit::Leave,
                'enabled' => TrackFlagEdit::Leave,
                'hearing_impaired' => TrackFlagEdit::Leave,
                'visual_impaired' => TrackFlagEdit::Leave,
                'commentary' => TrackFlagEdit::Leave,
                'original' => TrackFlagEdit::Leave,
            ],
        );
    }

    private function runOutcome(TaskRunFile $item): ProcessOutcome
    {
        $result = $this->task()->processItem($item);
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        return $outcome;
    }

    /** The video whose last output waits in Staged Files is skipped, so the count leaves it out. */
    public function testTheRunSaysHowManyVideosItConverts(): void
    {
        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);
        $flags = array_fill_keys(['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'], 'leave');
        $entry = static fn(int $id, string $path, bool $converts): array => [
            'media_file_id' => $id,
            'path' => $path,
            'container' => pathinfo($path, PATHINFO_EXTENSION),
            'tracks' => [['source_stream_order' => 0, 'uid' => null, 'stream_kind' => 'video', 'language_edit' => 'en', 'title_edit' => ['operation' => 'leave', 'value' => ''], 'flags' => $flags]],
            'source' => [['source_stream_order' => 0, 'uid' => '', 'stream_kind' => 'video', 'language' => '', 'title' => '']],
        ] + ($converts ? ['converts' => true] : []);
        $parsed = TrackEditPlan::fromArray(['version' => 2, 'entries' => [
            $entry(1, 'D:/m/a.avi', true),
            $entry(2, 'D:/m/b.mov', true),
            $entry(3, 'D:/m/c.mkv', false),
        ]]);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $this->registry->initialize($parsed->getValue(), []);
        $say = function (bool $dryRun, StagingSkipSet $skips): array {
            $this->dryRun = $dryRun;
            $logger = new SpyLogger();
            $task = $this->task(logger: $logger, skips: self::createConfiguredStub(StagingSkips::class, ['forTask' => $skips]));
            (new \ReflectionMethod($task, 'beforeBatch'))->invoke($task, new BatchContext([]));

            return $logger->messagesAt(LogLevel::Info);
        };

        self::assertSame(['2 videos are converted to MKV with their edits.'], $say(false, new StagingSkipSet()));
        self::assertSame(['1 video would be converted to MKV with its edits.'], $say(true, new StagingSkipSet([2 => true])));
        self::assertSame([], $say(false, new StagingSkipSet([1 => true, 2 => true])));
    }

    /** The file has MediaInfo that the time limit kept from being read, so it is no file without any. */
    public function testAMediaInfoReadTheTimeLimitStoppedIsNoFileWithoutMediaInfo(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit));

        self::assertSame(RunStop::TimeLimit, WorkStops::in($this->task()->processItem($this->item('D:/m/x.mkv'))));
    }

    public function testSkipsWhenMediaInfoMissing(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::invalidMetadataFailure('none'));
        $outcome = $this->runOutcome($this->item('D:/m/x.mkv'));
        self::assertSame([true, 'No MediaInfo. Run a scan first'], [$outcome->isSkipped(), $outcome->report?->summary]);
    }

    public function testConformingFileIsCompleted(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
        $entry = new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [
            $this->leaveSpec(0, StreamKind::Video, true),
            $this->leaveSpec(1, StreamKind::Audio, true),
        ], PlanSource::of($this->conformingRecord()));
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $entry]);

        self::assertTrue($this->runOutcome($this->item('D:/m/x.mkv'))->isEvaluated());
    }

    /**
     * A worker runs job after job with one processor, so a task before this one may have left it
     * to install nothing, or to take the output of a tool that failed.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', true])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mkv', false])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mp4', true])]
    public function testAnEditDoesNotTakeTheSettingsOfTheJobBeforeIt(string $container, bool $removesATrack): void
    {
        $path = 'D:/m/x.' . $container;
        $set = [];
        $note = static function (string $name) use (&$set): \Closure {
            return static function (mixed $value) use (&$set, $name): void {
                $set[$name] = $value;
            };
        };
        $merge = self::createStub(MkvMergeProcessor::class);
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $props = self::createStub(MkvPropEditProcessor::class);
        foreach ([$merge, $ffmpeg, $props] as $processor) {
            $processor->method('setFinalize')->willReturnCallback($note('finalize'));
        }
        // The edit in place has no such switch, because its failure is always one.
        foreach ([$merge, $ffmpeg] as $processor) {
            $processor->method('setIsIgnoreErrors')->willReturnCallback($note('ignoreErrors'));
        }
        $ffmpeg->method('setForcedOutputContainer')->willReturnCallback($note('container'));
        $merge->method('remux')->willReturn(Result::commandFailure('stopped'));
        $ffmpeg->method('applyTrackEdits')->willReturn(Result::commandFailure('stopped'));
        $props->method('applyTrackProperties')->willReturn(Result::commandFailure('stopped'));
        $record = new MediaInfoRecord(
            videoTracks: $this->conformingRecord()->videoTracks,
            audioTracks: [...$this->conformingRecord()->audioTracks, new MediaInfoAudio(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'fr', default: false, forced: false)],
        );
        $tracks = [$this->leaveSpec(0, StreamKind::Video, true), $this->leaveSpec(1, StreamKind::Audio, true)];
        if (!$removesATrack) {
            $tracks[] = new TrackSpec(2, '1002', StreamKind::Audio, 'de', new TrackTitleEdit('leave'), []);
        }
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($record));
        $this->registry->initialize(new \stdClass(), [$path => new TrackEditEntry(1, $path, $container, $tracks, PlanSource::of($record))]);
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        $result = $this->task(new TrackEditApplier($props, $merge, $ffmpeg, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), self::trackRecorder(), $normalizer, new TrackSourceMatcher($normalizer)))
            ->processItem($this->item($path));

        self::assertTrue($result->isFailure());
        self::assertSame(($removesATrack ? ['ignoreErrors' => false] : []) + ['finalize' => true] + ($container === 'mp4' ? ['container' => null] : []), $set);
    }

    /** An edit that fails leaves no output behind, which can be as large as the file. */
    public function testEachFileEndsWithItsTempFileDeleted(): void
    {
        $merge = $this->createMock(MkvMergeProcessor::class);
        $merge->expects(self::once())->method('cleanup');
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $ffmpeg->expects(self::once())->method('cleanup');
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        $this->task(new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            $merge,
            $ffmpeg,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            $normalizer,
            new TrackSourceMatcher($normalizer),
        ))->processItemCleanup($this->item('D:/m/x.mkv'));
    }

    /** A truncation diagnosis reaches the batch engine as a failure with a per-file reason. */
    public function testTruncatedSourcePropagatesAFailureInsteadOfAChangedOutcome(): void
    {
        $source = $this->conformingRecord();
        $record = new MediaInfoRecord(
            general: new MediaInfoGeneral(extra: ['IsTruncated' => 'Yes']),
            videoTracks: $source->videoTracks,
            audioTracks: $source->audioTracks,
        );
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($record));
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $this->changedEntry()]);

        $result = $this->task()->processItem($this->item('D:/m/x.mkv'));

        self::assertTrue($result->isCommandFailure());
        self::assertSame('Could not apply the track edits', $result->getMessage());
        self::assertSame('Source is truncated. Track edits were not applied.', $result->getCause()?->getMessage());
    }

    /**
     * A file whose plan names the presets that never settle is skipped with a reason that names
     * them, before the applier sees it, so the file stays as an earlier run left it.
     *
     * @param list<string> $presets
     */
    #[\PHPUnit\Framework\Attributes\TestWith([['Flip default'], 'The tracks are as one run of the preset "Flip default" leaves them, and every further run would change them again, because the edits of the preset undo or repeat one another. Change the preset so that a second run leaves the file as it is'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['A', 'B'], 'The tracks are as one run of the presets "A" and "B" leaves them, and every further run would change them again, because the edits of the presets undo or repeat one another. Change the presets so that a second run leaves the file as it is'])]
    #[\PHPUnit\Framework\Attributes\TestWith([['A', 'B', 'C'], 'The tracks are as one run of the presets "A", "B", and "C" leaves them, and every further run would change them again, because the edits of the presets undo or repeat one another. Change the presets so that a second run leaves the file as it is'])]
    public function testAFileWhosePresetsNeverSettleIsSkippedWithTheirNames(array $presets, string $reason): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
        $entry = new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [
            $this->leaveSpec(0, StreamKind::Video, true),
            $this->leaveSpec(1, StreamKind::Audio, false),
        ], PlanSource::of($this->conformingRecord()), $presets);
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $entry]);
        $mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $mkvPropEdit->expects(self::never())->method('applyTrackProperties');
        $applier = new TrackEditApplier(
            $mkvPropEdit,
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );

        $result = $this->task($applier)->processItem($this->item('D:/m/x.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, $reason], [$outcome->isSkipped(), $outcome->report?->summary]);
    }

    /**
     * A file a preset of the launch skipped is in the plan with the reason, so the run lists it as
     * skipped with that reason, as the task monitor shows it, and the applier never sees it.
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['file_skipped', StreamKind::Audio, 'No audio track other than a commentary track matches ' . NameMark::OPEN . 'Tracks to Keep' . NameMark::CLOSE . ', and the preset skips such a file, because its ' . NameMark::OPEN . 'If None Match' . NameMark::CLOSE . ' setting is ' . NameMark::OPEN . 'Skip the File' . NameMark::CLOSE])]
    #[\PHPUnit\Framework\Attributes\TestWith(['file_skipped', StreamKind::Text, 'No subtitle track other than a commentary track matches ' . NameMark::OPEN . 'Tracks to Keep' . NameMark::CLOSE . ', and the preset skips such a file, because its ' . NameMark::OPEN . 'If None Match' . NameMark::CLOSE . ' setting is ' . NameMark::OPEN . 'Skip the File' . NameMark::CLOSE])]
    #[\PHPUnit\Framework\Attributes\TestWith(['mp4_without_default', StreamKind::Text, 'An MP4 cannot hold this edit, because it needs a ' . NameMark::OPEN . 'Default' . NameMark::CLOSE . ' subtitle track. Turn on ' . NameMark::OPEN . 'Convert Unsupported Videos to MKV' . NameMark::CLOSE . ' to edit it'])]
    public function testAFileAPresetSkipsIsSkippedWithTheReason(string $code, StreamKind $kind, string $reason): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
        $entry = new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [
            $this->leaveSpec(0, StreamKind::Video, true),
            $this->leaveSpec(1, StreamKind::Audio, false),
        ], PlanSource::of($this->conformingRecord()), [], new TrackEditPresetSkip(TrackCompilationNoteCode::from($code), $kind));
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $entry]);
        $mkvPropEdit = $this->createMock(MkvPropEditProcessor::class);
        $mkvPropEdit->expects(self::never())->method('applyTrackProperties');
        $applier = new TrackEditApplier(
            $mkvPropEdit,
            self::createStub(MkvMergeProcessor::class),
            self::createStub(FfmpegProcessor::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );

        $result = $this->task($applier)->processItem($this->item('D:/m/x.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, $reason], [$outcome->isSkipped(), $outcome->report?->summary]);
    }

    /**
     * A file another app replaced after the launch, as Sonarr does at an upgrade, is not the file
     * the presets left, so it fails as any file that no longer matches its plan does rather than
     * being skipped with a reason that is not true of it.
     */
    public function testAFileReplacedAfterTheLaunchIsNotSkippedAsOneThePresetsLeft(): void
    {
        $planned = $this->conformingRecord();
        $replaced = new MediaInfoRecord(
            videoTracks: $planned->videoTracks,
            audioTracks: [...$planned->audioTracks, new MediaInfoAudio(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'es', default: false, forced: false)],
        );
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($replaced));
        $entry = new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [
            $this->leaveSpec(0, StreamKind::Video, true),
            $this->leaveSpec(1, StreamKind::Audio, false),
        ], PlanSource::of($planned), ['Flip default']);
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $entry]);

        $result = $this->task()->processItem($this->item('D:/m/x.mkv'));

        self::assertTrue($result->isCommandFailure(), $result->getMessage());
        self::assertSame('Could not apply the track edits', $result->getMessage());
    }

    /**
     * A schedule and a trigger of the same presets a moment apart are both planned before either
     * runs, so the second run finds the file as the first left it. The worker asks the repeat guard
     * again just before it edits the file and skips it with the guard's reason, where it used to
     * fail it because the track its presets remove was already gone.
     */
    public function testASecondLaunchSkipsAFileTheFirstLeftSinceItsPlan(): void
    {
        $planned = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0, uniqueId: '1000', language: 'en', default: true)],
            audioTracks: [
                new MediaInfoAudio(streamOrder: 1, trackId: 1, uniqueId: '1001', title: '', language: 'en', default: true, forced: false),
                new MediaInfoAudio(streamOrder: 2, trackId: 2, uniqueId: '1002', title: '', language: 'es', default: false, forced: false),
            ],
        );
        $leftByTheFirstRun = $this->conformingRecord();
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($leftByTheFirstRun));
        $check = new TrackEditRepeatCheck('presets-key', ['Remove the second audio track'], 'en');
        $entry = new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [
            $this->leaveSpec(0, StreamKind::Video, true),
            $this->leaveSpec(1, StreamKind::Audio, true),
        ], PlanSource::of($planned), [], null, $check);
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $entry]);
        $left = new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils()))->fromMediaInfo($leftByTheFirstRun, 1, 'D:/m/x.mkv', 'mkv', 'en');
        self::assertTrue($left->isSuccess());

        $beforeTheFirstRunLeftIt = $this->task()->processItem($this->item('D:/m/x.mkv'));
        self::assertTrue($beforeTheFirstRunLeftIt->isCommandFailure(), 'a file no run left fails as one that no longer matches its plan');

        self::assertTrue($this->leftStates->repository->remember('presets-key', TrackEditSecondRun::stateKey($left->getValue()), 1000)->isSuccess());
        $result = $this->task()->processItem($this->item('D:/m/x.mkv'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, 'The tracks are as one run of the preset "Remove the second audio track" leaves them, and every further run would change them again, because the edits of the preset undo or repeat one another. Change the preset so that a second run leaves the file as it is'], [$outcome->isSkipped(), $outcome->report?->summary]);
    }

    public function testUnsupportedContainerSkips(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
        $entry = new TrackEditEntry(1, 'D:/m/x.avi', 'avi', [$this->leaveSpec(0, StreamKind::Video, true)], PlanSource::of($this->conformingRecord()));
        $this->registry->initialize(new \stdClass(), ['D:/m/x.avi' => $entry]);

        self::assertTrue($this->runOutcome($this->item('D:/m/x.avi'))->isSkipped());
    }

    public function testPickerLaunchWithoutRecipeSkips(): void
    {
        // No plan entry to planner runs from options. audio_lang_order requires 'ja',
        // but the file only has 'en' to planner skips loudly.
        $this->config = self::createStub(Config::class);
        $this->runOptions = self::createStub(RunOptions::class);
        $this->config->method('runOptions')->willReturn($this->runOptions);
        $this->runOptions->method('isDryRun')->willReturn(false);
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));

        self::assertTrue($this->runOutcome($this->item('D:/m/x.mkv'))->isSkipped());
    }

    /**
     * Arm the run's two master side-effect switches.
     *
     * It lives on RunOptions rather than in this task's own option map: it is a
     * MASTER option ({@see \App\Tasks\Execution\Models\MasterOptions}, section
     * `side_effects`), so the whole precedence chain. Engine baseline, the
     * `tasks.default_*` settings, the task defaults, the preset, the per-run checkbox.
     * Has already resolved by the time the task reads them. Coercion of a posted
     * `'0'` / `'false'` therefore belongs to that pipeline, and is pinned in
     * {@see \Tests\Unit\Tasks\Execution\Support\TaskOptionApplierTest}, not here.
     */
    private function armBroadcast(bool $ask): void
    {
        $this->runOptions->method('isAskConnectionsToRescan')->willReturn($ask);
    }

    /**
     * A plan that genuinely changes the video title to the real applier returns a Changed
     * disposition (a title edit on a supported mkv). The mocked mkvpropedit processor
     * no-ops; the disposition is what the tests assert on.
     */
    private function armChangedFile(): void
    {
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $this->changedEntry()]);
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
    }

    /**
     * A Changed outcome always marks the item changed; the downstream rescan
     * (needsUpdate) is gated on the run's `ask_connections_to_rescan` switch.
     */
    #[DataProvider('updateServarrGatingCases')]
    public function testChangedOutcomeGatesTheRescanOnTheRunsChoice(bool $ask, bool $expectNeedsUpdate): void
    {
        $this->armChangedFile();
        $this->armBroadcast($ask);

        $outcome = $this->runOutcome($this->item('D:/m/x.mkv'));

        self::assertTrue($outcome->changed);
        self::assertSame($expectNeedsUpdate, $outcome->needsUpdate);
    }

    /** @return array<string, array{bool, bool}> */
    public static function updateServarrGatingCases(): array
    {
        return [
            'armed triggers rescan' => [true, true],
            'opt-out suppresses rescan' => [false, false],
        ];
    }

    /**
     * A run that asks no connection raises no rescan. See docs/CONNECTIONS.md "Scan requests".
     *
     * `needsUpdate` is also what makes
     * {@see \App\Tasks\Batch\Processors\GroupCompletionTracker} fire at all, so an
     * unarmed run does not merely send an empty broadcast. It never reaches one.
     */
    public function testChangedOutcomeAsksForNoRescanWhenTheRunAsksNone(): void
    {
        $this->armChangedFile();
        // Deliberately NOT armed: the stub answers false.

        $outcome = $this->runOutcome($this->item('D:/m/x.mkv'));

        self::assertTrue($outcome->changed);
        self::assertFalse($outcome->needsUpdate);
        self::assertSame('Edited the tracks', $outcome->report?->summary, 'a title edit removes no track');
    }

    /**
     * A plan entry that changes the video title while retaining audio (the safety
     * minimum). The real applier detects the title change and returns Changed.
     */
    private function changedEntry(?MediaInfoRecord $record = null): TrackEditEntry
    {
        $video = new TrackSpec(
            sourceStreamOrder: 0,
            uid: '1000',
            streamKind: StreamKind::Video,
            languageEdit: null,
            titleEdit: new TrackTitleEdit('set', 'New Title'),
            flags: $this->leaveFlags(false),
        );
        return new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [$video, $this->leaveSpec(1, StreamKind::Audio, true)], PlanSource::of($record ?? $this->conformingRecord()));
    }

    /** @return array<string, TrackFlagEdit> */
    private function leaveFlags(bool $default): array
    {
        return [
            'default' => $default ? TrackFlagEdit::On : TrackFlagEdit::Off,
            'forced' => TrackFlagEdit::Leave,
            'enabled' => TrackFlagEdit::Leave,
            'hearing_impaired' => TrackFlagEdit::Leave,
            'visual_impaired' => TrackFlagEdit::Leave,
            'commentary' => TrackFlagEdit::Leave,
            'original' => TrackFlagEdit::Leave,
        ];
    }

    /** A dry run projects the same edit that a real run sends to the processor. */
    #[DataProvider('editCases')]
    public function testDryAndRealEditsReportTheirEffects(bool $dryRun, int $removed): void
    {
        $this->dryRun = $dryRun;
        $this->armBroadcast(true);
        $base = $this->conformingRecord();
        $record = new MediaInfoRecord(
            videoTracks: $base->videoTracks,
            audioTracks: $base->audioTracks,
            textTracks: array_slice([
                new MediaInfoText(streamOrder: 2, uniqueId: '1002', language: 'ja', title: 'Signs'),
                new MediaInfoText(streamOrder: 3, uniqueId: '1003', language: '', title: 'Unknown'),
            ], 0, $removed),
        );
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($record));
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => $this->changedEntry($record)]);
        $props = $this->createMock(MkvPropEditProcessor::class);
        $merge = $this->createMock(MkvMergeProcessor::class);
        $ffmpeg = $this->createMock(FfmpegProcessor::class);
        $props->expects($removed === 0 ? self::once() : self::never())->method('setIsDryRun')->with($dryRun);
        $merge->expects($removed > 0 ? self::once() : self::never())->method('setIsDryRun')->with($dryRun);
        $props->expects($removed === 0 ? self::once() : self::never())
            ->method('applyTrackProperties')->willReturn(Result::success());
        $merge->expects($removed > 0 ? self::once() : self::never())
            ->method('remux')->willReturn(Result::success());
        $ffmpeg->expects(self::never())->method('applyTrackEdits');
        $applier = new TrackEditApplier($props, $merge, $ffmpeg, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), self::trackRecorder(), new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())));

        $result = $this->task($applier)->processItem($this->item('D:/m/x.mkv'));
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        $verb = $dryRun ? 'Would remove' : 'Removed';
        $items = array_slice([['text' => 'Text, ja', 'title' => 'Signs'], ['text' => 'Text', 'title' => 'Unknown']], 0, $removed);

        self::assertSame([
            !$dryRun, $dryRun, !$dryRun,
            $removed === 0 ? ($dryRun ? 'Would edit the tracks' : 'Edited the tracks') : $verb . ' ' . $removed . ($removed === 1 ? ' track' : ' tracks'),
            $removed === 0 ? [] : [[$verb, $items, \App\Tasks\Batch\Results\FileReportTagTone::Removed]],
        ], [
            $outcome?->changed, $outcome?->wouldChange, $outcome?->needsUpdate, $outcome?->report?->summary,
            array_map(static fn($detail): array => [$detail->label, $detail->items, $detail->tone], $outcome->report->details ?? []),
        ]);
    }

    /** @return array<string, array{bool, int}> */
    public static function editCases(): array
    {
        return ['preview props' => [true, 0], 'real props' => [false, 0], 'preview one drop' => [true, 1],
            'real one drop' => [false, 1], 'preview two drops' => [true, 2], 'real two drops' => [false, 2]];
    }

    /** A conforming plan remains evaluated in a dry run without predicting a change. */
    public function testDryRunOfAConformingPlanHasNoEffect(): void
    {
        $this->dryRun = true;
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
        $this->registry->initialize(new \stdClass(), ['D:/m/x.mkv' => new TrackEditEntry(1, 'D:/m/x.mkv', 'mkv', [
            $this->leaveSpec(0, StreamKind::Video, true), $this->leaveSpec(1, StreamKind::Audio, true),
        ], PlanSource::of($this->conformingRecord()))]);
        $outcome = $this->runOutcome($this->item('D:/m/x.mkv'));

        self::assertSame([true, false, false, 'The tracks already match the edit'], [$outcome->isEvaluated(), $outcome->hasEffect(), $outcome->needsUpdate, $outcome->report?->summary]);
    }

    /** An unavailable record is skipped before any plan is applied. */
    public function testAnUnavailableRecordHasASkipReason(): void
    {
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject(new \stdClass()));
        $result = $this->task()->processItem($this->item('D:/m/x.mkv'));

        $outcome = $result->isSuccess() ? $result->getValue() : null;
        self::assertSame([true, 'Skipped: MediaInfo is unavailable for this file.'], [$outcome?->isSkipped(), $result->getMessage()]);
    }

    /** A competing run prevents a real edit while a dry run needs no claim. */
    #[DataProvider('claimCases')]
    public function testAClaimedFileStopsBeforeTheApplier(bool $dryRun): void
    {
        $this->dryRun = $dryRun;
        $path = $this->createTemporaryFile('edit-tracks-claim', 'x.mkv');
        $entry = $this->changedEntry();
        $this->registry->initialize(new \stdClass(), [$path => new TrackEditEntry(1, $path, 'mkv', $entry->tracks, $entry->source)]);
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($this->conformingRecord()));
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects($dryRun ? self::never() : self::once())->method('tryClaimFileForProcessing')
            ->with(7, 0, $path)->willReturn(Result::successWithBool(false));
        $queue->expects(self::never())->method('releaseFileClaim');
        $props = $this->createMock(MkvPropEditProcessor::class);
        $props->expects($dryRun ? self::once() : self::never())->method('applyTrackProperties')->willReturn(Result::success());
        $task = $this->task(new TrackEditApplier($props, self::createStub(MkvMergeProcessor::class), self::createStub(FfmpegProcessor::class), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class), self::trackRecorder(), new TrackLanguageNormalizer(new LanguageUtils()), new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils()))));
        $item = $this->item($path);
        $batch = new BatchContext([$item]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, self::createStub(LoggerInterface::class), 7, new TaskDeadline(new SettableMonotonicClock())));

        $task->processBatch($batch);

        self::assertSame(
            [$dryRun, !$dryRun, $dryRun ? 'Would edit the tracks' : 'Another task kept the file locked for 0 s'],
            [$batch->getOutcome($item)?->wouldChange, $batch->getOutcome($item)?->isFailed(), $batch->getOutcome($item)?->report?->summary],
        );
    }

    /** @return array<string, array{bool}> */
    public static function claimCases(): array
    {
        return ['preview' => [true], 'real' => [false]];
    }

    /** The task reports every disposition returned by its applier. */
    #[DataProvider('reportCases')]
    public function testEachResultCarriesItsReport(string $mode, string $summary): void
    {
        $this->dryRun = $mode === 'dry';
        $record = $this->conformingRecord();
        if ($mode === 'apply') {
            $record = new MediaInfoRecord(general: new MediaInfoGeneral(extra: ['IsTruncated' => 'Yes']), videoTracks: $record->videoTracks, audioTracks: $record->audioTracks);
        }
        $this->mediainfoService->method('getMediaInfo')->willReturn($mode === 'probe' ? Result::commandFailure('/tool/probe failure') : Result::successWithObject($record));
        $path = $mode === 'skip' ? 'D:/m/x.avi' : 'D:/m/x.mkv';
        if ($mode !== 'no-plan') {
            $entry = $mode === 'unchanged' ? new TrackEditEntry(1, $path, 'mkv', [
                $this->leaveSpec(0, StreamKind::Video, true), $this->leaveSpec(1, StreamKind::Audio, true),
            ], PlanSource::of($this->conformingRecord())) : $this->changedEntry();
            $this->registry->initialize(new \stdClass(), [$path => $entry]);
        }
        $result = $this->task()->processItem($this->item($path));
        if ($mode === 'apply') {
            self::assertTrue($result->isFailure());
            $report = \App\Tasks\Batch\Results\FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/tool', $report->summary);
            self::assertNotEmpty($report->details);
            return;
        }
        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertSame(
            [in_array($mode, ['skip', 'no-plan', 'probe'], true), $mode === 'changed', $mode === 'dry', false],
            [$outcome->isSkipped(), $outcome->changed, $outcome->wouldChange, $outcome->matched],
        );
        self::assertSame($summary, $outcome->report?->summary);
        self::assertSame([], $outcome->report->details);
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportCases(): iterable
    {
        foreach ([
            'unchanged' => 'The tracks already match the edit', 'changed' => 'Edited the tracks', 'dry' => 'Would edit the tracks',
            'skip' => NameMark::fromStars('*Edit Tracks* cannot write the tracks of a video in the AVI format. Turn on *Convert Unsupported Videos to MKV* to edit it') , 'no-plan' => 'The track edit plan has no entry for this file',
            'probe' => 'No MediaInfo. Run a scan first', 'apply' => 'Could not apply the track edits',
        ] as $mode => $summary) {
            yield $mode => [$mode, $summary];
        }
    }

    private static function trackRecorder(): TrackPropertyRecorder
    {
        $recorder = self::createStub(TrackPropertyRecorder::class);
        $recorder->method('read')->willReturn(Result::successWithArray([]));

        return $recorder;
    }

    /** An AVI whose audio has no language, and the plan that gives it one. */
    private function aviEdit(?string $language = 'en', string $path = 'D:/m/x.avi'): TaskRunFile
    {
        $record = new MediaInfoRecord(
            videoTracks: [new MediaInfoVideo(streamOrder: 0, trackId: 0)],
            audioTracks: [new MediaInfoAudio(streamOrder: 1, trackId: 1)],
        );
        $this->mediainfoService->method('getMediaInfo')->willReturn(Result::successWithObject($record));
        $leave = array_fill_keys(['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'], TrackFlagEdit::Leave);
        $this->registry->initialize(new \stdClass(), [$path => new TrackEditEntry(1, $path, 'avi', [
            new TrackSpec(0, null, StreamKind::Video, null, new TrackTitleEdit('leave'), $leave),
            new TrackSpec(1, null, StreamKind::Audio, $language, new TrackTitleEdit('leave'), $leave),
        ], PlanSource::of($record))]);

        return $this->item($path);
    }

    /** @param Result<MkvConverted> $converted */
    private function converter(Result $converted, int $times): TrackEditConverter
    {
        $conversion = $this->createMock(MkvConversion::class);
        $conversion->method('readOriginal')->willReturn(Result::successWithObject(new MediaInfoRecord()));
        $conversion->expects(self::exactly($times))->method('convert')->willReturnCallback(
            static function (TaskRunFile $file, MediaInfoRecord $original, float $ratio, float $seconds, bool $ignoreErrors, MkvTrackChanges $changes) use ($converted): Result {
                self::assertSame(['--video-tracks', '7', '--audio-tracks', '9', '--no-subtitles', '--language', '9:en'], $changes->options, 'the edit is in the conversion, under the ids of mkvmerge');
                self::assertSame(['0:7', '0:9'], $changes->order);

                return $converted;
            },
        );
        $ids = self::createStub(MkvSourceTracks::class);
        $ids->method('trackIds')->willReturn(Result::successWithArray([0 => 7, 1 => 9]));

        return new TrackEditConverter($this->applier(), $conversion, $ids, self::createStub(ResultHandler::class));
    }

    /** With the option on, the edit and the conversion are one run and one new file. */
    public function testAnUnsupportedVideoIsConvertedWithItsEdit(): void
    {
        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);
        $file = $this->aviEdit();

        $result = $this->task(null, $this->converter(Result::successWithObject(new MkvConverted('out.mkv', 1, 1, '')), 1))->processItem($file);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->changed);
        self::assertNull($outcome->reviewReason);
        self::assertSame('Converted AVI to MKV and edited the tracks', $outcome->report?->summary);
    }

    /** What the MKV is told without, though nothing a player shows is missing, stands on the row, and nothing waits for a look. */
    public function testWhatAConversionSaysOfAWholeVideoStandsOnTheRow(): void
    {
        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);

        $outcome = $this->task(null, $this->converter(Result::successWithObject(new MkvConverted('out.mkv', 1, 1, '', 'A note of the video.')), 1))->processItem($this->aviEdit())->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertNull($outcome->reviewReason);
        self::assertContains('A note of the video.', array_column($outcome->report->details ?? [], 'text'));
    }

    /** A conversion that had to leave a track out is held for a look, with what it left out. */
    public function testAConversionThatLeftATrackOutNeedsALook(): void
    {
        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);
        $file = $this->aviEdit();

        $outcome = $this->task(null, $this->converter(Result::successWithObject(new MkvConverted('out.mkv', 1, 1, 'mkvmerge left out 1 subtitle track.')), 1))->processItem($file)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame('mkvmerge left out 1 subtitle track.', $outcome->reviewReason);
    }

    /** An applier whose FFmpeg copy into a MOV refuses, because the copy would lose a language QuickTime's table does not hold. */
    private function applierWhoseMovCopyRefuses(): TrackEditApplier
    {
        $refusal = Result::invalidArgumentFailure(\App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::sentence('the language code "fil"'), LogLevel::Info, \App\MediaProcessing\Pipeline\Services\MovLanguageRefusal::NotHeld);
        $ffmpeg = self::createStub(FfmpegProcessor::class);
        $ffmpeg->method('applyTrackEdits')->willReturn(Result::commandFailure('Track edit failed: refused')->withCause($refusal));

        return new TrackEditApplier(
            self::createStub(MkvPropEditProcessor::class),
            self::createStub(MkvMergeProcessor::class),
            $ffmpeg,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::trackRecorder(),
            new TrackLanguageNormalizer(new LanguageUtils()),
            new TrackSourceMatcher(new TrackLanguageNormalizer(new LanguageUtils())),
        );
    }

    /**
     * A MOV whose copy would lose a language QuickTime's table does not hold, on a track the edit
     * leaves, is made an MKV with its edit while Convert Unsupported Videos to MKV is on.
     */
    public function testAMovWhoseCopyWouldLoseALanguageIsConvertedWithTheOptionOn(): void
    {
        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);
        $file = $this->aviEdit('en', 'D:/m/x.mov');

        $outcome = $this->task($this->applierWhoseMovCopyRefuses(), $this->converter(Result::successWithObject(new MkvConverted('out.mkv', 1, 1, '')), 1))->processItem($file)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, 'Converted MOV to MKV and edited the tracks'], [$outcome->changed, $outcome->report?->summary]);
    }

    /** With the option off, such a MOV is skipped with the reason, which names the language and the option. */
    public function testAMovWhoseCopyWouldLoseALanguageIsSkippedWithTheOptionOff(): void
    {
        $file = $this->aviEdit('en', 'D:/m/x.mov');

        $outcome = $this->task($this->applierWhoseMovCopyRefuses(), $this->converter(Result::commandFailure('never'), 0))->processItem($file)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame([true, NameMark::fromStars('A MOV file cannot hold this edit, because it cannot hold the language code "fil". Turn on *Convert Unsupported Videos to MKV* to edit it')], [$outcome->isSkipped(), $outcome->report?->summary]);
    }

    /** Off, the video is skipped and the reason names the option, and nothing is converted. */
    public function testAnUnsupportedVideoIsSkippedWithTheOptionOff(): void
    {
        $file = $this->aviEdit();

        $outcome = $this->task(null, $this->converter(Result::commandFailure('never'), 0))->processItem($file)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame(NameMark::fromStars('*Edit Tracks* cannot write the tracks of a video in the AVI format. Turn on ') . NameMark::of(TrackEditConversion::LABEL) . ' to edit it', $outcome->report?->summary);
    }

    /** A video with no edit, an audio file, and a dry run are never converted. */
    #[\PHPUnit\Framework\Attributes\TestWith([null, 'D:/m/x.avi', false, 'The tracks already match the edit'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['en', 'D:/m/x.mp3', false, 'Track edits skip the "mp3" container. ' . NameMark::OPEN . 'Convert to MKV' . NameMark::CLOSE . ' first'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['en', 'D:/m/x.wmv', false, NameMark::OPEN . 'Edit Tracks' . NameMark::CLOSE . ' cannot edit the tracks of a video in the WMV format, because it cannot be converted to MKV'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['en', 'D:/m/x.avi', true, 'Would convert AVI to MKV and edit the tracks'])]
    public function testNothingElseIsConverted(?string $language, string $path, bool $dryRun, string $says): void
    {
        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);
        $this->dryRun = $dryRun;
        $file = $this->aviEdit($language, $path);

        $outcome = $this->task(null, $this->converter(Result::commandFailure('never'), 0))->processItem($file)->getValue();

        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertFalse($outcome->changed);
        self::assertSame($dryRun, $outcome->wouldChange);
        self::assertSame($says, $outcome->report?->summary);
    }

    /** With the option on, the run also takes the videos it converts, and a list a person set stays. */
    public function testTheOptionWidensTheTasksOwnExtensions(): void
    {
        $taken = null;
        $this->runOptions->method('getIncludeExtensions')->willReturn(['mkv', 'mp4', 'm4v', 'mov']);
        $this->runOptions->method('replaceIncludeExtensions')->willReturnCallback(static function (array $extensions) use (&$taken): void {
            $taken = $extensions;
        });

        self::assertTrue($this->task()->prepareDiscovery()->isSuccess());
        self::assertNull($taken, 'the option is off');

        $this->taskRunOptions->initialize([TrackEditConversion::OPTION => true]);
        self::assertTrue($this->task()->prepareDiscovery()->isSuccess());
        self::assertContains('avi', (array) $taken);
        self::assertNotContains('mp3', (array) $taken);
    }
}
