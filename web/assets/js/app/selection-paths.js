/**
 * The media table's selection as file and folder paths, for a copy or a drag out of the app.
 *
 * It reads the selection model, because the grid holds a few blocks of rows, a fraction of a
 * large selection. The model holds every selected id, and a path for each id whose row the
 * grid held while it was checked. An id added by select all or a Shift range whose rows never
 * arrived has no path here, and `selectionEntries()` returns it separately so the caller
 * decides how to resolve it.
 *
 * Paths stay in server form. The caller converts them for the client OS.
 */

import {countText} from "app/count-formatter";
import {appState} from "app/state";
import {getSelectionPayload, isPathWithin, normalizePath} from "app/selection-model";

/**
 * Most paths one copy or drag carries.
 *
 * Mirrors `SettingsRegistry::SELECTION_PATHS_MAX`, which the server enforces on the lookup.
 * `MirroredConstantsTest` fails the build when the two differ.
 */
export const SELECTION_PATHS_MAX = 10000;

/**
 * A selected file or folder. `path` is server form, and `id` is null for a folder.
 *
 * @typedef {{path: string, id: number|null}} SelectionEntry
 */

/**
 * Returns the selection as entries, plus the selected ids with no known path.
 *
 * Entries are folded by `rootsAmong()`, so a folder and the files inside it are one entry.
 * `allMatching` mirrors `appState.selectAllMatching`, where the ids came from the server's
 * filter query and most of them never rendered.
 *
 * @returns {{entries: SelectionEntry[], unknownIds: number[], allMatching: boolean}}
 */
export function selectionEntries() {
    const {files, folders} = getSelectionPayload();

    /** @type {SelectionEntry[]} */
    const entries = folders.map((path) => ({path, id: null}));
    /** @type {number[]} */
    const unknownIds = [];

    for (const id of files) {
        const path = appState.selectedFileIdToPath.get(id);
        if (path) {
            entries.push({path, id});
        } else {
            unknownIds.push(id);
        }
    }

    const allMatching = appState.selectAllMatching === true;
    if (allMatching) {
        // A row inserted after select all fetched its ids is selected by the flag alone.
        // `applyModelToDom()` records its path when it renders the row checked.
        for (const [id, path] of appState.selectedFileIdToPath) {
            if (!appState.selectedRowIds.has(id)) {
                entries.push({path, id});
            }
        }
    }

    return {entries: rootsAmong(entries), unknownIds, allMatching};
}

/**
 * Returns the entries that are not inside a folder entry of the same set, without duplicates.
 *
 * Selecting a folder also checks its loaded files, and the OS drag and clipboard formats
 * carry a directory as one item that brings its whole tree. Listing the files beside it
 * hands the target the folder and loose copies of everything in it. A nested folder folds
 * the same way.
 *
 * @param {SelectionEntry[]} entries
 * @returns {SelectionEntry[]}
 */
export function rootsAmong(entries) {
    const folders = entries
        .filter((entry) => entry.id === null)
        .map((entry) => comparablePath(entry.path))
        .filter((path) => path !== "");

    /** @type {Set<string>} */
    const seen = new Set();

    return entries.filter((entry) => {
        const own = comparablePath(entry.path);
        if (own === "" || seen.has(own)) {
            return false;
        }

        // `folder !== own` keeps a folder from folding itself away.
        if (folders.some((folder) => folder !== own && isPathWithin(own, folder))) {
            return false;
        }

        seen.add(own);

        return true;
    });
}

/**
 * Returns a path in the one spelling the containment test reads.
 *
 * Separators fold to `/`, because `isPathWithin` builds its prefix with `/` and a stored
 * path may still carry `\`. Case is not folded, because the paths compared come from one
 * server and are spelled alike.
 *
 * @param {string} raw
 * @returns {string}
 */
export function comparablePath(raw) {
    return normalizePath(String(raw || "").replace(/\\/g, "/"));
}

/**
 * Returns a count with its noun, as "1 file" or "2,404 files".
 *
 * @param {number} count
 * @returns {string}
 */
export function fileCount(count) {
    return countText(count, "file", "files");
}
