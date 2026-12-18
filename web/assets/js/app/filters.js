import {createLogger} from "app/debug";
import {isMediaTablePage, locationTableParams, SHOW_ALL_FILTER_PRESET_ID} from "app/core";
import {clearDetailSelectionForTableReload, loadTitleInDetailShell, lookupTitleIdByPath} from "app/detail-panel";
import {
    dispatchLibraryPanelRefresh,
    fetchTable,
    initPresetDropdowns,
    pathsShareRoot,
    renderFilterPresetSelect,
    renderLibraryPresetSelect,
    updateLibraryScopeWarning,
} from "app/presets";
import {appState} from "app/state";
import {getDescriptor, getDescriptors, parkShownColumnPreset, readControlValue, showsTitles, writeControlValue} from "app/control-registry";
import {getCombobox} from "app/combobox";
import {normalizeServerPath} from "app/client-paths";
import {clearTitlePlace, getTitlePlace, setTitlePlace, titlePlaceHistoryEntry} from "app/title-place";
import {returnToPostersPlace} from "app/posters-view";
import {noteViewPicked} from "app/library-view";

const submitLog = createLogger("filters", "Filter submission and path context");

/**
 * Filter submission and history for the Media Table.
 *
 * It exports `submitFilters`, `refreshMediaTable`, the pagination and view-mode controls,
 * the auto-apply wiring, and the sync between the URL and the control state that
 * `restoreStateFromUrl`, the popstate handler and the initial persistence run.
 */

/** @param {number} page */
function goToPage(page) {
    appState._nextTableFetchReason = "pagination";
    const pageInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-page"));
    if (pageInput) {
        pageInput.value = String(page);
    }
    fetchTable();
}

/**
 * Refetches the table as it stands, with the same folder, the same filters and the same page.
 *
 * It serves a change to the disk rather than to the query. A file imported into the folder on
 * screen, or dragged out of it, changes what the same query answers while the view itself is
 * unchanged. {@link submitFilters} resets to page one, which moves the view to show a row
 * that may not be on page one, so this asks the server the same question again instead.
 *
 * @param {string} reason recorded on the fetch for the diagnostics overlay
 */
function refreshMediaTable(reason) {
    appState._nextTableFetchReason = reason;
    fetchTable();
}

function submitFilters() {
    appState._nextTableFetchReason = "submitFilters";
    const pageInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-page"));
    if (pageInput) {
        pageInput.value = "1";
    }

    const viewMode = /** @type {HTMLSelectElement | null} */ (document.getElementById("view-mode"));
    const presetId = /** @type {HTMLSelectElement | null} */ (document.getElementById("preset-id"));

    const hiddenView = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-view"));
    const hiddenPreset = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-preset-id"));
    const hiddenQ = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-q"));
    const topSearch = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const hiddenPath = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"));
    const previousHiddenPathValue = String(hiddenPath?.value || "").trim();

    updateComparisonColumnsControl();
    updateTaskContextColumnsControl();

    if (viewMode && hiddenView) {
        hiddenView.value = viewMode.value;
    }
    if (presetId && hiddenPreset) {
        hiddenPreset.value = presetId.value;
    }
    parkShownColumnPreset();

    // The path comes from path-nav-input and the search text from topSearch.
    if (pathNavInput) {
        const pathVal = String(pathNavInput.value || "").trim();
        if (hiddenPath) {
            hiddenPath.value = pathVal;
        }
    }
    if (hiddenQ && topSearch) {
        hiddenQ.value = String(topSearch.value || "");
    }

    // A text search or an active path clears a stale title filter, and clearing an existing
    // path filter clears a stale title scope. An active path resolves its title, so the title
    // detail panel loads.
    const currentHiddenPathValue = String(hiddenPath?.value || "").trim();
    const isTextSearch = hiddenQ && String(hiddenQ.value || "") !== "";
    const isPathSearch = currentHiddenPathValue !== "";
    const clearedExistingPathFilter = currentHiddenPathValue === "" && previousHiddenPathValue !== "";
    submitLog.debug("State snapshot");
    submitLog.debug("path (prev)    :", previousHiddenPathValue || "(empty)");
    submitLog.debug("path (current) :", currentHiddenPathValue || "(empty)");
    submitLog.debug("q              :", hiddenQ?.value || "(empty)");
    submitLog.debug("isTextSearch   :", isTextSearch);
    submitLog.debug("isPathSearch   :", isPathSearch);
    submitLog.debug("clearedPath    :", clearedExistingPathFilter);
    if (isTextSearch || clearedExistingPathFilter) {
        submitLog.debug("→ clearing stale title context for text search or cleared path");
    } else if (isPathSearch) {
        submitLog.debug("→ resolving title from path:", currentHiddenPathValue);
        // Moving from one non-empty path to a different one clears a stale title detail, so
        // the header returns to the library panel while the new path resolves.
        if (currentHiddenPathValue !== previousHiddenPathValue && previousHiddenPathValue !== "") {
            clearDetailSelectionForTableReload();
        }
    } else {
        submitLog.debug("→ no special path/search handling needed");
    }


    const doFetch = () => {
        fetchTable();
    };

    if (isPathSearch) {
        lookupTitleIdByPath(currentHiddenPathValue)
            .then((_resolvedTitleId) => {
                // The path filter already scopes the table, and title_id in the query string
                // belongs to an explicit title selection from a suggestion or a row click
                // rather than to path navigation.
                doFetch();
            })
            .catch(() => {
                doFetch();
            });
    } else {
        doFetch();
    }
}

/** Returns true when the current preset or temporary rules contain a field operand. */
function hasActiveFieldComparison() {
    const rules = [];
    const presetId = String((/** @type {HTMLInputElement|null} */ (document.getElementById("preset-id")))?.value || "");
    const preset = appState.filterPresets.find((/** @type {*} */ item) => String(item?.id || "") === presetId);
    if (Array.isArray((/** @type {*} */ (preset))?.rules)) {
        rules.push(...(/** @type {*} */ (preset)).rules);
    }
    const tempRaw = String((/** @type {HTMLInputElement|null} */ (document.getElementById("filter-temp-filters")))?.value || "");
    if (tempRaw !== "") {
        try {
            const temp = JSON.parse(tempRaw);
            if (Array.isArray(temp)) {
                rules.push(...temp);
            }
        } catch {
            // The server reports malformed temporary rules. This control stays hidden.
        }
    }
    return rules.some((rule) => rule && typeof rule === "object"
        && rule.enabled !== false && Object.prototype.hasOwnProperty.call(rule, "compare_to"));
}

/**
 * Hides the table options' Columns group while none of its rows applies to the table.
 * @param {HTMLElement} row
 */
function syncColumnsGroup(row) {
    const group = row.closest("[data-table-options-group]");
    if (group instanceof HTMLElement) {
        group.hidden = group.querySelector(".table-options-row:not([hidden])") === null;
    }
}

/** Keeps the view-only operand projection control in step with the active rules. */
function updateComparisonColumnsControl() {
    const wrapper = document.getElementById("comparison-columns-control");
    const toggle = /** @type {HTMLInputElement|null} */ (document.getElementById("comparison-columns-toggle"));
    const value = /** @type {HTMLInputElement|null} */ (document.getElementById("show-comparison-columns"));
    if (!wrapper || !toggle || !value) {
        return;
    }
    const available = hasActiveFieldComparison();
    wrapper.hidden = !available;
    syncColumnsGroup(wrapper);
    if (!available) {
        toggle.checked = false;
        value.value = "";
        return;
    }
    toggle.checked = value.value === "1";
}

/** Keeps the task result context toggle scoped to the active result view. */
function updateTaskContextColumnsControl() {
    const wrapper = document.getElementById("task-context-columns-control");
    const toggle = /** @type {HTMLInputElement|null} */ (document.getElementById("task-context-columns-toggle"));
    const value = /** @type {HTMLInputElement|null} */ (document.getElementById("hide-task-context-columns"));
    const job = /** @type {HTMLInputElement|null} */ (document.getElementById("task-result-job-id"));
    if (!wrapper || !toggle || !value || !job) {
        return;
    }
    const available = Number.parseInt(job.value || "0", 10) > 0;
    wrapper.hidden = !available;
    syncColumnsGroup(wrapper);
    if (!available) {
        toggle.checked = true;
        value.value = "";
        return;
    }
    toggle.checked = value.value !== "1";
}

/**
 * Clears every place and every lens while keeping view, column, style and sort controls.
 *
 * This is what "clear all filters" means everywhere in the app: the Clear all button and the
 * empty-state link. docs/MEDIA_CONTROL_REGISTRY.md "What clearing all filters resets" lists
 * what it resets, and {@link beginJump} is the narrower drop a jump makes.
 */
function clearAllFilters() {
    cancelFilterAutoApply();
    appState._pendingScanPath = null;
    appState._pendingScanError = null;

    clearLibrary();
    clearFolder();
    clearSearchText();
    clearFilterPreset();
    clearTempFilters();
    clearWorkFolder();
    clearTaskResultsFilter();
    // A later filter opens on its matches rather than in a mode no chip names any more.
    setAdditionalFiles("");

    clearDetailSelectionForTableReload();
    renderFilterPresetSelect();
    renderLibraryPresetSelect();
    updateLibraryScopeWarning();

    const overlay = document.getElementById("media-table-overlay");
    if (overlay) {
        overlay.classList.remove("is-visible");
    }

    document.dispatchEvent(new CustomEvent("media-filters-cleared"));
}

/**
 * Starts a jump, which docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings"
 * defines as going somewhere else rather than a step within the current folder tree.
 *
 * It drops the search text, the temporary filter and the filter preset, each unless its Keep
 * setting is on, and resets Also Show to Matching files when it dropped one of them. Opening a
 * title reads the title's own Keep settings and always drops the search, because the title
 * answers it. The work
 * folder goes, because every jump names a folder or a library and a work folder replaces the
 * library. The task results go unless they are the target. "all_libraries" and "task_results"
 * also empty the folder and the library. The caller runs it before it writes the new place,
 * because it empties inputs the caller then fills.
 *
 * @param {"path"|"library"|"all_libraries"|"task_results"|"title"} target
 */
function beginJump(target) {
    cancelFilterAutoApply();
    appState._pendingScanPath = null;
    appState._pendingScanError = null;

    const opensTitle = target === "title";
    const keepsSearch = !opensTitle && appState.jumpKeepsSearch;
    const keepsTempFilter = opensTitle ? appState.titleKeepsTempFilter : appState.jumpKeepsTempFilter;
    const keepsFilterPreset = opensTitle ? appState.titleKeepsFilterPreset : appState.jumpKeepsFilterPreset;
    let droppedLens = false;
    if (!keepsSearch) {
        droppedLens = clearSearchText() || droppedLens;
    }
    if (!keepsTempFilter) {
        droppedLens = clearTempFilters() || droppedLens;
    }
    if (!keepsFilterPreset) {
        droppedLens = clearFilterPreset() || droppedLens;
    }
    if (droppedLens) {
        setAdditionalFiles("");
    }

    clearWorkFolder();
    if (target !== "task_results") {
        clearTaskResultsFilter();
    }
    if (target === "all_libraries" || target === "task_results") {
        clearFolder();
        clearLibrary();
    }

    clearDetailSelectionForTableReload();
    renderFilterPresetSelect();
    renderLibraryPresetSelect();
    updateLibraryScopeWarning();
}

/**
 * Settles two places that contradict each other, where a folder lies outside every chosen
 * library and so matches no file. docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view
 * settings" says the place just set wins. A new folder sets the library to All libraries,
 * and a new library empties a folder outside it while keeping one inside it.
 *
 * Library roots come from the bootstrap's lookup data. A library with no known root holds
 * any folder, because nothing proves the clash.
 *
 * @param {"path"|"library"} changed the place the caller has just written
 */
function reconcilePlaces(changed) {
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const path = String(pathNavInput?.value || "").trim();
    const libraryIds = String(libraryInput?.value || "").split(",")
        .map((id) => id.trim())
        .filter((id) => id !== "" && id !== "__all__");
    if (path === "" || libraryIds.length === 0) {
        return;
    }

    const chosen = new Set(libraryIds);
    /** @type {string[]} */
    const roots = [];
    (appState.filterLookupData?.libraries || []).forEach((/** @type {*} */ library) => {
        if (chosen.has(String(library?.id ?? "")) && Array.isArray(library?.root_paths)) {
            library.root_paths.forEach((/** @type {*} */ root) => roots.push(String(root)));
        }
    });
    if (roots.length === 0 || roots.some((root) => pathsShareRoot(path, root))) {
        return;
    }

    if (changed === "path") {
        clearLibrary();
        renderLibraryPresetSelect();
        updateLibraryScopeWarning();
    } else {
        clearFolder();
    }
}

/**
 * Moves the library to the one that owns a folder Back or Forward restored outside it.
 *
 * The library is a remembered setting outside the URL, so history restores the folder alone.
 * The library whose root holds the folder wins, the deepest root first. A folder no single
 * library holds reads as All libraries. A folder the chosen libraries already reach, and All
 * libraries itself, change nothing.
 *
 * @returns {boolean} true when the library changed
 */
function followFolderLibrary() {
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    const path = normalizeServerPath(pathNavInput?.value || "");
    const libraryIds = String(libraryInput?.value || "").split(",")
        .map((id) => id.trim())
        .filter((id) => id !== "" && id !== "__all__");
    if (!libraryInput || path === "" || libraryIds.length === 0) {
        return false;
    }

    const chosen = new Set(libraryIds);
    const libraries = appState.filterLookupData?.libraries || [];
    /** @type {string[]} */
    const chosenRoots = [];
    let owner = "";
    let ownerRoot = "";
    libraries.forEach((/** @type {*} */ library) => {
        const id = String(library?.id ?? "");
        const roots = Array.isArray(library?.root_paths) ? library.root_paths.map(String) : [];
        if (chosen.has(id)) {
            chosenRoots.push(...roots);
        }
        roots.forEach((root) => {
            const normalized = normalizeServerPath(root);
            const holds = normalized !== "" && (path === normalized || path.startsWith(normalized + "/"));
            if (holds && normalized.length > ownerRoot.length) {
                owner = id;
                ownerRoot = normalized;
            }
        });
    });
    if (chosenRoots.length === 0 || chosenRoots.some((root) => pathsShareRoot(path, root))) {
        return false;
    }

    libraryInput.value = owner;
    renderLibraryPresetSelect();
    updateLibraryScopeWarning();
    dispatchLibraryPanelRefresh("libraryChanged");

    return true;
}

/**
 * Empties the library, which reads as All libraries. The banner above the table names the
 * chosen library and reloads only on its own event, so emptying a chosen library sends that
 * event, or a search from the top bar left the banner on the library the Libraries menu no
 * longer names.
 */
function clearLibrary() {
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    if (!libraryInput) {
        return;
    }
    const chosen = libraryInput.value !== "" && libraryInput.value !== "__all__";
    libraryInput.value = "";
    if (chosen) {
        dispatchLibraryPanelRefresh("libraryChanged");
    }
}

/** Empties the folder in both of its inputs. */
function clearFolder() {
    // A title shares the folder's place, so it goes with the folder.
    clearTitlePlace();
    const pathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"));
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (pathInput) {
        pathInput.value = "";
    }
    if (pathNavInput) {
        pathNavInput.value = "";
    }
}

/**
 * Empties the search text in the box and in the request.
 * @returns {boolean} true when a search was active
 */
function clearSearchText() {
    const qInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-q"));
    const topSearch = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    const had = String(qInput?.value || "") !== "";
    if (qInput) {
        qInput.value = "";
    }
    if (topSearch) {
        topSearch.value = "";
    }
    return had;
}

/**
 * Returns the filter preset to No Preset.
 * @returns {boolean} true when a preset was chosen
 */
function clearFilterPreset() {
    const presetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    const filterPresetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-preset-id"));
    const current = String(presetInput?.value || filterPresetInput?.value || "");
    if (presetInput) {
        presetInput.value = SHOW_ALL_FILTER_PRESET_ID;
    }
    if (filterPresetInput) {
        filterPresetInput.value = SHOW_ALL_FILTER_PRESET_ID;
    }
    appState.currentFilterPresetId = SHOW_ALL_FILTER_PRESET_ID;
    return current !== "" && current !== SHOW_ALL_FILTER_PRESET_ID;
}

/**
 * Empties the temporary filter without fetching the table.
 * @returns {boolean} true when a temporary filter was active
 */
function clearTempFilters() {
    const descriptor = getDescriptor("temp_filters");
    if (!descriptor) {
        return false;
    }
    const had = String(readControlValue(descriptor) || "").trim() !== "";
    writeControlValue(descriptor, "");
    return had;
}

/** Empties the work folder. */
function clearWorkFolder() {
    const descriptor = getDescriptor("work_folder");
    if (descriptor) {
        writeControlValue(descriptor, "");
    }
}

/** Clears the task scope and its display state without fetching the table. */
function clearTaskResultsFilter() {
    const taskResultsDescriptor = getDescriptor("task_results");
    if (taskResultsDescriptor) {
        writeControlValue(taskResultsDescriptor, "");
    }
    // The job's display name sits on the control, which taskResultsChips() reads, and would
    // otherwise label the next results view opened from the URL.
    const taskResultsControl = /** @type {HTMLInputElement | null} */ (document.getElementById("task-result-job-id"));
    if (taskResultsControl) {
        taskResultsControl.dataset.taskLabel = "";
    }
    const taskContextDescriptor = getDescriptor("task_context_columns");
    if (taskContextDescriptor) {
        writeControlValue(taskContextDescriptor, "");
    }
    updateTaskContextColumnsControl();
    document.dispatchEvent(new CustomEvent("task-results-view-changed"));
}

// The Also Show mode menu beside the filter preset. Matching files is the `additional_files` control's
// empty value, which the menu names by a value of its own. The control takes that value too
// while the filter preset's default is another mode, because an absent `additional_files` then opens
// the default.
const ADDITIONAL_FILES_COMBO_ID = "additional-files-combo";
const MATCHING_FILES_OPTION = "matches";

/**
 * Whether a filter, the search or a task's results narrow the table on screen. The server
 * writes it on the table shell, because it alone resolves the preset to its rules.
 * @returns {boolean}
 */
function tableFilterNarrows() {
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
    return shell instanceof HTMLElement && shell.dataset.filterNarrows === "1";
}

/**
 * Whether the table shows a task's results, which open in Matching files whatever the
 * filter preset's default.
 * @returns {boolean}
 */
function taskResultsViewActive() {
    const descriptor = getDescriptor("task_results");
    return descriptor !== undefined && String(readControlValue(descriptor) || "") !== "";
}

/**
 * Writes the Also Show mode to the control and to its menu. Matching files, "" or "matches",
 * is written as "matches" while the filter preset's default is another mode, so the URL and a
 * reload keep it, and as "" otherwise.
 * @param {string} value
 */
function setAdditionalFiles(value) {
    if (value === "" || value === MATCHING_FILES_OPTION) {
        const presetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
        value = filterPresetAdditionalFiles(String(presetInput?.value || "")) === "" ? "" : MATCHING_FILES_OPTION;
    }
    writeAdditionalFiles(value);
}

/**
 * Writes an Also Show mode value as it is.
 * @param {string} value
 */
function writeAdditionalFiles(value) {
    const descriptor = getDescriptor("additional_files");
    if (descriptor) {
        writeControlValue(descriptor, value);
    }
    renderAdditionalFilesControl();
}

/**
 * The default Also Show mode of a filter preset, "" for Matching files. Show All and an
 * unknown id have none.
 * @param {string} presetId
 * @returns {string}
 */
function filterPresetAdditionalFiles(presetId) {
    const preset = appState.filterPresets.find((/** @type {*} */ item) => String(item?.id || "") === presetId);
    return String((/** @type {*} */ (preset))?.additional_files || "");
}

/**
 * Opens a filter preset in its default Also Show mode. Choosing a preset calls it, and a
 * temporary filter or the search box leaves the mode as it is.
 * @param {string} presetId
 */
function applyFilterPresetAdditionalFiles(presetId) {
    writeAdditionalFiles(filterPresetAdditionalFiles(presetId));
}

/** Shows the Also Show mode menu while a filter narrows the table, on the mode in force. */
function renderAdditionalFilesControl() {
    const container = document.getElementById(ADDITIONAL_FILES_COMBO_ID);
    if (!container) {
        return;
    }
    container.hidden = !tableFilterNarrows();
    container.parentElement?.classList.toggle("has-additional-files", !container.hidden);
    const descriptor = getDescriptor("additional_files");
    const value = (descriptor ? String(readControlValue(descriptor) || "") : "") || MATCHING_FILES_OPTION;
    const combo = getCombobox(ADDITIONAL_FILES_COMBO_ID);
    if (combo && combo.getValue() !== value) {
        combo.setValue(value, true);
    }
}

/** Wires the Also Show mode menu: a choice writes the control and reloads the table. */
function initAdditionalFilesControl() {
    const combo = getCombobox(ADDITIONAL_FILES_COMBO_ID);
    if (!combo) {
        return;
    }
    // The menu is an icon, and the combobox names it on its trigger's own hover.
    combo.subscribe((value) => {
        setAdditionalFiles(String(value));
        submitFilters();
    });
    renderAdditionalFilesControl();
}

/** Clears every content filter and reloads the first page. */
function clearAllFiltersAndSubmit() {
    clearAllFilters();
    submitFilters();
}

/**
 * Clears the filter preset and the temporary filter, and reloads the first page where the
 * table is. It is the way out of a filter the server could not apply.
 */
function clearFilterAndSubmit() {
    cancelFilterAutoApply();
    clearFilterPreset();
    clearTempFilters();
    setAdditionalFiles("");
    renderFilterPresetSelect();
    submitFilters();
}

function queueFilterAutoApply() {
    appState._topSearchCommitPending = false;
    if (appState.filterAutoApplyTimerId !== null) {
        window.clearTimeout(appState.filterAutoApplyTimerId);
    }

    appState.filterAutoApplyTimerId = window.setTimeout(() => {
        appState.filterAutoApplyTimerId = null;
        submitFilters();
    }, 260);
}

/**
 * Drops a table search that was staged or queued and has not run.
 *
 * A search from the top-search box has two states before it reaches the table. It is staged
 * once the text is edited while the focus is still inside the search area, which
 * initTopSearchDismissal owns, and queued while the debounce timer counts down. Anything
 * that supersedes it, such as Enter, a suggestion click or the search row, drops both, or
 * the superseded search lands about 260 ms later and overwrites the chosen result.
 */
function cancelFilterAutoApply() {
    appState._topSearchCommitPending = false;
    if (appState.filterAutoApplyTimerId !== null) {
        window.clearTimeout(appState.filterAutoApplyTimerId);
        appState.filterAutoApplyTimerId = null;
    }
}

function bindMediaFilterChangeHandlers() {
    const field = document.getElementById("view-mode");
    if (!field || field._mediaFilterBound) {
        return;
    }
    field._mediaFilterBound = true;
    field.addEventListener("change", () => {
        submitFilters();
    });
}

/**
 * Shows the table in a view, as a click on its button does.
 *
 * @param {string} view
 */
function chooseView(view) {
    writeControlValue({domId: "view-mode", multiValue: false, key: "view"}, view);
    // Update the active state on every button.
    document.querySelectorAll(".view-toggle-btn[data-view]").forEach((/** @type {Element} */ b) => {
        b.classList.toggle("is-active", /** @type {HTMLElement} */ (b).dataset.view === view);
    });
    // A view picked inside a library's view counts until the next library selection.
    noteViewPicked(view);
    submitFilters();
}

function initViewToggleButtons() {
    document.querySelectorAll(".view-toggle-btn[data-view]").forEach((/** @type {Element} */ btn) => {
        btn.addEventListener("click", () => chooseView(/** @type {HTMLElement} */ (btn).dataset.view || "flat"));
    });
}

function initMediaFilterAutoApply() {
    const form = document.getElementById("media-filters");
    if (!form) {
        return;
    }

    form.addEventListener("submit", (event) => {
        event.preventDefault();
        submitFilters();
    });

    bindMediaFilterChangeHandlers();
    initPresetDropdowns();
    initAdditionalFilesControl();
    updateComparisonColumnsControl();
    updateTaskContextColumnsControl();

    const comparisonToggle = /** @type {HTMLInputElement|null} */ (document.getElementById("comparison-columns-toggle"));
    if (comparisonToggle && !comparisonToggle.dataset.bound) {
        comparisonToggle.dataset.bound = "1";
        comparisonToggle.addEventListener("change", () => {
            const value = /** @type {HTMLInputElement|null} */ (document.getElementById("show-comparison-columns"));
            if (value) {
                value.value = comparisonToggle.checked ? "1" : "";
            }
            submitFilters();
        });
    }

    const taskContextToggle = /** @type {HTMLInputElement|null} */ (document.getElementById("task-context-columns-toggle"));
    if (taskContextToggle && !taskContextToggle.dataset.bound) {
        taskContextToggle.dataset.bound = "1";
        taskContextToggle.addEventListener("change", () => {
            const value = /** @type {HTMLInputElement|null} */ (document.getElementById("hide-task-context-columns"));
            if (value) {
                value.value = taskContextToggle.checked ? "" : "1";
            }
            submitFilters();
        });
    }
    document.addEventListener("task-results-view-changed", updateTaskContextColumnsControl);

    document.addEventListener("htmx:afterSettle", (event) => {
        if (/** @type {Element|null} */ (event.target)?.id === "media-table-wrapper") {
            renderAdditionalFilesControl();
        }
    });

    const topSearchField = document.getElementById("top-search");
    if (topSearchField) {
        // Table filtering fires when the search area is left and on Enter rather than on
        // every keystroke. initTopSearchDismissal owns both, because leaving the search area
        // includes the detour through the type filter, which the input's own `change` event
        // cannot tell from leaving. Clearing the visible search requeries, and the native
        // clear on an `<input type="search">` skips `input`, so `search` is bound here as an
        // explicit empty that needs no blur.
        topSearchField.addEventListener("search", queueFilterAutoApply);
    }
}

/**
 * The title an address names and its folder, which the address leaves out. A page load reads
 * the folder the server resolved off the title control, and Back or Forward reads the one the
 * history entry recorded. With neither, the folder is empty and the next fetch resolves it.
 *
 * @param {URLSearchParams} qs the address's controls
 * @returns {{id: number, name: string, path: string}|null}
 */
function addressTitlePlace(qs) {
    const id = Number.parseInt(qs.get("title_id") || "", 10);
    if (!Number.isFinite(id) || id < 1) {
        return null;
    }
    const rendered = getTitlePlace();
    if (rendered !== null && rendered.id === id && rendered.path !== "") {
        return rendered;
    }
    const entry = /** @type {{title?: {id?: unknown, name?: unknown, path?: unknown}} | null} */ (history.state);
    const recorded = entry && typeof entry === "object" ? entry.title : null;
    if (recorded && Number(recorded.id) === id) {
        return {id, name: String(recorded.name || ""), path: String(recorded.path || ""), label: String(recorded.label || "")};
    }
    return {id, name: "", path: ""};
}

/** @param {string|null} resolvedPath The server-resolved folder on the initial file navigation. */
function restoreStateFromUrl(resolvedPath = null) {
    const qs = locationTableParams();
    const titlePlace = addressTitlePlace(qs);
    if (resolvedPath === null && titlePlace !== null) {
        resolvedPath = titlePlace.path;
    }

    // Restore the ephemeral and shareable controls from the URL. A control whose parameter is
    // absent is cleared to its default, or a stale value from an earlier navigation reaches
    // the URL fetchTable() builds, as a file path typed in the nav bar persisting in
    // filter-path after Back.
    for (const d of getDescriptors()) {
        if (!d.inShareableUrl) {
            continue;
        }
        const val = d.key === "path" && resolvedPath !== null ? resolvedPath : qs.get(d.queryParam);
        if (val !== null) {
            writeControlValue(d, val);
        } else {
            writeControlValue(d, d.default);
        }
    }

    if (titlePlace !== null) {
        setTitlePlace(titlePlace.id, titlePlace.name, titlePlace.path, titlePlace.label);
    } else {
        clearTitlePlace();
    }

    restoreSortFromHistory(qs);

    // Sync top-search and path-nav-input from the hidden filter inputs.
    const q = qs.get("q") || "";
    const path = resolvedPath ?? qs.get("path") ?? "";
    const topSearch = /** @type {HTMLInputElement | null} */ (document.getElementById("top-search"));
    if (topSearch) {
        topSearch.value = q;
    }
    const pathNavInput = /** @type {HTMLInputElement | null} */ (document.getElementById("path-nav-input"));
    if (pathNavInput) {
        pathNavInput.value = path;
    }

    updateComparisonColumnsControl();
    updateTaskContextColumnsControl();
}

/**
 * The sort and direction the current history entry recorded. fetchTable() writes them into
 * every entry's state, because the URL leaves the sort out.
 * @returns {{sort: string, dir: string} | null}
 */
function historyEntrySort() {
    const entry = /** @type {{sort?: unknown, dir?: unknown} | null} */ (history.state);
    if (!entry || typeof entry !== "object" || typeof entry.sort !== "string" || entry.sort === "") {
        return null;
    }
    return {sort: entry.sort, dir: entry.dir === "asc" ? "asc" : "desc"};
}

/**
 * The sort the Posters view, or Folder view's folders, had in the current history entry, which each
 * has apart from the files' sort. The folders' is empty where they were by name.
 *
 * @param {"posters" | "folder"} kind
 * @returns {{sort: string, dir: string} | null}
 */
function historyEntryOwnSort(kind) {
    const entry = /** @type {Record<string, unknown> | null} */ (history.state);
    const sort = entry && typeof entry === "object" ? entry[kind + "Sort"] : undefined;
    if (typeof sort !== "string" || (kind === "posters" && sort === "")) {
        return null;
    }
    return {sort, dir: entry?.[kind + "Dir"] === "desc" ? "desc" : "asc"};
}

/**
 * The fields a titles or a folders request sends its sort in.
 *
 * @param {"posters" | "folder"} kind
 * @returns {{sort: HTMLInputElement | null, dir: HTMLInputElement | null}}
 */
function ownSortFields(kind) {
    return {
        sort: /** @type {HTMLInputElement | null} */ (document.getElementById(`filter-${kind}-sort`)),
        dir: /** @type {HTMLInputElement | null} */ (document.getElementById(`filter-${kind}-dir`)),
    };
}

/**
 * Writes the sort a history step returns to into the hidden sort fields.
 *
 * A sort the URL names comes first, then the one the entry recorded. With neither, the fields
 * keep the value the server rendered, which is the saved sort preference. Overwriting it with
 * a fixed default forces the wrong SQLite index and turns a sub-second query into 7 s.
 *
 * @param {URLSearchParams} qs the entry's query string
 */
function restoreSortFromHistory(qs) {
    const entrySort = historyEntrySort();
    const sort = qs.get("sort") ?? entrySort?.sort ?? null;
    const dir = qs.get("dir") ?? entrySort?.dir ?? null;
    const sortField = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-sort"));
    const dirField = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-dir"));
    if (sortField && sort !== null) {
        sortField.value = sort;
    }
    if (dirField && dir !== null) {
        dirField.value = dir;
    }
    for (const kind of /** @type {const} */ (["posters", "folder"])) {
        const own = historyEntryOwnSort(kind);
        const fields = ownSortFields(kind);
        if (own !== null && fields.sort && fields.dir) {
            fields.sort.value = own.sort;
            fields.dir.value = own.dir;
        }
    }
}

/**
 * Records the sort on screen in the current history entry, which a page drawn by the server
 * and not fetched since has not done yet.
 */
function recordSortInHistoryEntry() {
    if (historyEntrySort() !== null) {
        return;
    }
    const sortField = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-sort"));
    const dirField = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-dir"));
    const entry = history.state && typeof history.state === "object" ? history.state : {};
    const postersFields = ownSortFields("posters");
    const folderFields = ownSortFields("folder");
    history.replaceState({
        ...entry,
        sort: sortField?.value || "",
        dir: dirField?.value || "",
        postersSort: postersFields.sort?.value || "",
        postersDir: postersFields.dir?.value || "",
        folderSort: folderFields.sort?.value || "",
        folderDir: folderFields.dir?.value || "",
        ...titlePlaceHistoryEntry(),
    }, "");
}

/** @returns {string} the hidden sort fields as one value, for comparing before and after */
function sortFieldsValue() {
    const sortField = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-sort"));
    const dirField = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-dir"));
    const posters = ownSortFields("posters");
    const folders = ownSortFields("folder").sort?.value || "";
    return showsTitles()
        ? `${posters.sort?.value || ""} ${posters.dir?.value || ""}`
        : `${sortField?.value || ""} ${dirField?.value || ""} ${folders}`;
}

function initPopStateHandler() {
    window.addEventListener("popstate", () => {
        if (!isMediaTablePage()) {
            return;
        }
        restoreStateFromUrl();
        followFolderLibrary();
        appState._historyReplaceNext = true;
        returnToPostersPlace();
        fetchTable();
    });
}

// PHP renders the initial table HTML, so htmx:afterSwap, which fires on a response alone,
// never runs for it. The empty-state overlay is shown here when the server-rendered table
// holds no rows.
function showEmptyOverlayIfNoRows() {
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell");
    if (!shell) {
        return;
    }
    const shellView = String((/** @type {HTMLElement} */ (shell)).dataset.view || "").toLowerCase();
    const totalRows = parseInt(String((/** @type {HTMLElement} */ (shell)).dataset.totalRows || "0"), 10);
    if (totalRows === 0 && shellView !== "tree") {
        void import("app/table-layout").then(function (m) {
            m.showEmptyOverlay();
        });
    }
}

function initMediaTablePersistence() {
    if (!isMediaTablePage()) {
        return;
    }

    // A page Back, Forward or a reload builds again from a history entry has the saved sort in
    // its fields, and the sort the entry recorded replaces it. The table drawn in the saved sort
    // is then fetched again.
    const renderedSort = sortFieldsValue();
    if (window.mediaUiBootstrap?.titleGone) {
        forgetGoneTitleAddress();
    }
    const qs = locationTableParams();
    const hasQuery = qs.toString() !== "";
    if (hasQuery) {
        const resolvedPath = window.mediaUiBootstrap?.pendingFileHighlight?.dirPath ?? null;
        restoreStateFromUrl(resolvedPath);
        if (!qs.has("additional_files")) {
            keepPageLoadAdditionalFiles();
        }
        // A table drawn without its rows is fetched too, as the Posters view is while its sort is
        // read.
        const sortRestored = sortFieldsValue() !== renderedSort || appState.deferInitialTableFetch;
        if (sortRestored) {
            appState._historyReplaceNext = true;
            refreshMediaTable("historySort");
        }
        // A load carrying a place shows its title in the detail panel. A title place names
        // it, and a path is looked up. A file the load selects opens its own detail once the
        // rows exist, so the title gives way to it.
        const titlePlace = getTitlePlace();
        const selectsFile = Boolean(window.mediaUiBootstrap?.pendingFileHighlight);
        const initialPath = (resolvedPath ?? qs.get("path") ?? "").trim();
        if (titlePlace !== null && titlePlace.path !== "") {
            if (!selectsFile) {
                loadTitleInDetailShell(titlePlace.id, titlePlace.path);
            }
        } else if (initialPath !== "") {
            void lookupTitleIdByPath(initialPath)
                .then((resolvedTitleId) => {
                    if (resolvedTitleId && !appState.activeDetailRowId) {
                        loadTitleInDetailShell(Number(resolvedTitleId), initialPath);
                    }
                });
        }
        if (!sortRestored) {
            recordSortInHistoryEntry();
            showEmptyOverlayIfNoRows();
        }
        return;
    }

    restoreSortFromHistory(new URLSearchParams());
    if (appState.deferInitialTableFetch) {
        appState._historyReplaceNext = true;
        submitFilters();
        return;
    }
    if (sortFieldsValue() !== renderedSort) {
        appState._historyReplaceNext = true;
        refreshMediaTable("historySort");
        return;
    }

    recordSortInHistoryEntry();
    showEmptyOverlayIfNoRows();
}

/**
 * Drops a title the server found gone from the address, with the file it selected, so the
 * address names what the page shows. The server rendered the page without the title, and an
 * address left with no query loads the table the way the server deferred it.
 */
function forgetGoneTitleAddress() {
    const params = new URLSearchParams(window.location.search || "");
    params.delete("title_id");
    params.delete("select_file");
    const query = params.toString();
    history.replaceState(null, "", "/media" + (query === "" ? "" : "?" + query));
}

/**
 * Keeps the Also Show mode a page load opened in when its URL named none, as the server
 * rendered the table: Matching files on a results view, and the filter preset's default
 * otherwise. restoreStateFromUrl() cleared it, and the URL takes it in place, so Back and a
 * reload return to the view shown.
 */
function keepPageLoadAdditionalFiles() {
    if (taskResultsViewActive()) {
        setAdditionalFiles("");
    } else {
        const presetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
        writeAdditionalFiles(filterPresetAdditionalFiles(String(presetInput?.value || "")));
    }
    const descriptor = getDescriptor("additional_files");
    const value = descriptor ? String(readControlValue(descriptor) || "") : "";
    if (value === "") {
        return;
    }
    const params = new URLSearchParams(window.location.search || "");
    params.set("additional_files", value);
    history.replaceState(history.state, "", window.location.pathname + "?" + params.toString());
}

/** @param {HTMLSelectElement} _select */
function onFilterPresetChange(_select) {
    // Called when the library select changes or a filter preset is picked, and it fetches
    // with the new state. Only the builder sets the default.
    updateLibraryScopeWarning();
    submitFilters();
}

export {
    chooseView,
    applyFilterPresetAdditionalFiles,
    beginJump,
    clearAllFilters,
    clearTaskResultsFilter,
    bindMediaFilterChangeHandlers,
    cancelFilterAutoApply,
    clearAllFiltersAndSubmit,
    clearFilterAndSubmit,
    followFolderLibrary,
    goToPage,
    initMediaTablePersistence,
    initMediaFilterAutoApply,
    initPopStateHandler,
    initViewToggleButtons,
    onFilterPresetChange,
    queueFilterAutoApply,
    reconcilePlaces,
    refreshMediaTable,
    renderAdditionalFilesControl,
    restoreStateFromUrl,
    setAdditionalFiles,
    submitFilters,
    updateTaskContextColumnsControl,
};
