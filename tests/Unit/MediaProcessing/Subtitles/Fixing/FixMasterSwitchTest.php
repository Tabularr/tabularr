<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * Every master switch of the Fix options covers all of its parts, so a step under a switch
 * that is off never runs, whatever its own option says.
 *
 * Each case runs one made-up subtitle twice with the master switch off, once with the step
 * under it off and once with it on, and the two results must match. A second check runs the
 * same pair with the master switch on, where the results must differ, which shows that the
 * subtitle gives the step something to change and the first check is not passing by chance.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixMasterSwitchTest extends TestCase
{
    /**
     * A subtitle with something for every step under a master switch: a cue too short to
     * read, a repeated cue, a nearly repeated cue, two overlapping cues, a crowded cue, a cue
     * with lyrics and dialogue, a cue with a sound description and dialogue, a line longer
     * than the wrap length, short rows, two uneven rows, a short dialogue pair, and a fast
     * repeated cue.
     */
    private const string TEXT = "1\n00:00:01,000 --> 00:00:03,000\nI was going to\n\n"
        . "2\n00:00:03,050 --> 00:00:03,150\nsay this first.\n\n"
        . "3\n00:00:05,000 --> 00:00:07,000\nHold on.\n\n"
        . "4\n00:00:07,000 --> 00:00:09,000\nHold on.\n\n"

        . "5\n00:00:09,500 --> 00:00:11,000\nWait for me.\n\n"
        . "6\n00:00:11,000 --> 00:00:12,500\nWait for me!\n\n"
        . "7\n00:00:13,000 --> 00:00:16,000\nI think we should go now.\n\n"
        . "8\n00:00:15,000 --> 00:00:18,000\nThe road closes at nine.\n\n"
        . "9\n00:00:19,000 --> 00:00:27,000\nWe walked along the river for an hour and a half,\nthen we turned back toward the old mill by the bridge,\nand by then the sun had already gone down behind us.\n\n"
        . "10\n00:00:28,000 --> 00:00:32,000\n\u{266A} Singing in the rain \u{266A}\nWhat a lovely song that is.\n\n"
        . "11\n00:00:33,000 --> 00:00:37,000\n[DOOR SLAMS]\nWho is out there in the dark?\n\n"
        . "12\n00:00:38,000 --> 00:00:42,000\nThis is a really long line of dialogue that keeps on going well past the wrap length.\n\n"
        . "13\n00:00:43,000 --> 00:00:46,000\nShe said\nyes.\n\n"
        . "130\n00:00:46,200 --> 00:00:46,900\nOh,\nwhat a lovely morning it is today.\n\n"
        . "14\n00:00:47,000 --> 00:00:50,000\n- Yes.\n- No.\n\n"
        . "15\n00:00:51,000 --> 00:00:54,000\nThat was the end of it.\n\n"
        . "16\n00:01:05,000 --> 00:01:05,300\nGo now.\n\n"
        . "17\n00:01:05,300 --> 00:01:05,600\nGo now.\n\n";

    private FixPreviewFactory $fixture;

    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        $config->method('runOptions')->willReturn(new RunOptions([]));
        $this->fixture = new FixPreviewFactory($config, self::createStub(DisplayUtils::class));
    }

    /** @return iterable<string, array{string, string}> */
    public static function stepsUnderAMaster(): iterable
    {
        foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $master => $steps) {
            foreach ($steps as $step) {
                yield "{$step} under {$master}" => [$master, $step];
            }
        }
    }

    #[DataProvider('stepsUnderAMaster')]
    public function testAStepUnderAMasterThatIsOffNeverRuns(string $master, string $step): void
    {
        $off = $this->fixed([$master => false, $step => false]);
        $on = $this->fixed([$master => false, $step => true]);

        self::assertSame($off, $on, "{$step} changed the subtitle while {$master} was off.");
    }

    #[DataProvider('stepsUnderAMaster')]
    public function testTheSubtitleGivesEveryStepSomethingToChange(string $master, string $step): void
    {
        $off = $this->fixed([$master => true, $step => false], $master);
        $on = $this->fixed([$master => true, $step => true], $master);

        self::assertNotSame($off, $on, "{$step} changed nothing in the test subtitle, so the check with {$master} off proves nothing.");
    }

    /**
     * Every master switch of the mapper folds its steps away in the Task Picker too, so a
     * person never sees an option that would do nothing while its switch is off.
     */
    public function testTheOptionsSchemaHangsEveryStepOnTheSwitchThatCoversIt(): void
    {
        $dependsOn = [];
        foreach (FixSubtitleFiles::OPTIONS_SCHEMA as $field) {
            if (isset($field['depends_on'])) {
                $dependsOn[$field['key']] = $field['depends_on'];
            }
        }

        foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $master => $steps) {
            foreach ($steps as $step) {
                $parent = $dependsOn[$step] ?? null;
                $chain = [];
                while ($parent !== null && !in_array($parent, $chain, true)) {
                    $chain[] = $parent;
                    $parent = $dependsOn[$parent] ?? null;
                }
                self::assertContains($master, $chain, "{$step} is not folded away while {$master} is off.");
            }
        }
    }

    /**
     * The subtitle as Fix Subtitle Files writes it with every step under a master switch on,
     * except as `$options` says, and without the cleaner, which these switches do not cover.
     *
     * @param array<string, bool> $options
     * @param string|null $only the one master switch whose steps are turned on, while every
     *                          other option keeps its default, so another step cannot undo
     *                          the change this one makes, as Unwrap Short Lines undoes Keep
     *                          Line Breaks by joining the rows it keeps
     */
    private function fixed(array $options, ?string $only = null): string
    {
        $all = ['clean_first' => false];
        foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $master => $steps) {
            // A master switch that covers the one named stays on, or it would turn the named one off.
            if ($only !== null && $master !== $only && !in_array($only, $steps, true)) {
                continue;
            }
            $all[$master] = true;
            foreach ($steps as $step) {
                $all[$step] = true;
            }
        }
        // Merge Duplicates Only narrows Merge Duplicate Cues, so it starts off and shows its effect when turned on.
        $all['only_merge_duplicate'] = false;
        // Repair Timing Mistakes ends cue 7 where cue 8 starts, which would leave Merge
        // Overlapping Cues no overlap to merge, so it stays off.
        $all['repair_timing'] = false;
        $result = $this->fixture->preview->fromText(self::TEXT, 'Show.en.srt', [...$all, ...$options]);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue()['afterText'];
    }
}
