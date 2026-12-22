<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\LeavesScopeUncheckedInterface;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tasks\Facts\ScopedLiveFiles;
use App\Tasks\Facts\VideoPictures;

/**
 * Finds videos whose picture MediaInfo reads as interlaced, which a player or a television must
 * deinterlace and which shows combing on a screen that does not. It reads the Scan Type of the
 * file's main video stream, the picture a person watches, so a cover image attached as a video
 * track never decides.
 *
 * MediaInfo gives no HEVC video a scan type, so a run that names an HEVC video lists it under
 * Blocked, and a run over a library, which reads only the files whose stored scan type it lists,
 * never reads one. Such a run says in its closing line how many HEVC videos in its folders it did
 * not check and why, so a run that found no interlaced video never reads as if every video was
 * checked.
 */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Interlaced', 'not_match' => 'Progressive', 'none' => 'No interlaced videos', 'noun' => 'interlaced video', 'nouns' => 'interlaced videos'],
    key          : 'f75a07c5',
    label        : 'Find Interlaced Videos',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists videos that MediaInfo reads as interlaced, or as mixed, partly interlaced and partly progressive.',
    icon         : 'fa-bars-staggered',
    category     : 'find',
    defaults     : [
        'check_file_use'     => false,
        'skip_processed'     => false,
        'include_extensions' => ['@video'],
        'include_mixed'         => self::DEFAULT_INCLUDE_MIXED,
    ],
    optionsSchema: [
        [
            'key'         => 'include_mixed',
            'type'        => 'checkbox',
            'label'       => 'Include Mixed Videos',
            'description' => 'Videos that MediaInfo reads as mixed, partly interlaced and partly progressive, are listed with the interlaced ones. When this is off, only videos read as interlaced are listed.',
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_SCAN_TYPE, 'label' => 'Scan Type', 'type' => 'text', 'scope' => 'file'],
        ['key' => self::RESULT_FIELD_ORDER, 'label' => 'Field Order', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['result' => self::RESULT_SCAN_TYPE],
        ['result' => self::RESULT_FIELD_ORDER],
        ['column' => 'video.resolution'],
        ['column' => 'video.format'],
        ['column' => 'video.frame_rate'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
    searchTerms: ['deinterlace', 'combing'],
)]
class FindInterlacedVideos extends AbstractBatchProcessor implements ClosingNoteInterface, LeavesScopeUncheckedInterface
{
    /** Mixed videos are listed, because a person who deinterlaces a library wants them as well. */
    public const bool DEFAULT_INCLUDE_MIXED = true;

    public const string RESULT_SCAN_TYPE = 'scan_type';

    public const string RESULT_FIELD_ORDER = 'field_order';

    /**
     * The scan types MediaInfo gives an interlaced picture, lowercased, with the label each shows.
     * MBAFF and PAFF are the two ways H.264 codes interlaced fields.
     */
    private const array INTERLACED = [
        'interlaced' => 'Interlaced',
        'mbaff'      => 'Interlaced (MBAFF)',
        'paff'       => 'Interlaced (PAFF)',
    ];

    private const string MIXED = 'mixed';

    /**
     * The formats with no interlaced form, by MediaInfo's Format lowercased, with the name a report
     * gives. MediaInfo gives a video in them no scan type, because there is none to give.
     */
    private const array PROGRESSIVE_ONLY_FORMATS = ['av1' => 'AV1', 'vp9' => 'VP9', 'vp8' => 'VP8'];

    private const string PROGRESSIVE = 'progressive';

    /** MediaInfo's names for the order of the fields, as it writes them in Scan Order. */
    private const array FIELD_ORDERS = [
        'tff' => 'Top field first',
        'bff' => 'Bottom field first',
    ];

    #[SkipReason(when: 'MediaInfo reads the main video stream as progressive, so there is nothing to deinterlace.')]
    private const string PROGRESSIVE_VIDEO = 'MediaInfo reads the video as progressive';

    #[SkipReason(when: 'The main video stream is AV1, VP9, or VP8, which have no interlaced form, so MediaInfo gives it no scan type and it is progressive.')]
    private const string PROGRESSIVE_FORMAT = '{format} has no interlaced form, so the video is progressive';

    #[SkipReason(when: '*Include Mixed Videos* is off, and MediaInfo reads the main video stream as mixed, partly interlaced and partly progressive.')]
    private const string MIXED_LEFT_OUT = 'The video is mixed, and *Include Mixed Videos* is off';

    #[SkipReason(when: 'MediaInfo gave the main video stream no scan type, so nobody knows whether it is interlaced. MediaInfo gives an HEVC video none, an HEVC that is coded as interlaced fields included.', blocked: true)]
    private const string NO_SCAN_TYPE = 'MediaInfo gives the video no scan type';

    #[SkipReason(when: 'MediaInfo gave the main video stream a scan type that is none of interlaced, MBAFF, PAFF, mixed, or progressive, so the task cannot say what it is.', blocked: true)]
    private const string UNKNOWN_SCAN_TYPE = 'MediaInfo gives the video the scan type {scanType}, which this task does not know';

    #[SkipReason(when: 'The file has no video stream with a picture size, only audio or a cover image, so there is no picture to check.', blocked: true)]
    private const string NO_VIDEO = 'The file has no video stream';

    /** MediaInfo's Format of an HEVC video, lowercased, which it gives no scan type. */
    private const string HEVC = 'hevc';

    /**
     * The HEVC videos with no scan type that this run read itself, each listed under Blocked, by
     * their on-disk key, so the closing line counts only the ones the run never read.
     *
     * @var array<string, true>
     */
    private array $readHevc = [];

    /** How many HEVC videos the run's closing note counted as not checked. */
    private int $uncheckedHevc = 0;

    public function __construct(
        Config                            $config,
        LoggerInterface                   $logger,
        ResultHandler                     $resultHandler,
        private readonly MediaInfoService $mediainfoService,
        private readonly TaskRunOptions   $taskRunOptions,
        private readonly LiveFileQuery    $liveFileQuery,
        private readonly ScopedLiveFiles  $scopedLiveFiles,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /**
     * The files with a video stream with a picture size, no cover image, whose stored scan type the run lists. It keeps
     * a file whose listed stream is not its main one, because the per-file check decides by the main
     * stream and the search only narrows.
     */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();
        $types = SqlFragment::inList('LOWER(' . LiveFileQuery::trimmed('mv.scan_type') . ')', $this->listedScanTypes(), $allocator);

        return $this->liveFileQuery->select(
            $this->liveFileQuery->hasTrack('mediainfo_video_tracks', 'mv', SqlFragment::merge(
                ' AND ',
                SqlFragment::raw('(mv.width > 0 OR mv.height > 0)'),
                $types,
                SqlFragment::raw('(' . VideoPictures::streamSql('mv') . ')'),
            )),
            $allocator,
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }

        $record = $mediainfoResult->getValue();
        if (self::holdsHevcWithNoScanType($record)) {
            $this->readHevc[PathNormalizer::onDiskKey($taskRunFile->getRealPath())] = true;
        }
        $video = VideoPictures::mainStream($record);
        if ($video === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_VIDEO));
        }
        $raw = trim((string) $video->scanType);
        $scanType = strtolower($raw);
        $progressiveOnly = self::PROGRESSIVE_ONLY_FORMATS[strtolower(trim((string) $video->format))] ?? null;
        if ($scanType === '' && $progressiveOnly !== null) {
            return ItemResult::unchanged(TaskSkip::of(self::PROGRESSIVE_FORMAT, format: $progressiveOnly));
        }
        if ($scanType === '') {
            return ItemResult::skipped(TaskSkip::of(self::NO_SCAN_TYPE));
        }
        if ($scanType === self::PROGRESSIVE) {
            return ItemResult::unchanged(TaskSkip::of(self::PROGRESSIVE_VIDEO));
        }
        if ($scanType === self::MIXED && !$this->includesMixed()) {
            return ItemResult::unchanged(TaskSkip::of(self::MIXED_LEFT_OUT));
        }
        if ($scanType !== self::MIXED && !isset(self::INTERLACED[$scanType])) {
            return ItemResult::skipped(TaskSkip::of(self::UNKNOWN_SCAN_TYPE, scanType: $raw));
        }

        $label = self::INTERLACED[$scanType] ?? 'Mixed';
        $fieldOrder = self::fieldOrder($video);
        $this->recordFileResult($taskRunFile, null, [
            self::RESULT_SCAN_TYPE  => $label,
            self::RESULT_FIELD_ORDER => $fieldOrder ?? '',
        ]);
        $report = FileReport::summary($scanType === self::MIXED
            ? 'MediaInfo reads the video as mixed, partly interlaced and partly progressive'
            : 'MediaInfo reads the video as interlaced')
            ->withDetail(FileReportDetail::tags('Scan type', TitleComparisonReport::tags([$label]), FileReportTagTone::Found));
        if ($fieldOrder !== null) {
            $report = $report->withDetail(FileReportDetail::tags('Field order', TitleComparisonReport::tags([$fieldOrder]), FileReportTagTone::Fact));
        }

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'The video is interlaced.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** A run starts with no HEVC video read, because one processor drains many runs. */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        $this->readHevc = [];
        $this->uncheckedHevc = 0;

        return parent::prepareDiscovery();
    }

    /**
     * How many HEVC videos with a picture in the run's folders the run did not read, and why, or ''
     * when it read every one, as a run that walks its folders does, or when it ran on named files,
     * each of which it read. The count reads the library as the run's own search does, with the
     * run's extensions and MediaInfo filter, and leaves out each HEVC video the run read itself,
     * which it listed under Blocked.
     */
    #[\Override]
    public function closingNote(): string
    {
        $read = $this->readHevc;
        $this->readHevc = [];
        $this->uncheckedHevc = 0;
        if ($this->runOptions->getFiles() !== [] && $this->runOptions->getDirectories() === [] && !$this->runOptions->isRunAll()) {
            return '';
        }
        $allocator = new SqlPlaceholderAllocator();
        $paths = $this->scopedLiveFiles->paths($this->liveFileQuery->hasTrack('mediainfo_video_tracks', 'mv', SqlFragment::merge(
            ' AND ',
            SqlFragment::raw('(mv.width > 0 OR mv.height > 0)'),
            SqlFragment::raw('LOWER(' . LiveFileQuery::trimmed('mv.format') . ") = '" . self::HEVC . "'"),
            SqlFragment::raw('COALESCE(' . LiveFileQuery::trimmed('mv.scan_type') . ", '') = ''"),
            SqlFragment::raw('(' . VideoPictures::streamSql('mv') . ')'),
        )), $allocator)->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return '';
        }
        $unchecked = 0;
        foreach ($paths->getValue() as $path) {
            if (!isset($read[PathNormalizer::onDiskKey(Cast::toString($path))])) {
                $unchecked++;
            }
        }
        $this->uncheckedHevc = $unchecked;
        if ($unchecked === 0) {
            return '';
        }

        return CountFormatter::withNoun($unchecked, 'HEVC video was', 'HEVC videos were')
            . ' not checked, because MediaInfo does not say whether an HEVC video is interlaced.';
    }

    /** Whether the record holds an HEVC picture stream that MediaInfo gave no scan type, as {@see closingNote()} reads the library. */
    private static function holdsHevcWithNoScanType(MediaInfoRecord $record): bool
    {
        foreach ($record->videoTracks as $track) {
            if ($track instanceof MediaInfoVideo && strtolower(trim((string) $track->format)) === self::HEVC && trim((string) $track->scanType) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the run's closing note counted HEVC videos it did not check, which makes the run one
     * that covered less than it was asked to, so it keeps its closing line where a person reads it.
     */
    #[\Override]
    public function leftScopeUnchecked(): bool
    {
        return $this->uncheckedHevc > 0;
    }

    /**
     * The scan types this run lists, lowercased as the search compares them.
     *
     * @return list<string>
     */
    private function listedScanTypes(): array
    {
        $types = array_keys(self::INTERLACED);
        if ($this->includesMixed()) {
            $types[] = self::MIXED;
        }

        return $types;
    }

    private function includesMixed(): bool
    {
        return Cast::toBool($this->taskRunOptions->get('include_mixed', self::DEFAULT_INCLUDE_MIXED), self::DEFAULT_INCLUDE_MIXED);
    }

    /** The order of the fields in words, or null when MediaInfo gave none or one the task does not know. */
    private static function fieldOrder(MediaInfoVideo $video): ?string
    {
        $order = strtolower(trim(Cast::toString($video->extra['ScanOrder'] ?? '')));

        return self::FIELD_ORDERS[$order] ?? null;
    }
}
