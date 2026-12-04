// @ts-check
/**
 * Brings Edit Tracks back after a reload of the tab, with its unsaved edits.
 *
 * Leaving the page keeps the open dialog in session storage: the hand edits, the presets and
 * their drafts, the selection, the filters, the footer's checkboxes, the scroll position, and the
 * Tracks Preset Builder opened from it. A reload opens the dialog on the same files and puts
 * them back. Cancel, Apply and closing the tab leave nothing to bring back, because the
 * dialog is gone by then. Another page never brings it back, so an edit does not return out of
 * its place. The Undo steps are not kept.
 */
import {openEditTracksDialog} from "app/context-menus";
import {countText} from "app/count-formatter";
import {toast} from "app/toast";
import {restoreDrafts, snapshotDrafts} from "app/track-editor-drafts";
import {filterTrackFiles} from "app/track-editor-filter";
import {restoreFiles, snapshotFiles} from "app/track-editor-history";
import {fileById, modelFiles, trackByRowId} from "app/track-editor-model";
import {selectedPresetIds} from "app/track-editor-presets";
import {applySelection, refreshTrackSelection, shownTrackRows, trackSelection} from "app/track-editor-selected";
import {snapshotManualState} from "app/track-editor-state";
import {scrollToFile, topFile} from "app/track-editor-view";
import {heldTrackPresetBuilder, reopenTrackPresetBuilder} from "app/track-preset-builder";

const STORAGE_KEY = "edit_tracks.reload";

/**
 * One file's tracks as `snapshotFiles()` reads them.
 * @typedef {{id: string, tracks: Array<{uid: string|null, streamOrder: string}>}} HeldFile
 */

/**
 * The selected tracks by file and track, and the chips that picked them.
 * @typedef {{tracks: Array<[string, string]>, query: Record<string, string|Array<string|number>>|null, byHand: boolean}} HeldSelection
 */

/**
 * @typedef {{path: string, fileIds: string[], files: HeldFile[], presetIds: string[], drafts: Array<[string, import("app/track-editor-drafts").Draft]>,
 *     manual: {overrides: Array<[string, object]>, orders: Array<[string, string[]]>}, selection: HeldSelection, search: string, supportedOnly: boolean,
 *     footer: Array<[string, boolean]>, scroll: {id: string, offset: number}|null, builder: any}} HeldEditTracks
 */

/** Whether a kept dialog has not been put back yet, so a second reload keeps it. */
let waiting = false;

function root() {
    const el = document.getElementById("edit-tracks-root");
    return el instanceof HTMLElement ? el : null;
}

/** What names a track within its file. @param {{identity: string}|undefined} track @returns {string} */
function trackKey(track) {
    return track?.identity || "";
}

/** Whether a track holds an edit or a title format. @param {import("app/track-editor-model").TrackRecord} track */
function editedTrack(track) {
    return track.view.modifiedFields.length > 0 || track.titleFormat !== "";
}

/** The footer's checkboxes. @returns {HTMLInputElement[]} */
function footerBoxes() {
    return Array.from(document.querySelectorAll('.et-modal .modal-footer input[type="checkbox"]'))
        .filter((box) => box instanceof HTMLInputElement);
}

/** What names a footer checkbox. @param {HTMLInputElement} box */
function boxKey(box) {
    return box.id || box.name;
}

/** @param {string} id @returns {HTMLInputElement|null} */
function inputById(id) {
    const input = document.getElementById(id);
    return input instanceof HTMLInputElement ? input : null;
}

/** The file at the top of the list and how far it is scrolled. */
function scrollAnchor() {
    return topFile();
}

/**
 * The open dialog as a reload needs it, or null when it holds nothing to lose.
 *
 * @returns {HeldEditTracks|null}
 */
export function heldEditTracks() {
    const el = root();
    if (!el) {
        return null;
    }
    const selection = trackSelection();
    const builder = heldTrackPresetBuilder();
    const edited = modelFiles().some((file) => file.tracks.some(editedTrack));
    if (!edited && selection.ids.size === 0 && selectedPresetIds().length === 0 && !builder) {
        return null;
    }
    const snapshot = snapshotFiles(el);
    const manual = snapshotManualState();
    return {
        path: location.pathname,
        fileIds: modelFiles().map((file) => file.id),
        files: snapshot
            .filter((/** @type {*} */ {fileId}) => fileById(fileId)?.tracks.some(editedTrack))
            .map((/** @type {*} */ {fileId, tracks}) => ({id: fileId, tracks})),
        presetIds: snapshot.editorState.presetIds,
        drafts: [...snapshotDrafts()],
        manual: {overrides: [...manual.overrides], orders: [...manual.orders]},
        selection: {
            tracks: shownTrackRows().filter((row) => selection.ids.has(row.rowId)).map((row) => [row.fileId, trackKey(trackByRowId(row.rowId))]),
            query: selection.query && Object.fromEntries(Object.entries(selection.query).map(([key, value]) => [key, value instanceof Set ? [...value] : value])),
            byHand: selection.byHand,
        },
        search: inputById("et-file-search")?.value || "",
        supportedOnly: inputById("et-supported-only")?.checked === true,
        footer: footerBoxes().filter((box) => boxKey(box) !== "").map((box) => [boxKey(box), box.checked]),
        scroll: scrollAnchor(),
        builder,
    };
}

/** Keeps the open dialog for the reload that may follow, or forgets an earlier one. */
export function keepEditTracks() {
    if (waiting) {
        return;
    }
    try {
        const held = heldEditTracks();
        if (held) {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify(held));
        } else {
            sessionStorage.removeItem(STORAGE_KEY);
        }
    } catch {
        // A browser that refuses storage, or one with no room, reloads to a closed dialog.
    }
}

function forgetEditTracks() {
    waiting = false;
    try {
        sessionStorage.removeItem(STORAGE_KEY);
    } catch {
        // Nothing was kept.
    }
}

/** The kept dialog, when this page load is a reload of the page it was open on. @returns {HeldEditTracks|null} */
function keptEditTracks() {
    try {
        const [navigation] = performance.getEntriesByType("navigation");
        const held = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || "null");
        return held && /** @type {PerformanceNavigationTiming|undefined} */ (navigation)?.type === "reload" && held.path === location.pathname && Array.isArray(held.fileIds) ? held : null;
    } catch {
        return null;
    }
}

/** Whether a file still holds the tracks its kept edits belong to. @param {import("app/track-editor-model").FileRecord} file @param {HeldFile["tracks"]} tracks */
function sameTracks(file, tracks) {
    const now = file.tracks.map(trackKey).sort();
    const kept = tracks.map((track) => track.uid || track.streamOrder || "").sort();
    return JSON.stringify(now) === JSON.stringify(kept);
}

/**
 * Puts the kept edits into the dialog that has just opened.
 *
 * @param {HeldEditTracks} held
 * @returns {Promise<void>}
 */
export async function restoreEditTracks(held) {
    const el = root();
    if (!el) {
        return;
    }
    /** @param {string} id */
    const fileOf = (id) => {
        const file = fileById(String(id));
        return file?.supported ? file : null;
    };
    const found = held.files.map(({id, tracks}) => ({fileId: String(id), file: fileOf(id), tracks}));
    const files = found.filter(({file, tracks}) => file && sameTracks(file, tracks));
    const dropped = new Set(found.filter((file) => !files.includes(file)).map(({fileId}) => fileId));
    /** @param {[string, unknown]} entry */
    const kept = ([key]) => !dropped.has(key.split(":")[0]);
    Object.defineProperty(files, "editorState", {enumerable: false, value: {
        presetIds: held.presetIds,
        drafts: new Map(held.drafts),
        manual: {overrides: new Map(held.manual.overrides.filter(kept)), orders: new Map(held.manual.orders.filter(kept))},
        previewHtml: "",
    }});
    restoreDrafts(new Map(held.drafts));
    restoreFiles(el, files);
    const search = inputById("et-file-search");
    const supportedOnly = inputById("et-supported-only");
    if (search && supportedOnly && (held.search || held.supportedOnly)) {
        search.value = held.search;
        supportedOnly.checked = held.supportedOnly;
        filterTrackFiles();
    }
    const boxes = footerBoxes();
    held.footer.forEach(([key, checked]) => {
        const box = boxes.find((entry) => boxKey(entry) === key);
        if (box && box.checked !== checked && !box.disabled) {
            box.click();
        }
    });
    restoreSelection(held.selection);
    const anchor = held.scroll ? fileById(held.scroll.id) : null;
    if (held.scroll && anchor) {
        scrollToFile(anchor, held.scroll.offset);
    }
    if (held.builder) {
        await reopenTrackPresetBuilder(held.builder);
    }
    if (dropped.size > 0) {
        toast.warning(`Edit Tracks is open again. ${countText(dropped.size, "file", "files")} changed meanwhile, so the edits to ${dropped.size === 1 ? "it" : "them"} could not come back.`);
    } else {
        toast.success("Edit Tracks is open again with your unsaved edits.");
    }
}

/** Checks the kept tracks again, with the chips that picked them. @param {HeldSelection} selection */
function restoreSelection(selection) {
    refreshTrackSelection();
    const wanted = new Set(selection.tracks.map(([file, track]) => `${file}:${track}`));
    const ids = new Set(shownTrackRows()
        .filter((row) => wanted.has(`${row.fileId}:${trackKey(trackByRowId(row.rowId))}`))
        .map((row) => row.rowId));
    const query = /** @type {import("app/track-editor-selection").Query|null} */ (/** @type {unknown} */ (selection.query
        && Object.fromEntries(Object.entries(selection.query).map(([key, value]) => [key, Array.isArray(value) ? new Set(value) : value]))));
    applySelection({ids, query, byHand: selection.byHand && ids.size > 0});
    refreshTrackSelection();
}

/** Opens the kept dialog again, and forgets it once it is back. */
function bringBackEditTracks() {
    const held = keptEditTracks();
    if (!held) {
        forgetEditTracks();
        return;
    }
    waiting = true;
    const onSettle = () => {
        if (!root()) {
            return;
        }
        document.removeEventListener("htmx:afterSettle", onSettle);
        // The dialog takes its own starting state a moment after it settles.
        setTimeout(() => setTimeout(() => {
            void restoreEditTracks(held).finally(forgetEditTracks);
        }, 0), 0);
    };
    document.addEventListener("htmx:afterSettle", onSettle);
    openEditTracksDialog(held.fileIds);
}

/** Connects the module to the page. */
export function installEditTracksReload() {
    addEventListener("pagehide", keepEditTracks);
    addEventListener("pageshow", (event) => {
        // A page the browser kept whole still shows the dialog.
        if (event.persisted) {
            forgetEditTracks();
        }
    });
    bringBackEditTracks();
}
