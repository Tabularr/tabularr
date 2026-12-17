<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Core\ScriptTaskApi;

/**
 * The kinds of adjustment a task's output offers while it waits in Staged Files, one of which
 * every task that declares `stagesOutput` names in its {@see StagedAdjustment}.
 *
 * Each kind is one shared way of correcting an output, drawn by the Staged Files page and run
 * again by {@see \App\Tasks\Staging\StagedRerun}, so a task declares a kind with parameters and
 * writes no code of its own for it. Timeline moves times on the original, such as the cuts of a
 * split. Choose Items keeps, leaves out, or orders items, such as tracks or the parts of a join.
 * Open Editor opens an editor Tabularr has, Edit Subtitles or Edit Tracks, on the original. None offers
 * no adjustment and gives the reason a reviewer reads for it, and the row still offers Run Again
 * with Other Options.
 *
 * See docs/TASK_ENGINE.md "Adjusting a staged output".
 */
#[ScriptTaskApi("The attribute's stagedAdjustment takes it.")]
enum StagedAdjustmentKind: string
{
    case Timeline = 'timeline';
    case ChooseItems = 'choose-items';
    case OpenEditor = 'open-editor';
    case None = 'none';

    /** The editors an Open Editor declaration may name. */
    public const array EDITORS = ['edit-subtitles', 'track-editor'];

    /** The steps of Edit Subtitles an Open Editor declaration may open on. */
    public const array STEPS = ['clean', 'fix', 'sync', 'edit', 'cover'];

    /**
     * The parameters a declaration of this kind gives, each with whether it must be given. A
     * parameter outside this list is a mistake in the declaration.
     *
     * @return array<string, bool>
     */
    public function parameters(): array
    {
        return match ($this) {
            // label names the button and the dialog, mark and marks name one marker and several,
            // adds says whether a person adds and removes markers, keyframes says whether each
            // marker lands on the first keyframe at or after it, as a stream copy cuts, and
            // removes says that the markers bound stretches of the output to cut out, as a
            // join's trims, rather than places to cut the original into parts, as a split's.
            self::Timeline => ['label' => true, 'mark' => true, 'marks' => true, 'adds' => true, 'keyframes' => true, 'removes' => false],
            // label names the button and the dialog, item and items name one of what is chosen
            // and several, orders says whether a person also puts the items in another order, and
            // kept and left are the lines an item whose box the person changed shows in place of
            // the task's own, saying what Apply does with it when it is checked and when it is not.
            self::ChooseItems => ['label' => true, 'item' => true, 'items' => true, 'orders' => true, 'kept' => true, 'left' => true],
            // label names the button, editor names the editor it opens, one of EDITORS, and step
            // names the step of Edit Subtitles it opens on, one of STEPS.
            self::OpenEditor => ['label' => true, 'editor' => true, 'step' => false],
            // reason says why the output holds nothing a person could correct, for a reviewer.
            self::None => ['reason' => true],
        };
    }
}
