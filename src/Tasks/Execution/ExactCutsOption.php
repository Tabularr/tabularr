<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * Exact Cuts, the option of Split Multi-Episode Files and of Join Video Parts' Trim at the Joins
 * that cuts at the time a cut is set rather than on a keyframe, re-encoding only the few seconds
 * between each cut and the next keyframe.
 *
 * It is on by default, because a person who splits a file expects each episode to start where it
 * starts, and the keyframe a copy must start on is a limit that person does not know of, so on is
 * what the tasks' names promise. CODING_STANDARDS "Task names" holds the rule. The timeline dialog
 * starts its own Exact Cuts switch at the run's value and sends it with Apply.
 */
final class ExactCutsOption
{
    public const string KEY = 'exact_cuts';

    public const bool DEFAULT = true;

    public const string LABEL = 'Exact Cuts';
}
