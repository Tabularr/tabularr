import {countText} from "app/count-formatter";

/**
 * How every selection readout words its count: the selection band, the mixed selection's menu
 * heading, and the task picker's subtitle.
 *
 * A selected folder's files are counted by the server, which app/selection-summary asks, so a
 * readout says that Tabularr is counting until that answer arrives.
 */

/**
 * What a selection readout says while a selected folder waits for the server's count, because
 * until then only the files selected by themselves are known, not the files the folder holds.
 */
const SELECTION_COUNTING_TEXT = "Counting the selected files…";

/**
 * What a selection readout says when the server's count of a selected folder's files failed. It
 * is as short as the text it replaces, so a menu heading shows it whole.
 */
const SELECTION_COUNT_FAILED_TEXT = "Counting the selected files failed.";

/**
 * The count of a selection as every readout words it, such as "6 files selected across 1 folder"
 * or "2 files selected".
 *
 * @param {number} files
 * @param {number} folders
 * @returns {string}
 */
function selectionCountText(files, folders) {
    return folders > 0
        ? `${countText(files, "file", "files")} selected across ${countText(folders, "folder", "folders")}`
        : countText(files, "file selected", "files selected");
}

/**
 * Whether a readout of this snapshot has to wait for the server's count, which is while a
 * selected folder has not been counted yet and the count has not failed.
 *
 * @param {{folders: number, accurate: boolean, failed?: boolean}} snapshot
 * @returns {boolean}
 */
function isSelectionCounting(snapshot) {
    return snapshot.folders > 0 && !snapshot.accurate && snapshot.failed !== true;
}

/**
 * What a readout of this snapshot says: that Tabularr is counting, that counting the files a
 * selected folder holds failed, or the count itself.
 *
 * @param {{files: number, folders: number, accurate: boolean, failed?: boolean}} snapshot
 * @returns {string}
 */
function selectionReadoutText(snapshot) {
    if (isSelectionCounting(snapshot)) {
        return SELECTION_COUNTING_TEXT;
    }
    if (snapshot.folders > 0 && !snapshot.accurate) {
        return SELECTION_COUNT_FAILED_TEXT;
    }
    return selectionCountText(snapshot.files, snapshot.folders);
}

export {SELECTION_COUNTING_TEXT, SELECTION_COUNT_FAILED_TEXT, isSelectionCounting, selectionCountText, selectionReadoutText};
