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

/** Finds seasons whose filenames name different release groups. */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Different', 'related' => 'Majority'],
    key          : '7d7227cb',
    label        : 'Find Mixed Release Groups',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists seasons whose episode filenames name different release groups.',
    icon         : 'fa-layer-group',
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
            'label'       => 'Ignore Unknown Release Groups',
            'description' => 'Files without a release group in their names are excluded from the season comparison. When the option is off, a file without one counts as one more release group, Unknown.',
        ],
    ],
    resultColumns: [
        ['key' => 'release_group', 'label' => 'Release Group', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'platform', 'label' => 'Platform', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'distinct_release_groups', 'label' => 'Distinct Release Groups', 'type' => 'text', 'scope' => 'group'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'volume.number'],
        ['result' => 'release_group'],
        ['result' => 'platform'],
        ['result' => 'distinct_release_groups'],
    ],
    mutatesFiles : false,
    reportUnit: ReportUnit::Season,
)]
class FindMixedReleaseGroups extends AbstractSeasonValueFinder
{
    #[SkipReason(when: 'The season holds one release group, so no episode differs from the rest.')]
    private const string UNIFORM = "The season's episodes are all from {group}";

    #[SkipReason(when: '*Ignore Unknown Release Groups* left a file with no release group out of the comparison, and the names that give a release group all give the same one.')]
    private const string KNOWN_UNIFORM = "The season's known release groups are all {group}";

    #[SkipReason(when: 'No file name in the season gives a release group, whether or not *Ignore Unknown Release Groups* is on, because the option leaves a file out only while another file gives one.')]
    private const string NO_VALUE = "The season's episodes have no release group in their filenames";

    #[SkipReason(when: 'The season is mixed and the file has its most common release group.')]
    private const string MAJORITY = '{group}, the most common release group in the season';

    #[SkipReason(when: '*Ignore Unknown Release Groups* is on and the file name gives no release group, so the season is compared without the file, which is listed as *Skipped*.')]
    private const string IGNORED_UNKNOWN = 'No release group in the filename, so Ignore Unknown Release Groups leaves the file out of the comparison';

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
        $episodeId = $this->episodeLabelResolver?->label($episodeLabels, $file, 'NULL') ?? 'NULL';
        $platform = $facts['streaming_service'] !== null ? strtoupper($facts['streaming_service']) : 'N/A';

        $file->setItemDataValue('releaseGroup', $releaseGroup);
        $file->setItemDataValue('episodeId', $episodeId);
        $file->setItemDataValue('platform', $platform);
        return Result::successWithString($releaseGroup);
    }

    #[\Override]
    protected function unknownValue(): ?string
    {
        return 'NULL';
    }

    #[\Override]
    protected function groupColumn(): string
    {
        return 'distinct_release_groups';
    }

    #[\Override]
    protected function valueNouns(): string
    {
        return 'release groups';
    }

    #[\Override]
    protected function matchedMessage(): string
    {
        return 'Different release group.';
    }

    #[\Override]
    protected function fileResultValues(TaskRunFile $file): array
    {
        $displayGroup = Cast::toString($file->getItemDataValue('releaseGroup'));
        $displayPlatform = Cast::toString($file->getItemDataValue('platform'));
        return [
            'release_group' => $displayGroup === 'NULL' ? 'Unknown' : $displayGroup,
            'platform'      => $displayPlatform,
        ];
    }

    #[\Override]
    protected function fileLogLine(TaskRunFile $file): ?string
    {
        $displayGroup = Cast::toString($file->getItemDataValue('releaseGroup'));
        $displayPlatform = Cast::toString($file->getItemDataValue('platform'));
        $episodeId = Cast::toString($file->getItemDataValue('episodeId'));
        return 'Release group ' . $displayGroup . ' on platform ' . $displayPlatform . ' belongs to episode ' . $episodeId . '.';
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

    /** Names the season's one release group, or says the filename names none. */
    #[\Override]
    protected function uniformReason(TaskRunFile $file): TaskSkip
    {
        $value = $this->releaseGroupLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        $reason = match (true) {
            $value === 'Unknown' => TaskSkip::of(self::NO_VALUE),
            $this->seasonLeftOutUnknown() => TaskSkip::of(self::KNOWN_UNIFORM, group: $value),
            default => TaskSkip::of(self::UNIFORM, group: $value),
        };
        return $this->withTags($reason, $value);
    }

    #[\Override]
    protected function unmatchedReason(TaskRunFile $file): TaskSkip
    {
        if (!$this->groupIsFlagged) {
            return $this->uniformReason($file);
        }
        $value = $this->releaseGroupLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        return $this->withTags(TaskSkip::of(self::MAJORITY, group: $value), $value);
    }

    /** Names the parsed value beside the season's distinct values. */
    #[\Override]
    protected function matchReport(TaskRunFile $file): FileReport
    {
        $value = $this->releaseGroupLabel($file);
        $majority = $this->comparison?->majority;
        $report = FileReport::summary($majority === null
            ? 'Release group ' . $value . ', one of ' . CountFormatter::withNoun(count($this->valueLabels), 'release group', 'release groups') . ' in the season'
            : $value . ', unlike the most common release group ' . ($majority === 'NULL' ? 'Unknown' : $majority) . ' in the season');
        foreach ($this->details($value, FileReportTagTone::Found) as $detail) {
            $report = $report->withDetail($detail);
        }
        return $report;
    }

    private function releaseGroupLabel(TaskRunFile $file): string
    {
        $raw = Cast::toString($file->getItemDataValue('releaseGroup'));
        return $raw === 'NULL' ? 'Unknown' : $raw;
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
            FileReportDetail::tags('Release group', TitleComparisonReport::tags([$value]), $tone),
            FileReportDetail::tags('Season release groups', TitleComparisonReport::tags($this->valueLabels), FileReportTagTone::Fact),
        ];
    }
}
