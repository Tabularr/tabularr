<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStreamFactory;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackPropertyRecorder;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;

/**
 * Writes the title of each track from what MediaInfo reads of it, through a template a person can
 * change, such as "English 5.1 DTS-HD MA" for an audio track and "English SDH" for a subtitle.
 *
 * The templates take the tokens Edit Tracks titles tracks with, resolved by the same
 * {@see TrackTitleTransformer}, so a template reads alike in both. A track whose template renders
 * nothing keeps its title, because an empty title tells a player less than the one it had.
 *
 * The words of {properties} come from the track's flags, which MediaInfo before 26.05 does not read
 * from a Matroska file, so the flags of an MKV come from mkvmerge when MediaInfo left any unread. A
 * commentary, an audio description, or an SDH subtitle that only its old title names keeps its word
 * too, as Edit Tracks keeps it, because the new title would otherwise lose the one thing that says
 * what the track is. A track whose old title marks it forced, such as "(forced)" or a signs track,
 * keeps Forced the same way, which Edit Tracks does not give from a title because it would set the
 * flag. The run writes titles alone and sets no flag.
 *
 * A Matroska file is edited where it stands by mkvpropedit, and its track properties are stored
 * first so File History can put them back. Every other container is copied by FFmpeg with its
 * streams as they are and installs at once, as Remove Words from Track Titles installs it. The
 * run stages nothing, because every title it writes follows from the template and MediaInfo, so
 * there is nothing it could be unsure of.
 */
#[Task(
    key                 : '3294319a',
    label               : 'Name Tracks from MediaInfo',
    writesFiles         : true,
    schedulable         : Schedulable::Yes,
    triggerable         : Triggerable::Yes,
    keepsNoCopy         : true,
    fileHistoryRestores : true,
    description         : 'The audio and subtitle tracks of video files are titled from what MediaInfo reads, such as English 5.1 DTS-HD MA.',
    icon                : 'fa-font',
    category            : 'edit',
    defaults            : [
        'include_extensions'      => self::DEFAULT_INCLUDE_EXTS,
        'audio_title_template'    => self::DEFAULT_AUDIO_TEMPLATE,
        'subtitle_title_template' => self::DEFAULT_SUBTITLE_TEMPLATE,
        'video_title_template'    => self::DEFAULT_VIDEO_TEMPLATE,
        'tracks_to_name'          => self::DEFAULT_TRACKS_TO_NAME,
    ],
    optionsSchema       : [
        [
            'key'         => 'audio_title_template',
            'type'        => 'text',
            'label'       => 'Audio Track Title',
            'description' => 'Each audio track is titled with this text, in which {language_name} is the language, {channels} the channels such as 5.1, {codec_full} the format such as DTS-HD MA, and {properties} words such as Commentary. Leave it blank to keep the titles of audio tracks.',
        ],
        [
            'key'         => 'subtitle_title_template',
            'type'        => 'text',
            'label'       => 'Subtitle Track Title',
            'description' => 'Each subtitle track is titled with this text, in which {language_name} is the language, {properties} words such as SDH and Forced, and {codec} the format such as SRT or PGS. Leave it blank to keep the titles of subtitle tracks.',
        ],
        [
            'key'         => 'video_title_template',
            'type'        => 'text',
            'label'       => 'Video Track Title',
            'description' => 'Each video track is titled with this text, in which {resolution} is the resolution such as 1080p, {codec} the format such as HEVC, and {hdr} the HDR format such as Dolby Vision. It starts blank, which keeps the titles of video tracks, because a player seldom shows them.',
        ],
        [
            'key'         => 'tracks_to_name',
            'type'        => 'select',
            'label'       => 'Tracks to Title',
            'description' => NameMark::OPEN . 'Every Track' . NameMark::CLOSE . ' replaces each title, which loses words MediaInfo cannot read, such as the names in a commentary title. ' . NameMark::OPEN . 'Tracks with No Title' . NameMark::CLOSE . ' leaves every title a track already has.',
            'options'     => [
                ['value' => self::TRACKS_EVERY, 'label' => 'Every Track'],
                ['value' => self::TRACKS_UNTITLED, 'label' => 'Tracks with No Title'],
            ],
        ],
    ],
    mutatesFiles        : true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It writes each title from the track\'s MediaInfo, so the output holds no choice a person could correct, and another form of the titles is chosen in ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . '.',
    ]),
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    toolsFor            : [
        ToolFiles::MKV => [ExternalTool::MkvPropEdit],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    // Required Extensions was mkv, mp4, and m4v before version 3, when the task took MOV. A preset or
    // schedule saved before then holds that list because the Run Task panel saves every value it
    // shows, so it takes MOV too, while one that holds any other list keeps it.
    sharedOptionEarlierDefaults: [
        'include_extensions' => [['version' => 3, 'value' => ['mkv', 'mp4', 'm4v'], 'saved' => TaskOptionHistory::FOLLOW]],
    ],
)]
class NameTracksFromMediaInfo extends AbstractBatchProcessor implements UsesDetailedMediaInfoInterface
{
    /** @var list<string> The containers whose track titles Edit Tracks sets, the same tools writing them. */
    public const array DEFAULT_INCLUDE_EXTS = VideoContainers::EDIT_TRACKS;

    /** An audio title such as English 5.1 DTS-HD MA, with the words of its flags after, so a commentary track says so. */
    public const string DEFAULT_AUDIO_TEMPLATE = '{language_name} {channels} {codec_full} {properties}';

    public const string DEFAULT_SUBTITLE_TEMPLATE = '{language_name} {properties}';

    /** Blank, so a run keeps the titles of video tracks, which a player seldom shows. */
    public const string DEFAULT_VIDEO_TEMPLATE = '';

    public const string TRACKS_EVERY = 'every';
    public const string TRACKS_UNTITLED = 'untitled';
    public const string DEFAULT_TRACKS_TO_NAME = self::TRACKS_EVERY;

    /** The flags whose words {properties} gives, which a title is rendered with as the file has them. */
    private const array ROLE_FLAGS = ['forced', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];

    /** The tokens that read the format of an audio track, which a fast MediaInfo read can give wrong. */
    private const array AUDIO_FORMAT_TOKENS = ['codec', 'codec_full'];

    private const string CATEGORY = self::class;

    #[SkipReason(when: 'Each track the templates title already has the title its template gives, or *Tracks to Title* is *Tracks with No Title* and each such track has a title.')]
    private const string ALREADY_NAMED = 'Every track already has its title';

    public function __construct(
        Config                                 $config,
        LoggerInterface                        $logger,
        ResultHandler                          $resultHandler,
        private readonly MediaInfoService      $mediainfoService,
        private readonly TrackSnapshotService  $snapshotService,
        private readonly TrackTitleTransformer $titleTransformer,
        private readonly LanguageUtils         $languageUtils,
        private readonly FfmpegProcessor       $ffmpegProcessor,
        private readonly MkvPropEditProcessor  $mkvPropEditProcessor,
        private readonly TrackPropertyRecorder $trackPropertyRecorder,
        private readonly TaskRunOptions        $taskRunOptions,
        private readonly TrackRoleDetector     $roles,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * A fast MediaInfo read can give DTS for a DTS-HD Master Audio track and TrueHD for TrueHD
     * with Atmos, so a run whose audio title names the format waits for the Detailed MediaInfo of
     * every audio track. A run that names no format needs nothing more.
     */
    #[\Override]
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed
    {
        $tokens = TrackTitleTemplate::tokenIds($this->template('audio_title_template', self::DEFAULT_AUDIO_TEMPLATE));

        return array_intersect($tokens, self::AUDIO_FORMAT_TOKENS) === []
            ? DetailedMediaInfoNeed::none()
            : DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat);
    }

    #[\Override]
    public static function detailedMediaInfoLabelTitle(): string
    {
        return NameMark::fromStars("Waits for a file's *Detailed MediaInfo* before it titles the audio tracks with their format, because a fast read can give DTS for a DTS-HD Master Audio track and TrueHD for a TrueHD track with Atmos.");
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $read = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the MediaInfo')->withCause($read);
        }
        /** @var MediaInfoRecord $mediainfo */
        $mediainfo = $read->getValue();
        $snapshot = $this->snapshotService->fromMediaInfo($mediainfo, $taskRunFile->getMediaFileId() ?? 0, $taskRunFile->getRealPath(), $taskRunFile->getExtension())
            ->log($this->resultHandler, __METHOD__);
        if ($snapshot->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the tracks from the MediaInfo')->withCause($snapshot);
        }

        $tracks = $snapshot->getValue()->tracks;
        $inTheFile = $this->flagsInTheFile($taskRunFile, $tracks);
        if ($inTheFile->isFailure()) {
            return $inTheFile;
        }
        /** @var array<array-key, array<string, bool|string|null>> $fileFlags */
        $fileFlags = $inTheFile->getValue();
        $updates = $this->titleUpdates($tracks, $fileFlags);
        if ($updates === []) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_NAMED));
        }
        $matroska = $this->isMatroska($taskRunFile);
        $report = $this->report($updates, $this->runOptions->isDryRun());
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build(),
                'Dry run: track titles would be written.',
                LogLevel::Verbose,
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        // The header edit happens from here, so the file is claimed now.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        foreach ($updates as $update) {
            $this->logger->verbose(sprintf('%s: %s → %s', LogText::name($update['trackLabel']), LogText::name($update['oldTitle']), LogText::name($update['newTitle'])), LogCategory::forClass(self::CATEGORY));
        }
        $applied = $matroska ? $this->applyWithMkvPropEdit($taskRunFile, $updates) : $this->applyWithFfmpeg($taskRunFile, $updates);
        // Each writer words its own cause, so the failure goes up as it is.
        if ($applied->isFailure()) {
            return $applied;
        }
        if ($applied->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applied);
        }

        // The file changed where it stands, so its title gets a library scan in each media server,
        // which reads the tracks again.
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        // FfmpegProcessor is a container singleton, so the next task finds its own default.
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->cleanup();
        $this->mkvPropEditProcessor->clearTrackArguments();
    }

    /**
     * The title each track takes that differs from the one it has, in the shape
     * {@see FfmpegProcessor::updateTrackTitles()} reads.
     *
     * @param list<TrackSnapshot> $tracks
     * @param array<array-key, array<string, bool|string|null>> $fileFlags The track properties mkvmerge read, keyed by {@see MkvPropEditProcessor::trackKey()}.
     * @return list<array{streamType: string, streamIndex: int, uniqueId: string, trackLabel: string, oldTitle: string, newTitle: string}>
     */
    private function titleUpdates(array $tracks, array $fileFlags): array
    {
        $untitledOnly = $this->taskRunOptions->get('tracks_to_name', self::DEFAULT_TRACKS_TO_NAME) === self::TRACKS_UNTITLED;
        $languageNames = $this->languageUtils->trackTitleNameMap();
        $updates = [];
        foreach ($tracks as $track) {
            [$streamType, $kindLabel] = match ($track->streamKind) {
                StreamKind::Video => ['v', 'Video'],
                StreamKind::Audio => ['a', 'Audio'],
                StreamKind::Text  => ['s', 'Subtitle'],
            };
            $template = $this->templateOf($track);
            if ($template === '' || ($untitledOnly && trim($track->title) !== '')) {
                continue;
            }
            $stream = TrackCompiledStreamFactory::fromSnapshot($track);
            $stream->outputKindOrder = $track->streamKindOrder;
            $inTheFile = $fileFlags[MkvPropEditProcessor::trackKey($track->uid, $track->streamOrder + 1)] ?? [];
            foreach (self::ROLE_FLAGS as $flag) {
                if ($track->flag($flag) === TrackFlagState::Unknown && ($inTheFile[$flag] ?? null) === true) {
                    $stream->flags[$flag] = TrackFlagEdit::On;
                }
            }
            foreach ($this->roles->flagsOfTitle($track->streamKind, $track->title) as $flag) {
                $stream->flags[$flag] = TrackFlagEdit::On;
            }
            if ($track->streamKind !== StreamKind::Video && $this->roles->titleNamesForced($track->streamKind, $track->title)) {
                $stream->flags['forced'] = TrackFlagEdit::On;
            }
            $title = TrackTitleTemplate::render($template, $this->titleTransformer->tokenValues($stream, $languageNames));
            if ($title === '' || $title === $track->title) {
                continue;
            }
            $updates[] = [
                'streamType'  => $streamType,
                'streamIndex' => $track->streamOrder,
                'uniqueId'    => (string) $track->uid,
                'trackLabel'  => $kindLabel . ' ' . ($track->streamKindOrder + 1),
                'oldTitle'    => $track->title,
                'newTitle'    => $title,
            ];
        }

        return $updates;
    }

    /**
     * The track properties of an MKV as mkvmerge reads them, when MediaInfo left a flag of a track the
     * templates title unread, or none otherwise.
     *
     * @param list<TrackSnapshot> $tracks
     * @return Result<array<array-key, array<string, bool|string|null>>>
     */
    private function flagsInTheFile(TaskRunFile $taskRunFile, array $tracks): Result
    {
        $unread = array_any($tracks, fn(TrackSnapshot $track): bool => $this->templateOf($track) !== ''
            && array_any(self::ROLE_FLAGS, static fn(string $flag): bool => $track->flag($flag) === TrackFlagState::Unknown));
        if (!$unread || !$this->isMatroska($taskRunFile)) {
            return Result::successWithArray([]);
        }
        $read = $this->trackPropertyRecorder->read($taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::commandFailure('Could not read the track flags')->withCause($read);
        }

        return $read;
    }

    /** The template a track of this kind is titled with, or '' when its kind keeps its titles. */
    private function templateOf(TrackSnapshot $track): string
    {
        return match ($track->streamKind) {
            StreamKind::Video => $this->template('video_title_template', self::DEFAULT_VIDEO_TEMPLATE),
            StreamKind::Audio => $this->template('audio_title_template', self::DEFAULT_AUDIO_TEMPLATE),
            StreamKind::Text  => $this->template('subtitle_title_template', self::DEFAULT_SUBTITLE_TEMPLATE),
        };
    }

    /** A template option as the run holds it, trimmed, so a template of spaces keeps the titles. */
    private function template(string $key, string $default): string
    {
        return trim(Cast::toString($this->taskRunOptions->get($key, $default), $default));
    }

    /**
     * What the run titled, for the task monitor: one tag per track with the title it had and the
     * title it takes, such as "Audio 1: no title → English 5.1 DTS-HD MA".
     *
     * @param list<array{streamType: string, streamIndex: int, uniqueId: string, trackLabel: string, oldTitle: string, newTitle: string}> $updates
     */
    private function report(array $updates, bool $dryRun): FileReport
    {
        $verb = $dryRun ? 'Would title' : 'Titled';
        $items = array_map(static fn(array $update): array => [
            'text' => $update['trackLabel'] . ': ' . ($update['oldTitle'] === '' ? 'no title' : $update['oldTitle']) . ' → ' . $update['newTitle'],
        ], $updates);

        return FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($items), 'track', 'tracks'))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Changed));
    }

    private function isMatroska(TaskRunFile $taskRunFile): bool
    {
        return strtolower($taskRunFile->getExtension()) === 'mkv';
    }

    /**
     * Writes each title in the file's header where it stands. A track is named by its UID, or
     * by its place in the file when it has none. The track properties are read first and stored
     * with the run, so File History can put them back.
     *
     * @param list<array{streamType: string, streamIndex: int, uniqueId: string, trackLabel: string, oldTitle: string, newTitle: string}> $updates
     * @return Result<null>
     */
    private function applyWithMkvPropEdit(TaskRunFile $taskRunFile, array $updates): Result
    {
        $this->mkvPropEditProcessor->clearTrackArguments();
        $this->mkvPropEditProcessor->setIsDryRun(false);
        // Finalizing records the edit, so MediaInfo is read again for a file whose header
        // changed. The processor is a container singleton, so the value is set rather than
        // inherited from the task before.
        $this->mkvPropEditProcessor->setFinalize(true);
        foreach ($updates as $update) {
            $this->mkvPropEditProcessor->setTrackTitle(MkvPropEditProcessor::trackKey($update['uniqueId'], $update['streamIndex'] + 1), $update['newTitle']);
        }

        $before = $this->trackPropertyRecorder->read($taskRunFile->getRealPath());
        if ($before->isFailure()) {
            $this->mkvPropEditProcessor->clearTrackArguments();

            return Result::commandFailure('Could not read the track titles before the edit')->withCause($before);
        }
        $applied = $this->mkvPropEditProcessor->applyTrackProperties($taskRunFile)->log($this->resultHandler, __METHOD__);
        // A hard-linked file the policy skips goes up as the deferral it is.
        if ($applied->isFileInUseNoOp()) {
            return $applied;
        }
        if ($applied->isFailure()) {
            return MatroskaHeaderKeeper::failureOf('Could not write the track titles', $applied);
        }
        /** @var array<array-key, array<string, bool|string|null>> $properties */
        $properties = $before->getValue();
        $this->trackPropertyRecorder->recordEdit($taskRunFile, $properties);

        return Result::success();
    }

    /**
     * Copies the file with FFmpeg, its streams as they are and each title set, and installs the
     * copy in the original's place, for the containers mkvpropedit cannot edit.
     *
     * @param list<array{streamType: string, streamIndex: int, uniqueId: string, trackLabel: string, oldTitle: string, newTitle: string}> $updates
     * @return Result<null>
     */
    private function applyWithFfmpeg(TaskRunFile $taskRunFile, array $updates): Result
    {
        $this->ffmpegProcessor->setIsDryRun(false);
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setFinalize(false);
        $updated = $this->ffmpegProcessor->updateTrackTitles($taskRunFile, $updates)->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            return Result::commandFailure('Could not write the track titles')->withCause($updated);
        }
        $finalized = $this->ffmpegProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalized->isFailure()) {
            return Result::commandFailure('Could not install the edited file')->withCause($finalized);
        }

        return Result::success();
    }
}
