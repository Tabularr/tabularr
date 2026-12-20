<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Connections\Servarr\Models\ServarrQualityProfile;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerNoItemReason;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\Logging\BatchLogPresenter;
use App\Tasks\User\Find\FindUntrackedEpisodeFiles;
use App\Tasks\User\Find\FindUpgradableFormatScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsTaskFacts;

/**
 * FindUpgradableFormatScore flags an episode file whose Servarr custom-format score is at
 * least the minimum gap below the target score. The target is the quality profile's cutoff
 * format score, where Sonarr stops upgrading, or a fixed score the run names. beforeBatch
 * resolves the target onto the batch context, and processItem reads it from there.
 */
final class FindUpgradableFormatScoreTest extends TestCase
{
    use BuildsTaskFacts;
    use AssertsResults;
    /** BatchLogPresenter and Logger are both final, so this is a real, silent presenter. */
    private function silentPresenter(): BatchLogPresenter
    {
        $config = self::createStub(Config::class);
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

        return new BatchLogPresenter($logger, self::createStub(ProcessState::class));
    }

    /** @param array<string, mixed> $options */
    private function task(array $options = [], ?ServarrProcessor $servarr = null, ?MediaManagerPathContexts $contexts = null): FindUpgradableFormatScore
    {
        $contexts ??= MediaManagerPorts::pathContexts();
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);
        return new FindUpgradableFormatScore(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            self::libraryLookups(),
            new MediaManagerFiles(
                new MediaManagerPathRouter($contexts, self::createStub(LoggerInterface::class)),
                new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr ?? self::createStub(ServarrProcessor::class)))),
                $contexts,
            ),
            self::createStub(DisplayUtils::class),
            $this->silentPresenter(),
            $runOptions,
        );
    }

    /**
 * Set the private currentBatch so processItem() can read its batch data. The
 * same field processBatch() sets before iterating items.
 */
    private function withBatch(FindUpgradableFormatScore $task, BatchContext $batch): FindUpgradableFormatScore
    {
        $property = new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch');
        $property->setValue($task, $batch);
        return $task;
    }

    /**
 * @param array<string, array{totalScore: int, breakdown: array<int, array{name: string, score: int}>}> $scores
 */
    private function batchWith(array $scores, int $target): BatchContext
    {
        return new BatchContext([], [
            'episodeFileScores' => $scores,
            'targetScore'       => $target,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function decide(int $totalScore, int $target, array $options = [], string $path = '/library/Show/S01E01.mkv'): Result
    {
        $batch = $this->batchWith(
            [$path => ['totalScore' => $totalScore, 'breakdown' => []]],
            $target,
        );
        $task = $this->withBatch($this->task($options), $batch);
        return $task->processItem(new TaskRunFile($path));
    }

    public function testFlagsAFileBelowTheTarget(): void
    {
        $result = $this->decide(totalScore: 40, target: 100);
        self::assertTrue($result->isSuccess(), 'a score below the target is upgradeable');
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertTrue($result->getValue()->matched);
    }

    public function testExactlyAtTheTargetIsNotFlagged(): void
    {
        $result = $this->decide(totalScore: 100, target: 100);
        self::assertUnchanged($result, 'a score exactly at the target is not upgradeable');
        self::assertFalse($result->isDryRunNoOp());
    }

    public function testAboveTheTargetIsNotFlagged(): void
    {
        self::assertUnchanged($this->decide(totalScore: 150, target: 100));
    }

    public function testTheMinimumGapLeavesANearMissAlone(): void
    {
        self::assertTrue($this->decide(totalScore: 99, target: 100)->isSuccess(), 'the default gap of 1 flags any shortfall');
        self::assertUnchanged($this->decide(totalScore: 95, target: 100, options: ['min_score_gap' => 10]), '5 points short is a near miss at a gap of 10');
        self::assertTrue($this->decide(totalScore: 90, target: 100, options: ['min_score_gap' => 10])->isSuccess(), '10 points short meets a gap of 10');
    }

    /** @param array<string, mixed> $options */
    private function resolvedTarget(array $options): mixed
    {
        $path = '/library/Show/S01E01.mkv';
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn([$path => ['totalScore' => 0, 'breakdown' => []]]);
        $servarr->method('getQualityProfile')->willReturn(new ServarrQualityProfile(
            name: 'HD',
            upgradeAllowed: true,
            cutoff: 0,
            items: [],
            minFormatScore: 0,
            cutoffFormatScore: 250,
            minUpgradeFormatScore: 10,
            formatItems: [],
            language: [],
            id: 1,
        ));
        $batch = new BatchContext([new TaskRunFile($path)]);
        $this->task($options, $servarr)->beforeBatch($batch);
        self::assertSame([$path => ['totalScore' => 0, 'breakdown' => []]], $batch->getBatchDataValue('episodeFileScores'));
        return $batch->getBatchDataValue('targetScore');
    }

    public function testTheTargetIsTheProfileCutoffByDefault(): void
    {
        self::assertSame(250, $this->resolvedTarget([]), 'the cutoff format score, not the minimum upgrade step');
    }

    public function testAFixedTargetReplacesTheProfileCutoff(): void
    {
        self::assertSame(400, $this->resolvedTarget(['score_target' => 'fixed', 'target_score' => 400]));
    }

    public function testFileNotInTheScoreSetIsANoOp(): void
    {
        // beforeBatch only maps files Servarr knows; an unknown path is skipped.
        $batch = $this->batchWith(
            ['/library/Show/known.mkv' => ['totalScore' => 10, 'breakdown' => []]],
            100,
        );
        $task = $this->withBatch($this->task(), $batch);
        $result = $task->processItem(new TaskRunFile('/library/Show/unknown.mkv'));
        self::assertUnchanged($result, 'a file Servarr has no score for is not judged');
    }

    public function testAMinimumGapBelowOneStillRequiresAShortfall(): void
    {
        self::assertUnchanged($this->decide(100, 100, ['min_score_gap' => 0]));
        self::assertTrue($this->decide(99, 100, ['min_score_gap' => 0])->isSuccess());
    }

    public function testFlaggedWithNonEmptyBreakdownStillMatches(): void
    {
        // The breakdown only shapes the log output; the match decision is unchanged.
        $path = '/library/Show/S01E01.mkv';
        $batch = $this->batchWith(
            [$path => ['totalScore' => 20, 'breakdown' => [
                ['name' => 'x265', 'score' => 0],
                ['name' => 'HDR', 'score' => 15],
            ]]],
            100,
        );
        $task = $this->withBatch($this->task(), $batch);
        $result = $task->processItem(new TaskRunFile($path));
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->matched);
    }

    /** @return iterable<string, array{?int, int, int, bool, string, bool, string}> */
    public static function reportPaths(): iterable
    {
        yield 'unknown file' => [null, 100, 1, false, 'Main has no score for this file', false, ''];
        yield 'above target' => [120, 100, 1, false, 'Score 120, at or over the target of 100', false, ''];
        yield 'at target' => [100, 100, 1, false, 'Score 100, at or over the target of 100', false, ''];
        yield 'below minimum gap' => [95, 100, 10, false, NameMark::fromStars('Score 95, 5 under the target of 100, which is less than the *Minimum Score Gap* of 10'), false, ''];
        yield 'no matching formats' => [0, 100, 1, true, 'No custom format matches, under the target of 100', false, ''];
        yield 'matching formats' => [40, 100, 1, true, 'Score 40, 60 under the target of 100', true, ''];
        yield 'negative score' => [-40, 200, 1, true, 'Score -40, 240 under the target of 200', true, ''];
        yield 'missing title scores' => [null, 100, 1, false, 'The custom format scores of this title could not be read', false, 'scores'];
        yield 'missing quality profile' => [null, 100, 1, false, 'The quality profile of this title could not be read from Main', false, 'profile'];
        yield 'upgrades disabled' => [null, 100, 1, false, "The title's quality profile does not allow upgrades", false, 'disabled'];
    }

    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(?int $score, int $target, int $gap, bool $matched, string $summary, bool $formats, string $preparation = ''): void
    {
        $path = '/library/Show/S01E01.mkv';
        if ($preparation !== '') {
            $servarr = self::createStub(ServarrProcessor::class);
            $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn($preparation === 'scores' ? null : []);
            $servarr->method('getKnownFilePathsByTitlePath')->willReturn(Result::dependencyFailure('Main did not answer series 47.'));
            $servarr->method('getQualityProfile')->willReturn($preparation === 'disabled'
                ? new ServarrQualityProfile('HD', false, 0, [], 0, 100, 1, [], [], 1) : null);
            $file = new TaskRunFile($path);
            $batch = new BatchContext([$file]);
            $this->task(servarr: $servarr)->beforeBatch($batch);
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame($preparation === 'disabled' ? ItemResolution::Skipped : ItemResolution::Failed, $outcome->resolution);
            self::assertSame([false, false, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
            self::assertSame($summary, $outcome->report?->summary);
            self::assertSame($preparation === 'scores' ? ['Main did not answer series 47.'] : [], array_map(static fn($detail): string => $detail->text, $outcome->report->details));
            self::assertFalse($batch->shouldContinueBatch());
            return;
        }
        $breakdown = $formats ? [['name' => 'Bonus', 'score' => 65], ['name' => 'Penalty', 'score' => -25], ['name' => 'Zero', 'score' => 0]] : [];
        $batch = $this->batchWith($score === null ? [] : [$path => ['totalScore' => $score, 'breakdown' => $breakdown]], $target);
        $task = $this->withBatch($this->task(['min_score_gap' => $gap]), $batch);
        $outcome = self::assertSucceeded($task->processItem(new TaskRunFile($path)));

        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([false, $matched, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        $details = $formats ? [['kind' => 'tags', 'label' => 'Matching formats', 'items' => [
            ['text' => 'Bonus: 65', 'title' => ''], ['text' => 'Penalty: -25', 'title' => ''], ['text' => 'Zero: 0', 'title' => ''],
        ], 'tone' => 'found']] : [];
        self::assertSame($details, array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details));
    }


    /**
     * A copy in a second root folder has no scores, because the service holds its item at the
     * other folder. Its files are skipped with the service's answer rather than failed.
     */
    public function testACopyTheServiceHoldsElsewhereIsSkippedNotFailed(): void
    {
        $message = 'Sonarr holds series 47 at "/tv/ANIME/Show", which is another folder than "/library/Show".';
        $servarr = self::createStub(ServarrProcessor::class);
        $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn(null);
        $servarr->method('getKnownFilePathsByTitlePath')->willReturn(
            Result::noOp($message)->withFailureReason(MediaManagerNoItemReason::HeldAtAnotherFolder),
        );
        $file = new TaskRunFile('/library/Show/S01E01.mkv');
        $batch = new BatchContext([$file]);
        $this->task(servarr: $servarr)->beforeBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertSame([false, false, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
        self::assertSame('Main holds this title at another folder', $outcome->report?->summary);
        self::assertSame([$message], array_map(static fn($detail): string => (string) ($detail->toArray()['text'] ?? ''), $outcome->report->details));
        self::assertFalse($batch->shouldContinueBatch());
    }

    /** @param Result<mixed> $result */
    private static function assertUnchanged(Result $result, string $message = ''): void
    {
        $outcome = self::assertSucceeded($result);
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution, $message);
        self::assertSame([false, false, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange], $message);
    }


    /** @return iterable<string, array{?string, string}> */
    public static function connectionNames(): iterable
    {
        yield 'named connection' => ['Archive TV', 'Archive TV'];
        yield 'unnamed connection' => ['', 'Sonarr'];
        yield 'no owner' => [null, 'The media manager'];
    }

    /** A library with no media manager has no scores to read, so its files are not compared. */
    public function testALibraryWithNoMediaManagerIsNotCompared(): void
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn(null);
        $file = new TaskRunFile('/library/Show/S01E01.mkv');
        $batch = new BatchContext([$file]);

        $this->task(contexts: $contexts)->beforeBatch($batch);

        $outcome = $batch->getOutcome($file);
        self::assertSame(ItemResolution::Skipped, $outcome?->resolution);
        self::assertSame(FindUntrackedEpisodeFiles::NO_MEDIA_MANAGER, $outcome->report?->summary);
        self::assertFalse($batch->shouldContinueBatch());
    }

    #[DataProvider('connectionNames')]
    public function testTheReportNamesTheOwningConnection(?string $name, string $expected): void
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn($name === null ? null : new MediaManagerPathContext('sonarr', $name, true));
        $path = '/library/Show/Season 01/Show S01E99.mkv';

        $task = $this->withBatch($this->task(contexts: $contexts), $this->batchWith([], 100));
        $outcome = self::assertSucceeded($task->processItem(new TaskRunFile($path)));
        self::assertSame($expected . ' has no score for this file', $outcome->report?->summary);
    }

}
