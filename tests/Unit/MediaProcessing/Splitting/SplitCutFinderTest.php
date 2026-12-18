<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\BlackScreenDetector;
use App\MediaProcessing\Splitting\FaintCutDetector;
use App\MediaProcessing\Splitting\SplitCutFinder;
use App\MediaProcessing\Splitting\SplitCutPlan;
use App\MediaProcessing\Splitting\SplitCutSearch;
use App\MediaProcessing\Splitting\SplitOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\FfprobeChaptersFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * A 1400-second file named for two episodes, whose one cut is expected at 730 seconds and searched
 * for from 590 to 870, with the black screens, nearly black screens, scene changes, and silences
 * each test gives FFmpeg. The search runs with Search for Weaker Signs on unless a test turns it off.
 */
final class SplitCutFinderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;

    /** @var list<string> */
    private array $commands = [];

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryFile('finder', 'episodes.mkv');
    }

    public function testABlackScreenIsTakenAndNoFurtherSearchRuns(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]], faint: [[740.0, 740.2]]);

        self::assertSame([700.5], $plan->cuts);
        self::assertSame([], $plan->unsure);
        self::assertSame(1, count($this->commands), 'Only the black-screen search runs.');
    }

    public function testWithNoBlackScreenOrChapterMarkTheNearlyBlackScreenNearestTheExpectedCutPlacesTheUnconfirmedCut(): void
    {
        $plan = $this->find(faint: [[640.0, 640.1], [735.0, 735.2]], scenes: [[731.0, 30.0]], silences: [[730.5, 731.5]]);

        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $plan->cuts));
        self::assertSame([0 => 700.0], $plan->unconfirmed, 'A weaker sign confirms nothing, so Allow Unconfirmed Cuts still decides the cut.');
        self::assertSame([0 => 'the nearly black screen at 12:15'], $plan->weakSigns);
        self::assertSame([0 => 'nothing confirms the cut at 12:15, at a nearly black screen'], $plan->unsure);
        self::assertSame([], $plan->doubts);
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
        self::assertSame([0 => 'nothing confirms the cut at 12:06, at a scene change during a silence'], $plan->unsure);
        self::assertSame([0 => 'the scene change during a silence at 12:06'], $plan->weakSigns);
        self::assertSame([0 => 700.0], $plan->unconfirmed);
    }

    public function testWithLookForWeakerSignsOffTheWindowIsNotReadAgainAndTheCutStaysAtTheEvenShare(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], weakSigns: false);

        self::assertSame([700.0], $plan->cuts);
        self::assertSame([0 => 700.0], $plan->unconfirmed);
        self::assertSame([], $plan->weakSigns);
        self::assertCount(1, $this->commands, 'Only the black-screen search runs.');
    }

    public function testWithNothingFoundTheCutIsUnconfirmedAsBefore(): void
    {
        $plan = $this->find(scenes: [[728.0, 60.0]]);

        self::assertSame([700.0], $plan->cuts);
        self::assertSame([0 => 700.0], $plan->unconfirmed);
        self::assertNull($plan->cutNote());
    }

    public function testAFileShorterThanItsEpisodesRuntimesSuggestIsNotSearchedFurther(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], runtimes: [1380.0, 1380.0]);

        self::assertSame([0 => 700.0], $plan->unconfirmed);
        self::assertCount(1, $this->commands, 'The search for nearly black screens does not run.');
        self::assertNull($plan->cutNote(), 'The runtimes alone do not say the file holds fewer episodes.');
    }

    public function testWhenTheRuntimesAndTheSeriesOtherFilesBothSayFewerEpisodesTheRowSaysSo(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]], runtimes: [1380.0, 1380.0], series: 1390.0);

        self::assertSame([700.5], $plan->cuts, 'The sentence changes no cut.');
        self::assertSame(
            'The file may hold 1 episode, not the 2 its name gives, because it runs 23:20, about as long as 1 episode of the series usually runs, while the runtimes stored for the 2 episodes in its name add up to 46:00.',
            $plan->cutNote(),
        );
    }

    /** A file named for four episodes that runs as long as two of the series says that two run so long. */
    public function testTheSentenceAboutSeveralEpisodesSaysTheyRun(): void
    {
        $plan = $this->finder()
            ->find($this->file, 1400.0, 4, new SplitCutSearch(0.10, 30.0, 2, [700.0, 700.0, 700.0, 700.0], seriesEpisodeSeconds: 700.0), new SplitOptions());

        self::assertStringContainsString('The file may hold 2 episodes, not the 4 its name gives, because it runs 23:20, about as long as 2 episodes of the series usually run,', (string) $plan->cutNote());
    }

    public function testTheSeriesOtherFilesAloneDoNotSayTheFileHoldsFewer(): void
    {
        // Runtimes that fit the file: a series whose files each hold two stories under one number.
        self::assertNull($this->find(blacks: [[700.0, 701.0]], runtimes: [700.0, 700.0], series: 1390.0)->cutNote());
        self::assertNull($this->find(blacks: [[700.0, 701.0]], series: 1390.0)->cutNote());
    }

    public function testEachCutIsSentAtTheKeyframeNearestItAThousandthBefore(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]]);

        self::assertNull($plan->sent, 'The keyframes are read only for a file that is split.');
        // The cut is at 700.5: the keyframe at 699.96 is nearer than the one at 709.2.
        self::assertSame([699.959], $this->finder(keyframes: [690.0, 699.96, 709.2])->keyframeCuts($this->file, $plan)->sent);
        // A keyframe after the cut is taken when it is the nearer one.
        self::assertSame([700.799], $this->finder(keyframes: [690.0, 700.8])->keyframeCuts($this->file, $plan)->sent);
    }

    public function testACutWithNoKeyframeWithinReachIsSentAsTheWholeSecondBeforeIt(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]]);
        $sent = $this->finder(keyframes: [600.0, 760.0])->keyframeCuts($this->file, $plan);

        self::assertSame([700.0], $sent->sent);
        self::assertNull($sent->cutNote());
    }

    /**
     * A part whose cut has no keyframe within 15 seconds starts on the first keyframe after the cut,
     * however far, so its row says so: with the seconds once the split has read where the part
     * starts, and without them before, as a dry run does.
     */
    public function testAPartFarFromItsCutSaysHowFarAndWhy(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]]);
        $sent = $this->finder(keyframes: [600.0, 760.0])->keyframeCuts($this->file, $plan);

        self::assertSame(
            ['Part 2 starts on the first keyframe after its cut, because no keyframe lies within 15 seconds of the cut.'],
            $sent->farCutNotes(null),
        );
        self::assertSame(
            ['Part 2 starts 24 seconds after its cut, on the first keyframe after it, because no keyframe lies within 15 seconds of the cut.'],
            $sent->farCutNotes([0.0, 724.98]),
        );
        self::assertSame(
            ['Part 2 starts 1 minute 35 seconds after its cut, on the first keyframe after it, because no keyframe lies within 15 seconds of the cut.'],
            $sent->farCutNotes([0.0, 795.6]),
        );
        $near = $this->finder(keyframes: [690.0, 699.96, 709.2])->keyframeCuts($this->file, $plan);
        self::assertSame([], $near->farCutNotes([0.0, 699.96]), 'A part on a keyframe within reach says nothing.');
    }

    public function testKeyframesThatCannotBeReadSendTheWholeSecondAndTheRowSaysSo(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]]);
        $sent = $this->finder(keyframesFail: true)->keyframeCuts($this->file, $plan);

        self::assertSame([700.0], $sent->sent);
        self::assertSame('The keyframes near a cut could not be read, so its part starts on the first keyframe after the whole second before the cut.', $sent->cutNote());
    }

    public function testExpectedSharesMoveWhereEachCutIsSought(): void
    {
        $search = new SplitCutSearch(0.10, 30.0, 2, [], [0.3]);

        self::assertEqualsWithDelta(420.0, $search->expectedAt(1, 2, 1400.0), 0.0001);
        self::assertEqualsWithDelta(700.0, (new SplitCutSearch(0.10, 30.0, 2))->expectedAt(1, 2, 1400.0), 0.0001);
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
    private function find(array $blacks = [], array $faint = [], array $scenes = [], array $silences = [], array $chapters = [], array $runtimes = [], bool $faintFails = false, ?float $series = null, bool $weakSigns = true): SplitCutPlan
    {
        return $this->finder($blacks, $faint, $scenes, $silences, $chapters, $faintFails)
            ->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2, $runtimes, seriesEpisodeSeconds: $series, weakSigns: $weakSigns), new SplitOptions());
    }

    /**
     * @param list<array{float, float}> $blacks
     * @param list<array{float, float}> $faint
     * @param list<array{float, float}> $scenes
     * @param list<array{float, float}> $silences
     * @param list<float> $chapters
     * @param list<float> $keyframes
     */
    private function finder(array $blacks = [], array $faint = [], array $scenes = [], array $silences = [], array $chapters = [], bool $faintFails = false, array $keyframes = [], bool $keyframesFail = false): SplitCutFinder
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
        $probe = FfprobeChaptersFactory::withKeyframes($chapters, $keyframes);
        if ($keyframesFail) {
            $probe = self::createStub(FfprobeClient::class);
            $probe->method('chapterStarts')->willReturn(Result::successWithArray($chapters));
            $probe->method('keyframeTimes')->willReturn(Result::commandFailure('ffprobe could not read the keyframes'));
        }

        return new SplitCutFinder(
            new BlackScreenDetector($runner, $resultHandler, $logger, ToolPaths::offPath()),
            new FaintCutDetector($runner, $resultHandler, $logger, ToolPaths::offPath()),
            $probe,
            $resultHandler,
            $logger,
        );
    }
}
