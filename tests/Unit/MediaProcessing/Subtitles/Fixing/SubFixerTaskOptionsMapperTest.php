<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each task option reaches the pipeline toggle of its own name, and an option left out takes
 * the task default.
 */
final class SubFixerTaskOptionsMapperTest extends TestCase
{
    private SubFixerTaskOptionsMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new SubFixerTaskOptionsMapper();
    }

    /**
     * No options at all run the standard defaults, which only repair a subtitle. The pipeline
     * has its own defaults, which the Advanced One-Line Reshape built-in holds.
     */
    public function testDefaultTaskOptionsAreTheStandardRepairs(): void
    {
        $fromTask = $this->mapper->map([]);
        $on = [];
        foreach (self::TOGGLES as $property) {
            if ($fromTask->$property === true) {
                $on[] = $property;
            }
        }

        // Merge and Split Cues and Extend Short Cues are off, so no cue is merged, split, or
        // extended, and the restyle and the asterisk lyric markers are off, so correct text stays.
        self::assertSame([
            'BREAK_LONG_LINES_ENABLED',
            'KEEP_LINE_BREAKS_ENABLED',
            'NORMALIZE_TEXT_ENABLED',
            'REPAIR_TIMING_ENABLED',
        ], $on);
        self::assertFalse($this->mapper->cleansFirst([]));
    }

    /** The pipeline's own defaults reflow a subtitle and keep no line breaks. */
    public function testThePipelineHasItsOwnDefaults(): void
    {
        $defaults = new SubFixerOptions();

        self::assertTrue($defaults->MOVE_SDH_UP_ENABLED);
        self::assertTrue($defaults->SPLIT_LONG_LINES_ENABLED);
        self::assertTrue($defaults->JOIN_SHORT_LINES_ENABLED);
        self::assertTrue($defaults->MERGE_REPEATING_LINES_ENABLED);
        self::assertFalse($defaults->KEEP_LINE_BREAKS_ENABLED);
    }

    /**
     * Each option flips its own toggle and nothing else. Two keys pointing at one flag
     * would make one option change another feature.
     */
    #[DataProvider('toggleProvider')]
    public function testEachOptionFlipsExactlyItsOwnToggle(string $optionKey, string $flag): void
    {
        // Every master switch on and every step under one off, so a master switch turning off
        // takes no step with it, and then every switch over the option on, so it can turn on.
        $base = [];
        foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $master => $steps) {
            $base[$master] = true;
        }
        foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $steps) {
            foreach ($steps as $step) {
                $base[$step] = false;
            }
        }
        foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $master => $steps) {
            if (in_array($optionKey, $steps, true)) {
                $base[$master] = true;
            }
        }
        $value = $base[$optionKey] ?? SubFixerTaskOptionsMapper::FLAG_DEFAULTS[$optionKey][1];
        $flipped = $this->mapper->map([...$base, $optionKey => !$value]);
        $baseline = $this->mapper->map($base);

        $changed = [];
        foreach (self::TOGGLES as $property) {
            if ($flipped->$property !== $baseline->$property) {
                $changed[] = $property;
            }
        }

        self::assertCount(
            1,
            $changed,
            'Setting ' . $optionKey . ' changed ' . count($changed) . ' toggles: ' . implode(', ', $changed),
        );

        // ...and it must be the toggle the flag of the same name drives.
        $flags = [];
        foreach ($base as $key => $on) {
            $flags[SubFixerTaskOptionsMapper::FLAG_DEFAULTS[$key][0]] = $on;
        }
        $viaFlag = new SubFixerOptions([...$flags, $flag => !$value]);
        $property = $changed[0];
        self::assertSame(
            $viaFlag->$property,
            $flipped->$property,
            $optionKey . ' and ' . $flag . ' disagree about ' . $property . '.',
        );
    }

    /**
     * TASK_DEFAULTS is spelled out because an attribute argument must be a constant
     * expression. This is what stops the two lists drifting.
     */
    public function testTaskDefaultsConstantMatchesTheDerivedDefaults(): void
    {
        self::assertSame(
            SubFixerTaskOptionsMapper::deriveTaskDefaults(),
            SubFixerTaskOptionsMapper::TASK_DEFAULTS,
            'TASK_DEFAULTS has drifted from FLAG_DEFAULTS. The Task Picker would render a '
            . 'checkbox whose initial state does not match how the task actually runs.',
        );
    }

    /**
     * Missing options retain the task defaults. The Task Picker posts every checkbox, but API
     * and webhook runs can omit them. Treating absence as false would disable default-on fixes.
     */
    public function testAbsentOptionsFallBackToTheTaskDefaultRatherThanFalse(): void
    {
        $options = $this->mapper->map(['move_sdh_up' => true, 'modify_lines' => true]);

        self::assertTrue($options->MOVE_SDH_UP_ENABLED, 'The one key that was sent must win.');
        self::assertTrue($options->MERGE_OVERLAPPING_ENABLED, 'An absent key must keep its task default.');
        self::assertTrue($options->KEEP_LINE_BREAKS_ENABLED);
        self::assertTrue($options->NORMALIZE_TEXT_ENABLED);
        self::assertFalse($options->SPLIT_LONG_LINES_ENABLED);
        self::assertFalse($options->EXTEND_SHORT_LINES_ENABLED);
        self::assertFalse(
            $this->mapper->map(['move_sdh_up' => true])->MERGE_OVERLAPPING_ENABLED,
            'Merge Overlapping Cues keeps its default of on, but Merge and Split Cues is off by default and covers it.',
        );
    }

    /** Options arrive from JSON and from form posts, so "0"/"1" and 0/1 must both work. */
    #[DataProvider('truthyFalsyProvider')]
    public function testOptionValuesAreCastRatherThanTakenLiterally(mixed $value, bool $expected): void
    {
        self::assertSame($expected, $this->mapper->map(['italics_to_sdh' => $value])->ITALICS_TO_SDH_ENABLED);
    }

    /** @return iterable<string, array{0: mixed, 1: bool}> */
    public static function truthyFalsyProvider(): iterable
    {
        yield 'bool true' => [true, true];
        yield 'bool false' => [false, false];
        yield 'int 1' => [1, true];
        yield 'int 0' => [0, false];
        yield 'string 1' => ['1', true];
        yield 'string 0' => ['0', false];
        yield 'string true' => ['true', true];
        yield 'string false' => ['false', false];
    }

    /** The clean before a fix reads the language gate alone and keeps the cleaner's defaults. */
    public function testCleaningOptionsCarryTheLanguageGateAndTheDefaults(): void
    {
        self::assertSame(SubtitleCleaningTaskOption::KEY, SubFixerTaskOptionsMapper::CLEANING_LANGUAGES_OPTION);
        self::assertSame(
            SubtitleCleaningOptions::DEFAULT_LANGUAGES,
            $this->mapper->cleaningOptions([])->languages,
        );
        self::assertSame([], $this->mapper->cleaningOptions(['cleaning_languages' => []])->languages);
        self::assertSame([], $this->mapper->cleaningOptions(['cleaning_languages' => ''])->languages);

        $options = $this->mapper->cleaningOptions(['cleaning_languages' => ['en', 'eng', 'und'], 'purge_threshold' => 1]);
        self::assertSame(['en', 'eng', 'und'], $options->languages);
        self::assertSame(SubtitleCleaningOptions::DEFAULT_PURGE_THRESHOLD, $options->purgeThreshold);
        self::assertSame(CueTextCorrection::cases(), $options->corrections);
    }

    /** Fix Subtitle Files declares the text corrections, and the clean before a fix honors them. */
    public function testCleaningOptionsCarryTheTextCorrections(): void
    {
        $options = $this->mapper->cleaningOptions(['fix_music_notes' => false, 'remove_stray_cue_numbers' => '0']);

        self::assertSame([CueTextCorrection::BrokenCharacters, CueTextCorrection::EscapeCodes, CueTextCorrection::MalformedTimingLines], $options->corrections);
    }

    /** The clean before a fix is the task's own step, and it is off unless the run turns it on, because cleaning is what the Clean tasks are named for. */
    public function testTheCleanBeforeAFixIsOffByDefault(): void
    {
        self::assertFalse($this->mapper->cleansFirst([]));
        self::assertTrue($this->mapper->cleansFirst(['clean_first' => true]));
        self::assertFalse($this->mapper->cleansFirst(['clean_first' => false]));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function toggleProvider(): iterable
    {
        foreach (SubFixerTaskOptionsMapper::FLAG_DEFAULTS as $optionKey => [$flag,]) {
            yield $optionKey => [$optionKey, $flag];
        }
    }

    /**
     * Every boolean toggle on SubFixerOptions.
     *
     * @var list<string>
     */
    private const array TOGGLES = [
        'ONLY_MERGE_DUPLICATE',
        'MOVE_SDH_UP_ENABLED',
        'MOVE_LYRICS_UP_ENABLED',
        'SPLIT_LONG_LINES_ENABLED',
        'BREAK_LONG_LINES_ENABLED',
        'SPLIT_MUSIC_LINES_ENABLED',
        'SPLIT_SDH_LINES_ENABLED',
        'BRING_UNCROWDED_DOWN_ENABLED',
        'MERGE_TOO_FAST_ENABLED',
        'MERGE_OVERLAPPING_ENABLED',
        'MERGE_REPEATING_LINES_ENABLED',
        'EXTEND_SHORT_LINES_ENABLED',
        'JOIN_SHORT_LINES_ENABLED',
        'MODIFY_LINES_ENABLED',
        'EQUALS_TO_NOTES_ENABLED',
        'OTHER_LYRIC_MARKERS_ENABLED',
        'REMOVE_CHINESE_CHARACTERS_ENABLED',
        'PARENTHESIS_TO_SDH_ENABLED',
        'ITALICS_TO_SDH_ENABLED',
        'REMOVE_TRANSLATOR_NOTES_ENABLED',
        'SHORTEN_LONG_DURATION_ENABLED',
        'JOIN_DIALOGUE_ENABLED',
        'KEEP_LINE_BREAKS_ENABLED',
        'NORMALIZE_TEXT_ENABLED',
        'RESTYLE_TEXT_ENABLED',
        'REPAIR_TIMING_ENABLED',
    ];
}
