<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileStamp;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Rename\SidecarFiles;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\MediaSplitter;
use App\MediaProcessing\Splitting\SplitCompanionFiles;
use App\MediaProcessing\Splitting\SplitCutPlan;
use App\MediaProcessing\Splitting\SplitEpisodeResolver;
use App\MediaProcessing\Splitting\SplitEpisodes;
use App\MediaProcessing\Splitting\SplitOptions;
use App\MediaProcessing\Splitting\SplitSegment;
use App\MediaProcessing\Splitting\SplitSegmentNamer;
use App\MediaProcessing\Splitting\SplitSidecarRows;
use App\MediaProcessing\Splitting\SplitSubtitleCutter;
use App\MediaProcessing\Splitting\SplitSubtitleFile;
use App\MediaProcessing\Splitting\SplitSubtitlePart;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\SplitCutsEntry;
use App\Tasks\Plans\SplitCutsPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedDecisionReport;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputInstaller;

/** @return Result<null> */
#[Task(
    key          : '0dd0c39e',
    label        : 'Split Multi-Episode Files',
    writesFiles  : true,
    schedulable  : Schedulable::NeedsAJudgment,
    triggerable  : Triggerable::NeedsAJudgment,
    description  : 'Multi-episode video files are split into one file per episode. Each part has the tracks, cover, and attachments of the original and the chapters of its stretch, each subtitle file of the original, beside it or in its Subs folder, is cut at the same points so each part gets its own, and the original goes to the trash with its subtitle files and the other files named after it, such as its NFO file and its thumbnail.',
    changeVerb   : 'split',
    icon         : 'fa-arrows-split-up-and-left',
    category     : 'manage',
    defaults     : [
        'skip_processed'              => false,
        'include_extensions'                => ['@video'],
        self::ONLY_MULTI_EPISODE_NAMES => self::DEFAULT_ONLY_MULTI_EPISODE_NAMES,
        // Cut points come from black detection and are worth a look before the original
        // leaves the library, so the parts wait in Staged Files unless the run says otherwise.
        FinishedOutput::OPTION                 => 'always-wait',
        'intro_padding_seconds'       => self::DEFAULT_INTRO_PADDING_SECONDS,
        'cut_search_window_ratio'     => self::DEFAULT_CUT_SEARCH_WINDOW_RATIO,
        'blackdetect_downscale_factor' => self::DEFAULT_BLACKDETECT_DOWNSCALE_FACTOR,
        'allow_unconfirmed_cuts'      => self::DEFAULT_ALLOW_UNCONFIRMED_CUTS,
        'black_min_seconds'           => SplitOptions::DEFAULT_BLACK_MIN_SECONDS,
        'black_picture_ratio'          => SplitOptions::DEFAULT_BLACK_PICTURE_RATIO,
        'black_pixel_luminance'        => SplitOptions::DEFAULT_BLACK_PIXEL_LUMINANCE,
    ],
    optionsSchema: [
        [
            'key'         => self::ONLY_MULTI_EPISODE_NAMES,
            'type'        => 'checkbox',
            'label'       => 'Split Only Multi-Episode Filenames',
            'description' => 'A file is split only when its name names two or more episodes, such as S01E01-E02, S01E01E02, S01E01-02, or 1x01-1x02. Turn it off to also split a file whose name names one episode, such as S01E01, when Sonarr links the file to two or more episodes.',
        ],
        [
            'key'         => 'intro_padding_seconds',
            'type'        => 'number',
            'label'       => 'Expected Intro Length',
            'description' => 'The cut is sought this far after the exact fraction of the runtime, assuming the next episode opens with credits, and never farther than half the Cut Search Window.',
            'min'         => 0,
            'unit'        => 'seconds',
        ],
        [
            'key'         => 'cut_search_window_ratio',
            'type'        => 'number',
            'label'       => 'Cut Search Window',
            'description' => 'Black screens and chapter marks are sought this far on either side of the expected cut, as a fraction of the whole runtime, where 0.1 is ±10%. A file with neither in the window is not split unless Allow Unconfirmed Cuts is on. A wider window finds a cut in more files, but an excessive width can pick a fade-out in the middle of a scene.',
            'min'         => 0.01,
            'max'         => 0.5,
            'step'        => 0.01,
            'unit'        => 'of the runtime',
        ],
        [
            'key'         => 'blackdetect_downscale_factor',
            'type'        => 'number',
            'label'       => 'Black Detection Downscale',
            'description' => 'The video is shrunk by this factor before scanning for black frames, where 2 is half width and 1 disables it. Higher values trade accuracy for speed on long files.',
            'min'         => 1,
            'max'         => 8,
            'unit'        => '×',
        ],
        [
            'key'         => 'allow_unconfirmed_cuts',
            'type'        => 'checkbox',
            'label'       => 'Allow Unconfirmed Cuts',
            'description' => 'A cut that no black screen or chapter mark confirms is made at the exact share of the runtime, and the parts follow Finished Output, whose Wait When Unsure keeps them in Staged Files. Off, a file with such a cut is not split.',
            'folded'      => true,
        ],
        [
            'key'         => 'black_min_seconds',
            'type'        => 'number',
            'label'       => 'Minimum Black Duration',
            'description' => 'A black stretch shorter than this is not a cut candidate. Raise it when a quick fade inside a scene is picked as the cut.',
            'min'         => 0.01,
            'step'        => 0.01,
            'unit'        => 'seconds',
            'heading'     => 'Black Detection',
            'folded'      => true,
        ],
        [
            'key'         => 'black_picture_ratio',
            'type'        => 'number',
            'label'       => 'Dark Pixel Share',
            'description' => 'A frame counts as black when at least this share of its pixels is dark. Lower it for a black screen carrying a logo or a network bug.',
            'min'         => 0.5,
            'max'         => 1,
            'step'        => 0.01,
            'unit'        => 'of the pixels',
            'heading'     => 'Black Detection',
            'folded'      => true,
        ],
        [
            'key'         => 'black_pixel_luminance',
            'type'        => 'number',
            'label'       => 'Dark Pixel Brightness',
            'description' => 'A pixel at or below this brightness, from 0 to 1, counts as dark. Raise it for a source whose black is washed out to gray.',
            'min'         => 0,
            'max'         => 1,
            'step'        => 0.01,
            'unit'        => 'of full white',
            'heading'     => 'Black Detection',
            'folded'      => true,
        ],
    ],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    // Both halves of the job are ffmpeg. BlackScreenDetector finds the cut points and
    // MediaSplitter performs the cuts, once ffprobe has read what each part must have.
    stagesOutput : true,
    // A person moves, adds, and removes the cuts on the original's timeline, and the split runs
    // again for that file with the cuts the person set.
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::Timeline, [
        'label' => 'Adjust Cuts',
        'mark' => 'cut',
        'marks' => 'cuts',
        'adds' => true,
        'keyframes' => true,
    ]),
    notice: [
        'message' => 'A file with no black screen or chapter mark near a cut is not split unless Allow Unconfirmed Cuts is on. The row of a split whose cut is at a chapter mark, at a black screen far from where it was expected, or at the exact share of the runtime says why the cut is there. A split with a subtitle file whose times cannot be moved, such as a MicroDVD file, which then goes to the trash whole, waits in Staged Files for a look, whatever Finished Output says.',
        'type' => 'info',
    ],
    toolsFor: [
        'A file it splits' => [ExternalTool::Ffmpeg, ExternalTool::Ffprobe],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
    movesFiles: true,
    // Adjust Cuts on a staged split and Choose Where to Cut on a skipped file run the task with
    // the cuts a person set, one entry per file.
    planClass: SplitCutsPlan::class,
)]
class SplitMultiEpisodeFile extends AbstractBatchProcessor
{
    private readonly TrashPathProvider $trashPaths;

    /** The option that leaves a file alone unless its name names two or more episodes. */
    public const string ONLY_MULTI_EPISODE_NAMES = 'only_multi_episode_names';

    /** On, so a run splits only the files whose names say they hold several episodes. */
    public const bool DEFAULT_ONLY_MULTI_EPISODE_NAMES = true;

    /** The next episode is assumed to open with about 30 seconds of credits. */
    public const int DEFAULT_INTRO_PADDING_SECONDS = 30;

    /** Ten percent of the runtime either side of each expected cut. */
    public const float DEFAULT_CUT_SEARCH_WINDOW_RATIO = 0.10;

    /** A file whose cut nothing confirms is not split. */
    public const bool DEFAULT_ALLOW_UNCONFIRMED_CUTS = false;

    /** Half width. A value of 1 disables downscaling. */
    public const int DEFAULT_BLACKDETECT_DOWNSCALE_FACTOR = 2;

    /**
     * A black screen farther than this share of the search window from where the cut was
     * expected is still used, and the file's row says how far it is.
     */
    private const float UNSURE_CUT_WINDOW_SHARE = 0.5;

    /**
     * The dialog a skipped file's row and the file's menu open to set its cuts by hand, which the
     * skip names and its report carries as the adjustment's label.
     */
    public const string CHOOSE_CUTS = 'Choose Where to Cut';

    #[SkipReason(when: 'The file holds fewer than two episodes, as the library scan recorded them or, where it recorded none, as the file name reads.')]
    private const string TOO_FEW_EPISODES = 'The file holds {episodes}';

    #[SkipReason(when: 'Neither the library scan nor the file name places the episodes in a season, and each part is named with one.', blocked: true)]
    private const string NO_SEASON = 'The episodes belong to no season';

    #[SkipReason(when: 'The file name has no episode number, such as `S01E01-E02`, for the parts to take their names from.', blocked: true)]
    private const string NO_EPISODE_NUMBER = 'The filename carries no episode number';

    #[SkipReason(when: '*Split Only Multi-Episode Filenames* is on, and the file name names one episode, such as `S01E01`, while Sonarr links the file to two or more.')]
    private const string NO_MULTI_EPISODE_FORMAT = 'The name has no multi-episode format, such as S01E01-E02';

    #[SkipReason(when: 'No black screen or chapter mark confirms a cut, and *Allow Unconfirmed Cuts* is off. The reason gives where the cut would fall, at the exact share of the runtime, and turning the option on cuts the file there.', blocked: true)]
    private const string UNCONFIRMED_CUT = 'No black screen or chapter mark near {times}, so the file is not split';

    #[SkipReason(when: 'Two of the chosen cuts fall on the same moment or less than a minute apart, as when two expected cuts find the same chapter mark or black screen, so a part would hold two episodes under one name. The reason gives the gap in seconds and both times to the tenth of a second.', blocked: true)]
    private const string CUTS_TOO_CLOSE = 'Two cuts fall {gap} seconds apart, at {first} and {second}, so a part would be shorter than a minute and the file is not split';

    /**
     * Why a subtitle of a format whose times Tabularr cannot move, such as MicroDVD, which counts
     * frames, cannot be cut, for one file and for several. A split with such a subtitle waits for
     * a look, because the subtitle goes to the trash with the original and no part gets it.
     */
    private const array NO_TEXT_FORMAT = ['is not in a format whose times Tabularr can move', 'are not in a format whose times Tabularr can move'];

    /** Why a subtitle whose text or pictures hold no time Tabularr can read cannot be cut, for one file and for several. */
    private const array NO_CUE_TIMES = ['holds no times Tabularr can read', 'hold no times Tabularr can read'];

    private const string UNCUT_SUBTITLES = '%s cannot be cut at the parts, because %s, so %s to the trash with the original and no part gets %s.';

    /** What a split says when Wait When Unsure keeps its parts, with why each unsure cut is unsure. */
    private const string UNSURE_WAITS = 'Finished Output is Wait When Unsure, and %s, so the parts wait in Staged Files.';

    /** What the row of a split a person set the cuts of says, with the cuts. */
    private const string CUT_WHERE_SET = 'The file is cut where you set the cuts, at %s.';

    /** What a person's cut too near the end of the file fails with. */
    private const string CUT_PAST_THE_END = 'The last part would be shorter than a minute, so the file was not split.';

    /** What a file whose episodes the database did not answer for fails with, before anything is cut. */
    private const string EPISODES_UNREAD = 'The database did not answer for the episodes of the file, so it was not split.';

    /** Whether a cut that no black screen or chapter mark confirms is made at the exact share of the runtime. */
    private function allowsUnconfirmedCuts(): bool
    {
        return Cast::toBool(
            $this->taskRunOptions->get('allow_unconfirmed_cuts', self::DEFAULT_ALLOW_UNCONFIRMED_CUTS),
            self::DEFAULT_ALLOW_UNCONFIRMED_CUTS,
        );
    }

    /** One fractional option, read live for this run. */
    private function floatOption(string $key, float $default): float
    {
        return Cast::toFloat($this->taskRunOptions->get($key, $default), $default);
    }

    public function __construct(
        Config                $config,
        LoggerInterface       $logger,
        ResultHandler         $resultHandler,
        private readonly MediaInfoService      $mediainfoService,
        private readonly MediaSplitter         $mediaSplitter,
        private readonly BlackScreenDetector   $blackScreenDetector,
        private readonly SplitEpisodeResolver  $splitEpisodeResolver,
        private readonly SplitSegmentNamer     $splitSegmentNamer,
        TrashPathProvider     $trashPaths,
        private readonly TaskRunOptions        $taskRunOptions,
        private readonly StagedOutputInstaller $stagedOutputInstaller,
        private readonly FfprobeClient         $ffprobe,
        private readonly LiveFileQuery       $liveFileQuery,
        private readonly SplitSubtitleCutter $subtitleCutter,
        private readonly SplitSidecarRows    $sidecarRows,
        private readonly StagedOutputHolder  $stagedOutputHolder,
        private readonly SidecarFiles        $sidecarFiles,
        private readonly TaskPlanRegistry    $taskPlanRegistry,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->trashPaths = $trashPaths;
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The files whose item the identity chain links to two or more entries, which is where
     * {@see SplitEpisodeResolver} reads the episodes from. A file linked to no entry is left
     * out, so the file-name parse the resolver falls back to runs only on a named file.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(SqlFragment::raw(<<<SQL
            (SELECT COUNT(*) FROM media_entry_items mei WHERE mei.media_item_id = mf.media_item_id) >= 2
        SQL), new SqlPlaceholderAllocator());
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $filePath = $taskRunFile->getRealPath();

        // The episodes the scan resolved, which is the answer a second parse here would only
        // disagree with. Each refusal below names what it read, because a run that cut nothing
        // and said nothing is indistinguishable from one that had nothing to do.
        $read = $this->splitEpisodeResolver->episodesFor($taskRunFile);
        if ($read->isFailure()) {
            return Result::databaseFailure(self::EPISODES_UNREAD)->withCategory(LogCategory::forClass(self::class))->withCause($read);
        }
        $found = $read->getValue();
        $season = $found->season;
        // A file a person set the cuts of becomes the episodes the person chose, which are among
        // those Sonarr links the file to and those its name gives.
        $planned = $this->taskPlanRegistry->entryForPath($filePath);
        $planned = $planned instanceof SplitCutsEntry ? $planned : null;
        $episodes = $planned === null ? $found->numbers : $planned->episodes;
        $titles = $planned === null ? $found->titles : self::byNumber($found->numbers, $found->titles, $planned->episodes, '');
        $absolutes = $planned === null ? $found->absoluteNumbers : self::byNumber($found->numbers, $found->absoluteNumbers, $planned->episodes, null);
        $episodeCount = count($episodes);
        if ($episodeCount < 2) {
            return ItemResult::unchanged(TaskSkip::of(
                self::TOO_FEW_EPISODES,
                episodes: CountFormatter::withNoun($episodeCount, 'episode', 'episodes'),
            ));
        }

        if ($season === null) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_SEASON));
        }

        $segments = $this->splitSegmentNamer->segmentsFor($filePath, $season, $episodes, $titles, $absolutes);
        if ($segments === null) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_EPISODE_NUMBER));
        }
        $onlyMultiEpisodeNames = Cast::toBool(
            $this->taskRunOptions->get(self::ONLY_MULTI_EPISODE_NAMES, self::DEFAULT_ONLY_MULTI_EPISODE_NAMES),
            self::DEFAULT_ONLY_MULTI_EPISODE_NAMES,
        );
        if ($planned === null && $onlyMultiEpisodeNames && !SplitSegmentNamer::hasMultiEpisodeFormat($filePath)) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_MULTI_EPISODE_FORMAT));
        }

        // The original goes to the trash once its parts are installed, so a trash that is
        // unavailable refuses the item before anything is cut. Asking creates nothing, which
        // keeps a dry run from writing a `.trash` folder into the library.
        $trashRefusal = $this->trashPaths->unavailableReason($filePath);
        if ($trashRefusal !== '') {
            return Result::fileSystemFailure("The trash is unavailable for the original file\n" . $trashRefusal)->withCategory(LogCategory::forClass(self::class));
        }

        // The subtitle files beside the original are cut with it, or go to the trash whole when
        // their format holds no cue times Tabularr can move, so each one needs the trash too.
        $listed = $this->subtitleCutter->filesOf($filePath);
        if ($listed->isFailure()) {
            return Result::fileSystemFailure('Could not read the folder of the file for its subtitles')->withCause($listed);
        }
        $subtitles = $listed->getValue();
        foreach ($subtitles as $subtitle) {
            $trashRefusal = $this->trashPaths->unavailableReason($subtitle->path);
            if ($trashRefusal !== '') {
                return Result::fileSystemFailure("The trash is unavailable for the original's subtitles\n" . $trashRefusal)->withCategory(LogCategory::forClass(self::class));
            }
        }
        // The other files named after the original, such as its NFO file and its thumbnail,
        // describe the original alone, so they go to the trash with it and need the trash too.
        $othersListed = $this->otherSidecarsOf($filePath);
        if ($othersListed->isFailure()) {
            return Result::fileSystemFailure('Could not read the folder of the file for the files named after it')->withCause($othersListed);
        }
        $others = $othersListed->getValue();
        foreach ($others as $other) {
            $trashRefusal = $this->trashPaths->unavailableReason($other);
            if ($trashRefusal !== '') {
                return Result::fileSystemFailure("The trash is unavailable for the files named after the original\n" . $trashRefusal)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }

        // Built per item and passed in rather than stored. The splitter is shared and
        // long-lived, so run state must not live on it.
        $options = new SplitOptions(
            debug              : $this->runOptions->isDebug(),
            blackMinDuration   : $this->floatOption('black_min_seconds', SplitOptions::DEFAULT_BLACK_MIN_SECONDS),
            blackPictureRatio  : $this->floatOption('black_picture_ratio', SplitOptions::DEFAULT_BLACK_PICTURE_RATIO),
            blackPixelLuminance: $this->floatOption('black_pixel_luminance', SplitOptions::DEFAULT_BLACK_PIXEL_LUMINANCE),
        );

        $durationSeconds = $this->extractDurationSeconds($mediainfoResult->getValue());

        if ($durationSeconds <= 0) {
            return Result::invalidMetadataFailure('Could not read the duration');
        }

        if ($planned !== null) {
            $plan = self::personsCuts($planned);
            $last = $plan->cuts === [] ? 0.0 : $plan->cuts[count($plan->cuts) - 1];
            if ($durationSeconds - $last < SplitCutPlan::MINIMUM_CUT_GAP) {
                return Result::invalidArgumentFailure(self::CUT_PAST_THE_END . "\n" . sprintf('The last cut is at %s, and the file ends at %s.', DurationFormatter::positionTenths($last), DurationFormatter::position($durationSeconds)))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            // A person's cut is sent to the thousandth, as the person set it.
            $cutTimes = $plan->cuts;
        } else {
            $this->logger->verbose('Calculating multi-episode split...');
            $plan = $this->calculateCutTimes($filePath, $durationSeconds, $episodeCount, $options);
            // The task asks ffmpeg for whole seconds, rounded down, for a cut it found itself.
            $cutTimes = array_map(static fn(float $cut): float => floor($cut), $plan->cuts);
        }
        // The timeline carries the cuts the split is sent, so the dialog's keyframe line names the
        // keyframe each part really starts on.
        $timeline = $plan->timeline($durationSeconds, $season, $episodes, $this->episodeChoices($filePath, $found), $cutTimes);

        if (empty($cutTimes)) {
            return Result::logicFailure('No cut points were generated', LogLevel::Warning);
        }
        $crowded = $plan->crowdedCuts();
        if ($crowded !== null) {
            return ItemResult::skippedFile(TaskSkip::of(
                self::CUTS_TOO_CLOSE,
                gap: self::gapSeconds($crowded[1] - $crowded[0]),
                first: DurationFormatter::positionTenths($crowded[0]),
                second: DurationFormatter::positionTenths($crowded[1]),
            ), $filePath);
        }

        // A cut nothing confirms is made only when the run allows it. Otherwise the file stays as
        // it is. Every cut that is made follows Finished Output, and the cut note says on the
        // file's row why an unsure or unconfirmed cut is where it is.
        $unconfirmedNote = null;
        if ($plan->unconfirmed !== []) {
            $times = ListWords::joined(array_map(DurationFormatter::position(...), array_values($plan->unconfirmed)));
            $share = self::evenShare($episodeCount, count($plan->unconfirmed));
            if (!$this->allowsUnconfirmedCuts()) {
                return ItemResult::skippedFile(
                    TaskSkip::of(self::UNCONFIRMED_CUT, times: $times)
                        ->withDetail(FileReportDetail::text(sprintf('Turn on Allow Unconfirmed Cuts to cut it at %s, or set the cuts yourself with %s.', $share, self::CHOOSE_CUTS)))
                        ->withAdjustment($timeline + ['label' => self::CHOOSE_CUTS]),
                    $filePath,
                );
            }
            $unconfirmedNote = sprintf(
                'No black screen or chapter mark near %s, so the %s at %s.',
                $times,
                count($plan->unconfirmed) === 1 ? 'cut is' : 'cuts are',
                $share,
            );
        }
        $cutNote = self::joinedReasons([$unconfirmedNote, $plan->cutNote(), $planned === null ? null : sprintf(self::CUT_WHERE_SET, ListWords::joined(array_map(DurationFormatter::positionTenths(...), $plan->cuts)))]);

        $this->logger->debug(sprintf(
            'Duration: %.3f s | Episodes: %s | Cut points: %s',
            $durationSeconds,
            CountFormatter::format($episodeCount),
            implode(', ', array_map(fn(float $v): string => number_format($v, 3), $cutTimes)),
        ));

        $uncuttable = array_values(array_filter($subtitles, static fn(SplitSubtitleFile $subtitle): bool => !$subtitle->cuttable));
        if ($this->runOptions->isDryRun()) {
            $report = FileReport::summary('Would split into ' . CountFormatter::withNoun(count($segments), 'part', 'parts'));
            $cuttable = array_values(array_filter($subtitles, static fn(SplitSubtitleFile $subtitle): bool => $subtitle->cuttable));
            if ($cuttable !== []) {
                $report = $report->withDetail(FileReportDetail::tags('Subtitles cut with the parts', self::nameTags(array_map(static fn(SplitSubtitleFile $subtitle): string => $subtitle->path, $cuttable)), FileReportTagTone::Added));
            }
            if ($others !== []) {
                $report = $report->withDetail(self::othersDetail($others));
            }
            if ($cutNote !== null) {
                $report = $report->withDetail(FileReportDetail::text($cutNote));
            }
            $doubt = self::uncutReason($uncuttable, self::NO_TEXT_FORMAT);
            if ($doubt !== null) {
                $report = $report->withDetail(FileReportDetail::text($doubt));
            }
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
        }

        // The split happens from here, so the source file is claimed for the whole split and
        // archive, with the subtitle files and the other files that go to the trash with it.
        $sidecars = [...array_map(static fn(SplitSubtitleFile $subtitle): string => $subtitle->path, $subtitles), ...$others];
        $claim = $this->claimFileForMutation($taskRunFile, $sidecars);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        // A file Tabularr holds no row of yet gets one, so the split's event names it and a
        // Restore of the original brings it back with the others.
        $this->sidecarRows->track($sidecars);
        // Each subtitle as it is now, so Accept refuses one that changed after it was cut.
        $stamps = [];
        foreach ($subtitles as $subtitle) {
            $stamps[$subtitle->path] = FileStamp::of($subtitle->path);
        }

        $this->logger->verbose('Sending file to MediaSplitter...');

        $suffixes = array_values(array_unique(array_map(static fn(SplitSubtitleFile $subtitle): string => $subtitle->suffix, $subtitles)));
        $cutResult = $this->mediaSplitter->cut($filePath, $cutTimes, $segments, $durationSeconds, $options, $suffixes)
            ->log($this->resultHandler, __METHOD__);
        if ($cutResult->isFailure()) {
            return Result::commandFailure('Could not split the file')->withCause($cutResult);
        }

        $subtitleParts = [];
        $timeless = [];
        foreach ($subtitles as $subtitle) {
            if (!$subtitle->cuttable) {
                continue;
            }
            $written = $this->subtitleCutter->writeParts($subtitle, $cutResult->getValue())->log($this->resultHandler, __METHOD__);
            if ($written->isParsingFailure()) {
                $timeless[] = $subtitle;
                continue;
            }
            if ($written->isFailure()) {
                $this->mediaSplitter->discard($cutResult->getValue());
                $this->subtitleCutter->discard($subtitleParts);
                return Result::fileSystemFailure('Could not cut the subtitles of the file')->withCause($written);
            }
            $subtitleParts = [...$subtitleParts, ...$written->getValue()];
        }
        $reviewReason = self::joinedReasons([
            self::uncutReason($uncuttable, self::NO_TEXT_FORMAT),
            self::uncutReason($timeless, self::NO_CUE_TIMES),
        ]);
        // Wait When Unsure keeps the parts of a split whose cut nothing confirms, or whose black
        // screen or chapter mark lies more than half the search window from where it was expected.
        if ($reviewReason === null && $plan->unsure !== [] && $this->waitsWhenUnsure()) {
            $reviewReason = sprintf(self::UNSURE_WAITS, ListWords::joined(array_values($plan->unsure)));
        }

        // The archive's trash destination is reserved only now, after the cut succeeded, so
        // an item refused or failed above leaves no empty folders in the trash.
        $archive = $this->trashPaths->getTrashFile($filePath, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
        if ($archive->isFailure()) {
            $this->mediaSplitter->discard($cutResult->getValue());
            $this->subtitleCutter->discard($subtitleParts);
            return Result::fileSystemFailure("Could not choose the original file's archive destination")->withCause($archive);
        }
        $subtitleArchives = [];
        foreach ($subtitles as $subtitle) {
            $subtitleArchive = $this->trashPaths->getTrashFile($subtitle->path, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            if ($subtitleArchive->isFailure()) {
                $this->mediaSplitter->discard($cutResult->getValue());
                $this->subtitleCutter->discard($subtitleParts);
                return Result::fileSystemFailure("Could not choose the archive destination of the original's subtitles")->withCause($subtitleArchive);
            }
            $stamp = $stamps[$subtitle->path] ?? null;
            $subtitleArchives[] = new StagedFile(
                $subtitle->path,
                $subtitleArchive->getValue(),
                StagedFileRole::Archive,
                OutputKind::TrashConsumed,
                sourceSize: $stamp?->size,
                sourceMtime: $stamp?->mtime,
                sourceIdentity: $stamp?->identity,
                sourceEdges: StagedFile::edgesOf($stamp),
            );
        }
        // The other files are moved as they are, so they carry no stamp, and Accept does not refuse
        // an NFO file a media manager wrote again while the split waited.
        foreach ($others as $other) {
            $otherArchive = $this->trashPaths->getTrashFile($other, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            if ($otherArchive->isFailure()) {
                $this->mediaSplitter->discard($cutResult->getValue());
                $this->subtitleCutter->discard($subtitleParts);
                return Result::fileSystemFailure('Could not choose the archive destination of the files named after the original')->withCause($otherArchive);
            }
            $subtitleArchives[] = new StagedFile($other, $otherArchive->getValue(), StagedFileRole::Archive, OutputKind::TrashConsumed);
        }
        $files = [...$this->stagedFilesFor($filePath, $cutResult->getValue(), $archive->getValue(), $subtitleParts), ...$subtitleArchives];

        // A subtitle whose times cannot be moved waits for a look whatever Finished Output says,
        // because it goes to the trash whole with the original once the parts are installed.
        if ($reviewReason !== null) {
            $this->logger->info('Split completed. The parts wait in Staged Files for a look. ' . $reviewReason);
            return Result::successWithObject(
                ProcessOutcome::staged(...$files)
                    ->withReport($this->stagedReport($cutResult->getValue(), $subtitleParts, $others, $cutNote, $reviewReason)->withAdjustment($timeline))
                    ->needingALook($reviewReason),
            );
        }

        if ($taskRunFile->holdsOutput()) {
            $this->logger->info('Split completed. Finished Output is Always Wait, so the parts wait in Staged Files.');
            return Result::successWithObject(
                ProcessOutcome::staged(...$files)->withReport($this->stagedReport($cutResult->getValue(), $subtitleParts, $others, $cutNote)->withAdjustment($timeline)),
            );
        }

        $this->logger->verbose('Split completed successfully.');

        // The split waits in Staged Files while it installs, so a run stopped after a part is in
        // the folder leaves a row whose Accept finishes it, rather than a part beside an original
        // that no later run can split, because a file already has the part's name.
        $report = $this->stagedReport($cutResult->getValue(), $subtitleParts, $others, $cutNote)->withAdjustment($timeline);
        $recorded = $this->stagedOutputHolder->recordBeforeInstall($files, $taskRunFile, $report);
        $installed = $this->stagedOutputInstaller->install($files, $taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            if ($recorded !== null && StagedOutputInstaller::placedAny($files)) {
                $this->stagedOutputHolder->keepUnfinished($recorded);
                return Result::fileSystemFailure('Could not install every split part, so the split waits in Staged Files, where Accept puts the rest in place')->withCause($installed);
            }
            if ($recorded !== null) {
                $this->stagedOutputHolder->forget($recorded);
            }
            // Nothing is in the library and no staged row is kept to retry from, so the parts
            // left in .tmp/ go.
            $this->mediaSplitter->discard($cutResult->getValue());
            $this->subtitleCutter->discard($subtitleParts);
            return Result::fileSystemFailure('Could not install the split parts')->withCause($installed);
        }
        if ($recorded !== null) {
            $this->stagedOutputHolder->forget($recorded);
        }
        // What the install could not finish, such as a subtitle of the original the trash would
        // not take, stays in the row, as a join's does.
        return Result::successWithObject($installed->getValue()->withReport(StagedDecisionReport::withInstallNotes(new FileReport(
            'Split into ' . CountFormatter::withNoun(count($segments), 'part', 'parts'),
            $report->details,
        ), $installed->getValue())));
    }

    /**
     * The parts, their subtitles, and the original's archive, as the installer takes them.
     *
     * Each part is a distinct episode, so it is AddIndependent and resolves its own durable
     * identity, as a scan would. A part's subtitle is AddIndependent too, after the parts, and
     * names the subtitle it was cut from, so the original subtitle's New Subtitles row reaches
     * it. The original is Trash rather than Move, because it split into several independent
     * episodes and there is no single forward replacement to record, and the Trash output is
     * what soft-deletes its `media_files` row once it is archived.
     *
     * @param list<SplitSegment> $segments
     * @param string $archivePath The original's destination in the trash.
     * @param list<SplitSubtitlePart> $subtitleParts
     * @return list<StagedFile>
     */
    private function stagedFilesFor(string $filePath, array $segments, string $archivePath, array $subtitleParts): array
    {
        $files = [];
        foreach ($segments as $segment) {
            $files[] = new StagedFile(
                $segment->tempPath,
                $segment->finalPath,
                StagedFileRole::Part,
                OutputKind::AddIndependent,
                $segment->startSeconds,
                $segment->lengthSeconds,
            );
        }
        foreach ($subtitleParts as $part) {
            $files[] = new StagedFile(
                $part->tempPath,
                $part->finalPath,
                StagedFileRole::PartSidecar,
                OutputKind::AddIndependent,
                fromPath: $part->fromPath,
            );
        }
        $files[] = new StagedFile(
            $filePath,
            $archivePath,
            StagedFileRole::Archive,
            OutputKind::Trash,
        );

        return $files;
    }

    /**
     * What the Staged Files page and the task monitor say about a split: the parts, each with
     * where it starts in the original, the parts' subtitles, the other files that go to the trash
     * with the original, why an unsure or unconfirmed cut is where it is when there is one, then
     * why the split waits for a look when it does.
     *
     * @param list<SplitSegment> $segments
     * @param list<SplitSubtitlePart> $subtitleParts
     * @param list<string> $others
     */
    private function stagedReport(array $segments, array $subtitleParts, array $others, ?string $cutNote = null, ?string $reviewReason = null): FileReport
    {
        $items = array_map(
            static fn(SplitSegment $segment): array => [
                'text'  => pathinfo($segment->finalPath, PATHINFO_FILENAME),
                'title' => sprintf('Starts at %s, %s long', gmdate('H:i:s', (int) $segment->startSeconds), gmdate('H:i:s', (int) $segment->lengthSeconds)),
            ],
            $segments,
        );

        $report = FileReport::summary('Split into ' . CountFormatter::withNoun(count($segments), 'part', 'parts') . ', waiting in Staged Files')
            ->withDetail(FileReportDetail::tags('Parts', $items, FileReportTagTone::Added));
        if ($subtitleParts !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Subtitles', self::nameTags(array_map(static fn(SplitSubtitlePart $part): string => $part->finalPath, $subtitleParts)), FileReportTagTone::Added));
        }
        if ($others !== []) {
            $report = $report->withDetail(self::othersDetail($others));
        }
        if ($cutNote !== null) {
            $report = $report->withDetail(FileReportDetail::text($cutNote));
        }

        return $reviewReason === null ? $report : $report->withDetail(FileReportDetail::text($reviewReason));
    }

    /**
     * The files that go to the trash with the original as they are, which
     * {@see SplitCompanionFiles} lists: the files named after it that are no subtitle, such as its
     * NFO file and its thumbnail, and the files of its Jellyfin `.trickplay` folder. A folder that
     * cannot be listed is a failure.
     *
     * @return Result<list<string>>
     */
    private function otherSidecarsOf(string $videoPath): Result
    {
        $names = $this->sidecarFiles->folderNames(dirname($videoPath))->log($this->resultHandler, __METHOD__);
        if ($names->isFailure()) {
            return Result::fileSystemFailure('Could not list the folder of the file')->withCause($names);
        }

        return Result::successWithArray(SplitCompanionFiles::of($videoPath, $names->getValue()), '', LogLevel::Debug);
    }

    /**
     * The report's list of the other files that go to the trash with the original.
     *
     * @param list<string> $others
     */
    private static function othersDetail(array $others): FileReportDetail
    {
        return FileReportDetail::tags('Files that go to the trash with the original', self::nameTags($others), FileReportTagTone::Removed);
    }

    /**
     * One tag per file name, as a report's tags take them.
     *
     * @param list<string> $paths
     * @return list<array{text: string, title: string}>
     */
    private static function nameTags(array $paths): array
    {
        return array_map(static fn(string $path): array => ['text' => basename($path), 'title' => ''], $paths);
    }

    /**
     * Why these subtitles go to the trash whole, or null when there are none. `$because` holds
     * the reason for one file and for several.
     *
     * @param list<SplitSubtitleFile> $subtitles
     * @param array{string, string} $because
     */
    private static function uncutReason(array $subtitles, array $because): ?string
    {
        if ($subtitles === []) {
            return null;
        }
        $names = array_map(static fn(SplitSubtitleFile $subtitle): string => basename($subtitle->path), $subtitles);
        $one = count($names) === 1;

        return sprintf(
            self::UNCUT_SUBTITLES,
            $one ? 'The subtitle file ' . $names[0] : 'The subtitle files ' . ListWords::joined($names),
            $one ? 'it ' . $because[0] : 'they ' . $because[1],
            $one ? 'it goes' : 'they go',
            $one ? 'it' : 'them',
        );
    }

    /**
     * Where a cut nothing confirms falls: the exact half of a two-episode file, and an even
     * share of the runtime, or several, in a longer one.
     */
    private static function evenShare(int $episodeCount, int $cuts): string
    {
        if ($episodeCount === 2) {
            return 'the exact half';
        }

        return $cuts === 1 ? 'an even share of the runtime' : 'even shares of the runtime';
    }

    /**
     * The gap between two crowded cuts in seconds to the hundredth, "59.96", with no trailing
     * zeros. It stays below 60, because a gap that rounds up to a whole minute would read as
     * if the cuts were far enough apart.
     */
    private static function gapSeconds(float $gap): string
    {
        $hundredths = min(5999, (int) round(max(0.0, $gap) * 100));

        return rtrim(rtrim(sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100), '0'), '.');
    }

    /**
     * The sentences given, joined, or null when there is none.
     *
     * @param list<string|null> $reasons
     */
    private static function joinedReasons(array $reasons): ?string
    {
        $given = array_values(array_filter($reasons, static fn(?string $reason): bool => $reason !== null && $reason !== ''));

        return $given === [] ? null : implode(' ', $given);
    }


    /**
     * Build the cut points for a multi-episode file, one fewer than the episode count.
     *
     * It uses the black-screen candidate nearest each expected cut target. Where none was
     * found it uses the chapter mark nearest the target inside the same window, and the exact
     * fraction where there is none either. blackdetect runs locally for each expected cut,
     * which is faster on a long file. A chapter mark and a candidate far from its target are
     * doubts, which the file's row names while the parts follow Finished Output. A cut at
     * the exact fraction is unconfirmed, and Allow Unconfirmed Cuts decides whether it is made.
     *
     * Picking the black interval whose middle is nearest each expected break is ported from
     * ffmpeg-black-split, https://github.com/slhck/ffmpeg-black-split, MIT licensed,
     * Copyright (c) 2022-2024 Werner Robitza. Its notice is in THIRD-PARTY-NOTICES.txt.
     */
    private function calculateCutTimes(
        string       $filePath,
        float        $durationSeconds,
        int          $episodeCount,
        SplitOptions $options,
    ): SplitCutPlan {
        // The window either side of each expected cut, as a fraction of the runtime.
        $window = $durationSeconds * Cast::toFloat(
            $this->taskRunOptions->get('cut_search_window_ratio', self::DEFAULT_CUT_SEARCH_WINDOW_RATIO),
            self::DEFAULT_CUT_SEARCH_WINDOW_RATIO,
        );

        // The intro moves the expected cut no farther than half the window, so a black screen at
        // the exact fraction, as between two episodes with no intro, is always searched and never
        // taken for one far from the cut. Without the cap a file shorter than five minutes had its
        // whole window after the fraction and its black screen at the half was never seen.
        $padding = min(
            (float) Cast::toInt(
                $this->taskRunOptions->get('intro_padding_seconds', self::DEFAULT_INTRO_PADDING_SECONDS),
                self::DEFAULT_INTRO_PADDING_SECONDS,
            ),
            $window * self::UNSURE_CUT_WINDOW_SHARE,
        );

        $expectedCuts = [];
        $fractions = [];
        for ($k = 1; $k < $episodeCount; $k++) {
            $baseTarget = ($durationSeconds * $k) / $episodeCount;
            $fractions[] = max(0.0, min($durationSeconds, $baseTarget));

            // The padding lets blackdetect find a candidate before the actual target, such as the
            // intro credits. Allow Unconfirmed Cuts does not move it, because the option decides
            // only a cut nothing confirms.
            $expectedCuts[] = max(0.0, min($durationSeconds, $baseTarget + $padding));
        }

        $selected = [];
        $doubts = [];
        $unconfirmed = [];

        // The downscale factor that speeds up each ffmpeg run. 1 means no downscale and 2
        // means half width.
        $downscaleFactor = Cast::toInt(
            $this->taskRunOptions->get('blackdetect_downscale_factor', self::DEFAULT_BLACKDETECT_DOWNSCALE_FACTOR),
            self::DEFAULT_BLACKDETECT_DOWNSCALE_FACTOR,
        );

        // Read once, because the timeline the Adjust Cuts dialog opens on draws every chapter mark.
        $chapterStarts = $this->chapterStarts($filePath);
        $windows = [];
        $blacks = [];
        $unsure = [];

        foreach ($expectedCuts as $index => $target) {
            $rangeStart = max(0.0, $target - $window);
            $rangeEnd = min($durationSeconds, $target + $window);
            $windows[] = [$rangeStart, $rangeEnd];

            // Run blackdetect over this small range alone, which is fast, and it returns
            // absolute timestamps. A failed sub-run falls back to no candidates.
            $detected = $this->blackScreenDetector
                ->detectBlackScreens($filePath, $options, $rangeStart, $rangeEnd, $downscaleFactor)
                ->log($this->resultHandler, __METHOD__);
            $candidates = $detected->isFailure() ? [] : $detected->getValue();
            foreach ($candidates as $c) {
                $blacks[] = [(float) ($c['start'] ?? 0.0), (float) ($c['end'] ?? 0.0)];
            }

            // Find the candidate closest to the target.
            $best = null;
            $bestDist = INF;
            foreach ($candidates as $c) {
                $middle = (float) ($c['middle'] ?? 0.0);
                $dist = abs($middle - $target);
                if ($dist < $bestDist) {
                    $bestDist = $dist;
                    $best = $middle;
                }
            }

            if ($best !== null) {
                $selected[] = (float) $best;
                if ($bestDist > $window * self::UNSURE_CUT_WINDOW_SHARE) {
                    $doubts[$index] = sprintf(
                        'The black screen for the cut at %s is %s from where the cut was expected, at %s.',
                        DurationFormatter::position((float) $best),
                        DurationFormatter::position($bestDist),
                        DurationFormatter::position($target),
                    );
                    $unsure[$index] = sprintf('the cut at %s lies %s from where it was expected', DurationFormatter::position((float) $best), DurationFormatter::position($bestDist));
                }
                continue;
            }

            // No black screen, so a chapter mark in the same window is the next best sign of
            // where an episode starts. A chapter list can also mark scenes every few minutes,
            // so the file's row says the cut was taken from one.
            $chapter = self::nearestInside($chapterStarts, $target, $rangeStart, $rangeEnd);
            if ($chapter !== null) {
                $selected[] = $chapter;
                $this->logger->verbose(sprintf(
                    'No black-screen candidate found near %.3f s, so the cut is at the chapter mark at %.3f s.',
                    $target,
                    $chapter,
                ));
                $doubts[$index] = sprintf(
                    'No black screen near %s, so the cut is at the chapter mark at %s.',
                    DurationFormatter::position($fractions[$index]),
                    DurationFormatter::position($chapter),
                );
                if (abs($chapter - $target) > $window * self::UNSURE_CUT_WINDOW_SHARE) {
                    $unsure[$index] = sprintf('the cut at %s lies %s from where it was expected', DurationFormatter::position($chapter), DurationFormatter::position(abs($chapter - $target)));
                }
                continue;
            }

            // No black-screen candidate or chapter mark was found for this expected cut, so it
            // falls back to the exact fraction, which nothing confirms. Whether the cut is made
            // there is Allow Unconfirmed Cuts' decision, which the caller reads.
            $fraction = $fractions[$index];
            $selected[] = $fraction;
            $unconfirmed[$index] = $fraction;
            $unsure[$index] = sprintf('nothing confirms the cut at %s', DurationFormatter::position($fraction));
            $this->logger->verbose(sprintf(
                'No black-screen candidate or chapter mark found near %.3f s, so the cut would be at the exact fraction, %.3f s.',
                $target,
                $fraction,
            ));
        }

        sort($selected);

        return new SplitCutPlan(
            array_values(array_map(
                fn(float $v): float => max(0.0, min($durationSeconds, $v)),
                $selected,
            )),
            $doubts,
            $unconfirmed,
            $unsure,
            $expectedCuts,
            $windows,
            $blacks,
            $chapterStarts,
        );
    }

    /**
     * The cuts a person set, as a plan with the candidates the earlier detection found, so the new
     * parts open Adjust Cuts on them again. A person's cut is never unsure.
     */
    private static function personsCuts(SplitCutsEntry $planned): SplitCutPlan
    {
        $hints = $planned->hints;

        return new SplitCutPlan(
            $planned->cutSeconds(),
            expected: $hints['expected'] ?? [],
            windows: $hints['windows'] ?? [],
            blacks: $hints['blacks'] ?? [],
            chapters: $hints['chapters'] ?? [],
        );
    }

    /**
     * The episodes a part may become, which Adjust Cuts offers: those Sonarr links the file to,
     * with their titles, and those the file's name gives, in number order.
     *
     * @return list<array{number: int, title: string}>
     */
    private function episodeChoices(string $filePath, SplitEpisodes $found): array
    {
        $choices = [];
        foreach ($found->numbers as $index => $number) {
            $choices[$number] = ['number' => $number, 'title' => $found->titles[$index] ?? ''];
        }
        foreach ($this->splitEpisodeResolver->namedEpisodes($filePath) as $number) {
            $choices[$number] ??= ['number' => $number, 'title' => ''];
        }
        ksort($choices);

        return array_values($choices);
    }

    /**
     * The value each chosen episode has in `$values`, which runs parallel to `$numbers`, or
     * `$none` for an episode `$numbers` does not hold.
     *
     * @template T
     * @param list<int> $numbers
     * @param list<T> $values
     * @param list<int> $chosen
     * @param T $none
     * @return list<T>
     */
    private static function byNumber(array $numbers, array $values, array $chosen, mixed $none): array
    {
        $byNumber = [];
        foreach ($numbers as $index => $number) {
            $byNumber[$number] = $values[$index] ?? $none;
        }

        return array_map(static fn(int $number): mixed => $byNumber[$number] ?? $none, $chosen);
    }

    /**
     * The chapter starts of the file, without the one at its start. A file whose chapters
     * cannot be read is treated as one with none.
     *
     * @return list<float>
     */
    private function chapterStarts(string $filePath): array
    {
        $read = $this->ffprobe->chapterStarts($filePath)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        return array_values(array_filter($read->getValue(), static fn(float $start): bool => $start > 0.0));
    }

    /**
     * The mark nearest the target strictly inside the window, or null when none is.
     *
     * @param list<float> $marks
     */
    private static function nearestInside(array $marks, float $target, float $from, float $to): ?float
    {
        $nearest = null;
        foreach ($marks as $mark) {
            if ($mark > $from && $mark < $to && ($nearest === null || abs($mark - $target) < abs($nearest - $target))) {
                $nearest = $mark;
            }
        }

        return $nearest;
    }

    /**
     * Returns the typed General track duration in seconds.
     */
    private function extractDurationSeconds(MediaInfoRecord $mediaInfo): float
    {
        return $mediaInfo->general === null ? 0.0 : ($mediaInfo->general->duration ?? 0.0);
    }
}
