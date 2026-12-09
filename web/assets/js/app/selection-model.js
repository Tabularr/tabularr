import {appState} from "app/state";

/**
 * The one source for the Media Table's selection, in the flat, folder and tree views.
 *
 * The selection lives in appState alone, as selectedRowIds, selectedFolderPaths,
 * selectedFileIdToPath and selectAllMatching. The canvas grid registers itself as the
 * selection view, through which the model reads the rows the grid holds and has the grid draw
 * the selection again. applyModelToDom() derives the grid's check marks and the header checkbox from
 * the model and never reads them back as truth, so a selection survives the grid dropping a
 * block, a tree folder's listing and a row added or removed over Mercure.
 *
 * A folder is selected as a unit, by its path rather than by its expanded file ids, so it
 * stays right while its files are not all held and after a library scan changes them. It stands
 * for the whole folder only while the table shows every file it holds. While a filter, a search,
 * or a run's results hide some of them, app/folder-coverage asks the server as the folder is
 * checked and puts the files of it the table shows in its place, so the folder reads as partly
 * checked and every action on the selection takes those files.
 */

/**
 * A row a selection view holds.
 *
 * @typedef {object} SelectionRow
 * @property {"file" | "folder"} kind
 * @property {number | string} id the file id, or the folder path
 * @property {string} path the file's path, or the folder path
 * @property {boolean} [filterMatch] whether a file matches the filter, in an Also Show mode
 */

/**
 * The table the selection is drawn in, which is the canvas grid.
 *
 * @typedef {object} SelectionView
 * @property {() => Iterable<SelectionRow>} fileRows the file rows it holds
 * @property {() => string[]} [heldFolderPaths] the paths of the folder rows it holds
 * @property {() => SelectionRow[] | null} allRows every row in order, or null while it does
 *   not hold them all
 * @property {() => number} totalRows how many rows the table has
 * @property {() => void} applied draws the model again
 */

/** @type {SelectionView | null} */
let selectionView = null;

/**
 * What hears of each folder checked as a unit, which app/folder-coverage sets, or null.
 *
 * @type {((paths: string[]) => void) | null}
 */
let folderCheckedListener = null;

/**
 * Sets what hears of each folder checked as a unit, or clears it with null.
 *
 * @param {((paths: string[]) => void) | null} listener
 */
export function setFolderCheckedListener(listener) {
    folderCheckedListener = listener;
}

/**
 * Registers the selection view, or clears it. A clear that names a view clears only that
 * view, so a grid that goes after its successor came leaves it alone.
 *
 * @param {SelectionView | null} view
 * @param {SelectionView} [only]
 */
export function setSelectionView(view, only) {
    if (view === null && only !== undefined && selectionView !== only) {
        return;
    }
    selectionView = view;
}

/** The registered selection view, or null. @returns {SelectionView | null} */
export function getSelectionView() {
    return selectionView;
}

/**
 * @param {string | null | undefined} p
 * @returns {string}
 */
function normalizePath(p) {
    return String(p || "").trim().replace(/[\\/]+$/, "");
}

/**
 * Returns a local count, which gates the checks for whether anything is selected, such as
 * whether a task accepts a multi-file selection.
 *
 * It is not the displayed count, which comes from the server-computed summary that
 * app/selection-summary fetches for the selection band.
 * @returns {number}
 */
export function getSelectionCount() {
    if (appState.selectAllMatching) {
        return Number.MAX_SAFE_INTEGER;
    }
    return appState.selectedRowIds.size + appState.selectedFolderPaths.size;
}

/**
 * Says whether `path` is `ancestor` itself or sits under it.
 * @param {string} path
 * @param {string} ancestor
 * @returns {boolean}
 */
function isPathWithin(path, ancestor) {
    if (!path || !ancestor) {
        return false;
    }
    if (path === ancestor) {
        return true;
    }
    const prefix = ancestor.endsWith("/") ? ancestor : ancestor + "/";
    return path.startsWith(prefix);
}

/**
 * The file id a copy of a grid row names, or null for a folder row.
 *
 * @param {HTMLElement} row
 * @returns {number | null}
 */
function rowIdOf(row) {
    const raw = row.dataset.rowId;
    return raw !== undefined && raw !== "" ? Number(raw) : null;
}

/**
 * @param {number} id
 * @param {string} [filePath]
 */
function selectFile(id, filePath) {
    appState.selectedRowIds.add(id);
    if (filePath) {
        appState.selectedFileIdToPath.set(id, filePath);
    }
}

/**
 * @param {number} id
 * @param {string} [filePath]  The file's path (falls back to the recorded one).
 */
function deselectFile(id, filePath) {
    const fp = filePath || appState.selectedFileIdToPath.get(id) || "";
    appState.selectedRowIds.delete(id);
    appState.selectedFileIdToPath.delete(id);
    // The eager "select all matching" total is only valid while nothing has
    // been carved out of it one row at a time, because any explicit deselect invalidates
    // the cached total, falling back to the real (debounced) server count.
    appState.selectAllMatching = false;
    // If this file sat under one or more folders selected "as a unit", those
    // folders are no longer fully selected. Drop the folder path(s) so (a) the
    // folder downgrades to indeterminate and (b) this file is NOT re-propagated
    // back into the selection on the next row insertion. The file's *siblings*
    // keep their ids, so they stay selected as loose files.
    if (fp && appState.selectedFolderPaths.size > 0) {
        for (const folderPath of [...appState.selectedFolderPaths]) {
            if (isPathWithin(fp, folderPath)) {
                appState.selectedFolderPaths.delete(folderPath);
            }
        }
    }
}

/**
 * @param {number} id
 * @param {boolean} checked
 * @param {string} [filePath]
 */
function toggleFile(id, checked, filePath) {
    if (checked) {
        selectFile(id, filePath);
    } else {
        deselectFile(id, filePath);
    }
}

/**
 * Materialize the held file rows under a folder into explicit id selections. This is what
 * makes a folder-as-a-unit selection show its files checked and keep them individually
 * uncheckable: the check state is always id-based, and the folder path only drives
 * re-propagation as more of its rows arrive and the "act on the whole folder" server payload.
 * @param {string} folderPath
 */
function materializeLoadedDescendants(folderPath) {
    const p = normalizePath(folderPath);
    if (!p) {
        return;
    }
    if (selectionView !== null) {
        for (const row of selectionView.fileRows()) {
            if (row.path !== "" && isPathWithin(row.path, p)) {
                appState.selectedRowIds.add(Number(row.id));
                appState.selectedFileIdToPath.set(Number(row.id), row.path);
            }
        }
    }
}

/**
 * Re-apply every selected folder onto the held rows. Call this after new rows arrive, a block,
 * a tree folder's listing or a Mercure insert, so files under an already-selected folder come
 * in checked. It does not run on a plain rederive, because a deselected file stays deselected
 * and its folder path was already dropped by deselectFile so it won't be re-added.
 */
function propagateSelectedFoldersToLoadedRows() {
    if (appState.selectedFolderPaths.size === 0) {
        return;
    }
    appState.selectedFolderPaths.forEach((p) => materializeLoadedDescendants(p));
}

/** @param {string} path */
function selectFolder(path) {
    const p = normalizePath(path);
    if (!p) {
        return;
    }
    appState.selectedFolderPaths.add(p);
    // The held rows are checked at once, and the rest of the folder's files as their rows arrive.
    materializeLoadedDescendants(p);
    folderCheckedListener?.([p]);
}

/** @param {string} path */
function deselectFolder(path) {
    const p = normalizePath(path);
    if (!p) {
        return;
    }
    appState.selectedFolderPaths.delete(p);
    appState.selectAllMatching = false;
    // Remove every selected file that lives under this folder, plus any nested
    // folder paths that were selected under it.
    for (const [id, fp] of [...appState.selectedFileIdToPath]) {
        if (isPathWithin(fp, p)) {
            appState.selectedRowIds.delete(id);
            appState.selectedFileIdToPath.delete(id);
        }
    }
    for (const folderPath of [...appState.selectedFolderPaths]) {
        if (isPathWithin(folderPath, p)) {
            appState.selectedFolderPaths.delete(folderPath);
        }
    }
}

/**
 * @param {string} path
 * @param {boolean} checked
 */
function toggleFolder(path, checked) {
    if (checked) {
        selectFolder(path);
    } else {
        deselectFolder(path);
    }
}

function clearAll() {
    appState.selectedRowIds.clear();
    appState.selectedFolderPaths.clear();
    appState.selectedFileIdToPath.clear();
    appState.selectAllMatching = false;
}

/** @returns {boolean} */
function hasAnySelection() {
    return appState.selectAllMatching
        || appState.selectedRowIds.size > 0
        || appState.selectedFolderPaths.size > 0;
}

/**
 * Tri-state derivation for one folder's checkbox, driven entirely by the
 * model, which is selectedFolderPaths and selectedFileIdToPath, so it is correct even for a
 * folder whose children the grid no longer holds.
 *
 * Known limitation: a file selected by id can only contribute to an ancestor folder's
 * indeterminate state once the grid has held its row this session, which is when its path
 * is recorded into selectedFileIdToPath.
 *
 * @param {string} folderPath
 * @returns {"checked" | "indeterminate" | "unchecked"}
 */
function deriveFolderCheckboxState(folderPath) {
    const path = normalizePath(folderPath);
    if (!path) {
        return "unchecked";
    }
    if (appState.selectAllMatching) {
        // A select all takes the filter's matches, which are not all of a folder the table does
        // not show whole.
        return appState.folderCoverage.get(path)?.whole === false ? "indeterminate" : "checked";
    }
    for (const sel of appState.selectedFolderPaths) {
        if (isPathWithin(path, sel)) {
            return "checked";
        }
    }
    for (const sel of appState.selectedFolderPaths) {
        if (sel !== path && isPathWithin(sel, path)) {
            return "indeterminate";
        }
    }
    for (const filePath of appState.selectedFileIdToPath.values()) {
        if (isPathWithin(filePath, path)) {
            return "indeterminate";
        }
    }
    return "unchecked";
}

/**
 * Whether every file the table shows of a folder it does not show whole is checked, which is as
 * checked as such a folder gets. Its box reads as partly checked, a click on it clears those
 * files, and the header box counts it as checked.
 *
 * @param {string} folderPath
 * @returns {boolean}
 */
function folderShownFilesAllChecked(folderPath) {
    const coverage = appState.folderCoverage.get(normalizePath(folderPath));
    if (coverage === undefined || coverage.whole) {
        return false;
    }
    if (appState.selectAllMatching) {
        return true;
    }
    return coverage.shown.size > 0 && [...coverage.shown.keys()].every((id) => appState.selectedRowIds.has(id));
}

/**
 * The single entry point that draws the selection again from the model: the grid's check marks and
 * the header checkbox. It never reads a drawn state back, only writes.
 *
 * @param {boolean} [propagateFolders=false] When true (row-insertion sites),
 *   first materialize selected folders onto any newly-held rows so files
 *   under an already-selected folder come in checked. Plain re-derives pass
 *   false so a just-deselected file is NOT re-selected.
 */
function applyModelToDom(propagateFolders = false) {
    if (propagateFolders) {
        propagateSelectedFoldersToLoadedRows();
    }

    const hasSelection = hasAnySelection();
    if (selectionView !== null) {
        if (hasSelection) {
            for (const row of selectionView.fileRows()) {
                const id = Number(row.id);
                if (row.path !== "" && (appState.selectAllMatching || appState.selectedRowIds.has(id))) {
                    appState.selectedFileIdToPath.set(id, row.path);
                }
            }
        }
        selectionView.applied();
    }

    // The header checkbox is derived from the model too, so every caller gets a correct one.
    syncMasterCheckbox();
}

/**
 * Derive the tri-state of the header "select all" checkbox from the model and the selection
 * view. It lives here, not in row-selection, so applyModelToDom owns every derivation from
 * the model without a circular import. With no view, only a select all checks it.
 */
function syncMasterCheckbox() {
    const masterCb = document.getElementById("select-all-cb");
    if (!(masterCb instanceof HTMLInputElement)) {
        return;
    }

    if (selectionView !== null) {
        syncMasterFromView(masterCb, selectionView);
        return;
    }

    masterCb.checked = appState.selectAllMatching;
    masterCb.indeterminate = false;
}

/**
 * Derives the header checkbox from a selection view: checked when every row of the table is
 * selected, indeterminate when some are, and checked for a select all whatever the view holds.
 *
 * @param {HTMLInputElement} masterCb
 * @param {SelectionView} view
 */
function syncMasterFromView(masterCb, view) {
    let checked = appState.selectAllMatching;
    let indeterminate = false;
    if (!checked && hasAnySelection()) {
        const rows = view.allRows();
        checked = rows !== null && rows.length > 0 && rows.every((row) => row.kind === "folder"
            ? deriveFolderCheckboxState(row.path) === "checked" || folderShownFilesAllChecked(row.path)
            : appState.selectedRowIds.has(Number(row.id)));
        indeterminate = !checked;
    }
    masterCb.checked = checked;
    masterCb.indeterminate = indeterminate;
}

/**
 * The action/target payload. Folders are sent as units (paths); files sent as
 * ids other than those already covered by a selected folder path, which are the
 * materialized descendants of a fully-selected folder, so sending both would
 * double-count and defeat the "folder as a unit" contract. When a folder is
 * later partially deselected (deselectFile/deselectFolder drops the path), its
 * remaining ids are no longer covered and correctly appear here as loose files.
 * @returns {{files: number[], folders: string[]}}
 */
function getSelectionPayload() {
    const folders = [...appState.selectedFolderPaths];
    const files = /** @type {number[]} */ ([...appState.selectedRowIds]).filter((id) => {
        const fp = appState.selectedFileIdToPath.get(id);
        if (!fp) {
            return true; // unknown path — can't attribute to a folder, send as loose file
        }
        return !folders.some((folderPath) => isPathWithin(fp, folderPath));
    });
    return {
        files,
        folders,
    };
}

/** The checked file IDs, including held files covered by selected folders. @returns {number[]} */
function getSelectedFileIds() {
    return [...appState.selectedRowIds];
}

export {
    clearAll,
    deriveFolderCheckboxState,
    deselectFile,
    deselectFolder,
    folderShownFilesAllChecked,
    getSelectionPayload,
    getSelectedFileIds,
    hasAnySelection,
    isPathWithin,
    materializeLoadedDescendants,
    normalizePath,
    propagateSelectedFoldersToLoadedRows,
    rowIdOf,
    selectFile,
    selectFolder,
    syncMasterCheckbox,
    toggleFile,
    toggleFolder,
    applyModelToDom,
};
