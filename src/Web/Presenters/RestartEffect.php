<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Platform\HostPlatform;

/** What a restart from the app does to running tasks, worded once for every place that offers one. */
final class RestartEffect
{
    private function __construct() {}

    /** `deploy/run-app.ps1` ends the task workers on a restart, and `run-app.sh` keeps them. */
    public static function onTasks(HostPlatform $platform): string
    {
        return $platform->isWindows() ? 'Running tasks are interrupted.' : 'Running tasks keep going.';
    }

    /**
     * The same, for a page that offers its own Restart button among other text, where the sentence
     * names the button, because only a restart from Tabularr keeps the task workers, and a systemctl
     * restart, a package upgrade, or an applied update ends every running task.
     *
     * @param string $button the button and where it is, such as "the Restart button on the right"
     */
    public static function onTasksFromButton(HostPlatform $platform, string $button): string
    {
        return $platform->isWindows()
            ? "Restarting with {$button} interrupts running tasks, as every restart does."
            : "Restarting with {$button} keeps running tasks going.";
    }
}
