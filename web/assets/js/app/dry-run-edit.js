/**
 * Edit Options on a dry run of a task that its own dialog starts, such as Set Episode Order in
 * Media Servers, Restore Watch History, Move to Trash, or Delete Title.
 *
 * `app/task-picker` reads what the dry run ran with from GET /ui/tasks/{id}/edit-options, whose
 * `dialog` names the dialog that starts the task, and hands it to that dialog's module through
 * {@link DRY_RUN_EDIT_EVENT} on the document, because each of those modules imports more than the
 * Run Task module may. The module opens its dialog on the dry run's choices, and nothing runs
 * until the person presses the dialog's own button.
 */

/** The event on the document that carries a dry run's choices to the dialog that starts its task. */
export const DRY_RUN_EDIT_EVENT = "dry-run-edit-dialog";

/**
 * @typedef {{job_id: number, task_key: string, dialog: string, options: Record<string, unknown>,
 *     targets: Array<{type: string, path: string, id?: number}>}} DialogEdit
 */

/**
 * Hands a dry run's choices to the dialog that starts its task.
 *
 * @param {DialogEdit} edit
 */
export function openDryRunDialog(edit) {
    document.dispatchEvent(new CustomEvent(DRY_RUN_EDIT_EVENT, {detail: edit}));
}
