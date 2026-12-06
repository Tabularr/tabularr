<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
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

/** @return Result<null> */
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    resultWords  : ['match' => 'Offset', 'not_match' => 'No offset', 'none' => 'No offsets', 'noun' => 'offset', 'nouns' => 'offsets'],
    key          : '3fbf06e9',
    label        : 'Find Audio Start Offsets',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists files with an audio track that starts at or after the configured offset.',
    icon         : 'fa-hourglass-start',
    category     : 'find',
    defaults     : [
        'check_file_use'   => false,
        'skip_processed'   => false,
        'include_extensions'     => ['@video'],
        'write_log_file'          => false,
        'min_timestamp_ms' => self::DEFAULT_MIN_TIMESTAMP_MS,
    ],
    optionsSchema: [
        [
            'key'         => 'min_timestamp_ms',
            'type'        => 'number',
            'label'       => 'Minimum Start Offset',
            'description' => 'An audio track is flagged when it starts at or after this offset. 0 flags any non-zero start.',
            'min'         => 0,
            'unit'        => 'ms',
        ],
    ],
    resultLayout: [
        ['column' => 'audio.delay'],
        ['column' => 'audio.format'],
    ],
    mutatesFiles : false,
    toolsFor: [
        'A file with no stored mkvmerge reading, or one changed since it was read' => [ExternalTool::MkvMerge],
    ],
)]
class FindAudioStartOffsets extends AbstractBatchProcessor
{
    /** Zero, so any non-zero audio start is worth seeing. */
    public const int DEFAULT_MIN_TIMESTAMP_MS = 0;

    /** mkvmerge reports minimum_timestamp in nanoseconds. */
    private const int NS_PER_MS = 1_000_000;

    #[SkipReason(when: 'mkvmerge lists no track in the file.')]
    private const string NO_TRACK = 'No track';

    #[SkipReason(when: 'mkvmerge lists no audio track in the file.')]
    private const string NO_KIND = 'No audio track';

    #[SkipReason(when: 'Every audio track starts at 0 ms and *Minimum Start Offset* is 0.')]
    private const string AT_ZERO = 'Every audio track starts at 0 ms';

    #[SkipReason(when: 'No audio track starts at or after *Minimum Start Offset*. The reason names the track that starts latest.')]
    private const string UNDER = 'Track {track} starts at {start} ms, under the minimum of {minimum} ms';

    public function __construct(
        Config           $config,
        LoggerInterface  $logger,
        ResultHandler    $resultHandler,
        private readonly MkvMergeProvider $mkvMergeProvider,
        private readonly TaskRunOptions   $taskRunOptions,
        private readonly LiveFileQuery    $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    /** The files whose stored audio delay reaches *Minimum Start Offset*, which mkvmerge then checks. */
    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        $allocator = new SqlPlaceholderAllocator();

        return $this->liveFileQuery->select($this->liveFileQuery->audioMayStartAt($this->minimumMilliseconds() / 1000, $allocator), $allocator);
    }

    /** *Minimum Start Offset*, the start in milliseconds a track has to reach. */
    private function minimumMilliseconds(): int
    {
        return Cast::toInt(
            $this->taskRunOptions->get('min_timestamp_ms', self::DEFAULT_MIN_TIMESTAMP_MS),
            self::DEFAULT_MIN_TIMESTAMP_MS,
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            return Result::dependencyFailure('Could not read the track timestamps')->withCause($metadata);
        }
        $data = $metadata->getValue();
        /** @var array{tracks: array<int, array{type: string, id: int, codec: string, properties: array{minimum_timestamp?: int}}>} $data */
        if (empty($data['tracks'])) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_TRACK));
        }
        /** @var array<int, array<string, mixed>> $tracks */
        $tracks = $data['tracks'];

        return $this->checkAudioTracks($tracks);
    }


    /**
     * Whether any audio track has a non-zero minimum_timestamp at or above the threshold.
     *
     * @param array<int, array<string, mixed>> $tracks
     * @return Result<ProcessOutcome>
     */
    private function checkAudioTracks(array $tracks): Result
    {
        $threshold = $this->minimumMilliseconds() * self::NS_PER_MS;

        $measured = [];
        $found = [];
        foreach ($tracks as $track) {
            /** @var array{type: string, id: int, codec: string, properties: array{minimum_timestamp?: int}} $track */
            if ($track['type'] === 'audio') {
                $minimumTimestamp = $track['properties']['minimum_timestamp'] ?? 0;

                $measured[] = ['id' => $track['id'], 'timestamp' => $minimumTimestamp];

                // The `> 0` is what makes the default threshold of 0 ms mean any non-zero
                // start rather than every track.
                if ($minimumTimestamp > 0 && $minimumTimestamp >= $threshold) {
                    $this->logger->info(sprintf('Audio track %d uses %s and starts at %d nanoseconds.', $track['id'], $track['codec'], $minimumTimestamp));
                    $found[] = ['id' => $track['id'], 'timestamp' => $minimumTimestamp];
                }
            }
        }
        if ($measured === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_KIND));
        }
        usort($measured, static fn(array $a, array $b): int => $b['timestamp'] <=> $a['timestamp']);
        $track = $found[0] ?? $measured[0];
        $milliseconds = static fn(int $ns): string => rtrim(rtrim(number_format($ns / self::NS_PER_MS, 6, '.', ''), '0'), '.');
        $minimum = FileReportDetail::text('Minimum start offset: ' . $milliseconds($threshold) . ' ms');
        if ($found === []) {
            $skip = $track['timestamp'] === 0 && $threshold === 0
                ? TaskSkip::of(self::AT_ZERO)
                : TaskSkip::of(self::UNDER, track: $track['id'], start: $milliseconds($track['timestamp']), minimum: $milliseconds($threshold));

            return ItemResult::unchanged($skip->withDetail($minimum));
        }
        // A minimum of 0 leaves nothing to compare with, so the text compares the start with 0 ms instead.
        $summary = 'Track ' . $track['id'] . ' starts at ' . $milliseconds($track['timestamp']) . ' ms'
            . ($threshold === 0 ? ' instead of 0 ms' : ', at or over the minimum of ' . $milliseconds($threshold) . ' ms');
        $report = FileReport::summary($summary)->withDetail($minimum);
        $tags = array_map(static fn(array $value): array => ['text' => 'Track ' . $value['id'] . ' at ' . $milliseconds($value['timestamp']) . ' ms'], $found);
        $report = $report->withDetail(FileReportDetail::tags('Start offsets', $tags, FileReportTagTone::Found));

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report));
    }
}
