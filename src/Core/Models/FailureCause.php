<?php

declare(strict_types=1);

namespace App\Core\Models;

/**
 * Why a failure happened, where the cause lies outside this machine.
 *
 * A Result or a task's outcome carries it, and a job that failed or completed with errors keeps
 * its value in `jobs.failure_cause`, so Settings → Status can tell a run the internet failed, or
 * one that only an unavailable connection held up, from one that failed here.
 */
enum FailureCause: string
{
    /** A server on the internet did not answer, so the run would succeed with a connection. */
    case Internet = 'internet';

    /**
     * The run's only problem was a connection that the connection monitor held unavailable.
     * Settings → Status names that connection in its own row, so it does not count the run again.
     */
    case UnavailableConnection = 'unavailable_connection';
}
