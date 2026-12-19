<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Release\ReleaseFactsParser;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\ReleaseNames;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\EpisodeLabelResolver;
use App\Tasks\User\Find\FindMixedReleaseGroups;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Find\FindMixedStreamingPlatforms;
use App\Tasks\User\Find\FindMixedVideoQuality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;
use Tests\Support\Tasks\TaskKeys;

/** A season whose episodes came from different streaming platforms is found, and only this finder lists platforms. */
final class FindMixedStreamingPlatformsTest extends TestCase
{
    use BuildsTaskFacts;

    /**
     * @param list<string> $names
     * @param array<string, mixed> $options
     */
    private function runBatch(array $names, array $options = []): BatchContext
    {
        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $config->method('getStringSetting')->willReturnArgument(1);
        $logger = new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new FindMixedStreamingPlatforms(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            new ReleaseNames(new ReleaseFactsParser()),
            new EpisodeLabelResolver(self::libraryLookups(mediaIdentityRepository: self::createStub(MediaIdentityRepository::class))),
            self::createStub(DisplayUtils::class),
            new BatchLogPresenter($logger, self::createStub(ProcessState::class)),
            $runOptions,
        );
        $batch = new BatchContext(array_map(static fn(string $name): TaskRunFile => new TaskRunFile('/library/Show/Season 01/' . $name), $names));
        $task->processBatch($batch);

        return $batch;
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, list<bool>, list<string>}> */
    public static function seasons(): iterable
    {
        yield 'two platforms with a majority' => [
            ['Show S01E01 1080p NF WEB-DL -GRP.mkv', 'Show S01E02 1080p NF WEB-DL -GRP.mkv', 'Show S01E03 1080p AMZN WEB-DL -GRP.mkv'],
            [], [false, false, true],
            ['NF, the most common streaming platform in the season', 'NF, the most common streaming platform in the season', 'AMZN, unlike the most common streaming platform NF in the season'],
        ];
        yield 'one platform' => [
            ['Show S01E01 1080p NF WEB-DL -GRP.mkv', 'Show S01E02 1080p NF WEB-DL -GRP.mkv'],
            [], [false, false],
            ["The season's episodes are all from NF", "The season's episodes are all from NF"],
        ];
        yield 'no platform in any name, left out by default' => [
            ['Show S01E01 1080p BluRay -GRP.mkv', 'Show S01E02 1080p BluRay -GRP.mkv'],
            [], [false, false],
            ["The season's episodes have no streaming platform in their filenames", "The season's episodes have no streaming platform in their filenames"],
        ];
        yield 'a disc rip beside one platform, left out by default' => [
            ['Show S01E01 1080p NF WEB-DL -GRP.mkv', 'Show S01E02 1080p BluRay -GRP.mkv'],
            [], [false, false],
            ["The season's known streaming platforms are all NF", NameMark::fromStars('No streaming platform in the filename, so *Ignore Unknown Streaming Platforms* leaves the file out of the comparison')],
        ];
        yield 'a disc rip counted as Unknown' => [
            ['Show S01E01 1080p NF WEB-DL -GRP.mkv', 'Show S01E02 1080p BluRay -GRP.mkv'],
            ['ignore_unknown' => false], [true, true],
            ['Streaming platform NF, one of 2 streaming platforms in the season', 'Streaming platform Unknown, one of 2 streaming platforms in the season'],
        ];
        yield 'platforms added on 2026-11-30' => [
            ['Show (2024) - S01E01 - [CMv2 HIDIVE][WEBDL-1080p] -GRP.mkv', 'Show (2024) - S01E02 - [CMv2 CR][WEBDL-1080p] -GRP.mkv'],
            [], [true, true],
            ['Streaming platform HIDIVE, one of 2 streaming platforms in the season', 'Streaming platform CR, one of 2 streaming platforms in the season'],
        ];
        yield 'a listed platform only, the other counting as Unknown and left out' => [
            ['Show S01E01 1080p NF WEB-DL -GRP.mkv', 'Show S01E02 1080p AMZN WEB-DL -GRP.mkv'],
            ['streaming_platforms' => ['nf']], [false, false],
            ["The season's known streaming platforms are all NF", NameMark::fromStars('No streaming platform in the filename, so *Ignore Unknown Streaming Platforms* leaves the file out of the comparison')],
        ];
    }

    /**
     * @param list<string> $names
     * @param array<string, mixed> $options
     * @param list<bool> $matched
     * @param list<string> $lines
     */
    #[DataProvider('seasons')]
    public function testASeasonFromDifferentPlatformsIsFound(array $names, array $options, array $matched, array $lines): void
    {
        $batch = $this->runBatch($names, $options);
        $files = $batch->getTaskRunFiles();
        self::assertSame($matched, array_map(static fn(TaskRunFile $file): bool => $batch->getOutcome($file)->matched ?? false, $files));
        self::assertSame($lines, array_map(static fn(TaskRunFile $file): ?string => $batch->getOutcome($file)?->report?->summary, $files));
    }

    public function testAnEmptyBoxReadsEveryPlatformTabularrKnows(): void
    {
        $batch = $this->runBatch(['Show S01E01 1080p TVING WEB-DL -GRP.mkv', 'Show S01E02 1080p VIU WEB-DL -GRP.mkv'], ['streaming_platforms' => []]);

        self::assertTrue($batch->getOutcome($batch->getTaskRunFiles()[0])?->matched);
        self::assertSame(ItemResolution::Evaluated, $batch->getOutcome($batch->getTaskRunFiles()[1])?->resolution);
    }

    public function testTheBoxStartsEmptyAndOffersTheKnownPlatforms(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(FindMixedStreamingPlatforms::class));
        self::assertNotNull($definition);
        self::assertSame([], $definition->getDefaultOptions()['streaming_platforms'] ?? null);
        $field = array_values(array_filter($definition->getOptionsSchema(), static fn(mixed $field): bool => is_array($field) && ($field['key'] ?? null) === 'streaming_platforms'))[0] ?? null;
        self::assertIsArray($field);
        self::assertSame('streaming-service', $field['suggest'] instanceof \BackedEnum ? $field['suggest']->value : $field['suggest']);
    }

    /** The other finders read every platform Tabularr knows, and offer no option for it. */
    public function testTheOtherFindersOfferNoPlatformOption(): void
    {
        $registry = new TaskRegistry();
        foreach ([FindMixedReleaseGroups::class, FindMixedResolution::class, FindMixedVideoQuality::class] as $class) {
            $definition = $registry->get(TaskKeys::of($class));
            self::assertNotNull($definition);
            $keys = array_map(static fn(mixed $field): mixed => is_array($field) ? ($field['key'] ?? null) : null, $definition->getOptionsSchema());
            self::assertNotContains('streaming_platforms', $keys, $class);
            self::assertArrayNotHasKey('streaming_platforms', $definition->getDefaultOptions(), $class);
        }
    }
}
