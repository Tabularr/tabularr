<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Library\Files\DeleteReason;

/**
 * Domain media mutation kind: which durable media identity or file change occurred. It is
 * the single typed authority for the durable change an evaluated, `changed` item persisted,
 * produced by the output-identity boundary
 * ({@see \App\Tasks\Batch\Processors\OutputFileReconciler}) after persistence.
 *
 * It is the source for file-history wording and for row-mutation derivation, and it is
 * never inferred from the item resolution or from `changed` alone. The reconciler knows
 * which transition it applied and records this fact directly.
 *
 * It maps onto three neighboring vocabularies and replaces none of them:
 * - {@see OutputKind} is what a task declares for the reconciler to apply.
 * - {@see DeleteReason} is `media_files.deleted_reason` for a soft-deleted source.
 * - {@see \App\Realtime\RowMutation\RowAction} is what the browser must do.
 */
enum MediaMutationKind: string
{
    /** Content rewritten in place, keeping the same on-disk path, with rename disabled. */
    case ContentReplaced = 'content_replaced';

    /** The file renamed within its folder, with or without its content rewritten. */
    case Renamed = 'renamed';

    /** File moved to a different directory, in a library or, with no new row, outside every library. */
    case Moved = 'moved';

    /** File removed to trash, soft-deleted with no successor. */
    case Trashed = 'trashed';

    /** An output added under the source's media identity, such as an extracted subtitle. */
    case SidecarAdded = 'sidecar_added';

    /** An independent media output added with its own durable identity. */
    case IndependentAdded = 'independent_added';

    /** One input replaced by multiple independent outputs, as a multi-episode split does. */
    case SplitIntoIndependent = 'split_into_independent';

    /**
     * An auxiliary file the item absorbed was removed, such as an external subtitle embedded
     * into the video and then soft-deleted. It is distinct from the item's own source fate:
     * the primary item was content-replaced while this file, a different row, was consumed
     * into it.
     */
    case AuxConsumed = 'aux_consumed';
}
