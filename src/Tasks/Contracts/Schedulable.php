<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Core\ScriptTaskApi;
use App\Core\Utils\NameMark;

/**
 * Whether a person's own schedule may run a task, and why not when it may not.
 *
 * A schedule runs its task unattended, over and over, on whatever the schedule names, so a
 * task answers Yes only when it needs no plan or dialog and when running it again is safe,
 * because it only reports or because it acts only on files that still need it and leaves a
 * file it changed alone on the next run without counting on Skip Processed Files. Every
 * other case names the reason a task cannot be scheduled, and {@see because()} words it for
 * the refusal a person reads. See docs/TASK_ENGINE.md "Scheduling a task".
 *
 * A script may declare its own answer, and one that declares none runs on a schedule,
 * because Tabularr cannot judge a person's own script.
 *
 * The answer governs the Schedules page and nothing else: a System Schedules row runs its
 * task whatever the task answers, and Run Task, a trigger, and a preset read none of it.
 */
#[ScriptTaskApi('The attribute\'s schedulable takes it.')]
enum Schedulable: string
{
    case Yes = 'yes';
    case NeedsAPlan = 'needs-a-plan';
    case RemovesPickedFiles = 'removes-picked-files';
    case NeedsAJudgment = 'needs-a-judgment';
    case RepeatsEveryRun = 'repeats-every-run';
    case UndoesAChoice = 'undoes-a-choice';
    case OneOffAction = 'one-off-action';
    case RepairAfterAChange = 'repair-after-a-change';
    case StartedByTabularr = 'started-by-tabularr';
    case NeedsItsDialog = 'needs-its-dialog';

    public function allowsSchedule(): bool
    {
        return $this === self::Yes;
    }

    /**
     * The reason as the end of a sentence that begins "it cannot run on a schedule, because",
     * or an empty string for Yes.
     */
    public function because(): string
    {
        return match ($this) {
            self::Yes => '',
            self::NeedsAPlan => 'it works only from a plan a person makes in its own dialog, such as the list of files to move and where each one goes',
            self::RemovesPickedFiles => 'it deletes or trashes the files and titles a person picks, and a schedule cannot pick them',
            self::NeedsAJudgment => 'it changes each file by a judgment a person makes about that file, such as how far to move its subtitles',
            self::RepeatsEveryRun => 'it does the same work on every file at each run, so each run would change the files the last run already changed',
            self::UndoesAChoice => 'it undoes a choice a person made, such as removing a title from a media manager or locking episode titles in Plex',
            self::OneOffAction => 'it is an action a person starts once, when it is needed, such as installing an update or exporting a support file',
            self::RepairAfterAChange => 'it repairs the library after a change, such as a moved media folder, and has nothing to do until a person makes one',
            self::StartedByTabularr => 'Tabularr starts it by itself whenever there is work for it',
            self::NeedsItsDialog => NameMark::fromStars('it needs choices that only its own dialog or page gives, such as the copies picked on the *Trash* page or the columns of a table'),
        };
    }

    /** Why a schedule of the task named $label cannot run, as a whole sentence, or an empty string for Yes. */
    public function refusal(string $label): string
    {
        return $this === self::Yes ? '' : $label . ' cannot run on a schedule, because ' . $this->because() . '.';
    }
}
