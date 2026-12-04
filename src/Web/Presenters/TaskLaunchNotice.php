<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;

/**
 * What a launch's answer says happened, for a settings banner that follows the job.
 *
 * {@see \App\Tasks\Execution\TaskHandler::launch()} answers `queued` for a job that waits
 * behind others, and another status for one a worker has picked up.
 */
final class TaskLaunchNotice
{
    /**
     * @param mixed $payload the launch Result's payload
     * @return 'queued'|'running'
     */
    public static function state(mixed $payload): string
    {
        $status = is_array($payload) ? Cast::toString($payload['status'] ?? 'queued') : 'queued';

        return $status === 'queued' ? 'queued' : 'running';
    }

    /**
     * @param string $name the work's name, such as `The backup`
     * @param 'queued'|'running' $state
     */
    public static function sentence(string $name, string $state): string
    {
        return $name . ($state === 'queued' ? ' is queued.' : ' is starting.');
    }
}
