<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Core\ScriptTaskApi;

/**
 * Whether a trigger may start a task, and why not when it may not.
 *
 * A trigger runs its task once, unattended, on the files another app just told Tabularr
 * about, such as an episode Sonarr imported, so a task answers Yes when it is right to run on
 * every such file without a person looking at it first. Remux and Extract Audio answer Yes,
 * because each new file is one they change once. Every other case names the reason a trigger
 * cannot start the task, and {@see because()} words it for the refusal a person reads.
 * WorksOnAFixedTarget is the answer of a task that reads no target paths and works on the fixed
 * target Run Task names for it, such as every title for Rebuild Title Metadata or every trash
 * folder for Find Unrecorded Trash Files, because a trigger names the files that just changed
 * and such a task would do all of its work again at each call. Its sentence names that target,
 * so it stays true of a task that works on the media servers and not on the library.
 * See docs/TASK_ENGINE.md "Starting a task from a trigger".
 *
 * Only a task that another app may start at all answers, which is a task Run Task offers or a
 * scan, because a task that never starts from another app has nothing to answer. A script may
 * declare its own answer, and one that declares none may be started by a trigger, because
 * Tabularr cannot judge a person's own script.
 *
 * The answer governs triggers and nothing else: Run Task, a schedule, and the `/api/v1` jobs
 * endpoints read none of it.
 */
#[ScriptTaskApi('The attribute\'s triggerable takes it.')]
enum Triggerable: string
{
    case Yes = 'yes';
    case NeedsAJudgment = 'needs-a-judgment';
    case UndoesAChoice = 'undoes-a-choice';
    case NeedsItsDialog = 'needs-its-dialog';
    case WorksOnAFixedTarget = 'works-on-a-fixed-target';

    public function allowsTrigger(): bool
    {
        return $this === self::Yes;
    }

    /**
     * The reason as the end of a sentence that begins "a trigger cannot start it, because", or
     * an empty string for Yes. $fixedTarget is what the task works on in place of a trigger's
     * files, in the words Run Task shows, such as "every trash folder", which only the sentence
     * of WorksOnAFixedTarget names, and a task that names none, as a script cannot, gets examples.
     */
    public function because(string $fixedTarget = ''): string
    {
        return match ($this) {
            self::Yes => '',
            self::NeedsAJudgment => 'it changes each file by a judgment a person makes about that file, such as how far to move its subtitles or where to split it',
            self::UndoesAChoice => 'it undoes a choice a person made, such as removing a title from a media manager or locking episode titles in Plex',
            self::NeedsItsDialog => 'it needs choices that only its own dialog gives, such as the columns, the filter, and the sort of a table',
            self::WorksOnAFixedTarget => 'it works on ' . ($fixedTarget === '' ? 'a fixed set, such as every title or every trash folder,' : $fixedTarget) . ' and not on the files that just changed, so every call from another app would do all of its work again',
        };
    }

    /**
     * Why a trigger cannot start the task named $label, as a whole sentence, or an empty string
     * for Yes. $fixedTarget is the task's fixed target, as {@see because()} reads it.
     */
    public function refusal(string $label, string $fixedTarget = ''): string
    {
        return $this === self::Yes ? '' : 'A trigger cannot start ' . $label . ', because ' . $this->because($fixedTarget) . '.';
    }
}
