<?php

declare(strict_types=1);

namespace App\Library\FileUse;

/**
 * The three answers a {@see FileUseProbe} can give about a library file.
 *
 * `Unknown` is not `Free`. A probe that could not reach its source, with Tdarr down or /proc
 * unreadable, knows nothing, and collapsing that into a free file is the fail-open defect this
 * domain exists to remove. The caller decides what to do with an `Unknown`. See
 * {@see FileUseInspector}.
 */
enum FileUseState
{
    /** Every probe answered and none found a writer. */
    case Free;

    /** A probe positively identified an active or imminent writer. */
    case InUse;

    /** At least one probe could not answer, and none reported InUse. */
    case Unknown;
}
