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
use App\Core\ValueCatalog;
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

/**
 * Finds seasons whose file names name different streaming platforms, such as a season whose
 * episodes came partly from Netflix and partly from Prime Video. A name that gives no platform,
 * as a Blu-ray rip's does, is left out of the comparison unless the run counts it as Unknown.
 */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Different', 'related' => 'Majority'],
    key          : 'c3c0d7e8',
    label        : 'Find Mixed Streaming Platforms',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists seasons whose episode filenames name different streaming platforms.',
    icon         : 'fa-satellite',
    category     : 'find',
    defaults     : [
        'check_file_use'      => false,
        'skip_processed'      => false,
        'include_extensions'  => ['@video'],
        'write_log_file'      => false,
        'streaming_platforms' => [],
        'exclude_paths'       => SpecialsPathFilter::EXCLUDE_PATHS,
        'ignore_unknown'      => self::DEFAULT_IGNORE_UNKNOWN_PLATFORMS,
    ],
    optionsSchema: [
        [
            'key'         => 'streaming_platforms',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::StreamingService,
            'label'       => 'Streaming Platforms',
            'description' => 'Only these platforms are read from the file names, and a file from another platform counts as Unknown. Leave blank to read every platform Tabularr knows.',
        ],
        [
            'key'         => 'ignore_unknown',
            'type'        => 'checkbox',
            'label'       => 'Ignore Unknown Streaming Platforms',
            'description' => 'Files without a streaming platform in their names, such as Blu-ray rips, are left out of the season comparison. When the option is off, a file without one counts as one more platform, Unknown.',
        ],
    ],
    resultColumns: [
        ['key' => 'platform', 'label' => 'Platform', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'release_group', 'label' => 'Release Group', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'distinct_platforms', 'label' => 'Distinct Platforms', 'type' => 'text', 'scope' => 'group'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'volume.number'],
        ['result' => 'platform'],
        ['result' => 'release_group'],
        ['result' => 'distinct_platforms'],
    ],
    mutatesFiles : false,
    reportUnit: ReportUnit::Season,
)]
class FindMixedStreamingPlatforms extends AbstractSeasonValueFinder
{
    /**
     * A name without a platform is most often a disc rip, which comes from no platform at all, so
     * the comparison leaves such files out unless the run asks for them.
     */
    public const bool DEFAULT_IGNORE_UNKNOWN_PLATFORMS = true;

    #[SkipReason(when: 'The season holds one streaming platform, so no episode differs from the rest.')]
    private const string UNIFORM = "The season's episodes are all from {platform}";

    #[SkipReason(when: '*Ignore Unknown Streaming Platforms* left a file with no streaming platform out of the comparison, and the names that give a platform all give the same one.')]
    private const string KNOWN_UNIFORM = "The season's known streaming platforms are all {platform}";

    #[SkipReason(when: 'No file name in the season gives a streaming platform, whether or not *Ignore Unknown Streaming Platforms* is on, because the option leaves a file out only while another file gives one.')]
    private const string NO_VALUE = "The season's episodes have no streaming platform in their filenames";

    #[SkipReason(when: 'The season is mixed and the file has its most common streaming platform.')]
    private const string MAJORITY = '{platform}, the most common streaming platform in the season';

    #[SkipReason(when: '*Ignore Unknown Streaming Platforms* is on and the file name gives no platform, so the season is compared without the file, which is listed as *Skipped*.')]
    private const string IGNORED_UNKNOWN = 'No streaming platform in the filename, so Ignore Unknown Streaming Platforms leaves the file out of the comparison';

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

    /** The platforms the run lists, or every platform Tabularr knows when it lists none. */
    #[\Override]
    protected function streamingPlatforms(): array
    {
        $listed = $this->taskRunOptions->getStringList('streaming_platforms', []);

        return $listed === [] ? ReleaseNames::DEFAULT_STREAMING_PLATFORMS : $listed;
    }

    #[\Override]
    protected function ignoresUnknown(): bool
    {
        return Cast::toBool(
            $this->taskRunOptions->get('ignore_unknown', self::DEFAULT_IGNORE_UNKNOWN_PLATFORMS),
            self::DEFAULT_IGNORE_UNKNOWN_PLATFORMS,
        );
    }

    #[\Override]
    protected function readFileValue(TaskRunFile $file, array $episodeLabels, array $streamingPlatforms): Result
    {
        $facts = $this->releaseNames->parse(basename($file->getRealPath()), $streamingPlatforms);
        $platform = $facts['streaming_service'] !== null ? strtoupper($facts['streaming_service']) : 'NULL';

        $file->setItemDataValue('platform', $platform);
        $file->setItemDataValue('releaseGroup', $facts['release_group'] ?? 'Unknown');
        $file->setItemDataValue('episodeId', $this->episodeLabelResolver?->label($episodeLabels, $file, 'NULL') ?? 'NULL');
        return Result::successWithString($platform);
    }

    #[\Override]
    protected function unknownValue(): ?string
    {
        return 'NULL';
    }

    #[\Override]
    protected function groupColumn(): string
    {
        return 'distinct_platforms';
    }

    #[\Override]
    protected function valueNouns(): string
    {
        return 'streaming platforms';
    }

    #[\Override]
    protected function matchedMessage(): string
    {
        return 'Different streaming platform.';
    }

    #[\Override]
    protected function fileResultValues(TaskRunFile $file): array
    {
        return [
            'platform'      => $this->platformLabel($file),
            'release_group' => Cast::toString($file->getItemDataValue('releaseGroup')),
        ];
    }

    #[\Override]
    protected function fileLogLine(TaskRunFile $file): ?string
    {
        return 'Streaming platform ' . $this->platformLabel($file) . ' belongs to episode ' . Cast::toString($file->getItemDataValue('episodeId')) . '.';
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

    /** Names the season's one platform, or says the file names give none. */
    #[\Override]
    protected function uniformReason(TaskRunFile $file): TaskSkip
    {
        $value = $this->platformLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        $reason = match (true) {
            $value === 'Unknown'    => TaskSkip::of(self::NO_VALUE),
            $this->seasonLeftOutUnknown() => TaskSkip::of(self::KNOWN_UNIFORM, platform: $value),
            default                 => TaskSkip::of(self::UNIFORM, platform: $value),
        };
        return $this->withTags($reason, $value);
    }

    #[\Override]
    protected function unmatchedReason(TaskRunFile $file): TaskSkip
    {
        if (!$this->groupIsFlagged) {
            return $this->uniformReason($file);
        }
        $value = $this->platformLabel($file);
        if ($this->leftOutAsUnknown($file)) {
            return TaskSkip::of(self::IGNORED_UNKNOWN);
        }
        return $this->withTags(TaskSkip::of(self::MAJORITY, platform: $value), $value);
    }

    /** Names the file's platform beside the season's distinct platforms. */
    #[\Override]
    protected function matchReport(TaskRunFile $file): FileReport
    {
        $value = $this->platformLabel($file);
        $majority = $this->comparison?->majority;
        $report = FileReport::summary($majority === null
            ? 'Streaming platform ' . $value . ', one of ' . CountFormatter::withNoun(count($this->valueLabels), 'streaming platform', 'streaming platforms') . ' in the season'
            : $value . ', unlike the most common streaming platform ' . ($majority === 'NULL' ? 'Unknown' : $majority) . ' in the season');
        foreach ($this->details($value, FileReportTagTone::Found) as $detail) {
            $report = $report->withDetail($detail);
        }
        return $report;
    }

    private function platformLabel(TaskRunFile $file): string
    {
        $raw = Cast::toString($file->getItemDataValue('platform'));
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
            FileReportDetail::tags('Streaming platform', TitleComparisonReport::tags([$value]), $tone),
            FileReportDetail::tags('Season streaming platforms', TitleComparisonReport::tags($this->valueLabels), FileReportTagTone::Fact),
        ];
    }
}
