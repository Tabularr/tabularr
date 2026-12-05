import {normalizeServerPath} from "app/client-paths";
import {columnBuilderHasUnsavedEdit, discardShownColumnDraft, openColumnBuilder} from "app/column-builder";
import {syncBuilderPresetList} from "app/builder-modes";
import {getCombobox} from "app/combobox";
import {clearColumnDraft, columnDraftHeld, dropForeignColumnDraft} from "app/column-draft";
import {confirmDialog} from "app/confirm";
import {formatSystemPresetLabel, getDefaultPresetId, headerPanelDebugLog, isBuiltInColumnPreset, mediaTableUrl, SHOW_ALL_FILTER_PRESET_ID, SIMPLE_COLUMN_PRESET_ID, UNSAVED_COLUMN_PRESET_ID} from "app/core";
import {clearDetailSelectionForTableReload, onColumnPresetChange} from "app/detail-panel";
import {applyFilterPresetAdditionalFiles, beginJump, onFilterPresetChange, reconcilePlaces} from "app/filters";
import {taskResultsChips, tempFilterChips} from "app/filter-chips";
import {getSelectionCount} from "app/selection-model";
import {updateMediaTableDocumentTitle} from "app/panel-layout";
import {isHiddenPreset, presetOptions, toolbarPresets} from "app/preset-lists";
import {appState} from "app/state";
import {setMediaTableLoading} from "app/table-layout";
import {collectRequestParams, collectShareableUrlParams, getDescriptor, readControlValue, showsTitles} from "app/control-registry";
import {saveRememberedState} from "app/bootstrap";
import {titlePlaceHistoryEntry} from "app/title-place";
import {endTableSort, TABLE_SORT_LOADING_MS, TABLE_SORT_REASON} from "app/table-sort";
import {keepPostersPlace, postersPlace} from "app/posters-view";
import {settleLibraryView} from "app/library-view";
import {withPresetDescription} from "app/preset-description";

/**
 * The toolbar's column, filter and library preset selects, and the table fetch they drive.
 *
 * It renders each combobox from appState, applies a selection to the hidden inputs and to
 * `window.mediaUiBootstrap` before the fetch, and owns `fetchTable`, which is the one place
 * the media table is requested from.
 */

/** @returns {URLSearchParams} */
function collectFilterParams() {
    const params = collectRequestParams();

    // Keep a generated URL normalized even when an older link was loaded.
    params.delete("preset_id");
    // _view_mode is a hidden input aliasing the view toggle, so it is stripped.
    params.delete("_view_mode");
    // detail_shell_visible is a panel-state flag rather than a table-fetch parameter.
    params.delete("detail_shell_visible");

    // The sort and its direction are settings-driven and are not in the descriptor registry,
    // so they are read from the hidden fields the column-header click handler writes.
    const sortEl = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-sort"));
    const dirEl = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-dir"));
    if (sortEl && sortEl.value) {
        params.set("sort", sortEl.value);
    }
    if (dirEl && dirEl.value) {
        params.set("dir", dirEl.value);
    }
    // The Posters view has a sort of its own, which its header writes, and Folder view's folders too.
    for (const [id, name] of [["filter-posters-sort", "posters_sort"], ["filter-posters-dir", "posters_dir"], ["filter-folder-sort", "folder_sort"], ["filter-folder-dir", "folder_dir"]]) {
        const field = /** @type {HTMLInputElement | null} */ (document.getElementById(id));
        if (field?.value) {
            params.set(name, field.value);
        }
    }
    // A live update and a filter go on with the sort on screen rather than wait for newer values.
    const shell = /** @type {HTMLElement | null} */ (document.querySelector('#media-table-wrapper .virtual-table-shell[data-view="posters"]'));
    if (shell !== null && shell.dataset.postersSort !== "" && shell.dataset.postersSort === params.get("posters_sort")) {
        params.set("posters_sort_held", "1");
    }
    const folders = /** @type {HTMLElement | null} */ (document.querySelector('#media-table-wrapper .virtual-table-shell[data-view="folder"]'));
    if (folders?.dataset.folderSort && folders.dataset.folderSort === params.get("folder_sort")) {
        params.set("folder_sort_held", "1");
    }

    return params;
}

/** Returns every active preset and temporary rule represented by the current controls. */
function activeFilterRules() {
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
            // The server reports malformed temporary rules; they cannot name a rollup.
        }
    }
    return rules;
}

/** True when an active field comparison needs at least one calculated rollup. */
function hasActiveAggregateComparison() {
    return activeFilterRules().some((rule) => {
        if (!rule || typeof rule !== "object" || rule.enabled === false
            || !Object.prototype.hasOwnProperty.call(rule, "compare_to")) {
            return false;
        }
        const right = rule.compare_to;
        return String(rule.source || "").startsWith("calc_")
            || (right && typeof right === "object" && String(right.source || "").startsWith("calc_"));
    });
}

/** @param {{nocache?: boolean}} [opts]
 * @returns {void} */
function fetchTable(opts) {
    const wrapper = document.getElementById("media-table-wrapper");
    if (!wrapper) {
        return;
    }

    const nextFetchReason = String(appState._nextTableFetchReason || "");
    const filterPathInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-path"));
    const activePathFilter = String(filterPathInput?.value || "").trim();
    const leaving = postersPlace(activePathFilter);
    const preserveTitleDetailDuringPathReload = nextFetchReason === "refresh"
        || nextFetchReason === "titleTagsChanged"
        || (nextFetchReason === "submitFilters"
            && activePathFilter !== ""
            && appState.activeDetailTitleId !== null
            && appState.activeDetailRowId === null
            && getSelectionCount() === 0);

    // A table reload invalidates the earlier detail context, so a stale row or title detail
    // is cleared while the checkbox selection stays and keeps the selection band shown.
    if (preserveTitleDetailDuringPathReload) {
        headerPanelDebugLog("fetchTable preserving title panel during path-scoped reload.", {
            nextFetchReason, activePathFilter, activeDetailTitleId: appState.activeDetailTitleId,
        });
    } else {
        headerPanelDebugLog("fetchTable clearing detail panel before reload.", {
            nextFetchReason, activePathFilter, activeDetailTitleId: appState.activeDetailTitleId, activeDetailRowId: appState.activeDetailRowId, selectionCount: getSelectionCount(),
        });
        clearDetailSelectionForTableReload();
    }

    dropForeignColumnDraft();
    // A library selection that changed shows the view its libraries name, or the person's own.
    settleLibraryView();
    const params = collectFilterParams();

    // Bust the cache after a style-preset save or toggle, so a cross-worker cache does not
    // serve stale decoration data and the change takes on the first refresh.
    if (opts && opts.nocache) {
        params.set("_ts", String(Date.now()));
    }

    const qs = params.toString();
    const url = "/media" + (qs ? "?" + qs : "");

    // Build the browser-visible URL from the shareable parameters alone. A title place names
    // the title in place of its folder.
    const historyParams = collectShareableUrlParams();
    historyParams.delete("_ts");
    const historyTitle = titlePlaceHistoryEntry();
    const historyUrl = mediaTableUrl(historyParams, historyTitle.title?.name || "");

    const pageInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-page"));
    const viewInput = /** @type {HTMLInputElement | null} */ (document.getElementById("view-mode"));
    const requestId = appState._tablePerfRequestSeq + 1;
    appState._tablePerfRequestSeq = requestId;
    appState._tablePerfContext = {
        requestId,
        startedAt: performance.now(),
        mercureMessageStartCount: appState._diag.mercureMessageCount,
        page: Number(pageInput?.value || 0) || 0,
        view: String(viewInput?.value || ""),
        url,
        reason: appState._nextTableFetchReason || "fetchTable",
    };
    appState._nextTableFetchReason = null;
    // A fetch whose URL matches the current entry replaces it. A library, style or column
    // switch leaves the URL as it was, and a pushed entry would make Back a step that
    // restores nothing. The URL leaves the sort out, so the entry's state records it, and
    // Back and Forward restore the sort each entry showed. It records a title's folder too,
    // which the URL leaves out.
    const entryState = {
        sort: params.get("sort") || "",
        dir: params.get("dir") || "",
        postersSort: params.get("posters_sort") || "",
        postersDir: params.get("posters_dir") || "",
        folderSort: params.get("folder_sort") || "",
        folderDir: params.get("folder_dir") || "",
        ...historyTitle,
    };
    const sameUrl = historyUrl === window.location.pathname + window.location.search;
    if (appState._historyReplaceNext || sameUrl) {
        appState._historyReplaceNext = false;
        history.replaceState(entryState, "", historyUrl);
    } else {
        keepPostersPlace(leaving);
        history.pushState(entryState, "", historyUrl);
    }
    updateMediaTableDocumentTitle(historyTitle.title?.name || "");
    endTableSort();
    const aggregateComparison = hasActiveAggregateComparison();
    setMediaTableLoading(
        true,
        aggregateComparison ? "Calculating comparisons…" : "",
        aggregateComparison ? 1000 : nextFetchReason === TABLE_SORT_REASON ? TABLE_SORT_LOADING_MS : undefined,
    );
    saveRememberedState();
    /** @type {*} */ (appState)._tableFetchStart = performance.now();

    if (window.htmx) {
        // Abort a table request still in flight before starting a new one. The
        // AbortController is tracked on appState, so overlapping navigations, such as Back
        // pressed while a path-nav request is in flight, cancel the stale request rather
        // than both completing, which would flash the wrong content and then a second
        // loading overlay.
        if (appState._tableFetchAbortController) {
            appState._tableFetchAbortController.abort();
        }
        const controller = new AbortController();
        appState._tableFetchAbortController = controller;
        window.htmx.ajax("GET", url, {
            target: "#media-table-wrapper",
            swap: "innerHTML",
            signal: controller.signal,
        });
    }
}

/** @returns {boolean} */
function isColumnBuilderOpen() {
    const modal = document.getElementById("column-builder-modal");
    if (!modal) {
        // Without a modal, read the panel directly.
        const panel = document.getElementById("column-builder-panel");
        return panel ? panel.style.display !== "none" : false;
    }
    return !modal.hidden;
}

// Column preset.

/** @returns {void} */
function renderColumnPresetSelect() {
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
    const combo = getCombobox("column-preset-combo");

    const selectedId = String(hiddenInput?.value || appState.currentColumnPresetId || "");
    const hasUnsavedDraft = appState.columnBuilderMode === "create" && isColumnBuilderOpen();

    const knownIds = appState.columnPresets.map((p) => String(/** @type {*} */ (p).id || "")).filter((id) => id !== "");
    const hasSelected = knownIds.includes(selectedId);
    const nextValue = hasUnsavedDraft
        ? UNSAVED_COLUMN_PRESET_ID
        : ((isBuiltInColumnPreset(selectedId) || hasSelected)
            ? selectedId
            : SIMPLE_COLUMN_PRESET_ID);

    if (nextValue !== UNSAVED_COLUMN_PRESET_ID) {
        appState.currentColumnPresetId = nextValue;
        if (hiddenInput) {
            hiddenInput.value = nextValue;
        }
    }

    if (combo) {
        /** @type {import("app/combobox").ComboboxOption[]} */
        const opts = [];
        const modified = (/** @type {string} */ id) => columnDraftHeld(id)
            ? {badge: "Modified", badgeTone: /** @type {const} */ ("accent-highlight")}
            : {};

        if (hasUnsavedDraft) {
            opts.push({value: UNSAVED_COLUMN_PRESET_ID, label: "Unsaved"});
        }

        // The built-in presets, which no row of ui_presets stands for.
        for (const [id, label] of Object.entries(window.mediaUiBootstrap?.builtInColumnPresets ?? {[SIMPLE_COLUMN_PRESET_ID]: "Default"})) {
            opts.push({value: id, label: formatSystemPresetLabel(label), optClass: "combobox-option--system", ...modified(id)});
        }

        const sortedPresets = toolbarPresets(appState.columnPresets, [nextValue, appState.currentColumnPresetId]);
        if (sortedPresets.length > 0 && opts.length > 0) {
            // A separator follows the last system entry.
            opts[opts.length - 1].separator = true;
        }
        sortedPresets.forEach((/** @type {*} */ preset) => {
            const id = String(preset?.id || "");
            if (!id) {
                return;
            }
            const isDefault = getDefaultPresetId("ui.default_column_preset") === id;
            const name = String(preset?.name || "Preset");
            opts.push(withPresetDescription({
                value: id,
                label: name,
                badge: isDefault ? "Default" : isHiddenPreset(preset) ? "Hidden" : undefined,
                ...modified(id),
            }, preset, {toolbar: true}));
        });

        if (combo.getValue() !== nextValue || JSON.stringify(combo.getOptions()) !== JSON.stringify(opts)) {
            combo.setOptions(opts, nextValue);
        }
        combo.setMark(columnDraftHeld(nextValue)
            ? {label: "Modified", title: "This tab's columns differ from the saved preset"}
            : null);
    }

    // Sync the modal's preset selector.
    const modalCombo = getCombobox("column-builder-preset-combo");
    if (modalCombo) {
        const colModalOptions = presetOptions(appState.columnPresets, (preset) => {
            const baseName = String(preset.name || "Preset");
            return getDefaultPresetId("ui.default_column_preset") === String(preset.id) ? baseName + " (Default)" : baseName;
        });
        let modalValue = "";
        if (!hasUnsavedDraft) {
            const builderPresetInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
            const builderPresetId = String(builderPresetInput?.value || "");
            modalValue = (appState.columnBuilderMode === "edit" && knownIds.includes(builderPresetId))
                ? builderPresetId
                : (hasSelected ? selectedId : (knownIds[0] || ""));
        }
        if (modalCombo.getValue() !== modalValue
            || JSON.stringify(modalCombo.getOptions()) !== JSON.stringify(colModalOptions)) {
            modalCombo.setOptions(colModalOptions, modalValue);
        }
        syncBuilderPresetList("column");
    }
}

/**
 * @param {string} value
 * @returns {Promise<void>}
 */
async function onModalPresetChange(value) {
    if (!value) {
        return;
    }
    // Guard against discarding unsaved edits when another preset is picked in the modal's
    // combobox.
    if (columnBuilderHasUnsavedEdit()) {
        const discard = await confirmDialog({
            title: "Discard changes?",
            message: "Switching presets discards your unsaved column preset changes.",
            variant: "warning",
            okLabel: "Discard",
        });
        if (!discard) {
            // Snap the combobox back to the preset the builder still holds.
            const presetIdInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-builder-preset-id"));
            const cb = getCombobox("column-builder-preset-combo");
            if (cb && presetIdInput) {
                cb.setValue(presetIdInput.value, true);
            }
            return;
        }
        discardShownColumnDraft();
    }
    void openColumnBuilder(value);
}

// Dropdown open/close.

/**
 * Toggles a toolbar preset combobox by type.
 * @param {string} type
 * @returns {void}
 */
function togglePresetDropdown(type) {
    const combo = getCombobox(type + "-preset-combo");
    if (!combo) {
        return;
    }
    // Close the sibling comboboxes.
    ["column", "filter", "library", "style"].forEach((t) => {
        if (t !== type) {
            const sibling = getCombobox(t + "-preset-combo");
            if (sibling) {
                sibling.close();
            }
        }
    });
    combo.toggle();
}

/**
 * Closes a toolbar preset combobox by type.
 * @param {string} type
 * @returns {void}
 */
function closePresetDropdown(type) {
    const combo = getCombobox(type + "-preset-combo");
    if (combo) {
        combo.close();
    }
}

// Column preset selection.

/**
 * Shows a column preset. This tab's unsaved change to the one it shows now is asked about
 * first, because a draft belongs to its preset.
 *
 * @param {string|number} id
 * @returns {Promise<void>}
 */
async function selectColumnPreset(id) {
    const strId = String(id);
    closePresetDropdown("column");
    const shownId = String(appState.currentColumnPresetId || "");
    if (strId !== shownId && columnDraftHeld(shownId)) {
        const presetName = appState.columnPresets.find((item) => String(item?.id || "") === shownId)?.name;
        const discard = await confirmDialog({
            title: "Discard changes?",
            message: `Switching presets discards this tab's column changes to ${presetName || window.mediaUiBootstrap?.builtInColumnPresets?.[shownId] || "Default"}.`,
            variant: "warning",
            okLabel: "Discard",
        });
        if (!discard) {
            getCombobox("column-preset-combo")?.setValue(shownId, true);
            return;
        }
        clearColumnDraft();
    }

    // Switching to another preset states a layout, so the temporary widths from a drag or a
    // double-click are dropped and the preset's own widths apply. It happens here rather than
    // in parseBootstrap(), because this function syncs the preset id into appState and
    // mediaUiBootstrap before the fetch and the old and new ids agree by the time the swap
    // lands.
    // The Posters view draws no column, so the widths there are the other views'.
    if (strId !== String(appState.currentColumnPresetId || "") && !showsTitles()) {
        appState.temporaryColumnWidths = {};
    }

    const combo = getCombobox("column-preset-combo");
    if (combo) {
        combo.setValue(strId, true); // silent, because the subscriber already triggered the change
    }

    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("column-preset-id"));
    if (hiddenInput) {
        hiddenInput.value = strId;
    }

    // Sync the bootstrap object, so parseBootstrap() after the table swap keeps this value.
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.currentColumnPresetId = strId;
    }

    onColumnPresetChange({value: strId});
}

// Filter preset.

/**
 * @param {string|number} id
 * @returns {void}
 */
function selectFilterPreset(id) {
    const strId = String(id);
    closePresetDropdown("filter");
    appState.currentFilterPresetId = strId;

    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    if (hiddenInput) {
        hiddenInput.value = strId;
    }

    // Sync the bootstrap object, so parseBootstrap() after the table swap keeps this value.
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.currentFilterPresetId = strId;
    }

    applyFilterPresetAdditionalFiles(strId);
    renderFilterPresetSelect();
    /** @type {Function} */ (onFilterPresetChange)();
}

// Path and library have their own controls and do not contribute to this label.
const NON_PRESET_FILTER_KEYS = ["q", "temp_filters", "task_results", "work_folder"];
const NON_PRESET_FILTER_LABELS = ["Search", "Temporary filters", "Task results", "Work folder"];

/** Returns each active source with the value its filter chip displays. */
function nonPresetFilterSources() {
    return NON_PRESET_FILTER_KEYS.flatMap((key, index) => {
        const descriptor = getDescriptor(key);
        const raw = descriptor ? String(readControlValue(descriptor) || "").trim() : "";
        if (raw === "" || ((key === "task_results" || key === "work_folder") && Number(raw) <= 0)) {
            return [];
        }
        let value = raw;
        if (key === "temp_filters") {
            value = tempFilterChips().map((chip) => chip.key + chip.value).join("; ") || raw;
        } else if (key === "task_results") {
            value = taskResultsChips().map((chip) => chip.value).join("; ") || `Job #${raw}`;
        } else if (key === "work_folder") {
            value = document.querySelector(".toolbar-scope-chip-label")?.textContent?.trim()
                .replace(/^Work folder: /, "") || `Folder #${raw}`;
        }
        return [{label: NON_PRESET_FILTER_LABELS[index], value}];
    });
}

/** @returns {void} */
function renderFilterPresetSelect() {
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("preset-id"));
    const combo = getCombobox("filter-preset-combo");

    const selectedId = String(hiddenInput?.value || appState.currentFilterPresetId || "");
    const knownIds = appState.filterPresets.map((p) => String(/** @type {*} */ (p).id || "")).filter((id) => id !== "");
    const hasSelected = knownIds.includes(selectedId);
    const nextValue = (selectedId === SHOW_ALL_FILTER_PRESET_ID || hasSelected)
        ? selectedId
        : SHOW_ALL_FILTER_PRESET_ID;

    appState.currentFilterPresetId = nextValue;
    if (hiddenInput) {
        hiddenInput.value = nextValue;
    }

    if (combo) {
        const sorted = toolbarPresets(appState.filterPresets, [nextValue]);
        /** @type {import("app/combobox").ComboboxOption[]} */
        const opts = [];
        opts.push({value: SHOW_ALL_FILTER_PRESET_ID, label: formatSystemPresetLabel("No preset"), optClass: "combobox-option--system"});
        if (sorted.length > 0) {
            opts[0].separator = true;
        }
        sorted.forEach((/** @type {*} */ preset) => {
            const id = String(preset?.id || "");
            if (!id) {
                return;
            }
            const isDefault = getDefaultPresetId("ui.default_filter_preset") === id;
            const name = String(preset?.name || "Preset");
            opts.push(withPresetDescription({
                value: id,
                label: name,
                badge: isDefault ? "Default" : isHiddenPreset(preset) ? "Hidden" : undefined,
            }, preset, {toolbar: true}));
        });
        if (combo.getValue() !== nextValue || JSON.stringify(combo.getOptions()) !== JSON.stringify(opts)) {
            combo.setOptions(opts, nextValue);
        }
    }

    if (combo) {
        const preset = appState.filterPresets.find((item) => String(item.id) === nextValue);
        const sources = nonPresetFilterSources();
        const primary = preset ? String(preset.name || "Preset") : (sources.length === 0 ? "Show All" : "");
        const secondary = sources.map((source) => source.label).join(" · ");
        const tooltip = [
            ...(preset ? ["Filter preset: " + primary] : []),
            ...sources.map((source) => source.label + ": " + source.value),
        ].join("\n") || "Show All";
        combo.setButtonLabel({primary, secondary, tooltip});
    }

    updateLibraryScopeWarning();

    // Sync modal preset selector
    const fbCombo = getCombobox("filter-builder-preset-combo");
    if (fbCombo) {
        const builderPresetId = String(/** @type {HTMLInputElement|null} */ (
            document.getElementById("filter-builder-preset-id")
        )?.value || "");
        // The same authority as the toolbar badge above, the settings gate. See
        // getDefaultPresetId() in app/core.
        const fbOpts = presetOptions(appState.filterPresets, (preset) =>
            getDefaultPresetId("ui.default_filter_preset") === String(preset.id) ? String(preset.name) + " (Default)" : String(preset.name));
        // The toolbar selection and the preset being edited are independent. Live table
        // updates may refresh the former while the modal holds a different draft, so the
        // modal combobox follows its own hidden identity instead of changing its label.
        const modalValue = knownIds.includes(builderPresetId) ? builderPresetId : "";
        if (fbCombo.getValue() !== modalValue || JSON.stringify(fbCombo.getOptions()) !== JSON.stringify(fbOpts)) {
            fbCombo.setOptions(fbOpts, modalValue);
        }
    }
}

const LIBRARY_SCOPE_WARNING_TEXT = "This filter preset has a Library condition that names other libraries than the ones shown.";
const PATH_SCOPE_WARNING_TEXT = "This filter preset has a File Path condition for a folder outside the libraries shown.";

// The operators that pin the file-path filter to one root. They are the only ones that make
// a preset unmatchable against a library rooted elsewhere.
const PATH_SCOPE_OPERATORS = new Set(["eq", "starts_with", "contains"]);

/**
 * Says whether either path is nested under the other or equal to it, meaning the two can
 * describe overlapping locations on disk.
 * @param {string} a
 * @param {string} b
 * @returns {boolean}
 */
function pathsShareRoot(a, b) {
    const na = normalizeServerPath(a);
    const nb = normalizeServerPath(b);
    if (na === "" || nb === "") {
        return true;
    }
    return na === nb || na.startsWith(nb + "/") || nb.startsWith(na + "/");
}

/**
 * Detects a file-path filter rule whose value can never match anything under the selected
 * library's root paths.
 *
 * A preset scoped to /Series/DOCUMENTARY against a library holding only /Series/DRAMA-4K is
 * such a rule.
 *
 * @param {Array<*>} rules
 * @param {string[]} selectedLibraryIds
 * @returns {boolean}
 */
function hasPathScopeMismatch(rules, selectedLibraryIds) {
    const pathRule = rules.find((/** @type {*} */ rule) => rule && typeof rule === "object"
        && rule.source === "file" && rule.field === "file_path"
        && PATH_SCOPE_OPERATORS.has(String(rule.operator || ""))
        && (rule.enabled === undefined || rule.enabled));
    if (!pathRule) {
        return false;
    }

    const presetPaths = Array.isArray(pathRule.values)
        ? pathRule.values.map((/** @type {*} */ v) => String(v)).filter((/** @type {string} */ v) => v !== "")
        : [];
    if (presetPaths.length === 0) {
        return false;
    }

    const libraries = appState.filterLookupData?.libraries || [];
    const selectedSet = new Set(selectedLibraryIds);
    /** @type {string[]} */
    const libraryRootPaths = [];
    libraries.forEach((/** @type {*} */ lib) => {
        if (selectedSet.has(String(lib?.id ?? ""))) {
            (Array.isArray(lib?.root_paths) ? lib.root_paths : []).forEach((/** @type {*} */ p) => libraryRootPaths.push(String(p)));
        }
    });
    if (libraryRootPaths.length === 0) {
        return false;
    }

    return !presetPaths.some(/** @param {string} pv */ (pv) => libraryRootPaths.some((lp) => pathsShareRoot(pv, lp)));
}

/** @returns {void} */
function updateLibraryScopeWarning() {
    const libraryInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    const warning = document.getElementById("filter-preset-library-warning");
    if (!warning) {
        return;
    }

    const rawLibraryValue = String(libraryInput?.value || "");
    const hasLibraryScope = rawLibraryValue !== "" && rawLibraryValue !== "__all__";
    if (!hasLibraryScope) {
        warning.hidden = true;
        return;
    }

    const activePresetId = String(appState.currentFilterPresetId || "");
    const activePreset = activePresetId !== SHOW_ALL_FILTER_PRESET_ID
        ? appState.filterPresets.find((/** @type {*} */ preset) => String(preset?.id || "") === activePresetId)
        : undefined;
    const rules = Array.isArray(/** @type {*} */ (activePreset)?.rules) ? /** @type {*} */ (activePreset).rules : [];
    const libraryRule = rules.find((/** @type {*} */ rule) => rule && typeof rule === "object"
        && rule.source === "file" && rule.field === "library_id"
        && (rule.enabled === undefined || rule.enabled));

    const presetLibraryIds = Array.isArray(libraryRule?.values)
        ? libraryRule.values.map((/** @type {*} */ v) => String(v)).filter((/** @type {string} */ v) => v !== "")
        : [];
    const selectedLibraryIds = rawLibraryValue.split(",").map((s) => s.trim()).filter((s) => s !== "");

    let libraryMismatch = false;
    if (presetLibraryIds.length > 0) {
        const presetSet = new Set(presetLibraryIds);
        const selectedSet = new Set(selectedLibraryIds);
        const sameLibraries = presetSet.size === selectedSet.size
            && Array.from(presetSet).every((id) => selectedSet.has(id));
        libraryMismatch = !sameLibraries;
    }

    if (libraryMismatch) {
        warning.dataset.tooltip = LIBRARY_SCOPE_WARNING_TEXT;
        warning.setAttribute("aria-label", LIBRARY_SCOPE_WARNING_TEXT);
        warning.hidden = false;
        return;
    }

    if (hasPathScopeMismatch(rules, selectedLibraryIds)) {
        warning.dataset.tooltip = PATH_SCOPE_WARNING_TEXT;
        warning.setAttribute("aria-label", PATH_SCOPE_WARNING_TEXT);
        warning.hidden = false;
        return;
    }

    warning.hidden = true;
}

/** @returns {void} */
function initFilterPresetDropdown() {
    renderFilterPresetSelect();
}

/**
 * @param {string} [reason]
 * @returns {void}
 */
function dispatchLibraryPanelRefresh(reason = "libraryChanged") {
    const loader = document.getElementById("library-stats-panel-loader");
    if (!loader) {
        headerPanelDebugLog("dispatchLibraryPanelRefresh skipped: loader missing.", {
            reason: String(reason || "libraryChanged"),
        }, "warn");
        return;
    }

    const libInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    headerPanelDebugLog("dispatchLibraryPanelRefresh scheduled.", {
        reason: String(reason || "libraryChanged"), libraryIds: String(libInput?.value || ""),
    });

    // Fire after the current call stack, so a select value just applied is visible to
    // hx-include.
    window.setTimeout(() => {
        headerPanelDebugLog("dispatchLibraryPanelRefresh dispatching event.", {
            reason: String(reason || "libraryChanged"),
        });
        document.body.dispatchEvent(new CustomEvent("libraryChanged", {
            bubbles: true, detail: {reason: String(reason || "libraryChanged")},
        }));
    }, 0);
}

// Library preset.

/**
 * Updates the library menu from its canonical hidden input.
 * @returns {void}
 */
function renderLibraryPresetSelect() {
    const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
    const combo = getCombobox("library-preset-combo");

    if (!combo) {
        return;
    }

    const rawValue = String(hiddenInput?.value || "");
    const activeIds = rawValue !== "" && rawValue !== "__all__"
        ? rawValue.split(",").map(function (s) {
            return s.trim();
        }).filter(function (s) {
            return s !== "";
        })
        : [];

    combo.setValue(Array.isArray(combo.getValue()) ? activeIds : (activeIds[0] || "__all__"), true);

    updateLibraryScopeWarning();
}

/**
 * Connects library selection to the hidden input and table fetch.
 * @returns {void}
 */
function initLibraryPresetCombo() {
    const combo = getCombobox("library-preset-combo");
    if (!combo) {
        return;
    }
    combo.subscribe(function (value) {
        /** @type {string[]} */
        const ids = Array.isArray(value) ? value : (value && value !== "__all__" ? [value] : []);
        // Write the value to the hidden form input.
        const hiddenInput = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-library-ids"));
        if (hiddenInput) {
            const prevValue = hiddenInput.value;
            const nextValue = ids.join(",");
            if (prevValue === nextValue) {
                return;
            }
            hiddenInput.value = nextValue;
        }
        // A library switch is a jump that keeps the chosen library, and a folder outside it
        // gives way, per docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings".
        // The jump leaves the library alone, so it may run after the library is written.
        beginJump("library");
        reconcilePlaces("library");
        dispatchLibraryPanelRefresh("libraryChanged");
        fetchTable({nocache: true});
    });
}

/**
 * @param {string} _id
 * @returns {void}
 * @deprecated No longer called. The library now uses the multi-select combobox wired by initLibraryPresetCombo().
 */
function selectLibraryPreset(_id) {
    // The library control is multi-select, so there is nothing to select here.
}

/** @returns {void} */
function initPresetDropdowns() {
    // The combobox handles its own outside click and its own Escape, so only the first
    // renders and the subscriptions are wired here.

    // Wire the filter preset combobox to call selectFilterPreset on a change.
    const filterCombo = getCombobox("filter-preset-combo");
    if (filterCombo) {
        filterCombo.subscribe(function (value) {
            selectFilterPreset(/** @type {string} */ (value));
        });
    }

    // Wire the column preset combobox to call selectColumnPreset on a change.
    const columnCombo = getCombobox("column-preset-combo");
    if (columnCombo) {
        columnCombo.subscribe(function (value) {
            void selectColumnPreset(/** @type {string} */ (value));
        });
    }

    // Connect the library menu to its current selection.
    initLibraryPresetCombo();
    initFilterPresetDropdown();
    renderLibraryPresetSelect();

    // Wire the style multi-select combobox to appState. The import is deferred, because
    // style-builder imports this module statically and a static import back would be a cycle.
    void import("app/style-builder").then(function (sb) {
        if (sb.initStylePresetCombo) {
            sb.initStylePresetCombo();
        }
    });
}

export {
    closePresetDropdown,
    collectFilterParams,
    dispatchLibraryPanelRefresh,
    fetchTable,
    hasActiveAggregateComparison,
    initFilterPresetDropdown,
    initLibraryPresetCombo,
    initPresetDropdowns,
    isColumnBuilderOpen,
    onModalPresetChange,
    pathsShareRoot,
    renderColumnPresetSelect,
    renderFilterPresetSelect,
    renderLibraryPresetSelect,
    selectColumnPreset,
    selectFilterPreset,
    selectLibraryPreset,
    togglePresetDropdown,
    updateLibraryScopeWarning,
};
