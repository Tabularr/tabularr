<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Config\Config;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Find\ShowCustomFormatScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\ProvidesBatchLogPresenter;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Tasks\BuildsTaskFacts;
use Tests\Support\Tasks\TaskKeys;

/**
 * ShowCustomFormatScore is an Inspection task: it never flags anything (processItem
 * always returns a no-op) and exists only to print each file's Servarr custom-format
 * score breakdown. There is therefore no flag/leave decision at the Result level.
 * The observable behavior is what it logs. These tests pin that a file Servarr knows
 * is described (and one it does not is silently skipped), and that zero-score formats
 * are grouped separately from scoring ones.
 *
 */
final class ShowCustomFormatScoreTest extends TestCase
{
    use BuildsTaskFacts;
    use AssertsResults;
    use ProvidesBatchLogPresenter;

    /** @var list<string> */
    private array $logged = [];

    private function capturingLogger(): LoggerInterface
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string|array $message): void {
            $this->logged[] = is_array($message)
                ? implode(' ', array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $message))
                : $message;
        });
        return $logger;
    }

    private function task(LoggerInterface $logger, ?MediaManagerPathContexts $contexts = null, ?ServarrProcessor $servarr = null): ShowCustomFormatScore
    {
        $contexts ??= MediaManagerPorts::pathContexts();
        return new ShowCustomFormatScore(
            self::createStub(Config::class),
            $logger,
            self::createStub(ResultHandler::class),
            self::libraryLookups(),
            new MediaManagerFiles(
                new MediaManagerPathRouter($contexts, $logger),
                new MediaManagerFileReaders(MediaManagerPorts::keyed(MediaManagerPorts::servarrRecords($servarr ?? self::createStub(ServarrProcessor::class)))),
                $contexts,
            ),
            self::createStub(DisplayUtils::class),
            $this->silentBatchLogPresenter(),
        );
    }

    /**
 * @param array<string, array{totalScore: int, breakdown: array<int, array{name: string, score: int}>}> $scores
 * @return array{ShowCustomFormatScore, BatchContext}
 */
    private function taskWithScores(array $scores): array
    {
        $task = $this->task($this->capturingLogger());
        $batch = new BatchContext([], ['episodeFileScores' => $scores]);
        $property = new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch');
        $property->setValue($task, $batch);
        return [$task, $batch];
    }

    private function loggedContains(string $needle): bool
    {
        foreach ($this->logged as $line) {
            if (str_contains($line, $needle)) {
                return true;
            }
        }
        return false;
    }

    public function testFileNotInScoreSetIsANoOpAndLogsNothing(): void
    {
        [$task] = $this->taskWithScores([
            '/library/Show/known.mkv' => ['totalScore' => 10, 'breakdown' => []],
        ]);

        $result = $task->processItem(new TaskRunFile('/library/Show/unknown.mkv'));

        self::assertUnchanged($result, 'an inspection task never flags — always a no-op');
        self::assertFalse($this->loggedContains('File:'), 'a file Servarr has no score for must not be described');
    }

    public function testFileInScoreSetIsDescribed(): void
    {
        $path = '/library/Show/S01E01.mkv';
        [$task] = $this->taskWithScores([
            $path => ['totalScore' => 55, 'breakdown' => [
                ['name' => 'x265', 'score' => 0],
                ['name' => 'HDR', 'score' => 15],
            ]],
        ]);

        $result = $task->processItem(new TaskRunFile($path));

        self::assertUnchanged($result);
        self::assertTrue($this->loggedContains('File: ' . $path), 'a known file must be described');
    }

    public function testEmptyBreakdownReportsNoMatchingFormats(): void
    {
        $path = '/library/Show/S01E01.mkv';
        [$task] = $this->taskWithScores([
            $path => ['totalScore' => 0, 'breakdown' => []],
        ]);

        $result = $task->processItem(new TaskRunFile($path));

        self::assertUnchanged($result);
        self::assertContains('The file has a format score of 0, with no matching custom formats.', $this->logged, 'an empty breakdown is stated as such');
    }

    public function testZeroScoreFormatsAreGroupedSeparatelyFromScoringOnes(): void
    {
        // x265 scores 0 and must land in the "Zero Scores" summary line; HDR scores 15
        // and must be printed as its own item. A `=== 0`->`!== 0` mutation of the
        // grouping check would swap the two.
        $path = '/library/Show/S01E01.mkv';
        [$task] = $this->taskWithScores([
            $path => ['totalScore' => 15, 'breakdown' => [
                ['name' => 'x265', 'score' => 0],
                ['name' => 'HDR', 'score' => 15],
            ]],
        ]);

        $result = $task->processItem(new TaskRunFile($path));

        self::assertUnchanged($result);
        $zeroLine = null;
        foreach ($this->logged as $line) {
            if (str_contains($line, 'Formats worth zero points:')) {
                $zeroLine = $line;
            }
        }
        self::assertNotNull($zeroLine, 'a zero-score format must produce a Zero Scores line');
        self::assertSame('The file has a format score of 15. Formats worth zero points: x265.', $zeroLine, 'the zero-score format belongs in the Zero Scores line');
        self::assertStringNotContainsString('HDR', $zeroLine, 'the scoring format must not be listed as a zero score');
    }

    public function testEveryFormatRetainsItsSignedScoreAndOrder(): void
    {
        $path = '/library/Show/S01E01.mkv';
        [$task] = $this->taskWithScores([
            $path => ['totalScore' => 15, 'breakdown' => [
                ['name' => 'ZeroAlpha', 'score' => 0],
                ['name' => 'Penalty', 'score' => -25],
                ['name' => 'ZeroBeta', 'score' => 0],
                ['name' => 'Bonus', 'score' => 40],
            ]],
        ]);

        self::assertUnchanged($task->processItem(new TaskRunFile($path)));

        self::assertSame([
            '', 'File: ' . $path,
            'The file has a format score of 15. Formats worth zero points: ZeroAlpha, ZeroBeta.',
            'Format Penalty contributes -25 points.', 'Format Bonus contributes 40 points.',
        ], $this->logged);
    }

    public function testAllScoringFormatsArePrintedWithoutAZeroScoreSummary(): void
    {
        $path = '/library/Show/S01E01.mkv';
        [$task] = $this->taskWithScores([
            $path => ['totalScore' => -2, 'breakdown' => [
                ['name' => 'Penalty', 'score' => -4],
                ['name' => 'Bonus', 'score' => 2],
            ]],
        ]);

        self::assertUnchanged($task->processItem(new TaskRunFile($path)));

        self::assertSame(['', 'File: ' . $path, 'Format Penalty contributes -4 points.', 'Format Bonus contributes 2 points.'], $this->logged);
    }


    /** @return iterable<string, array{?int, array<int, array{name: string, score: int}>, string, list<string>, bool}> */
    public static function reportPaths(): iterable
    {
        yield 'unknown file' => [null, [], 'Main has no score for this file', [], false];
        yield 'no matching formats' => [0, [], 'No custom format matches, score 0', [], false];
        yield 'scoring formats' => [120, [['name' => 'Bonus', 'score' => 150], ['name' => 'Penalty', 'score' => -30], ['name' => 'Zero', 'score' => 0]], 'Score 120', ['Bonus: 150', 'Penalty: -30'], false];
        yield 'zero scoring formats' => [0, [['name' => 'Zero', 'score' => 0]], 'Score 0', [], false];
        yield 'missing title scores' => [null, [], 'Main has no score for this file', [], true];
    }

    /** @param array<int, array{name: string, score: int}> $breakdown
     * @param list<string> $tags
     */
    #[DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(?int $score, array $breakdown, string $summary, array $tags, bool $missingTitle = false): void
    {
        $path = '/library/Show/S01E01.mkv';
        if ($missingTitle) {
            $servarr = self::createStub(ServarrProcessor::class);
            $servarr->method('getEpisodeFilesCustomFormatScores')->willReturn(null);
            $servarr->method('getKnownFilePathsByTitlePath')->willReturn(Result::noOp('Main has no series for /library/Show.'));
            $task = $this->task($this->capturingLogger(), servarr: $servarr);
            $file = new TaskRunFile($path);
            $batch = new BatchContext([$file]);
            $task->beforeBatch($batch);
            $outcome = $batch->getOutcome($file);
            self::assertNotNull($outcome);
            self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
            self::assertSame([false, false, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
            self::assertSame($summary, $outcome->report?->summary);
            self::assertSame([], $outcome->report->details);
            self::assertFalse($batch->shouldContinueBatch());
            return;
        }
        [$task] = $this->taskWithScores($score === null ? [] : [$path => ['totalScore' => $score, 'breakdown' => $breakdown]]);
        $outcome = self::assertSucceeded($task->processItem(new TaskRunFile($path)));

        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame([false, false, false], [$outcome->changed, $outcome->matched, $outcome->wouldChange]);
        self::assertSame($summary, $outcome->report?->summary);
        $details = $tags === [] ? [] : [['kind' => 'tags', 'label' => 'Scoring formats', 'items' => array_map(static fn(string $text): array => ['text' => $text, 'title' => ''], $tags), 'tone' => 'fact']];
        self::assertSame($details, array_map(static fn($detail): array => $detail->toArray(), $outcome->report->details));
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
    }

    public function testAFileWithNoMediaManagerIsSkippedWithTheUpgradableWording(): void
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn(null);

        $task = $this->task($this->capturingLogger(), $contexts);
        (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, new BatchContext([], ['episodeFileScores' => []]));
        $outcome = self::assertSucceeded($task->processItem(new TaskRunFile('/library/Show/Season 01/Show S01E99.mkv')));
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('No media manager is set for this library', $outcome->report?->summary);
    }

    #[DataProvider('connectionNames')]
    public function testTheReportNamesTheOwningConnection(?string $name, string $expected): void
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn($name === null ? null : new MediaManagerPathContext('sonarr', $name, true));
        $path = '/library/Show/Season 01/Show S01E99.mkv';

        $task = $this->task($this->capturingLogger(), $contexts);
        (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, new BatchContext([], ['episodeFileScores' => []]));
        $outcome = self::assertSucceeded($task->processItem(new TaskRunFile($path)));
        self::assertSame($expected . ' has no score for this file', $outcome->report?->summary);
    }

    /**
     * Each scored file becomes a row of the results, with the total and the formats that add or take
     * points joined by " | ", so View Results shows what no column of the Media Table can.
     */
    public function testEachScoredFileIsARowWithItsBreakdownInOneColumn(): void
    {
        $files = [];
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('linkFile')->willReturnCallback(static function (int $job, int $file, ?int $group, array $values) use (&$files): Result {
            $files[$file] = $values;
            return Result::successWithInt(1);
        });
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('updateResultColumns')->willReturn(Result::successWithInt(1));
        [$task, $batch] = $this->taskWithScores([
            '/library/Show/Season 01/S01E01.mkv' => ['totalScore' => 1456, 'breakdown' => [
                ['name' => 'Anime Web Tier 04', 'score' => 1350],
                ['name' => 'x265', 'score' => 0],
                ['name' => 'AAC', 'score' => 100],
                ['name' => 'CR', 'score' => 6],
            ]],
            '/library/Show/Season 01/S01E02.mkv' => ['totalScore' => -10000, 'breakdown' => [['name' => 'BR-DISK', 'score' => -10000]]],
            '/library/Show/Season 01/S01E03.mkv' => ['totalScore' => 0, 'breakdown' => []],
        ]);
        $batch->setResultRecorder(new TaskResultRecorder($repository, $jobs, self::createStub(LoggerInterface::class), 7));
        foreach (['S01E01', 'S01E02', 'S01E03', 'S01E04'] as $index => $episode) {
            $file = new TaskRunFile('/library/Show/Season 01/' . $episode . '.mkv');
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 100 + $index, 'media_entry_ids' => []]);
            self::assertTrue($task->processItem($file)->isSuccess());
        }

        self::assertSame([
            100 => ['score' => 1456, 'scoring_formats' => 'Anime Web Tier 04: 1,350 | AAC: 100 | CR: 6'],
            101 => ['score' => -10000, 'scoring_formats' => 'BR-DISK: -10,000'],
            102 => ['score' => 0, 'scoring_formats' => ''],
        ], $files, 'a file Sonarr has no score for is no row');
    }

    /** The task declares its result columns, which is what puts View Results in the task monitor. */
    public function testTheTaskDeclaresTheScoreColumns(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(ShowCustomFormatScore::class));
        self::assertNotNull($definition);
        self::assertSame(['score', 'scoring_formats'], array_column($definition->getResultColumns(), 'key'));
    }
}
