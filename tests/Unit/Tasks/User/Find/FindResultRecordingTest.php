<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Find\EpisodeLabelResolver;
use App\Tasks\User\Find\FindAbnormalEpisodeBitrate;
use App\Tasks\User\Find\FindAbnormalEpisodeDuration;
use App\Tasks\User\Find\FindAbnormalEpisodeSize;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Find\FindMixedVideoQuality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;

/** Finder results retain group summaries and per-file values across batches. */
final class FindResultRecordingTest extends TestCase
{
    use BuildsTaskFacts;
    use ProvidesBatchLogPresenter;

    /** @var list<array{int, string, ?string, array<string, mixed>}> */
    private array $groups = [];

    /** @var list<array{int, int, ?int, array<string, mixed>}> */
    private array $files = [];

    /** @var list<array{key: string, label: string, type: string, scope: string}> */
    private array $columns = [];

    private bool $groupFails = false;

    private const array NAMES = [
        'Show S04E01 1080p NF WEB-DL -ALPHA.mkv',
        'Show S04E02 720p AMZN BluRay -BETA.mkv',
        'Show S04E03 1080p NF WEB-DL -ALPHA.mkv',
    ];

    /**
     * Creates an identified season batch with an in-memory result recorder.
     *
     * @param list<string> $names
     */
    private function batch(array $names = self::NAMES, bool $groupFails = false): BatchContext
    {
        $this->groupFails = $groupFails;
        $items = [];
        foreach ($names as $index => $name) {
            $item = new TaskRunFile('/library/Show/Season 04/' . $name);
            $item->setDbIdentityResolver(static fn(): array => [
                'media_file_id' => 41 + $index,
                'media_entry_ids' => [10 + $index],
            ]);
            $items[] = $item;
        }
        $batch = new BatchContext($items);
        $batch->setBatchDataValue('titlePath', '/library/Show');
        $batch->setBatchDataValue('seasonKey', 'Season 04');
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('upsertGroup')->willReturnCallback($this->captureGroup(...));
        $repository->method('linkFile')->willReturnCallback($this->captureFile(...));
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateResultColumns')->willReturnCallback($this->captureColumns(...));
        $batch->setResultRecorder(new TaskResultRecorder($repository, $jobs, self::createStub(LoggerInterface::class), 82));
        return $batch;
    }

    /**
     * Retains the group values and applies the current fixture write outcome.
     * @param array<string, mixed> $values
     * @return Result<int>
     */
    private function captureGroup(int $job, string $key, ?string $label, array $values): Result
    {
        $this->groups[] = [$job, $key, $label, $values];
        return $this->groupFails ? Result::databaseFailure('group unavailable') : Result::successWithInt(71);
    }

    /**
     * Retains the file identity, group link, and result values.
     * @param array<string, mixed> $values
     * @return Result<int>
     */
    private function captureFile(int $job, int $file, ?int $group, array $values): Result
    {
        $this->files[] = [$job, $file, $group, $values];
        return Result::successWithInt(1);
    }

    /**
     * Retains the result-column declarations.
     * @param list<array{key: string, label: string, type: string, scope: string}> $columns
     * @return Result<int>
     */
    private function captureColumns(int $job, array $columns): Result
    {
        $this->columns = $columns;
        return Result::successWithInt(1);
    }

    /** Disables cleanup for fixture-only batches. */
    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['remove_temp_tracks' => false]));
        return $config;
    }

    /**
     * Initializes the current task options.
     *
     * @param array<string, mixed> $values
     */
    private function options(array $values = []): TaskRunOptions
    {
        $options = new TaskRunOptions();
        $options->initialize($values);
        return $options;
    }

    /** @param array<string, mixed> $options */
    private function releaseFinder(string $kind, array $options = []): AbstractBatchProcessor
    {
        $identity = self::createStub(MediaIdentityRepository::class);
        $identity->method('findSeasonEpisodeByEntryIds')->willReturn([
            10 => ['season' => 4, 'episode' => 1],
            11 => ['season' => 4, 'episode' => 2],
            12 => ['season' => 4, 'episode' => 3],
        ]);
        $arguments = [
            $this->config(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class),
            new ReleaseNames(new ReleaseFactsParser()), new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: $identity)), self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(), $this->options($options),
        ];
        return match ($kind) {
            'resolution' => new FindMixedResolution(...$arguments),
            'quality' => new FindMixedVideoQuality(...[...$arguments, self::createStub(MediaInfoService::class)]),
            'release' => new FindMixedReleaseGroups(...$arguments),
            default => self::fail('Unknown release finder kind.'),
        };
    }

    /** @return iterable<string, array{string, list<string>, bool, list<bool>, bool}> */
    public static function mixedSeasons(): iterable
    {
        foreach (['resolution', 'quality', 'release'] as $kind) {
            foreach ([
                'odd file' => [['A', 'B', 'A'], false, [false, true, false], true],
                'tie' => [['A', 'B'], false, [true, true], true],
                'tied leaders' => [['A', 'A', 'B', 'B', 'C'], false, [true, true, true, true, true], true],
                'uniform' => [['A', 'A'], false, [false, false], false],
                'unknown counted' => [['A', 'A', 'U'], false, [false, false, true], true],
                'unknown majority' => [['U', 'U', 'A'], false, [false, false, true], true],
                'unknown ignored' => [['U', 'U', 'A'], true, [false, false, false], false],
                'unknown context' => [['A', 'B', 'A', 'U', 'U', 'U'], true, [false, true, false, false, false, false], true],
                'unknown beside tie' => [['A', 'B', 'U'], true, [true, true, false], true],
                'all ignored' => [['U', 'U'], true, [false, false], false],
            ] as $name => [$values, $ignore, $matches, $mixed]) {
                yield $kind . ' ' . $name => [$kind, $values, $ignore, $matches, $mixed];
            }
        }
    }

    /** @param list<string> $values
     * @param list<bool> $matches
     */
    #[DataProvider('mixedSeasons')]
    public function testMixedSeasonMatchesAndContext(string $kind, array $values, bool $ignore, array $matches, bool $mixed): void
    {
        $tokens = match ($kind) {
            'resolution' => ['A' => '1080p', 'B' => '720p', 'C' => '2160p', 'U' => ''],
            'quality' => ['A' => 'WEBDL-1080p', 'B' => 'WEBDL-720p', 'C' => 'Bluray-2160p', 'U' => ''],
            'release' => ['A' => '1080p -ALPHA', 'B' => '1080p -BETA', 'C' => '1080p -GAMMA', 'U' => '1080p'],
            default => self::fail('Unknown release finder kind.'),
        };
        $names = [];
        foreach ($values as $index => $value) {
            $names[] = 'Show S04E0' . ($index + 1) . ' ' . $tokens[$value] . '.mkv';
        }
        $batch = $this->batch($names);
        $this->releaseFinder($kind, ['ignore_unknown' => $ignore])->processBatch($batch);

        self::assertSame($matches, array_map(
            static fn(TaskRunFile $file): ?bool => $batch->getOutcome($file)?->matched,
            $batch->getTaskRunFiles(),
        ));
        self::assertCount($mixed ? count($values) : 0, $this->files);
        self::assertCount($mixed ? 1 : 0, $this->groups);
        foreach ($this->files as $file) {
            self::assertSame(71, $file[2]);
            self::assertNotEmpty($file[3]);
        }
        foreach ($batch->getTaskRunFiles() as $index => $file) {
            self::assertNotNull($batch->getOutcome($file)?->report);
            if ($mixed && !$matches[$index] && $values[$index] !== 'U') {
                self::assertStringContainsString('most common', $batch->getOutcome($file)->report->summary);
            }
            // An ignored unknown in a flagged season is recorded beside it but reads Skipped,
            // because the run did not compare it.
            if ($mixed) {
                self::assertSame(
                    $ignore && $values[$index] === 'U' ? ItemResolution::Skipped : ItemResolution::Evaluated,
                    $batch->getOutcome($file)->resolution,
                );
            }
        }
        // The recorded values read as the report names them, never as a sentinel.
        foreach ($this->files as $file) {
            self::assertNotContains('unknown', $file[3]);
            self::assertNotContains('NULL', $file[3]);
        }
        foreach ($this->groups as $group) {
            $distinct = implode(', ', array_filter($group[3], is_string(...)));
            self::assertStringNotContainsString('NULL', $distinct);
            self::assertStringNotContainsString('unknown', $distinct);
            if (!$ignore && in_array('U', $values, true)) {
                self::assertStringContainsString('Unknown', $distinct);
            }
        }
    }

    /** @param list<array{int, int, ?int, array<string, string>}> $expected */
    #[DataProvider('releaseFinders')]
    public function testReleaseResultsRetainParsedValuesAndGroupLinks(string $kind, array $expected): void
    {
        $batch = $this->batch();
        $this->releaseFinder($kind)->processBatch($batch);

        self::assertSame($expected, $this->files);
        self::assertSame(['S04E01', 'S04E02', 'S04E03'], array_map(
            static fn(TaskRunFile $item): mixed => $item->getItemDataValue('episodeId'),
            $batch->getTaskRunFiles(),
        ));
        self::assertNotEmpty($this->columns);
        self::assertSame([false, true, false], array_map(
            static fn(TaskRunFile $item): ?bool => $batch->getOutcome($item)?->matched,
            $batch->getTaskRunFiles(),
        ));
        $values = match ($kind) {
            'resolution' => ['distinct_resolutions' => '1080p, 720p'],
            'quality' => ['distinct_qualities' => 'WEBDL-1080p, Bluray-720p'],
            'release' => ['distinct_release_groups' => 'ALPHA, BETA'],
            default => self::fail('Unknown release finder kind.'),
        };
        self::assertSame([[82, '/library/Show|Season 04', 'Show: Season 04', $values]], $this->groups);
    }

    /** @return array<string, array{string, list<array{int, int, ?int, array<string, string>}>}> */
    public static function releaseFinders(): array
    {
        return [
            'resolutions' => ['resolution', [
                [82, 41, 71, ['resolution' => '1080p', 'release_group' => 'ALPHA', 'platform' => 'NF']],
                [82, 42, 71, ['resolution' => '720p', 'release_group' => 'BETA', 'platform' => 'AMZN']],
                [82, 43, 71, ['resolution' => '1080p', 'release_group' => 'ALPHA', 'platform' => 'NF']],
            ]],
            'quality' => ['quality', [
                [82, 41, 71, ['quality' => 'WEBDL-1080p', 'release_group' => 'ALPHA', 'platform' => 'NF']],
                [82, 42, 71, ['quality' => 'Bluray-720p', 'release_group' => 'BETA', 'platform' => 'AMZN']],
                [82, 43, 71, ['quality' => 'WEBDL-1080p', 'release_group' => 'ALPHA', 'platform' => 'NF']],
            ]],
            'release groups' => ['release', [
                [82, 41, 71, ['release_group' => 'ALPHA', 'platform' => 'NF']],
                [82, 42, 71, ['release_group' => 'BETA', 'platform' => 'AMZN']],
                [82, 43, 71, ['release_group' => 'ALPHA', 'platform' => 'NF']],
            ]],
        ];
    }

    /** @return array<string, array{string}> */
    public static function releaseKinds(): array
    {
        return ['resolution' => ['resolution'], 'quality' => ['quality'], 'release' => ['release']];
    }

    #[DataProvider('releaseKinds')]
    public function testUniformBatchDoesNotReuseThePreviousGroup(string $kind): void
    {
        $task = $this->releaseFinder($kind);
        $task->processBatch($this->batch());
        $uniform = $this->batch([self::NAMES[0], self::NAMES[2]]);
        $task->processBatch($uniform);

        self::assertFalse($uniform->shouldContinueBatch());
        self::assertCount(1, $this->groups);
        self::assertCount(3, $this->files);
    }

    #[DataProvider('releaseKinds')]
    public function testAGroupWriteFailurePreservesMatchesAndContext(string $kind): void
    {
        $batch = $this->batch(groupFails: true);
        $this->releaseFinder($kind)->processBatch($batch);

        self::assertCount(3, $this->files);
        self::assertSame([null, null, null], array_column($this->files, 2));
        self::assertSame([false, true, false], array_map(
            static fn(TaskRunFile $item): ?bool => $batch->getOutcome($item)?->matched,
            $batch->getTaskRunFiles(),
        ));
    }

    /** The media service returns measurements and language layouts without running commands. */
    private function mediaService(): MediaInfoService
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(static function (TaskRunFile $item): Result {
            $index = array_search(basename($item->getRealPath()), self::NAMES, true);
            self::assertNotFalse($index);
            $record = new MediaInfoRecord(
                general: new MediaInfoGeneral(
                    overallBitRate: [1000, 2000, 6000][$index],
                    fileSize: [700, 1400, 2100][$index],
                    duration: [100.0, 200.0, 300.0][$index],
                ),
                audioTracks: $index === 1 ? [new MediaInfoAudio(language: 'eng')] : [
                    new MediaInfoAudio(language: 'jpn'), new MediaInfoAudio(language: 'eng'),
                ],
            );
            return Result::successWithObject($record);
        });
        return $service;
    }

    /** Creates a metric finder whose service returns fixture measurements. */
    private function measurementFinder(string $kind, TaskRunOptions $options, ?MediaInfoService $service = null): AbstractBatchProcessor
    {
        $arguments = [
            $this->config(), self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class),
            $service ?? $this->mediaService(), new ByteFormatter(), self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(), $options,
        ];
        return match ($kind) {
            'bitrate' => new FindAbnormalEpisodeBitrate(...$arguments),
            'size' => new FindAbnormalEpisodeSize(...$arguments),
            'time' => new FindAbnormalEpisodeDuration(...$arguments),
            default => self::fail('Unknown metric finder kind.'),
        };
    }

    /**
     * @param array<string, mixed> $values
     * @param list<array{int, string, string, array<string, mixed>}> $groups
     * @param list<array{int, int, int, array<string, float>}> $files
     */
    #[DataProvider('episodeMeasurements')]
    public function testEpisodeResultsRetainAveragesAndSignedDeviations(string $kind, array $values, array $groups, array $files): void
    {
        $batch = $this->batch();
        $this->measurementFinder($kind, $this->options($values))->processBatch($batch);

        self::assertSame($groups, $this->groups);
        self::assertSame($files, $this->files);
        self::assertTrue($batch->getOutcome($batch->getTaskRunFiles()[0])?->matched);
        self::assertFalse($batch->getOutcome($batch->getTaskRunFiles()[1])?->matched);
        self::assertFalse($batch->getOutcome($batch->getTaskRunFiles()[2])?->matched);
    }

    /** @return array<string, array{string, array<string, mixed>, list<array{int, string, string, array<string, mixed>}>, list<array{int, int, int, array<string, float>}>}> */
    public static function episodeMeasurements(): array
    {
        $averages = [[82, '/library/Show|Season 04', 'Show: Season 04', [
            'average_bitrate' => 3000, 'average_filesize' => 1400, 'average_duration' => 200.0,
        ]]];
        return [
            'bitrate' => ['bitrate', ['deviation_ratio' => 0.4, 'flag_larger_too' => false], $averages, [
                [82, 41, 71, ['deviation_pct' => -66.67]],
                [82, 42, 71, ['deviation_pct' => -33.33]],
                [82, 43, 71, ['deviation_pct' => 100.0]],
            ]],
            'size' => ['size', ['deviation_ratio' => 0.4, 'flag_larger_too' => false], $averages, [
                [82, 41, 71, ['deviation_pct' => -50.0]],
                [82, 42, 71, ['deviation_pct' => 0.0]],
                [82, 43, 71, ['deviation_pct' => 50.0]],
            ]],
            'duration' => ['time', ['deviation_ratio' => 0.1], [[82, '/library/Show|Season 04', 'Show: Season 04', [
                'trimmed_mean_duration' => 200,
            ]]], [[82, 41, 71, ['duration_deviation_pct' => -50.0]]]],
        ];
    }

    #[DataProvider('measurementKinds')]
    public function testTheNextBatchReadsTheCurrentRatioAndClearsFlaggedState(string $kind): void
    {
        $options = $this->options(['deviation_ratio' => 0.1]);
        $task = $this->measurementFinder($kind, $options);
        $task->processBatch($this->batch());
        $recorded = $this->files;
        $options->initialize(['deviation_ratio' => 10.0]);
        $batch = $this->batch();
        $task->processBatch($batch);

        self::assertSame($recorded, $this->files);
        foreach ($batch->getTaskRunFiles() as $item) {
            self::assertFalse($batch->getOutcome($item)?->matched);
        }
    }

    /** @return array<string, array{string}> */
    public static function measurementKinds(): array
    {
        return ['bitrate' => ['bitrate'], 'size' => ['size'], 'time' => ['time']];
    }

    /** Creates the audio finder with normalized fixture layouts. */
    private function audioFinder(): FindMixedAudioLanguage
    {
        return new FindMixedAudioLanguage(
            $this->config(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $this->mediaService(),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
            new LanguageUtils(),
            $this->options(),
        );
    }

    public function testMixedAudioResultsRetainLanguageOrderAndTrackCounts(): void
    {
        $task = $this->audioFinder();
        $batch = $this->batch();
        $task->processBatch($batch);

        self::assertSame([false, true, false], array_map(
            static fn(TaskRunFile $item): ?bool => $batch->getOutcome($item)?->matched,
            $batch->getTaskRunFiles(),
        ));
        self::assertSame([[82, '/library/Show|Season 04', 'Show: Season 04', [
            'distinct_layouts' => 'Japanese, English; English',
        ]]], $this->groups);
        self::assertSame([
            [82, 41, 71, ['language_layout' => 'Japanese, English', 'audio_track_count' => 2]],
            [82, 42, 71, ['language_layout' => 'English', 'audio_track_count' => 1]],
            [82, 43, 71, ['language_layout' => 'Japanese, English', 'audio_track_count' => 2]],
        ], $this->files);
        $uniform = $this->batch([self::NAMES[0], self::NAMES[2]]);
        $task->processBatch($uniform);
        self::assertFalse($uniform->shouldContinueBatch());
        self::assertCount(1, $this->groups);
        self::assertCount(3, $this->files);
    }

    public function testAudioGroupWriteFailurePreservesMatchesAndContext(): void
    {
        $batch = $this->batch(groupFails: true);
        $this->audioFinder()->processBatch($batch);

        self::assertCount(3, $this->files);
        self::assertSame([null, null, null], array_column($this->files, 2));
        self::assertSame([false, true, false], array_map(
            static fn(TaskRunFile $item): ?bool => $batch->getOutcome($item)?->matched,
            $batch->getTaskRunFiles(),
        ));
    }

    /** @return array<string, array{string, string}> */
    public static function incompleteGroupIdentities(): array
    {
        return [
            'bitrate without title' => ['bitrate', 'titlePath'],
            'bitrate without season' => ['bitrate', 'seasonKey'],
            'size without title' => ['size', 'titlePath'],
            'size without season' => ['size', 'seasonKey'],
            'resolution without title' => ['resolution', 'titlePath'],
            'resolution without season' => ['resolution', 'seasonKey'],
        ];
    }

    #[DataProvider('incompleteGroupIdentities')]
    public function testIncompleteGroupIdentityPreservesMatchesWithoutRecordingAnAggregate(string $kind, string $missing): void
    {
        $batch = $this->batch();
        $batch->setBatchDataValue($missing, '');
        $task = $kind === 'resolution'
            ? $this->releaseFinder($kind)
            : $this->measurementFinder($kind, $this->options(['deviation_ratio' => 0.4]));

        $task->processBatch($batch);

        self::assertSame([], $this->groups);
        if ($kind === 'resolution') {
            self::assertCount(3, $this->files);
            self::assertSame([null, null, null], array_column($this->files, 2));
            self::assertFalse($batch->getOutcome($batch->getTaskRunFiles()[0])?->matched);
            self::assertTrue($batch->getOutcome($batch->getTaskRunFiles()[1])?->matched);
            return;
        }
        self::assertSame([], $this->files);
        self::assertTrue($batch->getOutcome($batch->getTaskRunFiles()[0])?->matched);
    }

    /** @return array<string, array{string}> */
    public static function integerMeasurements(): array
    {
        return ['bitrate' => ['bitrate'], 'size' => ['size']];
    }

    #[DataProvider('integerMeasurements')]
    public function testFailedMetricGroupWriteDoesNotLinkFilesToAnInvalidGroup(string $kind): void
    {
        $batch = $this->batch(groupFails: true);

        $this->measurementFinder($kind, $this->options(['deviation_ratio' => 0.4]))->processBatch($batch);

        self::assertCount(1, $this->groups);
        self::assertSame([], $this->files);
        self::assertTrue($batch->getOutcome($batch->getTaskRunFiles()[0])?->matched);
        self::assertFalse($batch->getOutcome($batch->getTaskRunFiles()[1])?->matched);
    }


    public function testDurationResultsRoundFractionalDeviationsToTwoPlaces(): void
    {
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnOnConsecutiveCalls(
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 100.0))),
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 200.0))),
            Result::successWithObject(new MediaInfoRecord(general: new MediaInfoGeneral(duration: 600.0))),
        );
        $batch = $this->batch();
        $this->measurementFinder('time', $this->options(['deviation_ratio' => 0.1, 'flag_longer_too' => true]), $service)->processBatch($batch);

        self::assertSame([[82, 41, 71, ['duration_deviation_pct' => -66.67]],
            [82, 42, 71, ['duration_deviation_pct' => -33.33]],
            [82, 43, 71, ['duration_deviation_pct' => 100.0]]], $this->files);
        self::assertSame(0, $batch->getBatchDataValue('averageBitrate'));
        self::assertSame(0, $batch->getBatchDataValue('averageFilesize'));
    }

    public function testDurationGroupWriteFailureRetainsTheMatchWithANullGroupLink(): void
    {
        $batch = $this->batch(groupFails: true);
        $this->measurementFinder('time', $this->options(['deviation_ratio' => 0.1]))->processBatch($batch);

        self::assertSame([[82, 41, null, ['duration_deviation_pct' => -50.0]]], $this->files);
        self::assertTrue($batch->getOutcome($batch->getTaskRunFiles()[0])?->matched);
    }

    public function testEmptyTrimmedMeanRecordsNoPercentageAndRequiresBothGroupKeys(): void
    {
        $batch = $this->batch([self::NAMES[0], self::NAMES[1]]);
        $batch->setBatchDataValue('seasonKey', '');
        $this->measurementFinder('time', $this->options([
            'min_season_size' => 1, 'outlier_ratio' => 0.5, 'flag_longer_too' => true,
        ]))->processBatch($batch);

        self::assertSame(0, $batch->getBatchDataValue('averageDuration'));
        self::assertSame([], $this->groups);
        self::assertSame([[82, 41, null, []], [82, 42, null, []]], $this->files);
    }

}
