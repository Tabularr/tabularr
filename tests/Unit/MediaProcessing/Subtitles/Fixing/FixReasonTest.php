<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;

/** The reasons the Fix preview names, held to the options and plugins they stand for. */
final class FixReasonTest extends TestCase
{
    /** A reason with an option reads as that option does in the Task Picker and the Fix panel. */
    public function testEveryOptionReasonCarriesItsOptionsLabel(): void
    {
        $task = (new \ReflectionClass(FixSubtitleFiles::class))->getAttributes(Task::class)[0]->newInstance();
        $labels = [];
        foreach ($task->optionsSchema as $field) {
            if (is_array($field) && is_string($field['key'] ?? null) && is_string($field['label'] ?? null)) {
                $labels[$field['key']] = $field['label'];
            }
        }

        foreach (FixReason::cases() as $reason) {
            $option = $reason->optionKey();
            if ($option === null || $reason === FixReason::EmptyRemoved) {
                continue;
            }
            self::assertArrayHasKey($option, $labels, $reason->name . ' names an option the task lacks.');
            self::assertSame($labels[$option], $reason->label(), $reason->name . ' drifted from its option label.');
        }
    }

    /**
     * Empty Cue Removal is gated by Merge and Split Cues, which also does other work. It removes
     * a cue, so its label calls it a cue.
     */
    public function testEmptyCueRemovalNamesItsGateButKeepsItsOwnLabel(): void
    {
        self::assertSame('modify_lines', FixReason::EmptyRemoved->optionKey());
        self::assertSame('Empty Cue Removal', FixReason::EmptyRemoved->label());
        self::assertStringStartsWith('Empty Cue Removal ', FixReason::EmptyRemoved->sentence());
    }

    /**
     * The three steps no option names have labels written as the option labels beside them are,
     * with every word capitalized, so the Fix preview does not mix two styles.
     */
    public function testTheStepsNoOptionNamesAreCapitalizedAsTheOptionLabelsAre(): void
    {
        self::assertSame('Overlap Removal', FixReason::OverlapsRemoved->label());
        self::assertSame('Overlap Removal changed the cues that overlap, because an MP4 shows one cue at a time.', FixReason::OverlapsRemoved->sentence());
        self::assertSame('Empty Cue Removal removed the cue, because no text was left in it.', FixReason::EmptyRemoved->sentence());
        self::assertSame('Unreadable Cue', FixReason::Unparsed->label());
        self::assertSame('Unreadable Cue left out a cue the fixer could not read.', FixReason::Unparsed->sentence());
    }

    public function testEveryOptionKeyIsAFixSubtitleFilesOption(): void
    {
        foreach (FixReason::cases() as $reason) {
            $option = $reason->optionKey();
            if ($option !== null) {
                self::assertArrayHasKey($option, SubFixerTaskOptionsMapper::TASK_DEFAULTS, $reason->name);
            }
        }
    }

    /** Every plugin that can change a cue has a reason, and the report-only one has none. */
    public function testEveryRegisteredPluginMapsToAReason(): void
    {
        $plugins = (new \ReflectionClassConstant(SubFixerPipelineFactory::class, 'PLUGINS'))->getValue();
        self::assertIsArray($plugins);

        foreach ($plugins as $class) {
            self::assertIsString($class);
            $short = substr($class, (int) strrpos($class, '\\') + 1);
            if ($short === 'DetectUndesired') {
                self::assertNull(FixReason::forPlugin($short));
                continue;
            }
            self::assertInstanceOf(FixReason::class, FixReason::forPlugin($short), $short . ' has no reason.');
        }
        self::assertNull(FixReason::forPlugin('NoSuchPlugin'));
    }

    public function testEachReasonHasAKindAndADistinctLabel(): void
    {
        $labels = array_map(static fn(FixReason $reason): string => $reason->label(), FixReason::cases());

        self::assertSame($labels, array_values(array_unique($labels)));
        self::assertSame(FixChangeKind::Merged, FixReason::FastLinesMerged->kind());
        self::assertSame(FixChangeKind::Split, FixReason::LongLinesSplit->kind());
        self::assertSame(FixChangeKind::Wrapped, FixReason::LongLinesWrapped->kind());
        self::assertSame(FixChangeKind::Moved, FixReason::SdhMovedUp->kind());
        self::assertSame(FixChangeKind::Retimed, FixReason::ShortCuesExtended->kind());
        self::assertSame(FixChangeKind::Rewritten, FixReason::TextNormalized->kind());
        self::assertSame(FixChangeKind::Cleaned, FixReason::Cleaned->kind());
        self::assertSame(FixChangeKind::Removed, FixReason::Unparsed->kind());
        self::assertSame('normalize_text', FixReason::TextNormalized->optionKey());
        self::assertSame('Repair Text Errors', FixReason::TextNormalized->label());
        self::assertSame('restyle_text', FixReason::TextRestyled->optionKey());
        self::assertSame('Restyle Punctuation and Capitals', FixReason::TextRestyled->label());
        self::assertSame(FixChangeKind::Rewritten, FixReason::TextRestyled->kind());
        self::assertSame('repair_timing', FixReason::TimingRepaired->optionKey());
        self::assertSame(FixChangeKind::Retimed, FixReason::TimingRepaired->kind());
        self::assertSame('Subtitle Cleaning', FixReason::Cleaned->label());
    }
}
