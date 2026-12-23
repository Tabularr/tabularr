import {requestJson} from "app/json-request";
import {extractErrorMessage, NOT_REACHED} from "app/core";
import {formatCount} from "app/count-formatter";
import {askFolderCoverage} from "app/folder-coverage";
import {confirmDialog} from "app/confirm";
import {dom} from "app/dom";
import {pushLayer} from "app/escape-layers";
import {updatePanelLayout} from "app/panel-layout";
import {collectFilterParams} from "app/presets";
import {pathBaseName} from "app/client-paths";
import {clearRowFocus} from "app/row-focus";
import {
    applyModelToDom,
    clearAll,
    getSelectionPayload,
    getSelectionView,
    selectFile,
    selectFolder,
    syncMasterCheckbox,
} from "app/selection-model";
import {resetSelectionSummaryCache} from "app/selection-summary";
import {applyPinnedColumnOffsets, updateTableWidth} from "app/table-layout";
import {setActionsStatus} from "app/task-picker";
import {appState} from "app/state";

/**
 * The media table's selection commands: the header checkbox, select all, clearing, Select
 * mode and what a task launched from the selection clears.
 *
 * The selection state lives in app/selection-model, as appState.selectedRowIds,
 * selectedFolderPaths and selectAllMatching, and app/grid-selection checks rows on the canvas
 * grid. This module never reads a checkbox as truth. syncMasterCheckbox lives in the model
 * module and is reexported here for the modules that import it from this one.
 */

/**
 * The file id a copy of a grid row names, or null for a folder row.
 *
 * @param {HTMLElement} row
 * @returns {number | null}
 */
function getRowIdFromElement(row) {
    const raw = row.dataset.rowId;
    return raw !== undefined && raw !== "" ? Number(raw) : null;
}

let rangeRequestSeq = 0;

/**
 * Starts a range request, which abandons the one before it. A plain click and a cleared
 * selection start one too.
 *
 * @returns {number} the request's number, which {@link rangeRequestCurrent} returns while it
 *   is still the latest
 */
function nextRangeRequest() {
    rangeRequestSeq++;
    return rangeRequestSeq;
}

/** The latest range request's number. @returns {number} */
function rangeRequestCurrent() {
    return rangeRequestSeq;
}

/**
 * Unchecks every row, because a plain click replaces the selection with the clicked row.
 *
 * A range request still out belongs to the replaced selection and is abandoned. The caller
 * focuses the row and redraws.
 */
function clearChecksForPlainClick() {
    rangeRequestSeq++;
    clearAll();
    resetSelectionSummaryCache();
    appState.lastCheckedRowId = null;
}

/**
 * Whether the table draws its checkboxes.
 *
 * Row checkboxes off hides them while Quick Select Mode is off. A wrapper without the flag
 * draws them.
 * @returns {boolean}
 */
function rowCheckboxesShown() {
    const wrapper = dom.tableWrapper();
    return wrapper?.getAttribute("data-row-checkboxes") !== "0" || wrapper.getAttribute("data-select-mode") === "1";
}

function clearSelection() {
    rangeRequestSeq++;
    setSelectMode(false);
    clearAll();
    clearRowFocus();
    resetSelectionSummaryCache();
    appState.lastCheckedRowId = null;
    applyModelToDom();
    syncMasterCheckbox();
    updatePanelLayout();
}

/** @type {import("app/escape-layers").EscapeLayer|null} */
let selectModeEscapeLayer = null;

/**
 * Sets row selection mode and reflects it on the table and menu.
 *
 * The mode draws hidden checkboxes, which widens the select column, so the table's width and
 * the pinned offsets are measured again when that happens.
 * @param {boolean} enabled
 */
function setSelectMode(enabled) {
    // Quick select mode is a background layer, so Escape turns it off once no surface is open
    // over the table.
    if (!enabled) {
        selectModeEscapeLayer?.release();
        selectModeEscapeLayer = null;
    } else if (!selectModeEscapeLayer?.isOpen()) {
        selectModeEscapeLayer = pushLayer({dismiss: () => setSelectMode(false), background: true});
    }
    const shownBefore = rowCheckboxesShown();
    appState.selectMode = enabled;
    dom.tableWrapper()?.setAttribute("data-select-mode", enabled ? "1" : "0");
    const checkbox = dom.tableOptionsSelectMode();
    if (checkbox instanceof HTMLInputElement) {
        checkbox.checked = enabled;
    }
    if (rowCheckboxesShown() !== shownBefore && document.querySelector("#media-table-wrapper .media-table")) {
        updateTableWidth();
        applyPinnedColumnOffsets();
    }
}

/**
 * The job ids launched from the current table selection.
 *
 * A terminal event for one of them clears the selection, because its checkmarks are stale
 * afterwards.
 * @type {Set<string>}
 */
const selectionLaunchedJobIds = new Set();

/** Record a job id launched from the current selection. @param {string} taskJobId */
function markJobLaunchedFromSelection(taskJobId) {
    const normalized = String(taskJobId || "").trim();
    if (normalized !== "") {
        selectionLaunchedJobIds.add(normalized);
    }
}

/**
 * Clears the selection when this terminal job was launched from it.
 * @param {string} taskJobId
 * @returns {boolean}
 */
function clearSelectionForTerminalJob(taskJobId) {
    const normalized = String(taskJobId || "").trim();
    if (normalized === "" || !selectionLaunchedJobIds.has(normalized)) {
        return false;
    }
    selectionLaunchedJobIds.delete(normalized);
    clearSelection();
    return true;
}

/**
 * Returns every selected item, file and folder alike, read from the selection model, so it
 * stays right for a file or a folder the grid does not hold.
 * @returns {Array<{type: string, id?: number, path: string, name: string}>}
 */
function getUnifiedSelection() {
    /** @type {Array<{type: string, id?: number, path: string, name: string}>} */
    const entries = [];
    const payload = getSelectionPayload();

    payload.files.forEach((id) => {
        const path = appState.selectedFileIdToPath.get(id) || "";
        const name = pathBaseName(path) || "File";
        entries.push({type: "file", id, path, name});
    });

    payload.folders.forEach((path) => {
        const name = path.split("/").filter(Boolean).pop() || "Folder";
        entries.push({type: "folder", path, name});
    });

    return entries;
}

/**
 * Fetches every matching media-file id from the server, unpaginated, and adds them to the
 * selection model.
 *
 * The master checkbox uses it while the grid holds part of the table.
 *
 * @param {HTMLInputElement} masterCb  the master checkbox element
 */
async function doEagerIdFetch(masterCb) {
    // Show the indeterminate state while the request is in flight.
    masterCb.disabled = true;
    masterCb.indeterminate = true;
    masterCb.checked = false;

    const params = collectFilterParams();
    // Strip the parameters the ids endpoint does not use. The sort and its direction go,
    // because buildAllIdsQuery has no ORDER BY.
    params.delete("sort");
    params.delete("dir");

    /** @type {number[]} */
    let ids = [];
    const resp = await requestJson("/ui/media/ids?" + params.toString());
    try {
        if (!resp.ok) {
            throw new Error(resp.message);
        }
        const data = resp.data;
        if (!data?.ok) {
            throw new Error(extractErrorMessage(data, "Unknown error"));
        }
        ids = Array.isArray(data.ids) ? data.ids : [];
        ids.forEach((id) => selectFile(id));
        appState.selectAllMatching = true;
        masterCb.checked = true;
        masterCb.indeterminate = false;
        // The matches are not all of a folder the table does not show whole, which its box shows.
        askFolderCoverage(getSelectionView()?.heldFolderPaths?.() ?? []);
    } catch (err) {
        // On a failure, select the held rows alone and say so.
        masterCb.checked = false;
        masterCb.indeterminate = false;
        for (const row of getSelectionView()?.fileRows() ?? []) {
            selectFile(Number(row.id), row.path);
        }
        setActionsStatus(
            (err instanceof Error ? err.message : NOT_REACHED) + " Only the visible rows are selected.", "warning");
        console.warn("[selectAll] Eager ID fetch failed:", err);
    } finally {
        masterCb.disabled = false;
    }

    applyModelToDom();
    syncMasterCheckbox();
    updatePanelLayout();
}

/**
 * Selects the filter's matches among the rows an Also Show mode shows, and nothing else.
 *
 * With every row held by the grid the marks on the rows answer. While the grid holds part of
 * the table, the ids come from the server's select all with the Also Show mode left out,
 * which is the filter alone within the same scopes.
 * @returns {Promise<void>}
 */
async function selectMatchingFiles() {
    rangeRequestSeq++;
    clearAll();
    resetSelectionSummaryCache();
    const viewRows = getSelectionView()?.allRows() ?? null;
    if (viewRows !== null) {
        viewRows.filter((row) => row.kind === "file" && row.filterMatch).forEach((row) => selectFile(Number(row.id), row.path));
    } else {
        const params = collectFilterParams();
        params.delete("context");
        params.delete("sort");
        params.delete("dir");
        const resp = await requestJson("/ui/media/ids?" + params.toString());
        const data = resp.ok ? resp.data : null;
        if (data?.ok && Array.isArray(data.ids)) {
            data.ids.forEach((/** @type {number} */ id) => selectFile(id));
        } else {
            setActionsStatus((resp.ok ? extractErrorMessage(data, "Unknown error") : resp.message) + " No files are selected.", "warning");
        }
    }
    applyModelToDom();
    syncMasterCheckbox();
    updatePanelLayout();
}

/**
 * Wires the header checkbox. Unchecking it clears the whole selection. Checking it selects every
 * row the grid holds when it holds them all, and otherwise every matching file id from the
 * server, after a confirm past 500,000 files.
 */
function initRowSelectionEvents() {
    const wrapper = document.getElementById("media-table-wrapper");
    if (!wrapper || wrapper.dataset.selectionBound === "1") {
        return;
    }
    wrapper.dataset.selectionBound = "1";

    wrapper.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const masterCb = target?.closest("#select-all-cb");
        if (!(masterCb instanceof HTMLInputElement)) {
            return;
        }
        rangeRequestSeq++;

        if (!masterCb.checked) {
            clearAll();
            resetSelectionSummaryCache();
            masterCb.indeterminate = false;
            applyModelToDom();
            updatePanelLayout();
            return;
        }

        const view = getSelectionView();
        const viewRows = view?.allRows() ?? null;
        if (viewRows === null) {
            const totalRows = view !== null ? view.totalRows() : 0;
            const EAGER_CONFIRM_THRESHOLD = 500000;
            if (totalRows >= EAGER_CONFIRM_THRESHOLD) {
                masterCb.checked = false;
                const formatted = formatCount(totalRows);
                void confirmDialog({
                    title: "Select All Files",
                    message: `Selecting ${formatted} files loads all matching IDs from the server. The table stays usable while they load.`,
                    variant: "warning",
                    okLabel: "Select All",
                }).then((confirmed) => {
                    if (confirmed) {
                        void doEagerIdFetch(masterCb);
                    }
                });
            } else {
                void doEagerIdFetch(masterCb);
            }
            return;
        }

        // The grid holds every row, so each file and each folder path is selected.
        viewRows.forEach((row) => {
            if (row.kind === "folder") {
                selectFolder(row.path);
            } else {
                selectFile(Number(row.id), row.path);
            }
        });
        masterCb.indeterminate = false;
        applyModelToDom();
        updatePanelLayout();
    }, true);
}

/** @returns {Set<number | string>} */
function getSelectedRowIds() {
    return new Set(appState.selectedRowIds);
}

export {
    applyModelToDom as applySelectionClasses,
    clearSelection,
    clearSelectionForTerminalJob,
    clearChecksForPlainClick,
    doEagerIdFetch,
    getRowIdFromElement,
    getSelectedRowIds,
    getUnifiedSelection,
    initRowSelectionEvents,
    markJobLaunchedFromSelection,
    nextRangeRequest,
    rangeRequestCurrent,
    selectMatchingFiles,
    setSelectMode,
    syncMasterCheckbox,
};
