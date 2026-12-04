<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;

/**
 * The kind of output a processor declares for the orchestrator to apply in the post-batch
 * sync.
 *
 * Content replacement is absent from this list, because a task never declares it. A task
 * that rewrites or installs a file goes through
 * {@see \App\MediaProcessing\Pipeline\Services\FileInstaller}, which records the installed
 * transition on the TaskRunFile, and
 * {@see \App\Tasks\Batch\Processors\OutputFileReconciler} derives the replacement lineage
 * from that fact. Only the transitions below are declared, where the destination is
 * something the task knows and the installer does not.
 */
#[ScriptTaskApi('What kind of output that file is.')]
enum OutputKind: string
{
    /**
     * Path changed within the library. The old row is soft-deleted, a new row is appended,
     * and the seed row transitions. Declared by rename and move.
     */
    case Move = 'move';

    /**
     * File removed to trash. The old row is soft-deleted, with no new row and no new id.
     * Declared by move-to-trash.
     */
    case Trash = 'trash';

    /**
     * An auxiliary file the processed item's own mutation absorbed, such as a subtitle
     * sidecar embedded into its video by embed-subtitles. {@see Trash} soft-deletes the
     * processed item, while this soft-deletes a different file, looked up by the
     * OutputFile's path, and is therefore allowed alongside a recorded FileReplacement for
     * the video install. There is no new row and no forward hop, and an untracked path is
     * not an error. The declared path is the consumed file's original location, already
     * moved to trash on disk by the task, and is used only to find its database row.
     */
    case TrashConsumed = 'trash_consumed';

    /**
     * A file whose content went into the processed item's new version, as a later part and a
     * part's subtitle do in Join Video Parts. It is applied as {@see TrashConsumed} is, with
     * the reason {@see \App\Library\Files\DeleteReason::JOINED}, and its `trashPath` is
     * recorded so the file can be restored.
     */
    case TrashJoined = 'trash_joined';

    /**
     * An auxiliary file the processed item's rename took along, such as a subtitle sidecar
     * renamed with its video. The reconciler finds its live row by the OutputFile's
     * `fromPath` and moves that row to the declared path, as {@see Move} does for the item.
     * An untracked sidecar is not an error, and it is allowed beside a Move fate.
     */
    case MoveAuxiliary = 'move_auxiliary';

    /**
     * A new file belonging to the same media_item as the source, a sidecar of the same
     * logical media, such as a subtitle extracted from an episode. A new row shares the
     * source's media_item_id, and any earlier live row at that path becomes history.
     * The seed row is unchanged. Declared by extract-subtitles.
     */
    case Add = 'add';

    /**
     * A new file that resolves its own durable identity rather than the source's. It is used
     * when a task produces distinct media, such as splitting a multi-episode file into
     * per-episode files, where each episode is its own media_item. The reconciler registers
     * it like a scan-discovered file, through the episode-aware find-or-create in
     * {@see \App\Library\Services\LiveFileRegistrar}, so `S01E01` and `S01E02` land on
     * different items instead of collapsing onto the source's single item. Declared by
     * Split Multi-Episode Files.
     */
    case AddIndependent = 'add_independent';

    /**
     * A new file the library does not record, declared so the effect contract can see it.
     * Copy Files to a destination outside every library root produces one: the bytes are
     * real, verified and on disk, and there is no library row to create because the
     * destination is part of no library.
     *
     * The reconciler creates nothing for it and counts it as evidence. Without a kind for
     * this, such a copy reports `changed` with no output at all, which is the shape the
     * contract treats as a false claim, so a copy that worked ends the run
     * `completed_with_errors`. Declaring the effect keeps the contract refusing a bare
     * `changed` while the task stops making one.
     */
    case AddUntracked = 'add_untracked';
}
