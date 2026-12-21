/**
 * Hydrates `appState` from the `window.mediaUiBootstrap` payload the server renders.
 *
 * It exports `parseBootstrap`, which runs on every htmx table swap, the two preset sync
 * helpers that write back into the payload, `saveRememberedState`, `toggleDetailShell` and
 * `openMediaPanelAwaitingFiles`.
 */

import {csrfToken, postForm} from "app/csrf";
import {headerPanelDebugLog, SHOW_ALL_FILTER_PRESET_ID} from "app/core";
import {isColumnBuilderOpen} from "app/presets";
import {loadPinnedTasksFromBootstrap} from "app/task-pins";
import {collectPersistedPayload, getDescriptor, isGateOn} from "app/control-registry";

/** @type {Record<string, string>|null} */
let lastSavedControlState = null;

// --- parseBootstrap ---

export function parseBootstrap() {
    if (!window.mediaUiBootstrap) {
        return;
    }

    const appState = window.appState;
    if (!appState) {
        return;
    }

    // Snapshot the outgoing column layout before it is overwritten below, so the
    // manual-width reconciliation after the overwrite can compare the two.
    const previousColumnPresetId = String(appState.currentColumnPresetId || "");
    /** @type {Map<string, string>} */
    const previousConfigWidths = new Map();
    (Array.isArray(appState.visibleColumnConfigs) ? appState.visibleColumnConfigs : []).forEach((config) => {
        const key = String(config?.key || "");
        if (key !== "") {
            previousConfigWidths.set(key, String(config?.width || "auto"));
        }
    });

    const qs = new URLSearchParams(window.location.search || "");
    const qsEnabled = qs.get("live_debug") === "1";
    let storageEnabled = false;
    try {
        storageEnabled = String(localStorage.getItem("media_ui_live_debug") || "") === "1";
    } catch {
        storageEnabled = false;
    }
    if (qsEnabled || storageEnabled) {
        appState.liveUpdateDebugEnabled = true;
    }
    if (qs.get("live_debug") === "0") {
        appState.liveUpdateDebugEnabled = false;
    }

    const qsNoMercure = qs.get("debug_no_mercure");
    const qsNoMercureCamel = qs.get("debugDisableMercure");
    const qsNoMercureSnake = qs.get("debug_disable_mercure");
    let storageNoMercure = false;
    try {
        storageNoMercure = String(localStorage.getItem("media_ui_debug_no_mercure") || "") === "1";
    } catch {
        storageNoMercure = false;
    }
    appState.debugDisableMercure = qsNoMercure === "1"
        || qsNoMercureCamel === "1"
        || qsNoMercureSnake === "1"
        || storageNoMercure;
    if (qsNoMercure === "0" || qsNoMercureCamel === "0" || qsNoMercureSnake === "0") {
        appState.debugDisableMercure = false;
    }

    const qsHeaderPanelDebug = qs.get("debug_header_panel");
    const qsHeaderPanelDebugCamel = qs.get("debugHeaderPanel");
    let storageHeaderPanelDebugRaw = null;
    let hasStorageHeaderPanelDebug = false;
    let storageHeaderPanelDebug = false;
    try {
        storageHeaderPanelDebugRaw = localStorage.getItem("media_ui_debug_header_panel");
        hasStorageHeaderPanelDebug = storageHeaderPanelDebugRaw !== null;
        storageHeaderPanelDebug = String(storageHeaderPanelDebugRaw || "") === "1";
    } catch {
        storageHeaderPanelDebugRaw = null;
        hasStorageHeaderPanelDebug = false;
        storageHeaderPanelDebug = false;
    }
    if (qsHeaderPanelDebug === "1" || qsHeaderPanelDebugCamel === "1") {
        appState.debugHeaderPanelLoads = true;
    } else if (qsHeaderPanelDebug === "0" || qsHeaderPanelDebugCamel === "0") {
        appState.debugHeaderPanelLoads = false;
    } else if (hasStorageHeaderPanelDebug) {
        appState.debugHeaderPanelLoads = storageHeaderPanelDebug;
    }
    if (appState.debugHeaderPanelLoads && typeof headerPanelDebugLog === "function") {
        headerPanelDebugLog("Header panel debug enabled.", {
            queryValue: qsHeaderPanelDebug,
            queryCamelValue: qsHeaderPanelDebugCamel,
            storageValue: storageHeaderPanelDebugRaw,
            storageEnabled: storageHeaderPanelDebug,
        });
    }

    appState.visibleColumnConfigs = Array.isArray(window.mediaUiBootstrap.visibleColumnConfigs)
        ? [...window.mediaUiBootstrap.visibleColumnConfigs]
        : [];
    // An open column builder owns its rows. The table refetch after its Save, which
    // leaves it open, swaps the table too, and would otherwise replace the rows being edited
    // with the columns the table shows.
    if (!isColumnBuilderOpen()) {
        appState.columnBuilderColumns = Array.isArray(appState.visibleColumnConfigs)
            ? appState.visibleColumnConfigs.map((item) => ({...item}))
            : [];
    }
    appState.columnSortKeys = window.mediaUiBootstrap.columnSortKeys || {};
    appState.previewFormats = {...appState.previewFormats, ...(window.mediaUiBootstrap.previewFormats || {})};
    appState.editedByFfmpeg = Array.isArray(window.mediaUiBootstrap.editedByFfmpeg) ? window.mediaUiBootstrap.editedByFfmpeg.map(String) : [];
    appState.movTrackLimits = {...appState.movTrackLimits, ...(window.mediaUiBootstrap.movTrackLimits || {})};
    appState.availableProviders = Array.isArray(window.mediaUiBootstrap.enabledProviders)
        ? window.mediaUiBootstrap.enabledProviders.map(String)
        : [];
    appState.columnPresets = Array.isArray(window.mediaUiBootstrap.columnPresets)
        ? [...window.mediaUiBootstrap.columnPresets]
        : [];
    const defaultSort = window.mediaUiBootstrap.defaultSort;
    if (defaultSort && typeof defaultSort.sort === "string" && defaultSort.sort !== "") {
        appState.defaultSort = {sort: defaultSort.sort, dir: defaultSort.dir === "desc" ? "desc" : "asc"};
    }
    appState.currentColumnPresetId = String(window.mediaUiBootstrap.currentColumnPresetId ?? "");

    // A manual column width from a drag or a double-click fit is a temporary tweak to the
    // layout on screen, and an explicit width supersedes it. A configured width that changed
    // under the same preset drops that column's manual width. A preset id that changed
    // without going through selectColumnPreset() is a server-driven switch and drops every
    // manual width, because the UI path syncs the id and clears them itself. A filter, path
    // or sort swap redelivers the same layout, so manual widths survive it.
    const manualWidths = appState.temporaryColumnWidths;
    if (manualWidths && Object.keys(manualWidths).length > 0) {
        if (appState.currentColumnPresetId !== previousColumnPresetId) {
            appState.temporaryColumnWidths = {};
        } else {
            appState.visibleColumnConfigs.forEach((config) => {
                const key = String(config?.key || "");
                const previousWidth = previousConfigWidths.get(key);
                if (key !== "" && previousWidth !== undefined && previousWidth !== String(config?.width || "auto")) {
                    delete manualWidths[key];
                }
            });
        }
    }
    appState.filterPresets = Array.isArray(window.mediaUiBootstrap.filterPresets)
        ? [...window.mediaUiBootstrap.filterPresets]
        : [];
    appState.currentFilterPresetId = String(window.mediaUiBootstrap.currentFilterPresetId ?? SHOW_ALL_FILTER_PRESET_ID);
    appState.conditionLabels = window.mediaUiBootstrap.conditionLabels || [];
    appState.filterLookupData = window.mediaUiBootstrap.filterLookupData || {libraries: [], mediamanager_tags: [], mediamanager_custom_formats: []};
    // The payload carries no field-population state, so none is hydrated here.
    // `appState.fieldPopulation` is filled by the per-group fetch a builder open triggers,
    // and an htmx reparse leaves it alone.
    appState.stylePresets = Array.isArray(window.mediaUiBootstrap.stylePresets)
        ? [...window.mediaUiBootstrap.stylePresets]
        : [];
    // parseBootstrap() runs on every htmx table swap from global-events.js and overwrites
    // appState from mediaUiBootstrap. Code that mutates appState.activeStylePresetIds has to
    // write the value back into window.mediaUiBootstrap.activeStylePresetIds before calling
    // fetchTable(), or the next parseBootstrap() discards the change. See
    // syncStylePresetsBootstrap() in style-builder.js.
    appState.activeStylePresetIds = Array.isArray(window.mediaUiBootstrap.activeStylePresetIds)
        ? [...window.mediaUiBootstrap.activeStylePresetIds]
        : [];
    appState.deferInitialTableFetch = Boolean(window.mediaUiBootstrap.deferInitialTableFetch || false);
    appState.mercureUrl = String(window.mediaUiBootstrap.mercureUrl || appState.mercureUrl || "");
    // A newly delivered bootstrap token replaces state retained from the previous bootstrap parse.
    appState.csrfToken = String(window.mediaUiBootstrap.csrfToken || csrfToken());
    // The tab keeps the catalog fetched by Run Task across table swaps.
    if (appState.taskDefinitions.length === 0) {
        appState.taskDefinitions = Array.isArray(window.mediaUiBootstrap.taskDefinitions)
            ? [...window.mediaUiBootstrap.taskDefinitions]
            : [];
    }
    loadPinnedTasksFromBootstrap();
    appState.showFilterChipsInPathBar = window.mediaUiBootstrap.showFilterChipsInPathBar !== undefined
        ? Boolean(window.mediaUiBootstrap.showFilterChipsInPathBar)
        : true;
    // The jump rules, docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings".
    appState.jumpKeepsFilterPreset = window.mediaUiBootstrap.jumpKeepsFilterPreset !== undefined
        ? Boolean(window.mediaUiBootstrap.jumpKeepsFilterPreset)
        : true;
    appState.jumpKeepsSearch = Boolean(window.mediaUiBootstrap.jumpKeepsSearch ?? false);
    appState.jumpKeepsTempFilter = Boolean(window.mediaUiBootstrap.jumpKeepsTempFilter ?? false);
    appState.titleKeepsFilterPreset = Boolean(window.mediaUiBootstrap.titleKeepsFilterPreset ?? false);
    appState.titleKeepsTempFilter = Boolean(window.mediaUiBootstrap.titleKeepsTempFilter ?? false);
    appState.tagsAllLibraries = window.mediaUiBootstrap.tagsAllLibraries !== undefined
        ? Boolean(window.mediaUiBootstrap.tagsAllLibraries)
        : true;

    // pendingFileHighlight is set by PHP when the path filter points to a file rather than
    // a directory. The htmx:afterSwap handler in global-events.js reads the matching
    // response header for an htmx swap, and this covers a full page load.
    if (window.mediaUiBootstrap.pendingFileHighlight) {
        appState._pendingFileHighlight = window.mediaUiBootstrap.pendingFileHighlight;
    }

    lastSavedControlState = Object.fromEntries(collectPersistedPayload().entries());
}

// --- Remembered state ---

export function saveRememberedState() {
    const appState = window.appState;
    if (!appState) {
        return;
    }

    const payload = collectPersistedPayload();
    /** @type {Record<string, string>} */
    const changedState = {};
    for (const [key, value] of [...payload.entries()]) {
        if (lastSavedControlState !== null && value === lastSavedControlState[key]) {
            payload.delete(key);
            continue;
        }
        changedState[key] = value;
    }
    if ([...payload.keys()].length === 0) {
        return;
    }

    lastSavedControlState = {...(lastSavedControlState || {}), ...changedState};

    postForm("/ui/media/remembered-state", payload).catch(() => { /* best-effort */
    });
}

// --- Preset sync helpers ---

/**
 * @param {{presets?: Array<*>, saved_preset_id?: string}} data
 */
export function syncColumnPresetsBootstrap(data) {
    if (!window.mediaUiBootstrap || !data) {
        return;
    }
    if (Array.isArray(data.presets)) {
        window.mediaUiBootstrap.columnPresets = data.presets;
    }
    if (data.saved_preset_id) {
        window.mediaUiBootstrap.currentColumnPresetId = String(data.saved_preset_id);
    }
}

/**
 * @param {{presets?: Array<*>, saved_preset_id?: string}} data
 */
export function syncFilterPresetsBootstrap(data) {
    if (!window.mediaUiBootstrap || !data) {
        return;
    }
    if (Array.isArray(data.presets)) {
        window.mediaUiBootstrap.filterPresets = data.presets;
    }
    if (data.saved_preset_id) {
        window.mediaUiBootstrap.currentFilterPresetId = String(data.saved_preset_id);
    }
}

// --- Detail shell toggle ---

/**
 * Toggles the visibility of the media-panel-shell panel and persists the new state to
 * /ui/media/remembered-state.
 */
export function toggleDetailShell() {
    const shell = document.getElementById("media-panel-shell");
    const btn = document.getElementById("detail-shell-toggle-btn");
    if (!shell || !btn) {
        return;
    }

    const newVisible = shell.hasAttribute("hidden");
    // A choice made while the panel waits for files is the user's, and it stands.
    delete shell.dataset.awaitsFiles;
    applyDetailShellVisible(shell, btn, newVisible);

    // The state reaches the server only while the remember gate is on.
    const detailDesc = getDescriptor("detail_visible");
    if (detailDesc && isGateOn(detailDesc)) {
        const body = new URLSearchParams();
        body.set(detailDesc.queryParam, newVisible ? "1" : "0");

        lastSavedControlState = {
            ...(lastSavedControlState || {}),
            [detailDesc.queryParam]: newVisible ? "1" : "0",
        };

        postForm("/ui/media/remembered-state", body).catch(() => { /* best-effort */
        });
    }
}

/**
 * Opens the media panel the server folded because no library held a file, and says whether
 * it did. Nothing is saved, since the stored preference already says visible.
 *
 * @returns {boolean}
 */
export function openMediaPanelAwaitingFiles() {
    const shell = document.getElementById("media-panel-shell");
    const btn = document.getElementById("detail-shell-toggle-btn");
    if (!shell || !btn || shell.dataset.awaitsFiles !== "1") {
        return false;
    }
    delete shell.dataset.awaitsFiles;
    applyDetailShellVisible(shell, btn, true);
    return true;
}

/**
 * Shows or hides the media panel and sets the toggle button's glyph, name and state to match.
 *
 * @param {HTMLElement} shell
 * @param {HTMLElement} btn
 * @param {boolean} visible
 */
function applyDetailShellVisible(shell, btn, visible) {
    if (visible) {
        shell.removeAttribute("hidden");
    } else {
        shell.setAttribute("hidden", "");
    }

    const icon = btn.querySelector("i");
    if (icon) {
        icon.className = visible
            ? "fa-solid fa-arrow-up-from-bracket"
            : "fa-solid fa-arrow-right-to-bracket fa-rotate-90";
    }

    const title = visible ? "Hide media panel" : "Show media panel";
    btn.dataset.tooltip = title;
    btn.setAttribute("aria-label", title);
    btn.setAttribute("aria-expanded", visible ? "true" : "false");
}
