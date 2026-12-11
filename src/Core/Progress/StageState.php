<?php

declare(strict_types=1);

namespace App\Core\Progress;

/**
 * Where one declared stage of a run has got to.
 *
 * `Skipped` is a state of its own rather than a flavor of `Done`, which is why this is an
 * enum and not a bool. A scan phase that ends having done nothing, such as an unchanged
 * media server answering from its watermark or a provider with no work in scope, is not the
 * same event as one that ran. Collapsing the two produces a checklist of check marks implying work
 * that never happened.
 *
 * The values are persisted in `jobs.progress_stages_json`, so they are stable identifiers rather
 * than display strings.
 */
enum StageState: string
{
    /** Declared by the plan, not started. */
    case Pending = 'pending';

    /** Running now. Several stages can be active at once, because the scan's lanes are concurrent. */
    case Active = 'active';

    /** Ran and finished. */
    case Done = 'done';

    /** Reached, and had nothing to do. It is never inferred, and only a producer may say it. */
    case Skipped = 'skipped';

    /**
     * Reached, and its work was not done, such as a server that did not answer. It is a state of
     * its own for the reason `Skipped` is, because a step that failed never reads as one that had
     * nothing to do. Only a producer may say it.
     */
    case Failed = 'failed';

    /**
     * Ran and finished, and left part of its work undone, such as a server with one account that
     * could not be read. It is a state of its own, because a step with errors never shows the
     * check mark of a step that did all its work. Only a producer may say it.
     */
    case Partial = 'partial';
}
