/**
 * The registry of stable DOM element ids, which is the one source for every id JS reads.
 *
 * A consumer imports `{dom}` from `app/dom` and calls `dom.x()` rather than spelling an
 * element id, so a renamed element breaks in one place under a name that says which.
 *
 * A control's DOM id comes from the control-registry module rather than from this file.
 */

import {getDescriptors} from "app/control-registry";

export const tableScrollSelector = "[data-table-scroll]";

/** @type {string|null} */
let taskKeyText = null;
/** @type {Record<string, string|string[]>} */
let taskKeyMap = {};

/**
 * The layout's `#task-keys` map from role names to task keys. JavaScript spells no task key,
 * so a role names a concept and a renamed task changes nothing here. The map is parsed again
 * only when the element's text changes.
 * @returns {Record<string, string|string[]>}
 */
function taskKeys() {
    const text = document.getElementById("task-keys")?.textContent || "{}";
    if (text !== taskKeyText) {
        taskKeyText = text;
        try {
            const parsed = JSON.parse(text);
            taskKeyMap = parsed && typeof parsed === "object" ? parsed : {};
        } catch {
            taskKeyMap = {};
        }
    }
    return taskKeyMap;
}

/**
 * The key of the task with this role, such as `acceptStaged`, or "" when the page has none.
 * @param {string} role
 * @returns {string}
 */
export function taskKey(role) {
    const key = taskKeys()[role];
    return typeof key === "string" ? key : "";
}

/**
 * The keys of the tasks with this role, such as `scanFamily`.
 * @param {string} role
 * @returns {string[]}
 */
export function taskKeyList(role) {
    const keys = taskKeys()[role];
    return Array.isArray(keys) ? keys.map(String) : [];
}

/*
 * Edit Options on a dry run of a task that its own dialog starts, such as Set Episode Order in
 * Media Servers, Restore Watch History, Move to Trash, or Delete Title.
 *
 * `app/task-picker` reads what the dry run ran with from GET /ui/tasks/{id}/edit-options, whose
 * `dialog` names the dialog that starts the task, and hands it to that dialog's module through
 * DRY_RUN_EDIT_EVENT on the document, because each of those modules imports more than the Run Task
 * module may. The module opens its dialog on the dry run's choices, and nothing runs until the
 * person presses the dialog's own button. It lives here rather than in a module of its own,
 * because every page loads this module already and the Media page holds to a budget of files.
 */
/** The event on the document that carries a dry run's choices to the dialog that starts its task. */
export const DRY_RUN_EDIT_EVENT = "dry-run-edit-dialog";

/**
 * @typedef {{job_id: number, task_key: string, dialog: string, options: Record<string, unknown>,
 *     targets: Array<{type: string, path: string, id?: number}>}} DialogEdit
 */

/**
 * Hands a dry run's choices to the dialog that starts its task.
 *
 * @param {DialogEdit} edit
 */
export function openDryRunDialog(edit) {
    document.dispatchEvent(new CustomEvent(DRY_RUN_EDIT_EVENT, {detail: edit}));
}

export const dom = {
    /** Resolves a control in one builder's template browser. */
    templateEl: (type, part) => document.getElementById(type + "-builder-templates-" + part),
    templateCheckboxes: type => document.getElementById(type + "-builder-templates-list")?.querySelectorAll("input[type=checkbox]") || [],
    // --- Table ---
    tableWrapper: () => document.getElementById("media-table-wrapper"),
    tableOverlay: () => document.getElementById("media-table-overlay"),
    mediaFilters: () => document.getElementById("media-filters"),
    selectAllCb: () => document.getElementById("select-all-cb"),
    tableOptionsMenu: () => document.getElementById("table-options-menu"),
    tableOptionsBtn: () => document.getElementById("table-options-btn"),
    tableOptionsSelectMode: () => document.getElementById("table-options-select-mode"),
    filterOptionsMenu: () => document.getElementById("filter-options-menu"),
    filterOptionsBtn: () => document.getElementById("filter-options-btn"),
    viewMode: () => document.getElementById("view-mode"), // --- Preset dropdowns ---
    columnPresetId: () => document.getElementById("column-preset-id"),
    filterPresetLibraryWarning: () => document.getElementById("filter-preset-library-warning"),
    filterColumnPresetId: () => document.getElementById("filter-column-preset-id"), // --- Filter form ---
    presetId: () => document.getElementById("preset-id"),
    filterLibraryIds: () => document.getElementById("filter-library-ids"),
    filterQ: () => document.getElementById("filter-q"),
    filterPath: () => document.getElementById("filter-path"),
    filterSort: () => document.getElementById("filter-sort"),
    filterDir: () => document.getElementById("filter-dir"),
    filterView: () => document.getElementById("filter-view"),
    filterPage: () => document.getElementById("filter-page"),
    // --- Column builder ---
    columnBuilderModal: () => document.getElementById("column-builder-modal"),
    columnBuilderStatus: () => document.getElementById("column-builder-status"),
    filterBuilderStatus: () => document.getElementById("filter-builder-status"),
    styleBuilderStatus: () => document.getElementById("style-builder-status"),
    columnBuilderPanel: () => document.getElementById("column-builder-panel"),
    columnBuilderName: () => document.getElementById("column-builder-name"),
    columnBuilderPresetId: () => document.getElementById("column-builder-preset-id"),
    columnBuilderRows: () => document.getElementById("column-builder-rows"),
    columnBuilderModeLabel: () => document.getElementById("column-builder-mode-label"),
    columnBuilderHamburgerMenu: () => document.getElementById("column-builder-hamburger-menu"), // --- Filter builder ---
    filterBuilderModal: () => document.getElementById("filter-builder-modal"),
    filterBuilderName: () => document.getElementById("filter-builder-name"),
    filterBuilderPresetId: () => document.getElementById("filter-builder-preset-id"),
    filterBuilderRows: () => document.getElementById("filter-builder-rows"),
    filterBuilderConditionGuide: () => document.getElementById("filter-builder-condition-guide"),
    filterBuilderHamburgerMenu: () => document.getElementById("filter-builder-hamburger-menu"), // --- Style builder ---
    styleBuilderModal: () => document.getElementById("style-builder-modal"),
    styleBuilderHamburgerMenu: () => document.getElementById("style-builder-hamburger-menu"), // --- Detail panel ---
    detailPanel: () => document.getElementById("media-detail-panel"),
    // --- Actions bar ---
    actionsStatus: () => document.getElementById("actions-status"),
    actionsSelectionCount: () => document.getElementById("actions-selection-count"),
    actionsRunTaskBtn: () => document.getElementById("actions-run-task-btn"),
    actionsPinnedTasks: () => document.getElementById("actions-pinned-tasks"),
    mediaActionsPanel: () => document.getElementById("media-actions-panel"), // --- Task picker ---
    taskPickerModal: () => document.getElementById("task-picker-modal"),
    taskPickerCatalogStatus: () => document.getElementById("task-picker-catalog-status"),
    taskPickerTiles: () => document.getElementById("task-picker-tiles"),
    taskPickerCatList: () => document.getElementById("task-picker-cat-list"),
    taskPickerSearch: () => document.getElementById("task-picker-search"),
    taskPickerTitle: () => document.getElementById("task-picker-title"),
    taskPickerSubtitle: () => document.getElementById("task-picker-subtitle"),
    taskPickerConfigure: () => document.getElementById("task-picker-configure"),
    taskPickerBrowse: () => document.getElementById("task-picker-browse"),
    taskPickerOptionFields: () => document.getElementById("task-picker-option-fields"),
    taskPickerBackBtn: () => document.getElementById("task-picker-back-btn"),
    taskPickerPresetBar: () => document.getElementById("task-picker-preset-bar"),
    taskPickerNewPresetInput: () => document.getElementById("task-picker-new-preset-input"),
    taskPickerSavedBanner: () => document.getElementById("task-picker-saved-banner"),
    // --- History modal ---
    historyModal: () => document.getElementById("history-modal"),
    historyModalTitle: () => document.getElementById("history-modal-title"),
    historyModalSubtitle: () => document.getElementById("history-modal-subtitle"),
    historyModalBody: () => document.getElementById("history-modal-body"), // --- Path nav ---
    pathNavBar: () => document.getElementById("path-nav-bar"),
    pathNavInput: () => document.getElementById("path-nav-input"),
    pathNavInputWrap: () => document.getElementById("path-nav-input-wrap"),
    pathNavCrumbs: () => document.getElementById("path-nav-crumbs"),
    pathNavBack: () => document.getElementById("path-nav-back"),
    pathNavForward: () => document.getElementById("path-nav-forward"),
    pathNavUp: () => document.getElementById("path-nav-up"),
    pathNavRefresh: () => document.getElementById("path-nav-refresh"),
    pathNavScanBtn: () => document.getElementById("path-nav-scan-btn"),
    pathNavEditPath: () => document.getElementById("path-nav-edit-path"),
    pathNavFavoritesBtn: () => document.getElementById("path-nav-favorites-btn"),
    pathNavFavoritesPanel: () => document.getElementById("path-nav-favorites-panel"),
    pathNavFavoritesWrap: () => document.getElementById("path-nav-favorites-wrap"),
    pathNavRecentPathsBtn: () => document.getElementById("path-nav-recent-paths-btn"),
    pathNavRecentPathsPanel: () => document.getElementById("path-nav-recent-paths-panel"),
    pathNavRecentPathsWrap: () => document.getElementById("path-nav-recent-paths-wrap"),
    pathNavSubfolderPanel: () => document.getElementById("path-nav-subfolder-panel"),
    libraryPanel: () => document.getElementById("library-stats-panel"),
    libraryPanelLoader: () => document.getElementById("library-stats-panel-loader"), // --- Modals / overlays ---
    ctxDialogAnchor: () => document.getElementById("ctx-dialog-anchor"),
    titleTagDialogMount: () => document.getElementById("title-tag-dialog-mount"),
    taskLogModal: () => document.getElementById("task-log-modal"),
    taskLogBody: () => document.getElementById("task-log-modal-body"),
    taskLogSaved: () => document.getElementById("task-log-saved"),
    taskLogTimes: () => document.getElementById("task-log-times"),
    taskLogDetail: () => document.getElementById("task-log-detail"),
    taskLogProgress: () => document.getElementById("task-log-progress"),
    taskLogStatus: () => document.getElementById("task-log-status"),
    taskLogFollow: () => document.getElementById("task-log-follow"),
    taskLogBottom: () => document.getElementById("task-log-bottom"),
    taskLogModalAnchor: () => document.getElementById("task-log-modal-anchor"),
    previewModalOverlay: () => document.getElementById("preview-modal-overlay"),
    cliViewerOverlay: () => document.getElementById("cli-viewer-overlay"), // --- Search ---
    topSearch: () => document.getElementById("top-search"),
    topSearchSuggestions: () => document.getElementById("top-search-suggestions"), // --- Sidebar ---
    scanLibrariesBtn: () => document.getElementById("scan-libraries-btn"),
    sidebarScanActivity: () => document.getElementById("sidebar-scan-activity"),
    taskActivityContent: () => document.getElementById("task-activity-content"), // --- Task monitor modal ---
    taskMonitorModal: () => document.getElementById("task-monitor-modal"),
    taskMonitorFooter: () => document.getElementById("task-monitor-footer"),
    taskMonitorDuration: () => document.getElementById("tm-run-duration"),
    taskMonitorDurationLabel: () => document.getElementById("tm-run-duration-label"),
    taskMonitorInner: () => document.getElementById("task-monitor-inner"),
    taskMonitorStream: () => document.getElementById("task-monitor-stream"),
    taskMonitorProgress: () => document.getElementById("task-monitor-progress"),
    taskMonitorProgressPct: () => document.getElementById("task-monitor-progress-pct"),
    taskMonitorProgressStatus: () => document.getElementById("task-monitor-progress-status"),
    taskMonitorProgressLog: () => document.getElementById("task-monitor-progress-log"),
    taskMonitorCancelBtn: () => document.getElementById("task-monitor-cancel-btn"),
    taskMonitorResultsLink: () => document.getElementById("task-monitor-results-link"),
    taskMonitorFilterSearch: () => document.getElementById("tmf-search-input"),
    taskMonitorPageMeta: () => document.getElementById("tmr-page-meta"),
    // The Logs settings page.
    logsViewer: () => document.getElementById("logs-viewer"),
    logsViewerModal: () => document.getElementById("logs-viewer-modal"),
    logsOpenViewer: () => document.getElementById("logs-open-viewer"),
    logsCloseViewer: () => document.getElementById("logs-close-viewer"),
    logsTextFilter: () => document.getElementById("logs-text-filter"),
    logsFollowToggle: () => document.getElementById("logs-follow-toggle"),
    logsDownloadCurrent: () => document.getElementById("logs-download-current"),
    logsJumpBottom: () => document.getElementById("logs-jump-bottom"),
    logsFileTableBody: () => document.getElementById("logs-file-table-body"),
    logsFileInventory: () => document.getElementById("logs-file-inventory"),
    statusMeasureStatus: () => document.getElementById("status-measure-status"),
    trashMeasureStatus: () => document.getElementById("trash-measure-status"),

    // --- Registry-backed control lookup ---
    /** @param {string} key @returns {HTMLElement|null} */
    controlEl(key) {
        const descriptors = getDescriptors();
        const found = descriptors.find(/** @param {{key: string, domId: string}} d */(d) => d.key === key);
        return found ? document.getElementById(found.domId) : null;
    },
};
