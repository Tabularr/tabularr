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
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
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
use App\Tasks\Logging\BatchLogPresenter;

/** Finds seasons whose audio tracks have different language layouts. */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Different', 'related' => 'Majority'],
    key          : 'e6079b05',
    label        : 'Find Mixed Audio Language',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists seasons whose episodes have different audio language layouts.',
    icon         : 'fa-comments',
    category     : 'find',
    defaults     : [
        'check_file_use'     => false,
        'skip_processed'     => false,
        'include_extensions'       => ['@video'],
        'write_log_file'            => false,
        'exclude_paths'      => SpecialsPathFilter::EXCLUDE_PATHS,
        'default_track_only' => self::DEFAULT_DEFAULT_TRACK_ONLY,
    ],
    optionsSchema: [
        [
            'key'         => 'default_track_only',
            'type'        => 'checkbox',
            'label'       => 'Compare Default Track Only',
            'description' => 'Episodes are compared on the language of their default audio track, so an extra dub on some episodes is not a mismatch. When this is off, the whole list of audio languages is compared.',
        ],
    ],
    resultColumns: [
        ['key' => 'language_layout', 'label' => 'Language Layout', 'type' => 'text', 'scope' => 'file'],
        ['key' => 'audio_track_count', 'label' => 'Audio Tracks', 'type' => 'integer', 'scope' => 'file'],
        ['key' => 'distinct_layouts', 'label' => 'Distinct Layouts', 'type' => 'text', 'scope' => 'group'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'volume.number'],
        ['result' => 'language_layout'],
        ['result' => 'audio_track_count'],
        ['result' => 'distinct_layouts'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored media information, or one changed since it was read' => [ExternalTool::MediaInfo],
        'A file MediaInfo reads no tracks from' => [ExternalTool::Ffprobe],
    ],
    reportUnit: ReportUnit::Season,
)]
class FindMixedAudioLanguage extends AbstractSeasonValueFinder
{
    #[SkipReason(when: 'Every episode of the season has the same audio language layout.')]
    private const string UNIFORM = "The season's episodes share one audio layout";

    #[SkipReason(when: 'No episode of the season has an audio track.')]
    private const string NO_AUDIO = "The season's episodes have no audio track";

    #[SkipReason(when: 'The season is mixed and the file has its most common layout.')]
    private const string MAJORITY = 'The most common audio layout in the season';

    public const bool DEFAULT_DEFAULT_TRACK_ONLY = false;

    public function __construct(
        Config            $config,
        LoggerInterface   $logger,
        ResultHandler     $resultHandler,
        private readonly MediaInfoService  $mediainfoService,
        DisplayUtils      $displayUtils,
        BatchLogPresenter $presenter,
        private readonly LanguageUtils $languageUtils,
        TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler, $displayUtils, $presenter, $taskRunOptions);
    }

    /** Normalizes known language tags and preserves unrecognized tags in uppercase. */
    private function trackLanguage(?string $language): string
    {
        $normalized = $this->languageUtils->normalizeToIso2($language);
        if ($normalized !== null) {
            return $normalized;
        }

        $raw = strtoupper(trim($language ?? ''));

        return $raw === '' ? 'UND' : $raw;
    }

    /**
     * Selects the default track, falling back to the first.
     * @param list<array{language: string, default: string}> $audioTracks
     * @return list<string>
     */
    private static function defaultTrackLanguage(array $audioTracks): array
    {
        foreach ($audioTracks as $track) {
            if ($track['default'] === 'Yes') {
                return [$track['language']];
            }
        }
        return $audioTracks === [] ? [] : [$audioTracks[0]['language']];
    }

    #[\Override]
    protected function readFileValue(TaskRunFile $file, array $episodeLabels, array $streamingPlatforms): Result
    {
        $defaultTrackOnly = Cast::toBool(
            $this->taskRunOptions->get('default_track_only', self::DEFAULT_DEFAULT_TRACK_ONLY),
            self::DEFAULT_DEFAULT_TRACK_ONLY,
        );
        $file->setItemDataValue('mediaInfoFailure', null);
        $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($file)
            ->log($this->resultHandler, __METHOD__);
        if ($mediainfoResult->isFailure()) {
            $file->setItemDataValue('mediaInfoFailure', $mediainfoResult);
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($mediainfoResult);
        }

        $audioTracks = [];
        $trackCount = 0;

        foreach ($mediainfoResult->getValue()->audioTracks as $track) {
            $trackCount++;
            $audioTracks[] = [
                'track'    => $trackCount,
                'language' => $this->trackLanguage($track->language),
                'title'    => $track->title ?? 'N/A',
                'codec'    => $track->format ?? 'Unknown',
                'force'    => $track->forced === true ? 'Yes' : 'No',
                'default'  => $track->default === true ? 'Yes' : 'No',
            ];
        }

        $languageLayout = $defaultTrackOnly
            ? self::defaultTrackLanguage($audioTracks)
            : array_column($audioTracks, 'language');
        $file->setItemDataValue('languageLayout', $languageLayout);
        $file->setItemDataValue('audioTrackCount', count($audioTracks));
        $file->setItemDataValue('audioTracks', $audioTracks);
        return Result::successWithString(implode('|', $languageLayout));
    }

    #[\Override]
    protected function unknownValue(): ?string
    {
        return null;
    }

    #[\Override]
    protected function groupColumn(): string
    {
        return 'distinct_layouts';
    }

    #[\Override]
    protected function valueNouns(): string
    {
        return 'audio layouts';
    }

    #[\Override]
    protected function matchedMessage(): string
    {
        return 'Different audio layout.';
    }

    #[\Override]
    protected function valueLabel(string $value, TaskRunFile $file): string
    {
        /** @var list<string> $layout */
        $layout = $file->getItemDataValue('languageLayout') ?? [];
        return TitleComparisonReport::layout($this->languageUtils, $layout);
    }

    /** One layout's languages by name in track order, such as "English, Japanese", in both columns. */
    #[\Override]
    protected function groupValueLabel(string $value): string
    {
        if ($value === '') {
            return 'No audio';
        }

        return implode(', ', array_map(
            fn(string $code): string => $this->languageUtils->displayName($code) ?: 'Undetermined',
            explode('|', $value),
        ));
    }

    /** A semicolon, because each layout's names are already separated by commas. */
    #[\Override]
    protected function groupValueSeparator(): string
    {
        return '; ';
    }

    #[\Override]
    protected function markMixedBatch(BatchContext $batch): void
    {
        $batch->setBatchDataValue('hasMixedLayouts', true);
    }

    #[\Override]
    protected function itemFailure(TaskRunFile $file): ?Result
    {
        $failure = $file->getItemDataValue('mediaInfoFailure');
        if ($failure instanceof Result && $failure->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($failure);
        }
        return null;
    }

    #[\Override]
    protected function fileResultValues(TaskRunFile $file): array
    {
        /** @var list<string>|null $layout */
        $layout = $file->getItemDataValue('languageLayout');
        return [
            'language_layout' => $this->groupValueLabel(implode('|', $layout ?? [])),
            'audio_track_count' => Cast::toInt($file->getItemDataValue('audioTrackCount')),
        ];
    }

    #[\Override]
    protected function fileLogLine(TaskRunFile $file): ?string
    {
        if ($this->getCurrentBatchContext()->getBatchDataValue('hasMixedLayouts') !== true) {
            return null;
        }
        /** @var list<string>|null $layout */
        $layout = $file->getItemDataValue('languageLayout');
        return 'The file has audio languages ' . implode(', ', $layout ?? []) . '.';
    }

    #[\Override]
    protected function fileLogDetails(TaskRunFile $file): array
    {
        /** @var list<array{track: int, language: string, codec: string, default: string, force: string, title: string}> $audioTracks */
        $audioTracks = $file->getItemDataValue('audioTracks') ?? [];
        $lines = [];
        foreach ($audioTracks as $audioTrack) {
            $lines[] = str_pad('Track ' . $audioTrack['track'] . ':', 10)
                . $this->displayUtils->color("dark gray")
                . str_pad('Language: ' . $audioTrack['language'], 25)
                . str_pad('Codec: ' . $audioTrack['codec'], 20)
                . str_pad('Default: ' . $audioTrack['default'], 15)
                . str_pad('Forced: ' . $audioTrack['force'], 15)
                . 'Title: ' . $audioTrack['title']
                . $this->displayUtils->colorReset();
        }
        return $lines;
    }

    #[\Override]
    protected function uniformReason(TaskRunFile $file): TaskSkip
    {
        $reason = $this->layoutOf($file) === [] ? TaskSkip::of(self::NO_AUDIO) : TaskSkip::of(self::UNIFORM);
        return $this->withTags($reason, $file);
    }

    #[\Override]
    protected function unmatchedReason(TaskRunFile $file): TaskSkip
    {
        if (!$this->groupIsFlagged) {
            return $this->uniformReason($file);
        }
        return $this->withTags(TaskSkip::of(self::MAJORITY), $file);
    }

    /**
     * Says how the file's layout stands in its season, and shows the layouts as data under it:
     * the file's own layout as a row of chips, one for each audio track in its order, and each
     * layout of the season as a row of its own, so "English | English | English" reads as three
     * tracks rather than as a sentence.
     */
    #[\Override]
    protected function matchReport(TaskRunFile $file): FileReport
    {
        $report = FileReport::summary($this->majorityValue() === null
            ? 'One of ' . CountFormatter::withNoun(count($this->seasonValues()), 'audio layout', 'audio layouts') . ' in the season, which has no most common one'
            : 'Unlike the most common audio layout in the season');
        foreach ($this->details($file, FileReportTagTone::Found) as $detail) {
            $report = $report->withDetail($detail);
        }
        return $report;
    }

    /**
     * The file's ordered track languages.
     *
     * @return list<string>
     */
    private function layoutOf(TaskRunFile $file): array
    {
        /** @var list<string> $layout */
        $layout = $file->getItemDataValue('languageLayout') ?? [];
        return $layout;
    }

    private function withTags(TaskSkip $reason, TaskRunFile $file): TaskSkip
    {
        foreach ($this->details($file, FileReportTagTone::Fact) as $detail) {
            $reason = $reason->withDetail($detail);
        }
        return $reason;
    }

    /**
     * The file's layout and the season's layouts, each a row with one chip for each audio
     * track. Only the first season row carries the label, and the rows under it line up with
     * it in the task monitor.
     *
     * @return list<FileReportDetail>
     */
    private function details(TaskRunFile $file, FileReportTagTone $tone): array
    {
        $details = [FileReportDetail::tags('Audio', $this->layoutChips($this->layoutOf($file)), $tone)];
        foreach ($this->seasonValues() as $index => $value) {
            $details[] = FileReportDetail::tags(
                $index === 0 ? 'Season layouts' : '',
                $this->layoutChips($value === '' ? [] : explode('|', $value)),
                FileReportTagTone::Fact,
            );
        }
        return $details;
    }

    /**
     * One chip for each track of a layout, named by its language, or one "No audio" chip.
     *
     * @param list<string> $codes
     * @return list<array{text: string}>
     */
    private function layoutChips(array $codes): array
    {
        if ($codes === []) {
            return [['text' => 'No audio']];
        }
        return array_map(fn(string $code): array => ['text' => $this->languageUtils->displayName($code) ?: 'Undetermined'], $codes);
    }
}
