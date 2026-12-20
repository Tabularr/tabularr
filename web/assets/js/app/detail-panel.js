import {lookupJson, requestJson} from "app/json-request";
import {createLogger} from "app/debug";
import {registerActions} from "app/actions";
import {deleteSelectedColumnPreset, duplicateSelectedColumnPreset, getActiveColumnBuilderPresetId, onColumnPresetChange, openColumnBuilderFromSelect, postForm, saveColumnPreset} from "app/column-builder";
import {DETAIL_REQUEST_TIMEOUT_MS, extractErrorMessage, headerPanelDebugLog, isPathInput} from "app/core";
import {pushLayer} from "app/escape-layers";
import {submitFilters} from "app/filters";
import {triggerSidebarScanRefresh} from "app/media-table-scan";
import {onMercureOpen} from "app/mercure-stream";
import {updatePanelLayout} from "app/panel-layout";
import {hideTopSearchSuggestions} from "app/top-search";
import {initTooltipChips} from "app/tooltip-edge";
import {pathNavJumpTo, pathNavOpenTitle, pathNavRecordRecentPath} from "app/path-nav";
import {fetchTable, renderLibraryPresetSelect} from "app/presets";
import {clearRowFocus, focusRowKey, getFocusedKey} from "app/row-focus";
import {clearSelection} from "app/row-selection";
import {getSelectionCount} from "app/selection-model";
import {showEmptyOverlay} from "app/table-layout";
import {isTreeMode} from "app/tree-view";
import {carrySheetState, closeSheet, FILLED_PART, initMediaPanelSheet, refreshFilledParts} from "app/media-panel-sheet";
import {morphChildren} from "app/dom-morph";
import {markPlace, neighborOf} from "app/focus-place";
import {watchTitleTagLanes} from "app/title-tag-fit";
import {appState} from "app/state";
import {getMediaGrid} from "app/media-grid";
import {emptyLineHtml} from "app/empty-state";
import {iconHtml} from "app/icons";
import {askPictureAgain} from "app/picture-retry";
import {toForwardSlashes} from "app/client-paths";

const detailLog = createLogger("detail-panel", "Detail requests");
/** How long a swap waits for the new band's artwork before it shows the band without it. */
const DETAIL_ARTWORK_WAIT_MS = 250;
/**
 * How many folders above the path filter are asked for a title: a season folder sits under
 * its title's, and an extras folder under a season's.
 */
const SCOPE_TITLE_DEPTH = 3;
const pathScanLog = createLogger("path-scan", "Path lookup and scan dispatch");

/**
 * The detail panel, the path search behind it, and the scoped scan a path miss queues.
 *
 * Clicking a row loads that file's detail partial into the panel, and a path filter on a
 * title's folder, or a folder under it, loads the title instead. A filter that happens to
 * leave one title's files does not, so a click on a figure of the library band keeps the
 * band. A path the database does not know queues a scoped
 * scan, so its rows are materialized from disk and the mediainfo and Servarr stages can run,
 * and the table overlay reports that while it is pending.
 */

/** @param {*} error */
export function isAbortError(error) {
    if (!error) {
        return false;
    }

    return error.name === "AbortError" || String(error.message || "").toLowerCase().includes("abort");
}

/**
 * Replaces the detail panel's content with an error line. The band goes with its sheet, which
 * closes, or the frame would keep the sheet's height empty under the line.
 *
 * @param {HTMLElement} content the #media-detail-panel element
 * @param {string} icon the icon registry name, such as "error-alert"
 * @param {string} message plain text, escaped by the DOM
 */
export function showDetailPanelError(content, icon, message) {
    if (!content.hidden) {
        closeSheet();
    }
    content.innerHTML = emptyLineHtml(message, {icon, error: true});
}

function abortActiveDetailRequest() {
    if (appState.activeDetailAbortController) {
        try {
            appState.activeDetailAbortController.abort();
        } catch {
            // An abort race from a request that has already settled is ignored.
        }
        appState.activeDetailAbortController = null;
    }
}

/**
 * Starts the panel's one detail request and abandons any still out, so only the newest
 * answer reaches the panel.
 *
 * @returns {{requestId: number, signal: AbortSignal|undefined}}
 */
function beginDetailRequest() {
    appState.activeDetailRequestId += 1;
    abortActiveDetailRequest();
    const controller = typeof AbortController !== "undefined" ? new AbortController() : null;
    appState.activeDetailAbortController = controller;
    return {requestId: appState.activeDetailRequestId, signal: controller?.signal};
}

/**
 * Fetches a detail partial's markup, refusing an answer that is not a success.
 *
 * @param {string} url
 * @param {AbortSignal|undefined} signal
 * @returns {Promise<string>}
 */
function fetchDetailHtml(url, signal) {
    return fetch(url, {
        method: "GET", credentials: "same-origin", headers: {"HX-Request": "true", "X-Requested-With": "XMLHttpRequest"}, signal,
    }).then((response) => response.ok ? response.text() : Promise.reject(new Error("Detail request failed with status " + response.status)))
        .then(withArtworkReady);
}

/**
 * Resolves with a detail partial's markup once its poster and backdrop are decoded, or after
 * DETAIL_ARTWORK_WAIT_MS, so a swap paints the new band whole rather than with blank artwork
 * that pops in a frame later. An image the browser already holds decodes in a few ms, and a
 * slow one swaps in as it loads, as before.
 *
 * @param {string} html
 * @returns {Promise<string>}
 */
function withArtworkReady(html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    const sources = [...template.content.querySelectorAll(".media-detail__poster-image, .media-detail__backdrop")].map((element) => {
        const source = element instanceof HTMLImageElement ? element.getAttribute("src") : /url\(["']?(.*?)["']?\)/.exec(element instanceof HTMLElement ? element.style.backgroundImage : "")?.[1];
        return source || "";
    }).filter((source) => source !== "");
    if (sources.length === 0) {
        return Promise.resolve(html);
    }
    const decoded = sources.map((source) => {
        const image = new Image();
        image.src = source;
        return image.decode().catch(() => undefined);
    });
    const waited = new Promise((resolve) => window.setTimeout(resolve, DETAIL_ARTWORK_WAIT_MS));

    return Promise.race([Promise.all(decoded), waited]).then(() => html);
}

/**
 * Lets go of a settled request's abort controller, unless a newer request holds it.
 *
 * @param {number} requestId
 */
function settleDetailRequest(requestId) {
    if (requestId === appState.activeDetailRequestId) {
        appState.activeDetailAbortController = null;
    }
}

/**
 * Opens a file's details by its id, which a click on a grid row, a comparison row in the
 * sheet and one checked file all do. The file loads into the panel, and the table's filters,
 * scroll and selection stay as they are. Opening clears the row focus, so a caller that
 * highlights the row focuses it after. The file already open in a shown panel does not load
 * again.
 *
 * @param {number} fileId
 * @param {{keepSheet?: boolean}} [options] a file opened from the sheet keeps the sheet open
 */
function openDetailForFile(fileId, options = {keepSheet: true}) {
    const content = document.getElementById("media-detail-panel");
    if (!content || (String(fileId) === String(appState.activeDetailRowId) && !content.hidden)) {
        return;
    }

    // The file belongs to the title the panel shows, so the title stays the active one.
    clearSelectedRow();
    appState.activeDetailRowId = fileId;
    fetchFileDetail(content, "/media/" + encodeURIComponent(String(fileId)) + "/detail", options);
}

/**
 * Fetches a file's detail partial into the panel and shows it. The caller has already marked
 * which file the panel shows.
 *
 * @param {HTMLElement} content the #media-detail-panel element
 * @param {string} url
 * @param {{keepSheet?: boolean}} [options]
 */
function fetchFileDetail(content, url, options = {}) {
    const {requestId, signal} = beginDetailRequest();
    let timedOut = false;
    const timeoutHandle = window.setTimeout(() => {
        if (requestId !== appState.activeDetailRequestId) {
            return;
        }
        timedOut = true;
        abortActiveDetailRequest();
    }, DETAIL_REQUEST_TIMEOUT_MS);

    activeDetailUrl = url;
    // Switch to the details panel. Content already in the panel stays visible while the new
    // fetch runs, so there is no layout shift and no blank frame.
    updatePanelLayout("details");
    content.classList.add("is-loading");

    fetchDetailHtml(url, signal)
        .then((html) => {
            if (requestId !== appState.activeDetailRequestId) {
                return;
            }
            content.classList.remove("is-loading");
            content.innerHTML = html;
            // The detail partial holds SSE markup, so reprocessing the root reopens a
            // long-lived stream on a rapid row swap. Only a marked, self-contained HTMX
            // control such as the title details icon is activated.
            processDetailHtmxMounts(content, options);
            if (typeof content.focus === "function") {
                content.focus();
            }
        })
        .catch((error) => {
            if (requestId !== appState.activeDetailRequestId) {
                return;
            }
            if (isAbortError(error) && !timedOut) {
                return;
            }
            content.classList.remove("is-loading");
            if (timedOut) {
                showDetailPanelError(content, "time", "The details took too long to load. Click the row again.");
            } else {
                showDetailPanelError(content, "error-alert", "Failed to load media panel.");
            }
            detailLog.debug("Detail request failed.", {
                message: String(error?.message || error || "Unknown error"), timedOut, url,
            });
        })
        .finally(() => {
            window.clearTimeout(timeoutHandle);
            settleDetailRequest(requestId);
        });
}

/** The URL the open panel was fetched from, which reloadDetailPanel() fetches again. */
let activeDetailUrl = "";

/**
 * Closes the detail and lets the panel choose its view again. The sheet follows that view, so
 * with Keep Open on it stays open as the library's drawer or the selection's sheet.
 */
function closeDetailPanel() {
    activeDetailUrl = "";
    appState.activeDetailRequestId += 1;
    abortActiveDetailRequest();
    appState.activeDetailTitleId = null;
    const content = document.getElementById("media-detail-panel");
    if (content) {
        content.classList.remove("is-loading");
        content.innerHTML = "";
    }
    clearSelectedRow();
    // Resolve the panel automatically, so an active checkbox selection keeps the actions
    // panel visible.
    updatePanelLayout();
}

function clearDetailSelectionForTableReload() {
    activeDetailUrl = "";
    appState.activeDetailRequestId += 1;
    abortActiveDetailRequest();
    appState.activeDetailTitleId = null;
    clearSelectedRow();

    const content = document.getElementById("media-detail-panel");
    if (content) {
        content.classList.remove("is-loading");
        content.innerHTML = "";
    }

    // In automatic layout the selection band wins while it is due, and the library band
    // returns otherwise.
    updatePanelLayout();
}

/** The folder the title view stands for, so another season of the same title still loads. */
let activeDetailFolder = "";

/** The folder the table is scoped to, which a title view loaded for that scope stands for. */
function currentScopeFolder() {
    return String(/** @type {HTMLInputElement|null} */ (document.getElementById("filter-path"))?.value || "").trim();
}

/**
 * Loads a title into the detail panel.
 *
 * `folder` is the folder the panel stands for, a season folder or the title's own. The server
 * keeps it only when it is under the title, and the panel then shows that folder's files.
 *
 * @param {number|string} titleId
 * @param {string} [folder]
 */
function loadTitleInDetailShell(titleId, folder = "") {
    const content = document.getElementById("media-detail-panel");
    if (!content) {
        headerPanelDebugLog("loadTitleInDetailShell skipped: detail panel missing.", {titleId}, "warn");
        return;
    }

    // Skip when the same title is already loaded for the same folder in the visible panel.
    if (String(titleId) === String(appState.activeDetailTitleId) && folder === activeDetailFolder && !content.hidden) {
        headerPanelDebugLog("loadTitleInDetailShell skipped: same title already visible.", {
            titleId, activeDetailTitleId: appState.activeDetailTitleId,
        });
        return;
    }

    const {requestId, signal} = beginDetailRequest();
    appState.activeDetailTitleId = Number(titleId) || null;
    appState.activeDetailRowId = null;
    clearSelectedRow();
    activeDetailFolder = folder;
    activeDetailUrl = "/title/" + encodeURIComponent(String(titleId)) + "/detail"
        + (folder === "" ? "" : "?folder=" + encodeURIComponent(folder));

    headerPanelDebugLog("loadTitleInDetailShell request start.", {
        titleId, requestId,
    });

    // Show the details panel with its loading overlay in place.
    updatePanelLayout("details");
    content.classList.add("is-loading");

    fetchDetailHtml(activeDetailUrl, signal)
        .then((html) => {
            if (requestId !== appState.activeDetailRequestId) {
                return;
            }
            headerPanelDebugLog("loadTitleInDetailShell request success.", {
                titleId, requestId, htmlLength: String(html || "").length,
            });
            content.classList.remove("is-loading");
            content.innerHTML = html;
            processDetailHtmxMounts(content);
        })
        .catch((error) => {
            if (requestId !== appState.activeDetailRequestId || isAbortError(error)) {
                return;
            }
            headerPanelDebugLog("loadTitleInDetailShell request failed.", {
                titleId, requestId, error: String(error?.message || error || "Unknown error"),
            }, "warn");
            content.classList.remove("is-loading");
            showDetailPanelError(content, "error-alert", "Failed to load title detail.");
        })
        .finally(() => {
            headerPanelDebugLog("loadTitleInDetailShell request settled.", {
                titleId, requestId, isCurrent: requestId === appState.activeDetailRequestId,
            });
            settleDetailRequest(requestId);
        });
}

/**
 * Fetches the open panel again in place, for a change to what it shows that no event reaches,
 * such as an Edit Title Save. The panel keeps its content while the request runs and when the
 * request fails, and focus stays on the control that had it.
 */
function reloadDetailPanel() {
    const content = document.getElementById("media-detail-panel");
    const url = activeDetailUrl;
    if (!content || content.hidden || url === "") {
        return;
    }
    const {requestId, signal} = beginDetailRequest();

    fetchDetailHtml(url, signal)
        .then((html) => {
            if (requestId !== appState.activeDetailRequestId) {
                return;
            }
            // A control in the panel that had focus, such as the title actions menu, has it again.
            const active = document.activeElement;
            const focusedId = active instanceof HTMLElement && content.contains(active) ? active.id : "";
            content.innerHTML = html;
            processDetailHtmxMounts(content, {reload: true});
            if (focusedId !== "") {
                document.getElementById(focusedId)?.focus();
            }
        })
        .catch((error) => {
            if (requestId !== appState.activeDetailRequestId || isAbortError(error)) {
                return;
            }
            detailLog.debug("Detail reload failed.", {message: String(error?.message || error || "Unknown error"), url});
        })
        .finally(() => settleDetailRequest(requestId));
}

/** The live refresh of the open panel: whether one runs, and whether another was asked meanwhile. */
const liveRefresh = {running: false, again: false};

/**
 * Shows in the open panel what is true now, once a live update drew again the row it stands for,
 * as after a sync that changed the selected file's title or that its media manager let go.
 *
 * Only a burst that names the panel's row asks, which is the file the panel shows, the file that
 * replaced it, or for a title's panel a row of that title the grid holds, so a sync that draws
 * thousands of rows asks nothing for the others. One refresh runs at a time, and the bursts that
 * name the row while it runs ask for one more after it, so the panel is asked for once at most
 * for each change and never in a burst.
 *
 * @param {Event} event the `media-rows-redrawn` event of app/row-mutation
 */
function onRowsRedrawn(event) {
    const {ids, replacedBy, leftFolders} = /** @type {CustomEvent<{ids: Set<number>, replacedBy: Map<number, number>, leftFolders?: Set<string>}>} */ (event).detail;
    const fileId = Number(appState.activeDetailRowId) || 0;
    if (fileId > 0) {
        const replacement = replacedBy.get(fileId);
        if (replacement !== undefined && activeDetailUrl !== "") {
            // The file the panel showed is gone, and the one that took its place has its title.
            appState.activeDetailRowId = replacement;
            activeDetailUrl = "/media/" + encodeURIComponent(String(replacement)) + "/detail";
        } else if (!ids.has(fileId)) {
            return;
        }
    } else if (!showsFolderAmong(leftFolders) && !drewRowOfTitle(ids, Number(appState.activeDetailTitleId) || 0)) {
        return;
    }
    refreshDetailPanelLive();
}

/**
 * Whether the panel shows the title of a folder that files left, whose rows the grid may not hold.
 *
 * @param {Set<string> | undefined} folders the folders files left, and every folder above each
 */
function showsFolderAmong(folders) {
    return appState.activeDetailTitleId !== null && activeDetailFolder !== ""
        && folders !== undefined && folders.has(toForwardSlashes(activeDetailFolder).replace(/\/+$/, ""));
}

/**
 * Whether the grid holds a row of this title among the rows a burst drew again.
 *
 * @param {Set<number>} ids
 * @param {number} titleId
 */
function drewRowOfTitle(ids, titleId) {
    const grid = getMediaGrid();
    if (titleId < 1 || !grid) {
        return false;
    }
    for (const id of ids) {
        const index = grid.indexOfId(id);
        if (index >= 0 && Number(grid.rowAt(index)?.attrs?.title_id) === titleId) {
            return true;
        }
    }
    return false;
}

/**
 * Fetches the open panel again and patches it in place.
 *
 * The patch keeps every node the answer leaves the same, so the panel keeps its open tab, its
 * scroll positions, and the focus, and shows no loading state, and a part of the open tab that
 * a fetch of its own filled keeps what it shows until its own fresh copy patches it. A panel the
 * person changed while the request ran, by clicking another row or closing it, takes no answer.
 * A file or title that is no longer in the library closes the panel, as closeDetailPanel() does,
 * because the panel has nothing left to show, and a request that fails keeps what it shows.
 */
function refreshDetailPanelLive() {
    const content = document.getElementById("media-detail-panel");
    const url = activeDetailUrl;
    if (!content || content.hidden || url === "") {
        return;
    }
    if (liveRefresh.running) {
        liveRefresh.again = true;
        return;
    }
    liveRefresh.running = true;
    const requestId = appState.activeDetailRequestId;
    const current = () => url === activeDetailUrl && requestId === appState.activeDetailRequestId && !content.hidden;

    fetch(url, {method: "GET", credentials: "same-origin", headers: {"HX-Request": "true", "X-Requested-With": "XMLHttpRequest"}})
        .then((response) => {
            if (response.status === 404) {
                return null;
            }
            return response.ok ? response.text().then(withArtworkReady) : Promise.reject(new Error("Detail request failed with status " + response.status));
        })
        .then((html) => {
            if (!current()) {
                return;
            }
            if (html === null) {
                // The row that took the focus of the one that went keeps it.
                const focused = getFocusedKey();
                const own = [String(appState.activeDetailRowId ?? ""), "path:" + activeDetailFolder];
                closeDetailPanel();
                if (focused !== "" && !own.includes(focused)) {
                    focusRowKey(focused);
                }
                return;
            }
            patchDetailPanel(content, html);
        })
        .catch((error) => {
            detailLog.debug("Live detail refresh failed.", {message: String(error?.message || error || "Unknown error"), url});
        })
        .finally(() => {
            liveRefresh.running = false;
            if (liveRefresh.again) {
                liveRefresh.again = false;
                refreshDetailPanelLive();
            }
        });
}

/**
 * Patches the panel to a fresh render of it, keeping what the person sees in place.
 *
 * @param {HTMLElement} content the #media-detail-panel element
 * @param {string} html
 */
function patchDetailPanel(content, html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    carrySheetState(content, template.content);
    /** @type {Array<[Element, number, number]>} */
    const scrolled = [];
    content.querySelectorAll("*").forEach((element) => {
        if (element.scrollTop !== 0 || element.scrollLeft !== 0) {
            scrolled.push([element, element.scrollTop, element.scrollLeft]);
        }
    });
    const active = document.activeElement;
    const place = active instanceof HTMLElement && content.contains(active) ? markPlace(active) : null;

    morphChildren(content, template.content, {opaque: FILLED_PART});
    processDetailHtmxMounts(content, {reload: true});

    // Showing a pane again can lay it out at its top, so each place goes back where it was.
    for (const [element, top, left] of scrolled) {
        if (element.isConnected) {
            element.scrollTop = top;
            element.scrollLeft = left;
        }
    }
    neighborOf(place)?.focus({preventScroll: true});
    void refreshFilledParts(content);
}

document.addEventListener("media-rows-redrawn", onRowsRedrawn);

/**
 * Activates the HTMX islands a manually fetched detail partial owns, without reprocessing
 * the partial's SSE root.
 *
 * @param {HTMLElement} content
 * @param {{reload?: boolean, keepSheet?: boolean}} [options] a reload of the same row, or a
 *   file opened from the sheet, keeps the sheet as it was
 * @returns {void}
 */
function processDetailHtmxMounts(content, options = {}) {
    // The sheet closes on a new row unless Keep open is on, and reopens at the last tab.
    initMediaPanelSheet(content, options);
    // The title tag lane renders with the panel, so it is fitted before the first paint.
    watchTitleTagLanes();
    initTooltipChips();

    if (!window.htmx || typeof window.htmx.process !== "function") {
        return;
    }
    content.querySelectorAll("[data-detail-htmx-mount]").forEach((mount) => {
        window.htmx.process(mount);
    });
}

function maybeLoadScopedTitleDetail() {
    headerPanelDebugLog("maybeLoadScopedTitleDetail entered.", {
        selectionCount: getSelectionCount(), activeDetailRowId: appState.activeDetailRowId,
    });
    if (getSelectionCount() > 0) {
        headerPanelDebugLog("maybeLoadScopedTitleDetail skipped: rows selected.");
        return;
    }
    if (appState.activeDetailRowId !== null) {
        headerPanelDebugLog("maybeLoadScopedTitleDetail skipped: row detail active.", {
            activeDetailRowId: appState.activeDetailRowId,
        });
        return;
    }
    // Always probe. activeTitleId is gone, and what the panel displays is an observation.
    headerPanelDebugLog("maybeLoadScopedTitleDetail probing the path filter's title.");
    const lookupRequestSeq = appState.tableScopeLookupRequestSeq + 1;
    appState.tableScopeLookupRequestSeq = lookupRequestSeq;
    resolveScopeTitleId(currentScopeFolder())
        .then((resolvedTitleId) => {
            if (lookupRequestSeq !== appState.tableScopeLookupRequestSeq) {
                headerPanelDebugLog("maybeLoadScopedTitleDetail probe ignored: stale lookup seq.", {
                    lookupRequestSeq, currentLookupRequestSeq: appState.tableScopeLookupRequestSeq,
                });
                return;
            }
            if (!resolvedTitleId || getSelectionCount() > 0 || appState.activeDetailRowId !== null) {
                headerPanelDebugLog("maybeLoadScopedTitleDetail probe did not load detail.", {
                    resolvedTitleId, selectionCount: getSelectionCount(), activeDetailRowId: appState.activeDetailRowId,
                });
                return;
            }
            headerPanelDebugLog("maybeLoadScopedTitleDetail resolved single title.", {
                resolvedTitleId,
            });
            loadTitleInDetailShell(Number(resolvedTitleId), currentScopeFolder());
        })
        .catch(() => {
            headerPanelDebugLog("maybeLoadScopedTitleDetail probe failed.", null, "warn");
        });
}

/**
 * The title whose folder a path is, or null. A path the database does not hold queues a
 * scoped scan unless `scan` is off, as it is for the folders above a path filter, which
 * are only asked whether they are a title's.
 *
 * @param {string} pathValue
 * @param {{scan?: boolean}} [options]
 */
function lookupTitleIdByPath(pathValue, {scan = true} = {}) {
    const normalizedPath = normalizeAutoScanPath(pathValue);
    if (!isPathInput(normalizedPath) || normalizedPath.length < 3) {
        return Promise.resolve(null);
    }
    if (appState.titleByPathCache.has(normalizedPath)) {
        return Promise.resolve(appState.titleByPathCache.get(normalizedPath));
    }

    return requestJson("/ui/title-by-path?path=" + encodeURIComponent(normalizedPath), {method: "GET", headers: {"X-Requested-With": "XMLHttpRequest"}})
        .then(lookupJson)
        .then((json) => {
            const resolvedTitleId = (json?.ok && Array.isArray(json.data) && json.data.length > 0)
                ? Number(json.data[0].id || 0)
                : 0;
            const cachedValue = resolvedTitleId > 0 ? resolvedTitleId : null;
            const missing = json?.ok && json.path_exists === false;
            // A miss asked without its scan is not kept, so asking for the path itself
            // later still queues the scan.
            if (scan || !missing) {
                appState.titleByPathCache.set(normalizedPath, cachedValue);
            }
            // A path the database does not hold queues a scoped scan, so its rows are
            // materialized from disk and the mediainfo and Servarr stages can run.
            if (scan && missing) {
                queueAutoScanForPath(normalizedPath, "title-by-path-miss");
            }
            return cachedValue;
        })
        .catch(() => {
            appState.titleByPathCache.set(normalizedPath, null);
            return null;
        });
}

/**
 * The title whose folder the path filter is, or holds: the filter's own folder or one of
 * the SCOPE_TITLE_DEPTH folders above it, the nearest first. With no path filter there is
 * none.
 *
 * @param {string} scope the path filter
 * @returns {Promise<number|null>}
 */
function resolveScopeTitleId(scope) {
    const paths = [];
    for (let path = normalizeAutoScanPath(scope); paths.length <= SCOPE_TITLE_DEPTH && isPathInput(path) && path.length >= 3; path = deriveParentPathFromFilePath(path)) {
        paths.push(path);
    }
    if (paths.length === 0) {
        return Promise.resolve(null);
    }
    return Promise.all(paths.map((path, level) => lookupTitleIdByPath(path, {scan: level === 0})))
        .then((titleIds) => titleIds.find((id) => Number(id) > 0) ?? null);
}

/**
 * Opens a hit picked in the top search: its title, with an episode or a track selected inside
 * it, or the hit's folder when it has no title.
 *
 * @param {number|string|null} titleId
 * @param {string} titlePath the title's folder, or the hit's own folder when it has no title
 * @param {string} titleName
 * @param {{fileId?: number, filePath?: string}} [select] the file to select inside the title
 */
function selectSuggestionTitle(titleId, titlePath, titleName, select = {}) {
    // An empty titlePath has nothing to navigate to.
    if (!titlePath) {
        return;
    }

    hideTopSearchSuggestions();

    // A title opens whatever Search Only Current Library and Folder says, and the picked title
    // replaces the typed query. The path is trusted, because it is the hit's own title_path out of the
    // database, so it is exempt from the nav bar's allow-list for typed input. A title whose
    // library path was removed is still in the index and still offered by search, and refusing
    // to open it makes the click do nothing.
    const id = Number(titleId || 0);
    if (id > 0) {
        pathNavOpenTitle(id, titleName, titlePath, select);
        return;
    }
    pathNavJumpTo(titlePath, "title", {trusted: true});
}

/** @type {number|null} */
let _pathTitleLookupTimer = null;
/** @type {number|null} */
let _pathAutoScanTimer = null;
/** The path the pending auto-scan timer is for, before its request is posted. */
let _pathAutoScanTimerPath = "";
let _lastPathCommit = {path: "", at: 0};
const _queuedPathScans = new Set();
const _inflightPathScans = new Set();

/** @param {string} filePath */
function deriveParentPathFromFilePath(filePath) {
    const normalized = toForwardSlashes(String(filePath || "")).trim().replace(/\/+$/, "");
    if (!normalized) {
        return "";
    }
    const slash = normalized.lastIndexOf("/");
    if (slash <= 0) {
        return "";
    }
    return normalized.slice(0, slash);
}

/** @param {string} pathValue */
function normalizeAutoScanPath(pathValue) {
    return String(pathValue || "").trim().replace(/\\/g, "/").replace(/\/+$|\\+$/g, "");
}

/**
 * Rerenders the media table's empty-state overlay when it is already showing.
 *
 * It swaps a stale scanning message for an error, or the reverse, without making the overlay
 * appear while rows are on screen.
 */
function refreshScanOverlayIfVisible() {
    const overlay = document.getElementById("media-table-overlay");
    if (overlay && overlay.classList.contains("is-visible")) {
        showEmptyOverlay();
    }
}

/** @param {string} pathValue @param {string} [reason] */
function queueAutoScanForPath(pathValue, reason = "path-db-miss") {
    const normalizedPath = normalizeAutoScanPath(pathValue);
    if (!isPathInput(normalizedPath) || normalizedPath.length < 5) {
        pathScanLog.debug("queueAutoScanForPath skip: invalid/non-path value.", {pathValue, normalizedPath, reason});
        return;
    }
    if (_queuedPathScans.has(normalizedPath) || _inflightPathScans.has(normalizedPath)) {
        pathScanLog.debug("queueAutoScanForPath skip: already queued/inflight.", {
            normalizedPath, reason, queued: _queuedPathScans.has(normalizedPath), inflight: _inflightPathScans.has(normalizedPath),
        });
        return;
    }

    pathScanLog.debug("queueAutoScanForPath schedule.", {normalizedPath, reason});
    _queuedPathScans.add(normalizedPath);
    // Tell the overlays that a path scan is pending, so the loading and empty-state
    // overlays report a scan rather than a load.
    appState._pendingScanPath = normalizedPath;
    // Clear a stale error from an earlier failed attempt, so the overlay reports the scan
    // rather than keeping the old error visible.
    appState._pendingScanError = null;
    refreshScanOverlayIfVisible();
    window.clearTimeout(_pathAutoScanTimer ?? undefined);
    // The debounce timer is global and the last path wins, while _queuedPathScans is per
    // path. Canceling a pending timer for another path drops that path's request while
    // leaving it marked as queued, so it can never be scanned again for the life of the
    // page. Unqueue the superseded path, so a later visit retries it.
    if (_pathAutoScanTimerPath !== "" && _pathAutoScanTimerPath !== normalizedPath) {
        _queuedPathScans.delete(_pathAutoScanTimerPath);
    }
    _pathAutoScanTimerPath = normalizedPath;
    _pathAutoScanTimer = window.setTimeout(() => {
        _pathAutoScanTimerPath = "";
        _inflightPathScans.add(normalizedPath);
        pathScanLog.debug("queueAutoScanForPath POST /ui/media/scan-path.", {normalizedPath, reason});
        requestJson("/ui/media/scan-path", {form: {path: normalizedPath}})
            // The body is parsed whatever the status, because a 4xx carries the reason,
            // such as a path that is not on disk, rather than a generic failure.
            .then((result) => result.ok ? result.data : {ok: false, error: result.message})
            .then((json) => {
                pathScanLog.debug("queueAutoScanForPath response.", {normalizedPath, reason, ok: Boolean(json?.ok), json});
                if (!json?.ok) {
                    pathScanLog.debug("Auto path scan skipped or failed.", {
                        path: normalizedPath, reason, error: json?.error,
                    });
                    // The scan was refused, so clear the pending path and report why, or the
                    // overlay reports a scan for a path that never resolves.
                    appState._pendingScanPath = null;
                    appState._pendingScanError = {path: normalizedPath, message: extractErrorMessage(json, "The scan could not be started.")};
                    refreshScanOverlayIfVisible();
                    return;
                }

                pathScanLog.debug("Auto path scan dispatched.", {
                    path: normalizedPath, reason, jobId: json.data?.job_id,
                });
                triggerSidebarScanRefresh(false, "auto-path-scan");
            })
            .catch((error) => {
                pathScanLog.debug("Auto path scan request failed.", {
                    path: normalizedPath, reason, error: String(error),
                });
                // The request itself failed on the network or on parsing, so clear the
                // pending path or the overlay keeps reporting a scan.
                appState._pendingScanPath = null;
                appState._pendingScanError = {path: normalizedPath, message: "The scan request failed. Check your connection and try again."};
                refreshScanOverlayIfVisible();
            })
            .finally(() => {
                _inflightPathScans.delete(normalizedPath);
                // Allow a retry for this path when the earlier scan was queued, failed, or
                // finished before the metadata and Servarr enrichment did.
                _queuedPathScans.delete(normalizedPath);
            });
    }, 450);
}

/** @param {string} pathValue */
function handlePathTitleLookup(pathValue) {
    window.clearTimeout(_pathTitleLookupTimer ?? undefined);
    if (!isPathInput(pathValue) || pathValue.trim().length < 5) {
        pathScanLog.debug("handlePathTitleLookup skip: invalid/non-path value.", {pathValue});
        return;
    }
    pathScanLog.debug("handlePathTitleLookup schedule lookup.", {pathValue});
    _pathTitleLookupTimer = window.setTimeout(() => {
        requestJson("/ui/title-by-path?path=" + encodeURIComponent(pathValue.trim()), {method: "GET", headers: {"X-Requested-With": "XMLHttpRequest"}})
            .then(lookupJson)
            .then((json) => {
                const pathExistsInDb = Boolean(json?.ok && json.path_exists);
                pathScanLog.debug("title-by-path response.", {
                    pathValue, ok: Boolean(json?.ok), pathExistsInDb, resultCount: Array.isArray(json?.data) ? json.data.length : null, json,
                });
                if (!json?.ok || !Array.isArray(json.data) || json.data.length === 0) {
                    // The path resolves to no single title, so clear the detail panel.
                    closeDetailPanel();
                    if (!pathExistsInDb) {
                        pathScanLog.debug("title-by-path miss + path not in DB => queue scan.", {pathValue});
                        // The database does not hold the path, so queue a scoped scan and
                        // let its rows be materialized from disk.
                        queueAutoScanForPath(pathValue, "title-by-path-miss");
                    } else {
                        pathScanLog.debug("title-by-path miss but path exists in DB => skip scan.", {pathValue});
                    }
                    return;
                }
                const match = json.data[0];
                const titleId = match.id;
                if (!titleId) {
                    return;
                }
                // The database holds the path, so load what is there and queue no scan.
                // Clear the library filter, so an unrelated library scope does not hide the
                // resolved file.
                const libraryInput2 = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
                if (libraryInput2) {
                    libraryInput2.value = "";
                    renderLibraryPresetSelect();
                }
                const activePathFilter = normalizeAutoScanPath(String(/** @type {HTMLInputElement|null} */ (document.getElementById("filter-path"))?.value || ""));
                const lookupPath = normalizeAutoScanPath(pathValue);
                const lookupPathAlreadyActive = lookupPath !== "" && activePathFilter === lookupPath;
                // Tree view navigates by path, so a title lookup does not refetch the table,
                // which would reset the tree and expand it twice.
                if (isTreeMode()) {
                    loadTitleInDetailShell(Number(titleId));
                    return;
                }

                // Entering a path has already called submitFilters(). With the same path
                // filter still active, another fetch here is a duplicate and flickers the
                // panel.
                if (lookupPathAlreadyActive) {
                    return;
                }
                fetchTable();
            })
            .catch(() => {
            });
    }, 600);
}

/** @param {string} pathValue @param {string} [reason] */
function commitPathSearch(pathValue, reason = "manual") {
    const normalizedPath = normalizeAutoScanPath(pathValue);
    if (!isPathInput(normalizedPath) || normalizedPath.length < 5) {
        pathScanLog.debug("commitPathSearch skip: invalid/non-path value.", {pathValue, normalizedPath, reason});
        return false;
    }

    const now = Date.now();
    if (_lastPathCommit.path === normalizedPath && (now - _lastPathCommit.at) < 900) {
        pathScanLog.debug("commitPathSearch skip: duplicate throttled.", {normalizedPath, reason, sinceMs: now - _lastPathCommit.at});
        return false;
    }
    _lastPathCommit = {path: normalizedPath, at: now};
    pathScanLog.debug("commitPathSearch accepted.", {normalizedPath, reason});

    // Show the committed path in path-nav-input.
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (pathNavInput) {
        pathNavInput.value = normalizedPath;
    }

    // top-search stays clear, because a path lives in path-nav-input.
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    if (input?.value === normalizedPath) {
        // A path typed into top-search moves to path-nav.
        input.value = "";
    }

    pathNavRecordRecentPath(normalizedPath);

    handlePathTitleLookup(normalizedPath);
    submitFilters();
    return true;
}

/**
 * Forgets the file the panel shows and takes the highlight off its row. The highlight belongs
 * to app/row-focus, and a checked row keeps its own check mark, which is the selection model's.
 */
function clearSelectedRow() {
    clearRowFocus();
    appState.activeDetailRowId = null;
}

/**
 * Takes the next image off a backdrop probe's `data-backdrop-next` list, or null once the list
 * is empty or unreadable. The probe keeps the rest for its next failure.
 *
 * @param {HTMLElement} probe
 * @returns {{url: string, look: string}|null}
 */
export function nextBackdropImage(probe) {
    let rest;
    try {
        rest = JSON.parse(probe.dataset.backdropNext || "[]");
    } catch {
        rest = [];
    }
    const queue = Array.isArray(rest) ? rest.filter((item) => item && typeof item.url === "string" && item.url !== "") : [];
    const next = queue.shift();
    probe.dataset.backdropNext = JSON.stringify(queue);
    if (!next) {
        return null;
    }

    return {url: next.url, look: typeof next.look === "string" ? next.look : "art"};
}

/** @type {import("app/escape-layers").EscapeLayer|null} */
let detailEscapeLayer = null;

/**
 * Leaves the detail for the library band, from the band's close button or Escape. A detail
 * that shows the one checked file unchecks it too, or the panel would show the file again.
 */
function backToLibrary() {
    detailEscapeLayer?.release();
    detailEscapeLayer = null;
    if (getSelectionCount() > 0) {
        clearSelection();
    }
    closeDetailPanel();
}

// While the detail shows, Escape takes the panel back to the library once nothing is open over
// it, as it clears the selection while the selection band shows.
document.addEventListener("media-panel:layout", (event) => {
    if (/** @type {CustomEvent} */ (event).detail?.layout !== "details") {
        detailEscapeLayer?.release();
        detailEscapeLayer = null;
        return;
    }
    if (!detailEscapeLayer?.isOpen()) {
        detailEscapeLayer = pushLayer({dismiss: backToLibrary, element: document.getElementById("media-detail-panel"), background: true});
    }
});

// One selected file shows its own details, as app/panel-layout asks, and so does a
// comparison row in the sheet, which app/media-panel-sheet sends with `reveal`. A selected
// file the grid does not hold keeps the panel as it is.
document.addEventListener("media-panel:show-file", (event) => {
    const detail = /** @type {CustomEvent} */ (event).detail;
    const fileId = Number(detail?.fileId) || 0;
    if (fileId <= 0) {
        return;
    }
    if (detail?.reveal) {
        openDetailForFile(fileId);
        return;
    }
    const grid = getMediaGrid();
    if (grid && grid.indexOfId(fileId) >= 0) {
        openDetailForFile(fileId, {});
    }
});

// The Mercure-driven scan-completion listener. When a scan-family task status changes over
// SSE and an auto-scan is pending, it debounces for a few seconds after the last event and
// then reloads the table. /ui/tasks is not consulted, because the scan job does not
// reliably appear in its response.
/** @type {number|null} */
let _scanSubmitTimer = null;
document.body.addEventListener("scan-state-changed", () => {
    if (!appState._pendingScanPath) {
        return;
    }
    if (_scanSubmitTimer !== null) {
        window.clearTimeout(_scanSubmitTimer);
    }
    _scanSubmitTimer = window.setTimeout(() => {
        _scanSubmitTimer = null;
        if (!appState._pendingScanPath) {
            return;
        }
        submitFilters();
    }, 4000);
});

// A stream that opens replays nothing, so a scan of one folder that finished before the page
// was listening, which a folder of a few files does within two seconds of the page opening at
// it, sent its scan-state-changed pushes to nobody, and the overlay said "Scanning…" for good.
// The table is read once when the stream opens while a path scan is pending. A scan still
// running then leaves the table empty and the overlay as it is, and its own push follows.
onMercureOpen(() => {
    if (appState._pendingScanPath) {
        submitFilters();
    }
});

// The panel's pictures. Each one the server was too busy to send is asked for again by
// app/picture-retry, hidden while it waits, and falls back once the server says no source holds
// it. A header's
// artwork falls back to a second image when the first cannot be fetched, through a probe that is
// a hidden `<img>`, because `error` is the only event that says a URL did not resolve and a
// background-image raises none.
//
// `error` does not bubble, so app/actions takes it in the capture phase.
registerActions({
    "detail-panel.back": () => backToLibrary(),
    "detail-panel.cast-photo-fallback": (element) => {
        if (element instanceof HTMLImageElement && askPictureAgain(element)) {
            return;
        }
        element.hidden = true;
    },
    // A poster the artwork proxy could not serve becomes the empty frame a title with no poster
    // has, rather than the browser's broken image: on the band, on the library's shelf, on its
    // peek card, and in Metadata Matches, where a candidate's frame names its own icon in
    // `data-empty-icon`. The enlarged copy on the band waits with it.
    // A season's or an episode's poster that fails falls back to the title's once.
    "detail-panel.poster-fallback": (element) => {
        const enlarged = element.parentElement?.querySelector(".chip-tooltip-image");
        if (element instanceof HTMLImageElement
            && askPictureAgain(element, {alongside: enlarged instanceof HTMLImageElement ? [enlarged] : []})) {
            return;
        }
        const fallback = element instanceof HTMLImageElement ? String(element.dataset.fallbackSrc || "") : "";
        if (fallback !== "") {
            delete element.dataset.fallbackSrc;
            element.src = fallback;
            if (enlarged instanceof HTMLImageElement) {
                enlarged.src = fallback;
            }
            return;
        }
        const frame = element.closest(".media-panel-poster");
        if (!(frame instanceof HTMLElement)) {
            element.hidden = true;
            return;
        }
        frame.classList.add("media-panel-poster--empty");
        frame.setAttribute("aria-hidden", "true");
        frame.innerHTML = iconHtml(frame.dataset.emptyIcon || (frame.matches(".media-panel-poster--square, [data-album]") ? "album-type" : "title"));
    },
    // A backdrop image that fails hands the backdrop to the next one in `data-backdrop-next`,
    // until one loads. A poster is drawn blurred and the placeholder as it is, which the
    // backdrop's stylesheet keys on `data-backdrop`.
    "detail-panel.header-fallback": (element) => {
        const header = element.parentElement;
        if (!(element instanceof HTMLImageElement) || !(header instanceof HTMLElement)) {
            return;
        }
        if (askPictureAgain(element, {loaded: (url) => {
            header.style.backgroundImage = `url(${url})`;
        }})) {
            return;
        }
        const next = nextBackdropImage(element);
        if (next === null) {
            header.style.backgroundImage = "";
            delete header.dataset.backdrop;
            element.remove();
            return;
        }
        header.style.backgroundImage = `url(${next.url})`;
        if (next.look === "art") {
            delete header.dataset.backdrop;
        } else {
            header.dataset.backdrop = next.look;
        }
        element.src = next.url;
    },
});

export {
    clearDetailSelectionForTableReload,
    closeDetailPanel,
    commitPathSearch,
    deleteSelectedColumnPreset,
    deriveParentPathFromFilePath,
    duplicateSelectedColumnPreset,
    getActiveColumnBuilderPresetId,
    handlePathTitleLookup,
    loadTitleInDetailShell,
    lookupTitleIdByPath,
    maybeLoadScopedTitleDetail,
    normalizeAutoScanPath,
    onColumnPresetChange,
    openColumnBuilderFromSelect,
    openDetailForFile,
    postForm,
    processDetailHtmxMounts,
    queueAutoScanForPath,
    reloadDetailPanel,
    resolveScopeTitleId,
    saveColumnPreset,
    selectSuggestionTitle,
};
