/**
 * The page-wide event wiring: the document-level click handlers, the HTMX
 * lifecycle hooks, and the live row updates the task stream drives.
 *
 * The HTMX hooks reparse the bootstrap after a table swap, rebind the table's own listeners
 * and reapply the selection, and the task listeners draw a row's status lane from a per-file event
 * and settle the rows a run left waiting when it ends. Escape belongs to
 * app/escape-layers, where each surface puts itself while it is open.
 */

import {requestJson} from "app/json-request";
import {createLogger} from "app/debug";
import {registerActions} from "app/actions";
import {openMediaPanelAwaitingFiles, parseBootstrap, toggleDetailShell} from "app/bootstrap";
import {flashAddedColumn, redrawToggledHighlights} from "app/header-columns";
import {wireContextMenuEvents, wireCtxDialogHtmxEvents, wireDeclarativeModalBackdropDismiss} from "app/context-menus";
import {extractErrorMessage, headerPanelDebugLog, initDiagnosticsBridge, isolate, liveUpdateLog, mediaTableUrl} from "app/core";
import {maybeLoadScopedTitleDetail, openDetailForFile, showDetailPanelError} from "app/detail-panel";
import {getTaskDefByKey, openTaskPicker, renderPinnedTasksStrip} from "app/task-picker";
import {
    cancelFilterAutoApply,
    clearFilterAndSubmit,
    initMediaTablePersistence,
    initMediaFilterAutoApply,
    initPopStateHandler,
    initViewToggleButtons,
} from "app/filters";
import {initScanLibrariesMenu, triggerSidebarScanRefresh} from "app/media-table-scan";
import {refreshSelectionBand, updatePanelLayout} from "app/panel-layout";
import {updateTaskActivityProgress} from "app/task-activity-refresh";
import {hideTopSearchSuggestions, initTopSearchDismissal, openTopSearchTitle, runTopSearch, showTopSearchSuggestionsIfReady} from "app/top-search";
import {initMercureHook} from "app/mercure";
import {initLibraryView} from "app/library-view";
import {initPathNavBar, pathNavOnNavigated, pathNavRenderCrumbs} from "app/path-nav";
import {clearTitlePlace, getTitlePlace, setTitlePlace, titlePlaceHistoryEntry} from "app/title-place";
import {collectShareableUrlParams, followShownColumnPreset} from "app/control-registry";
import {normalizeServerPath} from "app/client-paths";
import {collectFilterParams, dispatchLibraryPanelRefresh, renderColumnPresetSelect, renderFilterPresetSelect} from "app/presets";
import {renderStylePresetSelect} from "app/style-builder";
import {initPreviewOnDblClick} from "app/preview-modals";
import {applySelectionClasses, clearSelection, clearSelectionForTerminalJob, initRowSelectionEvents} from "app/row-selection";
import {initGridRowMutations, refreshActiveTaskResultRows} from "app/row-mutation";
import {toast} from "app/toast";
import {
    applyRowStatus,
    initRowLaneActions,
    initSidebarScanDiagnostics,
    laneRowForFile,
    nameRunOnRows,
    settleRowsOfEndedRun,
    storeLatestJobState,
    trackRowScopedJobId,
} from "app/row-status";
import {
    initMediaTableHeaderInteractions,
    installGridColumnFit,
    refreshEmptyOverlayIfShown,
    rememberTableHorizontalScroll,
    restoreTableHorizontalScroll,
    restoreTableScroll,
    setMediaTableLoading,
    showEmptyOverlay,
} from "app/table-layout";
import {isTreeMode} from "app/tree-view";
import {getMediaGrid, initMediaGrid, onMediaGrid, rowFocusKey} from "app/media-grid";
import {focusRowKey} from "app/row-focus";
import {installGridSelection} from "app/grid-selection";
import {installGridPending, settleHeldRuns, settleRun} from "app/grid-pending";
import {installDiskCheck} from "app/disk-check";
import {startFolderSort} from "app/folder-sort";
import {installFolderValues} from "app/folder-values";
import {installCopyRows} from "app/copy-rows";
import {installGridMirror} from "app/grid-mirror";
import {installGridTooltips} from "app/grid-tooltips";
import {initGridFolders} from "app/grid-folders";
import {initGridTree} from "app/grid-tree";
import {installPostersGrid} from "app/posters-grid";
import {installTitleLanes} from "app/title-lanes";
import {prepareTableSort} from "app/table-sort";
import {restorePostersPlace, startPostersStrip} from "app/posters-view";
import {initFolderTaskTotals, noteFolderTaskJobProgress, renderFolderTaskTotals, trackFolderTaskJob} from "app/folder-task-totals";
import {appState} from "app/state";


const pathScanLog = createLogger("path-scan", "Path lookup and scan dispatch");

function wireGlobalEvents() {
    wireDeclarativeModalBackdropDismiss();

    const runTaskBtn = document.getElementById("actions-run-task-btn");
    if (runTaskBtn) {
        runTaskBtn.addEventListener("click", () => void openTaskPicker());
    }

    // The suggestion item click handler.
    document.addEventListener("click", (event) => {
        const btn = event.target instanceof Element
            ? event.target.closest('[data-action="select-suggestion-title"]')
            : null;
        if (!btn) {
            return;
        }
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            cancelFilterAutoApply();
            return;
        }
        event.preventDefault();
        openTopSearchTitle(btn);
    });

    // A click on the search row does what pressing Enter on it does.
    document.addEventListener("click", (event) => {
        const btn = event.target instanceof Element
            ? event.target.closest('[data-action="search-all"]')
            : null;
        if (!btn) {
            return;
        }
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            cancelFilterAutoApply();
            return;
        }
        event.preventDefault();
        runTopSearch();
    });

    // The scan-this-path suggestion dispatches a scan-update task scoped to the
    // typed path. The page already subscribes to the media-rows topic, so the scan's file
    // events flow into the rows as the scan progresses.
    document.addEventListener("click", (event) => {
        const btn = event.target instanceof Element
            ? event.target.closest('[data-action="scan-this-path"]')
            : null;
        if (!btn) {
            return;
        }
        event.preventDefault();
        const path = btn.getAttribute("data-path") || "";
        if (!path) {
            return;
        }
        pathScanLog.debug("scan-this-path suggestion clicked.", {path});

        /** @type {HTMLButtonElement} */ (btn).disabled = true;
        btn.classList.add("is-loading");
        pathScanLog.debug("scan-this-path POST /ui/media/scan-path.", {path});
        void requestJson("/ui/media/scan-path", {form: {path: path}}).then((result) => result.ok ? result.data : {ok: false, error: result.message}).then((json) => {
            pathScanLog.debug("scan-this-path response.", {path, ok: Boolean(json?.ok), json});
            if (!json?.ok) {
                pathScanLog.debug("Scan-this-path dispatch failed.", {path, error: json?.error});
                toast.error(extractErrorMessage(json));
                /** @type {HTMLButtonElement} */ (btn).disabled = false;
                btn.classList.remove("is-loading");
                return;
            }
            pathScanLog.debug("Scan-this-path dispatched.", {path, jobId: json.data?.job_id});
            // The page stays where it is, because the button names a scan and not a place. The
            // toast beside the search box says the scan started, and its button opens the folder
            // in the Media Table, whose folder row lights up as the scan publishes its events.
            /** @type {HTMLButtonElement} */ (btn).disabled = false;
            btn.classList.remove("is-loading");
            hideTopSearchSuggestions();
            toast.success("Tabularr is scanning " + isolate(lastPathName(path)) + ".", {
                anchor: document.getElementById("top-search"),
                action: {label: "Open in Media Table", onClick: () => window.location.assign(mediaTablePathUrl(path))},
            });
        }).catch((error) => {
            pathScanLog.debug("Scan-this-path network error.", {error: String(error)});
            /** @type {HTMLButtonElement} */ (btn).disabled = false;
            btn.classList.remove("is-loading");
        });
    });

    // A scan that moved while live updates were down sent its pushes to nobody, so the sidebar's
    // scan activity is read once more.
    document.body.addEventListener("live-updates-opened", () => {
        if (document.getElementById("sidebar-scan-activity")) {
            triggerSidebarScanRefresh(false, "live-updates-opened");
        }
        // A run whose end nobody heard would keep the folders it emptied on the table.
        settleHeldRuns();
    });

    window.addEventListener("task-progress-event", (event) => {
        const ev = /** @type {CustomEvent} */ (event);
        let payload = ev.detail;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }

        if (!payload || typeof payload !== "object") {
            return;
        }

        const taskKey = String(payload.task_key || "");
        if (document.getElementById("sidebar-scan-activity")) {
            triggerSidebarScanRefresh(false, taskKey !== "" ? `mercure-${taskKey}` : "mercure-task-event");
        }
        if (document.getElementById("task-activity-content")) {
            updateTaskActivityProgress(payload, taskKey !== "" ? `mercure-${taskKey}` : "mercure-task-event");
        }

        const mediaFileId = payload.current_media_file_id ? String(payload.current_media_file_id) : "";
        const payloadTaskJobId = payload.task_job_id ? String(payload.task_job_id) : "";
        liveUpdateLog("task.progress.event", {
            taskKey, status: String(payload.status || ""), mediaFileId: mediaFileId || null, taskJobId: payloadTaskJobId || null, message: payload.message || null,
        });

        // Live updates for the row status lane. A running event names the file in flight, and that
        // file's row runs. Every other row of the run waits for its own events, because nothing
        // else says which files the run has reached. A run's end settles the rows it left waiting.
        {
            const status = String(payload.status || "").toLowerCase();
            // Every terminal job status maps to a terminal row status. An unmapped status
            // gives a null mappedStatus, which applyToRows skips, and the row goes on
            // spinning after the job has finished. completed_with_errors, where the run
            // finished and some items failed, lands on the failure side, which matches
            // settings-database.js's split and the mapping canceled already has.
            const statusMap = {
                queued: "queued", starting: "scanning", running: "scanning", completed: "completed", completed_with_errors: "failed", failed: "failed", canceled: "failed", cancel_requested: "scanning",
            };
            const mappedStatus = (/** @type {Record<string,string>} */ (statusMap))[status] || null;
            const taskJobIdStr = payload.task_job_id ? String(payload.task_job_id) : "";
            // The lane's hover text names the task. The event carries its label, and the
            // definition the page was served with covers an event without one.
            const label = String(payload.task_label || getTaskDefByKey(taskKey)?.label || taskKey);
            const icon = String(payload.task_icon || getTaskDefByKey(taskKey)?.icon || "");

            if (taskJobIdStr) {
                const stored = storeLatestJobState(taskJobIdStr, mappedStatus ?? "", taskKey, label, icon);
                if (stored) {
                    liveUpdateLog("task.progress.latest-state-stored", {
                        taskJobId: taskJobIdStr, mappedStatus, taskKey,
                    });
                } else {
                    liveUpdateLog("task.progress.latest-state-ignored", {
                        taskJobId: taskJobIdStr, mappedStatus, taskKey,
                    });
                }

                // A run that names a file works on the table's files, so its folders report it.
                const runState = {active: mappedStatus !== "completed" && mappedStatus !== "failed"};
                if (mediaFileId !== "") {
                    trackFolderTaskJob(taskJobIdStr, runState);
                } else {
                    noteFolderTaskJobProgress(taskJobIdStr, runState);
                }

                // A run's end settles the rows a rename, a move or a trash marked at its launch.
                if (mappedStatus === "completed" || mappedStatus === "failed") {
                    settleRun(taskJobIdStr);
                }

                if ((mappedStatus === "completed" || mappedStatus === "failed")
                    && clearSelectionForTerminalJob(taskJobIdStr)) {
                    liveUpdateLog("task.selection.reset-on-terminal", {
                        taskJobId: taskJobIdStr, mappedStatus,
                    });
                }
            }

            if (taskJobIdStr) {
                nameRunOnRows(taskJobIdStr, label, icon);
                if (mappedStatus === "completed" || mappedStatus === "failed") {
                    settleRowsOfEndedRun(taskJobIdStr, status);
                } else if (mappedStatus === "scanning" && mediaFileId !== "") {
                    const row = laneRowForFile(mediaFileId);
                    if (row) {
                        applyRowStatus(row, taskJobIdStr, "scanning", {label, icon, logContext: "task.progress.file-in-flight"});
                        trackRowScopedJobId(taskJobIdStr, "task.progress.file-in-flight");
                    }
                }
            }
        }
    });

    // Per-file row status updates from the task engine's file.updated events. The server
    // emits one as each file finishes processing, and this listener draws the row's lane from
    // it rather than waiting for the task-level task.progress event.
    window.addEventListener("task-file-updated-event", (event) => {
        const ev = /** @type {CustomEvent} */ (event);
        let payload = ev.detail;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        if (!payload || typeof payload !== "object") {
            return;
        }

        const mediaFileId = payload.media_file_id ? Number(payload.media_file_id) : 0;
        // The lane follows `lane`, which says what the task did to the file. `status` is
        // the monitor's resolution and reads "evaluated" whether or not the file changed.
        const lane = String(payload.lane || "").toLowerCase();
        const taskJobIdStr = payload.task_job_id ? String(payload.task_job_id) : "";

        if (!mediaFileId) {
            return;
        }

        refreshActiveTaskResultRows(taskJobIdStr, [mediaFileId]);
        // The file's folder may be collapsed or not drawn, and its folder row still reports.
        trackFolderTaskJob(taskJobIdStr);

        const row = laneRowForFile(mediaFileId);
        if (!row) {
            liveUpdateLog("task.file-updated.row-not-found", {mediaFileId, lane}, "warn");
            return;
        }

        applyRowStatus(row, taskJobIdStr, lane, {logContext: "task.file-updated", reason: String(payload.reason || "")});
        if (taskJobIdStr) {
            trackRowScopedJobId(taskJobIdStr, "task.file-updated", mediaFileId);
        }
        liveUpdateLog("task.file-updated.applied", {mediaFileId, lane, taskJobId: taskJobIdStr || null});
    });
}

/**
 * Opens the row the server asked the page to preselect.
 *
 * The server retargets a `path=` that names a file to its parent directory and hands back the
 * filename it stripped, so a request for one file lands in the folder with that file selected
 * and its neighbors still listed. An episode or a track picked from the search dropdown opens
 * that way.
 *
 * The table swap and the page init both call it. A full page load renders the table on the
 * server, so htmx:afterSwap never fires for it and the highlight would be parsed out of the
 * bootstrap and then dropped, which is what a shared episode URL or one clicked from a
 * settings page produces.
 *
 * The grid's held rows are searched, and a match is scrolled to, focused and opened in the
 * detail panel, as a click on it does. A file opened inside its title carries its id, which
 * alone names it, because two folders of a title can hold the same filename. A large title may not hold the file's row yet, so once a miss is final its
 * details open from the id with no row focused.
 *
 * @param {boolean} [final] true when no later rows can bring the file
 * @returns {boolean} true when a row was found and opened, or the file's details opened
 */
function applyPendingFileHighlight(final = false) {
    const target = appState._pendingFileHighlight;
    if (!target) {
        return false;
    }

    const fileId = Number(target.fileId || 0);
    // Without an id, match by filename first and then by full path, skipping the placeholder rows.
    const grid = getMediaGrid();
    /** @type {import("app/grid-blocks").GridRow | null} */
    let match = null;
    for (const row of grid ? grid.heldRows() : []) {
        if (row.kind !== "file" || row.attrs.placeholder) {
            continue;
        }
        if (fileId > 0) {
            if (Number(row.id) === fileId) {
                match = row;
                break;
            }
            continue;
        }
        const fn = String(row.attrs.filename || "").trim();
        const fp = String(row.attrs.file_path || "").trim();
        if (fn === target.filename || fp === target.fullPath || fp.endsWith("/" + target.filename)) {
            match = row;
            break;
        }
    }
    if (!grid || !match) {
        if (!final || fileId < 1) {
            return false;
        }
        appState._pendingFileHighlight = null;
        openDetailForFile(fileId);
        return true;
    }

    appState._pendingFileHighlight = null;
    const index = grid.indexOfId(match.id);
    if (index >= 0) {
        grid.scrollToIndex(index);
    }
    // Opening the details of a file clears the focus, so the focus is set after.
    openDetailForFile(Number(match.id));
    focusRowKey(rowFocusKey(match));

    return true;
}

/**
 * Follows the title place the server resolved for a table fetch, which it names in
 * `X-Media-Table-Title-Place`. A title that moved while the tab was open takes its new
 * folder. A title that no longer exists leaves its folder as a plain path, and the address
 * names the path. The title takes the label the server gives its crumb, which names the
 * title's folder when another title has its name, and the crumbs drawn after the swap show it.
 *
 * @param {XMLHttpRequest|undefined} xhr
 */
function followTitlePlaceHeader(xhr) {
    const raw = xhr && typeof xhr.getResponseHeader === "function"
        ? xhr.getResponseHeader("X-Media-Table-Title-Place") || ""
        : "";
    const place = getTitlePlace();
    if (raw === "" || place === null) {
        return;
    }
    /** @type {{id?: unknown, name?: unknown, path?: unknown, crumb?: unknown}} */
    let resolved;
    try {
        resolved = JSON.parse(raw) || {};
    } catch {
        return;
    }
    const id = Number(resolved.id || 0);
    if (id === 0) {
        clearTitlePlace();
        history.replaceState(history.state, "", mediaTableUrl(collectShareableUrlParams(), ""));
        toast.warning("That title is no longer in the library.");
        return;
    }
    const path = String(resolved.path || "");
    const label = String(resolved.crumb || "");
    const moved = path !== "" && normalizeServerPath(path) !== normalizeServerPath(place.path);
    if (id !== place.id || (!moved && label === place.label)) {
        return;
    }
    setTitlePlace(id, String(resolved.name || place.name), moved ? path : place.path, label);
    if (moved) {
        for (const inputId of ["filter-path", "path-nav-input"]) {
            const input = document.getElementById(inputId);
            if (input instanceof HTMLInputElement) {
                input.value = path;
            }
        }
    }
    const entry = history.state && typeof history.state === "object" ? history.state : {};
    history.replaceState({...entry, ...titlePlaceHistoryEntry()}, "");
}

/**
 * Shows the column preset of the table just swapped in, because the Posters view has one of its
 * own. The page's payload holds the preset the next parse reads.
 */
function followColumnPresetOfTable() {
    const presetId = followShownColumnPreset();
    if (presetId === null) {
        return;
    }
    appState.currentColumnPresetId = presetId;
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.currentColumnPresetId = presetId;
    }
}

// Tree view expand and collapse. These sit outside DOMContentLoaded, so the htmx:afterSwap
// handlers and window.mediaUi can reach them.

function initHtmxHooks() {
    if (window.htmx) {
        const isMediaTableHtmxEvent = (/** @type {*} */ event) => {
            const target = event && event.target instanceof Element ? event.target : null;
            if (target?.id === "media-table-wrapper") {
                return true;
            }

            const detailTarget = event?.detail?.target;
            if (typeof detailTarget === "string" && detailTarget === "#media-table-wrapper") {
                return true;
            }
            if (detailTarget instanceof Element && detailTarget.id === "media-table-wrapper") {
                return true;
            }

            const detailElt = event?.detail?.elt;
            if (detailElt instanceof Element && detailElt.id === "media-table-wrapper") {
                return true;
            }

            const requestTarget = event?.detail?.requestConfig?.target;
            if (typeof requestTarget === "string" && requestTarget === "#media-table-wrapper") {
                return true;
            }
            if (requestTarget instanceof Element && requestTarget.id === "media-table-wrapper") {
                return true;
            }

            return false;
        };

        const isLibraryPanelLoaderHtmxEvent = (/** @type {*} */ event) => {
            const target = event && event.target instanceof Element ? event.target : null;
            if (target?.id === "library-stats-panel-loader") {
                return true;
            }

            const detailTarget = event?.detail?.target;
            if (typeof detailTarget === "string" && detailTarget === "#library-stats-panel-loader") {
                return true;
            }
            if (detailTarget instanceof Element && detailTarget.id === "library-stats-panel-loader") {
                return true;
            }

            const detailElt = event?.detail?.elt;
            if (detailElt instanceof Element && detailElt.id === "library-stats-panel-loader") {
                return true;
            }

            const requestTarget = event?.detail?.requestConfig?.target;
            if (typeof requestTarget === "string" && requestTarget === "#library-stats-panel-loader") {
                return true;
            }
            if (requestTarget instanceof Element && requestTarget.id === "library-stats-panel-loader") {
                return true;
            }

            return false;
        };

        const captureServerHeadersFromEvent = (/** @type {*} */ event) => {
            if (!appState._tablePerfTiming) {
                return;
            }
            const xhr = event?.detail?.xhr;
            if (!xhr || typeof xhr.getResponseHeader !== "function") {
                return;
            }

            const responseUrl = String(xhr.responseURL || "");
            const expectedUrl = String(appState._tablePerfTiming.context?.url || "");
            if (responseUrl !== "" && !responseUrl.includes("/media")) {
                return;
            }
            if (expectedUrl !== "" && !expectedUrl.startsWith("/media")) {
                return;
            }

            const readHeaderNumber = (/** @type {string} */ name) => {
                const raw = xhr.getResponseHeader(name);
                if (raw === null || raw === "") {
                    return null;
                }
                const parsed = Number(raw);
                return Number.isFinite(parsed) ? parsed : null;
            };

            appState._tablePerfTiming.server = {
                rowsFetchMs: readHeaderNumber("X-Media-Table-Rows-Fetch-Ms"),
                iconMapMs: readHeaderNumber("X-Media-Table-Icon-Map-Ms"),
                libraryPathsMs: readHeaderNumber("X-Media-Table-Library-Paths-Ms"),
                tableRenderMs: readHeaderNumber("X-Media-Table-Render-Ms"),
                totalServerMs: readHeaderNumber("X-Media-Table-Total-Server-Ms"),
                htmlBytes: readHeaderNumber("X-Media-Table-Html-Bytes"),
                rowCount: readHeaderNumber("X-Media-Table-Row-Count"),
                view: String(xhr.getResponseHeader("X-Media-Table-View") || ""),
                serverTiming: String(xhr.getResponseHeader("Server-Timing") || ""),
            };
        };

        window.htmx.on("htmx:beforeRequest", (/** @type {*} */ event) => {
            if (isLibraryPanelLoaderHtmxEvent(event)) {
                headerPanelDebugLog("library panel htmx beforeRequest.", {
                    path: event?.detail?.pathInfo?.requestPath || null,
                    triggerType: event?.detail?.requestConfig?.triggeringEvent?.type || null,
                    reason: event?.detail?.requestConfig?.triggeringEvent?.detail?.reason || null,
                    libraryIds: String(/** @type {HTMLInputElement|null} */ (document.getElementById("filter-library-ids"))?.value || ""),
                });
            }
            if (isMediaTableHtmxEvent(event)) {
                setMediaTableLoading(true);
                const perfContext = appState._tablePerfContext || {
                    requestId: ++appState._tablePerfRequestSeq,
                    startedAt: performance.now(),
                    mercureMessageStartCount: appState._diag.mercureMessageCount,
                    reason: "htmx-direct-request",
                    page: 0,
                    view: "",
                    url: String(event.detail?.pathInfo?.requestPath || ""),
                };
                appState._tablePerfTiming = {
                    context: perfContext, requestStart: performance.now(), afterRequest: null, beforeSwap: null, afterSwap: null, afterSettle: null, server: null,
                };
            }
            // Drop a duplicate HTMX request while the top-search text is unchanged.
            if (event.target?.id === "top-search") {
                const queryValue = String(event.target.value || "");
                // Drop a duplicate HTMX request while the top-search text is unchanged.
                if (appState._lastTopSearchRequestValue !== null && queryValue === appState._lastTopSearchRequestValue) {
                    event.preventDefault();
                    return;
                }
                appState._lastTopSearchRequestValue = queryValue;
            }
        });

        window.htmx.on("htmx:afterRequest", (/** @type {*} */ event) => {
            if (isLibraryPanelLoaderHtmxEvent(event)) {
                headerPanelDebugLog("library panel htmx afterRequest.", {
                    successful: Boolean(event?.detail?.successful), failed: Boolean(event?.detail?.failed), statusCode: event?.detail?.xhr?.status || null,
                });
            }
            if (!isMediaTableHtmxEvent(event)) {
                return;
            }
            if (appState._tablePerfTiming) {
                appState._tablePerfTiming.afterRequest = performance.now();
                captureServerHeadersFromEvent(event);
            }
        });

        window.htmx.on("htmx:beforeSwap", (/** @type {*} */ event) => {
            if (event.detail?.shouldSwap !== false) {
                rememberTableHorizontalScroll(event.detail?.target);
            }
            if (isLibraryPanelLoaderHtmxEvent(event)) {
                headerPanelDebugLog("library panel htmx beforeSwap.", {
                    shouldSwap: event?.detail?.shouldSwap, statusCode: event?.detail?.xhr?.status || null,
                });
            }
            if (!isMediaTableHtmxEvent(event)) {
                return;
            }
            if (event?.detail?.xhr?.getResponseHeader?.("X-Table-Sort-Pending") === "1") {
                event.detail.shouldSwap = false;
                void prepareTableSort(collectFilterParams());
                return;
            }
            if (appState._tablePerfTiming) {
                captureServerHeadersFromEvent(event);
                appState._tablePerfTiming.beforeSwap = performance.now();
            }
        });

        window.htmx.on("htmx:afterSwap", (/** @type {*} */ event) => {
            if (isLibraryPanelLoaderHtmxEvent(event)) {
                headerPanelDebugLog("library panel htmx afterSwap.", {
                    childCount: Number(event?.target?.children?.length || 0),
                });
            }
            // The scan button's wrapper refetches /partials/scan-button on every scan-state
            // change. The empty-state overlay reads that button to choose between reporting a
            // scan in progress and one not started, so it reevaluates when the answer
            // arrives. Otherwise a first scan launched over an empty table goes on saying it
            // never started until the rows land.
            if (event.target?.id === "scan-libraries-btn-wrap") {
                refreshEmptyOverlayIfShown();
            }
            const isMediaTableSwap = Boolean(event.target?.id === "media-table-wrapper");
            if (isMediaTableSwap && appState._tablePerfTiming) {
                captureServerHeadersFromEvent(event);
                appState._tablePerfTiming.afterSwap = performance.now();
            }
            const tableSwapPerf = {
                enabled: isMediaTableSwap, startedAt: performance.now(), steps: {},
            };
            const measureTableStep = (/** @type {string} */ label, /** @type {{ (): void; (): void; (): void; (): void; (): void; (): void; (): void; (): void; (): void; (): void; (): void; (): void; (): any; }} */ callback) => {
                if (!tableSwapPerf.enabled || typeof callback !== "function") {
                    return callback();
                }
                const start = performance.now();
                const result = callback();
                (/** @type {Record<string,number>} */ (tableSwapPerf.steps))[label] = Number((performance.now() - start).toFixed(2));
                return result;
            };
            if (isMediaTableSwap) {
                // parseBootstrap() overwrites appState from mediaUiBootstrap on every table
                // swap, so preset code that mutates appState writes the value back into
                // mediaUiBootstrap before calling fetchTable(). See bootstrap.js and
                // style-builder.js.
                followColumnPresetOfTable();
                measureTableStep("parseBootstrap", () => parseBootstrap());
                measureTableStep("renderColumnPresetSelect", () => renderColumnPresetSelect());
                measureTableStep("renderFilterPresetSelect", () => renderFilterPresetSelect());
                measureTableStep("renderStylePresetSelect", () => renderStylePresetSelect());
            }
            // Remeasure and rebind the column headers only when the table itself was swapped.
            if (isMediaTableSwap) {
                measureTableStep("initMediaTableHeaderInteractions", () => initMediaTableHeaderInteractions());
                startPostersStrip();
                startFolderSort();
            }
            // The folder rows show the task totals of the runs the page follows. A new grid's
            // rows take the lane state their files had as the grid is built.
            if (isMediaTableSwap || event.target?.closest?.("#media-table-wrapper")) {
                renderFolderTaskTotals();
            }

            if (isMediaTableSwap) {
                // propagateFolders is true, because a switch between the folder and tree views
                // renders the rows again and a selected folder is materialized onto them, so
                // the files under it come back checked in the new view.
                measureTableStep("applySelectionClasses", () => applySelectionClasses(true));
                measureTableStep("initMediaGrid", () => initMediaGrid());
                refreshSelectionBand();
            }

            if (isMediaTableSwap) {
                followTitlePlaceHeader(event?.detail?.xhr);
            }
            // Read the pending file highlight from the response header, which PHP sets for an
            // HTMX swap. parseBootstrap reads it from mediaUiBootstrap for a full page.
            if (isMediaTableSwap && !appState._pendingFileHighlight) {
                const xhr = event?.detail?.xhr;
                if (xhr && typeof xhr.getResponseHeader === "function") {
                    const headerVal = xhr.getResponseHeader("X-Media-Table-Pending-File-Highlight");
                    if (headerVal) {
                        try {
                            appState._pendingFileHighlight = JSON.parse(headerVal);
                        } catch {
                        }
                    }
                }
            }

            if (isMediaTableSwap && appState._pendingFileHighlight) {
                // The flat and folder views hold the file's page at once, so a miss here is final
                // and is dropped rather than left to fire on a later, unrelated swap. Tree view
                // keeps it, because the row arrives with a folder's listing.
                if (!applyPendingFileHighlight(true) && !isTreeMode()) {
                    appState._pendingFileHighlight = null;
                }
            }

            if (isMediaTableSwap) {
                maybeLoadScopedTitleDetail();
            }

            if (isMediaTableSwap) {
                setMediaTableLoading(false);

                // Show empty-state overlay when no rows are returned (flat/folder views only).
                const shell = /** @type {HTMLElement | null} */ (document.querySelector("#media-table-wrapper .virtual-table-shell"));
                const shellView = String(shell?.dataset?.view || "").toLowerCase();
                const totalRows = shell ? parseInt(String(shell.dataset.totalRows || "0"), 10) : -1;
                if (totalRows === 0 && shellView !== "tree") {
                    showEmptyOverlay();
                }
                // When rows finally appear after a pending auto-scan, clear the
                // flag so future loads revert to the normal "Loading…" message.
                if (totalRows > 0 && appState._pendingScanPath) {
                    appState._pendingScanPath = null;
                }
                // The rows loaded, so a stale path-not-found error from an earlier
                // failed attempt is dropped.
                if (totalRows > 0 && appState._pendingScanError) {
                    appState._pendingScanError = null;
                }
                // The first rows of a fresh install open the panel the server folded while no
                // library held a file, and its band reloads to count them. Tree view carries
                // no total, so a row in it counts.
                const grid = getMediaGrid();
                const hasRows = totalRows > 0 || [...(grid ? grid.heldRows() : [])].some((row) => row.kind === "file");
                if (hasRows && openMediaPanelAwaitingFiles()) {
                    dispatchLibraryPanelRefresh("filesArrived");
                }
                pathNavOnNavigated(); // update back/fwd stack and star button
                const elapsed = appState._tableFetchStart ? Math.round(performance.now() - appState._tableFetchStart) : null;
                const topStep = Object.entries(tableSwapPerf.steps)
                    .sort((left, right) => Number(right[1]) - Number(left[1]))
                    .slice(0, 3)
                    .map(([name, ms]) => ({name, ms: Number(ms)}));
                if (elapsed !== null) {
                    document.querySelectorAll("#table-render-time").forEach((renderTimeEl) => {
                        renderTimeEl.textContent = formatRenderTime(elapsed);
                    });
                }

                const totalAfterSwapMs = Number((performance.now() - tableSwapPerf.startedAt).toFixed(2));
                let rowCount = 0;
                let folderCount = 0;
                for (const row of grid ? grid.heldRows() : []) {
                    rowCount += row.kind === "file" ? 1 : 0;
                    folderCount += row.kind === "folder" ? 1 : 0;
                }
                const requestContext = appState._tablePerfTiming?.context || appState._tablePerfContext;
                const mercureMessagesDuringFetch = requestContext
                    ? Math.max(0, appState._diag.mercureMessageCount - Number(requestContext.mercureMessageStartCount || 0))
                    : null;
                const perfRun = {
                    requestId: requestContext?.requestId || null,
                    reason: requestContext?.reason || "unknown",
                    page: requestContext?.page || null,
                    view: requestContext?.view || null,
                    url: requestContext?.url || null,
                    elapsedSinceFetchStartMs: elapsed,
                    totalAfterSwapMs,
                    rowCount,
                    folderCount,
                    mercureMessagesDuringFetch,
                    topSteps: topStep,
                    steps: {...tableSwapPerf.steps},
                    finishedAt: new Date().toISOString(),
                };
                appState._tablePerfHistory.push(perfRun);
                if (appState._tablePerfHistory.length > 40) {
                    appState._tablePerfHistory.splice(0, appState._tablePerfHistory.length - 40);
                }
                window.mediaUiTablePerf = {
                    latest: perfRun, runs: appState._tablePerfHistory.slice(),
                };
            }

            if (event.target?.id === "media-detail-panel") {
                const content = document.getElementById("media-detail-panel");
                if (content) {
                    content.classList.remove("is-loading");
                    updatePanelLayout("details");
                    if (typeof content.focus === "function") {
                        content.focus();
                    }
                }
            }

            if (event.target?.id === "top-search-suggestions") {
                showTopSearchSuggestionsIfReady();
            }
            restoreTableHorizontalScroll(event.target);
            if (isMediaTableSwap) {
                restoreTableScroll();
                restorePostersPlace();
                redrawToggledHighlights();
                // The column is brought into view last, over the position just restored.
                flashAddedColumn(getMediaGrid());
            }
        });

        window.htmx.on("htmx:afterSettle", (/** @type {*} */ event) => {
            if (event.target?.id !== "media-table-wrapper" || !appState._tablePerfTiming) {
                return;
            }
            appState._tablePerfTiming.afterSettle = performance.now();
        });

        // Session expiry, before any other error handling. The server answers an
        // unauthenticated HTMX request with 401 + HX-Redirect; htmx acts on that
        // header itself, and only while nothing swallows the event first. A stale session
        // that does nothing without a word is the worst failure here, so this navigates
        // rather than trusting the header to arrive.
        window.htmx.on("htmx:responseError", (/** @type {*} */ event) => {
            const xhr = event?.detail?.xhr;
            if (xhr?.status !== 401) {
                return;
            }
            const target = xhr.getResponseHeader?.("HX-Redirect");
            if (target) {
                window.location.assign(target);
            }
        });

        // A request that got no answer draws no table either. One a newer request replaced is
        // aborted instead, and the newer one's Loading stays.
        const onMediaTableUnanswered = (/** @type {*} */ event) => {
            if (isMediaTableHtmxEvent(event)) {
                setMediaTableLoading(false);
                toast.error("The table did not load, because the server did not answer.");
            }
        };
        window.htmx.on("htmx:sendError", onMediaTableUnanswered);
        window.htmx.on("htmx:timeout", onMediaTableUnanswered);

        window.htmx.on("htmx:responseError", (/** @type {*} */ event) => {
            if (isLibraryPanelLoaderHtmxEvent(event)) {
                headerPanelDebugLog("library panel htmx responseError.", {
                    statusCode: event?.detail?.xhr?.status || null,
                }, "warn");
            }
            // htmx sends a failure to the element that asked, which is the body for a fetch.
            if (isMediaTableHtmxEvent(event)) {
                setMediaTableLoading(false);
                const response = String(event?.detail?.xhr?.responseText || "");
                try {
                    const payload = JSON.parse(response);
                    const message = extractErrorMessage(payload, "");
                    if (message.trim() !== "") {
                        toast.error(message);
                    }
                } catch {
                    // Non-JSON transport failures keep the table and use the existing
                    // diagnostics path without replacing it with response markup.
                }
            }

            if (event.target?.id === "media-detail-panel") {
                const content = document.getElementById("media-detail-panel");
                if (content) {
                    content.hidden = false;
                    showDetailPanelError(content, "error-alert", "Failed to load media panel.");
                }
            }
        });
    }
}

/**
 * The footer's note of how long the media table took to render.
 *
 * @param {number} elapsedMs
 * @returns {string}
 */
function formatRenderTime(elapsedMs) {
    return `Data rendered in ${Math.round(elapsedMs)} ms`;
}

function initApp() {
    initDiagnosticsBridge();
    // Before parseBootstrap(), whose snapshot of the remembered state then holds the person's own view.
    initLibraryView();
    parseBootstrap();
    renderColumnPresetSelect();
    initMediaTableHeaderInteractions();
    startPostersStrip();
    startFolderSort();
    initMercureHook();
    initRowLaneActions();
    initFolderTaskTotals();
    initGridRowMutations();
    initRowSelectionEvents();
    wireGlobalEvents();
    wireContextMenuEvents();
    initMediaFilterAutoApply();
    initViewToggleButtons();
    initMediaTablePersistence();
    initPopStateHandler();
    initTopSearchDismissal();
    initPathNavBar();
    initScanLibrariesMenu();
    initSidebarScanDiagnostics();
    renderPinnedTasksStrip();
    wireCtxDialogHtmxEvents();
    initPreviewOnDblClick();
    const pageElapsed = Math.round(performance.now() - appState._pageLoadStart);
    document.querySelectorAll("#table-render-time").forEach(el => {
        el.textContent = formatRenderTime(pageElapsed);
    });
    installGridSelection();
    installGridPending();
    installDiskCheck();
    installFolderValues();
    installCopyRows();
    installGridMirror();
    installGridTooltips();
    installGridColumnFit();
    initGridFolders();
    initGridTree();
    installPostersGrid();
    installTitleLanes();
    initMediaGrid();
    // A file the URL names is looked for in each grid's rows as they arrive, which is how the
    // tree view's listings bring it.
    onMediaGrid((grid) => grid.onRows(() => applyPendingFileHighlight()));
    // After the rows exist: a server-rendered table gets no htmx:afterSwap, so this is
    // the only chance to honor a file path carried in the URL (a shared episode link,
    // or one opened from another page).
    applyPendingFileHighlight(true);
    if (window.mediaUiBootstrap?.titleGone) {
        toast.warning("That title is no longer in the library.");
    }
    updatePanelLayout();
}

// The page-wide actions, which belong to no one partial.
//
// The last two replace an `hx-on` attribute, which htmx compiles through `new Function`. A
// nonce policy refuses that without `'unsafe-eval'`, and granting it would admit any string
// the page can be made to hold.
registerActions({
    // The Media Table's detail band and selection bar sit on the page itself.
    "media-table.toggle-detail-shell": () => toggleDetailShell(),
    "media-table.clear-selection": () => clearSelection(),
    // The way out of a filter the server could not apply.
    "media-table.clear-filter": () => {
        clearFilterAndSubmit();
        const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
        pathNavRenderCrumbs(pathInput?.value?.trim() || "");
    },
    // Fires an htmx event at another element once this one's request has finished, which is
    // how a card that shows the result of a request refreshes itself.
    "htmx.trigger-after": (element) => window.htmx.trigger(
        String(element.dataset.triggerTarget || ""),
        String(element.dataset.triggerEvent || ""),
    ),
    // Marks a control busy for the length of its own request. Nothing clears it, because
    // every control that asks for it is replaced by the response.
    "dom.mark-busy": (element) => element.setAttribute("aria-busy", "true"),
});

/**
 * The Media Table's address that opens a folder in the tree view.
 *
 * @param {string} path the folder in the server's own form
 * @returns {string}
 */
function mediaTablePathUrl(path) {
    return "/media?path=" + encodeURIComponent(path);
}

/**
 * The last name of a path, the folder or file a toast names, because a whole path in a toast
 * leaves no room beside its button.
 *
 * @param {string} path
 * @returns {string}
 */
function lastPathName(path) {
    const names = path.split(/[\\/]/).filter((name) => name !== "");
    return names.length > 0 ? names[names.length - 1] : path;
}

export {
    applyPendingFileHighlight, initApp, initHtmxHooks,
};

