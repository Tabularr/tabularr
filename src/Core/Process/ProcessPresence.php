<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * What the process table says about a process recorded earlier by its pid and start mark.
 *
 * Only `Running` allows a signal, and only `Gone` allows the work of the recorded process to
 * be ended or taken over. `Unconfirmed` is neither, so a caller that must not wait for ever
 * bounds it by time. {@see ProcessIdentity::presence()} gives the answer.
 */
enum ProcessPresence
{
    /** The pid runs, and its start mark is the recorded one. */
    case Running;

    /** No process has the pid, or the one that has it started at another time. */
    case Gone;

    /** The pid runs, and its start mark is unreadable now or was never recorded. */
    case Unconfirmed;
}
