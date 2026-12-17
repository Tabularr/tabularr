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
 * Open Editor opens an editor Tabularr has, such as Edit Subtitles or Edit Tracks, on the file.
 * None offers no adjustment, and the row still offers Run Again with Other Options.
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
            // adds says whether a person adds and removes markers, and keyframes says whether
            // each marker lands on the first keyframe at or after it, as a stream copy cuts.
            self::Timeline => ['label' => true, 'mark' => true, 'marks' => true, 'adds' => true, 'keyframes' => true],
            // label names the button and the dialog, items names what is chosen, and orders says
            // whether a person also puts the items in another order.
            self::ChooseItems => ['label' => true, 'items' => true, 'orders' => true],
            // label names the button, and editor names the editor it opens.
            self::OpenEditor => ['label' => true, 'editor' => true],
            self::None => [],
        };
    }
}
