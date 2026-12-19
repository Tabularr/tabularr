<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Find\EpisodeLabelResolver;
use App\Tasks\User\Find\FindMixedAudioLanguage;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Find\FindMixedVideoQuality;
use Tests\Support\Logging\CollectingLogSink;
use Tests\Support\RunOptionsFactory;

/** Captures reports, result rows and logs with fixed media and identity collaborators. */
trait SeasonFinderCharacterization
{
    use BuildsTaskFacts;

    /** @return iterable<string, array{string}> */
    public static function seasonCases(): iterable
    {
        foreach (['uniform', 'mixed', 'unknown-on', 'unknown-off', 'pair-on', 'pair-off', 'all-unknown-on', 'all-unknown-off', 'majority', 'missing-metadata', 'missing-identity', 'recorder-failure'] as $case) {
            yield $case => [$case];
        }
    }

    /** @param class-string<FindMixedResolution|FindMixedVideoQuality|FindMixedReleaseGroups|FindMixedAudioLanguage> $class */
    private function assertSeasonCharacterization(string $class, string $case): void
    {
        $name = (new \ReflectionClass($class))->getShortName();
        $fixture = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Tasks/SeasonFinders/' . $name . '.json');
        self::assertIsString($fixture);
        $expected = json_decode($fixture, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);
        // A name a reason marks is written between asterisks, so the fixture reads as the manual does.
        $observed = $this->observeSeason($class, $case);
        array_walk_recursive($observed, static function (mixed &$value): void {
            $value = is_string($value) ? NameMark::stars($value) : $value;
        });
        self::assertSame($expected[$case], $observed);
    }

    /**
     * Observes direct hooks and the engine separately because uniform seasons stop before item processing.
     * @param class-string<FindMixedResolution|FindMixedVideoQuality|FindMixedReleaseGroups|FindMixedAudioLanguage> $class
     * @return array<string, mixed>
     */
    public function observeSeason(string $class, string $case): array
    {
        $observations = [];
        foreach (['hooks', 'engine'] as $mode) {
            $config = self::createStub(Config::class);
            $config->method('runOptions')->willReturn(RunOptionsFactory::with(['formatting' => false]));
            $config->method('getStringSetting')->willReturnArgument(1);
            $sink = new CollectingLogSink();
            $logger = new Logger(
                LogThreshold::Silent,
                LogThreshold::Verbose,
                new LogClock($config),
                'test',
                0,
                new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
                [$sink],
                new TaskLogCapture(),
            );
            $presenter = new BatchLogPresenter($logger, self::createStub(ProcessState::class));
            $options = new TaskRunOptions();
            $options->initialize(['ignore_unknown' => str_ends_with($case, '-on')]);
            $values = match ($case) {
                'uniform' => [0, 0],
                'pair-on', 'pair-off' => [0, 2],
                'all-unknown-on', 'all-unknown-off' => [2, 2],
                'unknown-on', 'unknown-off' => [0, 1, 2],
                'majority' => [0, 0, 1],
                default => [0, 1],
            };
            $files = [];
            $layouts = [];
            foreach ($values as $index => $value) {
                $suffix = [' NF WEBDL-1080p -NTb', ' NF WEBDL-720p -OTHER', ''][$value];
                $file = new TaskRunFile('/library/Show/Season 01/Show S01E0' . ($index + 1) . $suffix . '.mkv');
                if ($case !== 'missing-identity') {
                    $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $index + 1, 'media_entry_ids' => [$index + 101]]);
                }
                $files[] = $file;
                $layouts[$file->getRealPath()] = [['eng'], ['jpn'], ['und']][$value];
            }
            $identity = self::createMock(MediaIdentityRepository::class);
            $identity->expects(self::exactly($class === FindMixedAudioLanguage::class || $case === 'missing-identity' ? 0 : 1))
                ->method('findSeasonEpisodeByEntryIds')->willReturnCallback(static function (array $ids): array {
                    $labels = [];
                    foreach ($ids as $id) {
                        self::assertIsInt($id);
                        $labels[$id] = ['season' => 1, 'episode' => $id - 100];
                    }
                    return $labels;
                });
            $handler = self::createStub(ResultHandler::class);
            $display = self::createStub(DisplayUtils::class);
            if ($class === FindMixedAudioLanguage::class) {
                $media = self::createStub(MediaInfoService::class);
                $media->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(static fn(TaskRunFile $file): Result => Result::successWithObject(
                    new MediaInfoRecord(audioTracks: array_map(static fn(string $language): MediaInfoAudio => new MediaInfoAudio(language: $language), $layouts[$file->getRealPath()])),
                ));
                $task = new FindMixedAudioLanguage($config, $logger, $handler, $media, $display, $presenter, new LanguageUtils(), $options);
            } else {
                $arguments = [$config, $logger, $handler, new ReleaseNames(new ReleaseFactsParser()), new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: $identity)), $display, $presenter, $options];
                $task = match ($class) {
                    FindMixedResolution::class => new FindMixedResolution(...$arguments),
                    FindMixedVideoQuality::class => new FindMixedVideoQuality(...[...$arguments, self::createStub(MediaInfoService::class)]),
                    FindMixedReleaseGroups::class => new FindMixedReleaseGroups(...$arguments),
                    default => self::fail('Unknown season finder: ' . $class),
                };
            }
            $rows = [];
            $repository = self::createStub(TaskResultRepository::class);
            $repository->method('upsertGroup')->willReturnCallback(static function (int $job, string $key, ?string $label, array $values) use (&$rows, $case): Result {
                $rows[] = ['group', $key, $label, $values];
                return $case === 'recorder-failure' ? Result::databaseFailure('Group write unavailable') : Result::successWithInt(41);
            });
            $repository->method('linkFile')->willReturnCallback(static function (int $job, int $file, ?int $group, array $values) use (&$rows, $case): Result {
                $rows[] = ['file', $file, $group, $values];
                return $case === 'recorder-failure' ? Result::databaseFailure('File write unavailable') : Result::success();
            });
            $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
            $lifecycle->method('updateResultColumns')->willReturn(Result::success());
            $batch = new BatchContext($files, $case === 'missing-metadata' ? [] : ['titlePath' => '/library/Show', 'seasonKey' => 'Season 01']);
            $batch->setResultRecorder(new TaskResultRecorder($repository, $lifecycle, $logger, 7));
            $outcomes = [];
            if ($mode === 'engine') {
                $task->processBatch($batch);
            } else {
                (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);
                $task->beforeBatch($batch);
                foreach ($files as $file) {
                    $result = $task->processItem($file);
                    self::assertTrue($result->isSuccess());
                    $outcomes[] = self::outcomeObservation($result->getValue());
                }
            }
            $observations[$mode] = ['continues' => $batch->shouldContinueBatch(), 'rows' => $rows,
                'batchOutcomes' => array_map(static fn(TaskRunFile $file): ?array => self::outcomeObservation($batch->getOutcome($file)), $files), 'itemOutcomes' => $outcomes,
                'logs' => $sink->messages()];
        }
        /** @var array<string, mixed> $normalized */
        $normalized = json_decode(json_encode($observations, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        return $normalized;
    }

    /** @return array<string, mixed>|null */
    private static function outcomeObservation(?ProcessOutcome $outcome): ?array
    {
        if ($outcome === null) {
            return null;
        }
        return ['resolution' => $outcome->resolution->value, 'matched' => $outcome->matched,
            'changed' => $outcome->changed, 'wouldChange' => $outcome->wouldChange,
            'report' => $outcome->report === null ? null : json_decode($outcome->report->toJson(), true, flags: JSON_THROW_ON_ERROR)];
    }
}
