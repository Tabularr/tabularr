<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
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
 * each test gives FFmpeg.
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

    /** A nearly black screen is a break of its own, so the cut is made there and is unsure. */
    public function testWithNoBlackScreenOrChapterMarkTheCutIsAtTheNearlyBlackScreenNearestTheExpectedCut(): void
    {
        $plan = $this->find(faint: [[640.0, 640.1], [735.0, 735.2]], scenes: [[731.0, 30.0]], silences: [[730.5, 731.5], [734.9, 735.4]]);

        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $plan->cuts));
        self::assertSame([], $plan->missing, 'The cut was found.');
        self::assertSame([0 => 'a nearly black screen'], $plan->doubts);
        self::assertSame('Cut at 12:15, at a nearly black screen.', $plan->cutNote());
        self::assertSame([0 => 'the cut at 12:15 can be in a dark scene'], $plan->unsure);
        $timeline = $plan->timeline(1400.0, 1, [1, 2], []);
        self::assertSame([[640.0, 640.1], [735.0, 735.2]], $timeline['faint']);
        self::assertSame([731.0], $timeline['scenes']);
    }

    /**
     * A nearly black screen heard over sound is no break, so the scene change during a silence is
     * taken, and the nearly black screen is still drawn for Choose Where to Cut.
     */
    public function testANearlyBlackScreenOverSoundGivesWayToASceneChangeDuringASilence(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], scenes: [[731.0, 30.0]], silences: [[730.5, 731.5]]);

        self::assertSame([731.0], $plan->cuts);
        self::assertSame([0 => 'a scene change during a silence'], $plan->doubts);
        self::assertSame([[735.0, 735.2]], $plan->timeline(1400.0, 1, [1, 2], [])['faint']);
    }

    /**
     * With nothing else in the window, a nearly black screen heard over sound leaves the cut
     * missing, and the plan keeps where it was, so the row of a file left whole names it.
     */
    public function testANearlyBlackScreenOverSoundAloneLeavesTheCutMissing(): void
    {
        $plan = $this->find(faint: [[640.0, 640.1], [735.0, 735.2]]);

        self::assertSame([0 => 700.0], $plan->missing);
        self::assertSame([0 => 735.1], array_map(static fn(float $time): float => round($time, 3), $plan->blacksOverSound));
        self::assertSame(
            'The nearly black screen at 12:15 is not taken as a break, because the sound goes on through it.',
            $plan->blacksOverSoundNote(),
        );
        self::assertSame([[640.0, 640.1], [735.0, 735.2]], $plan->timeline(1400.0, 1, [1, 2], [])['faint']);
    }

    /** A file with no sound has no silence, so a nearly black screen in it still marks a break. */
    public function testInAFileWithNoSoundANearlyBlackScreenStillMarksABreak(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], sound: false);

        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $plan->cuts));
        self::assertSame([0 => 'a nearly black screen'], $plan->doubts);
        self::assertNull($plan->blacksOverSoundNote());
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
        self::assertSame([], $plan->missing);
        self::assertSame([0 => 'a scene change during a silence'], $plan->doubts);
        self::assertSame('Cut at 12:06, at a scene change during a silence.', $plan->cutNote());
        self::assertSame([0 => 'the cut at 12:06 can be inside an episode'], $plan->unsure);
    }

    /** A cut found nowhere stands at the even share, which the plan names as missing. */
    public function testWithNothingFoundTheCutIsMissingAndStandsAtTheEvenShare(): void
    {
        $plan = $this->find(scenes: [[728.0, 60.0]]);

        self::assertSame([700.0], $plan->cuts);
        self::assertSame([0 => 700.0], $plan->missing);
        self::assertSame('Cut at 11:40, at half of the file\'s length.', $plan->cutNote());
        self::assertSame([0 => 'the cut at 11:40 is at half of the file\'s length'], $plan->unsure);
        self::assertCount(2, $this->commands, 'The window is read for black screens and then for the weaker signs.');
    }

    /** Each cut of a file of three episodes is looked for by itself, so one can be found and one missing. */
    public function testEachCutOfThreeEpisodesIsLookedForByItself(): void
    {
        // The cuts are expected at 630 and 1230 and stand at 600 and 1200 when nothing is found.
        $plan = $this->finder(faint: [[1250.0, 1250.4]], silences: [[1249.9, 1250.6]])
            ->find($this->file, 1800.0, 3, new SplitCutSearch(0.10, 30.0, 2), new SplitOptions())->getValue();

        self::assertSame([600.0, 1250.2], $plan->cuts);
        self::assertSame([0 => 600.0], $plan->missing);
        self::assertSame([
            0 => 'an even share of the file\'s length',
            1 => 'a nearly black screen',
        ], $plan->doubts);
    }

    /**
     * Two wide windows can find the first cut after the second. The cuts are then put in order, and
     * each sentence and each missing cut keeps the position of its own cut.
     */
    public function testWhatIsSaidOfACutFollowsItWhenTheCutsAreFoundOutOfOrder(): void
    {
        // The cuts are expected at 600 and 1200 and searched for 900 seconds either side. The
        // chapter mark at 1300 lies in both windows, and only the first is given a nearer one.
        $plan = $this->finder(chapters: [1190.0])
            ->find($this->file, 1800.0, 3, new SplitCutSearch(0.35, 0.0, 2, [], [0.65, 0.2]), new SplitOptions())->getValue();

        self::assertSame([360.0, 1190.0], $plan->cuts);
        self::assertSame([0 => 360.0], $plan->missing);
        self::assertSame('a chapter mark', $plan->doubts[1] ?? null);
    }

    /** The runtimes say the file holds fewer episodes, so the weaker signs are not looked for and the row says why. */
    public function testAFileShorterThanItsEpisodesRuntimesSuggestIsNotSearchedFurther(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], runtimes: [1380.0, 1380.0]);

        self::assertSame([0 => 700.0], $plan->missing);
        self::assertCount(1, $this->commands, 'The search for nearly black screens does not run.');
        self::assertSame(
            ['Tabularr looked only for black screens and chapter marks, because the file may hold fewer episodes than its name gives: it runs 23:20, while the 2 episodes in its name run 46:00 together.'],
            $plan->notes,
        );
    }

    /** A cut that a black screen places needs no further search, so the row does not say one was left out. */
    public function testAFoundCutSaysNothingOfTheSearchLeftOut(): void
    {
        self::assertSame([], $this->find(blacks: [[700.0, 701.0]], runtimes: [1380.0, 1380.0])->notes);
    }

    /** When the series' other files agree, that sentence says why the search was left out. */
    public function testTheSentenceAboutFewerEpisodesSaysWhatWasLookedFor(): void
    {
        self::assertSame(
            [
                'The file may hold only 1 episode, because it runs 23:20, while the 2 episodes in its name run 46:00 together.',
                'For that reason, Tabularr looked only for black screens and chapter marks.',
            ],
            $this->find(faint: [[735.0, 735.2]], runtimes: [1380.0, 1380.0], series: 1390.0)->notes,
        );
    }

    public function testWhenTheRuntimesAndTheSeriesOtherFilesBothSayFewerEpisodesTheRowSaysSo(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]], runtimes: [1380.0, 1380.0], series: 1390.0);

        self::assertSame([700.5], $plan->cuts, 'The sentence changes no cut.');
        self::assertSame(
            'The file may hold only 1 episode, because it runs 23:20, while the 2 episodes in its name run 46:00 together.',
            $plan->cutNote(),
        );
    }

    /** A file named for four episodes that runs as long as two of the series says that two run so long. */
    public function testTheSentenceAboutSeveralEpisodesSaysTheyRun(): void
    {
        $plan = $this->finder()
            ->find($this->file, 1400.0, 4, new SplitCutSearch(0.10, 30.0, 2, [700.0, 700.0, 700.0, 700.0], seriesEpisodeSeconds: 700.0), new SplitOptions())->getValue();

        self::assertStringContainsString('The file may hold only 2 episodes, because it runs 23:20, while the 4 episodes in its name run ', (string) $plan->cutNote());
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
        self::assertSame([699.959], $this->finder(keyframes: [690.0, 699.96, 709.2])->keyframeCuts($this->file, $plan)->getValue()->sent);
        // A keyframe after the cut is taken when it is the nearer one.
        self::assertSame([700.799], $this->finder(keyframes: [690.0, 700.8])->keyframeCuts($this->file, $plan)->getValue()->sent);
    }

    public function testACutWithNoKeyframeWithinReachIsSentAsTheWholeSecondBeforeIt(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]]);
        $sent = $this->finder(keyframes: [600.0, 760.0])->keyframeCuts($this->file, $plan)->getValue();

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
        $sent = $this->finder(keyframes: [600.0, 760.0])->keyframeCuts($this->file, $plan)->getValue();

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
        $near = $this->finder(keyframes: [690.0, 699.96, 709.2])->keyframeCuts($this->file, $plan)->getValue();
        self::assertSame([], $near->farCutNotes([0.0, 699.96]), 'A part on a keyframe within reach says nothing.');
    }

    public function testKeyframesThatCannotBeReadSendTheWholeSecondAndTheRowSaysSo(): void
    {
        $plan = $this->find(blacks: [[700.0, 701.0]]);
        $sent = $this->finder(keyframesFail: true)->keyframeCuts($this->file, $plan)->getValue();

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
        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $this->find(faint: [[735.0, 735.2]], silences: [[734.9, 735.4]], runtimes: [700.0, 720.0])->cuts));
        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $this->find(faint: [[735.0, 735.2]], silences: [[734.9, 735.4]], runtimes: [1380.0, null])->cuts));
    }

    public function testAFailedSearchForWeakerSignsLeavesTheCutMissingAndTheRowSaysWhatWasNotLookedFor(): void
    {
        $plan = $this->find(faintFails: 'Conversion failed!');

        self::assertSame([0 => 700.0], $plan->missing);
        self::assertSame(['Tabularr looked only for black screens and chapter marks, because the search for nearly black screens and scene changes failed. The log of this run says why.'], $plan->notes);
    }

    /** An FFmpeg without one of the filters fails each search the same way, so the row says which FFmpeg can. */
    public function testAnFfmpegWithoutTheSceneFilterIsNamedWithWhatToDo(): void
    {
        $plan = $this->find(faintFails: "[AVFilterGraph @ 0x1] No such filter: 'scdet'");

        self::assertSame([0 => 700.0], $plan->missing);
        self::assertSame(
            ['Tabularr looked only for black screens and chapter marks, because the FFmpeg it runs cannot find scene changes. FFmpeg 4.3 and later can, and ' . NameMark::of(SettingsPath::Tools->value) . ' sets which FFmpeg Tabularr runs.'],
            $plan->notes,
        );
    }

    /** A failed search for black screens is said, because the row would otherwise claim there was none. */
    public function testAFailedSearchForBlackScreensIsSaidOnTheRow(): void
    {
        $plan = $this->find(faint: [[735.0, 735.2]], silences: [[734.9, 735.4]], blackFails: true);

        self::assertSame([735.1], array_map(static fn(float $cut): float => round($cut, 3), $plan->cuts));
        self::assertSame(['The search for black screens failed, so a black screen between the episodes may have been missed. The log of this run says why.'], $plan->notes);
    }

    /**
     * @param list<array{float, float}> $blacks
     * @param list<array{float, float}> $faint
     * @param list<array{float, float}> $scenes Each scene change's time and score.
     * @param list<array{float, float}> $silences
     * @param list<float> $chapters
     * @param list<float|null> $runtimes
     */
    private function find(array $blacks = [], array $faint = [], array $scenes = [], array $silences = [], array $chapters = [], array $runtimes = [], string $faintFails = '', ?float $series = null, bool $blackFails = false, bool $sound = true): SplitCutPlan
    {
        return $this->finder($blacks, $faint, $scenes, $silences, $chapters, $faintFails, blackFails: $blackFails, sound: $sound)
            ->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2, $runtimes, seriesEpisodeSeconds: $series), new SplitOptions())->getValue();
    }

    /**
     * @param list<array{float, float}> $blacks
     * @param list<array{float, float}> $faint
     * @param list<array{float, float}> $scenes
     * @param list<array{float, float}> $silences
     * @param list<float> $chapters
     * @param list<float> $keyframes
     * @param bool $sound whether the file has a sound track, which FFmpeg lists as an audio stream
     */
    private function finder(array $blacks = [], array $faint = [], array $scenes = [], array $silences = [], array $chapters = [], string $faintFails = '', array $keyframes = [], bool $keyframesFail = false, bool $blackFails = false, bool $sound = true, float $videoStart = 0.0, float $fileStart = 0.0): SplitCutFinder
    {
        $this->commands = [];
        $output = '';
        $runner = self::createStub(CommandRunner::class);
        $runner->method('output')->willReturnCallback(static function () use (&$output): string {
            return $output;
        });
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use (&$output, $blacks, $faint, $scenes, $silences, $faintFails, $blackFails, $sound): Result {
            $argv = $command->argv();
            $this->commands[] = implode(' ', $argv);
            $sought = array_search('-ss', $argv, true);
            $from = $sought === false ? 0.0 : (float) $argv[$sought + 1];
            $line = implode(' ', $argv);
            $lines = [];
            if (str_contains($line, 'scdet')) {
                if ($faintFails !== '') {
                    $output = $faintFails;

                    return Result::commandFailure('Command failed with exit code 8.');
                }
                // FFmpeg lists the file's streams before what its filters find.
                if ($sound) {
                    $lines[] = '  Stream #0:1(eng): Audio: aac (LC), 48000 Hz, stereo, fltp (default)';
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
            } elseif ($blackFails) {
                return Result::commandFailure('Command failed with exit code 8.');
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
        $probe = FfprobeChaptersFactory::withKeyframes($chapters, $keyframes, $videoStart, $fileStart);
        if ($keyframesFail) {
            $probe = self::createStub(FfprobeClient::class);
            $probe->method('chapterStarts')->willReturn(Result::successWithArray($chapters));
            $probe->method('videoTiming')->willReturn(Result::commandFailure('ffprobe could not read the video stream'));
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

    /**
     * Every time of the plan counts from the start of the video, which starts half a second after the
     * sound here, in a file whose own timestamps start three hours in. FFmpeg's filters count from the
     * start of the file and a chapter mark is in the file's own timestamps.
     */
    public function testEachPlaceIsCountedFromTheStartOfAVideoThatStartsAfterItsSound(): void
    {
        $find = fn(SplitCutFinder $finder): SplitCutPlan => $finder->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2), new SplitOptions())->getValue();

        $black = $find($this->finder(blacks: [[731.5, 733.5]], chapters: [10800.0, 10900.5], videoStart: 10800.5, fileStart: 10800.0));
        self::assertSame([732.0], $black->cuts);
        self::assertSame([[731.0, 733.0]], $black->blacks);
        self::assertSame([100.0], $black->chapters, 'the mark at the start of the file is before the video');
        // The window of the video is read, 590 to 870 seconds of it, which starts half a second later in the file.
        self::assertSame([[590.0, 870.0]], $black->windows);
        self::assertStringContainsString('trim=start=590.500000:end=870.500000,', $this->commands[0]);

        self::assertSame([735.0], $find($this->finder(chapters: [11535.5], videoStart: 10800.5, fileStart: 10800.0))->cuts);

        $faint = $find($this->finder(faint: [[735.5, 735.7]], scenes: [[740.5, 30.0]], silences: [[734.0, 741.0]], videoStart: 10800.5, fileStart: 10800.0));
        self::assertSame([735.1], $faint->cuts);
        self::assertSame([[735.0, 735.2]], $faint->faint);
        self::assertSame([740.0], $faint->scenes);
        self::assertStringContainsString('trim=start=590.500000:end=870.500000,', $this->commands[1]);
        self::assertSame([740.0], $find($this->finder(scenes: [[740.5, 30.0]], silences: [[740.0, 741.0]], videoStart: 10800.5, fileStart: 10800.0))->cuts);
    }

    /** A video that starts with the file, or before its sound, moves nothing, wherever the file's own timestamps start. */
    public function testAVideoThatStartsTheFileMovesNothing(): void
    {
        $plan = $this->finder(blacks: [[731.0, 733.0]], chapters: [10800.4, 10900.4], videoStart: 10800.4, fileStart: 10800.4)->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2), new SplitOptions())->getValue();

        self::assertSame([732.0], $plan->cuts);
        self::assertSame([100.0], $plan->chapters);
    }

    /**
     * A seek to the window lands on the keyframe after it in an MPEG transport stream, so both searches
     * are sought to a second before the keyframe the window's first picture is decoded from, however far
     * back that stands, and FFmpeg leaves out the pictures before the window.
     */
    public function testTheSearchIsSoughtToBeforeTheKeyframeBeforeItsWindow(): void
    {
        $find = function (float ...$keyframes): string {
            $plan = $this->finder(faint: [[735.5, 735.7]], silences: [[734.0, 741.0]], keyframes: array_values($keyframes), videoStart: 10800.5, fileStart: 10800.0)
                ->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2), new SplitOptions())->getValue();
            self::assertSame([735.1], $plan->cuts, 'The times count from the seek, wherever it is.');
            self::assertCount(2, $this->commands);

            return implode("\n", $this->commands);
        };

        $near = $find(580.0, 588.0, 592.0);
        self::assertSame(2, substr_count($near, '-ss 587.5 -i '));
        self::assertSame(2, substr_count($near, '-t 283 '), 'The search ends where the window does.');
        self::assertSame(2, substr_count($near, 'trim=start=3.000000:end=283.000000,'));

        self::assertSame(2, substr_count($find(100.0, 592.0), '-ss 99.5 -i '), 'Keyframes can stand minutes apart.');
        self::assertStringNotContainsString('-ss ', $find(0.4, 592.0), 'A keyframe in the first second is read from the start of the file.');
        self::assertStringNotContainsString('-ss ', $find());
    }

    /** A file whose keyframes cannot be read is searched all the same, from the window's own start. */
    public function testAFileWhoseKeyframesCannotBeReadIsSoughtToTheWindow(): void
    {
        $plan = $this->finder(blacks: [[731.0, 733.0]], keyframesFail: true)->find($this->file, 1400.0, 2, new SplitCutSearch(0.10, 30.0, 2), new SplitOptions())->getValue();

        self::assertSame([732.0], $plan->cuts);
        self::assertStringContainsString('-ss 590 -i ', $this->commands[0]);
        self::assertStringNotContainsString('trim=', $this->commands[0]);
    }
}
