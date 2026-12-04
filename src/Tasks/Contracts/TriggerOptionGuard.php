<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/**
 * A task a trigger may start under its defaults, but that one of its options makes take
 * something more from the same video, or add something more to it, at every call, as Audio
 * Positions to Remove does for Remove Audio Tracks when it is the only rule, and Skip Already
 * Forced Files off does for Add Blank Forced Subtitle Tracks.
 *
 * Another app calls a trigger more than once for the same video: Sonarr and Radarr at an import,
 * an upgrade, and a rename, and Bazarr once for each subtitle it saves beside the video. Skip
 * Processed Files does not hold the later calls back, because the task writes a new version of
 * the file and the library gives it a new row. So a trigger of such a task whose presets set that
 * option is refused when it is saved or turned on, and a call to one stored earlier starts
 * nothing. It asks only about options whose second run changes the video again, or replaces it
 * with a new file and puts the old one in the trash, as Convert to MKV with mkv in Required
 * Extensions does. That is fewer than a {@see ScheduleOptionGuard} refuses, because a call that
 * only writes its own files again, as Extract Subtitles with Replace Existing Output Files on
 * does, leaves the video as the first call left it. Run Task never asks, because a person who
 * runs the task once chose that run. See docs/TASK_ENGINE.md "Starting a task from a trigger".
 */
interface TriggerOptionGuard
{
    /**
     * Why a trigger cannot start the task with these options, as a whole sentence that names the
     * task and the option, or null when it can.
     *
     * @param array<string, mixed> $options The task's defaults with the trigger's presets over them.
     */
    public static function triggerOptionRefusal(array $options): ?string;
}
