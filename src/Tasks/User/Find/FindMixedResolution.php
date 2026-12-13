<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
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

/** Finds seasons whose filenames name different resolutions. */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Different', 'related' => 'Majority'],
    key          : '5b39c7e4',
    label        : 'Find Mixed Resolution',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists seasons whose episode filenames contain different video resolutions.',
    icon         : 'fa-expand',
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
            'label'       => 'Ignore Unknown Resolutions',
            'description' => 'Files without a resolution in their names are excluded from the season comparison. When the option is off, a file without one counts as one more resolution, Unknown.',
        ],
    ],
    resultColumns: [
        ['key' => 'resolution', 'label' => 'Resolution', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'release_group', 'label' => 'Release Group', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'platform', 'label' => 'Platform', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'distinct_resolutions', 'label' => 'Distinct Resolutions', 'type' => 'text', 'scope' => 'group'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'volume.number'],
        ['result' => 'resolution'],
        ['result' => 'release_group'],
        ['result' => 'platform'],
        ['result' => 'distinct_resolutions'],
    ],
    mutatesFiles : false,
    reportUnit: ReportUnit::Season,
)]
class FindMixedResolution extends AbstractSeasonValueFinder
{
    #[SkipReason(when: 'The season holds one resolution, so no episode differs from the rest.')]
    private const string UNIFORM = "The season's episodes are all {resolution}";

    #[SkipReason(when: '*Ignore Unknown Resolutions* left a file with no resolution out of the comparison, and the names that give a resolution all give the same one.')]
    private const string KNOWN_UNIFORM = "The season's known resolutions are all {resolution}";

    #[SkipReason(when: 'No file name in the season gives a resolution, whether or not *Ignore Unknown Resolutions* is on, because the option leaves a file out only while another file gives one.')]
    private const string NO_RESOLUTION = "The season's episodes have no resolution in their filenames";

    #[SkipReason(when: 'The season is mixed and the file has its most common resolution.')]
    private const string MAJORITY = '{resolution}, the most common resolution in the season';

    #[SkipReason(when: '*Ignore Unknown Resolutions* is on and the file name gives no resolution, so the season is compared without the file, which is listed as *Skipped*.')]
    private const string IGNORED_UNKNOWN = 'No resolution in the filename, so Ignore Unknown Resolutions leaves the file out of the comparison';

    public function __construct(
        Config          $config,
        LoggerInterface $logger,
        ResultHandler   $resultHandler,
        private readonly ReleaseNames $releaseNames,
        EpisodeLabelResolver $episodeLabelResolver,
        DisplayUtils    $displayUtils,
        BatchLogPresenter $presenter,
        TaskRunOptions  $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler, $displayUtils, $presenter, $taskRunOptions, $episodeLabelResolver);
    }

    #[\Override]
    protected function readFileValue(TaskRunFile $file, array $episodeLabels, array $streamingPlatforms): Result
    {
        $filePath = $file->getRealPath();
        $filename = basename($filePath);

        $facts = $this->releaseNames->parse($filename, $streamingPlatforms);
        $releaseGroup = $facts['release_group'] ?? 'NULL';
        $episodeId = $this->episodeLabelResolver?->label($episodeLabels, $file, 'unknown') ?? 'unknown';
        $platform = $facts['streaming_service'] !== null ? strtoupper($facts['streaming_service']) : 'N/A';
        $resolution = $facts['resolution'] !== null ? $facts['resolution'] . 'p' : 'unknown';

        $file->setItemDataValue('releaseGroup', $releaseGroup);
        $file->setItemDataValue('episodeId', $episodeId);
        $file->setItemDataValue('platform', $platform);
        $file->setItemDataValue('resolution', $resolution);
        return Result::successWithString($resolution);
    }

    #[\Override]
    protected function unknownValue(): ?string
    {
        return 'unknown';
    }

    #[\Override]
    protected function groupColumn(): string
    {
        return 'distinct_resolutions';
    }

    #[\Override]
    protected function valueNouns(): string
    {
        return 'resolutions';
    }

    #[\Override]
    protected function matchedMessage(): string
    {
        return 'Different resolution.';
    }

    #[\Override]
    protected function fileResultValues(TaskRunFile $file): array
    {
        $resolution = Cast::toString($file->getItemDataValue('resolution'));
        $releaseGroup = Cast::toString($file->getItemDataValue('releaseGroup'));
        $platform = Cast::toString($file->getItemDataValue('platform'));
        return [
            'resolution'    => $resolution === 'unknown' ? 'Unknown' : (string) $resolution,
            'release_group' => $releaseGroup === 'NULL' ? 'Unknown' : (string) $releaseGroup,
            'platform'      => (string) $platform,
        ];
    }

    #[\Override]
    protected function fileLogLine(TaskRunFile $file): ?string
    {
        $resolution = Cast::toString($file->getItemDataValue('resolution'));
        $releaseGroup = Cast::toString($file->getItemDataValue('releaseGroup'));
        $platform = Cast::toString($file->getItemDataValue('platform'));
        $episodeId = Cast::toString($file->getItemDataValue('episodeId'));
        return 'Episode ' . $episodeId . ' has resolution ' . $resolution . ', release group ' . $releaseGroup . ', and platform ' . $platform . '.';
    }

    #[\Override]
    protected function uniformReason(TaskRunFile $file): TaskSkip
    {
        $value = $this->resolutionLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        $reason = match (true) {
            $value === 'Unknown' => TaskSkip::of(self::NO_RESOLUTION),
            $this->seasonLeftOutUnknown() => TaskSkip::of(self::KNOWN_UNIFORM, resolution: $value),
            default => TaskSkip::of(self::UNIFORM, resolution: $value),
        };
        return $this->withResolutionTags($reason, $value);
    }

    #[\Override]
    protected function unmatchedReason(TaskRunFile $file): TaskSkip
    {
        if (!$this->groupIsFlagged) {
            return $this->uniformReason($file);
        }
        $value = $this->resolutionLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        return $this->withResolutionTags(TaskSkip::of(self::MAJORITY, resolution: $value), $value);
    }

    /** Names the filename's resolution beside the season's distinct resolutions. */
    #[\Override]
    protected function matchReport(TaskRunFile $file): FileReport
    {
        $value = $this->resolutionLabel($file);
        $majority = $this->comparison?->majority;
        $report = FileReport::summary($majority === null
            ? $value . ', one of ' . CountFormatter::withNoun(count($this->valueLabels), 'resolution', 'resolutions') . ' in the season'
            : $value . ', unlike the most common resolution ' . ($majority === 'unknown' ? 'Unknown' : $majority) . ' in the season');
        foreach ($this->resolutionDetails($value, FileReportTagTone::Found) as $detail) {
            $report = $report->withDetail($detail);
        }
        return $report;
    }

    private function resolutionLabel(TaskRunFile $file): string
    {
        $raw = Cast::toString($file->getItemDataValue('resolution'));
        return $raw === 'unknown' ? 'Unknown' : $raw;
    }

    private function withResolutionTags(TaskSkip $reason, string $value): TaskSkip
    {
        foreach ($this->resolutionDetails($value, FileReportTagTone::Fact) as $detail) {
            $reason = $reason->withDetail($detail);
        }
        return $reason;
    }

    /** @return list<FileReportDetail> */
    private function resolutionDetails(string $value, FileReportTagTone $tone): array
    {
        return [
            FileReportDetail::tags('Resolution', TitleComparisonReport::tags([$value]), $tone),
            FileReportDetail::tags('Season resolutions', TitleComparisonReport::tags($this->valueLabels), FileReportTagTone::Fact),
        ];
    }
}
