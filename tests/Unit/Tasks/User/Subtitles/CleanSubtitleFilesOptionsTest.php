<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;
use Tests\Support\Tasks\TaskKeys;

/**
 * CleanSubtitleFiles shipped with `optionsSchema: []` and nothing to turn, while the numbers that
 * decide which lines get deleted sat as literals in SubtitleAdDetector and
 * SubtitleRegexCleaner. Services three other tasks share, so the only way to change one
 * was to change it for all four.
 *
 * What each threshold *does* is pinned in SubtitleAdDetectorTest against the detector
 * itself. What is asserted here is that the run's options get that far.
 */
final class CleanSubtitleFilesOptionsTest extends TestCase
{
    private ?SubtitleCleaningOptions $received = null;

    /**
 * Runs the task over one subtitle and returns the options it handed the cleaner.
 *
 * @param array<string, mixed> $options
 */
    private function clean(array $options): SubtitleCleaningOptions
    {
        $this->received = null;

        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('cleanSubtitle')->willReturnCallback(
            function (
                TaskRunFile $item,
                SubtitleFile $file,
                ?int $streamOrder = null,
                ?SubtitleCleaningOptions $cleaningOptions = null,
            ): Result {
                $this->received = $cleaningOptions;
                return Result::success();
            },
        );

        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createSubtitleFile')->willReturn(self::createStub(SubtitleFile::class));

        $config = self::createStub(Config::class);
        $masterOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($masterOptions);
        $masterOptions->method('isDryRun')->willReturn(false);
        $masterOptions->method('isIgnoreErrors')->willReturn(false);
        $masterOptions->method('getDelaySeconds')->willReturn(0);

        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        $task = new CleanSubtitleFiles(
            $config,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $taskRunFileFactory,
            $workflow,
            $runOptions,
            SubtitleFilePlanAdmissionFactory::withoutPlan(),
            new \App\Core\Utils\SubtitleLanguageFromName(new \App\Core\Utils\LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            self::createStub(\App\Core\Files\OutputTempPathProvider::class),
            self::createStub(\App\MediaProcessing\Pipeline\Services\FileInstaller::class),
        );

        self::assertTrue($task->processItem(new TaskRunFile('/library/Show/S01E01.en.srt'))->isSuccess());
        self::assertInstanceOf(
            SubtitleCleaningOptions::class,
            $this->received,
            'the run must have reached the cleaner with an options object, not null',
        );

        return $this->received;
    }

    public function testTheDefaultsAreTheBehaviorTheTaskAlwaysHad(): void
    {
        $received = $this->clean([]);

        self::assertSame(3, $received->purgeThreshold);
        self::assertSame(1.0, $received->adBlockGapSeconds);
        self::assertSame(2.0, $received->openingGraceSeconds);
        self::assertSame(['en', 'enm', 'und'], $received->languages, 'the ad profile is English, so the gate is on by default');
        self::assertSame(CueTextCorrection::cases(), $received->corrections, 'every correction the parser made runs by default');
    }

    public function testEachCorrectionReachesTheCleaner(): void
    {
        $received = $this->clean(['fix_music_notes' => false, 'repair_broken_characters' => false]);

        self::assertSame([CueTextCorrection::EscapeCodes, CueTextCorrection::StrayCueNumbers, CueTextCorrection::MalformedTimingLines], $received->corrections);
    }

    public function testEachOptionReachesTheCleaner(): void
    {
        $received = $this->clean([
            'purge_threshold'       => 2,
            'ad_block_gap_seconds'  => 3.0,
            'opening_grace_seconds' => 0.0,
            'cleaning_languages'          => [],
        ]);

        self::assertSame(2, $received->purgeThreshold);
        self::assertSame(3.0, $received->adBlockGapSeconds);
        self::assertSame(0.0, $received->openingGraceSeconds);
        self::assertSame([], $received->languages);
    }

    /**
 * Half a second is a reasonable gap to ask for, and it must survive the trip. The
 * companion guard is testTheSecondsFieldsDeclareAFractionalStep() below. Without
 * that, TaskHandler rounds this to 0 long before the task sees it.
 */
    public function testAFractionalGapSurvivesRatherThanRoundingToZero(): void
    {
        $received = $this->clean(['ad_block_gap_seconds' => 0.5]);

        self::assertSame(0.5, $received->adBlockGapSeconds);
    }

    /** A CLI `--option purge_threshold=0` must not empty the file. */
    public function testAThresholdBelowOneIsClamped(): void
    {
        $received = $this->clean(['purge_threshold' => 0]);

        self::assertSame(1, $received->purgeThreshold);
    }

    /**
 * TaskHandler::coerceNumber() casts a `number` field with `Cast::toInt()` unless it
 * declares a fractional `step`. Both of these default to a whole number (1.0 and 2.0),
 * which is exactly why TaskOptionSchemaContractTest cannot catch them: its rule is
 * "fractional default, whole step". Their *range* is fractional, so the step is the
 * only thing making 0.5 expressible.
 */
    public function testTheSecondsFieldsDeclareAFractionalStep(): void
    {
        $schema = (new TaskRegistry())->all()[TaskKeys::of(CleanSubtitleFiles::class)]->getOptionsSchema();

        $steps = [];
        foreach ($schema as $field) {
            if (!is_array($field)) {
                continue;
            }
            $key = Cast::toString($field['key'] ?? '');
            if (str_ends_with($key, '_seconds')) {
                // Read the step exactly as TaskHandler::coerceNumber() does.
                $steps[$key] = isset($field['step']) ? Cast::toFloat($field['step']) : 1.0;
            }
        }

        self::assertNotEmpty($steps, 'the seconds fields must still be in the schema');
        foreach ($steps as $key => $step) {
            self::assertNotSame(
                0.0,
                fmod($step, 1.0),
                $key . ' takes fractional seconds but declares a whole step, so TaskHandler '
                . 'will int-cast it and 0.5 becomes 0.',
            );
        }
    }

    /**
     * Clean Subtitle Files takes SSA by default, which the cleaner reads by the ASS rules, and a set
     * saved before it did, which holds SRT and ASS, follows the new default.
     */
    public function testSsaIsCleanedByDefaultAndAnEarlierSetFollows(): void
    {
        $task = (new \ReflectionClass(\App\Tasks\User\Subtitles\CleanSubtitleFiles::class))->getAttributes(\App\Tasks\Contracts\Task::class)[0]->newInstance();

        self::assertSame(['srt', 'ass', 'ssa'], $task->defaults['include_extensions']);
        self::assertSame(['srt', 'ass'], $task->sharedOptionEarlierDefaults['include_extensions'][0]['value']);
    }
}
