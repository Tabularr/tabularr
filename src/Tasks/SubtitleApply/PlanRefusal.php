<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

/**
 * Why a plan admission refuses a file of a run from Edit Subtitles.
 *
 * The admission decides, and the task turns the answer into its own declared reason through
 * {@see SkipsFilesOffThePlan}, so the task's manual page lists the reason.
 */
enum PlanRefusal
{
    /** The plan names no entry for the file. */
    case NotPlanned;

    /** The file, or a file the plan reads with it, could not be read for its fingerprint. */
    case Unreadable;

    /** The file, or a file the plan reads with it, changed after its preview. */
    case Changed;
}
