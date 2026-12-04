import {formatCount} from "app/count-formatter";
import {postJson} from "app/csrf";
import {loadingStateHtml} from "app/empty-state";
import {pushLayer} from "app/escape-layers";
import {clearSelection} from "app/row-selection";
import {getSelectionPayload} from "app/selection-model";
import {getSelectionSummarySnapshot, refreshSelectionSummary, selectionFilterParams} from "app/selection-summary";
import {selectionReadoutText} from "app/selection-count-text";
import {renderPinnedTasksStrip} from "app/task-picker";

/**
 * The selection band, which the media panel shows while two or more files are selected, or a
 * folder, or every matching file.
 *
 * It says how many files are selected and their size, runs the pinned tasks against them, and
 * clears the selection from its button or with Escape. Its sheet's Files pane compares the selected files and its Totals pane counts
 * what they hold, both fetched for the selection as it stands when the pane opens.
 *
 * app/panel-layout shows and hides the band and announces each layout, and the band reads the
 * shared selection summary of app/selection-summary, so the count it shows is the one the
 * right-click menus and the task picker show.
 */

const PANE_URL = "/partials/media-selection/files";

/** @type {import("app/escape-layers").EscapeLayer|null} */
let escapeLayer = null;
/** The selection the panes were last fetched for. */
let paneKey = "";
let paneRequest = 0;
/**
 * The request each pane waits on. Files and Totals load apart, so a tab switched while the
 * other pane loads leaves that pane's answer standing.
 *
 * @type {WeakMap<HTMLElement, number>}
 */
const paneRequests = new WeakMap();

/** @returns {HTMLElement|null} */
function band() {
    return document.querySelector("#media-actions-panel:not([hidden]) .media-selection");
}

/** Shows the summary of the current selection, and asks the server for it when it is stale. */
function render() {
    const host = band();
    if (!host) {
        return;
    }
    const snapshot = getSelectionSummarySnapshot();
    // A selected folder's files are counted by the server, so until its answer the band names
    // no number rather than only the files selected by themselves. The answer calls render(),
    // and so does a count that failed, after which the band says that it could not count them.
    const uncounted = snapshot.folders > 0 && !snapshot.accurate;
    const count = document.getElementById("actions-selection-count");
    if (count) {
        count.textContent = selectionReadoutText(snapshot);
    }
    setText("selection-file-count", uncounted ? "" : formatCount(snapshot.files));
    // The size keeps the last answer until the next arrives, so it does not flicker while a
    // range is picked.
    if (snapshot.detailed) {
        setText("selection-size", snapshot.size);
    }
    renderPinnedTasksStrip();
    const lead = document.getElementById("selection-pinned-lead");
    if (lead) {
        lead.hidden = document.getElementById("actions-pinned-tasks")?.childElementCount === 0;
    }
    if (snapshot.key !== paneKey) {
        paneKey = snapshot.key;
        resetPanes(host);
    }
    if (!snapshot.detailed) {
        refreshSelectionSummary(render);
    }
}

/**
 * @param {string} id
 * @param {string} text
 */
function setText(id, text) {
    const element = document.getElementById(id);
    if (element) {
        element.textContent = text;
    }
}

/**
 * Marks the panes for fetching again, and fetches the one the sheet shows.
 * @param {HTMLElement} host
 */
function resetPanes(host) {
    host.querySelectorAll("[data-pane-loader]").forEach((element) => {
        paneRequests.delete(/** @type {HTMLElement} */ (element));
        element.removeAttribute("data-pane-loaded");
        element.innerHTML = "";
        const pane = /** @type {HTMLElement|null} */ (element.closest("[data-pane]"));
        if (pane && !pane.hidden) {
            element.setAttribute("data-pane-loaded", "1");
            void loadPane(/** @type {HTMLElement} */ (element));
        }
    });
}

/**
 * Fetches the Files or Totals pane for the selection as it stands. An answer for a selection
 * that has changed since is dropped, because the change fetched again, and so is one a newer
 * request for the same pane has overtaken.
 *
 * @param {HTMLElement} target
 */
async function loadPane(target) {
    const request = ++paneRequest;
    paneRequests.set(target, request);
    const params = selectionFilterParams();
    if (target.dataset.paneView === "totals") {
        params.set("view", "totals");
    }
    target.innerHTML = loadingStateHtml(target.dataset.paneView === "totals" ? "Counting the selected files…" : "Loading the selected files…");
    let html;
    try {
        const response = await postJson(`${PANE_URL}?${params.toString()}`, getSelectionPayload());
        html = await response.text();
    } catch {
        html = "";
    }
    if (paneRequests.get(target) !== request || !target.isConnected) {
        return;
    }
    if (html === "") {
        target.removeAttribute("data-pane-loaded");
        target.textContent = "Could not load the selected files.";
        return;
    }
    target.innerHTML = html;
}

document.addEventListener("media-panel:layout", (event) => {
    const layout = String(/** @type {CustomEvent} */ (event).detail?.layout || "");
    if (layout !== "selection") {
        escapeLayer?.release();
        escapeLayer = null;
        return;
    }
    const host = band();
    if (host && !escapeLayer?.isOpen()) {
        // A band that opens shows nothing of an earlier selection.
        setText("selection-size", "");
        escapeLayer = pushLayer({dismiss: () => clearSelection(), element: host, background: true});
    }
    render();
});

document.addEventListener("media-panel:selection", () => render());

document.addEventListener("media-panel:load-pane", (event) => {
    const target = event.target;
    if (target instanceof HTMLElement && target.closest(".media-selection")) {
        void loadPane(target);
    }
});
