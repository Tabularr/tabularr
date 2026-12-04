<?php

declare(strict_types=1);

namespace App\Core\Models;

/**
 * Why a failure happened, where the cause lies outside this machine.
 *
 * A Result carries it as its failure reason, and a failed job keeps its value in
 * `jobs.failure_cause`, so Settings → Status can tell a run the internet failed from one that
 * failed here.
 */
enum FailureCause: string
{
    /** A server on the internet did not answer, so the run would succeed with a connection. */
    case Internet = 'internet';
}
