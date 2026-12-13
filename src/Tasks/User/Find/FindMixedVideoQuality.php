<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Logging\BatchLogPresenter;

/** Finds seasons whose filenames name different quality profiles. */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Different', 'related' => 'Majority'],
    key          : '4ae5171c',
    label        : 'Find Mixed Video Quality',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists seasons whose episode filenames name different video qualities.',
    icon         : 'fa-photo-film',
    category     : 'find',
    defaults     : [
        'check_file_use' => false,
        'skip_processed' => false,
        'include_extensions'   => ['@video'],
        'write_log_file'        => false,
        'exclude_paths'  => SpecialsPathFilter::EXCLUDE_PATHS,
        'ignore_unknown' => self::DEFAULT_IGNORE_UNKNOWN,
    ],
    optionsSchema: [
        [
            'key'         => 'ignore_unknown',
            'type'        => 'checkbox',
            'label'       => 'Ignore Unknown Quality',
            'description' => 'Files without a quality in their names are excluded from the season comparison. When the option is off, a file without one counts as one more quality, Unknown.',
        ],
    ],
    resultColumns: [
        ['key' => 'quality', 'label' => 'Quality', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'release_group', 'label' => 'Release Group', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'platform', 'label' => 'Platform', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'distinct_qualities', 'label' => 'Distinct Qualities', 'type' => 'text', 'scope' => 'group'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'volume.number'],
        ['result' => 'quality'],
        ['result' => 'release_group'],
        ['result' => 'platform'],
        ['result' => 'distinct_qualities'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
    reportUnit: ReportUnit::Season,
)]
class FindMixedVideoQuality extends AbstractSeasonValueFinder
{
    #[SkipReason(when: 'The season holds one quality, so no episode differs from the rest.')]
    private const string UNIFORM = "The season's episodes are all {quality}";

    #[SkipReason(when: '*Ignore Unknown Quality* left a file with no quality out of the comparison, and the names that give a quality all give the same one.')]
    private const string KNOWN_UNIFORM = "The season's known qualities are all {quality}";

    #[SkipReason(when: 'No file name in the season gives a quality, whether or not *Ignore Unknown Quality* is on, because the option leaves a file out only while another file gives one.')]
    private const string NO_VALUE = "The season's episodes have no quality in their filenames";

    #[SkipReason(when: 'The season is mixed and the file has its most common quality.')]
    private const string MAJORITY = '{quality}, the most common quality in the season';

    #[SkipReason(when: '*Ignore Unknown Quality* is on and the file name gives no quality, so the season is compared without the file, which is listed as *Skipped*.')]
    private const string IGNORED_UNKNOWN = 'No quality in the filename, so Ignore Unknown Quality leaves the file out of the comparison';

    #[SkipReason(when: 'The file name gives a source and no resolution, such as a bare `WEB-DL`, and the media information gives no picture size either, so the season is compared without the file.', blocked: true)]
    private const string NO_RESOLUTION = '{source} with no resolution in the filename or the media information';

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
        private readonly ReleaseNames $releaseNames,
        EpisodeLabelResolver $episodeLabelResolver,
        DisplayUtils    $displayUtils,
        BatchLogPresenter $presenter,
        TaskRunOptions  $taskRunOptions,
        private readonly MediaInfoService $mediainfoService,
    ) {
        parent::__construct($config, $logger, $resultHandler, $displayUtils, $presenter, $taskRunOptions, $episodeLabelResolver);
    }

    #[\Override]
    protected function readFileValue(TaskRunFile $file, array $episodeLabels, array $streamingPlatforms): Result
    {
        $filePath = $file->getRealPath();

        $filename = basename($filePath);

        $facts = $this->releaseNames->parse($filename, $streamingPlatforms);
        $file->setItemDataValue('resolutionFromPicture', false);
        $file->setItemDataValue('sourceWithoutResolution', null);
        if ($facts['quality_name'] !== null && $facts['resolution'] === null) {
            [$width, $height] = $this->pictureSize($file);
            if ($width === null && $height === null) {
                $file->setItemDataValue('sourceWithoutResolution', $facts['quality_name']);
            } else {
                $facts = $this->releaseNames->parse($filename, $streamingPlatforms, $width, $height);
                $file->setItemDataValue('resolutionFromPicture', true);
            }
        }
        $releaseGroup = $facts['release_group'] ?? 'NULL';
        $episodeId = $this->episodeLabelResolver?->label($episodeLabels, $file, 'NULL') ?? 'NULL';
        $platform = $facts['streaming_service'] !== null ? strtoupper($facts['streaming_service']) : 'N/A';
        $quality = $facts['quality_name'] ?? 'unknown';

        $file->setItemDataValue('releaseGroup', $releaseGroup);
        $file->setItemDataValue('episodeId', $episodeId);
        $file->setItemDataValue('platform', $platform);
        $file->setItemDataValue('quality', $quality);
        return Result::successWithString($quality);
    }

    #[\Override]
    protected function unknownValue(): ?string
    {
        return 'unknown';
    }

    /** A source with no resolution anywhere names no quality the season can be compared on. */
    #[\Override]
    protected function itemLeftOut(TaskRunFile $file): ?TaskSkip
    {
        $source = $file->getItemDataValue('sourceWithoutResolution');

        return is_string($source) ? TaskSkip::of(self::NO_RESOLUTION, source: $source) : null;
    }

    /**
     * The width and height of the file's first video track, each null when the media
     * information cannot be read or does not give it.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function pictureSize(TaskRunFile $file): array
    {
        $mediainfo = $this->mediainfoService->getMediaInfoWithInMemoryFallback($file)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfo->isFailure()) {
            return [null, null];
        }
        $video = $mediainfo->getValue()->videoTracks[0] ?? null;

        return [$video?->width, $video?->height];
    }

    #[\Override]
    protected function groupColumn(): string
    {
        return 'distinct_qualities';
    }

    #[\Override]
    protected function valueNouns(): string
    {
        return 'qualities';
    }

    #[\Override]
    protected function matchedMessage(): string
    {
        return 'Different quality.';
    }

    #[\Override]
    protected function fileResultValues(TaskRunFile $file): array
    {
        $quality = Cast::toString($file->getItemDataValue('quality'));
        $releaseGroup = Cast::toString($file->getItemDataValue('releaseGroup'));
        $platform = Cast::toString($file->getItemDataValue('platform'));
        return [
            'quality'       => $quality === 'unknown' ? 'Unknown' : $quality,
            'release_group' => $releaseGroup === 'NULL' ? 'Unknown' : $releaseGroup,
            'platform'      => $platform,
        ];
    }

    #[\Override]
    protected function fileLogLine(TaskRunFile $file): ?string
    {
        $quality = Cast::toString($file->getItemDataValue('quality'));
        $releaseGroup = Cast::toString($file->getItemDataValue('releaseGroup'));
        $platform = Cast::toString($file->getItemDataValue('platform'));
        $episodeId = Cast::toString($file->getItemDataValue('episodeId'));
        $fromPicture = $file->getItemDataValue('resolutionFromPicture') === true ? ', its resolution from the picture size,' : '';
        return 'Release group ' . $releaseGroup . ' on platform ' . $platform . ' has quality ' . $quality . $fromPicture . ' for episode ' . $episodeId . '.';
    }

    #[\Override]
    protected function fileRowsFollowLog(): bool
    {
        return true;
    }

    #[\Override]
    protected function recordsUniformFileRows(): bool
    {
        return true;
    }

    /** Names the season's one quality, or says the filename names none. */
    #[\Override]
    protected function uniformReason(TaskRunFile $file): TaskSkip
    {
        $value = $this->qualityLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        $reason = match (true) {
            $value === 'Unknown' => TaskSkip::of(self::NO_VALUE),
            $this->seasonLeftOutUnknown() => TaskSkip::of(self::KNOWN_UNIFORM, quality: $value),
            default => TaskSkip::of(self::UNIFORM, quality: $value),
        };
        return $this->withTags($reason, $value);
    }

    #[\Override]
    protected function unmatchedReason(TaskRunFile $file): TaskSkip
    {
        if (!$this->groupIsFlagged) {
            return $this->uniformReason($file);
        }
        $value = $this->qualityLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        return $this->withTags(TaskSkip::of(self::MAJORITY, quality: $value), $value);
    }

    /** Names the parsed value beside the season's distinct values. */
    #[\Override]
    protected function matchReport(TaskRunFile $file): FileReport
    {
        $value = $this->qualityLabel($file);
        $majority = $this->comparison?->majority;
        $report = FileReport::summary($majority === null
            ? $value . ', one of ' . CountFormatter::withNoun(count($this->valueLabels), 'quality', 'qualities') . ' in the season'
            : $value . ', unlike the most common quality ' . ($majority === 'unknown' ? 'Unknown' : $majority) . ' in the season');
        foreach ($this->details($value, FileReportTagTone::Found) as $detail) {
            $report = $report->withDetail($detail);
        }
        return $report;
    }

    private function qualityLabel(TaskRunFile $file): string
    {
        $raw = Cast::toString($file->getItemDataValue('quality'));
        return $raw === 'unknown' ? 'Unknown' : $raw;
    }

    private function withTags(TaskSkip $reason, string $value): TaskSkip
    {
        foreach ($this->details($value, FileReportTagTone::Fact) as $detail) {
            $reason = $reason->withDetail($detail);
        }
        return $reason;
    }

    /** @return list<FileReportDetail> */
    private function details(string $value, FileReportTagTone $tone): array
    {
        return [
            FileReportDetail::tags('Quality', TitleComparisonReport::tags([$value]), $tone),
            FileReportDetail::tags('Season qualities', TitleComparisonReport::tags($this->valueLabels), FileReportTagTone::Fact),
        ];
    }
}
