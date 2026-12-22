<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\ValueCatalog;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Extraction\ExtractionPublisher;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Streaming\SourceProbe;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\ScheduleOptionGuard;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Extraction\AbstractTrackExtractionTask;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\SkipsFilesOffThePlan;
use App\Tasks\SubtitleApply\SkipsMovedPlanTracks;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;
use App\Tasks\TrackSelection\SubtitleTrackSelectionFactory;
use App\Tasks\TrackSelection\TrackTaskOption;

/**
 * Extracts subtitle tracks from videos into files beside them.
 *
 * An MKV's tracks are read with mkvmerge and extracted with mkvextract. Every other
 * container's are read from its media information and extracted with ffmpeg, because
 * mkvextract reads Matroska only. Every time in the files it writes counts from 0, as players read
 * a file beside a video, so the tracks of an MKV whose clock starts far from 0, such as one cut out
 * of a longer recording, lose that start, as ffmpeg's do.
 *
 * A Task Picker run extracts the tracks its language and format lists select. An Edit
 * Subtitles run carries a {@see VideoSubtitlePlan} that names the tracks by stream order,
 * and the plan replaces both lists.
 *
 * @return Result<null>
 */
#[Task(
    key          : 'df956d14',
    label        : 'Extract Subtitles',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Subtitles are extracted from video files to separate files.',
    changeVerb   : 'extracted',
    icon         : 'fa-file-export',
    category     : 'subtitles',
    defaults     : [
        ...TrackTaskOption::DEFAULTS,
        'include_extensions'     => ['@video'],
        'skip_processed'   => false,
        'languages'        => self::DEFAULT_LANGUAGES,
        'subtitle_formats' => self::DEFAULT_SUBTITLE_FORMATS,
        'hidden_files' => self::DEFAULT_HIDDEN_FILES,
        'overwrite_existing' => self::DEFAULT_OVERWRITE_EXISTING,
        'language_tag' => self::DEFAULT_LANGUAGE_TAG,
        'disposition_tags' => self::DEFAULT_DISPOSITION_TAGS,
        'track_numbers' => self::DEFAULT_TRACK_NUMBERS,
        'clean_subtitle_text' => self::DEFAULT_CLEAN_SUBTITLE_TEXT,
        'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES,
    ],
    optionsSchema: [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Extract',
            'description' => 'Only tracks in these languages are extracted, English by default. Some releases tag English tracks enm, Middle English, which en does not cover, so enm is listed on its own. Clear the field to extract every language.',
            'heading'     => 'Tracks',
        ],
        [
            'key'         => 'subtitle_formats',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleFormat,
            'label'       => 'Subtitle Formats to Extract',
            'description' => 'Only tracks in these formats are extracted. Leave blank to extract all formats.',
            'heading'     => 'Tracks',
        ],
        ...TrackTaskOption::FIELDS,
        ['key' => 'language_tag', 'type' => 'checkbox', 'label' => 'Add Language Suffix',
            'description' => 'Subtitle filenames include the track language, such as .en.', 'heading' => 'Output Files'],
        ['key' => 'disposition_tags', 'type' => 'checkbox', 'label' => 'Add Subtitle Type Suffixes',
            'description' => 'Subtitle filenames include .forced and .sdh when track flags or titles identify them.', 'heading' => 'Output Files'],
        ['key' => 'hidden_files', 'type' => 'checkbox', 'label' => 'Hide Output Files',
            'description' => 'Subtitle filenames begin with a dot.', 'warning' => AbstractTrackExtractionTask::HIDDEN_OUTPUT_WARNING, 'heading' => 'Output Files', 'folded' => true],
        ['key' => 'track_numbers', 'type' => 'checkbox', 'label' => 'Add Track Number Suffix',
            'description' => 'Every subtitle filename includes its track number. When the option is off, only the names that would otherwise be the same include it.', 'heading' => 'Output Files', 'folded' => true],
        ['key' => 'overwrite_existing', 'type' => 'checkbox', 'label' => 'Replace Existing Output Files',
            'description' => "A file that holds an extracted file's name moves to the trash. When the option is off, that file stays, and its track is not extracted.", 'heading' => 'Output Files', 'folded' => true],
        ['key' => 'clean_subtitle_text', 'type' => 'checkbox', 'label' => 'Clean Extracted Subtitles',
            'description' => 'Extracted SRT, ASS, and SSA subtitles are cleaned before placement. WebVTT and image subtitles are placed as extracted.', 'heading' => 'Cleaning'],
        [...SubtitleCleaningTaskOption::FIELD, 'heading' => 'Cleaning'],
    ],
    mutatesFiles : false,
    // The version tag is stamped by an install of the video, and this task installs none.
    hiddenSharedOptions: ['update_version_tag'],
    planClass    : VideoSubtitlePlan::class,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        ToolFiles::WEBVTT_IN_MKV => [ExternalTool::Ffmpeg],
    ],
    searchTerms: ['demux'],
)]
class ExtractSubtitles extends AbstractBatchProcessor implements ScheduleOptionGuard
{
    use SkipsFilesOffThePlan;
    use SkipsMovedPlanTracks;
    use SkipsStaleMediaInfo;
    #[\Override]
    public static function scheduleOptionRefusal(array $options): ?string
    {
        return Cast::toBool($options['overwrite_existing'] ?? self::DEFAULT_OVERWRITE_EXISTING)
            ? NameMark::fromStars('*Extract Subtitles* cannot run on a schedule with *Replace Existing Output Files* on, because each run extracts every subtitle again and moves the last copy to the trash.')
            : null;
    }

    /** @var list<string> */
    public const array DEFAULT_LANGUAGES = ['en', 'enm'];

    /** @var list<string> */
    public const array DEFAULT_SUBTITLE_FORMATS = ['srt', 'ass'];

    public const bool DEFAULT_HIDDEN_FILES = false;
    public const bool DEFAULT_OVERWRITE_EXISTING = false;
    public const bool DEFAULT_LANGUAGE_TAG = true;
    public const bool DEFAULT_DISPOSITION_TAGS = true;
    public const bool DEFAULT_TRACK_NUMBERS = false;
    public const bool DEFAULT_CLEAN_SUBTITLE_TEXT = false;

    #[SkipReason(when: 'No track is in a language of *Track Languages to Extract* and a format of *Subtitle Formats to Extract*, passes the *Tracks* options, and has a format the task can write, or a run from Edit Subtitles planned none. The details name the languages and formats.')]
    private const string NO_TRACK_MATCHES = 'No subtitle track matches the extraction filters';

    #[SkipReason(when: 'A file already has the name of each subtitle the run would extract, as after an earlier run over the same video, and *Replace Existing Output Files* is off. The details name the files.')]
    private const string ALREADY_EXTRACTED = 'Already extracted';

    /** What a video left as already extracted is told, with the way to extract again on purpose. */
    private const string ALREADY_EXTRACTED_WHY = 'A file already has the name of each subtitle that the run would extract. Turn on ' . NameMark::OPEN . 'Replace Existing Output Files' . NameMark::CLOSE . ' to extract them again, which moves those files to the trash.';

    public function __construct(
        Config                         $config,
        LoggerInterface                $logger,
        ResultHandler                  $resultHandler,
        private readonly SubtitleTrackProvider          $subtitleTrackProvider,
        private readonly MkvMergeProvider               $mkvMergeProvider,
        private readonly SubtitleExtractorUsingMkvMerge $subtitleExtractor,
        private readonly SubtitleHelper                 $subtitleHelper,
        private readonly TaskRunOptions                 $taskRunOptions,
        private readonly ExtractedSubtitlePathPlanner $pathPlanner,
        private readonly SubtitleCleaner $subtitleCleaner,
        private readonly VideoSubtitlePlanAdmission $planAdmission,
        private readonly LanguageUtils $languageUtils,
        private readonly SubtitleTrackSelectionFactory $trackSelection,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly SubtitleExtractorUsingFfmpeg $ffmpegExtractor,
        private readonly ExtractionPublisher $publisher,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly SourceProbe $sourceProbe,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($realPath), LogCategory::forClass(self::class));

        $refusal = $this->planAdmission->refusal($realPath);
        if ($refusal !== null) {
            return $this->planSkip($refusal, $realPath, LogCategory::forClass(self::class));
        }
        $planRun = $this->planAdmission->isPlanRun();

        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        $languages = $planRun ? [] : $this->filterValues('languages', self::DEFAULT_LANGUAGES);
        $formats = $planRun ? [] : $this->filterValues('subtitle_formats', self::DEFAULT_SUBTITLE_FORMATS);
        $getTracksResult = ($isMkv ? $this->matroskaTracks($taskRunFile) : $this->containerTracks->read($taskRunFile))
            ->log($this->resultHandler, __METHOD__);
        $staleSkip = $this->staleMediaInfoSkip($getTracksResult, $realPath, LogCategory::forClass(self::class));
        if ($staleSkip !== null) {
            return $staleSkip;
        }
        if ($getTracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($getTracksResult);
        }
        $tracks = $getTracksResult->getValue();
        if ($this->planAdmission->tracksMoved($realPath, $tracks)) {
            return $this->trackMovedSkip($realPath, LogCategory::forClass(self::class));
        }
        $planned = $this->planAdmission->plannedTracks($realPath);
        $selection = $this->trackSelection->select($tracks, $planned, $languages, $formats, applyFilters: true);
        $tracks = $selection->tracks;
        $tracks = $tracks->filter(
            static fn(SubtitleTrack $track): bool => $track->getExtension() !== ''
                && ($planned === null || $planned->includes($track)),
        );

        if ($tracks->isEmpty()) {
            return ItemResult::unchanged($selection->skip(TaskSkip::of(self::NO_TRACK_MATCHES)->withDetail(
                FileReportDetail::text('Languages: ' . ($languages === [] ? 'All' : SubtitleConversionReport::languageNames($this->languageUtils, $languages))
                    . '; formats: ' . ($formats === [] ? 'All' : strtoupper(implode(', ', $formats)))),
            )), 'No subtitle tracks match the extraction filters.');
        }

        $overwrite = $this->optionEnabled('overwrite_existing', self::DEFAULT_OVERWRITE_EXISTING);
        $hidden = $this->optionEnabled('hidden_files', self::DEFAULT_HIDDEN_FILES);
        $languageTag = $this->optionEnabled('language_tag', self::DEFAULT_LANGUAGE_TAG);
        $dispositionTags = $this->optionEnabled('disposition_tags', self::DEFAULT_DISPOSITION_TAGS);
        $trackNumbers = $this->optionEnabled('track_numbers', self::DEFAULT_TRACK_NUMBERS);
        // A run from the Task Picker leaves a track whose file is already there, so a second
        // run writes no copy beside the first run's files. A run from Edit Subtitles extracts
        // the tracks a person chose in its preview, under the names that preview showed.
        $alreadyExtracted = [];
        if (!$overwrite && !$planRun) {
            $newResult = $this->pathPlanner->planNew($realPath, $tracks, $hidden, $languageTag, $dispositionTags, $trackNumbers)
                ->log($this->resultHandler, __METHOD__);
            if ($newResult->isFailure()) {
                return Result::fileSystemFailure('Could not plan the extracted subtitle paths')->withCause($newResult);
            }
            ['paths' => $newPaths, 'taken' => $taken] = $newResult->getValue();
            foreach ($taken as $path) {
                $alreadyExtracted = [...$alreadyExtracted, ...array_map(basename(...), ExtractedSubtitlePathPlanner::occupiedPaths($path))];
            }
            if ($newPaths === []) {
                return ItemResult::skipped($selection->skip(
                    TaskSkip::of(self::ALREADY_EXTRACTED)
                        ->withDetail(FileReportDetail::text(self::ALREADY_EXTRACTED_WHY))
                        ->withDetail(self::alreadyExtractedTags($alreadyExtracted)),
                ), 'Skipped: every subtitle of ' . $realPath . ' is already extracted.', LogLevel::Info);
            }
            $tracks = new SubtitleTrackCollection(array_values(array_intersect_key($tracks->toArray(), $newPaths)));
            $paths = array_values($newPaths);
        } else {
            $pathsResult = $this->pathPlanner->plan($realPath, $tracks, $hidden, $overwrite, $languageTag, $dispositionTags, $trackNumbers)
                ->log($this->resultHandler, __METHOD__);
            if ($pathsResult->isFailure()) {
                return Result::fileSystemFailure('Could not plan the extracted subtitle paths')->withCause($pathsResult);
            }
            $paths = $pathsResult->getValue();
        }
        $replacing = $overwrite ? $this->filesToReplace($paths) : [];
        $refusal = $this->replacementRefusal($replacing);
        if ($refusal->isFailure()) {
            return Result::databaseFailure('Could not read the safety policies')->withCause($refusal);
        }
        $protected = $refusal->getValue();
        if ($protected !== null) {
            return Result::successWithObject($protected);
        }
        foreach ($replacing as $path) {
            $trashRefusal = $this->publisher->replacementRefusal($path);
            if ($trashRefusal !== '') {
                return Result::fileSystemFailure("Could not move the replaced file to the trash\n" . $trashRefusal);
            }
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report($selection->report($this->extractionReport($tracks, $paths, $replacing, true, $alreadyExtracted)))->build());
        }

        $taskRunFile->setItemDataValue('tracks', $tracks);

        $extractResult = ($isMkv
            ? $this->subtitleExtractor->extractSubtitles($taskRunFile, $tracks, $this->sourceProbe->read($realPath)->shift())
            : $this->ffmpegExtractor->extractSubtitles($taskRunFile, $tracks))
            ->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailure()) {
            return Result::commandFailure('Could not extract the subtitles')->withCause($extractResult);
        }

        if ($this->optionEnabled('clean_subtitle_text', self::DEFAULT_CLEAN_SUBTITLE_TEXT)) {
            foreach ($tracks as $track) {
                // The cleaner writes back the formats it can clean, which leaves out WebVTT.
                if (!SubtitleFormat::fromExtension($track->getExtension())->canClean()) {
                    continue;
                }
                $cleanResult = $this->subtitleCleaner->cleanSubtitle(
                    $track->getSubtitleFile(),
                    SubtitleCleaningTaskOption::optionsFrom($this->taskRunOptions),
                )->log($this->resultHandler, __METHOD__);
                // Cleaning is an extra on top of the extraction. An empty forced track or a
                // cue list the patterns would erase whole is placed as extracted, rather than
                // failing every other track of the video with it.
                if ($cleanResult->isFailure()) {
                    $this->logger->warning('Subtitle track ' . $track->getId() . ' placed uncleaned: ' . $cleanResult->getMessage(), LogCategory::forClass(self::class));
                }
            }
        }

        $builder = (new ProcessOutcomeBuilder())->markChanged();

        // A hidden sidecar is outside a library that skips hidden files. A row for it would
        // be reported by every later scan as a file the walk never offers.
        $outputKind = $hidden && $this->runOptions->isSkipHidden() ? OutputKind::AddUntracked : OutputKind::Add;

        $placing = [];
        $placedTracks = [];
        foreach ($tracks as $index => $track) {
            $newSubtitlePath = $paths[$index];
            $sources = ExtractedSubtitlePathPlanner::occupiedPaths($track->getSubtitleFile()->getRealPath());
            $destinations = ExtractedSubtitlePathPlanner::occupiedPaths($newSubtitlePath);

            foreach ($sources as $part => $subtitleFilePath) {
                $destination = $destinations[$part];
                // Asked on disk, because the plan joins with `/` and a track already at its
                // destination may be spelled with the host's separator.
                if (!PathNormalizer::equalsOnDisk($subtitleFilePath, $destination)) {
                    $placing[] = ['temp' => $subtitleFilePath, 'path' => $destination];
                    $placedTracks[] = 'Extracted (Track ' . $track->getId() . ':' . strtoupper($track->getExtension()) . ') - ' . $destination;
                }

                $builder->withOutput(new OutputFile(
                    $destination,
                    $outputKind,
                ));
            }
        }
        $placed = $this->place($taskRunFile, $placing, $replacing);
        // Each step of the placement words its own cause.
        if ($placed->isFailure()) {
            return $placed;
        }
        foreach ($placedTracks as $line) {
            $this->logger->info($line);
        }
        $this->logger->verbose('The task succeeds.');

        $builder->report($selection->report($this->extractionReport($tracks, $paths, $replacing, false, $alreadyExtracted)));
        return Result::successWithObject($builder->build());
    }

    /**
     * The planned names another file already holds, which *Replace Existing Output Files* gives to
     * the extracted files. Each part of a VobSub pair is its own file.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function filesToReplace(array $paths): array
    {
        $taken = [];
        foreach ($paths as $path) {
            foreach (ExtractedSubtitlePathPlanner::occupiedPaths($path) as $part) {
                clearstatcache(true, $part);
                if (is_file(WindowsLongPath::forPhp($part))) {
                    $taken[] = $part;
                }
            }
        }

        return $taken;
    }

    /**
     * Places every extracted file, and moves each file it replaces out of the way first. The
     * replaced files are claimed for that while, all or none, because a run that held one of them
     * while it waited for the next could wait for a run that moves the whole folder, which waits
     * for the first. A failed placement puts every file back.
     *
     * @param list<array{temp: string, path: string}> $outputs
     * @param list<string> $replacing
     * @return Result<null>
     */
    private function place(TaskRunFile $taskRunFile, array $outputs, array $replacing): Result
    {
        $claim = $replacing === [] ? null : $this->getFileMutationClaim();
        $first = 0;
        if ($claim !== null) {
            $row = $this->mediaFileRepository->findLiveFileByPath($replacing[0])->log($this->resultHandler, __METHOD__);
            if ($row->isFailure()) {
                return Result::databaseFailure('The database did not answer about a subtitle file the extraction replaces, so the extracted subtitles were not placed.')
                    ->withFailureReason(MessageAudience::Reader)->withCause($row)->withCategory(LogCategory::forClass(self::class));
            }
            $first = RowCast::int($row->getValue()['media_file_id'] ?? null);
            $acquired = $claim->acquire($first, $replacing[0], $this->config->settingInt('tasks.file_lock_timeout_seconds'), array_slice($replacing, 1))
                ->log($this->resultHandler, __METHOD__);
            if ($acquired->isFailure()) {
                return $acquired;
            }
        }
        try {

            $published = $this->publisher->publish($taskRunFile, $outputs, $replacing !== [])->log($this->resultHandler, __METHOD__);
            if ($published->isFailure()) {
                return Result::fileSystemFailure('Could not place the extracted subtitles', LogLevel::Warning)->withCause($published);
            }

            return Result::success();
        } finally {
            $claim?->release($first, $replacing[0] ?? null, array_slice($replacing, 1));
        }
    }

    /**
     * An MKV's subtitle tracks as mkvmerge lists them, with mkvmerge's track ids.
     *
     * @return Result<SubtitleTrackCollection>
     */
    private function matroskaTracks(TaskRunFile $taskRunFile): Result
    {
        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            // A tool that cannot run is named in this failure's causes, which the file's report reads.
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();
        return $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data);
    }


    /**
     * Names the extracted tracks and their planned or installed sidecar names.
     *
     * @param list<string> $paths
     * @param list<string> $replacing
     * @param list<string> $alreadyExtracted The names of the files that kept a track from being extracted again.
     */
    private function extractionReport(SubtitleTrackCollection $tracks, array $paths, array $replacing, bool $dryRun, array $alreadyExtracted = []): FileReport
    {
        // One tag per extracted track, named by its track, language and format, with the
        // file it became on hover.
        $items = [];
        foreach ($tracks as $index => $track) {
            $items[] = ['text' => implode(', ', array_filter(['Track ' . $track->getId(), $track->getLanguage(), strtoupper($track->getExtension())])),
                'title' => implode(', ', array_map(basename(...), ExtractedSubtitlePathPlanner::occupiedPaths($paths[$index])))];
        }
        $verb = $dryRun ? 'Would extract' : 'Extracted';
        $report = FileReport::summary($verb . ' ' . CountFormatter::withNoun(count($items), 'subtitle', 'subtitles'))
            ->withDetail(FileReportDetail::tags($verb, $items, FileReportTagTone::Added));
        if ($alreadyExtracted !== []) {
            $report = $report->withDetail(self::alreadyExtractedTags($alreadyExtracted));
        }
        if ($replacing === []) {
            return $report;
        }

        return $report->withDetail(FileReportDetail::tags(
            $dryRun ? 'Would replace' : 'Replaced',
            array_map(fn(string $path): array => [
                'text'  => basename($path),
                'title' => 'The file that held this name ' . ($dryRun ? 'goes' : 'went') . ' to the trash',
            ], $replacing),
            FileReportTagTone::Removed,
        ));
    }

    /**
     * The files that already hold a track's name, as kept tags.
     *
     * @param list<string> $names
     */
    private static function alreadyExtractedTags(array $names): FileReportDetail
    {
        return FileReportDetail::tags(
            self::ALREADY_EXTRACTED,
            array_map(static fn(string $name): array => ['text' => $name, 'title' => 'This file already has the name, so its track is not extracted again'], $names),
            FileReportTagTone::Kept,
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $tracks = $taskRunFile->getItemDataValue('tracks');
        /** @var SubtitleTrackCollection|null $tracks */
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }

    /**
     * @param list<string> $default
     * @return list<string>
     */
    private function filterValues(string $key, array $default): array
    {
        $raw = $this->taskRunOptions->get($key, $default);
        $items = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $values = [];
        foreach ($items as $item) {
            if (is_scalar($item)) {
                $value = strtolower(trim((string) $item));
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

    /** Read a task checkbox after option precedence has resolved its value. */
    private function optionEnabled(string $key, bool $default): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, $default), $default);
    }

    /**
     * A run a person starts on Automatic reads its files from the library database, as the other
     * subtitle tasks do, rather than walk the disk before it starts. A folder outside every
     * library is still walked, and a run that Bazarr or another trigger starts walks as before.
     */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::DATABASE;
    }
}
