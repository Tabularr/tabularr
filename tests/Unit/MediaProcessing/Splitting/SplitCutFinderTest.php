<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\FaintCutDetector;
use App\MediaProcessing\Splitting\SplitCutFinder;
use App\MediaProcessing\Splitting\SplitCutPlan;
use App\MediaProcessing\Splitting\SplitCutSearch;
use App\MediaProcessing\Splitting\SplitOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\FfprobeChaptersFactory;
use Tests\Support\ToolPaths;

/**
 * A 1400-second file named for two episodes, whose one cut is expected at 730 seconds and searched
 * for from 590 to 870, with the black screens, nearly black screens, scene changes, and silences
 * each test gives FFmpeg.
 */
final class SplitCutFinderTest extends TestCase
{
    private string $file;

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'finder');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testABlackScreenIsTakenAndNoFurtherSearchRuns(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]], faint: [[740.0, 740.2]]);

        self::assertSame([700.5], $plan->cuts);
        self::assertSame([], $plan->unsure);
        self::assertSame(1, count($this->commands), 'Only the black-screen search runs.');
    }

    public function testWithNoBlackScreenOrChapterMarkTheNearlyBlackScreenNearestTheExpectedCutIsTakenAndIsUnsure(): void
    {
        $plan = $this->find(faint: [[640.0, 640.1], [735.0, 735.2]], scenes: [[731.0, 30.0]], silences: [[730.5, 731.5]]);

        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $plan->cuts));
        self::assertSame([], $plan->unconfirmed);
        self::assertSame([0 => 'the cut at 12:15 is at a nearly black screen'], $plan->unsure);
        self::assertSame([0 => 'No black screen or chapter mark near 11:40, so the cut is at the nearly black screen at 12:15.'], $plan->doubts);
        $timeline = $plan->timeline(1400.0, 1, [1, 2], []);
        self::assertSame([[640.0, 640.1], [735.0, 735.2]], $timeline['faint']);
        self::assertSame([731.0], $timeline['scenes']);
    }

    public function testAChapterMarkStillComesBeforeANearlyBlackScreen(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], chapters: [720.0]);

        self::assertSame([720.0], $plan->cuts);
        self::assertCount(1, $this->commands);
    }

    public function testWithNoNearlyBlackScreenTheSceneChangeDuringASilenceNearestTheExpectedCutIsTaken(): void
    {
        $plan = $this->find(scenes: [[650.0, 40.0], [726.0, 25.0], [728.0, 60.0]], silences: [[649.8, 650.4], [725.9, 726.3]]);

        // The scene change at 728 is nearest but heard over sound, so the one at 726 is taken.
        self::assertSame([726.0], $plan->cuts);
        self::assertSame([0 => 'the cut at 12:06 is at a scene change during a silence'], $plan->unsure);
        self::assertSame([0 => 'No black screen or chapter mark near 11:40, so the cut is at the scene change during a silence at 12:06.'], $plan->doubts);
        self::assertSame([], $plan->unconfirmed);
    }

    public function testWithNothingFoundTheCutIsUnconfirmedAsBefore(): void
    {
        $plan = $this->find(scenes: [[728.0, 60.0]]);

        self::assertSame([700.0], $plan->cuts);
        self::assertSame([0 => 700.0], $plan->unconfirmed);
        self::assertNull($plan->cutNote());
    }

    public function testAFileShorterThanItsEpisodesRuntimesSuggestIsNotSearchedFurtherAndItsRowSaysWhy(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], runtimes: [1380.0, 1380.0]);

        self::assertSame([0 => 700.0], $plan->unconfirmed);
        self::assertCount(1, $this->commands, 'The search for nearly black screens does not run.');
        self::assertSame('The file runs 23:20, but the runtimes of its episodes add up to 46:00, so it may hold fewer episodes than its name gives.', $plan->cutNote());
    }

    public function testRuntimesThatFitTheFileOrAreNotAllKnownLeaveTheSearchOn(): void
    {
        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $this->find(faint: [[735.0, 735.2]], runtimes: [700.0, 720.0])->cuts));
        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $this->find(faint: [[735.0, 735.2]], runtimes: [1380.0, null])->cuts));
    }

    public function testAFailedSearchForNearlyBlackScreensLeavesTheCutUnconfirmedAndTheRowSaysWhatWasNotUsed(): void
    {
        $plan = $this->find(faintFails: true);

        self::assertSame([0 => 700.0], $plan->unconfirmed);
        self::assertSame('The search for nearly black screens and scene changes during a silence failed, so the cuts were looked for without it.', $plan->cutNote());
    }

    /**
     * @param list<array{float, float}> $blacks
     * @param list<array{float, float}> $faint
     * @param list<array{float, float}> $scenes Each scene change's time and score.
     * @param list<array{float, float}> $silences
     * @param list<float> $chapters
     * @param list<float|null> $runtimes
     */
    private function find(array $blacks = [], array $faint = [], array $scenes = [], array $silences = [], array $chapters = [], array $runtimes = [], bool $faintFails = false): SplitCutPlan
    {
        $this->commands = [];
        $output = '';
        $runner = self::createStub(CommandRunner::class);
        $runner->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use (&$output, $blacks, $faint, $scenes, $silences, $faintFails): Result {
            $argv = $command->argv();
            $this->commands[] = implode(' ', $argv);
            $from = (float) $argv[(int) array_search('-ss', $argv, true) + 1];
            $line = implode(' ', $argv);
            $lines = [];
            if (str_contains($line, 'scdet')) {
                if ($faintFails) {
                    return Result::commandFailure('No such filter: scdet');
                }
                foreach ($faint as [$start, $end]) {
                    $lines[] = sprintf('[blackdetect @ 0x1] black_start:%s black_end:%s black_duration:%s', $start - $from, $end - $from, $end - $start);
                }
                foreach ($scenes as [$time, $score]) {
                    $lines[] = sprintf('[scdet @ 0x2] lavfi.scd.score: %s, lavfi.scd.time: %s', $score, $time - $from);
                }
                foreach ($silences as [$start, $end]) {
                    $lines[] = sprintf('[silencedetect @ 0x3] silence_start: %s', $start - $from);
                    $lines[] = sprintf('[silencedetect @ 0x3] silence_end: %s | silence_duration: %s', $end - $from, $end - $start);
                }
            } else {
                foreach ($blacks as [$start, $end]) {
                    $lines[] = sprintf('black_start:%s black_end:%s black_duration:%s', $start - $from, $end - $from, $end - $start);
                }
            }
            $output = implode("\n", $lines);

            return Result::success();
        });
        $resultHandler = self::createStub(ResultHandler::class);
        $logger = self::createStub(LoggerInterface::class);
        $finder = new SplitCutFinder(
            new BlackScreenDetector($runner, $resultHandler, $logger, ToolPaths::offPath()),
            new FaintCutDetector($runner, $resultHandler, $logger, ToolPaths::offPath()),
            FfprobeChaptersFactory::at(...$chapters),
            $resultHandler,
            $logger,
        );

        return $finder->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2, $runtimes), new SplitOptions());
    }
}
