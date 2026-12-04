<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * What a {@see TrackEditApplier} did with one file.
 *
 * `Changed` means the file was rewritten, giving a new `media_files` row and a `[CMvN]`
 * bump. `Completed` means the file already matched the plan, so there was nothing to do.
 * `Skipped` means the file was deliberately bypassed, usually for an unsupported container,
 * and the reason travels in the `Result` message.
 */
enum TrackEditDisposition
{
    case Changed;
    case Completed;
    case Skipped;
}
