<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileExtension;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Identity\JoinableStack;
use App\Library\Identity\JoinableStackProblem;
use App\Library\Identity\JoinableStackReader;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Joining\JoinedParts;
use App\MediaProcessing\Joining\PartDifference;
use App\MediaProcessing\Joining\PartDifferenceKind;
use App\MediaProcessing\Joining\PartJoiner;
use App\MediaProcessing\Joining\PartSubtitleFinder;
use App\MediaProcessing\Joining\PartSubtitleProblem;
use App\MediaProcessing\Joining\PartSubtitleSet;
use App\MediaProcessing\Joining\PartTrack;
use App\MediaProcessing\Joining\PartTrackComparison;
use App\MediaProcessing\Joining\SubtitlePartJoiner;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Batch\Models\BatchContext;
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
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\ExactCutsOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Plans\ChosenItemsEntry;
use App\Tasks\Plans\ChosenItemsPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedDecisionReport;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedInstallPreparer;
use App\Tasks\Staging\StagedOutputHolder;
use App\Tasks\Staging\StagedOutputInstaller;

/**
 * Joins the parts of one film or episode into one Matroska file.
 *
 * The run acts on part 1. {@see JoinableStackReader} reads the other parts, the tracks and the
 * subtitle files are compared before mkvmerge runs, and the joined file becomes part 1's new
 * version, so it keeps part 1's identity. The later parts and every part's subtitles go to the
 * trash once it is installed. See docs/MEDIA_IDENTITY.md "Split files".
 */
#[Task(
    key                  : '5819ec84',
    label                : 'Join Video Parts',
    writesFiles          : true,
    schedulable          : Schedulable::NeedsAJudgment,
    triggerable          : Triggerable::NeedsAJudgment,
    description          : 'The parts of one film or episode, such as pt1 and pt2, are joined into one file, with a chapter at the start of each part.',
    changeVerb           : 'joined',
    icon                 : 'fa-object-group',
    category             : 'manage',
    defaults             : [
        'skip_processed'            => false,
        'include_extensions'              => ['@video'],
        // The parts leave the library once the joined file is in, so it waits in Staged Files
        // unless the run says otherwise.
        FinishedOutput::OPTION               => 'always-wait',
        // The file Radarr, Sonarr, or a media server listed is gone after a join.
        'ask_connections_to_rescan' => true,
        ExactCutsOption::KEY        => ExactCutsOption::DEFAULT,
    ],
    optionsSchema        : [
        [
            'key'         => ExactCutsOption::KEY,
            'type'        => 'checkbox',
            'label'       => ExactCutsOption::LABEL,
            'description' => 'Each stretch you keep with Trim at the Joins starts and ends exactly at its marks. Only the few seconds between each mark and the next keyframe are re-encoded, because a stretch copied without re-encoding can only start on a keyframe. When this is off, each stretch starts and ends on the first keyframe at or after its mark.',
            'folded'      => true,
        ],
    ],
    mutatesFiles         : true,
    leavesDiscTreesWhole : true,
    requiredTools        : [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MkvPropEdit, ExternalTool::Ffprobe, ExternalTool::MediaInfo],
    stagesOutput         : true,
    // Choose Parts chooses and orders the parts, and Trim at the Joins cuts a stretch out of the
    // joined file, such as a recap or credits repeated where one part meets the next.
    stagedAdjustment: [
        new StagedAdjustment(StagedAdjustmentKind::ChooseItems, [
            'label' => 'Choose Parts', 'item' => 'part', 'items' => 'parts', 'orders' => true,
            'kept' => 'Joined when you apply', 'left' => 'Left out when you apply, so it stays in the folder',
        ]),
        new StagedAdjustment(StagedAdjustmentKind::Timeline, [
            'label' => 'Trim at the Joins', 'mark' => 'mark', 'marks' => 'marks', 'adds' => true, 'keyframes' => true, 'removes' => true,
        ]),
    ],
    planClass            : ChosenItemsPlan::class,
    notice               : [
        'message' => 'A join waits in ' . NameMark::OPEN . 'Staged Files' . NameMark::CLOSE . ' for review, whatever ' . NameMark::OPEN . 'Finished Output' . NameMark::CLOSE . ' says, when mkvmerge warned about it, when it left out an audio or subtitle track, or when its parts differ in an audio or subtitle language.',
        'type' => 'info',
    ],
    movesFiles: true,
    takesFilesOut: true,
    removesFilesTitle: 'Puts one joined video in place of the parts, which go to the trash.',
    searchTerms: ['merge', 'combine', 'CD1', 'CD2'],
)]
class JoinVideoParts extends AbstractBatchProcessor
{
    private const string CONTAINER = 'mkv';

    /** A part this many times shorter than the longest part, or more, is one Wait When Unsure holds. */
    private const int SHORT_PART_SHARE = 5;

    #[SkipReason(when: 'The library has no record of the file, as when it arrived after the last scan.', blocked: true)]
    private const string NOT_IN_LIBRARY = 'The file is not in the library yet';

    #[SkipReason(when: 'No other video in the folder has the same name but for the part number, or the file is not a film or an episode.')]
    private const string NO_OTHER_PART = 'No other part is in the folder';

    #[SkipReason(when: 'The name could stack with other files in two ways, as when it holds two part numbers or when `pt1` and `pta` are both there, or when there are more parts than the name says.', blocked: true)]
    private const string AMBIGUOUS = 'More than one file could be the same part';

    #[SkipReason(when: 'A part on disk is not in the library, belongs to another title or another episode, or has another part number there. A library scan settles the first and the last.', blocked: true)]
    private const string LIBRARY_DIFFERS = '{file} is not a part of the same film or episode in the library, so the parts are not joined';

    #[SkipReason(when: 'Another video has the same name but for the part number, and it has another extension, a number above 9, or a letter past h, or it spells the name with other capitals.', blocked: true)]
    private const string ANOTHER_PART = '{file} could be another part, so the parts are not joined';

    #[SkipReason(when: 'The part numbers do not run 1, 2, 3 with no gap, or the name says there are more, as in `pt1 of 3`.', blocked: true)]
    private const string PART_MISSING = 'Part {part} is missing, so the parts are not joined';

    #[SkipReason(when: 'The file name holds nothing but the part number, such as `pt1.avi`, so nothing is left to name the joined file.', blocked: true)]
    private const string NO_NAME = 'The name holds only the part number';

    #[SkipReason(when: 'A person left every part but part 1 out in Choose Parts on the staged output of an earlier run.')]
    private const string ONE_PART_CHOSEN = 'Only part 1 is chosen, so there is nothing to join';

    #[SkipReason(when: 'The run reached a later part. The parts join when the run reaches part 1.')]
    private const string JOINS_WITH_FIRST = 'Joins with part 1, {file}';

    #[SkipReason(when: 'An earlier file of the same run already joined this part.')]
    private const string ALREADY_JOINED = 'Joined into {file}';

    #[SkipReason(when: 'Another file has the name the joined file or a joined subtitle would take.', blocked: true)]
    private const string NAME_TAKEN = 'A file named {file} is already in the folder, so the parts are not joined';

    #[SkipReason(when: 'One part has more tracks than another.', blocked: true)]
    private const string TRACK_COUNT_DIFFERS = 'Part {part} has {inPart} and part 1 has {inFirst}, so the parts are not joined';

    #[SkipReason(when: 'A track has another codec, as when an AAC track would follow an AC-3 track, or a video track another resolution or shape, or the track at the same position is of another type.', blocked: true)]
    private const string TRACK_DIFFERS = '{track} is {inFirst} in part 1 and {inPart} in part {part}, so the parts are not joined';

    #[SkipReason(when: 'A video track has another frame rate.', blocked: true)]
    private const string FRAME_RATE_DIFFERS = '{track} runs at {inFirst} fps in part 1 and {inPart} fps in part {part}, so the parts are not joined';

    #[SkipReason(when: 'An audio track has another number of channels.', blocked: true)]
    private const string CHANNELS_DIFFER = '{track} has {inFirst} in part 1 and {inPart} in part {part}, so the parts are not joined';

    #[SkipReason(when: 'An audio track has another sample rate.', blocked: true)]
    private const string SAMPLE_RATE_DIFFERS = '{track} is sampled at {inFirst} Hz in part 1 and {inPart} Hz in part {part}, so the parts are not joined';

    #[SkipReason(when: 'A lossless audio track has another bit depth.', blocked: true)]
    private const string BIT_DEPTH_DIFFERS = '{track} has {inFirst} bits per sample in part 1 and {inPart} in part {part}, so the parts are not joined';

    #[SkipReason(when: 'The parts have a FLAC audio track, or AVI parts have a WMA one, which mkvmerge cannot join.', blocked: true)]
    private const string AUDIO_NOT_JOINABLE = 'These parts have {format} audio, which cannot be joined';

    #[SkipReason(when: 'The parts have an audio track in another format that mkvmerge cannot read.', blocked: true)]
    private const string AUDIO_NOT_READ = 'These parts have audio that mkvmerge cannot read, so they cannot be joined';

    #[SkipReason(when: 'A part has a subtitle file that holds images, such as `.sub` and `.idx` or `.sup`.', blocked: true)]
    private const string IMAGE_SUBTITLES = '{file} holds images and cannot be joined, so the parts are not joined';

    #[SkipReason(when: 'A part has a subtitle file in a format other than SRT, ASS, SSA, or WebVTT.', blocked: true)]
    private const string SUBTITLE_FORMAT = '{file} is in a subtitle format that cannot be joined, so the parts are not joined';

    #[SkipReason(when: 'A part has an audio file of its own beside it, which would play with the first part alone.', blocked: true)]
    private const string EXTERNAL_AUDIO = '{file} is the audio of one part alone, so the parts are not joined';

    #[SkipReason(when: 'A subtitle file sits beside some parts and not others.', blocked: true)]
    private const string SUBTITLE_MISSING = 'Part {part} has no subtitle to match {file}, so the parts are not joined';

    #[SkipReason(when: 'A part\'s subtitle file could not be read, or holds text with no times.', blocked: true)]
    private const string SUBTITLE_UNREADABLE = '{file} holds no times that can be read, so the parts are not joined';

    #[SkipReason(when: 'A part\'s subtitle file is not UTF-8, and its code page cannot be told from its words or its name.', blocked: true)]
    private const string SUBTITLE_ENCODING = '{file} is not UTF-8 and its code page cannot be told, so the parts are not joined';

    #[SkipReason(when: 'Two parts\' ASS files define one style in two ways or were made for different resolutions, or two WebVTT files have different style blocks.', blocked: true)]
    private const string SUBTITLE_STYLES = 'The parts\' {file} subtitles have different styles, so the parts are not joined';

    #[SkipReason(when: 'A part with a subtitle file starts more than ten hours into the joined file, which is the most a subtitle\'s times can be moved by.', blocked: true)]
    private const string SUBTITLE_TOO_LATE = '{file} would start more than ten hours in, so the parts are not joined';

    /** What a person can do about parts whose audio cannot be joined. */
    private const string AUDIO_STEPS = 'Give each part an AAC track with *Add Stereo AAC Track*, take out the FLAC track with *Remove Audio Tracks*, and run this task again.';

    /** The same for a container those two tasks do not write, such as an AVI. */
    private const string AUDIO_STEPS_ELSEWHERE = 'Convert the audio of each part to another format, such as AAC, with another program, and run this task again.';

    /** What a join fails with when another program changed or replaced a part of it meanwhile. */
    private const string CHANGED_WHILE_JOINED = 'A part changed while the parts were joined';

    /** @var array<string, string> The joined name of each later part this batch consumed. */
    private array $joinedInto = [];

    public function __construct(
        Config                                  $config,
        LoggerInterface                         $logger,
        ResultHandler                           $resultHandler,
        private readonly JoinableStackReader    $stackReader,
        private readonly PartJoiner             $partJoiner,
        private readonly SubtitlePartJoiner     $subtitleJoiner,
        private readonly SidecarFiles           $sidecarFiles,
        private readonly FileInstaller          $fileInstaller,
        private readonly FileTransfer           $fileTransfer,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly TrashPathProvider      $trashPaths,
        private readonly StagedOutputInstaller  $stagedOutputInstaller,
        private readonly LiveFileQuery          $liveFileQuery,
        private readonly LanguageUtils          $languages,
        private readonly StagedOutputHolder     $stagedOutputHolder,
        private readonly StagedInstallPreparer  $preparer,
        private readonly TaskPlanRegistry       $taskPlans,
        private readonly TaskRunOptions         $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The files of a part-1 item beside a live later part: of the same title for a film, and of
     * an episode they share for an entry. A stack with a gap is found, so its report says which
     * part is missing.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(SqlFragment::raw(<<<SQL
            mf.media_item_id IN (
                SELECT first.id
                  FROM media_items later
                  JOIN media_items first ON first.media_title_id = later.media_title_id
                                        AND first.kind = 'media' AND first.part_number = 1
                 WHERE later.part_number > 1 AND later.kind = 'media'
                   AND EXISTS (SELECT 1 FROM media_files lf WHERE lf.media_item_id = later.id AND lf.deleted_at IS NULL)
                   AND ((SELECT t.kind FROM media_titles t WHERE t.id = later.media_title_id) = 'movie' OR EXISTS (
                        SELECT 1 FROM media_entry_items fe
                          JOIN media_entry_items le ON le.media_entry_id = fe.media_entry_id
                         WHERE fe.media_item_id = first.id AND le.media_item_id = later.id
                   ))
            )
            SQL), new SqlPlaceholderAllocator());
    }

    #[\Override]
    protected function beforeBatch(BatchContext $batch): void
    {
        $this->joinedInto = [];
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $filePath = $taskRunFile->getRealPath();
        $joinedName = $this->joinedInto[PathNormalizer::onDiskKey($filePath)] ?? null;
        if ($joinedName !== null) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_JOINED, file: $joinedName));
        }

        $stackResult = $this->stackReader->read($filePath)->log($this->resultHandler, __METHOD__);
        if ($stackResult->isFailure()) {
            return Result::fileSystemFailure('Could not read the parts of this title')->withCause($stackResult);
        }
        $stack = $stackResult->getValue();
        if ($stack->problem !== null) {
            return self::stackSkip($stack, $stack->problem);
        }
        if ($stack->part !== 1) {
            return ItemResult::unchanged(TaskSkip::of(self::JOINS_WITH_FIRST, file: basename($stack->paths[1] ?? '')));
        }
        // A person who chose the parts in Choose Parts on an earlier output joins those parts in
        // that order, with part 1 first, because the joined file takes part 1's place.
        $chosen = $this->taskPlans->entryForPath($filePath);
        $paths = $chosen instanceof ChosenItemsEntry ? self::chosenParts($stack->paths, $chosen) : $stack->paths;
        $leftOut = array_diff_key($stack->paths, $paths);
        if ($chosen instanceof ChosenItemsEntry && count($paths) < 2) {
            return ItemResult::unchanged(TaskSkip::of(self::ONE_PART_CHOSEN));
        }
        $parts = array_values($paths);
        if ($parts === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_OTHER_PART));
        }

        $namesResult = $this->sidecarFiles->folderNames(dirname($filePath))->log($this->resultHandler, __METHOD__);
        if ($namesResult->isFailure()) {
            return Result::fileSystemFailure('Could not read the folder of the parts')->withCause($namesResult);
        }
        $subtitles = PartSubtitleFinder::find($parts, $namesResult->getValue());
        if ($subtitles->problem !== null) {
            return self::subtitleSkip($subtitles->problem, $subtitles->fileName, $filePath, $subtitles->part);
        }
        $texts = [];
        foreach ($subtitles->pathsBySuffix as $suffix => $subtitlePathsOfSuffix) {
            $read = $this->subtitleTexts($subtitlePathsOfSuffix);
            if ($read === null) {
                return self::subtitleSkip(PartSubtitleProblem::Unreadable, basename($subtitlePathsOfSuffix[0] ?? ''), $filePath);
            }
            $texts[$suffix] = $read;
            // Joined at zero first, so a set that cannot be joined is found before mkvmerge runs.
            $problem = $this->subtitleProblem($read, [], $suffix);
            if ($problem !== null) {
                return self::subtitleSkip($problem, basename($subtitlePathsOfSuffix[0] ?? ''), $filePath);
            }
        }

        $identifiedResult = $this->partJoiner->identify($paths)->log($this->resultHandler, __METHOD__);
        if ($identifiedResult->isFailure()) {
            return Result::commandFailure('Could not read the parts')->withCause($identifiedResult);
        }
        $identified = $identifiedResult->getValue();
        $tracksByPart = array_map(static fn(array $part): array => PartTrack::listFrom($part), $identified);
        $difference = PartTrackComparison::difference($tracksByPart);
        if ($difference !== null) {
            return self::differenceSkip($difference, $filePath);
        }
        $format = PartTrackComparison::audioNotJoined($tracksByPart[1] ?? []);
        if ($format !== null) {
            $steps = $format === 'FLAC' && VideoContainers::has(VideoContainers::EDIT_TRACKS, FileExtension::of($filePath)) ? self::AUDIO_STEPS : self::AUDIO_STEPS_ELSEWHERE;
            $skip = $format === '' ? TaskSkip::of(self::AUDIO_NOT_READ) : TaskSkip::of(self::AUDIO_NOT_JOINABLE, format: $format);

            return ItemResult::skippedFile($skip->withDetail(FileReportDetail::text(NameMark::fromStars($steps))), $filePath);
        }

        // Joined again at the latest each part can start, so one past the limit of a subtitle's
        // times is found before mkvmerge runs too.
        if ($texts !== []) {
            $starts = $this->partJoiner->latestStarts($parts)->log($this->resultHandler, __METHOD__);
            if ($starts->isFailure()) {
                return Result::commandFailure('Could not read the parts')->withCause($starts);
            }
            foreach ($texts as $suffix => $read) {
                $problem = $this->subtitleProblem($read, $starts->getValue(), $suffix);
                if ($problem !== null) {
                    $late = array_find_key($starts->getValue(), static fn(float $start, int $index): bool
                        => $start * 1000 > SubtitleSyncChange::MAX_OFFSET_MS && trim($read[$index] ?? '') !== '');

                    return self::subtitleSkip($problem, basename($subtitles->pathsBySuffix[$suffix][$late ?? 0] ?? ''), $filePath);
                }
            }
        }

        $joinedPath = PathNormalizer::join(dirname($filePath), $stack->joinedStem . '.' . self::CONTAINER);
        $plannedResult = $this->fileInstaller->planNewVersionPath($taskRunFile, self::CONTAINER, $joinedPath)
            ->log($this->resultHandler, __METHOD__);
        if ($plannedResult->isFailure()) {
            return Result::fileSystemFailure('Could not name the joined file')->withCause($plannedResult);
        }
        $installedPath = $plannedResult->getValue()->path;
        $subtitlePaths = [];
        foreach (array_keys($texts) as $suffix) {
            $subtitlePaths[$suffix] = PathNormalizer::join(dirname($filePath), SidecarFiles::stem(basename($installedPath)) . $suffix);
        }
        foreach ([$installedPath, ...array_values($subtitlePaths)] as $path) {
            if (file_exists(WindowsLongPath::forPhp($path))) {
                return ItemResult::skippedFile(TaskSkip::of(self::NAME_TAKEN, file: basename($path)), $filePath);
            }
        }

        // Every part goes to the trash once the joined file is in, so a trash that is
        // unavailable refuses the parts before anything is joined.
        foreach ([...$parts, ...$subtitles->paths()] as $path) {
            $trashRefusal = $this->trashPaths->unavailableReason($path);
            if ($trashRefusal !== '') {
                return Result::fileSystemFailure("The trash is unavailable for the parts\n" . $trashRefusal)->withCategory(LogCategory::forClass(self::class));
            }
        }

        $labels = PartTrackComparison::labelDifferences($tracksByPart);
        $languages = PartTrackComparison::languageDifferences($tracksByPart, $this->languages);
        $languageReason = $languages === [] ? '' : implode('. ', $languages) . '.';
        if ($this->runOptions->isDryRun()) {
            $planned = $this->plannedReport('Would join', $parts, $installedPath, array_values($subtitlePaths), $labels);

            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report($languageReason === '' ? $planned : $planned->withDetail(FileReportDetail::text(NameMark::fromStars('Would wait in *Staged Files*. ') . $languageReason)))->build());
        }

        // The join reads every part from here and then sends the later parts and every part's
        // subtitles to the trash, so part 1 is claimed with them all.
        $claim = $this->claimFileForMutation($taskRunFile, [...array_slice($parts, 1), ...$subtitles->paths()]);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $before = self::fingerprints([...$parts, ...$subtitles->paths()]);
        $joinedResult = $this->partJoiner->join($parts, array_values($identified))->log($this->resultHandler, __METHOD__);
        if ($joinedResult->isFailure()) {
            return self::changedOr($before, Result::commandFailure('Could not join the parts')->withCause($joinedResult));
        }
        $joined = $joinedResult->getValue();
        // Trim at the Joins cuts the stretches a person marked out of the joined file, and the
        // joined subtitles are cut at the same times below.
        $trims = $chosen instanceof ChosenItemsEntry ? $chosen->trimsMs : [];
        if ($trims !== []) {
            $exactCuts = Cast::toBool($this->taskRunOptions->get(ExactCutsOption::KEY, ExactCutsOption::DEFAULT), ExactCutsOption::DEFAULT);
            $trimmed = $this->partJoiner->trim($joined, $parts, $trims, $exactCuts)->log($this->resultHandler, __METHOD__);
            if ($trimmed->isFailure()) {
                $this->partJoiner->discard($joined->tempPath);
                return self::changedOr($before, Result::commandFailure('Could not cut the marked stretches out of the joined file')->withCause($trimmed));
            }
            $joined = $trimmed->getValue();
        }

        $filesResult = $this->stagedFilesFor($joined, $plannedResult->getValue()->requestedPath, $parts, $subtitles, $subtitlePaths, $texts, $before);
        if ($filesResult->isFailure()) {
            $this->partJoiner->discard($joined->tempPath);
            return $filesResult;
        }
        $files = $filesResult->getValue();

        // The parts must still be the files that were read, because they go to the trash.
        if (self::changedSince($before)) {
            $this->discard($files);
            return Result::logicFailure(self::CHANGED_WHILE_JOINED)->withCategory(LogCategory::forClass(self::class));
        }

        $report = $this->joinedReport($joined, $parts, $installedPath, array_values($subtitlePaths), $labels)
            ->withAdjustment(self::partsAdjustment($paths, $leftOut, $joined) + ['also' => [self::trimTimeline($joined, $trims)]]);
        $reasons = [...$languageReason === '' ? [] : [$languageReason], ...$joined->warnings === [] ? [] : ['mkvmerge warned: ' . implode(' ', $joined->warnings)], ...$joined->leftOut === '' ? [] : [$joined->leftOut]];
        if ($reasons !== []) {
            $reason = implode(' ', $reasons);
            $this->logger->info(NameMark::fromStars('Join completed. The joined file waits in *Staged Files* for a look. ') . $reason);

            return Result::successWithObject(ProcessOutcome::staged(...$files)
                ->withReport(self::waiting($report)->withDetail(FileReportDetail::text($reason)))->needingALook($reason));
        }
        $unsure = $this->holdWhenUnsure($taskRunFile, self::shortPart($joined, $parts), 'the joined file waits');
        if ($unsure !== null) {
            $this->logger->info('Join completed. ' . $unsure);

            return Result::successWithObject(ProcessOutcome::staged(...$files)
                ->withReport(self::waiting($report)->withDetail(FileReportDetail::text($unsure)))->needingALook($unsure));
        }
        if ($taskRunFile->holdsOutput()) {
            $this->logger->info(NameMark::fromStars('Join completed. *Finished Output* is *Always Wait*, so the joined file waits in *Staged Files*.'));

            return Result::successWithObject(ProcessOutcome::staged(...$files)->withReport(self::waiting($report)));
        }

        // The join waits in Staged Files while it installs, so a run stopped at any of its moves
        // leaves a row whose Accept finishes the join and whose Reject puts every part back, as
        // docs/FILE_RESTORE.md "A join stopped while it installs" describes.
        $prepared = $this->preparer->prepare($files, $taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($prepared->isFailure()) {
            $this->discard($files);
            return Result::fileSystemFailure('Could not list the files the join moves')->withCause($prepared);
        }
        $files = $prepared->getValue();
        $recorded = $this->stagedOutputHolder->recordBeforeInstall($files, $taskRunFile, self::waiting($report));
        $installed = $this->stagedOutputInstaller->install($files, $taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            if ($recorded !== null && StagedOutputInstaller::placedAny($files)) {
                $this->stagedOutputHolder->keepUnfinished($recorded);
                return Result::fileSystemFailure(NameMark::fromStars('Could not put every part of the join back, so it waits in *Staged Files*, where *Accept* finishes it and *Reject* puts the parts back'))->withCause($installed);
            }
            if ($recorded !== null) {
                $this->stagedOutputHolder->forget($recorded);
            }
            // Nothing is in the library and no staged row is kept to retry from, so the outputs
            // left in .tmp/ go.
            $this->discard($files);
            return Result::fileSystemFailure('Could not install the joined file')->withCause($installed);
        }
        if ($recorded !== null) {
            $this->stagedOutputHolder->forget($recorded);
        }
        foreach (array_slice($parts, 1) as $part) {
            $this->joinedInto[PathNormalizer::onDiskKey($part)] = basename($installedPath);
        }

        return Result::successWithObject($installed->getValue()->withReport(StagedDecisionReport::withInstallNotes($report, $installed->getValue())));
    }

    /**
     * The joined subtitles, the joined file, then the archive of every file that went into them.
     *
     * @param non-empty-list<string> $parts
     * @param array<string, string> $subtitlePaths The joined subtitle's final path by suffix.
     * @param array<string, list<string>> $texts Each part's subtitle text by suffix.
     * @param array<string, FileStamp|null> $before
     * @return Result<list<StagedFile>>
     */
    private function stagedFilesFor(JoinedParts $joined, string $requestedPath, array $parts, PartSubtitleSet $subtitles, array $subtitlePaths, array $texts, array $before): Result
    {
        $files = [];
        foreach ($texts as $suffix => $partTexts) {
            $temp = $this->joinedSubtitle($partTexts, $joined, $suffix, $parts[0]);
            if ($temp->isFailure()) {
                $this->discard($files);
                return $temp;
            }
            $files[] = new StagedFile($temp->getValue(), $subtitlePaths[$suffix] ?? '', StagedFileRole::JoinedSidecar, OutputKind::Add);
        }
        $files[] = new StagedFile($joined->tempPath, $requestedPath, StagedFileRole::Joined, lengthSeconds: $joined->outputSeconds());

        foreach ([...array_slice($parts, 1), ...$subtitles->paths()] as $path) {
            $archive = $this->trashPaths->getTrashFile($path, TrashFolder::of(self::class))->log($this->resultHandler, __METHOD__);
            if ($archive->isFailure()) {
                $this->discard($files);
                return Result::fileSystemFailure("Could not choose a part's archive destination")->withCause($archive);
            }
            $files[] = new StagedFile(
                $path,
                $archive->getValue(),
                StagedFileRole::Archive,
                OutputKind::TrashJoined,
                sourceSize : ($before[$path] ?? null)?->size,
                sourceMtime: ($before[$path] ?? null)?->mtime,
                sourceIdentity: ($before[$path] ?? null)?->identity,
                sourceEdges: StagedFile::edgesOf($before[$path] ?? null),
            );
        }

        // Part 1 goes to the trash last, as the file the joined file replaces.
        $partOne = $this->trashPaths->getTrashFile($parts[0], TrashFolder::of(self::class), new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $parts[0], takenBy: $requestedPath))
            ->log($this->resultHandler, __METHOD__);
        if ($partOne->isFailure()) {
            $this->discard($files);
            return Result::fileSystemFailure("Could not choose part 1's archive destination")->withCause($partOne);
        }
        $files[] = new StagedFile(
            $parts[0],
            $partOne->getValue(),
            StagedFileRole::ReplacedPart,
            sourceSize: ($before[$parts[0]] ?? null)?->size,
            sourceMtime: ($before[$parts[0]] ?? null)?->mtime,
            sourceIdentity: ($before[$parts[0]] ?? null)?->identity,
            sourceEdges: StagedFile::edgesOf($before[$parts[0]] ?? null),
        );

        return Result::successWithArray($files);
    }

    /**
     * Writes one joined subtitle to a temp file and returns its path. A join that Trim at the Joins
     * cut stretches out of cuts the same stretches out of the subtitle.
     *
     * @param list<string> $texts
     * @return Result<string>
     */
    private function joinedSubtitle(array $texts, JoinedParts $joined, string $suffix, string $firstPart): Result
    {
        $extension = FileExtension::of($suffix);
        $text = $this->subtitleJoiner->join($texts, $joined->ownStarts(), $extension, basename($firstPart) . $suffix)->log($this->resultHandler, __METHOD__);
        if ($text->isSuccess() && $joined->kept !== []) {
            $text = $this->subtitleJoiner->trimmed($text->getValue(), $joined->keptInFile(), $extension, basename($firstPart) . $suffix, $joined->placed)->log($this->resultHandler, __METHOD__);
        }
        if ($text->isFailure()) {
            return Result::parsingFailure('Could not join the subtitles')->withCause($text);
        }
        $temp = $this->outputTemps->forSource($firstPart, $extension, outputBytes: strlen($text->getValue()))->log($this->resultHandler, __METHOD__);
        if ($temp->isFailure()) {
            return Result::fileSystemFailure('Could not write the joined subtitle')->withCause($temp);
        }
        $written = $this->fileTransfer->writeFile($temp->getValue(), $text->getValue(), TransferOptions::labeled('joined-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->outputTemps->release($temp->getValue());
            return Result::fileSystemFailure('Could not write the joined subtitle')->withCause($written);
        }

        return Result::successWithString($temp->getValue());
    }

    /**
     * Why these texts cannot be joined at these part starts, or null when they can.
     *
     * @param list<string> $texts
     * @param list<float> $starts
     */
    private function subtitleProblem(array $texts, array $starts, string $suffix): ?PartSubtitleProblem
    {
        $tried = $this->subtitleJoiner->join($texts, $starts, FileExtension::of($suffix), 'part' . $suffix);
        $problem = $tried->isFailure() ? $tried->getFailureReason() : null;

        return $problem instanceof PartSubtitleProblem ? $problem : null;
    }

    /**
     * Each file's text, or null when one cannot be read.
     *
     * @param list<string> $paths
     * @return list<string>|null
     */
    private function subtitleTexts(array $paths): ?array
    {
        $texts = [];
        foreach ($paths as $path) {
            $text = SubtitleBytes::read($path);
            if ($text === false) {
                return null;
            }
            $texts[] = $text;
        }

        return $texts;
    }

    /** @param list<StagedFile> $files */
    private function discard(array $files): void
    {
        foreach ($files as $file) {
            if ($file->role->holdsTemp()) {
                $this->partJoiner->discard($file->tempPath);
            }
        }
    }

    /**
     * Each file's {@see FileStamp}, by path, or null for one that cannot be read.
     *
     * @param list<string> $paths
     * @return array<string, FileStamp|null>
     */
    private static function fingerprints(array $paths): array
    {
        $found = [];
        foreach ($paths as $path) {
            $found[$path] = FileStamp::of($path);
        }

        return $found;
    }

    /**
     * The failure of a join: that a part was replaced meanwhile, which a person needs to know of whatever
     * failed because of it, or `$failure` itself. One that a time limit or a Stop caused stays that.
     *
     * @param array<string, FileStamp|null> $before
     * @param Result<never> $failure
     * @return Result<never>
     */
    private static function changedOr(array $before, Result $failure): Result
    {
        return WorkStops::in($failure) === null && self::changedSince($before)
            ? Result::logicFailure(self::CHANGED_WHILE_JOINED)->withCategory(LogCategory::forClass(self::class))
            : $failure;
    }

    /**
     * Whether any file is not the one its stamp recorded, or one that could not be read then can be now.
     *
     * @param array<string, FileStamp|null> $before
     */
    private static function changedSince(array $before): bool
    {
        foreach ($before as $path => $stamp) {
            $now = FileStamp::of($path);
            if ($stamp === null ? $now !== null : !$stamp->matches($now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $parts
     * @param list<string> $subtitles
     * @param list<string> $labels
     */
    private function plannedReport(string $verb, array $parts, string $installedPath, array $subtitles, array $labels): FileReport
    {
        $items = array_map(static fn(string $part): array => ['text' => basename($part), 'title' => ''], $parts);

        return self::withCommonDetails(
            FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($parts), 'part', 'parts') . ' into ' . basename($installedPath))
                ->withDetail(FileReportDetail::tags('Parts', $items, FileReportTagTone::Added)),
            $subtitles,
            $labels,
        );
    }

    /**
     * @param list<string> $parts
     * @param list<string> $subtitles
     * @param list<string> $labels
     */
    private function joinedReport(JoinedParts $joined, array $parts, string $installedPath, array $subtitles, array $labels): FileReport
    {
        $items = [];
        foreach ($parts as $index => $part) {
            $items[] = [
                'text'  => basename($part),
                'title' => sprintf('Starts at %s, %s long', DurationFormatter::position($joined->starts[$index] ?? 0.0), DurationFormatter::position($joined->lengthOf($index))),
            ];
        }

        $report = FileReport::summary('Joined ' . CountFormatter::withNoun(count($parts), 'part', 'parts') . ' into ' . basename($installedPath))
            ->withDetail(FileReportDetail::tags('Parts', $items, FileReportTagTone::Added));
        // The stretches cut out lie between the stretches kept.
        $cut = [];
        $at = 0.0;
        foreach ($joined->kept as [$from, $to]) {
            if ($from - $at > 0.0005) {
                $cut[] = DurationFormatter::position($at) . ' to ' . DurationFormatter::position($from);
            }
            $at = $to;
        }
        if ($joined->kept !== [] && $joined->durationSeconds - $at > 0.0005) {
            $cut[] = DurationFormatter::position($at) . ' to ' . DurationFormatter::position($joined->durationSeconds);
        }
        if ($cut !== []) {
            $report = $report->withDetail(FileReportDetail::text(NameMark::fromStars('*Trim at the Joins* cut out ') . ListWords::joined($cut) . ' of the parts joined whole.'));
        }
        if ($joined->trimNote !== '') {
            $report = $report->withDetail(FileReportDetail::text($joined->trimNote));
        }

        return self::withCommonDetails($report, $subtitles, $labels);
    }

    /**
     * The part a join is unsure of, as a clause, or null: a part a fifth as long as the longest
     * part or shorter, which may be a sample or an extra rather than a part of the film or the
     * episode.
     *
     * @param non-empty-list<string> $parts
     */
    private static function shortPart(JoinedParts $joined, array $parts): ?string
    {
        $lengths = [];
        foreach (array_keys($parts) as $index) {
            $lengths[$index] = $joined->lengthOf($index);
        }
        $longest = max($lengths);
        foreach ($lengths as $index => $length) {
            if ($longest > 0 && $length <= $longest / self::SHORT_PART_SHARE) {
                return sprintf('the part %s may be a sample or an extra, because it is %s long, a fifth of the longest part or less', basename($parts[$index]), DurationFormatter::position($length));
            }
        }

        return null;
    }

    /** The report of a join that waits for Accept. */
    private static function waiting(FileReport $report): FileReport
    {
        return (new FileReport($report->summary . StagedDecisionReport::WAITING, $report->details))->withAdjustment($report->adjustment);
    }

    /**
     * The parts a person chose in Choose Parts, by part number, in the person's order with part 1
     * first, and a part the person left out or that was not offered left out.
     *
     * @param array<int, string> $paths
     * @return array<int, string>
     */
    private static function chosenParts(array $paths, ChosenItemsEntry $chosen): array
    {
        $ordered = isset($paths[1]) ? [1 => $paths[1]] : [];
        foreach ($chosen->keptInOrder() as $id) {
            $part = (int) substr($id, strlen('part:'));
            if ($part > 1 && isset($paths[$part]) && str_starts_with($id, 'part:')) {
                $ordered[$part] = $paths[$part];
            }
        }

        return $ordered;
    }

    /**
     * What Choose Parts opens on: each part the join joined, in the join's order, with where it
     * starts, and each part it left out at the end. Part 1 stays first and joined, because the
     * joined file takes its place.
     *
     * @param array<int, string> $paths
     * @param array<int, string> $leftOut
     * @return array<string, mixed>
     */
    private static function partsAdjustment(array $paths, array $leftOut, JoinedParts $joined): array
    {
        $items = [];
        $index = 0;
        foreach ($paths as $part => $path) {
            $items[] = [
                'id' => 'part:' . $part,
                'label' => basename($path),
                // The length alone, because the dialog moves parts and a start would go stale.
                'detail' => DurationFormatter::position($joined->lengthOf($index)) . ' long'
                    . ($part === 1 ? ', and stays first because the joined file takes its place' : ''),
                'kept' => true,
                'fixed' => $part === 1,
            ];
            $index++;
        }
        foreach ($leftOut as $part => $path) {
            $items[] = ['id' => 'part:' . $part, 'label' => basename($path), 'detail' => 'Left out, so it stays in the folder', 'kept' => false];
        }

        return ['kind' => StagedAdjustmentKind::ChooseItems->value, 'items' => $items];
    }

    /**
     * What Trim at the Joins opens on: the joined file's timeline, the output's own, with a mark
     * where each later part starts, the stretches of the parts joined whole the output keeps, and
     * the stretches already cut out, which a trim on this output keeps cut out.
     *
     * @param list<array{int, int}> $trims
     * @return array<string, mixed>
     */
    private static function trimTimeline(JoinedParts $joined, array $trims): array
    {
        $joins = [];
        foreach (array_slice($joined->starts, 1) as $start) {
            $joins[] = round($joined->outputTime($start), 3);
        }

        return [
            'kind' => StagedAdjustmentKind::Timeline->value,
            'duration' => round($joined->outputSeconds(), 3),
            // The length of the parts joined whole, so Choose Parts can name a stretch cut out at the end.
            'whole' => round($joined->durationSeconds, 3),
            'joins' => array_values(array_unique($joins, SORT_REGULAR)),
            'kept' => $joined->kept,
            'trims' => $trims,
            'cuts' => [],
            'expected' => [],
            'windows' => [],
            'blacks' => [],
            'chapters' => [],
        ];
    }

    /**
     * @param list<string> $subtitles
     * @param list<string> $labels
     */
    private static function withCommonDetails(FileReport $report, array $subtitles, array $labels): FileReport
    {
        if ($subtitles !== []) {
            $items = array_map(static fn(string $path): array => ['text' => basename($path), 'title' => ''], $subtitles);
            $report = $report->withDetail(FileReportDetail::tags('Subtitles', $items, FileReportTagTone::Added));
        }
        if ($labels !== []) {
            $report = $report->withDetail(FileReportDetail::text('Kept as in part 1: ' . implode(', ', $labels)));
        }

        return $report;
    }

    /** @return Result<ProcessOutcome> */
    private static function stackSkip(JoinableStack $stack, JoinableStackProblem $problem): Result
    {
        return ItemResult::unchanged(match ($problem) {
            JoinableStackProblem::NotIndexed     => TaskSkip::of(self::NOT_IN_LIBRARY),
            JoinableStackProblem::NoStack        => TaskSkip::of(self::NO_OTHER_PART),
            JoinableStackProblem::Ambiguous      => TaskSkip::of(self::AMBIGUOUS),
            JoinableStackProblem::LibraryDiffers => TaskSkip::of(self::LIBRARY_DIFFERS, file: $stack->detail),
            JoinableStackProblem::LooseSibling   => TaskSkip::of(self::ANOTHER_PART, file: $stack->detail),
            JoinableStackProblem::MissingPart    => TaskSkip::of(self::PART_MISSING, part: $stack->detail),
            JoinableStackProblem::NoName         => TaskSkip::of(self::NO_NAME),
        });
    }

    /** @return Result<ProcessOutcome> */
    private static function subtitleSkip(PartSubtitleProblem $problem, string $name, string $filePath, int $part = 0): Result
    {
        return ItemResult::skippedFile(match ($problem) {
            PartSubtitleProblem::Images          => TaskSkip::of(self::IMAGE_SUBTITLES, file: $name),
            PartSubtitleProblem::ExternalAudio   => TaskSkip::of(self::EXTERNAL_AUDIO, file: $name),
            PartSubtitleProblem::UnknownFormat   => TaskSkip::of(self::SUBTITLE_FORMAT, file: $name),
            PartSubtitleProblem::MissingFromPart => TaskSkip::of(self::SUBTITLE_MISSING, part: $part, file: $name),
            PartSubtitleProblem::NoTiming,
            PartSubtitleProblem::Unreadable      => TaskSkip::of(self::SUBTITLE_UNREADABLE, file: $name),
            PartSubtitleProblem::UnknownEncoding => TaskSkip::of(self::SUBTITLE_ENCODING, file: $name),
            PartSubtitleProblem::TooLate         => TaskSkip::of(self::SUBTITLE_TOO_LATE, file: $name),
            PartSubtitleProblem::StylesDiffer    => TaskSkip::of(self::SUBTITLE_STYLES, file: $name),
        }, $filePath);
    }

    /** @return Result<ProcessOutcome> */
    private static function differenceSkip(PartDifference $difference, string $filePath): Result
    {
        $track = $difference->track;
        $inFirst = $difference->inFirst;
        $inPart = $difference->inPart;
        $part = $difference->part;
        $skip = match ($difference->kind) {
            PartDifferenceKind::TrackCount => TaskSkip::of(
                self::TRACK_COUNT_DIFFERS,
                part: $part,
                inPart: CountFormatter::withNoun((int) $inPart, 'track', 'tracks'),
                inFirst: (string) (int) $inFirst,
            ),
            PartDifferenceKind::Channels => TaskSkip::of(
                self::CHANNELS_DIFFER,
                track: $track,
                inFirst: CountFormatter::withNoun((int) $inFirst, 'channel', 'channels'),
                inPart: (string) (int) $inPart,
                part: $part,
            ),
            PartDifferenceKind::TrackType,
            PartDifferenceKind::Codec,
            PartDifferenceKind::Dimensions => TaskSkip::of(self::TRACK_DIFFERS, track: $track, inFirst: $inFirst, inPart: $inPart, part: $part),
            PartDifferenceKind::FrameRate  => TaskSkip::of(self::FRAME_RATE_DIFFERS, track: $track, inFirst: $inFirst, inPart: $inPart, part: $part),
            PartDifferenceKind::SampleRate => TaskSkip::of(self::SAMPLE_RATE_DIFFERS, track: $track, inFirst: $inFirst, inPart: $inPart, part: $part),
            PartDifferenceKind::BitDepth   => TaskSkip::of(self::BIT_DEPTH_DIFFERS, track: $track, inFirst: $inFirst, inPart: $inPart, part: $part),
        };

        return ItemResult::skippedFile($skip, $filePath);
    }
}
