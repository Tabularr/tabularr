<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use App\MediaProcessing\Pipeline\Processors\MkvPropEditProcessor;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\Tasks\Batch\Models\SearchMode;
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
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\TrackEdit\TrackPropertyRecorder;

#[Task(
    key          : '247a092a',
    label        : 'Remove Words from Track Titles',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    keepsNoCopy  : true,
    fileHistoryRestores: true,
    description  : 'Chosen keywords are removed from the track titles of video files.',
    icon         : 'fa-delete-left',
    category     : 'edit',
    defaults     : [
        'include_extensions'          => ['avi', 'mp4', 'm4v', 'ts', 'mkv'],
        'keywords'              => self::DEFAULT_KEYWORDS,
        'clean_container_title' => self::DEFAULT_CLEAN_CONTAINER_TITLE,
        'clean_video_titles'    => self::DEFAULT_CLEAN_TITLES,
        'clean_audio_titles'    => self::DEFAULT_CLEAN_TITLES,
        'clean_subtitle_titles' => self::DEFAULT_CLEAN_TITLES,
    ],
    optionsSchema: [
        [
            'key'         => 'keywords',
            'type'        => 'tag-input',
            'label'       => 'Title Keywords to Strip',
            'description' => 'Each of these is removed from every title the run cleans wherever it appears, using a case-insensitive substring match rather than whole words. What is left is trimmed of surrounding spaces, dashes, and slashes. The list starts empty, so a run cleans nothing until you add a keyword.',
        ],
        ['key' => 'clean_container_title', 'type' => 'checkbox', 'label' => 'Clean Container Title',
            'description' => 'The keywords are also removed from the title of the file itself, which a player may show in place of the file name.',
            'heading' => 'Titles to Clean', 'folded' => true],
        ['key' => 'clean_video_titles', 'type' => 'checkbox', 'label' => 'Clean Video Track Titles',
            'description' => 'The title of every video track is cleaned.', 'heading' => 'Titles to Clean'],
        ['key' => 'clean_audio_titles', 'type' => 'checkbox', 'label' => 'Clean Audio Track Titles',
            'description' => 'The title of every audio track is cleaned.', 'heading' => 'Titles to Clean'],
        ['key' => 'clean_subtitle_titles', 'type' => 'checkbox', 'label' => 'Clean Subtitle Track Titles',
            'description' => 'The title of every subtitle track is cleaned.', 'heading' => 'Titles to Clean'],
    ],
    mutatesFiles : true,
    stagesOutput: true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It takes the chosen words out of the titles, so the output holds no choice a person could correct, and other words are chosen in ' . NameMark::OPEN . 'Run Again with Other Options' . NameMark::CLOSE . '.',
    ]),
    sharedOptionDescriptions: [FinishedOutput::OPTION => FinishedOutput::DESCRIPTION_WITH_MKV_EDITS],
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvPropEdit],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class CleanTrackTitles extends AbstractBatchProcessor
{
    /** Every type of track title is cleaned unless the run turns it off. */
    public const bool DEFAULT_CLEAN_TITLES = true;

    /** The file's own title is not a track title, so a run cleans it only when a person turns it on. */
    public const bool DEFAULT_CLEAN_CONTAINER_TITLE = false;

    #[SkipReason(when: 'No title of a type the run cleans holds a keyword of *Title Keywords to Strip*, as the media information reads the titles. A title that holds one but has no stream order is passed over too.')]
    private const string NO_TITLE_TO_CLEAN = 'No track title to clean';

    /**
     * The keywords a run strips when it names none, so a run cleans nothing until the user adds one.
     *
     * @var list<string>
     */
    public const array DEFAULT_KEYWORDS = [];

    public function __construct(
        Config               $config,
        LoggerInterface      $logger,
        ResultHandler        $resultHandler,
        private readonly MediaInfoService     $mediainfoService,
        private readonly FfmpegProcessor      $ffmpegProcessor,
        private readonly MkvPropEditProcessor $mkvPropEditProcessor,
        private readonly LiveFileQuery        $liveFileQuery,
        private readonly TaskRunOptions       $taskRunOptions,
        private readonly TrackPropertyRecorder $trackPropertyRecorder,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The track table and its alias for each title type, keyed by the option that turns it on.
     *
     * @var array<string, array{string, string}>
     */
    private const array TITLE_TABLES = [
        'clean_container_title' => ['mediainfo_general_tracks', 'mg'],
        'clean_video_titles'    => ['mediainfo_video_tracks', 'mv'],
        'clean_audio_titles'    => ['mediainfo_audio_tracks', 'ma'],
        'clean_subtitle_titles' => ['mediainfo_text_tracks', 'mt'],
    ];

    /** Whether this run cleans one type of title. */
    private function cleans(string $optionKey): bool
    {
        $default = $optionKey === 'clean_container_title' ? self::DEFAULT_CLEAN_CONTAINER_TITLE : self::DEFAULT_CLEAN_TITLES;

        return Cast::toBool($this->taskRunOptions->get($optionKey, $default), $default);
    }

    /**
     * Read live at every use site and never latched, because this object is a DI singleton
     * and one worker drains many jobs. getStringList() lowercases it, which costs nothing,
     * since every comparison here is already case-insensitive.
     *
     * @return list<string>
     */
    private function keywords(): array
    {
        return $this->taskRunOptions->getStringList('keywords', self::DEFAULT_KEYWORDS);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        // One allocator serves the whole query, so the keyword and path bindings cannot
        // pick the same placeholder name and overwrite each other without a word.
        $allocator = new SqlPlaceholderAllocator();

        $titleConditions = [];
        foreach (self::TITLE_TABLES as $optionKey => [$table, $alias]) {
            if (!$this->cleans($optionKey)) {
                continue;
            }
            $column = $alias . '.title';
            $keywords = $this->buildKeywordSearchClause($column, $allocator);
            // Each table is asked about each file. A whole-library run with common keywords
            // reads most titles, where one probe per file beats four listed subqueries.
            $titleConditions[] = new SqlFragment(
                sprintf('EXISTS (SELECT 1 FROM %s %s WHERE %s.media_file_id = mf.id AND (%s IS NOT NULL AND (%s)))', $table, $alias, $alias, $column, $keywords->sql),
                $keywords->bindings,
            );
        }

        $where = $titleConditions === []
            ? SqlFragment::raw('(1=0)')
            : SqlFragment::merge('', SqlFragment::raw('('), SqlFragment::merge(' OR ', ...$titleConditions), SqlFragment::raw(')'));

        return $this->liveFileQuery->select($where, $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $getMediaInfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($getMediaInfoResult->isFailure()) {
            return Result::commandFailure('Could not read the MediaInfo')->withCause($getMediaInfoResult);
        }
        /** @var MediaInfoRecord $mediainfo */
        $mediainfo = $getMediaInfoResult->getValue();

        $updates = $this->collectTrackTitleUpdates($mediainfo);

        if (empty($updates)) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_TITLE_TO_CLEAN));
        }

        $this->logger->echo('');
        foreach ($updates as $update) {
            if ($update['streamType'] === 'g') {
                $this->logger->verbose(sprintf('Modifying %s title', LogText::name($update['trackLabel'])));
            } else {
                $this->logger->verbose(sprintf(
                    'Modifying track %s:%d (%s) title',
                    $update['streamType'],
                    $update['streamIndex'] ?? 0,
                    LogText::name($update['trackLabel']),
                ));
            }
            $this->logger->verbose('Old: ' . LogText::name($update['oldTitle']));
            $this->logger->verbose('New: ' . LogText::name($update['newTitle']));
            $this->logger->echo('');
        }

        if ($this->isMatroska($taskRunFile) && array_filter($updates, static fn(array $update): bool
            => $update['streamType'] === 'g' || ($update['uniqueId'] ?? '') !== '') === []) {
            return Result::commandFailure("Could not write the track titles\nNo track titles could be addressed for editing");
        }

        // A dry run reports the titles a real run would change.
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report($this->renamedReport($updates, true, $this->isMatroska($taskRunFile)))
                    ->build(),
                'Dry run: track titles would be cleaned.',
                LogLevel::Verbose,
            );
        }

        // The in-place header edit happens from here, so the file is claimed now.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // A title lives in the header, so for Matroska this is an in-place edit and nothing
        // is rewritten. ffmpeg would have to stream-copy the whole file to a temp and
        // install it as a new version, costing hundreds of GB of input and output and a new
        // FileReplacement per file to change some text. mkvpropedit handles mkv alone,
        // which is why the other containers still go the long way round.
        $applied = $this->isMatroska($taskRunFile)
            ? $this->applyWithMkvPropEdit($taskRunFile, $updates)
            : $this->applyWithFfmpeg($taskRunFile, $updates);

        // Each writer words its own cause, so the failure goes up as it is.
        if ($applied->isFailure()) {
            return $applied;
        }
        if ($applied->isFileInUseNoOp()) {
            return HardLinkGuard::deferral($applied);
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->report($this->renamedReport($updates, false, $this->isMatroska($taskRunFile)))
                ->build(),
        );
    }

    /**
     * What the run changed, for the task monitor: one tag per title, showing the track, the
     * title it had, and the title it has after the cleaning, such as "Audio: Hindi → no title".
     * A title that was only the word itself becomes no title, so the old title is shown too, or
     * the tag would say nothing of what was cleaned.
     *
     * @param array<int, array{streamType: string, uniqueId?: string, trackLabel: string, oldTitle: string, newTitle: string}> $updates
     */
    private function renamedReport(array $updates, bool $dryRun, bool $inPlace): FileReport
    {
        $items = [];
        $kept = [];
        foreach ($updates as $update) {
            if ($inPlace && $update['streamType'] !== 'g' && ($update['uniqueId'] ?? '') === '') {
                $kept[] = ['text' => $update['trackLabel'] . ': ' . $update['oldTitle']];
                continue;
            }
            $items[] = [
                'text'  => $update['trackLabel'] . ': ' . $update['oldTitle'] . ' → ' . ($update['newTitle'] === '' ? 'no title' : $update['newTitle']),
            ];
        }

        $count = count($items);
        $verb = $dryRun ? 'Would clean' : 'Cleaned';

        $report = FileReport::summary(sprintf('%s %s', $verb, CountFormatter::withNoun($count, 'track title', 'track titles')))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Changed));
        if ($kept !== []) {
            $report = $report->withDetail(FileReportDetail::tags('No track UID', $kept, FileReportTagTone::Kept));
        }
        return $report;
    }

    private function isMatroska(TaskRunFile $taskRunFile): bool
    {
        return strtolower($taskRunFile->getExtension()) === 'mkv';
    }

    /**
     * In-place header edit. It addresses each track by its UID rather than its index,
     * because mediainfo's `uniqueId` is the Matroska track UID, which is what
     * `mkvpropedit --edit track:=<uid>` wants.
     *
     * @param array<int, array{streamType:string,streamIndex?:int,uniqueId?:string,trackLabel:string,oldTitle:string,newTitle:string}> $updates
     * @return Result<null>
     */
    private function applyWithMkvPropEdit(TaskRunFile $taskRunFile, array $updates): Result
    {
        $this->mkvPropEditProcessor->clearTrackArguments();
        $this->mkvPropEditProcessor->setIsDryRun($this->runOptions->isDryRun());
        // This is true, and it is what records the edit. `finalize()` on this processor is
        // {@see \App\MediaProcessing\Pipeline\Services\FileInstaller::renameInPlace()}, which
        // bumps the version tag when renaming is on and records the file transition either
        // way. Set false, mkvpropedit rewrites the header and nothing is recorded, so the
        // item reports `changed` with no replacement, no output and no metadata change, and
        // {@see \App\Tasks\Batch\Processors\OutputFileReconciler} errors it. Every mkv the
        // task cleaned then counts as a failed file. It is written rather than left to the
        // default because the processor is a container singleton and one worker drains many
        // jobs, so what the previous task left here is what this one inherits.
        $this->mkvPropEditProcessor->setFinalize(true);

        $queued = 0;
        foreach ($updates as $update) {
            if ($update['streamType'] === 'g') {
                $this->mkvPropEditProcessor->setContainerTitle($update['newTitle']);
                $queued++;
                continue;
            }

            $uid = $update['uniqueId'] ?? '';
            if ($uid === '') {
                // Without a UID there is nothing to address, so this says so rather than
                // leaving the title dirty without a word.
                $this->logger->warning(sprintf(
                    'The %s track has no UID. Its title cannot be edited in place and stays unchanged.',
                    LogText::name($update['trackLabel']),
                ));
                continue;
            }

            $this->mkvPropEditProcessor->setTrackTitle($uid, $update['newTitle']);
            $queued++;
        }

        if ($queued === 0) {
            return Result::commandFailure("Could not write the track titles\nNo track titles could be addressed for editing");
        }

        // An in-place edit keeps no copy, so the titles are read first and stored with the
        // run, and File History writes them back. A file that cannot be read is not edited.
        $read = $this->trackPropertyRecorder->read($taskRunFile->getRealPath());
        if ($read->isFailure()) {
            $this->mkvPropEditProcessor->clearTrackArguments();
            return Result::commandFailure('Could not read the track titles before the edit')->withCause($read);
        }
        /** @var array<array-key, array<string, bool|string|null>> $before */
        $before = $read->getValue();

        $applyResult = $this->mkvPropEditProcessor->applyTrackProperties($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        // A hard-linked file the policy skips goes up as the deferral it is.
        if ($applyResult->isFileInUseNoOp()) {
            return $applyResult;
        }
        if ($applyResult->isFailure()) {
            return MatroskaHeaderKeeper::failureOf('Could not write the track titles', $applyResult);
        }

        // `applyTrackProperties()` finalized. The file was edited where it stands, then
        // renamed to its new-version path when renaming is on, and the transition was
        // recorded either way so mediainfo repopulates a file whose content changed.
        $this->trackPropertyRecorder->recordEdit($taskRunFile, $before);

        return Result::success();
    }

    /**
     * Stream-copy rewrite, for the containers mkvpropedit cannot touch.
     *
     * @param array<int, array{streamType:string,streamIndex?:int,uniqueId?:string,trackLabel:string,oldTitle:string,newTitle:string}> $updates
     * @return Result<null>
     */
    private function applyWithFfmpeg(TaskRunFile $taskRunFile, array $updates): Result
    {
        $this->ffmpegProcessor->setIsDryRun($this->runOptions->isDryRun());
        $this->ffmpegProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->setFinalize(false);

        $updateResult = $this->ffmpegProcessor->updateTrackTitles($taskRunFile, $updates)
            ->log($this->resultHandler, __METHOD__);
        if ($updateResult->isFailure()) {
            return Result::commandFailure('Could not write the track titles')->withCause($updateResult);
        }

        $finalizeResult = $this->ffmpegProcessor->finalize($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::commandFailure('Could not install the edited file')->withCause($finalizeResult);
        }

        return Result::success();
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        // This is true rather than false, restoring FfmpegProcessor's own default rather
        // than stating a preference. The processor is a container singleton and one worker
        // drains many jobs, so whatever is left here is what the next task inherits. `false`
        // means output Matroska: it makes remux write `-f matroska` and makes finalize()
        // install with a forced `.mkv` extension. FixIncompatibleAac and RepairDurationMismatch both
        // finalize through this processor without ever setting the flag, so leaving it
        // false turns cleaning the track titles on an mkv into converting the next task's
        // mp4 into an mkv. ConvertToMp4's cleanup already restores true.
        $this->ffmpegProcessor->setPreserveContainer(true);
        $this->ffmpegProcessor->cleanup();
        $this->mkvPropEditProcessor->clearTrackArguments();
    }

    /**
     * The keywords are user-configured, so they are bound rather than quoted into the LIKE
     * pattern by hand. The `%` wrapping is part of the value, which is why the placeholder
     * stands alone in the SQL.
     */
    private function buildKeywordSearchClause(string $column, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $clauses = [];

        foreach ($this->keywords() as $keyword) {
            $name = $allocator->next();
            $clauses[] = new SqlFragment(
                sprintf('LOWER(%s) LIKE %s', $column, $name),
                [$name => ['%' . strtolower($keyword) . '%', SQLITE3_TEXT]],
            );
        }

        return $clauses === [] ? SqlFragment::raw('1=0') : SqlFragment::merge(' OR ', ...$clauses);
    }


    /**
     * @return array<int, array{streamType:string,streamIndex?:int,trackLabel:string,oldTitle:string,newTitle:string}>
     */
    private function collectTrackTitleUpdates(MediaInfoRecord $mediainfo): array
    {
        return array_merge(
            $this->cleans('clean_container_title') ? $this->collectGeneralTitleUpdates($mediainfo) : [],
            $this->cleans('clean_video_titles') ? $this->collectTypedTrackUpdates($mediainfo->videoTracks, 'v', 'Video') : [],
            $this->cleans('clean_audio_titles') ? $this->collectTypedTrackUpdates($mediainfo->audioTracks, 'a', 'Audio') : [],
            $this->cleans('clean_subtitle_titles') ? $this->collectTypedTrackUpdates($mediainfo->textTracks, 's', 'Text') : [],
        );
    }

    /**
     * @return array<int, array{streamType:string,trackLabel:string,oldTitle:string,newTitle:string}>
     */
    private function collectGeneralTitleUpdates(MediaInfoRecord $mediainfo): array
    {
        $general = $mediainfo->general;
        if ($general === null) {
            return [];
        }

        $originalTitle = (string) ($general->title ?? '');
        if ($originalTitle === '') {
            return [];
        }

        $newTitle = $this->cleanTitle($originalTitle);
        if ($newTitle === $originalTitle) {
            return [];
        }

        return [[
            'streamType' => 'g',
            'trackLabel' => 'General',
            'oldTitle'   => $originalTitle,
            'newTitle'   => $newTitle,
        ]];
    }

    /**
     * Collect the per-track title updates, which is the task's whole purpose.
     *
     * A `method_exists()` guard here reads false for every track, because these are
     * `final readonly` models with public properties and no getters. The next line reads
     * `$track->title` as a property, which is what gives that away. With such a guard the
     * method returns an empty list on every file, so only the container title is cleaned,
     * while the SQL keeps selecting files by their dirty track titles and the run keeps
     * reporting nothing to do.
     *
     * @param array<int, MediaInfoVideo|MediaInfoAudio|MediaInfoText> $tracks
     * @return array<int, array{streamType:string,streamIndex:int,uniqueId:string,trackLabel:string,oldTitle:string,newTitle:string}>
     */
    private function collectTypedTrackUpdates(array $tracks, string $streamType, string $trackLabel): array
    {
        $updates = [];

        foreach ($tracks as $track) {
            $originalTitle = Cast::toString($track->title ?? '');
            if ($originalTitle === '') {
                continue;
            }

            $newTitle = $this->cleanTitle($originalTitle);
            if ($newTitle === $originalTitle) {
                continue;
            }

            $streamOrder = Cast::toString($track->streamOrder ?? '');
            if (!preg_match('/^\d+$/', $streamOrder)) {
                $this->logger->verbose("Invalid StreamOrder '" . $streamOrder . "' for " . LogText::name($trackLabel) . " track, skipping.");
                continue;
            }

            $updates[] = [
                'streamType'  => $streamType,
                'streamIndex' => (int) $streamOrder,
                // The Matroska track UID, for the in-place mkvpropedit path. It is empty
                // for a container that has none, and only the ffmpeg path can use
                // streamIndex.
                'uniqueId'    => Cast::toString($track->uniqueId ?? ''),
                'trackLabel'  => $trackLabel,
                'oldTitle'    => $originalTitle,
                'newTitle'    => $newTitle,
            ];
        }

        return $updates;
    }

    /**
     * Strip the keywords, the longest first, so a keyword another one contains cannot cut
     * the longer one apart before it is tried. Brackets a removal leaves empty go with it,
     * and the spaces around them close up. A title no keyword touches keeps its spacing.
     */
    private function cleanTitle(string $title): string
    {
        $keywords = $this->keywords();
        usort($keywords, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $newTitle = $title;
        foreach ($keywords as $keyword) {
            $newTitle = preg_replace('/' . preg_quote($keyword, '/') . '/i', '', $newTitle) ?? $newTitle;
        }

        if ($newTitle !== $title) {
            $newTitle = preg_replace('/\(\s*\)|\[\s*\]|\{\s*\}/', '', $newTitle) ?? $newTitle;
            $newTitle = preg_replace('/ {2,}/', ' ', $newTitle) ?? $newTitle;
        }

        $newTitle = trim($newTitle);
        $newTitle = trim($newTitle, '-\\/');

        return trim($newTitle);
    }
}
