<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Connections\Registry\OnlyConnectionOutages;

/**
 * A task whose run can fail, rather than end Completed with errors, only because it could not read
 * some connections. A failed run hands back no outcome, so the engine asks the task.
 */
interface KeepsRunOutages
{
    /**
     * The problem of the run that just failed when it was only connections that gave it nothing to
     * read, as {@see \App\Connections\Registry\ConnectionReach::onlyOutages()} answers it, else null.
     */
    public function onlyOutages(): ?OnlyConnectionOutages;
}
