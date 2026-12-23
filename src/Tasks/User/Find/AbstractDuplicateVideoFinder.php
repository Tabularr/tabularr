<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LibraryLookups;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Facts\ReleaseSamples;
use App\Tasks\Facts\VideoCopies;
use App\Tasks\Facts\VideoPictures;

/**
 * Lists a video when another live video holds what it holds, the same episode or the same film, at
 * the same part, as a copy an upgrade or a second download left behind.
 *
 * A second file a person keeps on purpose is a version and not a duplicate: a copy at another
 * resolution, such as a 4K and a 1080p copy, or one in HDR beside one in SDR, which Plex, Jellyfin,
 * and Emby show as two versions of one item. Comparing across either is an option, off by default
 * and under Advanced, because a task named for duplicates lists only duplicates. A copy at the same resolution and dynamic range is
 * a duplicate, whatever a media server shows, because Plex shows any two files of one episode as two
 * versions, a forgotten copy included. The picture of each file is the one Tabularr stores, read again
 * when the file changed since.
 *
 * A release's sample is no copy: a video that {@see ReleaseSamples} counts a sample, by the rule Remove
 * Release Leftover Files reads before it moves one to the trash, is neither compared nor listed, so the
 * tasks never disagree about a file.
 */
abstract class AbstractDuplicateVideoFinder extends AbstractBatchProcessor
{
    /** Off, so a copy at another resolution is a version, as the task's name lists only duplicates. */
    public const bool DEFAULT_COMPARE_ACROSS_RESOLUTIONS = false;

    /** Off, so a copy in another dynamic range is a version, as the task's name lists only duplicates. */
    public const bool DEFAULT_COMPARE_ACROSS_DYNAMIC_RANGES = false;

    /** The run option description of Compare Across Resolutions, which both tasks share. */
    public const string COMPARE_RESOLUTIONS_DESCRIPTION = 'Files at different resolutions, such as a 4K and a 1080p copy, are compared, so either can be listed as a duplicate. When this is off, such a file is a version kept on purpose and is not listed.';

    /** The run option description of Compare Across Dynamic Ranges, which both tasks share. */
    public const string COMPARE_RANGES_DESCRIPTION = 'Files in different dynamic ranges, such as an HDR and an SDR copy, are compared, so either can be listed as a duplicate. When this is off, such a file is a version kept on purpose and is not listed.';

    /** The extensions a copy may have, which the run's own extensions never narrow. */
    public const array VIDEO_EXTENSIONS = ['@video'];

    public const string RESULT_DUPLICATES = 'duplicates';

    public const string RESULT_PICTURE = 'picture';

    #[SkipReason(when: 'No other live video holds the same {unit}, at the same part.')]
    protected const string ONLY_FILE = 'No other file holds this {unit}';

    #[SkipReason(when: 'Every other file of the {unit} differs from this one in resolution or dynamic range, and *Compare Across Resolutions* and *Compare Across Dynamic Ranges* are off, so each is a version.')]
    protected const string ONLY_VERSIONS = 'Every other file of this {unit} is a version at another resolution or dynamic range';

    #[SkipReason(when: 'No other file of the {unit} is a duplicate, and at least one of them has no picture Tabularr could read, so nobody knows whether it is one. The details name it.', blocked: true)]
    protected const string NOT_COMPARED = 'Another file of this {unit} could not be compared';

    #[SkipReason(when: 'The file itself has no video stream with a picture size, so its picture cannot be compared with another.', blocked: true)]
    protected const string NO_VIDEO = 'The file has no video stream';

    #[SkipReason(when: "The video is named or filed as a sample, runs no longer than five minutes, and no media manager or media server lists it, so it is a release's sample, which Remove Release Leftover Files moves to the trash, and not a copy of the film or the episode.")]
    protected const string SAMPLE = "The file is a release's sample";

    public function __construct(
        Config                              $config,
        LoggerInterface                     $logger,
        ResultHandler                       $resultHandler,
        protected readonly MediaInfoService $mediainfoService,
        protected readonly VideoCopies      $videoCopies,
        protected readonly LibraryLookups   $libraryLookups,
        protected readonly TaskRunOptions   $taskRunOptions,
        protected readonly LiveFileQuery    $liveFileQuery,
        protected readonly ReleaseSamples   $releaseSamples,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** The kind of library whose files this task compares. */
    abstract protected function mediaKind(): MediaKind;

    /** What a file holds, as it reads in a sentence: episode, or film. */
    abstract protected function unit(): string;

    /**
     * The other videos that hold what the file holds.
     *
     * @return Result<array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}>
     */
    abstract protected function copies(string $path): Result;

    /** The search condition on `mf` that another video holds what it holds. */
    abstract protected function copySearch(SqlPlaceholderAllocator $allocator): SqlFragment;

    /** The reason a file outside the task's kind of library is left alone. */
    abstract protected function otherKindReason(): TaskSkip;

    /** The reason a file the library did not place is skipped. */
    abstract protected function notPlacedReason(): TaskSkip;

    /** Whether a copy of another edition than the file's is set apart, which only films do. */
    protected function setsEditionsApart(): bool
    {
        return false;
    }

    /** The reason a file whose other files are each another edition or a version is left alone. */
    protected function onlyVersionsReason(): TaskSkip
    {
        return TaskSkip::of(self::ONLY_VERSIONS, unit: $this->unit());
    }

    /** The files that another live video holds the same episode or film as. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        return $this->liveFileQuery->select($this->copySearch($allocator), $allocator);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        $this->logger->debug('processItem: ' . LogText::path($path), LogCategory::forClass(static::class));
        if ($this->libraryLookups->mediaKind($path) !== $this->mediaKind()) {
            return ItemResult::unchanged($this->otherKindReason());
        }
        $ownSample = $this->sampleLength($path, $taskRunFile->getMediaFileId());
        if ($ownSample instanceof Result) {
            return $ownSample;
        }
        if ($ownSample !== null) {
            return ItemResult::unchanged(TaskSkip::of(self::SAMPLE));
        }
        $read = $this->copies($path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the other files of the same episode or film')->withCause($read);
        }
        $found = $read->getValue();
        if (!$found['placed']) {
            return ItemResult::skipped($this->notPlacedReason());
        }
        if ($found['copies'] === []) {
            return ItemResult::unchanged(TaskSkip::of(self::ONLY_FILE, unit: $this->unit()));
        }

        $own = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($own->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($own);
        }
        $picture = $this->picture($own->getValue());
        if ($picture === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_VIDEO));
        }

        $duplicates = [];
        $versions = [];
        $editions = [];
        $unread = [];
        $samples = [];
        foreach ($found['copies'] as $copy) {
            $name = basename($copy['path']);
            $sample = $this->sampleLength($copy['path'], null);
            if ($sample instanceof Result) {
                return $sample;
            }
            if ($sample !== null) {
                $samples[] = $name . ' (' . DurationFormatter::words((int) round($sample)) . ')';
                continue;
            }
            if ($this->setsEditionsApart() && self::editionKey($copy['edition']) !== self::editionKey($found['edition'])) {
                $editions[] = $name . ' (' . ($copy['edition'] ?? 'no edition named') . ')';
                continue;
            }
            $record = $this->mediainfoService->getMediaInfoWithInMemoryFallback(new TaskRunFile($copy['path']))->log($this->resultHandler, __METHOD__);
            // A time limit that ended the read says nothing of the copy, so the file waits for the next run.
            if ($record->isFailure() && WorkStops::in($record) !== null) {
                return Result::dependencyFailure('Could not read the MediaInfo of another file')->withCause($record);
            }
            $other = $record->isSuccess() ? $this->picture($record->getValue()) : null;
            if ($other === null) {
                $unread[] = $name;
            } elseif ($this->isVersion($picture, $other)) {
                $versions[] = $name . ' (' . $other['label'] . ')';
            } else {
                $duplicates[] = $name;
            }
        }

        if ($duplicates === []) {
            $reason = match (true) {
                $unread !== []                    => TaskSkip::of(self::NOT_COMPARED, unit: $this->unit()),
                $versions === [] && $editions === [] => TaskSkip::of(self::ONLY_FILE, unit: $this->unit()),
                default                           => $this->onlyVersionsReason(),
            };
            foreach (self::copyDetails([], $versions, $editions, $unread, $samples) as $detail) {
                $reason = $reason->withDetail($detail);
            }

            return $unread !== [] ? ItemResult::skipped($reason) : ItemResult::unchanged($reason);
        }

        $this->recordFileResult($taskRunFile, null, [
            self::RESULT_DUPLICATES => implode(', ', $duplicates),
            self::RESULT_PICTURE    => $picture['label'],
        ]);
        $report = FileReport::summary(CountFormatter::withNoun(count($duplicates), 'other file also holds', 'other files also hold') . ' this ' . $this->unit() . ' at ' . $picture['label']);
        foreach (self::copyDetails($duplicates, $versions, $editions, $unread, $samples) as $detail) {
            $report = $report->withDetail($detail);
        }

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'Another file holds the same ' . $this->unit() . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(static::class));
    }

    /**
     * The length in seconds of a video that is a release's sample, null for any other video, or the
     * failure of the read.
     *
     * @return Result<ProcessOutcome>|float|null
     */
    private function sampleLength(string $path, ?int $mediaFileId): Result|float|null
    {
        $read = $this->releaseSamples->of($path, $mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::databaseFailure('Could not tell whether a video is a sample')->withCause($read);
        }
        ['sample' => $sample, 'seconds' => $seconds] = $read->getValue();

        return $sample ? $seconds ?? 0.0 : null;
    }

    /**
     * The picture of a file's main video stream, or null when it has none.
     *
     * @return array{resolution: ?string, range: string, label: string}|null
     */
    private function picture(MediaInfoRecord $record): ?array
    {
        $stream = VideoPictures::mainStream($record);
        if ($stream === null) {
            return null;
        }
        $resolution = VideoPictures::resolution($stream);
        $range = VideoPictures::dynamicRange($stream);

        return ['resolution' => $resolution, 'range' => $range, 'label' => trim(($resolution ?? '') . ' ' . $range)];
    }

    /**
     * Whether a copy is a version kept on purpose rather than a duplicate, by the options.
     *
     * @param array{resolution: ?string, range: string, label: string} $own
     * @param array{resolution: ?string, range: string, label: string} $other
     */
    private function isVersion(array $own, array $other): bool
    {
        return (!$this->option('compare_across_resolutions', self::DEFAULT_COMPARE_ACROSS_RESOLUTIONS) && $own['resolution'] !== $other['resolution'])
            || (!$this->option('compare_across_dynamic_ranges', self::DEFAULT_COMPARE_ACROSS_DYNAMIC_RANGES) && $own['range'] !== $other['range']);
    }

    protected function option(string $key, bool $default): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, $default), $default);
    }

    /** An edition as it is compared, so `Director's Cut` and `director's cut` are one edition. */
    private static function editionKey(?string $edition): string
    {
        return mb_strtolower(trim((string) $edition));
    }

    /**
     * @param list<string> $duplicates
     * @param list<string> $versions
     * @param list<string> $editions
     * @param list<string> $unread
     * @param list<string> $samples
     * @return list<FileReportDetail>
     */
    private static function copyDetails(array $duplicates, array $versions, array $editions, array $unread, array $samples): array
    {
        $details = [];
        foreach ([
            ['Duplicates', $duplicates, FileReportTagTone::Found],
            ['Versions', $versions, FileReportTagTone::Fact],
            ['Other editions', $editions, FileReportTagTone::Fact],
            ['Not compared', $unread, FileReportTagTone::Fact],
            ['Samples', $samples, FileReportTagTone::Fact],
        ] as [$label, $names, $tone]) {
            if ($names !== []) {
                $details[] = FileReportDetail::tags($label, TitleComparisonReport::tags($names), $tone);
            }
        }

        return $details;
    }
}
