import {normalizeServerPath} from "app/client-paths";
import {APP_NAME, headerPanelDebugLog} from "app/core";
import {appState} from "app/state";

/**
 * The media panel's view switcher.
 *
 * It chooses between the idle library band, the details of a row or a title, and the
 * selection band. One selected file shows its details, as a click on it does, and two or more
 * files, a selected folder or every matching file show the selection band. It holds no
 * filter or pagination state, because the layout follows the selection and the active detail
 * alone.
 *
 * It announces each layout as a `media-panel:layout` event on the document, so the selection
 * band, the sheet and the detail panel follow it without this module importing them. A
 * `media-panel:selection` event asks the selection band to read the summary again.
 */

/**
 * Whether the selection shows the selection band rather than one file's details.
 * @returns {boolean}
 */
export function selectionShowsBand() {
    return appState.selectAllMatching || appState.selectedFolderPaths.size > 0 || appState.selectedRowIds.size > 1;
}

/**
 * The id of the one selected file, or null when the selection is not one file.
 * @returns {number | null}
 */
function singleSelectedFile() {
    if (appState.selectAllMatching || appState.selectedFolderPaths.size > 0 || appState.selectedRowIds.size !== 1) {
        return null;
    }
    const [id] = appState.selectedRowIds;
    return Number(id);
}

/** Asks the selection band to show the summary of the current selection. */
export function refreshSelectionBand() {
    document.dispatchEvent(new CustomEvent("media-panel:selection"));
}

/**
 * Chooses which inner panel is shown. The panel frame itself is always visible.
 *
 * @param {'details'|'selection'|'idle'|null} forceLayout
 *   null picks the panel from the state: the selection band while it is due, details while a
 *   row or a title is loaded, and idle otherwise. A forced `details` yields to a selection
 *   band that is due, so a detail that arrives late cannot cover the band.
 */
export function updatePanelLayout(forceLayout = null) {
    const idlePane = document.getElementById("library-stats-panel");
    const detailPane = document.getElementById("media-detail-panel");
    const selectionPane = document.getElementById("media-actions-panel");
    if (!detailPane || !selectionPane) {
        return;
    }

    const showsBand = selectionShowsBand();
    const hasDetail = appState.activeDetailRowId !== null || appState.activeDetailTitleId !== null;

    let layout = forceLayout;
    if (layout === null || (layout === "details" && showsBand)) {
        if (showsBand) {
            layout = "selection";
        } else if (hasDetail) {
            layout = "details";
        } else {
            layout = "idle";
        }
    }

    headerPanelDebugLog("updatePanelLayout resolved.", {
        forceLayout, layout, showsBand, hasDetail, activeDetailRowId: appState.activeDetailRowId, activeDetailTitleId: appState.activeDetailTitleId,
    });

    if (idlePane) {
        idlePane.hidden = layout !== "idle";
    }
    // The frame names the view it shows, which app/media-panel-sheet reads to reopen the sheet
    // as the library's drawer or as a band's tabs.
    const frame = detailPane.closest(".media-panel-frame");
    if (frame instanceof HTMLElement) {
        frame.dataset.view = layout;
    }
    detailPane.hidden = layout !== "details";
    selectionPane.hidden = layout !== "selection";
    document.dispatchEvent(new CustomEvent("media-panel:layout", {detail: {layout}}));

    // One selected file shows its own details, which the detail panel loads.
    const single = forceLayout === null ? singleSelectedFile() : null;
    if (single !== null && single !== appState.activeDetailRowId) {
        document.dispatchEvent(new CustomEvent("media-panel:show-file", {detail: {fileId: single}}));
    }
}

/**
 * Names the browser tab for the title or the folder its URL opens, or the app's name when it
 * names neither.
 *
 * @param {string} [titleName] the name of the title the tab is opened on
 */
export function updateMediaTableDocumentTitle(titleName = "") {
    const path = normalizeServerPath(new URLSearchParams(window.location.search).get("path") || "");
    const name = titleName.trim() || path.split("/").pop() || "";
    document.title = name === "" ? APP_NAME : `${name} - ${APP_NAME}`;
}
