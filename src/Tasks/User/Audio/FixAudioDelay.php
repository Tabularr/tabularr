<?php

declare(strict_types=1);

namespace App\Tasks\User\Audio;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileExtension;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Audio\MetadataProviders\AudioTrackProvider;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Audio\Processors\AudioProcessor;
use App\MediaProcessing\Conversion\TracksLeftOut;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Processors\MkvMergeProcessor;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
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
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use DI\DependencyException;
use DI\NotFoundException;

/** @return Result<mixed> */

/**
 * @phpstan-type MkvMergeMetadata = array{tracks?: array<int, array{type: string, id: int, codec?: string, codec_id?: string, properties: array<string, bool|int|string>}>, container?: array<string, mixed>}
 */
#[Task(
    key          : '0add3a7e',
    label        : 'Fix Audio Sync Delay',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    lossy        : true,
    stagesOutput : true,
    // Before version 5 every preset held the value the panel showed, so one that holds this task's own
    // value of Finished Output follows the stricter of that value and the setting now.
    sharedOptionEarlierDefaults: [
        FinishedOutput::OPTION => [['version' => 5, 'value' => 'wait-when-unsure', 'saved' => TaskOptionHistory::FOLLOW]],
    ],
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It reads each audio track\'s delay from the container, where mkvmerge and MediaInfo must not disagree, and pads the audio by that delay, so it guesses no time a person could move.',
    ]),
    description  : 'Audio delay issues are fixed in MKV files. A video in another format is fixed only when the ' . NameMark::OPEN . 'Convert Video to MKV' . NameMark::CLOSE . ' option is on, because mkvmerge writes the fixed tracks into an MKV file.',
    icon         : 'fa-arrows-left-right',
    category     : 'audio',
    defaults     : [
        'include_extensions'               => self::DEFAULT_TARGET_EXTS,
        'convert_to_mkv'             => self::DEFAULT_CONVERT_TO_MKV,
        'skip_processed'             => false,
        'delay_threshold_seconds'    => self::DEFAULT_DELAY_THRESHOLD_SECONDS,
        'max_delay_seconds'          => self::DEFAULT_MAX_DELAY_SECONDS,
        'skip_encoders'              => self::DEFAULT_SKIP_ENCODERS,
        'duration_tolerance_seconds' => self::DEFAULT_DURATION_TOLERANCE_SECONDS,
        'fallback_audio_bitrate'     => self::DEFAULT_FALLBACK_AUDIO_BITRATE,
        // A delay only one of mkvmerge and MediaInfo reads is a doubt about the file, so that
        // output waits in Staged Files and every other output is installed, unless the run says
        // otherwise.
        FinishedOutput::OPTION       => 'wait-when-unsure',
    ],
    optionsSchema: [
        [
            'key'         => 'delay_threshold_seconds',
            'type'        => 'number',
            'label'       => 'Minimum Delay to Fix',
            'description' => 'A track counts as delayed only when its delay exceeds this. Below it the delay is inaudible and remuxing the file would buy nothing.',
            'min'         => 0,
            'step'        => 0.01,
            'unit'        => 'seconds',
        ],
        [
            'key'         => 'max_delay_seconds',
            'type'        => 'number',
            'label'       => 'Maximum Delay to Fix',
            'description' => 'The file is refused when a track claims a delay larger than this. A delay this big is usually broken metadata rather than a real offset, and fixing it would put that much silence at the start.',
            'min'         => 0,
            'unit'        => 'seconds',
        ],
        [
            'key'         => 'skip_encoders',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::AudioCodec,
            'label'       => 'Audio Encoders to Skip',
            'description' => 'Files stay unchanged when any audio track, delayed or not, would use one of these FFmpeg encoders, where dca is DTS. Leave blank for the default, dca and truehd.',
        ],
        [
            'key'         => 'duration_tolerance_seconds',
            'type'        => 'number',
            'label'       => 'Output Duration Tolerance',
            'description' => 'The fixed file is rejected when its duration drifts from the original by more than this. The largest delay being removed is added to this.',
            'min'         => 0,
            'step'        => 0.1,
            'unit'        => 'seconds',
        ],
        [
            'key'         => 'fallback_audio_bitrate',
            'type'        => 'text',
            'label'       => 'Fallback Audio Bitrate',
            'description' => 'A delayed track is re-encoded with FFmpeg at this bitrate, such as 192k, when it reports no bitrate of its own.',
            'folded'      => true,
        ],
        [
            'key'         => 'convert_to_mkv',
            'type'        => 'checkbox',
            'label'       => 'Convert Video to MKV',
            'description' => 'Non-MKV videos selected by the extension filter become MKV when their audio delay is fixed, with their titles, languages, flags, cover, and chapters. When this is off, only MKV files are fixed and other formats are skipped.',
            'heading'     => 'Output',
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    // mkvmerge and MediaInfo read every file's delays, mkvextract takes the tracks out and
    // mkvmerge embeds them, FFmpeg pads each delayed track, and FFprobe checks it.
    toolsFor: [
        'A file with no stored mkvmerge reading, or one changed since it was read' => [ExternalTool::MkvMerge],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        'A file that is not an MKV, with Convert Video to MKV on' => [ExternalTool::Ffprobe],
        'A file it converts to MKV' => [ExternalTool::MkvMerge, ExternalTool::MediaInfo],
        'A file it fixes' => [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::Ffmpeg, ExternalTool::Ffprobe, ExternalTool::MediaInfo],
    ],
    notice: [
        'message' => 'Fixing a delay re-encodes the affected audio track and can reduce its quality.',
        'type' => 'warning',
    ],
    searchTerms: ['lip sync', 'out of sync', 'offset'],
)]
class FixAudioDelay extends AbstractBatchProcessor
{
    use SkipsAudioFfmpegCannotDecode;

    /**
     * mkvmerge embeds the fixed tracks and writes only Matroska, so MKV is the one format
     * the task keeps without converting.
     *
     * @var list<string>
     */
    public const array DEFAULT_TARGET_EXTS = ['mkv'];

    /** Off, so no file changes container unless the run asks for it. */
    public const bool DEFAULT_CONVERT_TO_MKV = false;

    /** Below this a delay is inaudible, so it is not worth a remux. */
    public const float DEFAULT_DELAY_THRESHOLD_SECONDS = 0.1;

    /** Above this, the reported delay is more likely broken metadata than a real offset. */
    public const int DEFAULT_MAX_DELAY_SECONDS = 60;

    /**
     * These are ffmpeg encoder names, as resolved by AudioTrackProvider's codec map, rather
     * than codec names. Every DTS variant maps to 'dca'.
     *
     * @var list<string>
     */
    public const array DEFAULT_SKIP_ENCODERS = ['dca', 'truehd'];

    /** Added to the delay being removed; see verifyAudioDelayFixed(). */
    public const float DEFAULT_DURATION_TOLERANCE_SECONDS = 1.0;

    /** A kept delay is written in whole milliseconds. */
    private const float KEPT_DELAY_ROUNDING_SECONDS = 0.001;

    /** The mark a rejected output's name carries in the trash, so it never reads as the original. */
    private const string FAILED_OUTPUT_MARKER = 'FAILED';

    public const string DEFAULT_FALLBACK_AUDIO_BITRATE = AudioProcessor::DEFAULT_FALLBACK_BITRATE;

    #[SkipReason(when: 'The file is not an MKV and *Convert Video to MKV* is off.')]
    private const string NOT_MKV = 'The fixed audio is embedded with mkvmerge, which writes MKV. Turn on *Convert Video to MKV* for this video';

    #[SkipReason(when: 'The file has no audio track.')]
    private const string NO_AUDIO = 'No audio track';

    #[SkipReason(when: 'No audio track starts later than *Minimum Delay to Fix*, by mkvmerge or by MediaInfo.')]
    private const string NO_DELAY = 'No audio track has a delay over {threshold} s';

    #[SkipReason(when: 'An audio track of the file, delayed or not, uses an encoder in *Audio Encoders to Skip*.')]
    private const string EXCLUDED_ENCODER = 'Track {track} is {codec}, and *Audio Encoders to Skip* lists its encoder {encoder}';


    public function __construct(
        Config             $config,
        LoggerInterface    $logger,
        ResultHandler      $resultHandler,
        private readonly MkvMergeProvider   $mkvMergeProvider,
        private readonly MediaInfoService   $mediainfoService,
        private readonly AudioTrackProvider $audioTrackProvider,
        private readonly AudioProcessor     $audioProcessor,
        private readonly TrashPathProvider  $trashPathProvider,
        private readonly TaskRunFileFactory   $taskRunFileFactory,
        private readonly TaskRunOptions     $taskRunOptions,
        private readonly FileTransfer $fileTransfer,
        private readonly LiveFileQuery $liveFileQuery,
        private readonly MkvMergeProcessor $mkvMergeProcessor,
        private readonly FfprobeClient $ffprobe,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /** The files whose stored audio delay reaches *Minimum Delay to Fix*, which processItem() then checks. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        return $this->liveFileQuery->select($this->liveFileQuery->audioMayStartAt($this->delayThreshold(), $allocator), $allocator);
    }

    /** *Minimum Delay to Fix* in seconds, which a track's delay has to exceed. */
    private function delayThreshold(): float
    {
        return Cast::toFloat(
            $this->taskRunOptions->get('delay_threshold_seconds', self::DEFAULT_DELAY_THRESHOLD_SECONDS),
            self::DEFAULT_DELAY_THRESHOLD_SECONDS,
        );
    }

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $undecodable = self::undecodableAudioSkip($taskRunFile);
        if ($undecodable !== null) {
            return $undecodable;
        }
        $convertToMkv = strtolower($taskRunFile->getExtension()) !== 'mkv';
        if ($convertToMkv && !Cast::toBool(
            $this->taskRunOptions->get('convert_to_mkv', self::DEFAULT_CONVERT_TO_MKV),
            self::DEFAULT_CONVERT_TO_MKV,
        )) {
            return $this->skippedItem(TaskSkip::of(self::NOT_MKV), LogCategory::forClass(self::class));
        }

        // Get the metadata from both sources.
        $sourceTracks = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        $mediaInfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediaInfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediaInfoResult);
        }
        if ($sourceTracks->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the source tracks')->withCause($sourceTracks);
        }
        /** @var MkvMergeMetadata $mkvMergeData */
        $mkvMergeData = $sourceTracks->getValue();
        if (!isset($mkvMergeData['tracks'])) {
            // mkvmerge exits with 0 for a locked file, which it reads as no container at all.
            return Result::invalidMetadataFailure("Could not read the source tracks\n" . (MkvMergeIdentifyProblem::of($mkvMergeData) ?? 'mkvmerge lists no tracks.'));
        }

        // mkvmerge reads a delay from Matroska alone, and mkvextract reads nothing else, so another
        // container is fixed in an MKV of it, which holds its titles, languages, and flags.
        $matroskaPath = null;
        $leftOut = '';
        if ($convertToMkv && Cast::toString($mkvMergeData['container']['type'] ?? '') !== 'Matroska') {
            $settled = $this->settledWithoutConversion($taskRunFile, $mkvMergeData);
            if ($settled !== null) {
                return $settled;
            }
            $claim = $this->claimFileForMutation($taskRunFile);
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
            $converted = $this->convertedToMkv($taskRunFile);
            if ($converted->isFailure()) {
                return Result::commandFailure('Could not convert the file to MKV')->withCause($converted);
            }
            $matroskaPath = $converted->getValue();
            $source = $mediaInfoResult->getValue();
            $mkvMergeResult = $this->mkvMergeProvider->readFresh($matroskaPath)->log($this->resultHandler, __METHOD__);
            $mediaInfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($matroskaPath)->log($this->resultHandler, __METHOD__);
            if ($mkvMergeResult->isFailure() || $mediaInfoResult->isFailure()) {
                return Result::dependencyFailure('Could not read the converted file')->withCause($mkvMergeResult->isFailure() ? $mkvMergeResult : $mediaInfoResult);
            }
            /** @var MkvMergeMetadata $mkvMergeData */
            $mkvMergeData = $mkvMergeResult->getValue();
            if (!isset($mkvMergeData['tracks'])) {
                return Result::invalidMetadataFailure('Could not read the converted file');
            }
            $leftOut = TracksLeftOut::between($source, $mediaInfoResult->getValue());
        }

        // Get the original duration from the container, preferring mkvmerge.
        $originalDuration = $this->getDurationFromMetadata($mkvMergeData);
        if ($originalDuration === null) {
            return Result::unexpectedValueFailure('Could not read the original duration');
        }

        $getTracksResult = $this->audioTrackProvider->getTracks($taskRunFile->getRealPath(), $mkvMergeData)
            ->log($this->resultHandler, __METHOD__);
        if ($getTracksResult->isFailure()) {
            return Result::dependencyFailure('Could not read the audio tracks')->withCause($getTracksResult);
        }
        /** @var array<int, \App\MediaProcessing\Audio\Models\AudioTrack> $tracks */
        $tracks = $getTracksResult->getValue();

        $taskRunFile->setItemDataValue('tracks', $tracks);
        if (empty($tracks)) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_AUDIO));
        }

        // A fast read can leave a track's delay and length empty, so the task reads the file in
        // detail itself, in memory, when the stored read is a fast one and the run acts by
        // either. No file waits for Read Detailed MediaInfo.
        $threshold = $this->delayThreshold();
        $mediaInfo = $mediaInfoResult->getValue();
        if ($matroskaPath === null && $mediaInfo->general?->isFastRead() === true && self::needsMediaInfoTimes($mkvMergeData, $threshold)) {
            $detailed = $this->mediainfoService->getMediaInfoForPathInMemory($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($detailed->isFailure()) {
                return Result::dependencyFailure(NameMark::fromStars('Could not read the *Detailed MediaInfo*'))->withCause($detailed);
            }
            $mediaInfo = $detailed->getValue();
        }

        // Align the tracks and check the delays from both sources.
        $maxDelay = $this->maximumDelay();
        $hasDelays = false;
        // A delay that one reader sees and the other does not is the one this task is unsure of.
        $oneReader = [];
        $trackDelaysResult = $this->getAlignedTrackDelays($mkvMergeData, $mediaInfo);
        if ($trackDelaysResult->isFailure()) {
            return $trackDelaysResult;
        }
        $trackDelays = $trackDelaysResult->getValue();
        foreach ($tracks as $index => $track) {

            $mkvMergeDelay = $trackDelays[$index]['mkvmerge'] ?? 0;
            $mediaInfoDelay = $trackDelays[$index]['mediainfo'] ?? 0;

            if ($mkvMergeDelay && $mediaInfoDelay && $mkvMergeDelay !== $mediaInfoDelay) {
                return Result::unexpectedValueFailure('The audio tracks report conflicting delays');
            }
            if ($mkvMergeDelay > $maxDelay || $mediaInfoDelay > $maxDelay) {
                return self::overTheLimit(max($mkvMergeDelay, $mediaInfoDelay), $maxDelay);
            }


            $this->logger->debug('mkvMergeDelay: ' . $mkvMergeDelay . ', mediaInfoDelay: ' . $mediaInfoDelay);
            if ($mkvMergeDelay > $threshold || $mediaInfoDelay > $threshold) {
                $hasDelays = true;
                $track->setDelay(max($mkvMergeDelay, $mediaInfoDelay));
                if (($mkvMergeDelay > $threshold) !== ($mediaInfoDelay > $threshold)) {
                    $oneReader[] = sprintf('audio track %d has a %s s delay that only %s reads', $index + 1, self::seconds(max($mkvMergeDelay, $mediaInfoDelay)), $mkvMergeDelay > $threshold ? 'mkvmerge' : 'MediaInfo');
                }
            } else {
                // Encoding a track again for a delay nobody hears would only cost quality.
                $track->setKeptDelay(max(0.0, $track->getDelay()));
                $track->setDelay(0.0);
            }
        }

        if (!$hasDelays) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_DELAY, threshold: sprintf('%g', $threshold)));
        }

        $refused = $this->refusedTracks($tracks);
        if ($refused !== null) {
            return $refused;
        }
        $originalDelay = self::longestDelay($tracks);

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report($this->delayReport($originalDelay, $convertToMkv, true))->build(),
            );
        }

        // The audio fix runs against the file from here, so it is claimed for the whole
        // extract, fix, embed and finalize. A conversion claimed it before it read the file.
        if ($matroskaPath === null) {
            $claim = $this->claimFileForMutation($taskRunFile);
            if ($claim->isFailureOrNoOp()) {
                return $claim;
            }
        }

        $fixResult = $this->audioProcessor->extractFixDelayEmbed(
            $taskRunFile,
            $tracks,
            self::trackIds($mkvMergeData),
            trim(Cast::toString(
                $this->taskRunOptions->get('fallback_audio_bitrate', self::DEFAULT_FALLBACK_AUDIO_BITRATE),
                self::DEFAULT_FALLBACK_AUDIO_BITRATE,
            )) ?: self::DEFAULT_FALLBACK_AUDIO_BITRATE,
            $matroskaPath,
        )
            ->log($this->resultHandler, __METHOD__);
        // A no-op here means no delayed track reached the embed, which the checks above
        // rule out, so it fails as loudly as a failure does.
        if ($fixResult->isFailureOrNoOp()) {
            return Result::commandFailure('Could not fix the audio delay')->withCause($fixResult);
        }

        // Verify that the audio delays are fixed and the duration matches.
        //
        // The path is carried up and never recomputed. An output temp name ends in a random
        // suffix, so the only thing that knows where the output is, is whatever wrote it.
        $tempFile = Cast::toString($fixResult->getValue());
        $sourcePath = $taskRunFile->getRealPath();
        $rejectedName = PathNormalizer::join(dirname($sourcePath), pathinfo($sourcePath, PATHINFO_FILENAME) . '.' . FileExtension::of($tempFile));
        $trashFileResult = $this->trashPathProvider->getTrashVariantFile($sourcePath, $rejectedName, self::FAILED_OUTPUT_MARKER, TrashFolder::of(self::class))
            ->log($this->resultHandler, __METHOD__);
        if ($trashFileResult->isFailure()) {
            // The trash is unavailable. Both the rejected-output parking spot and the install step
            // below need it, so this stops before touching anything.
            return Result::invalidArgumentFailure('Could not prepare the trash folder', LogLevel::Error)->withCause($trashFileResult);
        }
        $trashFile = $trashFileResult->getValue();

        $verifyResult = $this->verifyAudioDelayFixed($tempFile, $originalDuration, $originalDelay, $tracks, $trackDelays)
            ->log($this->resultHandler, __METHOD__);
        if ($verifyResult->isFailure()) {
            $this->logger->error(['Failed to fix audio delay or duration mismatch in: ' . $tempFile]);

            // Verification failed before any install ran, so the original is untouched. The
            // rejected temp output moves to trash for manual inspection.
            $kept = $this->fileTransfer->move($tempFile, $trashFile, TransferOptions::labeled('trash-rejected-output'))
                ->log($this->resultHandler, __METHOD__);
            if ($kept->isSuccess()) {
                @touch(WindowsLongPath::forPhp($trashFile));
                // TrashRetentionSweeper expires only what a ledger names, so the output is recorded.
                $taskRunFile->addTrashFile(TrashCopyRole::FAILED_OUTPUT, $this->trashPathProvider->toTrashRelative($trashFile));
                $this->logger->info('Rejected output kept for inspection: ' . LogText::path($trashFile));
                $this->logger->info(': ' . LogText::path($taskRunFile->getRealPath()), ConsoleLabel::ORIGINAL_LEFT_IN_PLACE);
            }

            return $verifyResult;
        }

        // @phpstan-ignore if.alwaysFalse
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()
                    ->report($this->delayReport($originalDelay, $convertToMkv, true))->build(),
            );
        }

        // A track mkvmerge cannot read is in the original alone, which goes to the trash.
        if ($leftOut !== '') {
            $taskRunFile->setHoldsOutput(true);
        }
        $unsure = $leftOut === '' ? $this->holdWhenUnsure($taskRunFile, $oneReader === [] ? null : ListWords::joined($oneReader), 'the fixed file waits') : null;
        if ($unsure !== null) {
            $leftOut = $unsure;
        }
        $finalizeResult = $this->audioProcessor->finalize($taskRunFile, $tracks, $tempFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::fileSystemFailure('Could not install the fixed file')->withCause($finalizeResult);
        }

        $this->logger->echo('');
        $this->logger->verbose(['Audio track delays are fixed and the duration is verified.']);
        $this->logger->info('New file: ' . LogText::path($taskRunFile->getEffectivePath()), LogCategory::forClass(self::class));
        $report = $this->delayReport($originalDelay, $convertToMkv, false);
        $outcome = (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->report($leftOut === '' ? $report : $report->withDetail(FileReportDetail::text($leftOut)))
            ->build();

        return Result::successWithObject($leftOut === '' ? $outcome : $outcome->needingALook($leftOut));
    }

    /**
     * Whether the run acts on this file by a delay or a length that only MediaInfo gives, so a
     * stored fast read, which can leave both empty, is not enough.
     *
     * mkvmerge names the first timestamp of each track it could time, which equals MediaInfo's
     * delay, so a file whose audio tracks all carry one at or under *Minimum Delay to Fix* is
     * settled by mkvmerge alone. A track without one may start late all the same, and a track
     * over the minimum is about to be fixed, which compares both delays and measures the padded
     * track against its length.
     *
     * @param array<array-key, mixed> $mkvMergeData
     */
    private static function needsMediaInfoTimes(array $mkvMergeData, float $threshold): bool
    {
        foreach (is_array($mkvMergeData['tracks'] ?? null) ? $mkvMergeData['tracks'] : [] as $track) {
            if (!is_array($track) || ($track['type'] ?? null) !== 'audio') {
                continue;
            }
            $start = is_array($track['properties'] ?? null) ? ($track['properties']['minimum_timestamp'] ?? null) : null;
            if (!is_numeric($start) || (float) $start / 1_000_000_000 > $threshold) {
                return true;
            }
        }

        return false;
    }

    /**
     * The outcome of a file in another container that is not converted, or null for one with an
     * audio track that starts late. FFprobe gives the delays, which mkvmerge reads from no other
     * container and MediaInfo from some.
     *
     * @param array{tracks: array<int, array{type: string, id: int, codec?: string, codec_id?: string, properties: array<string, bool|int|string>}>} $mkvMergeData
     * @return Result<ProcessOutcome>|null
     */
    private function settledWithoutConversion(TaskRunFile $taskRunFile, array $mkvMergeData): ?Result
    {
        $getTracksResult = $this->audioTrackProvider->getTracks($taskRunFile->getRealPath(), $mkvMergeData)
            ->log($this->resultHandler, __METHOD__);
        if ($getTracksResult->isFailure()) {
            return Result::dependencyFailure('Could not read the audio tracks')->withCause($getTracksResult);
        }
        $tracks = array_values($getTracksResult->getValue());
        if ($tracks === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_AUDIO));
        }
        $delaysResult = $this->delaysByFfprobe($taskRunFile->getRealPath());
        if ($delaysResult->isFailure()) {
            return $delaysResult;
        }
        $delays = $delaysResult->getValue();
        if (count($delays) !== count($tracks)) {
            return Result::invalidMetadataFailure("Could not align the audio tracks\n" . sprintf('FFprobe found %d and mkvmerge %d', count($delays), count($tracks)));
        }

        $threshold = $this->delayThreshold();
        $longest = max($delays);
        if ($longest > $this->maximumDelay()) {
            return self::overTheLimit($longest, $this->maximumDelay());
        }
        if ($longest <= $threshold) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_DELAY, threshold: sprintf('%g', $threshold)));
        }
        foreach ($tracks as $index => $track) {
            $track->setDelay($delays[$index] > $threshold ? $delays[$index] : 0.0);
        }
        $refused = $this->refusedTracks($tracks);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($this->delayReport($longest, true, true))->build(),
            );
        }

        return null;
    }

    /**
     * An MKV of the file in the temp folder, with every title, language, and flag it has.
     *
     * @return Result<string>
     */
    private function convertedToMkv(TaskRunFile $taskRunFile): Result
    {
        $this->mkvMergeProcessor->setIsDryRun(false);
        $this->mkvMergeProcessor->setIsIgnoreErrors(false);
        $this->mkvMergeProcessor->setFinalize(false);
        $remuxed = $this->mkvMergeProcessor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);

        return $remuxed->isFailure()
            ? $remuxed
            : Result::successWithString($this->mkvMergeProcessor->getTempFile(), 'Converted to MKV.', LogLevel::Debug);
    }

    /**
     * How long after the first sound or picture each audio track starts, in seconds.
     *
     * @return Result<list<float>>
     */
    private function delaysByFfprobe(string $path): Result
    {
        $probed = $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);
        if ($probed->isFailure()) {
            return Result::dependencyFailure('Could not read the audio delays')->withCause($probed);
        }
        $first = null;
        $audio = [];
        foreach ($probed->getValue() as $stream) {
            $kind = Cast::toString($stream['codec_type'] ?? null);
            $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
            if (!in_array($kind, ['video', 'audio'], true) || Cast::toBool($disposition['attached_pic'] ?? false)) {
                continue;
            }
            $start = is_numeric($stream['start_time'] ?? null) ? (float) $stream['start_time'] : null;
            $first = $start === null ? $first : min($first ?? $start, $start);
            if ($kind === 'audio') {
                $audio[] = $start;
            }
        }

        return Result::successWithArray(
            array_map(static fn(?float $start): float => $start === null ? 0.0 : round($start - ($first ?? $start), 6), $audio),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * Why the tracks cannot be fixed, or null when they can.
     *
     * @param array<int, AudioTrack> $tracks
     * @return Result<ProcessOutcome>|null
     */
    private function refusedTracks(array $tracks): ?Result
    {
        $skipEncoders = $this->taskRunOptions->getStringList('skip_encoders', self::DEFAULT_SKIP_ENCODERS);
        foreach ($tracks as $track) {
            // getEncoder() is an ffmpeg encoder name from AudioTrackProvider's codec map,
            // which is lowercase throughout. getStringList() lowercases the option, so a
            // user typing "DCA" matches too.
            if (in_array(strtolower($track->getEncoder()), $skipEncoders, true)) {
                return ItemResult::unchanged(TaskSkip::of(self::EXCLUDED_ENCODER, track: (string) $track->getId(), codec: $track->getCodec(), encoder: $track->getEncoder()));
            }
            if ($track->getDelay() > 0) {
                $this->logger->debug('Track ID: #' . $track->getId() . ' (' . $track->getLanguage() . '). Delay: ' . number_format($track->getDelay(), 3) . ' s');
            }
            if ($track->getDelay() < 0) {
                return Result::invalidArgumentFailure('The audio delay must be positive', LogLevel::Error);
            }
            // Only a delayed track is encoded again, so only it needs an FFmpeg encoder.
            if ($track->getDelay() > 0 && $track->getEncoder() === '') {
                return Result::unexpectedValueFailure("FFmpeg has no encoder for a delayed track\n" . 'Track ' . $track->getId() . ' uses ' . $track->getCodec());
            }
        }

        return null;
    }

    /** @param array<int, AudioTrack> $tracks */
    private static function longestDelay(array $tracks): float
    {
        return max(0.0, ...array_map(static fn(AudioTrack $track): float => $track->getDelay(), array_values($tracks)));
    }

    /** *Maximum Delay to Fix* in seconds. */
    private function maximumDelay(): float
    {
        return Cast::toFloat(
            $this->taskRunOptions->get('max_delay_seconds', self::DEFAULT_MAX_DELAY_SECONDS),
            self::DEFAULT_MAX_DELAY_SECONDS,
        );
    }

    /** @return Result<ProcessOutcome> */
    private static function overTheLimit(float $delay, float $limit): Result
    {
        return Result::unexpectedValueFailure("The audio delay is over the limit\n" . 'Delay: ' . $delay . ' s, limit: ' . $limit . ' s');
    }

    /** A delay in seconds as the task writes it, to the millisecond with no trailing zeros. */
    private static function seconds(float $delay): string
    {
        return rtrim(rtrim(number_format($delay, 3, '.', ''), '0'), '.');
    }

    /** The largest delay removed, with the container change when requested. */
    private function delayReport(float $delay, bool $convertToMkv, bool $dryRun): FileReport
    {
        $seconds = self::seconds($delay);
        $removed = ($dryRun ? 'Would remove' : 'Removed') . ' a ' . $seconds . ' s audio delay';
        if (!$convertToMkv) {
            return FileReport::summary($removed);
        }
        return FileReport::summary($dryRun ? 'Would fix the audio delay and convert to MKV' : 'Fixed the audio delay and converted to MKV')
            ->withDetail(FileReportDetail::text($removed));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var array<int, \App\MediaProcessing\Audio\Models\AudioTrack>|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->audioProcessor->cleanup($taskRunFile, $tracks ?? []);
        $this->mkvMergeProcessor->cleanup();
    }

    /**
     * Align tracks and get delays from both mkvmerge and MediaInfo.
     *
     * @param array<string, mixed> $mkvMergeData
     * @return Result<array<int, array{mkvmerge: float, mediainfo: float, duration: ?float}>>
     */
    private function getAlignedTrackDelays(array $mkvMergeData, MediaInfoRecord $mediaInfoData): Result
    {
        $delays = [];
        /** @var array<int, array<string, mixed>> $tracksData */
        $tracksData = $mkvMergeData['tracks'] ?? [];
        $mkvMergeTracks = array_filter($tracksData, fn($t) => $t['type'] === 'audio');
        $mkvMergeTracks = array_values($mkvMergeTracks);
        // Build a lookup of the MediaInfo tracks by id.
        $mediaInfoTrackMap = [];
        foreach ($mediaInfoData->audioTracks as $track) {
            if ($track->trackId !== null) {
                $mediaInfoTrackMap[$track->trackId] = $track;
            }
        }

        foreach ($mkvMergeTracks as $index => $mkvMergeTrack) {
            /** @var array{type: string, properties: array<string, bool|int|string>} $mkvMergeTrack */
            if ($mkvMergeTrack['type'] !== 'audio') {
                continue;
            }

            $mkvTrackNumber = Cast::toInt($mkvMergeTrack['properties']['number'], 0);
            if ($mkvTrackNumber === 0) {
                return Result::invalidMetadataFailure("Could not align the audio tracks\n" . "Missing number at index $index");
            }

            // Convert the mkvmerge track number to a MediaInfo id. mkvmerge numbers start
            // at 1, and the MediaInfo ids usually match.
            $mediaInfoTrack = $mediaInfoTrackMap[$mkvTrackNumber] ?? null;
            if ($mediaInfoTrack === null) {
                return Result::invalidMetadataFailure("Could not align the audio tracks\n" . "No MediaInfo track matches mkvmerge track $mkvTrackNumber");
            }

            // Verify that the track titles match. The array checks are there for a
            // malformed title that parses as an array.
            $mkvMergeTitle = '';
            if (isset($mkvMergeTrack['properties']['track_name']) && !is_array($mkvMergeTrack['properties']['track_name'])) {
                $mkvMergeTitle = trim(Cast::toString($mkvMergeTrack['properties']['track_name']));
            }

            $mkvMergeTagName = '';
            if (isset($mkvMergeTrack['properties']['tag_handler_name']) && !is_array($mkvMergeTrack['properties']['tag_handler_name'])) {
                $mkvMergeTagName = trim(Cast::toString($mkvMergeTrack['properties']['tag_handler_name']));
            }

            $mkvCombinedTitle = $mkvMergeTitle;
            if ($mkvMergeTitle && $mkvMergeTagName) {
                $mkvCombinedTitle .= ' / ';
            }
            $mkvCombinedTitle .= $mkvMergeTagName;

            $mediaInfoTitle = trim($mediaInfoTrack->title ?? '');

            $this->logger->debug("mkvmerge track #$mkvTrackNumber title: " . LogText::name($mkvMergeTitle));
            $this->logger->debug("MediaInfo track #$mkvTrackNumber title: " . LogText::name($mediaInfoTitle));

            if ($mkvMergeTitle !== $mediaInfoTitle && $mkvCombinedTitle !== $mediaInfoTitle) {
                return Result::invalidMetadataFailure(
                    "Could not align the audio tracks\n" . "Track title mismatch for track number $mkvTrackNumber: "
                    . "mkvmerge title '" . LogText::name($mkvMergeTitle) . "' does not match MediaInfo title '" . LogText::name($mediaInfoTitle) . "'",
                );
            }

            $mkvTs = Cast::toFloat($mkvMergeTrack['properties']['minimum_timestamp'] ?? 0);
            $mkvDelay = isset($mkvMergeTrack['properties']['minimum_timestamp'])
                ? $mkvTs / 1_000_000_000 : 0; // Convert nanoseconds to seconds
            $mediaInfoDelay = $mediaInfoTrack->delay ?? $mediaInfoTrack->videoDelay ?? 0.0;

            $delays[$index] = [
                'mkvmerge'  => $mkvDelay,
                'mediainfo' => $mediaInfoDelay,
                'duration'  => $mediaInfoTrack->duration,
            ];
        }

        /** @var array<int, array{mkvmerge: float, mediainfo: float, duration: ?float}> $delays */
        /** @var Result<array<int, array{mkvmerge: float, mediainfo: float, duration: ?float}>> $result */
        $result = Result::successWithArray($delays, '', LogLevel::Debug);
        return $result;
    }

    /**
     * Extract duration from mkvmerge metadata.
     *
     * @param array<string, mixed> $data
     * @return float|null Duration in seconds
     */
    private function getDurationFromMetadata(array $data): ?float
    {
        /** @var array{properties?: array{duration?: float}} $container */
        $container = $data['container'] ?? [];
        if (isset($container['properties']['duration'])) {
            $duration = Cast::toFloat($container['properties']['duration'], 0);
            return $duration / 1_000_000_000; // Convert nanoseconds to seconds
        }
        return null;
    }


    /**
     * Every track id of the source in its order, which the embed keeps.
     *
     * @param array<array-key, mixed> $mkvMergeData
     * @return list<int>
     */
    private static function trackIds(array $mkvMergeData): array
    {
        $ids = [];
        foreach (is_array($mkvMergeData['tracks'] ?? null) ? $mkvMergeData['tracks'] : [] as $track) {
            if (is_array($track) && is_numeric($track['id'] ?? null)) {
                $ids[] = (int) $track['id'];
            }
        }
        return $ids;
    }

    /**
     * Verify that audio delays are fixed to 0 or are the small ones that are kept, that each
     * delayed track grew by its delay, and that the duration matches the original.
     *
     * A delayed track embedded unpadded also reads no delay, so the check on delays alone
     * passes it. Its length gives it away: a padded track is longer than its source by
     * the delay, and a check at half the delay tells the two apart.
     *
     * @param float $originalDelay the delay being removed, added to the duration tolerance
     * @param array<int, AudioTrack> $tracks
     * @param array<int, array{mkvmerge: float, mediainfo: float, duration: ?float}> $trackDelays
     * @return Result<null>
     */
    private function verifyAudioDelayFixed(string $tempFile, float $originalDuration, float $originalDelay, array $tracks, array $trackDelays): Result
    {
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
        }
        $outputTracks = $this->mkvMergeProvider->getMetadataResult($tempTaskRunFile)->log($this->resultHandler, __METHOD__);
        $mediaInfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediaInfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the output file')->withCause($mediaInfoResult);
        }

        if ($outputTracks->isFailure()) {
            return Result::invalidMetadataFailure("Could not read the output tracks\n" . LogText::path($tempFile))->withCause($outputTracks);
        }
        /** @var MkvMergeMetadata $mkvMergeData */
        $mkvMergeData = $outputTracks->getValue();
        if (!isset($mkvMergeData['tracks'])) {
            return Result::invalidMetadataFailure("Could not read the output tracks\n" . LogText::path($tempFile));
        }

        // Verify that the audio delays are gone in both sources.
        $tracksData = $mkvMergeData['tracks'];
        $mkvTracks = array_filter($tracksData, fn($t) => $t['type'] === 'audio');
        $mediaInfoTracks = array_values($mediaInfoResult->getValue()->audioTracks);
        $kept = array_map(
            static fn(AudioTrack $track): float => $track->getKeptDelay() > 0 ? $track->getKeptDelay() + self::KEPT_DELAY_ROUNDING_SECONDS : 0.0,
            array_values($tracks),
        );

        $position = 0;
        foreach ($mkvTracks as $index => $track) {
            $mkvTs = Cast::toFloat($track['properties']['minimum_timestamp'] ?? 0);
            $mkvDelay = isset($track['properties']['minimum_timestamp'])
                ? $mkvTs / 1_000_000_000 : 0;

            if ($mkvDelay > ($kept[$position++] ?? 0.0)) {
                return Result::commandFailure(
                    "The output still has an audio delay\n" . 'mkvmerge audio track ' . $index . ' delay: ' . $mkvDelay . ' s',
                );
            }
        }

        foreach ($mediaInfoTracks as $index => $track) {
            $mediaInfoDelay = $track->delay ?? 0.0;
            if ($mediaInfoDelay > ($kept[$index] ?? 0.0)) {
                return Result::commandFailure(
                    "The output still has an audio delay\n" . 'MediaInfo audio track ' . $index . ' delay: ' . $mediaInfoDelay . ' s',
                );
            }
        }

        // Verify that each delayed track grew by its delay.
        $outputAudio = $mediaInfoTracks;
        foreach (array_values($tracks) as $index => $track) {
            $delay = $track->getDelay();
            if ($delay <= 0) {
                continue;
            }
            $sourceLength = $trackDelays[$index]['duration'] ?? null;
            $outputLength = ($outputAudio[$index] ?? null)?->duration;
            if ($outputLength === null) {
                return Result::invalidMetadataFailure("Could not read the length of a padded track\n" . 'Audio track ' . ($index + 1));
            }
            if ($sourceLength === null) {
                $this->logger->verbose('Audio track ' . ($index + 1) . ' has no source length, so its padding is not measured.');
                continue;
            }
            $added = $outputLength - $sourceLength;
            if ($added < $delay / 2) {
                return Result::commandFailure(
                    "The output lost an audio track's delay\n" . 'Audio track ' . ($index + 1) . ': ' . DurationFormatter::preciseSeconds($added) . ' added, delay ' . DurationFormatter::preciseSeconds($delay),
                );
            }
        }

        // Verify the duration.
        $newDuration = $this->getDurationFromMetadata($mkvMergeData);
        if ($newDuration === null) {
            return Result::invalidMetadataFailure("Could not read the output duration\n" . LogText::path($tempFile));
        }

        $this->logger->verbose([
            'Output duration: ' . $newDuration . ' s (Original: ' . $originalDuration . ' s) (Diff: ' . ($newDuration - $originalDuration) . ' s)',
        ]);

        // The duration comparison allows a small tolerance, with the delay being removed
        // added on top. Shifting a track forward by that much shortens the file by the same
        // amount, so it is expected drift rather than a fault.
        $tolerance = Cast::toFloat(
            $this->taskRunOptions->get('duration_tolerance_seconds', self::DEFAULT_DURATION_TOLERANCE_SECONDS),
            self::DEFAULT_DURATION_TOLERANCE_SECONDS,
        ) + $originalDelay;
        if (abs($originalDuration - $newDuration) > $tolerance) {
            return Result::unexpectedValueFailure(
                "The fixed file's duration differs from the original\n" . 'Original: ' . $originalDuration . ' s, output: ' . $newDuration . ' s',
            );
        }

        $this->logger->verbose(['Audio delays verified as fixed (0 s) in both mkvmerge and MediaInfo, and duration verified.']);
        return Result::success();
    }

}
