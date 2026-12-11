/**
 * The whole-editor snapshots Undo and Reset use, and the footer's Undo and Reset buttons.
 *
 * A snapshot holds every track's values and the order of every file, from the records of
 * app/track-editor-model, so it covers the files that are not drawn. The preset order, the
 * unsaved presets, the hand edits and the preview state travel in the same snapshot, which
 * makes a preset preview one reversible editor operation and keeps what a preset changed apart
 * from what a hand did. Every change to the stack dispatches `edit-tracks:undo-changed`.
 */
import {getCombobox} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {batchEditorMutation} from "app/track-editor-batch";
import {restoreDrafts, snapshotDrafts} from "app/track-editor-drafts";
import {hiddenHandEditsText} from "app/track-editor-filter";
import {FLAG_FIELDS, fileById, orderTracks, supportedFiles} from "app/track-editor-model";
import {clearTrackSelection} from "app/track-editor-selected";
import {clearManualState, clearPresetBase, restoreManualState, snapshotManualState} from "app/track-editor-state";
import {reorderDrawnRows} from "app/track-editor-view";

const UNDO_LIMIT = 20;

const UNDO_CHANGED = "edit-tracks:undo-changed";

/**
 * One file's tracks in a snapshot, in their order.
 * @typedef {{fileId: string, tracks: Array<{uid: string|null, streamOrder: string, keep: boolean, language: string, title: string,
 *     policy: string, format: string, flags: Record<string, {decision: string}>}>}} HeldFileState
 */

/** @type {Array<*>} */
const undoStack = [];
/** @type {*|null} */
let baseline = null;
/** @type {Element|null} */
let baselineRoot = null;
let burstActive = false;
/** @type {*|null} */
let armedSnapshot = null;
/** @type {Element|null} */
let armedRoot = null;

/**
 * Every supported file's tracks as they stand, with the editor state beside them.
 *
 * @param {Element} rootEl @param {string[]|null} presetIdsOverride
 * @returns {HeldFileState[] & {editorState?: *}}
 */
function snapshotFiles(rootEl, presetIdsOverride = null) {
    /** @type {HeldFileState[]} */
    const files = supportedFiles().map((file) => ({
        fileId: file.id,
        tracks: file.tracks.map((track) => ({
            uid: track.uid || null,
            streamOrder: track.id,
            keep: track.keep,
            language: track.language.trim(),
            title: track.title,
            policy: track.titlePolicy || "leave",
            format: track.titleFormat || "",
            flags: Object.fromEntries(FLAG_FIELDS.map((field) => [field, {decision: track.flags[field].decision}])),
        })),
    }));

    const comboValue = getCombobox("et-preset-combo")?.getValue() ?? [];
    const currentPresetIds = Array.isArray(comboValue) ? comboValue : [String(comboValue || "")];
    const preview = document.getElementById("edit-tracks-preview");
    const previewState = document.getElementById("et-preview-state");
    Object.defineProperty(files, "editorState", {
        enumerable: false,
        value: {
            presetIds: Array.isArray(presetIdsOverride)
                ? [...presetIdsOverride]
                : currentPresetIds.filter((id) => id !== "" && id !== "0"),
            drafts: snapshotDrafts(),
            manual: snapshotManualState(),
            previewHtml: preview instanceof HTMLElement ? preview.innerHTML : "",
            previewReady: rootEl instanceof HTMLElement ? rootEl.dataset.previewReady : undefined,
            previewDirty: rootEl instanceof HTMLElement ? rootEl.dataset.previewDirty : undefined,
            previewCovered: rootEl instanceof HTMLElement ? rootEl.dataset.previewCovered : undefined,
            previewStateText: previewState?.textContent || "",
        },
    });
    return files;
}

/**
 * Puts a snapshot back, as one batch. The values are written to the records as they were,
 * without announcing each, because a snapshot is a whole state, and one
 * `edit-tracks:state-restored` follows.
 *
 * @param {Element} rootEl @param {*} snapshot
 */
function restoreFiles(rootEl, snapshot) {
    batchEditorMutation(() => restoreFilesUnbatched(rootEl, snapshot));
}

/** @param {Element} rootEl @param {*} snapshot */
function restoreFilesUnbatched(rootEl, snapshot) {
    snapshot.forEach((/** @type {HeldFileState} */ held) => {
        const file = fileById(held.fileId);
        if (!file) {
            return;
        }
        const byIdentity = new Map(file.tracks.map((track) => [track.identity, track]));
        held.tracks.forEach((state) => {
            const track = byIdentity.get(state.uid || state.streamOrder || "");
            if (!track) {
                return;
            }
            track.titlePolicy = state.policy || "leave";
            track.titleFormat = state.format || "";
            track.keep = state.keep;
            track.language = state.language;
            track.title = state.title;
            FLAG_FIELDS.forEach((field) => {
                const decision = state.flags?.[field]?.decision;
                track.flags[field].decision = decision === "on" || decision === "off" ? decision : "leave";
            });
        });
        orderTracks(file, held.tracks.map((state) => state.uid || state.streamOrder || ""));
        reorderDrawnRows(file);
    });

    const editorState = snapshot?.editorState;
    if (editorState && typeof editorState === "object") {
        restoreManualState(editorState.manual);
        // The picker lists an unsaved preset while its draft is held, so the drafts come first.
        restoreDrafts(editorState.drafts);
        getCombobox("et-preset-combo")?.setValue(Array.isArray(editorState.presetIds) ? editorState.presetIds : [], true);
        const preview = document.getElementById("edit-tracks-preview");
        if (preview instanceof HTMLElement) {
            preview.innerHTML = String(editorState.previewHtml || "");
        }
        if (rootEl instanceof HTMLElement) {
            [["previewReady", editorState.previewReady], ["previewDirty", editorState.previewDirty], ["previewCovered", editorState.previewCovered]]
                .forEach(([key, value]) => {
                    if (typeof value === "string") {
                        rootEl.dataset[key] = value;
                    } else {
                        delete rootEl.dataset[key];
                    }
                });
        }
        const previewState = document.getElementById("et-preview-state");
        if (previewState) {
            previewState.textContent = String(editorState.previewStateText || "");
        }
    }
    document.dispatchEvent(new CustomEvent("edit-tracks:state-restored"));
}

/**
 * Renames a preset in every step, or takes it out of them with "" as the new id. A step from
 * before a preset's first save names it by a key, and one from before its deletion by an id no
 * preview or launch can read.
 *
 * @param {string} id @param {string} nextId
 */
function renamePresetInHistory(id, nextId) {
    [...undoStack, baseline, armedSnapshot].forEach((snapshot) => {
        const state = snapshot?.editorState;
        if (!state) {
            return;
        }
        state.presetIds = state.presetIds.map((/** @type {string} */ held) => (held === id ? nextId : held)).filter((/** @type {string} */ held) => held !== "");
        state.drafts = new Map([...state.drafts].map(([key, recipe]) => [key === id ? nextId : key, recipe]).filter(([key]) => key !== ""));
    });
}

function updateUndoButton() {
    const button = document.getElementById("et-undo");
    if (button instanceof HTMLButtonElement) {
        button.disabled = undoStack.length === 0;
    }
    document.dispatchEvent(new CustomEvent(UNDO_CHANGED));
}

/**
 * The step Undo takes back next, or null when there is none. A caller that offers to undo
 * its own change compares it with the step it took, so it never undoes a later one.
 *
 * @returns {*|null}
 */
function latestEditTracksUndo() {
    return undoStack.length > 0 ? undoStack[undoStack.length - 1] : null;
}

/** @param {Element|null} rootEl @param {boolean} coalesce @param {string[]|null} presetIdsOverride */
function beginEditTracksGesture(rootEl, coalesce, presetIdsOverride = null) {
    if (!rootEl || (coalesce && burstActive)) {
        return;
    }
    undoStack.push(snapshotFiles(rootEl, presetIdsOverride));
    if (undoStack.length > UNDO_LIMIT) {
        undoStack.shift();
    }
    burstActive = Boolean(coalesce);
    updateUndoButton();
}

/**
 * Takes a snapshot before a change, without putting it on the stack.
 *
 * A bulk apply or a preset knows it is about to change something, so it calls
 * beginEditTracksGesture() outright. A hand edit does not: by the time the change lands the
 * value has moved, and the gesture before it, which is a pointerdown, a keypress or a drag,
 * may change nothing at all. The editor therefore arms a step on the gesture and commits it
 * once a change lands, so a click that moves nothing leaves no dead Undo step.
 *
 * @param {Element|null} rootEl
 */
function armEditTracksGesture(rootEl) {
    armedSnapshot = rootEl ? snapshotFiles(rootEl) : null;
    armedRoot = rootEl;
}

/**
 * Puts the armed step on the stack. Nothing happens where the gesture was never armed, or was
 * armed against a different editor. `coalesce` folds a burst, which is typing across a field,
 * into the one step that burst opened.
 *
 * @param {Element|null} rootEl @param {boolean} coalesce
 */
function commitEditTracksGesture(rootEl, coalesce) {
    const snapshot = armedSnapshot;
    const root = armedRoot;
    armedSnapshot = null;
    armedRoot = null;
    if (!snapshot || root !== rootEl || (coalesce && burstActive)) {
        return;
    }
    undoStack.push(snapshot);
    if (undoStack.length > UNDO_LIMIT) {
        undoStack.shift();
    }
    burstActive = Boolean(coalesce);
    updateUndoButton();
}

/** Whether a coalescing burst is still open. A caller arms again outside one alone. */
function editTracksBurstActive() {
    return burstActive;
}

/** @param {Element|null} rootEl @param {string[]|null} presetIdsOverride */
function captureEditTracksUndo(rootEl, presetIdsOverride = null) {
    burstActive = false;
    beginEditTracksGesture(rootEl, false, presetIdsOverride);
}

function endEditTracksGesture() {
    burstActive = false;
}

/** Drops an armed step that never became a change. */
function disarmEditTracksGesture() {
    armedSnapshot = null;
    armedRoot = null;
}

/** @param {Element} rootEl */
function initializeEditTracksBaseline(rootEl) {
    if (rootEl === baselineRoot) {
        return false;
    }
    clearManualState();
    clearPresetBase();
    restoreDrafts(undefined);
    baselineRoot = rootEl;
    baseline = snapshotFiles(rootEl);
    undoStack.length = 0;
    burstActive = false;
    disarmEditTracksGesture();
    updateUndoButton();
    return true;
}

/** @param {Element} rootEl */
function restoreEditTracksUndo(rootEl) {
    const snapshot = undoStack.pop();
    if (!snapshot) {
        return false;
    }
    restoreFiles(rootEl, snapshot);
    endEditTracksGesture();
    disarmEditTracksGesture();
    updateUndoButton();
    return true;
}

/** @param {Element} rootEl */
function resetEditTracksBaseline(rootEl) {
    if (!baseline) {
        return false;
    }
    restoreFiles(rootEl, baseline);
    undoStack.length = 0;
    endEditTracksGesture();
    disarmEditTracksGesture();
    updateUndoButton();
    return true;
}

/** Takes back the latest step, as the footer's Undo does. */
function undoEditTracks() {
    const root = document.getElementById("edit-tracks-root");
    if (root) {
        restoreEditTracksUndo(root);
    }
}

/**
 * Returns the editor to how it opened, as the footer's Reset does. The presets, the preview
 * they painted and the selection go with it.
 */
function resetEditTracks() {
    const root = document.getElementById("edit-tracks-root");
    if (!(root instanceof HTMLElement)) {
        return;
    }
    batchEditorMutation(() => {
        if (!resetEditTracksBaseline(root)) {
            return;
        }
        getCombobox("et-preset-combo")?.setValue([], true);
        const preview = document.getElementById("edit-tracks-preview");
        if (preview instanceof HTMLElement) {
            preview.innerHTML = "";
        }
        delete root.dataset.previewReady;
        delete root.dataset.previewCovered;
        root.dataset.previewDirty = "0";
        clearTrackSelection();
        document.dispatchEvent(new CustomEvent("edit-tracks:state-restored"));
    });
}

/** Resets the editor, and first names the hidden files whose edits by hand it drops. */
async function askAndReset() {
    const hiddenEdits = document.getElementById("edit-tracks-root") ? hiddenHandEditsText() : "";
    if (hiddenEdits === "" || await confirmDialog({
        title: "Reset hidden files too?",
        message: `${hiddenEdits} Reset drops them with the edits you can see.`,
        variant: "warning",
        okLabel: "Reset",
    })) {
        resetEditTracks();
    }
}

function installEditTracksHistory() {
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("#et-undo")) {
            undoEditTracks();
        } else if (target?.closest("#et-reset")) {
            void askAndReset();
        }
    });
}

installEditTracksHistory();

export {
    UNDO_CHANGED,
    armEditTracksGesture,
    beginEditTracksGesture,
    captureEditTracksUndo,
    commitEditTracksGesture,
    disarmEditTracksGesture,
    editTracksBurstActive,
    endEditTracksGesture,
    initializeEditTracksBaseline,
    latestEditTracksUndo,
    renamePresetInHistory,
    resetEditTracks,
    resetEditTracksBaseline,
    restoreEditTracksUndo,
    restoreFiles,
    snapshotFiles,
    undoEditTracks,
};
