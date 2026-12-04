<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\ScriptTaskApi;

/**
 * Task result presentation profile: how this task's results are worded. Each task declares
 * it through `#[Task(resultProfile: …)]`, and it is never inferred from a nonzero counter or
 * from `mutatesFiles`.
 *
 * `mutatesFiles` is only the file-concurrency safety classification. A finder can read
 * files, a file-safe task can add an output, and neither fact selects dashboard wording. The
 * profile is the single input to a profile-aware result sentence. See docs/TASK_OUTCOMES.md
 * "Result profiles and words".
 */
#[ScriptTaskApi('The attribute\'s resultProfile takes it.')]
enum TaskResultProfile: string
{
    /** Changes files in place or produces outputs, worded "N files modified" or with the task's changeVerb. */
    case Mutation = 'mutation';

    /** Reports matches without changing anything, worded "12 untracked of 3,600 checked". */
    case Finder = 'finder';

    /**
     * Changes the records about the file rather than the file itself: Servarr tags,
     * corrected languages, written sidecars. It is worded with the task's own verb, as in
     * "N files tagged". It is distinct from Inspection, which stays strictly read-only,
     * because a metadata task reporting as an inspection reads as a no-op.
     */
    case Metadata = 'metadata';

    /** Reads and inspects without matching or changing, worded "N files processed". */
    case Inspection = 'inspection';

    /** No per-item accounting, worded "Completed in 4s". */
    case System = 'system';
}
