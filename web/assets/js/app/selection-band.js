import {formatCount} from "app/count-formatter";
import {postJson} from "app/csrf";
import {morphChildren} from "app/dom-morph";
import {loadingStateHtml} from "app/empty-state";
import {pushLayer} from "app/escape-layers";
import {markPlace, neighborOf} from "app/focus-place";
import {getMediaGrid} from "app/media-grid";
import {clearSelection} from "app/row-selection";
import {getSelectionPayload, isPathWithin} from "app/selection-model";
import {appState} from "app/state";
import {getSelectionSummarySnapshot, refreshSelectionSummary, rereadSelectionSummary, selectionFilterParams} from "app/selection-summary";
import {selectionReadoutText} from "app/selection-count-text";
import {renderPinnedTasksStrip} from "app/task-picker";

/**
 * The selection band, which the media panel shows while two or more files are selected, or a
 * folder, or every matching file.
 *
 * It says how many files are selected and their size, runs the pinned tasks against them, and
 * clears the selection from its button or with Escape. Its sheet's Files pane compares the selected files and its Totals pane counts
 * what they hold, both fetched for the selection as it stands when the pane opens. A live update
 * that draws a checked file's row again, as after a sync changed its size or its title, has the
 * band's count and size read again and the open pane fetched again, and both are drawn at once,
 * the pane patched in place, so the size line and the pane always agree, see onRowsRedrawn().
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
/** The panes that show their loading line, which a live refresh that takes them over answers for. @type {WeakSet<HTMLElement>} */
const loading = new WeakSet();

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
    loading.add(target);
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
    loading.delete(target);
    if (html === "") {
        showPaneFailed(target);
        return;
    }
    target.innerHTML = html;
}

/** @param {HTMLElement} target */
function showPaneFailed(target) {
    target.removeAttribute("data-pane-loaded");
    target.textContent = "Could not load the selected files.";
}

/** The live refresh of the band: whether one runs, and whether another was asked meanwhile. */
const liveRefresh = {running: false, again: false};

/**
 * Reads the band's count and size again, and draws the open pane again, when a live update draws
 * again the row of a checked file.
 *
 * Only a burst that names a checked file asks: a file checked by itself, a file inside a checked
 * folder, or any file while every matching file is checked. One refresh runs at a time, and the
 * bursts that name a checked file while it runs ask for one more after it, so the summary and the
 * pane are each asked for once at most for each change and never in a burst, as the detail panel
 * of one row is.
 *
 * @param {Event} event the `media-rows-redrawn` event of app/row-mutation
 */
function onRowsRedrawn(event) {
    const {ids} = /** @type {CustomEvent<{ids: Set<number>}>} */ (event).detail;
    if (band() && namesACheckedFile(ids)) {
        refreshLive();
    }
}

/**
 * Whether the rows a burst drew again hold a checked file.
 *
 * @param {Set<number>} ids
 */
function namesACheckedFile(ids) {
    if (ids.size === 0) {
        return false;
    }
    if (appState.selectAllMatching) {
        return true;
    }
    const folders = [...appState.selectedFolderPaths];
    const grid = folders.length > 0 ? getMediaGrid() : null;
    for (const id of ids) {
        if (appState.selectedRowIds.has(id)) {
            return true;
        }
        if (folders.length > 0) {
            const index = grid ? grid.indexOfId(id) : -1;
            const path = appState.selectedFileIdToPath.get(id) || (index >= 0 ? String(grid?.rowAt(index)?.path || "") : "");
            if (path !== "" && folders.some((folder) => isPathWithin(path, folder))) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Reads the summary of the selection as it stands again, with the request the selection itself
 * makes, and fetches the open pane again, then draws both at once: the count and the size line
 * from the summary, and the pane patched in place.
 *
 * The patch keeps every node the answer leaves the same, so the pane keeps its scroll position
 * and the focus and shows no loading line. A pane that a newer fetch took over, as a change of
 * the selection or a tab switch makes, takes no answer, and neither does the band for a selection
 * that changed meanwhile. A fetch that fails keeps what the pane or the size line shows, because
 * the next live update asks again, but one that took over a pane still on its loading line says
 * that the pane could not load, as that pane's own fetch would have. With no pane open, the
 * summary alone is read again.
 */
function refreshLive() {
    const host = band();
    if (!host) {
        return;
    }
    if (liveRefresh.running) {
        liveRefresh.again = true;
        return;
    }
    liveRefresh.running = true;
    const target = /** @type {HTMLElement|null} */ (host.querySelector("[data-pane]:not([hidden]) [data-pane-loader][data-pane-loaded]"));
    const key = paneKey;
    const request = target ? ++paneRequest : 0;
    /** @type {Promise<string|null>} */
    let pane = Promise.resolve(null);
    if (target) {
        paneRequests.set(target, request);
        const params = selectionFilterParams();
        if (target.dataset.paneView === "totals") {
            params.set("view", "totals");
        }
        pane = postJson(`${PANE_URL}?${params.toString()}`, getSelectionPayload())
            .then((response) => response.text())
            .catch(() => "");
    }
    void Promise.all([pane, rereadSelectionSummary().catch(() => false)])
        .then(([html, reread]) => {
            if (paneKey !== key) {
                return;
            }
            if (reread) {
                render();
            }
            if (!target || html === null || paneRequests.get(target) !== request || !target.isConnected) {
                return;
            }
            const wasLoading = loading.has(target);
            loading.delete(target);
            if (html !== "") {
                patchPane(host, target, html);
            } else if (wasLoading) {
                // It took over a pane that showed its loading line, so it answers for that fetch.
                showPaneFailed(target);
            }
            // Otherwise the pane keeps what it shows, and the next live update asks again.
        })
        .finally(() => {
            liveRefresh.running = false;
            if (liveRefresh.again) {
                liveRefresh.again = false;
                refreshLive();
            }
        });
}

/**
 * Patches a pane to a fresh render of it, keeping the scroll positions and the focus in the band.
 *
 * @param {HTMLElement} host the band
 * @param {HTMLElement} target the pane's loader
 * @param {string} html
 */
function patchPane(host, target, html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    /** @type {Array<[Element, number, number]>} */
    const scrolled = [];
    host.querySelectorAll("*").forEach((element) => {
        if (element.scrollTop !== 0 || element.scrollLeft !== 0) {
            scrolled.push([element, element.scrollTop, element.scrollLeft]);
        }
    });
    const active = document.activeElement;
    const place = active instanceof HTMLElement && target.contains(active) ? markPlace(active) : null;
    morphChildren(target, template.content);
    for (const [element, top, left] of scrolled) {
        if (element.isConnected) {
            element.scrollTop = top;
            element.scrollLeft = left;
        }
    }
    if (place && document.activeElement !== active) {
        neighborOf(place)?.focus({preventScroll: true});
    }
}

document.addEventListener("media-rows-redrawn", onRowsRedrawn);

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
