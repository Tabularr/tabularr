/**
 * Uploads from the browser into a library folder, in verified chunks.
 *
 * The Upload Files dialog is a server partial. This module reads the files chosen in it,
 * asks `/ui/upload` to queue the Upload Files task, and then sends each file as a
 * sequence of PUTs, one chunk each, carrying the chunk's CRC-32. The server keeps a chunk
 * only when the checksum matches and it lands where the file ends, and it answers with the
 * byte to continue from. A damaged chunk is sent again and a lost answer is resynced, so a
 * file is only ever assembled from verified bytes in order.
 *
 * This tab is the sender, so the upload lasts only while the tab stays open. The panel
 * says so, and leaving the page asks first. The task monitor shows the same upload from
 * the server's side, and canceling either one deletes every file that had not finished.
 *
 * CRC-32 rather than SHA-256, because `crypto.subtle` exists only in a secure context and
 * a LAN install served over plain HTTP has none. See docs/BROWSER_UPLOAD.md.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage, isolate, setParts} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {format} from "app/byte-formatter";
import {postForm, csrfHeaders} from "app/csrf";
import {beginDelayedButtonBusy, beginDelayedDialogBusy} from "app/ctx-busy";
import {iconHtml} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {setOptionOff} from "app/option-reason";
import {progressHtml, setProgress} from "app/progress";
import {toast} from "app/toast";
import {setValueTitle} from "app/value-title";

/** The endpoints. All authenticated, the state-changing ones CSRF-checked. */
const DIALOG_URL = "/partials/ctx-dialog/upload";
const LAUNCH_URL = "/ui/upload";
const CONFLICTS_URL = "/ui/upload/conflicts";

/** The header the chunk endpoint reads the checksum from. UploadController::CHECKSUM_HEADER. */
const CHECKSUM_HEADER = "X-Upload-Checksum";

/** How many times one chunk is sent before the upload gives up. */
const MAX_ATTEMPTS = 6;

/** The first retry waits this long, and each one after waits twice as long. */
const RETRY_BASE_MS = 1000;

/** Statuses a reverse proxy answers while the app behind it is briefly unreachable. */
const RETRYABLE_STATUSES = [502, 503, 504];

/** How long a finished upload's row stays in the panel. */
const DONE_ROW_MS = 8000;

const PANEL_ID = "upload-panel";

/**
 * @typedef {{
 *     jobId: number,
 *     files: File[],
 *     totalBytes: number,
 *     sentBytes: number,
 *     fileIndex: number,
 *     canceled: boolean,
 *     controller: AbortController | null,
 *     row: HTMLElement | null,
 *     startedAt: number,
 * }} UploadState
 */

/** @type {Map<number, UploadState>} */
const uploads = new Map();

/** Closes the dialog the upload was started from. Set by {@link openUploadDialog}. */
let dismissDialog = () => {};

/** @type {Uint32Array | null} */
let crcTable = null;

/**
 * The files each open dialog will send, from its picker or from a drop.
 *
 * @type {WeakMap<HTMLElement, File[]>}
 */
const chosenFiles = new WeakMap();

/** Dropped zero-byte files have no bytes the browser can verify. */
/** @type {WeakMap<HTMLElement, Set<File>>} */
const emptyDrops = new WeakMap();

/** The class a dialog's drop box wears while files are dragged over the dialog. */
const DRAG_OVER_CLASS = "is-drag-over";

/** The class a dialog's drop box wears once files are listed, which makes it short. */
const HAS_FILES_CLASS = "has-files";

/**
 * @typedef {{keptAs: string, isFolder: boolean}} Conflict
 */

/**
 * The chosen files each open dialog found already in the folder, by position in the list.
 *
 * @type {WeakMap<HTMLElement, Map<number, Conflict>>}
 */
const conflictsByDialog = new WeakMap();

/**
 * The latest conflict check each dialog sent, so an older answer arriving late is ignored.
 *
 * @type {WeakMap<HTMLElement, number>}
 */
const checkSequence = new WeakMap();

/**
 * Opens the Upload Files dialog for one folder.
 *
 * @param {string} folderPath the folder in server form, from its row's `data-path`
 * @param {() => void} dismiss closes the ctx dialog once the upload has started
 */
export function openUploadDialog(folderPath, dismiss) {
    dismissDialog = dismiss;
    if (!window.htmx || folderPath === "") {
        return;
    }
    const endBusy = beginDelayedDialogBusy();
    void Promise.resolve(window.htmx.ajax("GET", DIALOG_URL + "?folder_path=" + encodeURIComponent(folderPath), {
        target: "#ctx-dialog-anchor", swap: "innerHTML",
    })).catch(() => {
        toast.error("Could not load the upload dialog.");
    }).finally(endBusy);
}

/**
 * The CRC-32 of `bytes` as 8 lowercase hex digits, the same value PHP's `crc32b` gives.
 *
 * @param {Uint8Array} bytes
 * @returns {string}
 */
export function crc32Hex(bytes) {
    const table = crcTable ?? (crcTable = buildCrcTable());
    let crc = 0xFFFFFFFF;
    for (let i = 0; i < bytes.length; i++) {
        crc = table[(crc ^ bytes[i]) & 0xFF] ^ (crc >>> 8);
    }

    return ((crc ^ 0xFFFFFFFF) >>> 0).toString(16).padStart(8, "0");
}

/** @returns {Uint32Array} */
function buildCrcTable() {
    const table = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
        let c = n;
        for (let k = 0; k < 8; k++) {
            c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
        }
        table[n] = c >>> 0;
    }

    return table;
}

/**
 * Shows the chosen files in the dialog and enables Upload.
 *
 * @param {HTMLElement} input
 */
function onFilesChosen(input) {
    const dialog = input.closest("[data-upload-dialog]");
    if (!(dialog instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
        return;
    }
    chooseFiles(dialog, Array.from(input.files ?? []), false);
    input.value = "";
}

/**
 * Takes files dropped anywhere on the dialog, as the picker would have.
 *
 * A folder arrives as an entry with no bytes the browser can read, so a drop that holds
 * one is refused with a sentence rather than uploaded as an empty file.
 *
 * @param {HTMLElement} dialog
 * @param {DataTransfer | null} transfer
 */
export function onFilesDropped(dialog, transfer) {
    const input = dialog.querySelector("[data-upload-input]");
    if (!transfer || (input instanceof HTMLInputElement && input.disabled)) {
        return;
    }
    const items = Array.from(transfer.items ?? []);
    const hasFolder = items.some((item) => item.kind === "file" && item.webkitGetAsEntry?.()?.isDirectory === true);
    if (hasFolder) {
        setDialogStatus(dialog, "Folders cannot be uploaded. Drop the files inside them instead.", true);
        return;
    }
    const files = Array.from(transfer.files ?? []);
    if (files.length > 0) {
        chooseFiles(dialog, files, true);
    }
}

/**
 * Records the files an upload from this dialog will send, lists them, and asks the server
 * which of their names are already in the folder.
 *
 * @param {HTMLElement} dialog
 * @param {File[]} files
 * @param {boolean} dropped
 */
function chooseFiles(dialog, files, dropped) {
    const chosen = [...(chosenFiles.get(dialog) ?? [])];
    const empty = emptyDrops.get(dialog) ?? new Set();
    for (const file of files) {
        const index = chosen.findIndex((listed) => listed.name === file.name);
        if (index >= 0) {
            empty.delete(chosen[index]);
            chosen[index] = file;
        } else {
            chosen.push(file);
        }
        if (dropped && file.size === 0) {
            empty.add(file);
        }
    }
    chosenFiles.set(dialog, chosen);
    emptyDrops.set(dialog, empty);
    conflictsByDialog.set(dialog, new Map());
    const list = dialog.querySelector("[data-upload-list]");
    if (list instanceof HTMLElement) {
        list.replaceChildren(...chosen.map(fileRow));
        list.hidden = chosen.length === 0;
    }
    dialog.querySelector(".upload-picker")?.classList.toggle(HAS_FILES_CLASS, chosen.length > 0);
    refreshDialog(dialog);
    void checkConflicts(dialog);
}

/** @param {HTMLElement} button */
function onFileRemoved(button) {
    const dialog = button.closest("[data-upload-dialog]");
    if (!(dialog instanceof HTMLElement)) {
        return;
    }
    const index = Number(button.dataset.uploadIndex);
    const files = chosenFiles.get(dialog) ?? [];
    if (!Number.isInteger(index) || index < 0 || index >= files.length) {
        return;
    }
    emptyDrops.get(dialog)?.delete(files[index]);
    chosenFiles.set(dialog, files.filter((_, position) => position !== index));
    conflictsByDialog.set(dialog, new Map());
    const list = dialog.querySelector("[data-upload-list]");
    if (list instanceof HTMLElement) {
        const remaining = chosenFiles.get(dialog) ?? [];
        list.replaceChildren(...remaining.map(fileRow));
        list.hidden = remaining.length === 0;
        dialog.querySelector(".upload-picker")?.classList.toggle(HAS_FILES_CLASS, remaining.length > 0);
    }
    refreshDialog(dialog);
    void checkConflicts(dialog);
}

/**
 * Asks the server which chosen names are already in the folder, and marks them.
 *
 * A failed check marks nothing, and the launch still refuses a taken name.
 *
 * @param {HTMLElement} dialog
 */
export async function checkConflicts(dialog) {
    const sequence = (checkSequence.get(dialog) ?? 0) + 1;
    checkSequence.set(dialog, sequence);
    const files = chosenFiles.get(dialog) ?? [];
    if (files.length === 0) {
        return;
    }

    /** @type {{ok?: boolean, data?: {conflicts?: {index: number, kept_as: string, is_folder: boolean}[]}}} */
    let body = {};
    const response = await requestJson(CONFLICTS_URL, {json: {
            destination_dir: String(dialog.dataset.folderPath || ""),
            names: files.map((file) => file.name),
        }});
    body = response.ok ? response.data : {ok: false, error: response.message};
    // A later choice of files has already asked again.
    if (checkSequence.get(dialog) !== sequence || body.ok !== true) {
        return;
    }

    /** @type {Map<number, Conflict>} */
    const conflicts = new Map();
    for (const conflict of body.data?.conflicts ?? []) {
        conflicts.set(Number(conflict.index), {
            keptAs: String(conflict.kept_as || ""),
            isFolder: conflict.is_folder === true,
        });
    }
    conflictsByDialog.set(dialog, conflicts);
    refreshDialog(dialog);
}

/**
 * What this dialog does with a name already in the folder, from its two boxes.
 *
 * @param {HTMLElement} dialog
 * @returns {"stop"|"replace"|"keep_both"}
 */
export function conflictPolicy(dialog) {
    const checked = dialog.querySelector('input[name="on_conflict"]:checked');
    const value = checked instanceof HTMLInputElement ? checked.value : "";

    return value === "replace" || value === "keep_both" ? value : "stop";
}

/**
 * Whether a replaced file goes to the trash, which the dialog offers only under Replace.
 *
 * @param {HTMLElement} dialog
 * @returns {boolean}
 */
export function trashReplaced(dialog) {
    const box = dialog.querySelector('input[name="trash_replaced"]');

    return box instanceof HTMLInputElement && box.checked && !box.disabled;
}

/**
 * The trash box is live only while Replace is checked and the trash can take files from
 * this folder. A box that goes dead is cleared, so it never sends a choice the reader
 * cannot see.
 *
 * @param {HTMLElement} dialog
 */
function syncTrashToggle(dialog) {
    const box = dialog.querySelector('input[name="trash_replaced"]');
    if (!(box instanceof HTMLInputElement)) {
        return;
    }
    const refusal = dialog.querySelector("[data-trash-refusal]")?.getAttribute("data-trash-refusal") ?? "";
    const live = conflictPolicy(dialog) === "replace" && refusal === "";
    setOptionOff(box, !live);
    if (!live) {
        box.checked = false;
    }
}

/**
 * Checking Replace or Keep Both clears the other, because a file is either replaced or kept.
 *
 * @param {HTMLElement} box
 */
function onPolicyChanged(box) {
    const dialog = box.closest("[data-upload-dialog]");
    if (!(dialog instanceof HTMLElement) || !(box instanceof HTMLInputElement)) {
        return;
    }
    if (box.checked && box.name === "on_conflict") {
        dialog.querySelectorAll('input[name="on_conflict"]').forEach((other) => {
            if (other !== box && other instanceof HTMLInputElement) {
                other.checked = false;
            }
        });
    }
    refreshDialog(dialog);
}

/**
 * Marks each listed file whose name is taken, and sets the status and Upload to match.
 *
 * @param {HTMLElement} dialog
 */
export function refreshDialog(dialog) {
    const files = chosenFiles.get(dialog) ?? [];
    const conflicts = conflictsByDialog.get(dialog) ?? new Map();
    syncTrashToggle(dialog);
    const policy = conflictPolicy(dialog);
    const trash = trashReplaced(dialog);
    const maxFiles = Number(dialog.dataset.maxFiles || 0);

    const empty = emptyDrops.get(dialog) ?? new Set();
    dialog.querySelectorAll("[data-upload-list] .upload-file-row").forEach((row, index) => {
        const note = row.querySelector(".upload-file-note");
        if (note instanceof HTMLElement) {
            const [text, tone] = empty.has(files[index])
                ? ["This drop has no readable bytes. Choose the file from an extracted folder.", "danger"]
                : conflictNote(conflicts.get(index), policy, trash);
            note.textContent = text;
            note.dataset.tone = tone;
            note.hidden = text === "";
        }
    });

    const total = files.reduce((sum, file) => sum + file.size, 0);
    const tooMany = maxFiles > 0 && files.length > maxFiles;
    const emptyCount = files.filter((file) => empty.has(file)).length;
    const folders = [...conflicts.values()].filter((conflict) => conflict.isFolder).length;
    /** @type {[string, boolean]} */
    let status = [files.length === 0 ? "" : `${countText(files.length, "file", "files")}, ${format(total)}.`, false];
    if (emptyCount > 0) {
        status = ["A 0 B drop cannot be verified. Remove it or choose the file from an extracted folder.", true];
    } else if (tooMany) {
        status = [`An upload carries at most ${formatCount(maxFiles)} files. Choose fewer files.`, true];
    } else if (conflicts.size > 0 && policy === "stop") {
        status = [conflicts.size === 1
            ? "One of the files is already in this folder. Choose Replace Existing Files or Keep Both Files to upload it."
            : `${formatCount(conflicts.size)} of the files are already in this folder. Choose Replace Existing Files or Keep Both Files to upload them.`, true];
    } else if (folders > 0 && policy === "replace") {
        status = ["A folder has the name of one of the files, and a folder is never replaced. Choose Keep Both Files instead.", true];
    }
    setDialogStatus(dialog, status[0], status[1]);

    const submit = dialog.querySelector("[data-upload-submit]");
    if (submit instanceof HTMLButtonElement) {
        submit.disabled = files.length === 0 || status[1];
    }
}

/**
 * The words beside a listed file whose name is taken, and their tone.
 *
 * @param {Conflict | undefined} conflict
 * @param {"stop"|"replace"|"keep_both"} policy
 * @param {boolean} [trash] whether a replaced file goes to the trash
 * @returns {[string, "" | "danger" | "warning" | "muted"]}
 */
export function conflictNote(conflict, policy, trash = false) {
    if (!conflict) {
        return ["", ""];
    }
    if (policy === "keep_both") {
        return [`Uploads as ${conflict.keptAs}`, "muted"];
    }
    if (conflict.isFolder) {
        return ["A folder has this name", "danger"];
    }

    if (policy === "replace") {
        return trash ? ["Moves the existing file to the trash", "muted"] : ["Deletes the existing file", "warning"];
    }

    return ["Already in this folder", "danger"];
}

/**
 * @param {File} file
 * @param {number} index
 * @returns {HTMLLIElement}
 */
function fileRow(file, index) {
    const item = document.createElement("li");
    item.className = "upload-file-row";
    const name = document.createElement("span");
    name.className = "upload-file-name";
    name.textContent = file.name;
    setValueTitle(name, file.name);
    const note = document.createElement("span");
    note.className = "upload-file-note";
    note.hidden = true;
    const size = document.createElement("span");
    size.className = "upload-file-size";
    size.textContent = format(file.size);
    const remove = document.createElement("button");
    remove.type = "button";
    remove.className = "btn btn--icon btn--sm btn--quiet upload-file-remove";
    remove.dataset.action = "upload.remove";
    remove.dataset.uploadIndex = String(index);
    remove.setAttribute("aria-label", `Remove ${isolate(file.name)}`);
    remove.innerHTML = iconHtml("remove-item");
    item.append(name, size, remove, note);

    return item;
}

/**
 * @param {HTMLElement} dialog
 * @param {string} message
 * @param {boolean} isError
 */
function setDialogStatus(dialog, message, isError) {
    setInlineStatus(dialog.querySelector("[data-upload-status]"), message, {tone: isError ? "error" : ""});
}

/**
 * Queues the upload on the server, closes the dialog, and starts sending.
 *
 * @param {HTMLElement} button
 */
async function onStart(button) {
    const dialog = button.closest("[data-upload-dialog]");
    if (!(dialog instanceof HTMLElement) || !(button instanceof HTMLButtonElement)) {
        return;
    }
    const files = chosenFiles.get(dialog) ?? [];
    if (files.length === 0) {
        return;
    }

    const endBusy = beginDelayedButtonBusy(button);
    setDialogStatus(dialog, "Preparing the upload…", false);

    const checked = (/** @type {string} */ name) => {
        const box = dialog.querySelector(`input[name="${name}"]`);
        return box instanceof HTMLInputElement && box.checked && !box.disabled;
    };

    /** @type {{ok?: boolean, error?: string, data?: {job_id?: number, chunk_bytes?: number}}} */
    let body = {};
    try {
        const response = await requestJson(LAUNCH_URL, {json: {
                destination_dir: String(dialog.dataset.folderPath || ""),
                files: files.map((file) => ({
                    name: file.name,
                    size: file.size,
                    mtime: Math.floor(file.lastModified / 1000),
                })),
                ask_connections_to_rescan: checked("ask_connections_to_rescan"),
                on_conflict: conflictPolicy(dialog),
                trash_replaced: trashReplaced(dialog),
            }});
        body = response.ok ? response.data : {ok: false, error: response.message};
    } finally {
        endBusy();
    }

    const jobId = Number(body.data?.job_id || 0);
    const chunkBytes = Number(body.data?.chunk_bytes || 0);
    if (body.ok !== true || jobId < 1 || chunkBytes < 1) {
        // A name taken since the files were chosen is marked before the refusal is shown.
        await checkConflicts(dialog);
        setDialogStatus(dialog, extractErrorMessage(body, "The upload could not start."), true);
        return;
    }

    dismissDialog();

    /** @type {UploadState} */
    const state = {
        jobId,
        files,
        totalBytes: files.reduce((sum, file) => sum + file.size, 0),
        sentBytes: 0,
        fileIndex: 0,
        canceled: false,
        controller: null,
        row: null,
        startedAt: Date.now(),
    };
    uploads.set(jobId, state);
    state.row = panelRow(state);
    renderRow(state, "");

    await runUpload(state, chunkBytes);
}

/**
 * Sends every file of one upload, in order, and reports how it ended.
 *
 * @param {UploadState} state
 * @param {number} chunkBytes
 */
export async function runUpload(state, chunkBytes) {
    try {
        for (let index = 0; index < state.files.length; index++) {
            state.fileIndex = index;
            const outcome = await sendFile(state, index, chunkBytes);
            if (outcome !== "") {
                finish(state, outcome, true);
                return;
            }
        }
        finish(state, `Uploaded ${countText(state.files.length, "file", "files")}. The task is registering them.`, false);
    } catch (error) {
        // A file that can no longer be read, such as one deleted from the disk it was
        // chosen on. The server has to hear about it or it waits for the idle timeout.
        await cancelOnServer(state.jobId);
        finish(state, "The upload stopped: " + String(error instanceof Error ? error.message : error), true);
    }
}

/**
 * Sends one file chunk by chunk.
 *
 * @param {UploadState} state
 * @param {number} index
 * @param {number} chunkBytes
 * @returns {Promise<string>} "" when the file arrived, or why the upload stopped
 */
async function sendFile(state, index, chunkBytes) {
    const file = state.files[index];
    // An empty file is complete on the server before any chunk is sent.
    let offset = 0;
    let attempts = 0;

    while (offset < file.size) {
        if (state.canceled) {
            return "The upload was canceled.";
        }

        const end = Math.min(offset + chunkBytes, file.size);
        const bytes = new Uint8Array(await file.slice(offset, end).arrayBuffer());
        const reply = await sendChunk(state, index, offset, bytes, crc32Hex(bytes));

        if (reply.kind === "accepted" || reply.kind === "resync") {
            const stalled = reply.kind === "resync" && reply.received === offset && !reply.complete;
            if (reply.kind === "accepted") {
                attempts = 0;
            } else if (++attempts >= MAX_ATTEMPTS) {
                await cancelOnServer(state.jobId);
                return `${file.name} could not be resumed.`;
            }
            state.sentBytes += reply.received - offset;
            offset = reply.received;
            renderRow(state, "");
            if (reply.complete) {
                return "";
            }
            // The server is still writing an earlier copy of this chunk.
            if (stalled) {
                await pause(RETRY_BASE_MS);
            }
            continue;
        }
        if (reply.kind === "gone") {
            return extractErrorMessage(reply, "The upload was canceled.");
        }
        if (reply.kind === "fatal") {
            await cancelOnServer(state.jobId);
            return extractErrorMessage(reply, `${file.name} could not be uploaded.`);
        }

        // Damaged or unreachable. The same chunk goes again after a pause.
        if (++attempts >= MAX_ATTEMPTS) {
            await cancelOnServer(state.jobId);
            return `${file.name} failed after ${MAX_ATTEMPTS} attempts: ${reply.error}`;
        }
        renderRow(state, `Retrying: ${reply.error}`);
        await pause(RETRY_BASE_MS * 2 ** (attempts - 1));
    }

    return "";
}

/**
 * @typedef {{kind: "accepted"|"resync", received: number, complete: boolean}
 *     | {kind: "retry"|"gone"|"fatal", error: string}} ChunkReply
 */

/**
 * PUTs one chunk and says what the server made of it.
 *
 * @param {UploadState} state
 * @param {number} index
 * @param {number} offset
 * @param {Uint8Array} bytes
 * @param {string} checksum
 * @returns {Promise<ChunkReply>}
 */
async function sendChunk(state, index, offset, bytes, checksum) {
    state.controller = new AbortController();
    /** @type {Response} */
    let response;
    try {
        response = await fetch(`/ui/upload/${state.jobId}/${index}?offset=${offset}`, {
            method: "PUT",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/octet-stream",
                ...csrfHeaders(),
                [CHECKSUM_HEADER]: checksum,
            },
            body: bytes,
            signal: state.controller.signal,
        });
    } catch {
        return state.canceled
            ? {kind: "gone", error: "The upload was canceled."}
            : {kind: "retry", error: "the connection dropped"};
    } finally {
        state.controller = null;
    }

    /** @type {{ok?: boolean, error?: string, data?: {received?: number, complete?: boolean}}} */
    let body = {};
    try {
        body = await response.json();
    } catch {
        body = {};
    }
    const received = Number(body.data?.received ?? -1);
    const complete = body.data?.complete === true;
    const error = extractErrorMessage(body, "");

    if (response.ok && received >= 0) {
        return {kind: "accepted", received, complete};
    }
    if (response.status === 409 && received >= 0) {
        return {kind: "resync", received, complete};
    }
    // A damaged chunk, or a proxy in between that could not reach the app for a moment.
    if (response.status === 422 || RETRYABLE_STATUSES.includes(response.status)) {
        return {kind: "retry", error: error || "the chunk arrived damaged"};
    }
    if (response.status === 410) {
        return {kind: "gone", error: error || "The upload was canceled."};
    }

    return {kind: "fatal", error: error || `The server answered ${response.status}.`};
}

/**
 * Stops one upload from this tab. The server deletes every file that had not finished.
 *
 * @param {number} jobId
 */
async function cancelUpload(jobId) {
    const state = uploads.get(jobId);
    if (!state || state.canceled) {
        return;
    }
    state.canceled = true;
    state.controller?.abort();
    renderRow(state, "Canceling…");
    await cancelOnServer(jobId);
}

/** @param {number} jobId */
async function cancelOnServer(jobId) {
    try {
        await postForm(`/ui/upload/${jobId}/cancel`, {});
    } catch {
        // The task's idle timeout discards the files if the cancel never arrives.
    }
}

/**
 * @param {UploadState} state
 * @param {string} message
 * @param {boolean} isError
 */
function finish(state, message, isError) {
    uploads.delete(state.jobId);
    renderRow(state, message, true);
    if (state.canceled) {
        toast.info(message, {placement: "stack"});
    } else if (isError) {
        toast.error(message, {placement: "stack"});
    } else {
        toast.success(message, {placement: "stack"});
    }
    window.setTimeout(() => {
        state.row?.remove();
        const panel = document.getElementById(PANEL_ID);
        if (panel && panel.querySelector(".upload-panel-row") === null) {
            panel.remove();
        }
    }, DONE_ROW_MS);
}

/**
 * The panel row for one upload, created with the panel when it is the first.
 *
 * @param {UploadState} state
 * @returns {HTMLElement}
 */
function panelRow(state) {
    let panel = document.getElementById(PANEL_ID);
    if (!panel) {
        panel = document.createElement("section");
        panel.id = PANEL_ID;
        panel.className = "upload-panel";
        panel.setAttribute("aria-live", "polite");
        panel.setAttribute("aria-label", "Uploads");
        const note = document.createElement("p");
        note.className = "upload-panel-note";
        note.textContent = "Keep this tab open until the upload finishes.";
        panel.append(note);
        document.body.append(panel);
    }

    const row = document.createElement("div");
    row.className = "upload-panel-row";
    row.innerHTML = `
        <div class="upload-panel-head">
            <span class="upload-panel-title">${iconHtml("upload")} <span data-upload-label></span></span>
            <button type="button" class="btn btn--sm btn--ghost" data-action="task-monitor.open-task">Task</button>
            <button type="button" class="btn btn--sm btn--ghost" data-action="upload.cancel">Cancel</button>
        </div>
        ${progressHtml(0, {extra: "upload-panel-bar"})}
        <div class="upload-panel-detail" data-upload-detail></div>`;
    row.querySelectorAll("button").forEach((btn) => {
        btn.dataset.jobId = String(state.jobId);
    });
    panel.append(row);

    return row;
}

/**
 * @param {UploadState} state
 * @param {string} note shown instead of the speed when it is not ""
 * @param {boolean} [done]
 */
function renderRow(state, note, done = false) {
    const row = state.row;
    if (!row) {
        return;
    }
    const percent = state.totalBytes > 0 ? Math.floor((state.sentBytes / state.totalBytes) * 100) : 100;
    const file = state.files[state.fileIndex];
    const label = row.querySelector("[data-upload-label]");
    const bar = row.querySelector(".upload-panel-bar");
    const detail = row.querySelector("[data-upload-detail]");

    if (label) {
        label.textContent = done
            ? note
            : `${file?.name ?? ""} (${formatCount(state.fileIndex + 1)} of ${formatCount(state.files.length)})`;
    }
    setProgress(bar, done && note.startsWith("Uploaded") ? 100 : percent);
    if (detail) {
        const seconds = Math.max(1, (Date.now() - state.startedAt) / 1000);
        setParts(detail, done
            ? []
            : note !== ""
                ? [`${percent}%`, note]
                : [`${percent}%`, `${format(state.sentBytes)} of ${format(state.totalBytes)}`, `${format(state.sentBytes / seconds)}/s`]);
    }
    row.querySelector('[data-action="upload.cancel"]')?.toggleAttribute("hidden", done);
}

/** @param {number} ms */
function pause(ms) {
    return new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
}

/** True while this tab is sending an upload. */
export function isUploading() {
    return uploads.size > 0;
}

// Leaving the page stops every upload this tab is sending, so the browser asks first.
addEventListener("beforeunload", (event) => {
    if (isUploading()) {
        event.preventDefault();
    }
});

/**
 * The upload dialog a drag event is over, or null. Only a drag carrying files counts, so
 * dragging text or a row inside the page is left alone.
 *
 * @param {DragEvent} event
 * @returns {HTMLElement | null}
 */
function dialogUnderDrag(event) {
    const types = Array.from(event.dataTransfer?.types ?? []);
    if (!types.includes("Files") || !(event.target instanceof Element)) {
        return null;
    }
    const dialog = event.target.closest("[data-upload-dialog]");

    return dialog instanceof HTMLElement ? dialog : null;
}

/**
 * @param {HTMLElement} dialog
 * @param {boolean} on
 */
function highlightDropBox(dialog, on) {
    dialog.querySelector(".upload-picker")?.classList.toggle(DRAG_OVER_CLASS, on);
}

// The whole dialog takes a drop rather than the box alone. A drop that misses the box by a
// few pixels would otherwise make the browser open the file in place of the page.
document.addEventListener("dragover", (event) => {
    const dialog = dialogUnderDrag(event);
    if (!dialog) {
        return;
    }
    event.preventDefault();
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = "copy";
    }
    highlightDropBox(dialog, true);
});

document.addEventListener("dragleave", (event) => {
    const dialog = dialogUnderDrag(event);
    const next = event.relatedTarget;
    if (dialog && !(next instanceof Node && dialog.contains(next))) {
        highlightDropBox(dialog, false);
    }
});

document.addEventListener("drop", (event) => {
    const dialog = dialogUnderDrag(event);
    if (!dialog) {
        return;
    }
    event.preventDefault();
    highlightDropBox(dialog, false);
    onFilesDropped(dialog, event.dataTransfer);
});

registerActions({
    "upload.choose": (element) => onFilesChosen(element),
    "upload.remove": (element) => onFileRemoved(element),
    "upload.policy": (element) => onPolicyChanged(element),
    "upload.start": (element) => {
        void onStart(element);
    },
    "upload.cancel": (element) => {
        void cancelUpload(Number(element.dataset.jobId || 0));
    },
});
