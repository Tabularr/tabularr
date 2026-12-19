<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsAudioFfmpegCannotDecode;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use DI\DependencyException;
use DI\NotFoundException;

/** @return Result<null> */
#[Task(
    key          : '44b898bb',
    label        : 'Fix AAC 5.1 Channel Layout',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    lossy        : true,
    stagesOutput : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It re-encodes each hexagonal track as the one standard 5.1 layout, so the output holds no choice a person could correct.',
    ]),
    description  : '6-channel AAC tracks are re-encoded as standard 5.1 when an encoder such as HandBrake or Tdarr wrote them in the hexagonal layout, which plays the dialogue from the wrong speakers.',
    icon         : 'fa-wave-square',
    category     : 'audio',
    defaults     : [
        // A run on a folder never hands it the music beside the videos.
        'include_extensions' => ['@video'],
        'skip_processed'          => false,
        'fallback_audio_bitrate'  => self::DEFAULT_FALLBACK_AUDIO_BITRATE,
        'channel_layouts'         => self::DEFAULT_CHANNEL_LAYOUTS,
        'target_codec'            => self::DEFAULT_TARGET_CODEC,
        'audio_bitrate_kbps'      => self::DEFAULT_AUDIO_BITRATE_KBPS,
    ],
    optionsSchema: [
        [
            'key'         => 'channel_layouts',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::ChannelLayout,
            'label'       => 'Channel Layouts to Fix',
            'description' => 'A 6-channel AAC track whose MediaInfo channel layout is exactly one of these, including case, is re-encoded. A blank list fixes nothing.',
        ],
        [
            'key'         => 'target_codec',
            'type'        => 'select',
            'label'       => 'Output Audio Codec',
            'description' => 'Fixed tracks use this codec, with 6 channels in the standard 5.1 layout.',
            'options'     => [
                ['value' => 'aac', 'label' => 'AAC'],
                ['value' => 'ac3', 'label' => 'AC-3'],
                ['value' => 'eac3', 'label' => 'E-AC-3'],
            ],
        ],
        [
            'key'         => 'audio_bitrate_kbps',
            'type'        => 'number',
            'label'       => 'Output Audio Bitrate',
            'description' => 'Every fixed track is re-encoded at this bitrate. 0 matches each source track\'s own bitrate.',
            'min'         => 0,
            'unit'        => 'kbps',
        ],
        [
            'key'         => 'fallback_audio_bitrate',
            'type'        => 'text',
            'label'       => 'Fallback Audio Bitrate',
            'description' => 'A track is re-encoded with FFmpeg at this bitrate, such as 384k, when it reports no bitrate of its own and ' . NameMark::OPEN . 'Output Audio Bitrate' . NameMark::CLOSE . ' is 0.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    // Every fix is an FFmpeg re-encode.
    notice: [
        'message' => 'This fix re-encodes affected audio with a lossy codec, which can reduce audio quality. Video is copied without re-encoding.',
        'type' => 'warning',
    ],
    toolsFor: [
        'Every file it rewrites' => [ExternalTool::Ffmpeg, ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class FixIncompatibleAac extends AbstractBatchProcessor
{
    use SkipsAudioFfmpegCannotDecode;

    /**
     * A fallback alone. The re-encode matches the source track's own bitrate whenever
     * mediainfo reports one, and needs an answer when it does not.
     */
    public const string DEFAULT_FALLBACK_AUDIO_BITRATE = '384k';

    /** @var list<string> */
    public const array DEFAULT_CHANNEL_LAYOUTS = [FfmpegProcessor::AAC_INCOMPATIBLE_LAYOUT];

    public const string DEFAULT_TARGET_CODEC = 'aac';

    /** 0 matches the source track's own bitrate. */
    public const int DEFAULT_AUDIO_BITRATE_KBPS = 0;

    /** The ffmpeg encoder of each codec choice, keyed to the MediaInfo format it produces. */
    private const array CODEC_FORMATS = ['aac' => 'AAC', 'ac3' => 'AC-3', 'eac3' => 'E-AC-3'];

    #[SkipReason(when: 'No audio track is AAC with 6 channels in one of *Channel Layouts to Fix*, as MediaInfo reads it.')]
    private const string NOTHING_TO_FIX = 'No 6-channel AAC track uses an incompatible layout';

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService  $mediainfoService,
        private readonly FfmpegProcessor   $ffmpegProcessor,
        private readonly TaskRunFileFactory  $taskRunFileFactory,
        private readonly TaskRunOptions    $taskRunOptions,
        private readonly LiveFileQuery   $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The videos with a stored 6-channel AAC track in one of Channel Layouts to Fix, the
     * test {@see processItem()} applies to each track. The layouts compare case-sensitively
     * in both, and an empty list selects nothing.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $where = SqlFragment::merge(
            '',
            SqlFragment::raw("EXISTS (SELECT 1 FROM mediainfo_audio_tracks ma WHERE ma.media_file_id = mf.id AND ma.format = 'AAC' AND ma.channels = 6 AND "),
            SqlFragment::inList('ma.channel_layout', $this->channelLayouts(), $allocator),
            SqlFragment::raw(')'),
        );

        return $this->liveFileQuery->select($where, $allocator);
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $undecodable = self::undecodableAudioSkip($taskRunFile);
        if ($undecodable !== null) {
            return $undecodable;
        }
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }

        $layouts = $this->channelLayouts();
        $audioTracks = [];
        $fixedTags = [];
        foreach ($mediainfoResult->getValue()->audioTracks as $track) {
            $trackId = (string) ($track->trackId ?? 0);
            $trackFormat = $track->format ?? '';
            $trackCodecId = $track->codecId ?? '';
            $trackBitrate = (string) ($track->bitRate ?? '');
            $trackChannels = (string) ($track->channels ?? '');
            $trackChannelLayout = $track->channelLayout ?? '';
            $audioTracks[] = [
                'track_id'       => $trackId,
                'format'         => $trackFormat,
                'codec_id'       => $trackCodecId,
                'bitrate'        => $trackBitrate,
                'channels'       => $trackChannels,
                'channel_layout' => $trackChannelLayout,
            ];
            if ($trackFormat === 'AAC'
                && $trackChannels === '6'
                && in_array($trackChannelLayout, $layouts, true)
            ) {
                $fixedTags[] = ['text' => 'Track ' . $trackId . ', ' . $trackChannelLayout, 'title' => 'AAC with 6 channels'];

                $this->logger->debug('Tracks to fix: ');
                $this->logger->debug(
                    'Track ID #: ' . $trackId . ', '
                    . 'Format: ' . $trackFormat . ', '
                    . 'CodecID: ' . $trackCodecId . ', '
                    . 'Bitrate: ' . $trackBitrate . ', '
                    . 'Channels: ' . $trackChannels . ', '
                    . 'Layout: ' . $trackChannelLayout,
                );

            }
        }

        if ($fixedTags === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NOTHING_TO_FIX));
        }


        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($this->reencodedReport($fixedTags, true))->build(),
            );
        }

        // The audio re-encode runs from here, so the file is claimed for the whole fix and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $this->ffmpegProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setFinalize(false);
        // The re-encode writes the source's own container and installs it under the
        // source's extension, so an MP4 stays an MP4.
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setForcedOutputContainer(null);

        $this->logger->echo('');
        $this->logger->verbose('Attempting to fix AAC 6-channel layout...');

        // A second dry-run check here is unreachable behind the gate above, and silencing
        // it with an if.alwaysFalse ignore only hides a correct analyzer verdict. Naming
        // that ignore rule in full, with its leading at-sign, re-arms it, because PHPStan
        // reads the token out of any comment, including one describing it.
        $fixResult = $this->ffmpegProcessor->fixAac6ChannelLayout(
            $taskRunFile,
            $audioTracks,
            Cast::toString(
                $this->taskRunOptions->get('fallback_audio_bitrate', self::DEFAULT_FALLBACK_AUDIO_BITRATE),
                self::DEFAULT_FALLBACK_AUDIO_BITRATE,
            ),
            $layouts,
            $this->targetCodec(),
            max(0, Cast::toInt($this->taskRunOptions->get('audio_bitrate_kbps', self::DEFAULT_AUDIO_BITRATE_KBPS), self::DEFAULT_AUDIO_BITRATE_KBPS)),
        )->log($this->resultHandler, __METHOD__);
        if ($fixResult->isFailure()) {
            return Result::commandFailure('Could not re-encode the audio tracks')->withCause($fixResult);
        }

        // Verify the new file.
        // The path is carried up and never recomputed. An output temp name ends in a
        // random suffix, so the only thing that knows where the output is, is whatever
        // wrote it.
        $tempFile = $this->ffmpegProcessor->getTempFile();
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
        }
        $newResult = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)
            ->log($this->resultHandler, __METHOD__);
        if ($newResult->isFailure()) {
            return Result::dependencyFailure('Could not read the output file')->withCause($newResult);
        }
        if ($newResult->getValue()->audioTracks === []) {
            return Result::dependencyFailure('The output has no audio track');
        }
        // Fixed means a 6-channel track in the target codec exists and no AAC track still
        // carries one of the incompatible layouts.
        $targetFormat = self::CODEC_FORMATS[$this->targetCodec()];
        $hasFixedTrack = false;
        $isFixed = true;
        foreach ($newResult->getValue()->audioTracks as $track) {
            if ($track->channels !== 6) {
                continue;
            }
            if ($track->format === 'AAC' && in_array($track->channelLayout, $layouts, true)) {
                $isFixed = false;
            }
            if ($track->format === $targetFormat) {
                $hasFixedTrack = true;
            }
        }
        $isFixed = $isFixed && $hasFixedTrack;

        if (!$isFixed) {
            // This returns rather than falling through to finalize(). Falling through after
            // deleting the temp file it would have installed makes the failed verification
            // decide nothing, because the run's outcome then comes from whatever
            // installNewVersion() makes of a path that no longer exists. RebuildFrameCountMetadata,
            // FixIsStreamable and RebuildTrackSizeMetadata all return here too.
            $this->ffmpegProcessor->cleanup();
            return Result::commandFailure('The re-encoded track still has the old layout');
        }

        $finalizeResult = $this->ffmpegProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the fixed file')->withCause($finalizeResult);
        }

        $this->logger->info('AAC 6-channel layout fixed successfully.');
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report($this->reencodedReport($fixedTags, false))
                ->build(),
        );
    }

    /** @param list<array{text: string, title: string}> $tracks */
    private function reencodedReport(array $tracks, bool $dryRun): FileReport
    {
        $verb = $dryRun ? 'Would re-encode' : 'Re-encoded';
        return FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($tracks), 'audio track', 'audio tracks') . ' to ' . self::CODEC_FORMATS[$this->targetCodec()])
            ->withDetail(FileReportDetail::tags($verb, $tracks, FileReportTagTone::Changed));
    }

    /** @return list<string> */
    private function channelLayouts(): array
    {
        return $this->taskRunOptions->getList('channel_layouts', self::DEFAULT_CHANNEL_LAYOUTS, false);
    }

    /** The chosen encoder, or the default for a value outside the known codecs. */
    private function targetCodec(): string
    {
        $codec = strtolower(Cast::toString($this->taskRunOptions->get('target_codec', self::DEFAULT_TARGET_CODEC), self::DEFAULT_TARGET_CODEC));
        return isset(self::CODEC_FORMATS[$codec]) ? $codec : self::DEFAULT_TARGET_CODEC;
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->ffmpegProcessor->cleanup();
    }
}
