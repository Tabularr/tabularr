<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerRunner;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTuning;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use PHPUnit\Framework\TestCase;
use Tests\Support\SubFixerPipelines;

/**
 * Pins what each Fix built-in promises in its description, through the real option mapper and,
 * for authored lines, the real pipeline.
 */
final class FixBuiltInPresetsTest extends TestCase
{
    /** Every switch a Fix built-in sets, as `SubFixerOptions` names it. */
    private const array TOGGLES = [
        'ONLY_MERGE_DUPLICATE', 'MOVE_SDH_UP_ENABLED', 'MOVE_LYRICS_UP_ENABLED', 'SPLIT_LONG_LINES_ENABLED',
        'BREAK_LONG_LINES_ENABLED', 'SPLIT_MUSIC_LINES_ENABLED', 'SPLIT_SDH_LINES_ENABLED',
        'BRING_UNCROWDED_DOWN_ENABLED', 'MERGE_TOO_FAST_ENABLED', 'MERGE_OVERLAPPING_ENABLED',
        'MERGE_REPEATING_LINES_ENABLED', 'EXTEND_SHORT_LINES_ENABLED', 'JOIN_SHORT_LINES_ENABLED',
        'MODIFY_LINES_ENABLED', 'EQUALS_TO_NOTES_ENABLED', 'OTHER_LYRIC_MARKERS_ENABLED',
        'REMOVE_CHINESE_CHARACTERS_ENABLED', 'PARENTHESIS_TO_SDH_ENABLED', 'ITALICS_TO_SDH_ENABLED',
        'REMOVE_TRANSLATOR_NOTES_ENABLED', 'SHORTEN_LONG_DURATION_ENABLED', 'JOIN_DIALOGUE_ENABLED',
        'KEEP_LINE_BREAKS_ENABLED', 'NORMALIZE_TEXT_ENABLED', 'RESTYLE_TEXT_ENABLED', 'REPAIR_TIMING_ENABLED',
        'TOO_MANY_CHARS_BREAK',
    ];

    /** Words the synthetic boundary cases are built from. No subtitle text is copied. */
    private const array WORDS = [
        'river', 'stone', 'quiet', 'window', 'garden', 'paper', 'lantern', 'harbor', 'winter', 'morning',
        'the', 'and', 'before', 'after', 'under', 'across', 'every', 'little', 'yellow', 'distant',
    ];

    /** Standard Fix is the task defaults with Subtitle Cleaning and Advertisements on, as a fix cleaned by default before. */
    public function testStandardFixIsTheTaskDefaultsWithCleaningOn(): void
    {
        self::assertSame([
            ...SubFixerTaskOptionsMapper::CLEANING_DEFAULTS,
            ...SubFixerTaskOptionsMapper::TASK_DEFAULTS,
            ...SubFixerTuning::DEFAULTS,
            SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION => true,
            SubtitleCleaningOptions::ADVERTISEMENTS       => true,
        ], FixBuiltInPresets::STANDARD);
    }

    /** Standard Fix merges, splits, and extends no cue, and Advanced One-Line Reshape still does all three. */
    public function testStandardFixHasMergeAndSplitCuesAndExtendShortCuesOff(): void
    {
        $mapper = new SubFixerTaskOptionsMapper();
        $standard = $mapper->map(FixBuiltInPresets::STANDARD);
        $oneLine = $mapper->map(FixBuiltInPresets::ONE_LINE_RESHAPE);

        self::assertFalse($standard->MODIFY_LINES_ENABLED);
        self::assertFalse($standard->EXTEND_SHORT_LINES_ENABLED);
        self::assertFalse($standard->MERGE_OVERLAPPING_ENABLED, 'Merge and Split Cues covers Merge Overlapping Cues.');
        self::assertTrue($oneLine->MODIFY_LINES_ENABLED);
        self::assertTrue($oneLine->EXTEND_SHORT_LINES_ENABLED);
        self::assertTrue($oneLine->MERGE_OVERLAPPING_ENABLED);
    }

    public function testAdvancedOneLineReshapeHoldsThePipelineDefaults(): void
    {
        $fromPreset = (new SubFixerTaskOptionsMapper())->map(FixBuiltInPresets::ONE_LINE_RESHAPE);
        $defaults = new SubFixerOptions();

        foreach (self::TOGGLES as $property) {
            self::assertSame($defaults->$property, $fromPreset->$property, $property);
        }
        self::assertTrue((new SubFixerTaskOptionsMapper())->cleansFirst(FixBuiltInPresets::ONE_LINE_RESHAPE));
    }

    /** Advanced One-Line Reshape removes credits, as the Clean tasks do, and Standard Fix keeps them. */
    public function testOnlyAdvancedOneLineReshapeRemovesCredits(): void
    {
        self::assertSame([false, false], self::credits(FixBuiltInPresets::SAFE_TEXT));
        self::assertSame([false, false], self::credits(FixBuiltInPresets::STANDARD));
        self::assertSame([true, true], self::credits(FixBuiltInPresets::ONE_LINE_RESHAPE));
    }

    /**
     * Whether a preset scores credit words and removes credits.
     *
     * @param array<string, mixed> $preset
     * @return array{bool, bool}
     */
    private static function credits(array $preset): array
    {
        $disabled = (new SubFixerTaskOptionsMapper())->cleaningOptions($preset)->disabledRegexCategories;

        return [!in_array('WARNING_REGEX_CREDITS', $disabled, true), !in_array('PURGE_REGEX_CREDITS', $disabled, true)];
    }

    /** Safe Text Normalization moves no start or end, wraps no row, and removes no advertisement. */
    public function testSafeTextNormalizationTurnsOffEveryStepThatMovesATimeOrWrapsOrRemoves(): void
    {
        $mapper = new SubFixerTaskOptionsMapper();
        $options = $mapper->map(FixBuiltInPresets::SAFE_TEXT);

        foreach (['EXTEND_SHORT_LINES_ENABLED', 'MERGE_OVERLAPPING_ENABLED', 'MERGE_TOO_FAST_ENABLED', 'MERGE_REPEATING_LINES_ENABLED', 'SPLIT_LONG_LINES_ENABLED', 'SHORTEN_LONG_DURATION_ENABLED', 'REPAIR_TIMING_ENABLED', 'BREAK_LONG_LINES_ENABLED', 'RESTYLE_TEXT_ENABLED', 'MOVE_SDH_UP_ENABLED', 'MOVE_LYRICS_UP_ENABLED', 'JOIN_SHORT_LINES_ENABLED'] as $property) {
            self::assertFalse($options->$property, $property);
        }
        self::assertTrue($options->NORMALIZE_TEXT_ENABLED, 'Repair Text Errors still runs.');
        self::assertTrue($mapper->cleansFirst(FixBuiltInPresets::SAFE_TEXT), 'The text corrections still run.');
        self::assertFalse($mapper->cleaningOptions(FixBuiltInPresets::SAFE_TEXT)->removeAdvertisements);
    }

    public function testBothFixTasksDeclareTheSameThreeUnderTheirOwnNames(): void
    {
        foreach (FixBuiltInPresets::FILES as $index => $preset) {
            $embedded = FixBuiltInPresets::EMBEDDED[$index];
            $embeddedOptions = $embedded['options'];
            unset($embeddedOptions[FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL]);
            self::assertSame([$preset['key'], $preset['options'], $preset['replaces'] ?? []], [$embedded['key'], $embeddedOptions, $embedded['replaces'] ?? []]);
        }
        self::assertSame(['Safe Text Normalization', 'Standard Fix', 'Advanced One-Line Reshape'], array_column(FixBuiltInPresets::FILES, 'name'));
        self::assertSame(array_column(FixBuiltInPresets::FILES, 'name'), array_column(FixBuiltInPresets::EMBEDDED, 'name'));
    }

    /** The two built-ins that left the code hand their schedules and triggers to Safe Text Normalization. */
    public function testSafeTextNormalizationReplacesTheRemovedBuiltIns(): void
    {
        $replaces = array_column(FixBuiltInPresets::FILES, 'replaces', 'key');

        self::assertSame(['safe-text' => ['repairs-only', 'timing-unchanged']], $replaces);
    }

    /**
     * Removing MP4 overlaps shortens and merges cues, so the embedded Safe Text Normalization
     * turns it off and the other two keep the task default.
     */
    public function testOnlyEmbeddedSafeTextNormalizationLeavesMp4OverlapsAlone(): void
    {
        $removal = array_map(
            static fn(array $preset): bool => $preset['options'][FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL],
            array_column(FixBuiltInPresets::EMBEDDED, null, 'key'),
        );

        self::assertSame(['safe-text' => false, 'standard' => true, 'prefer-one-line' => true], $removal);
    }

    /**
     * Boundary cases: two lines of at most the wrap length that add up past the
     * forced wrap length. Standard Fix keeps every one as written, and without Keep Line
     * Breaks the forced wrap rewrites some of them.
     */
    public function testStandardFixKeepsEveryAuthoredBoundaryCase(): void
    {
        $cases = self::boundaryCases(100);

        $kept = $this->fixedTexts(FixBuiltInPresets::STANDARD, $cases);
        $rewrapped = $this->fixedTexts([...FixBuiltInPresets::STANDARD, 'keep_line_breaks' => false], $cases);

        self::assertSame($cases, $kept);
        self::assertNotSame($cases, $rewrapped, 'The sweep reaches the forced wrap, so the switch is what keeps the lines.');
    }

    /**
     * Deterministic two-line cues. Each line is 44 to 50 characters, so the pair passes the
     * forced wrap length of 90.
     *
     * @return list<string>
     */
    private static function boundaryCases(int $count): array
    {
        $seed = 7;
        $next = static function () use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;

            return intdiv($seed, 65536);
        };
        $lineOf = static function () use ($next): string {
            $limit = 46 + $next() % 5;
            do {
                $line = '';
                while (true) {
                    $word = self::WORDS[$next() % count(self::WORDS)];
                    $longer = $line === '' ? $word : $line . ' ' . $word;
                    if (strlen($longer) > $limit) {
                        break;
                    }
                    $line = $longer;
                }
            } while (strlen($line) < 44);

            return ucfirst($line);
        };

        $cases = [];
        while (count($cases) < $count) {
            $cases[] = $lineOf() . "\n" . $lineOf();
        }

        return $cases;
    }

    /**
     * Fixes the cases as one subtitle, each alone on screen for ten seconds, and returns each
     * cue's text after the fix.
     *
     * @param array<string, mixed> $taskOptions
     * @param list<string> $cases
     * @return list<string>
     */
    private function fixedTexts(array $taskOptions, array $cases): array
    {
        $srt = '';
        foreach ($cases as $index => $text) {
            $start = 20 + $index * 20;
            $srt .= ($index + 1) . "\n" . self::time($start) . ' --> ' . self::time($start + 10) . "\n" . $text . "\n\n";
        }
        $runner = new SubFixerRunner(
            SubFixerPipelines::factory(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        $result = $runner->fixText($srt, 'boundary.en.srt', (new SubFixerTaskOptionsMapper())->map($taskOptions));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $blocks = preg_split('/\R\R+/', trim(str_replace("\r\n", "\n", $result->getValue()->srtText)));
        self::assertIsArray($blocks);

        return array_map(static fn(string $block): string => implode("\n", array_slice(explode("\n", $block), 2)), $blocks);
    }

    private static function time(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d,000', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
