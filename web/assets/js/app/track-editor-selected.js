/**
 * The tracks selected in the Edit Tracks dialog.
 *
 * It holds the one selection, describes the tracks of the shown files for the model in
 * track-editor-selection.js, and mirrors the selection onto the drawn rows' select boxes, each
 * drawn file heading, the column header, and the tally. The selection names tracks by their
 * records' row ids, so a check mark on a file that is not drawn is kept and acted on. Every change
 * dispatches `edit-tracks:selection-changed`.
 */
import {countText} from "app/count-formatter";
import {syncOrDefer} from "app/track-editor-batch";
import {FIELD_CHANGED, flagState, modelFiles, shownSupportedFiles, trackByRowId, trackOfElement, fileOfElement} from "app/track-editor-model";
import {
    FLAG_ORDER,
    emptySelection,
    numberTracks,
    pick,
    refresh,
    toggleByHand,
    checkMany,
} from "app/track-editor-selection";
import {readField, settleReachesTrackList} from "app/track-editor-state";
import {drawnFileElement, drawnRow, onFileDrawn} from "app/track-editor-view";

/** @typedef {import("app/track-editor-selection").Selection} Selection */
/** @typedef {import("app/track-editor-selection").TrackRow} TrackRow */
/** @typedef {import("app/track-editor-model").TrackRecord} TrackRecord */
/** @typedef {import("app/track-editor-model").FileRecord} FileRecord */

const SELECTION_CHANGED = "edit-tracks:selection-changed";

/** @type {Selection} */
let selection = emptySelection();

/** The shown tracks, described and numbered at the last sync. @type {TrackRow[]} */
let shownRows = [];

/** The row a Shift range starts from: the last one checked by hand. */
let rangeAnchor = "";

/** The dialog the selection belongs to, so a fresh dialog starts empty. @type {Element|null} */
let selectionModal = null;

function root() {
    return document.getElementById("edit-tracks-root");
}

/**
 * One track as the selection model reads it. Codec is the Codec column's text, so a chip reads
 * as the column does.
 *
 * @param {TrackRecord} track
 * @returns {Omit<TrackRow, "place">}
 */
function describeTrack(track) {
    /** @type {Record<string, "on"|"off"|"unknown">} */
    const flags = {};
    FLAG_ORDER.forEach((field) => {
        flags[field] = flagState(track, field);
    });
    return {
        fileId: track.fileId,
        rowId: track.rowId,
        type: track.type,
        language: readField(track, "language"),
        codec: track.codec.trim(),
        channels: track.tokens.channels,
        title: readField(track, "title"),
        flags,
        removed: !track.keep,
    };
}

/** Describes every track of the shown supported files, in display order. */
function describeShownRows() {
    shownRows = numberTracks(shownSupportedFiles().flatMap((file) => file.tracks.map(describeTrack)));
    return shownRows;
}

/** @returns {Selection} */
function trackSelection() {
    return selection;
}

/** @returns {TrackRow[]} the shown tracks as of the last sync */
function shownTrackRows() {
    return shownRows;
}

/** The record of a described track. @param {string} id @returns {TrackRecord|null} */
function trackOfRow(id) {
    return trackByRowId(id);
}

/**
 * A track as the model reads it, described afresh with the other shown tracks, or null
 * outside the shown supported files.
 *
 * @param {TrackRecord} track
 * @returns {TrackRow|null}
 */
function describedTrackRow(track) {
    return describeShownRows().find((entry) => entry.rowId === track.rowId) || null;
}

/**
 * The selected tracks in display order. A track marked for removal is left out unless
 * `includeUnkept` is set, because only Remove and Restore act on it.
 *
 * @param {{includeUnkept?: boolean}} [options]
 * @returns {TrackRecord[]}
 */
function selectedTrackRows(options = {}) {
    return shownRows
        .filter((row) => selection.ids.has(row.rowId))
        .map((row) => trackByRowId(row.rowId))
        .filter((track) => track !== null && (options.includeUnkept || track.keep));
}

/** @param {HTMLInputElement|null} box @param {number} checked @param {number} total */
function mirrorGroupBox(box, checked, total) {
    if (!(box instanceof HTMLInputElement)) {
        return;
    }
    box.checked = total > 0 && checked === total;
    box.indeterminate = checked > 0 && checked < total;
}

/**
 * Mirrors the selection onto a drawn file: its rows' boxes, its heading box, and its count.
 *
 * @param {FileRecord} file @param {HTMLElement} el
 */
function mirrorFile(file, el) {
    let checked = 0;
    file.tracks.forEach((track) => {
        const selected = selection.ids.has(track.rowId);
        checked += selected ? 1 : 0;
        const row = drawnRow(track);
        if (row) {
            row.classList.toggle("is-selected", selected);
            const box = row.querySelector(".et-select-check");
            if (box instanceof HTMLInputElement) {
                box.checked = selected;
            }
        }
    });
    mirrorGroupBox(el.querySelector("[data-select-file]"), checked, file.tracks.length);
    const label = el.querySelector(".et-file-selected");
    if (label instanceof HTMLElement) {
        label.textContent = checked + " selected";
        label.hidden = checked === 0;
    }
}

/** Mirrors the selection onto the drawn rows, the file headings, the column header and the tally. */
function mirrorSelection() {
    const r = root();
    if (!r) {
        return;
    }
    let shownTotal = 0;
    let shownChecked = 0;
    modelFiles().forEach((file) => {
        if (!file.supported) {
            return;
        }
        const el = drawnFileElement(file);
        if (el) {
            mirrorFile(file, el);
        }
        if (!file.hidden) {
            shownTotal += file.tracks.length;
            shownChecked += file.tracks.filter((track) => selection.ids.has(track.rowId)).length;
        }
    });
    mirrorGroupBox(r.querySelector("[data-select-all]"), shownChecked, shownTotal);

    const files = new Set(shownRows.filter((row) => selection.ids.has(row.rowId)).map((row) => row.fileId));
    const tally = document.getElementById("et-selector-tally");
    if (tally instanceof HTMLElement) {
        if (selection.ids.size > 0) {
            tally.textContent = countText(selection.ids.size, "track", "tracks") + " in " + countText(files.size, "file", "files");
        } else {
            tally.textContent = selection.query !== null ? "No track matches these chips" : "No tracks selected";
        }
        tally.classList.toggle("is-active", selection.ids.size > 0);
    }
    const clear = document.getElementById("et-selector-clear");
    if (clear instanceof HTMLElement) {
        clear.hidden = selection.ids.size === 0 && selection.query === null;
    }
    // One callout at a time: the by-hand guide replaces the standing hint while it shows.
    const guide = document.getElementById("et-selector-guide");
    if (guide instanceof HTMLElement) {
        guide.hidden = !selection.byHand;
    }
    const hint = document.getElementById("et-selector-hint");
    if (hint instanceof HTMLElement) {
        hint.hidden = selection.byHand;
    }
}

/**
 * Replaces the selection, mirrors it and announces it. A selection equal to the current one
 * still mirrors, because the rows may have changed under it.
 *
 * @param {Selection} next
 */
function applySelection(next) {
    selection = next;
    mirrorSelection();
    document.dispatchEvent(new CustomEvent(SELECTION_CHANGED, {detail: {selection}}));
}

/** Empties the selection. */
function clearTrackSelection() {
    rangeAnchor = "";
    describeShownRows();
    applySelection(emptySelection());
}

/** Describes the tracks again after an edit, and drops the query once it no longer describes the ids. */
function refreshTrackSelection() {
    applySelection(refresh(selection, describeShownRows()));
}

/** Follows the file search: a query selects again among the shown files, and check marks drop hidden ones. */
function refilterTrackSelection() {
    const rows = describeShownRows();
    applySelection(selection.query !== null ? pick(rows, selection.query) : refresh(selection, rows));
}

/**
 * Applies a click on a select box. A row box checks one track, or with Shift every track from
 * the last checked one. A file box checks its file and the header box every shown track.
 *
 * @param {HTMLInputElement} box
 * @param {boolean} shift
 */
function handleSelectBox(box, shift) {
    const rows = describeShownRows();
    if (box.hasAttribute("data-select-all")) {
        rangeAnchor = "";
        applySelection(checkMany(selection, rows.map((row) => row.rowId), box.checked));
        return;
    }
    if (box.hasAttribute("data-select-file")) {
        const fileId = fileOfElement(box)?.id || "";
        rangeAnchor = "";
        applySelection(checkMany(selection, rows.filter((row) => row.fileId === fileId).map((row) => row.rowId), box.checked));
        return;
    }
    const track = trackOfElement(box);
    if (!track) {
        return;
    }
    const id = track.rowId;
    const anchorIndex = rows.findIndex((entry) => entry.rowId === rangeAnchor);
    const index = rows.findIndex((entry) => entry.rowId === id);
    if (shift && anchorIndex >= 0 && index >= 0) {
        const [from, to] = anchorIndex < index ? [anchorIndex, index] : [index, anchorIndex];
        applySelection(checkMany(selection, rows.slice(from, to + 1).map((entry) => entry.rowId), box.checked));
    } else {
        applySelection(selection.ids.has(id) === box.checked ? selection : toggleByHand(selection, id));
    }
    rangeAnchor = id;
}

/** Starts a fresh dialog with nothing selected. */
function initForCurrentModal() {
    const modal = document.querySelector(".modal-content.et-modal");
    if (!(modal instanceof HTMLElement)) {
        selectionModal = null;
        return;
    }
    if (modal === selectionModal) {
        refreshTrackSelection();
        return;
    }
    selectionModal = modal;
    rangeAnchor = "";
    selection = emptySelection();
    describeShownRows();
    applySelection(selection);
}

function installSelectedTracks() {
    document.addEventListener("click", (event) => {
        const box = event.target instanceof Element ? event.target.closest(".et-select-check") : null;
        if (box instanceof HTMLInputElement && root()?.contains(box)) {
            handleSelectBox(box, event.shiftKey);
        }
    });
    // An edit can change what a query matches. A sweep driven from code collapses to one
    // refresh at the end of its batch.
    document.addEventListener(FIELD_CHANGED, () => syncOrDefer("selected:refresh", refreshTrackSelection));
    document.addEventListener("edit-tracks:order-changed", () => syncOrDefer("selected:refresh", refreshTrackSelection));
    document.addEventListener("edit-tracks:state-restored", () => syncOrDefer("selected:refresh", refreshTrackSelection));
    document.addEventListener("edit-tracks:files-filtered", refilterTrackSelection);
    document.addEventListener("htmx:afterSwap", (event) => {
        if (settleReachesTrackList(event)) {
            initForCurrentModal();
        }
    });
    // A file drawn as the list scrolls shows the check marks it holds.
    onFileDrawn((file, el) => {
        if (file.supported) {
            mirrorFile(file, el);
        }
    });
}

installSelectedTracks();

export {
    SELECTION_CHANGED,
    applySelection,
    clearTrackSelection,
    describedTrackRow,
    refreshTrackSelection,
    selectedTrackRows,
    shownTrackRows,
    trackOfRow,
    trackSelection,
};
