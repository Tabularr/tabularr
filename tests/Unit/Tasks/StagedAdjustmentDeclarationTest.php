<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every task that stages its output names the adjustment that output offers in Staged Files, so
 * a new task offers its adjustment through one of the shared kinds and never drifts into one of
 * its own. The list holds each task's kind by label, so a changed kind is a reviewed diff. See
 * docs/TASK_ENGINE.md "Adjusting a staged output".
 */
final class StagedAdjustmentDeclarationTest extends TestCase
{
    /** Each task that stages its output, with the kind of adjustment it offers. */
    private const array KINDS = [
        'Add AC3 Track from DTS or TrueHD'          => StagedAdjustmentKind::ChooseItems,
        'Add Stereo AAC Track'                      => StagedAdjustmentKind::ChooseItems,
        'Clean Embedded Subtitles'                  => StagedAdjustmentKind::OpenEditor,
        'Convert Embedded ASS to SRT'               => StagedAdjustmentKind::None,
        'Convert Embedded VTT to SRT'               => StagedAdjustmentKind::None,
        'Convert Subtitle Files'                    => StagedAdjustmentKind::None,
        'Convert to MKV'                            => StagedAdjustmentKind::None,
        'Convert to MP4'                            => StagedAdjustmentKind::None,
        'Cover Burned-in Subtitles'                 => StagedAdjustmentKind::OpenEditor,
        'Edit Subtitle Files'                       => StagedAdjustmentKind::None,
        'Edit Tracks'                               => StagedAdjustmentKind::None,
        'Embed Cover Art in Music Files'            => StagedAdjustmentKind::None,
        'Fix AAC 5.1 Channel Layout'                => StagedAdjustmentKind::None,
        'Fix ASS Black Screen'                      => StagedAdjustmentKind::None,
        'Fix Audio Sync Delay'                      => StagedAdjustmentKind::None,
        'Fix Embedded Subtitles'                    => StagedAdjustmentKind::OpenEditor,
        'Fix IsStreamable'                          => StagedAdjustmentKind::None,
        'Fix Subtitle Files'                        => StagedAdjustmentKind::OpenEditor,
        'Join Video Parts'                          => StagedAdjustmentKind::ChooseItems,
        'Rebuild Frame Count Metadata'              => StagedAdjustmentKind::None,
        'Rebuild Track Size Metadata'               => StagedAdjustmentKind::None,
        'Remove ASS Tags from Embedded SRT'         => StagedAdjustmentKind::None,
        'Remove ASS Tags from SRT Files'            => StagedAdjustmentKind::None,
        'Remove Audio in Other Languages'           => StagedAdjustmentKind::ChooseItems,
        'Remove Audio Tracks'                       => StagedAdjustmentKind::ChooseItems,
        'Remove Image Tracks'                       => StagedAdjustmentKind::None,
        'Remove Subtitle Tracks'                    => StagedAdjustmentKind::ChooseItems,
        'Remove Subtitles in Other Languages'       => StagedAdjustmentKind::ChooseItems,
        'Remux'                                     => StagedAdjustmentKind::None,
        'Repair Duration Mismatch'                  => StagedAdjustmentKind::None,
        'Repair Files Missing Audio or Video'       => StagedAdjustmentKind::None,
        'Retime Embedded Subtitles'                 => StagedAdjustmentKind::OpenEditor,
        'Retime Subtitle Files'                     => StagedAdjustmentKind::OpenEditor,
        'Split Multi-Episode Files'                 => StagedAdjustmentKind::Timeline,
        'Trim Embedded Subtitles to Video Duration' => StagedAdjustmentKind::None,
        'Write ReplayGain Tags'                     => StagedAdjustmentKind::None,
    ];

    public function testEveryTaskThatStagesItsOutputDeclaresItsAdjustment(): void
    {
        $undeclared = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->stagesOutput() && !$definition->declaresStagedAdjustment()) {
                $undeclared[] = $definition->getLabel();
            }
        }

        self::assertSame([], $undeclared, 'A task that stages its output declares stagedAdjustment in its #[Task] attribute, None included. Read docs/TASK_ENGINE.md "Adjusting a staged output".');
    }

    public function testNoTaskThatStagesNothingDeclaresAnAdjustment(): void
    {
        $declared = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if (!$definition->stagesOutput() && $definition->declaresStagedAdjustment()) {
                $declared[] = $definition->getLabel();
            }
        }

        self::assertSame([], $declared, 'Only a task that stages its output offers an adjustment in Staged Files.');
    }

    public function testEachTaskOffersTheKindThisListHolds(): void
    {
        $kinds = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $adjustment = $definition->stagedAdjustment();
            if ($adjustment !== null) {
                $kinds[$definition->getLabel()] = $adjustment->kind->name;
            }
        }
        ksort($kinds, SORT_STRING | SORT_FLAG_CASE);
        $expected = array_map(static fn(StagedAdjustmentKind $kind): string => $kind->name, self::KINDS);
        ksort($expected, SORT_STRING | SORT_FLAG_CASE);

        self::assertSame($expected, $kinds, 'A task that stages its output was added, renamed, or changed its adjustment. List it here with its kind.');
    }

    public function testEveryDeclarationGivesTheParametersOfItsKind(): void
    {
        $problems = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            foreach ($definition->stagedAdjustment()?->problems() ?? [] as $problem) {
                $problems[] = $definition->getLabel() . ': ' . $problem;
            }
        }

        self::assertSame([], $problems);
    }
}
