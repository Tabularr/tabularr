<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\StagedAdjustment;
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
    /**
     * Each task that stages its output, with the kind of adjustment it offers, or its kinds in order where it offers several.
     *
     * @var array<string, StagedAdjustmentKind|list<StagedAdjustmentKind>>
     */
    private const array KINDS = [
        'Add AC3 Track from DTS or TrueHD'          => StagedAdjustmentKind::ChooseItems,
        'Add Stereo AAC Track'                      => StagedAdjustmentKind::ChooseItems,
        'Add SRT Tracks from ASS or VTT Subtitles'             => StagedAdjustmentKind::None,
        'Add SRT Tracks from Image-Based Subtitles'  => StagedAdjustmentKind::None,
        'Convert Image-Based Subtitles to SRT Tracks' => StagedAdjustmentKind::None,
        'Clean Embedded Subtitles'                  => StagedAdjustmentKind::OpenEditor,
        'Clean Subtitle Files'                      => StagedAdjustmentKind::OpenEditor,
        'Convert ASS Subtitles to SRT Tracks'               => StagedAdjustmentKind::None,
        'Add SRT Files from Image-Based Subtitles' => StagedAdjustmentKind::OpenEditor,
        'Convert Image-Based Subtitles to SRT Files' => StagedAdjustmentKind::OpenEditor,
        'Convert VTT Subtitles to SRT Tracks'               => StagedAdjustmentKind::None,
        'Convert Subtitle Files'                    => StagedAdjustmentKind::None,
        'Convert to MKV'                            => StagedAdjustmentKind::None,
        'Convert to MP4'                            => StagedAdjustmentKind::None,
        'Convert Dolby Vision Profile 7 to 8.1'     => StagedAdjustmentKind::None,
        'Remove Dolby Vision Layer'                 => StagedAdjustmentKind::None,
        'Cover Burned-in Subtitles'                 => StagedAdjustmentKind::OpenEditor,
        'Edit Embedded Subtitles'                   => StagedAdjustmentKind::None,
        'Edit Subtitle Files'                       => StagedAdjustmentKind::None,
        'Edit Tracks'                               => StagedAdjustmentKind::OpenEditor,
        'Embed Cover Art in Music Files'            => StagedAdjustmentKind::None,
        'Fix AAC 5.1 Channel Layout'                => StagedAdjustmentKind::None,
        'Fix ASS Black Screen'                      => StagedAdjustmentKind::None,
        'Fix Audio Sync Delay'                      => StagedAdjustmentKind::None,
        'Fix Embedded Subtitles'                    => StagedAdjustmentKind::OpenEditor,
        'Fix IsStreamable'                          => StagedAdjustmentKind::None,
        'Fix Subtitle Files'                        => StagedAdjustmentKind::OpenEditor,
        'Join Video Parts'                          => [StagedAdjustmentKind::ChooseItems, StagedAdjustmentKind::Timeline],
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
        'Add Blank Forced Subtitle Tracks'          => StagedAdjustmentKind::None,
        'Embed Subtitles'                           => StagedAdjustmentKind::None,
        'Mark Commentary Tracks'                    => StagedAdjustmentKind::None,
        'Name Tracks from MediaInfo'                => StagedAdjustmentKind::None,
        'Remove Words from Track Titles'            => StagedAdjustmentKind::None,
        'Set File Titles from Media Titles'         => StagedAdjustmentKind::None,
        'Set Languages of Undetermined Audio Tracks' => StagedAdjustmentKind::None,
        'Set Languages of Undetermined Subtitle Tracks' => StagedAdjustmentKind::None,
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
            $adjustments = $definition->stagedAdjustments();
            if ($adjustments !== []) {
                $kinds[$definition->getLabel()] = implode(', ', array_map(static fn(StagedAdjustment $adjustment): string => $adjustment->kind->name, $adjustments));
            }
        }
        ksort($kinds, SORT_STRING | SORT_FLAG_CASE);
        $expected = array_map(
            static fn(StagedAdjustmentKind|array $kinds): string => implode(', ', array_map(static fn(StagedAdjustmentKind $kind): string => $kind->name, is_array($kinds) ? $kinds : [$kinds])),
            self::KINDS,
        );
        ksort($expected, SORT_STRING | SORT_FLAG_CASE);

        self::assertSame($expected, $kinds, 'A task that stages its output was added, renamed, or changed its adjustment. List it here with its kind.');
    }

    public function testEveryDeclarationGivesTheParametersOfItsKind(): void
    {
        $problems = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            foreach ($definition->stagedAdjustments() as $adjustment) {
                foreach ($adjustment->problems() as $problem) {
                    $problems[] = $definition->getLabel() . ': ' . $problem;
                }
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * A task that offers several adjustments offers each kind once, one button each, and never None
     * beside another kind, because None says the output holds nothing to adjust.
     */
    public function testATaskOfSeveralAdjustmentsOffersEachKindOnceAndNoneAlone(): void
    {
        $problems = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $kinds = array_map(static fn(StagedAdjustment $adjustment): StagedAdjustmentKind => $adjustment->kind, $definition->stagedAdjustments());
            if (count($kinds) !== count(array_unique(array_map(static fn(StagedAdjustmentKind $kind): string => $kind->value, $kinds)))) {
                $problems[] = $definition->getLabel() . ' offers one kind twice.';
            }
            if (count($kinds) > 1 && in_array(StagedAdjustmentKind::None, $kinds, true)) {
                $problems[] = $definition->getLabel() . ' offers None beside another kind.';
            }
        }

        self::assertSame([], $problems);
    }
}
