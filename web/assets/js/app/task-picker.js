import {requestJson} from "app/json-request";
import {dom, openDryRunDialog, taskKey as roleKey} from "app/dom";
import {csrfToken} from "app/csrf";
import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {escapeHtml, extractErrorMessage, isMediaTablePage, liveUpdateLog, markedHtml, nameHtml, optionNameHtml, pathHtml, plainText, settingsLinkHtml, settingsPath} from "app/core";
import {badgeHtml} from "app/badge";
import {calloutHtml} from "app/callout";
import {pathBaseName} from "app/client-paths";
import {confirmDialog} from "app/confirm";
import {emptyLineHtml} from "app/empty-state";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {syncModalFocus} from "app/modal-focus";
import {hasHelpTopic, taskHelpTopic} from "app/help-topics";
import {ICON_GLYPHS, iconClasses, iconGlyph, iconHtml} from "app/icons";
import {getFolderPicker, loadFolderPicker} from "app/folder-picker";
import {GLOBAL_READ_ONLY_REASON, isLibraryReadOnly, readOnlyNoticeHtml} from "app/library-access";
import {getPageId} from "app/page-init";
import {tableViewQuery, tableViewSummary, tableViewWords} from "app/task-picker-view";
import {getUnifiedSelection, markJobLaunchedFromSelection} from "app/row-selection";
import {queueAffectedRowsForTask} from "app/row-status";
import {getSelectionCount, getSelectionPayload, isPathWithin} from "app/selection-model";
import {tableMayNarrow} from "app/table-narrowing";
import {focusedFileId} from "app/row-focus";
import {gridFileRowElement} from "app/grid-row-element";
import {
    getSelectionSummarySnapshot,
    whenSelectionCounted,
} from "app/selection-summary";
import {isSelectionCounting, selectionCountText, selectionReadoutText} from "app/selection-count-text";
import {renderOptionFields, taskNoticeHtml, taskNoticeIcon, taskNoticesHtml} from "app/task-picker-fields";
import {differsFromFieldDefault} from "app/task-field-defaults";
import {createTaskOptionsEditor, getTaskOptionsEditor} from "app/task-options-editor";
import {runSummaryHtml} from "app/task-run-summary";
import {foldStrip, toggleFoldMenu, watchStrip} from "app/strip-fold";
import {setInlineStatus} from "app/inline-status";
import {appState} from "app/state";
import {collectFilterParams} from "app/presets";
import {
    foldersScope,
    onOutsideChange,
    outsidePathChanged,
    outsideTarget,
    refreshOutsideAvailability,
    resetOutside,
    setFoldersScope,
} from "app/task-picker-outside";
import {installPinOrder} from "app/task-picker-pin-order";
import {
    onPinnedTasksChange,
    refreshPinnedTasks,
    reorderPinnedTasks,
    sortPinnedTasksAlphabetically,
    togglePinnedTask,
} from "app/task-pins";
import {dismissToast, toast} from "app/toast";

/**
 * Deduplicates a unified selection list, holding both files and folders, so a file also
 * covered by a selected ancestor folder counts once. Without it a selection reads as one
 * folder and one file where the file is inside that folder.
 * @param {Array<{type: string, path?: string}>} unified
 * @returns {{fileCount: number, folderCount: number}}
 */
function dedupedUnifiedCounts(unified) {
    const folders = unified.filter((i) => i.type === "folder");
    const files = unified.filter((i) => i.type === "file");
    const coveredCount = files.filter((f) => folders.some((fo) => isPathWithin(String(f.path || ""), String(fo.path || "")))).length;
    return {fileCount: files.length - coveredCount, folderCount: folders.length};
}

/**
 * The pending folders committed to appState.pickerFolderSelection by Continue or a category click.
 * The selection resets when the picker opens.
 * @type {string[]}
 */
let _pendingFolderSelection = [];
let _folderSelectionOwnsScope = false;

/** Whether the folder step was opened from the options, which Continue then returns to as they were. */
let _changingTarget = false;

/**
 * The dry run whose options Edit Options opened the picker on, as GET /ui/tasks/{id}/edit-options
 * answers it, or the staged files Run Again with Other Options opened it on, as GET
 * /ui/staged/rerun-options answers it with `staged_ids`, or null for an ordinary Run Task. While it
 * is set the picker shows that task's options alone, its targets are the run's, and a launch
 * starts the edited run. `launching` marks a close that a launch made, which reopens no monitor
 * itself, and `opener` is the control a closed dialog gives the focus back to on Staged Files.
 * @typedef {{job_id?: number, staged_ids?: number[], banner?: string, task_key: string, dialog?: string, options: Record<string, unknown>, targets: Array<{type: string, path: string, id?: number}>, scope: string, view_summary: string, preset_ids: string[], notices: Array<{message: string, type: string}>, launching?: boolean, opener?: HTMLElement|null}} DryRunEdit
 * @type {DryRunEdit|null}
 */
let _edit = null;

/** The help topic of Run Task itself, which the dialog's header names. */
const RUN_TASK_HELP_TOPIC = "dialog:run-task";

/** The sidebar entry that lists the pinned tasks rather than a category. */
const PINNED_CATEGORY = "pinned";

/** @type {Promise<boolean>|null} */
let taskDefinitionsRequest = null;
let taskDefinitionsLoaded = false;
let taskDefinitionsError = "";
let pickerOpenSequence = 0;

/** Shares the first catalog request and retains a successful answer for this tab. */
function loadTaskDefinitions() {
    if (taskDefinitionsRequest) {
        return taskDefinitionsRequest;
    }
    taskDefinitionsRequest = (async () => {
        const response = await requestJson("/ui/media/task-definitions");
        if (!response.ok || !Array.isArray(response.data?.data)) {
            taskDefinitionsError = response.message || "Could not load tasks. Close Run Task and open it to try again.";
            return false;
        }
        appState.taskDefinitions = response.data.data;
        taskDefinitionsLoaded = true;
        taskDefinitionsError = "";
        return true;
    })();
    void taskDefinitionsRequest.then((loaded) => {
        if (!loaded) {
            taskDefinitionsRequest = null;
        }
    });
    return taskDefinitionsRequest;
}

/** @param {string} taskKey */
function getTaskDefByKey(taskKey) {
    return appState.taskDefinitions.find((d) => d.key === taskKey) ?? null;
}

/**
 * What a task that reads no file or folder covers, such as "every trash folder", or "" for a
 * task that runs on its targets.
 * @param {Record<string, unknown> | null | undefined} def
 * @returns {string}
 */
function fixedTarget(def) {
    return typeof def?.fixed_target === "string" ? def.fixed_target : "";
}

/**
 * Whether the task takes no files or folders from the picker: its target is the table's view,
 * or it covers a fixed target of its own.
 * @param {Record<string, unknown> | null | undefined} def
 */
function takesNoTargets(def) {
    return def?.targets_table_view === true || fixedTarget(def) !== "";
}

/**
 * Returns the items a launch from the picker acts on.
 *
 * The dashboard's folder step wins while it owns the scope. A right-click names its own
 * target, so it wins over the table selection, and a row left checked in the table never
 * replaces it. The folders the step committed are the last resort.
 *
 * @returns {Array<{type: string, id?: number, path?: string, name?: string}>}
 */
function pickerTargets() {
    if (_edit) {
        return _edit.targets;
    }
    const committedFolders = appState.pickerFolderSelection.map((path) => ({type: "folder", path, name: path}));
    if (_folderSelectionOwnsScope) {
        return committedFolders;
    }
    const override = appState.pickerContextOverride;
    if (override && override.length > 0) {
        return override;
    }
    const unified = getUnifiedSelection();
    return unified.length > 0 ? unified : committedFolders;
}

/** The tasks eligible for the current selection's size. */
function getEligibleTasks() {
    const override = appState.pickerContextOverride;
    let selCount = getSelectionCount();
    if (_folderSelectionOwnsScope) {
        selCount = appState.pickerFolderSelection.length;
    } else if (override && override.length > 0) {
        selCount = override.length;
    }
    return appState.taskDefinitions.filter((d) => {
        // One rule covers every scope: the modal lists the tasks whose complete and safe
        // launch it can author. The server computes this from the task's declaration, so a
        // plan-driven file operation and an unattended system chore are false, and a
        // scan-family system task that is useful by hand is true.
        if (d.task_picker_eligible === false || d.requires_plan === true) {
            return false;
        }
        // A task whose target is the table's view runs from the Media page alone, where the
        // view exists, and never from a folder the folder step chose.
        if (d.targets_table_view === true) {
            return isMediaTablePage();
        }
        // A task with a fixed target ignores the selection, so its size never refuses it.
        if (fixedTarget(d) !== "") {
            return true;
        }
        if (selCount > 1 && !d.supports_multi_select) {
            return false;
        }
        return true;
    });
}

function renderPinnedTasksStrip() {
    const strip = document.getElementById("actions-pinned-tasks");
    if (!strip) {
        return;
    }

    const eligible = getEligibleTasks();
    const eligibleIds = new Set(eligible.map((d) => d.key));

    const html = appState.pinnedTaskKeys
        .filter((id) => eligibleIds.has(id))
        .map((id) => {
            const def = getTaskDefByKey(id);
            if (!def) {
                return "";
            }
    const icon = String(def.icon || iconGlyph("task-fallback"));
            const label = escapeHtml(String(def.label || id));
            // The title stays the task's name, because the folded menu labels its items with it,
            // and pressing a refused task says why in a toast.
            const refused = taskRefusalReason(def) !== "" ? " aria-disabled=\"true\"" : "";
            return `<button class="btn btn--sm pinned-task-btn" type="button"
                        data-task-key="${escapeHtml(id)}"
                        data-tooltip="${label}"${refused}
                        data-action="task-picker.launch-pinned">
                        <i class="fa-solid ${escapeHtml(icon)} button-icon" aria-hidden="true"></i>${label}
                    </button>`;
        })
        .join("");

    strip.innerHTML = html;
    foldPinnedTasks(strip);
    if (strip.parentElement) {
        watchStrip(strip.parentElement, () => foldPinnedTasks(strip));
    }
}

/**
 * Folds the pinned tasks that do not fit beside Choose Task.
 *
 * @param {HTMLElement} strip
 */
function foldPinnedTasks(strip) {
    let more = /** @type {HTMLButtonElement|null} */ (strip.querySelector("[data-action='task-picker.more-pinned']"));
    if (!more) {
        more = document.createElement("button");
        more.type = "button";
        more.className = "btn btn--sm";
        more.dataset.action = "task-picker.more-pinned";
    }
    foldStrip(strip, /** @type {HTMLElement[]} */ (Array.from(strip.querySelectorAll("[data-task-key]"))), more);
}

/**
 * The pinned tasks, the tiles, the configure step and the launch.
 */
/** True where there is neither a media-table selection nor a right-click override to run a task against. */
function hasNoMediaSelection() {
    return getSelectionCount() === 0
        && !(appState.pickerContextOverride && appState.pickerContextOverride.length > 0);
}

function openTaskPicker() {
    return openTaskPickerAtFolderStep(getPageId() === "dashboard" && hasNoMediaSelection());
}

/** Opens the task picker at the library-root folder selection step. */
function openTaskPickerForFolders() {
    return openTaskPickerAtFolderStep(true);
}

/**
 * @param {boolean} startWithFolders
 * @param {string} [configureTaskKey]
 * @param {DryRunEdit|null} [edit]  the dry run Edit Options opens the picker on
 */
async function openTaskPickerAtFolderStep(startWithFolders, configureTaskKey = "", edit = null) {
    const modal = document.getElementById("task-picker-modal");
    if (!modal) {
        return;
    }
    _edit = edit;
    appState.pickerCategory = "all";
    appState.pickerFilter = "";
    appState.pickerFolderSelection = [];
    _folderSelectionOwnsScope = startWithFolders;
    _changingTarget = false;
    _pendingFolderSelection = [];
    getFolderPicker("task-picker-folders-picker")?.clear();
    resetOutside();

    const sequence = ++pickerOpenSequence;
    if (modal.hidden) {
        // Escape closes the picker and returns focus to the control that opened it.
        pickerEscapeLayer = pushLayer({element: modal, dismiss: closeTaskPicker, returnFocus: focusedOpener()});
    }
    modal.hidden = false;
    modal.setAttribute("aria-hidden", "false");
    const status = dom.taskPickerCatalogStatus();
    if (!taskDefinitionsLoaded) {
        for (const id of ["task-picker-browse", "task-picker-configure", "task-picker-folders-actions", "task-picker-back-btn"]) {
            const panel = document.getElementById(id);
            if (panel) {
                panel.hidden = true;
            }
        }
        setInlineStatus(status, "Loading tasks…", {busy: true});
        const loaded = await loadTaskDefinitions();
        if (sequence !== pickerOpenSequence || modal.hidden) {
            return;
        }
        if (!loaded) {
            setInlineStatus(status, taskDefinitionsError, {tone: "error"});
            return;
        }
    }
    if (status) {
        status.hidden = true;
    }
    showTaskPickerBrowse();
    if (configureTaskKey !== "") {
        const definition = getTaskDefByKey(configureTaskKey);
        if (definition) {
            appState.pickerTaskKey = configureTaskKey;
            if (needsFolderStep(definition)) {
                showTaskPickerFolders();
            } else {
                showTaskPickerConfigure(definition);
            }
        }
    }
    ensurePinOrder();
    const search = /** @type {HTMLInputElement | null} */ (document.getElementById("task-picker-search"));
    if (search) {
        search.value = "";
        search.focus();
    }
}

/** @type {import("app/escape-layers").EscapeLayer|null} */
let pickerEscapeLayer = null;

function closeTaskPicker() {
    const edit = _edit;
    _edit = null;
    closeAddFilterMenu();
    optionsEditor?.destroy();
    optionsEditor = null;
    pickerOpenSequence++;
    const modal = document.getElementById("task-picker-modal");
    if (!modal) {
        return;
    }
    pickerEscapeLayer?.release();
    pickerEscapeLayer = null;
    modal.hidden = true;
    modal.setAttribute("aria-hidden", "true");
    appState.pickerTaskKey = null;
    appState.pickerContextOverride = null;
    appState.pickerFolderSelection = [];
    _folderSelectionOwnsScope = false;
    _pendingFolderSelection = [];
    narrowedTargets = {key: "", files: null};
    narrowedRequest++;
    getFolderPicker("task-picker-folders-picker")?.clear();
    // Edit Options closed the dry run's monitor to open the picker, so closing the picker without
    // a launch goes back to it, with the focus on Edit Options. Run Again with Other Options opened
    // it from Staged Files, so the focus goes back to the button that opened it.
    if (edit && !edit.launching) {
        returnFromEdit(edit, false, 0);
    }
}

/**
 * Where an edited run's dialog goes back to: a dry run's monitor, or on Staged Files the control
 * that opened the dialog. Run & Monitor opens the new run's monitor instead.
 * @param {DryRunEdit} edit
 * @param {boolean} monitorOpens  whether the new run's monitor opens
 * @param {number} jobId  the new run, or 0
 */
function returnFromEdit(edit, monitorOpens, jobId) {
    if (edit.staged_ids === undefined) {
        openMonitorOf(monitorOpens ? jobId : Number(edit.job_id || 0), !monitorOpens);
        return;
    }
    if (monitorOpens) {
        openMonitorOf(jobId);
        return;
    }
    if (edit.opener instanceof HTMLElement && edit.opener.isConnected) {
        edit.opener.focus();
    }
}

/**
 * Opens a run's Task Monitor, where the page has the monitor's anchor.
 * @param {number|string} jobId
 * @param {boolean} [focusEditOptions]  whether the focus goes to the monitor's Edit Options once it shows
 */
function openMonitorOf(jobId, focusEditOptions = false) {
    const anchor = document.getElementById("task-log-modal-anchor");
    if (Number(jobId) < 1 || anchor === null || typeof window.htmx === "undefined") {
        return;
    }
    if (focusEditOptions) {
        focusEditOptionsWhenShown(anchor);
    }
    window.htmx.ajax("GET", "/partials/task-monitor/" + encodeURIComponent(String(jobId)), {target: "#task-log-modal-anchor", swap: "innerHTML"});
}

/**
 * Puts the focus on the monitor's Edit Options once the monitor's answer is swapped in, which
 * comes after its request ends. The dialog takes the focus as it opens, so the modal stack is
 * read first and Edit Options takes the focus from the dialog. A monitor that never shows gives
 * up after ten seconds.
 * @param {HTMLElement} anchor  the monitor's anchor
 */
function focusEditOptionsWhenShown(anchor) {
    const focus = () => {
        const button = anchor.querySelector("#task-monitor-footer [data-action='task-monitor.edit-options']");
        if (!(button instanceof HTMLElement)) {
            return false;
        }
        syncModalFocus();
        button.focus();
        return true;
    };
    const watch = new MutationObserver(() => {
        if (focus()) {
            watch.disconnect();
        }
    });
    watch.observe(anchor, {childList: true, subtree: true});
    setTimeout(() => watch.disconnect(), 10000);
}

/**
 * Edit Options: opens Run Task on dry run `jobId`'s task, with its options over the task's
 * current defaults, its files, folders, or scope as the target, and Dry Run on, on whatever page
 * the Task Monitor shows it. A page without Run Task gets the dialog first. A task its own dialog
 * starts opens that dialog instead, through `app/dom`.
 *
 * @param {string} jobId
 * @param {() => void} [beforeOpen]  runs once the dry run's options are read, as the dialog opens
 * @returns {Promise<boolean>}  whether the dialog opened
 */
async function openDryRunOptions(jobId, beforeOpen = () => {}) {
    const response = await requestJson(`/ui/tasks/${encodeURIComponent(jobId)}/edit-options`);
    const edit = response.ok && response.data?.ok ? /** @type {DryRunEdit} */ (response.data.data) : null;
    if (!edit) {
        toast.error(extractErrorMessage(response.data, "The options of the dry run could not be read."));
        return false;
    }
    // A task its own dialog starts reopens that dialog on the dry run's choices.
    if (String(edit.dialog ?? "run-task") !== "run-task") {
        beforeOpen();
        openDryRunDialog(/** @type {import("app/dom").DialogEdit} */ (/** @type {unknown} */ (edit)));
        return true;
    }
    if (!(await ensureTaskPickerModal())) {
        toast.error("Run Task could not be opened. Reload the page and try again.");
        return false;
    }
    if (!(await loadTaskDefinitions())) {
        toast.error(taskDefinitionsError);
        return false;
    }
    const def = getTaskDefByKey(String(edit.task_key));
    const refusal = def ? taskRefusalSentence(/** @type {Record<string, unknown>} */ (def)) : "Run Task does not start this task.";
    if (refusal !== "") {
        toast.error(refusal);
        return false;
    }
    beforeOpen();
    await openTaskPickerAtFolderStep(false, String(edit.task_key), edit);
    return true;
}

/**
 * Run Again with Other Options: opens Run Task on the staged files' task with the options of the
 * run that staged them, their originals as the target, and the lines that say what happens to
 * the outputs that wait. A launch runs the task again through POST /ui/staged/rerun, and the new
 * outputs take the old ones' places once they exist.
 *
 * @param {string[]} stagedIds
 * @param {HTMLElement|null} [opener]  the control the focus goes back to when the dialog closes
 * @returns {Promise<boolean>}  whether the dialog opened
 */
async function openStagedRerun(stagedIds, opener = null) {
    const response = await requestJson(`/ui/staged/rerun-options?ids=${encodeURIComponent(stagedIds.join(","))}`);
    const edit = response.ok && response.data?.ok ? /** @type {DryRunEdit} */ (response.data.data) : null;
    if (!edit) {
        toast.error(extractErrorMessage(response.data, "The options of the staged files could not be read."));
        return false;
    }
    edit.opener = opener;
    if (!(await ensureTaskPickerModal())) {
        toast.error("Run Task could not be opened. Reload the page and try again.");
        return false;
    }
    if (!(await loadTaskDefinitions())) {
        toast.error(taskDefinitionsError);
        return false;
    }
    if (!getTaskDefByKey(String(edit.task_key))) {
        toast.error("Run Task does not start this task.");
        return false;
    }
    await openTaskPickerAtFolderStep(false, String(edit.task_key), edit);
    return true;
}

/**
 * Adds the Run Task dialog to a page that has none, such as Settings, where a dry run's Task
 * Monitor offers Edit Options too.
 * @returns {Promise<boolean>}  whether the page has the dialog
 */
async function ensureTaskPickerModal() {
    if (document.getElementById("task-picker-modal")) {
        return true;
    }
    let html = "";
    try {
        const response = await fetch("/partials/task-picker-modal", {credentials: "same-origin"});
        html = response.ok ? await response.text() : "";
    } catch {
        html = "";
    }
    const template = document.createElement("template");
    template.innerHTML = html.trim();
    const modal = template.content.querySelector("#task-picker-modal");
    if (!(modal instanceof HTMLElement) || document.getElementById("task-picker-modal")) {
        return document.getElementById("task-picker-modal") !== null;
    }
    document.body.appendChild(modal);
    window.htmx?.process(modal);
    return true;
}

/**
 * Whether the picker's targets are the table selection itself, as when the mixed selection's
 * menu opens the picker, so the selection's own count answers for them.
 *
 * @param {Array<{type: string, id?: number, path?: string}>} targets
 * @returns {boolean}
 */
function targetsAreTheSelection(targets) {
    const payload = getSelectionPayload();
    const files = targets.filter((i) => i.type === "file").map((i) => Number(i.id)).sort((a, b) => a - b);
    const folders = targets.filter((i) => i.type === "folder").map((i) => String(i.path || "")).sort();
    return JSON.stringify(files) === JSON.stringify([...payload.files].map(Number).sort((a, b) => a - b))
        && JSON.stringify(folders) === JSON.stringify([...payload.folders].sort());
}

/**
 * The picker's subtitle, such as "6 files selected across 1 folder".
 *
 * While a selected folder waits for the server's count it says that Tabularr is counting, and
 * it asks to be drawn again on the open picker when the count arrives.
 *
 * @returns {string}
 */
function getTaskPickerSelectionSubtitle() {
    const narrowed = narrowedFileCount();
    if (narrowed !== null) {
        return countText(narrowed, "file selected", "files selected");
    }
    if (_folderSelectionOwnsScope && appState.pickerFolderSelection.length > 0) {
        const n = appState.pickerFolderSelection.length;
        return countText(n, "folder selected", "folders selected");
    }
    if (_folderSelectionOwnsScope) {
        return "Choose a task, then its folders";
    }
    const override = appState.pickerContextOverride;
    if (override && override.length > 0 && !targetsAreTheSelection(override)) {
        const {fileCount, folderCount} = dedupedUnifiedCounts(override);
        if (folderCount > 0 && fileCount === 0) {
            return countText(folderCount, "folder selected", "folders selected");
        }
        return selectionCountText(fileCount, folderCount);
    }
    // This reuses the server-verified snapshot the selection band uses, which
    // app/selection-summary owns, so a file covered by a selected folder is not counted twice
    // here either.
    const snapshot = getSelectionSummarySnapshot();
    if (snapshot.files === 0 && snapshot.folders === 0 && appState.pickerFolderSelection.length > 0) {
        const n = appState.pickerFolderSelection.length;
        return countText(n, "folder selected", "folders selected");
    }
    if (isSelectionCounting(snapshot)) {
        whenSelectionCounted(redrawCounts);
    }
    return selectionReadoutText(snapshot);
}

/** Counts each render of the target chip, so a slow rejected-count answer for an earlier one is dropped. */
let targetPreviewRender = 0;

/** The options step's target row. */
function targetHost() {
    return document.getElementById("task-picker-target");
}

/**
 * The count of a selection, such as "3 files and 2 folders". A file inside a selected folder
 * counts with its folder, so the files counted are only those outside every chosen folder.
 * @param {Array<{type: string, path?: string}>} unified
 * @returns {{lead: string, rest: string}}  the count that stands out and what follows it
 */
function targetCount(unified) {
    const {fileCount, folderCount} = dedupedUnifiedCounts(unified);
    const fileText = countText(fileCount, "file", "files");
    const folderText = countText(folderCount, "folder", "folders");
    if (fileCount > 0 && folderCount > 0) {
        return {lead: fileText, rest: ` and ${folderText}`};
    }
    return {lead: fileCount > 0 ? fileText : folderText, rest: ""};
}

/**
 * The target as the summary line names it, or "" with nothing chosen.
 * @param {Record<string, unknown>} def
 */
function targetText(def) {
    if (_edit && def.targets_table_view === true) {
        return "the dry run's view";
    }
    if (_edit && fixedTarget(def) === "" && _edit.targets.length === 0 && _edit.scope !== "") {
        return _edit.scope.charAt(0).toLowerCase() + _edit.scope.slice(1);
    }
    if (def.targets_table_view === true) {
        const {files} = tableViewSummary();
        return files === "" ? "this view" : `this view, ${files} files`;
    }
    if (fixedTarget(def) !== "") {
        return fixedTarget(def);
    }
    const unified = pickerTargets();
    if (unified.length === 0) {
        return "";
    }
    const {lead, rest} = chosenCount(unified);
    return lead + rest;
}

/**
 * The count of the chosen targets, or of the files the launch takes from them while the table's
 * filter narrows the chosen folders.
 * @param {Array<{type: string, path?: string}>} unified
 * @returns {{lead: string, rest: string}}
 */
function chosenCount(unified) {
    const narrowed = narrowedFileCount();
    return narrowed === null ? targetCount(unified) : {lead: countText(narrowed, "file", "files"), rest: ""};
}

/**
 * What the table's filter leaves of the chosen targets: the key of the targets and filter it
 * answered, and the number of files it shows, or null when the folders stand whole.
 * @type {{key: string, files: number|null}}
 */
let narrowedTargets = {key: "", files: null};

/** Counts the narrowed-count requests, so a slow answer for earlier targets is dropped. */
let narrowedRequest = 0;

/**
 * The key of the chosen targets under the table's filter.
 * @param {Array<{type: string, path?: string, id?: unknown}>} unified
 * @returns {string}
 */
function narrowedKey(unified) {
    return JSON.stringify(unified.map((i) => [i.type, String(i.path || ""), String(i.id ?? "")])) + "|" + collectFilterParams().toString();
}

/**
 * The number of files a launch takes from the chosen rows while the table's filter narrows
 * their folders, as the selection band counts them, or null when the folders stand whole or
 * the answer has not come.
 * @returns {number|null}
 */
function narrowedFileCount() {
    if (!targetsFromTable()) {
        return null;
    }
    const unified = pickerTargets();
    if (!unified.some((i) => i.type === "folder")) {
        return null;
    }
    return narrowedTargets.key === narrowedKey(unified) ? narrowedTargets.files : null;
}

/**
 * Asks which files of the chosen folders the table shows, as a launch asks, and redraws the
 * counts with the answer.
 */
async function refreshNarrowedCount() {
    if (!targetsFromTable()) {
        return;
    }
    const unified = pickerTargets();
    const folders = /** @type {string[]} */ (unified.filter((i) => i.type === "folder").map((i) => String(i.path || "")));
    const key = narrowedKey(unified);
    if (folders.length === 0 || narrowedTargets.key === key) {
        return;
    }
    const request = ++narrowedRequest;
    const ids = /** @type {number[]} */ (unified.filter((i) => i.type === "file").map((i) => Number(i.id)).filter((id) => id > 0));
    const answer = await tableLaunchTargets(ids, folders);
    if (request !== narrowedRequest) {
        return;
    }
    narrowedTargets = {key, files: "error" in answer ? 0 : answer.folderPaths.length === 0 ? answer.ids.length : null};
    redrawCounts();
}

/** Writes the counts again on the step the picker shows. */
function redrawCounts() {
    const subtitle = document.getElementById("task-picker-subtitle");
    const browse = document.getElementById("task-picker-browse");
    const folders = document.getElementById("task-picker-folders");
    if (subtitle && browse && !browse.hidden && (!folders || folders.hidden)) {
        subtitle.textContent = getTaskPickerSelectionSubtitle();
    }
    const configure = document.getElementById("task-picker-configure");
    const def = getTaskDefByKey(appState.pickerTaskKey || "");
    if (configure && !configure.hidden && def) {
        renderTargetPreview(def);
        refreshRunSummary(def);
    }
}

/**
 * Fills the target row's chip and its path list, which starts hidden behind the chip's Show
 * Paths button. For a task that can stage output, the chip also says how many chosen files were
 * rejected, because the task skips those whatever the run's options say.
 * @param {Record<string, unknown>} def  the chosen task
 */
function renderTargetPreview(def) {
    const render = ++targetPreviewRender;
    const chip = targetHost()?.querySelector("[data-target-chip]");
    const list = targetHost()?.querySelector("[data-target-paths]");
    if (!chip || !(list instanceof HTMLElement)) {
        return;
    }
    if (def.targets_table_view === true) {
        renderViewTarget(chip, list);
        return;
    }
    if (fixedTarget(def) !== "") {
        renderFixedTarget(chip, list, fixedTarget(def));
        return;
    }
    const unified = pickerTargets();
    const files = unified.filter((i) => i.type === "file");
    const folders = unified.filter((i) => i.type === "folder");
    list.hidden = true;
    if (files.length === 0 && folders.length === 0 && _edit && _edit.scope !== "") {
        renderFixedTarget(chip, list, _edit.scope);
        return;
    }
    if (files.length === 0 && folders.length === 0) {
        chip.innerHTML = "";
        list.innerHTML = "";
        return;
    }
    const {lead, rest} = chosenCount(unified);
    const countHtml = `<strong>${lead}</strong>${rest}`;

    /** @param {{type:string, path?:string, name?:string}} i */
    const pathOf = (i) => String(i.path || i.name || "");
    const paths = [...folders, ...files].filter((i) => pathOf(i) !== "").slice(0, 5);
    const more = Math.max(0, (files.length + folders.length) - paths.length);

    chip.innerHTML = `<i class="${iconClasses("run-target")}" aria-hidden="true"></i><span>${countHtml} selected</span>`
        + `<button type="button" class="btn btn--link" data-action="task-picker.toggle-paths" aria-expanded="false"${paths.length > 0 ? "" : " hidden"}>Show Paths</button>`;
    list.innerHTML = paths.map((i) => `<li>${pathHtml(pathOf(i))}</li>`).join("") + (more > 0 ? `<li class="task-picker-target-more">and ${formatCount(more)} more</li>` : "");

    if (def.stages_output === true) {
        void showRejectedCount(chip, String(def.key || ""), files, folders.map(pathOf), render);
    }
}

/**
 * Fills the target chip with "This view" and its file count, and lists the view's filter, sort
 * and columns under it, because those decide what the run's file holds.
 * @param {Element} chip
 * @param {HTMLElement} list
 */
function renderViewTarget(chip, list) {
    if (_edit) {
        chip.innerHTML = `<i class="${iconClasses("run-target")}" aria-hidden="true"></i><span><strong>The dry run's view</strong></span>`;
        list.innerHTML = _edit.view_summary === "" ? "" : `<li>${escapeHtml(_edit.view_summary)}</li>`;
        list.hidden = _edit.view_summary === "";
        return;
    }
    const view = tableViewSummary();
    const countHtml = view.files === "" ? "" : `, ${escapeHtml(view.files)} files`;
    chip.innerHTML = `<i class="${iconClasses("run-target")}" aria-hidden="true"></i><span><strong>This view</strong>${countHtml}</span>`;
    const columns = view.columns.length > 0 ? view.columns.join(", ") : "None";
    list.innerHTML = `<li>Filter: ${escapeHtml(view.filter)}</li>`
        + `<li>Sort: ${escapeHtml(view.sort)}</li>`
        + `<li>Columns: ${escapeHtml(columns)}</li>`;
    list.hidden = false;
}

/**
 * Names what a task with a fixed target covers, with no path list, because it reads none.
 * @param {Element} chip
 * @param {HTMLElement} list
 * @param {string} target  such as "every trash folder"
 */
function renderFixedTarget(chip, list, target) {
    const name = target.charAt(0).toUpperCase() + target.slice(1);
    chip.innerHTML = `<i class="${iconClasses("run-target")}" aria-hidden="true"></i><span><strong>${nameHtml(name)}</strong></span>`;
    list.innerHTML = "";
    list.hidden = true;
}

/**
 * Adds "2 files were rejected in Staged Files, so this task skips them" to the target chip when any chosen file was
 * rejected in Staged Files. A failed or stale answer adds nothing.
 * @param {Element} chip
 * @param {string} taskKey
 * @param {Array<{id?: unknown}>} files
 * @param {string[]} folders
 * @param {number} render  the chip render this answer belongs to
 */
async function showRejectedCount(chip, taskKey, files, folders, render) {
    let count = 0;
    const response = await requestJson("/ui/staged/rejections", {json: targetFields(taskKey, files, folders)});
    const json = response.data;
    count = response.ok && json?.ok ? Number(json.data?.count || 0) : 0;
    if (count < 1 || render !== targetPreviewRender) {
        return;
    }
    const note = document.createElement("span");
    note.className = "task-picker-target-rejected";
    note.textContent = `${countText(count, "file was", "files were")} rejected in Staged Files, so this task skips ${count === 1 ? "it" : "them"}`;
    chip.querySelector("span")?.after(note);
}

/**
 * Fills the lines above the options: the task's own, and those it has to say of the chosen files.
 * A failed or stale answer adds nothing.
 * @param {Record<string, unknown>} def
 */
function renderNotices(def) {
    const notices = document.getElementById("task-picker-notices");
    if (!notices) {
        return;
    }
    notices.innerHTML = taskNoticesHtml(def) + (_edit ? _edit.notices.map((notice) => taskNoticeHtml(notice)).join("") : "");
    window.htmx?.process(notices);
    if (def.target_notices === true) {
        void showTargetNotices(notices, String(def.key || ""), targetPreviewRender, taskNoticeIcon(def.notice));
    }
}

/**
 * @param {HTMLElement} notices
 * @param {string} taskKey
 * @param {number} render  the target render this answer belongs to
 * @param {string} icon  the icon of the task's own notice, which the lines share, or ""
 */
async function showTargetNotices(notices, taskKey, render, icon) {
    const unified = pickerTargets();
    const response = await requestJson("/ui/tasks/target-notices", {json: targetFields(
        taskKey,
        unified.filter((i) => i.type === "file"),
        unified.filter((i) => i.type === "folder").map((i) => String(i.path || i.name || "")),
    )});
    const lines = response.ok && response.data?.ok && Array.isArray(response.data.data?.notices) ? response.data.data.notices : [];
    if (render === targetPreviewRender) {
        notices.insertAdjacentHTML("beforeend", lines.map((/** @type {unknown} */ message) => taskNoticeHtml({message, type: "warning"}, icon)).join(""));
    }
}

/**
 * The fields that name a task and the chosen files and folders, which a lookup posts, because a
 * selection of thousands of files is too long for an address.
 * @param {string} taskKey
 * @param {Array<{id?: unknown}>} files
 * @param {string[]} folders
 * @returns {{task_key: string, file_ids: string[], folders: string[]}}
 */
function targetFields(taskKey, files, folders) {
    return {
        task_key: taskKey,
        file_ids: files.map((file) => Number(file.id || 0)).filter((id) => id > 0).map(String),
        folders: folders.filter((folder) => folder !== ""),
    };
}

/**
 * Shows or hides the target row's path list, and says which on the button.
 * @param {Element} button
 */
function togglePickerPaths(button) {
    const list = targetHost()?.querySelector("[data-target-paths]");
    if (!(list instanceof HTMLElement)) {
        return;
    }
    list.hidden = !list.hidden;
    button.textContent = list.hidden ? "Show Paths" : "Hide Paths";
    button.setAttribute("aria-expanded", list.hidden ? "false" : "true");
}

/**
 * Writes the summary line for the form as it stands.
 * @param {Record<string, unknown>} def
 */
function refreshRunSummary(def) {
    const line = document.getElementById("task-picker-summary");
    const editor = pickerEditor(def);
    if (!line || !editor) {
        return;
    }
    line.innerHTML = runSummaryHtml(def, {target: targetText(def), values: editor.collect(), dry: editor.isDryRun()});
}

/**
 * Points the title's help button at the chosen task's page on its options step, and at Run
 * Task's own page on the other steps.
 * @param {Record<string, unknown>|null} def  the task whose options show, or null
 */
function pointHelpAt(def) {
    const button = document.querySelector("#task-picker-modal .help-button");
    if (!(button instanceof HTMLElement)) {
        return;
    }
    const topic = def ? taskHelpTopic(def.key) : "";
    button.dataset.helpTopic = topic !== "" && hasHelpTopic(topic) ? topic : RUN_TASK_HELP_TOPIC;
}

/**
 * Shows the folder step's footer only while the step is shown.
 * @param {boolean} shown
 */
function showFoldersFooter(shown) {
    const footer = document.getElementById("task-picker-folders-actions");
    if (footer) {
        footer.hidden = !shown;
    }
}

function showTaskPickerBrowse(filter = "") {
    const browsePanel = document.getElementById("task-picker-browse");
    const configPanel = document.getElementById("task-picker-configure");
    const foldersPanel = document.getElementById("task-picker-folders");
    const tiles = document.getElementById("task-picker-tiles");
    const searchWrap = document.querySelector("#task-picker-browse .task-picker-search-wrap");
    const sidebar = document.getElementById("task-picker-sidebar");
    const backBtn = document.getElementById("task-picker-back-btn");
    const title = document.getElementById("task-picker-title");
    const subtitle = document.getElementById("task-picker-subtitle");

    if (browsePanel) {
        browsePanel.hidden = false;
    }
    if (configPanel) {
        configPanel.hidden = true;
    }
    if (foldersPanel) {
        foldersPanel.hidden = true;
    }
    showFoldersFooter(false);
    if (tiles) {
        tiles.hidden = false;
    }
    if (searchWrap instanceof HTMLElement) {
        searchWrap.hidden = false;
    }
    if (sidebar) {
        sidebar.classList.remove("is-disabled");
    }
    if (backBtn) {
        backBtn.hidden = true;
    }
    if (title) {
        title.textContent = "Run Task";
    }
    if (subtitle) {
        subtitle.textContent = getTaskPickerSelectionSubtitle();
    }
    void refreshNarrowedCount();

    pointHelpAt(null);
    renderCategorySidebar();
    renderTaskTiles(filter || appState.pickerFilter);
}

/**
 * The folder-selection step, shown in place of the task tiles for a library-scoped launch.
 *
 * The category sidebar advances to task browsing once a folder is selected. The step opens on
 * Library Paths each time it is shown, wherever its picker was left, and keeps every check.
 */
function showTaskPickerFolders() {
    const browsePanel = document.getElementById("task-picker-browse");
    const configPanel = document.getElementById("task-picker-configure");
    const foldersPanel = document.getElementById("task-picker-folders");
    const tiles = document.getElementById("task-picker-tiles");
    const searchWrap = document.querySelector("#task-picker-browse .task-picker-search-wrap");
    const sidebar = document.getElementById("task-picker-sidebar");
    const backBtn = document.getElementById("task-picker-back-btn");
    const title = document.getElementById("task-picker-title");
    const subtitle = document.getElementById("task-picker-subtitle");

    if (browsePanel) {
        browsePanel.hidden = false;
    }
    if (configPanel) {
        configPanel.hidden = true;
    }
    if (foldersPanel) {
        foldersPanel.hidden = false;
    }
    showFoldersFooter(true);
    if (tiles) {
        tiles.hidden = true;
    }
    if (searchWrap instanceof HTMLElement) {
        searchWrap.hidden = true;
    }
    if (sidebar) {
        sidebar.classList.add("is-disabled");
    }
    if (backBtn) {
        backBtn.hidden = true;
    }
    const task = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    const taskLabel = task ? String(task.label || task.key) : "";
    if (title) {
        title.textContent = taskLabel === "" ? "Select Folders" : taskLabel;
    }
    if (subtitle) {
        subtitle.textContent = taskLabel === "" ? "Choose folders to run a task against" : `Choose folders to run ${taskLabel} on`;
    }

    pointHelpAt(null);
    renderCategorySidebar();
    ensureFoldersPickerLoaded();
    showLibraryPaths();
    refreshFoldersSelectionControls();
    void refreshOutsideAvailability();
}

/**
 * Loads the folder-picker panel into the folder-selection step once, and lazily. Most dashboard
 * visits never open Run Task, so walking the filesystem on every page load buys nothing.
 */
function ensureFoldersPickerLoaded() {
    const container = document.getElementById("task-picker-folders-picker");
    if (!container || container.querySelector("[data-folder-picker]") || container.dataset.folderPickerLoading === "1") {
        return;
    }

    container.dataset.folderPickerLoading = "1";
    void loadFolderPicker({
        container,
        multiSelect: true,
        registryId: "task-picker-folders-picker",
        scope: "libraries",
        fill: true,
        // The step opens on Library Paths, and its Up button leads to the libraries.
        libraryLevel: true,
    }).then((picker) => {
        if (_pendingFolderSelection.length > 0) {
            picker.setSelected(_pendingFolderSelection);
        }
        picker.subscribe((paths) => {
            _pendingFolderSelection = paths;
            refreshFoldersSelectionControls();
        });
    }).catch(() => {
        container.innerHTML = emptyLineHtml("Failed to load the folder browser.", {icon: "error-alert", error: true});
    }).finally(() => {
        delete container.dataset.folderPickerLoading;
    });
}

/**
 * Takes the folder step's picker back to Library Paths, the list of every library's paths, when
 * it was left on the Libraries level, on one library, or in a folder, and lists Library Paths
 * again when it was left there, because a run since the last opening may have moved a folder the
 * list names, as Shorten the Title Folder moves a title folder. The picker keeps its checks.
 */
function showLibraryPaths() {
    const container = document.getElementById("task-picker-folders-picker");
    const rows = container?.querySelector("[data-fp-rows]");
    if (!(rows instanceof HTMLElement)) {
        return;
    }
    const picker = getFolderPicker("task-picker-folders-picker");
    if (rows.dataset.level === "" && rows.dataset.parentPath === "") {
        picker?.refresh();
        return;
    }
    picker?.navigateTo("");
}

/**
 * Enables Continue when the folder step has a target the chosen task can take. A task that
 * runs on one folder at a time takes one folder, and the intro says so.
 */
function refreshFoldersSelectionControls() {
    const outside = foldersScope() === "outside";
    const count = outside ? (outsideTarget() !== "" ? 1 : 0) : _pendingFolderSelection.length;
    const task = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    const oneAtATime = task !== null && task.supports_multi_select === false;
    const btn = /** @type {HTMLButtonElement | null} */ (document.getElementById("task-picker-folders-continue-btn"));
    if (btn) {
        btn.disabled = count === 0 || (oneAtATime && count > 1);
    }
    const intro = document.getElementById("task-picker-folders-intro");
    if (intro) {
        intro.textContent = oneAtATime
            ? "Choose one folder. This task runs on one folder at a time."
            : "Choose one or more folders to run a task against.";
    }
}

/**
 * Whether the chosen task still needs the folder step: the picker opened for folders, none
 * is committed yet, and the task takes files or folders at all.
 * @param {Record<string, unknown>} def
 */
function needsFolderStep(def) {
    return _folderSelectionOwnsScope && appState.pickerFolderSelection.length === 0 && !takesNoTargets(def);
}

/**
 * Moves on from a chosen task whose target is settled: a task with nothing to set starts at
 * once, and any other opens its options.
 * @param {Record<string, unknown>} def
 */
function proceedWithTask(def) {
    const schema = Array.isArray(def.options_schema) ? def.options_schema : [];
    if (schema.length === 0) {
        void launchBulkTask(String(def.key || ""), {});
        return;
    }
    showTaskPickerConfigure(def);
}

/** Commits the pending folders and returns whether the picker advances to task browsing. */
function useSelectedFoldersForTaskPicker() {
    // A folder outside every library is the one target, and the launch makes it a work folder.
    const selection = foldersScope() === "outside"
        ? [outsideTarget()].filter((path) => path !== "")
        : _pendingFolderSelection.slice();
    if (selection.length === 0) {
        return false;
    }
    appState.pickerFolderSelection = selection;
    const task = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    if (task && _changingTarget && optionsEditor?.def === task) {
        showTaskPickerConfigure(task, {keepOptions: true});
    } else if (task) {
        proceedWithTask(task);
    } else {
        showTaskPickerBrowse();
    }
    return true;
}

/** Leaves the folder step for the tiles, keeping the checked folders for the next task. */
function foldersStepBack() {
    _changingTarget = false;
    appState.pickerTaskKey = null;
    appState.pickerFolderSelection = [];
    showTaskPickerBrowse();
}

/** Returns to the folder-selection step, to revise a committed choice. The options keep their edits. */
function changeSelectedFolders() {
    _changingTarget = true;
    if (foldersScope() === "outside") {
        showTaskPickerFolders();
        return;
    }
    _pendingFolderSelection = appState.pickerFolderSelection.slice();
    showTaskPickerFolders();
    const picker = getFolderPicker("task-picker-folders-picker");
    if (picker) {
        picker.setSelected(_pendingFolderSelection);
    }
    refreshFoldersSelectionControls();
}

/** Shows the change-folders control only where a folder pick, rather than a media selection, is driving the picker. */
function renderChangeFoldersAffordance() {
    const el = document.getElementById("task-picker-change-folders");
    if (!el) {
        return;
    }
    const task = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    el.hidden = _edit !== null || !(appState.pickerFolderSelection.length > 0
        && task !== null && !takesNoTargets(task)
        && (_folderSelectionOwnsScope || hasNoMediaSelection()));
}

/**
 * A category's sidebar glyph: its `task-category-*` icon in the catalog, which the schedule
 * and preset dialogs' type cards draw too, or a tag for a category the catalog lacks.
 * @param {string} cat
 */
function categoryGlyph(cat) {
    if (cat === "all") {
        return "fa-th-large";
    }
    return ICON_GLYPHS["task-category-" + cat] ?? iconGlyph("tag");
}

/**
 * The categories in the order App\Tasks\Execution\TaskCategories gives them, read from the
 * `category_rank` each definition carries, so Connections comes right after Manage. Two categories
 * of one rank, which only unlisted ones share, are sorted by name.
 *
 * @param {Iterable<string>} categories
 * @param {Array<Record<string, unknown>>} defs
 * @returns {string[]}
 */
export function orderedTaskCategories(categories, defs) {
    /** @type {Map<string, number>} */
    const ranks = new Map();
    defs.forEach((d) => {
        const rank = Number(d.category_rank);
        ranks.set(String(d.category || "general"), Number.isFinite(rank) ? rank : Number.MAX_SAFE_INTEGER);
    });
    const rankOf = (/** @type {string} */ cat) => ranks.get(cat) ?? Number.MAX_SAFE_INTEGER;
    return Array.from(new Set(categories)).sort((a, b) => rankOf(a) - rankOf(b) || a.localeCompare(b));
}

function renderCategorySidebar() {
    const list = document.getElementById("task-picker-cat-list");
    if (!list) {
        return;
    }

    const eligible = getEligibleTasks();
    const cats = ["all", ...orderedTaskCategories(eligible.map((/** @type {Record<string, unknown>} */ d) => String(d.category || "general")), eligible)];

    // Pinned leads the list and sits apart from the categories, because it lists the
    // user's own choice of tasks rather than a kind of task.
    const pinnedCount = pinnedTaskDefs().length;
    const pinnedActive = appState.pickerCategory === PINNED_CATEGORY ? " is-active" : "";
    const pinnedHtml = `<li class="section-nav-item${pinnedActive} task-picker-cat-item" data-category="${PINNED_CATEGORY}"
            data-action="task-picker.set-category">
            <i class="${iconClasses("pin")} section-nav-item__icon" aria-hidden="true"></i>Pinned
            ${badgeHtml(formatCount(pinnedCount), {small: true, tone: "muted", extra: "task-picker-cat-count"})}
        </li>
        <li class="section-nav-sep" role="separator"></li>`;

    list.innerHTML = pinnedHtml + cats.map(cat => {
        const icon = categoryGlyph(cat);
        const label = cat === "all" ? "All" : cat.charAt(0).toUpperCase() + cat.slice(1);
        const active = appState.pickerCategory === cat ? " is-active" : "";
        return `<li class="section-nav-item${active} task-picker-cat-item" data-category="${escapeHtml(cat)}"
            data-action="task-picker.set-category">
            <i class="fa-solid ${icon} section-nav-item__icon" aria-hidden="true"></i><span class="section-nav-item__label">${escapeHtml(label)}</span>
        </li>`;
    }).join("");
}

/** @param {string} cat */
function setPickerCategory(cat) {
    const foldersPanel = document.getElementById("task-picker-folders");
    if (foldersPanel && !foldersPanel.hidden) {
        return;
    }
    appState.pickerCategory = cat;
    // Clear the search when the category changes.
    const search = /** @type {HTMLInputElement | null} */ (document.getElementById("task-picker-search"));
    if (search) {
        search.value = "";
        appState.pickerFilter = "";
    }
    renderCategorySidebar();
    renderTaskTiles("");
    if (cat === PINNED_CATEGORY) {
        // Another tab may have changed the pins since this page loaded.
        void refreshPinnedTasks();
    }
}

function renderTaskTiles(filter = "") {
    const container = document.getElementById("task-picker-tiles");
    if (!container) {
        return;
    }

    const q = filter.toLowerCase().trim();
    if (appState.pickerCategory === PINNED_CATEGORY && q === "") {
        renderPinnedTiles(container);
        return;
    }
    let eligible = getEligibleTasks();

    // Filter by the active category, unless it is the all-categories one or a search is
    // running.
    if (appState.pickerCategory !== "all" && q === "") {
        eligible = eligible.filter((/** @type {Record<string, unknown>} */ d) => String(d.category || "general") === appState.pickerCategory);
    }

    const filtered = q === ""
        ? eligible
        : eligible.filter((/** @type {Record<string, unknown>} */ d) => taskMatchesSearch(d, q));

    if (filtered.length === 0) {
        container.innerHTML = emptyLineHtml("No matching tasks.");
        return;
    }

    const pinnedSet = new Set(appState.pinnedTaskKeys);
    const showCategoryHeaders = appState.pickerCategory === "all" || q !== "";

    // Group by category.
    /** @type {Record<string, Array<Record<string, unknown>>>} */
    const grouped = {};
    filtered.forEach((/** @type {Record<string, unknown>|undefined} */ d) => {
        if (!d) {
            return;
        }
        const cat = String(d.category || "general");
        if (!grouped[cat]) {
            grouped[cat] = [];
        }
        grouped[cat].push(d);
    });
    // A category lists its tasks by name, because the catalog sends them in the order of
    // their class files, and a task whose class sits in another category's folder would
    // otherwise come last.
    Object.values(grouped).forEach((defs) => defs.sort((a, b) => String(a.label || "").localeCompare(String(b.label || ""))));

    // The recently used tasks lead the list while every category is shown, but not while a
    // search is typed, because the list then holds only the tasks the search matches.
    const recentIds = q === "" ? getRecentTaskKeys() : [];
    let recentHtml = "";
    if (showCategoryHeaders && recentIds.length > 0) {
        const recentDefs = recentIds.map(id => eligible.find((/** @type {Record<string, unknown>} */ d) => d.key === id)).filter(Boolean);
        if (recentDefs.length > 0) {
            recentHtml = `<div class="task-picker-category task-picker-category--recent">
                <span class="task-picker-category-label">${iconHtml("recent-items")}Recently Used</span>
                <div class="task-picker-tile-group">`;
            recentDefs.forEach((/** @type {Record<string, unknown>|undefined} */ d) => {
                if (!d) {
                    return;
                }
                recentHtml += buildTileHtml(d, pinnedSet);
            });
            recentHtml += "</div></div>";
        }
    }

    let html = accessNoticeHtml(filtered) + recentHtml;
    orderedTaskCategories(Object.keys(grouped), Object.values(grouped).flat()).map((cat) => /** @type {[string, Array<Record<string, unknown>>]} */ ([cat, grouped[cat]])).forEach(([cat, defs]) => {
        if (showCategoryHeaders) {
            html += `<div class="task-picker-category">
                <span class="task-picker-category-label">${escapeHtml(cat)}</span>
                <div class="task-picker-tile-group">`;
        } else {
            html += "<div class=\"task-picker-tile-group\">";
        }
        defs.forEach((/** @type {Record<string, unknown>|undefined} */ d) => {
            if (!d) {
                return;
            }
            html += buildTileHtml(d, pinnedSet);
        });
        html += "</div>";
        if (showCategoryHeaders) {
            html += "</div>";
        }
    });

    container.innerHTML = html;
}

/**
 * Why this task cannot be launched right now, or "" while it can.
 *
 * A missing connection comes first, then a setting that keeps the task from running, both as the
 * server words them. The tile reads the general
 * access setting alone. A task is picked before its targets are, so the picker has no path
 * to ask about, and a library that is read only on a writable install refuses the launch by
 * name instead, which says which library it was.
 *
 * @param {Record<string, unknown>} d
 */
function taskRefusalReason(d) {
    const connection = connectionRefusal(d);
    if (connection !== "") {
        return connection;
    }
    const tool = toolRefusal(d);
    if (tool !== "") {
        return tool;
    }
    const setting = settingRefusal(d);
    if (setting !== "") {
        return setting;
    }
    return d.writes_files === true && isLibraryReadOnly() ? GLOBAL_READ_ONLY_REASON : "";
}

/**
 * The whole sentence a toast says when this task cannot be launched, or "" while it can. A
 * setting's refusal is a whole sentence that names the task already, so it is said as it is, and
 * the shorter reasons follow the task's name.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function taskRefusalSentence(d) {
    const reason = taskRefusalReason(d);
    if (reason === "" || reason === settingRefusal(d)) {
        return reason;
    }
    return `${String(d.label || d.key)} cannot run. ${reason}.`;
}

/**
 * Why a setting keeps this task from running, such as "Write NFO Files cannot run, because Allow
 * Tabularr to Write NFO Files is off in the NFO Files section of the Settings → Scanning page.", or ""
 * when no setting does.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function settingRefusal(d) {
    return typeof d.setting_refusal === "string" ? d.setting_refusal : "";
}

/**
 * The tile's sentence of a setting that keeps the task from running, with the settings page it names
 * linked to the setting, or "" when no setting does. The sentence keeps its words, and only the page's
 * path becomes the link.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function settingRefusalHtml(d) {
    const sentence = settingRefusal(d);
    if (sentence === "") {
        return "";
    }
    const link = /** @type {{page?: unknown, href?: unknown}|null} */ (d.setting_refusal_link && typeof d.setting_refusal_link === "object" ? d.setting_refusal_link : null);
    const html = escapeHtml(sentence);
    if (link === null || typeof link.page !== "string" || typeof link.href !== "string") {
        return html;
    }
    const path = escapeHtml(settingsPath(link.page));
    return html.includes(path) ? html.replace(path, settingsLinkHtml(link.page, link.href)) : html;
}

/**
 * Why a task that works through Sonarr, Radarr, Lidarr or a media server cannot run, such as
 * "No Sonarr or Radarr is connected", or "" when its connection is there.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function connectionRefusal(d) {
    return typeof d.connection_refusal === "string" ? d.connection_refusal : "";
}

/**
 * Why a task whose every file needs a tool that cannot run here is refused, such as "Tesseract is
 * not installed, or not on this machine's PATH", or "" when every such tool can run.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function toolRefusal(d) {
    return typeof d.tool_refusal === "string" ? d.tool_refusal : "";
}

/**
 * The tile's line naming a tool or a model the task needs that is not installed, with the step that
 * installs it and the Media Tools page linked, or "" when nothing is missing. A tool every file needs
 * refuses the task, and the rest leave it launchable, because a run may hold no file that needs them.
 * The rest are named after such a tool too, so the reader learns everything that is missing at once.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function missingNeedsHtml(d) {
    const tool = toolRefusal(d);
    const fix = typeof d.tool_fix === "string" ? d.tool_fix : "";
    const notice = typeof d.needs_notice === "string" ? d.needs_notice : "";
    const refusal = tool !== "" ? `${tool}.${fix === "" ? "" : ` ${fix}`}` : "";
    const sentence = [refusal, notice].filter((part) => part !== "").join(" ");
    if (sentence === "") {
        return "";
    }
    // The names the sentence carries are drawn marked, and the Media Tools page, marked or not,
    // becomes the link to it, which is a name of its own. A marked path that goes on past the page,
    // as to Custom Executable Paths, keeps the rest of its steps as a name after the link.
    const html = markedHtml(sentence);
    const page = escapeHtml(settingsPath("Media Tools"));
    const markedPage = optionNameHtml(settingsPath("Media Tools"));
    const markedStart = `<span class="option-name">${page}`;
    const link = settingsLinkHtml("Media Tools", "/settings/tools");
    if (html.includes(markedPage)) {
        return html.replace(markedPage, link);
    }
    if (html.includes(markedStart)) {
        return html.replace(markedStart, `${link}<span class="option-name">`);
    }
    return html.includes(page) ? html.replace(page, link) : html;
}

/**
 * Where a missing connection or API key is added, as the tile tells the reader.
 *
 * @param {Record<string, unknown>} d
 * @returns {string}
 */
function connectionFixHtml(d) {
    const lead = typeof d.connection_fix === "string" && d.connection_fix !== "" ? d.connection_fix : "Add one";
    return `${escapeHtml(lead)} under ${settingsLinkHtml("Connections", "/settings/connections")}.`;
}

/**
 * The notice above the tiles that Library Access turned tasks off, with the link to its
 * switch, or "" when none of these tiles is refused by it. A tile whose connection is missing
 * says so itself.
 *
 * @param {Array<Record<string, unknown>|undefined>} defs
 * @returns {string}
 */
function accessNoticeHtml(defs) {
    const refused = isLibraryReadOnly() && defs.some((d) => d?.writes_files === true);
    return refused
        ? calloutHtml(readOnlyNoticeHtml("tasks that change files are off"), {icon: "locked", small: true, markup: true, extra: "task-picker-access-notice"})
        : "";
}

/**
 * Whether a task's label, description, category, or one of its search terms holds the search, a
 * lowercase text, in the words the reader sees, so a name the description marks is found with the
 * words around it. A search term is a word the task declares for its search alone, such as OCR,
 * which the reader never sees.
 * @param {Record<string, unknown>} d
 * @param {string} q
 * @returns {boolean}
 */
function taskMatchesSearch(d, q) {
    const terms = Array.isArray(d.search_terms) ? d.search_terms : [];
    return [d.label, d.description, d.category, ...terms].some((text) => plainText(String(text || "")).toLowerCase().includes(q));
}

/**
 * One task tile. A row of the Pinned view also carries the drag handle, and its `refusal`
 * includes the selection the task cannot run on.
 *
 * @param {Record<string, unknown>} d
 * @param {Set<string>} pinnedSet
 * @param {{pinRow?: boolean, refusal?: string}} [options]
 */
function buildTileHtml(d, pinnedSet, options = {}) {
    const labels = taskLabelsHtml(d.labels);
    const labelsHtml = labels === "" ? "" : `<span class="task-picker-tile-labels">${labels}</span>`;
    const icon = String(d.icon || iconGlyph("task-fallback"));
    const id = escapeHtml(String(d.key || ""));
    const label = escapeHtml(String(d.label || d.key));
    const desc = markedHtml(String(d.description || ""));
    const isPinned = pinnedSet.has(String(d.key || ""));
    // A missing connection is stated on the tile itself, because no notice above the tiles
    // says it and the reader needs to know where to add one.
    // A tool or a model the task needs that is not installed is stated there too, with where to
    // install it.
    const missingConnection = connectionRefusal(d);
    const settingHtml = settingRefusalHtml(d);
    const needsHtml = missingNeedsHtml(d);
    const otherHtml = needsHtml !== "" ? needsHtml : settingHtml;
    const connectionHtml = missingConnection !== ""
        ? `<span class="task-picker-tile-refusal">${escapeHtml(missingConnection)}. ${connectionFixHtml(d)}</span>`
        : otherHtml === "" ? "" : `<span class="task-picker-tile-refusal">${otherHtml}</span>`;
    // A refused task keeps its tile and loses its action, so the reader sees what the app
    // can do and why it will not do it now. Pinning still works, because a pin is not a
    // file change.
    const refusal = options.refusal ?? taskRefusalReason(d);
    const handleHtml = options.pinRow
        ? `<button class="shared-builder-drag-handle" type="button" draggable="true" data-tooltip="Drag to reorder"
                aria-label="Move ${label}. Drag, or press Alt and an arrow key." data-action="task-picker.focus-pin-handle">⣿</button>`
        : "";
    // The pin button carries its own action inside a tile that carries one. The dispatcher
    // matches the nearest ancestor holding the attribute, so a click on the pin reaches the
    // pin alone, which is what the tile's `event.stopPropagation()` used to buy.
    return `<div class="task-picker-tile${refusal === "" ? "" : " is-disabled"}" data-task-key="${id}"${options.pinRow ? " data-pin-row" : ""}
                  ${refusal === "" ? 'data-action="task-picker.select-task"' : `data-tooltip="${escapeHtml(refusal)}"`}>
        ${handleHtml}
        <div class="task-picker-tile-icon"><i class="fa-solid ${escapeHtml(icon)}" aria-hidden="true"></i></div>
        <div class="task-picker-tile-body">
            <span class="task-picker-tile-label">${label}${labelsHtml}</span>
            <span class="task-picker-tile-desc">${desc}</span>
            ${connectionHtml}
        </div>
        <button class="btn btn--icon task-picker-pin-btn${isPinned ? " btn--active" : ""}" type="button" data-tooltip="${isPinned ? "Unpin" : "Pin"} task" aria-label="${isPinned ? "Unpin" : "Pin"} task"
                data-task-key="${id}" data-action="task-picker.toggle-pin">
            <i class="${iconClasses("pin")}" aria-hidden="true"></i>
        </button>
    </div>`;
}

/**
 * A task's labels as small badges, in the order and wording App\Web\Presenters\TaskLabels gives.
 *
 * @param {unknown} labels
 * @returns {string}
 */
function taskLabelsHtml(labels) {
    if (!Array.isArray(labels)) {
        return "";
    }
    return labels
        .filter((item) => typeof item === "object" && item !== null && typeof item.text === "string" && item.text !== "")
        .map((item) => badgeHtml(item.text, {
            small: true,
            tone: typeof item.tone === "string" ? item.tone : "neutral",
            attributes: typeof item.title === "string" && item.title !== "" ? {"data-tooltip": item.title} : {},
            dotColor: typeof item.color === "string" ? item.color : "",
        }))
        .join(" ");
}

/**
 * The definitions of the pinned tasks, in display order.
 *
 * A pin this page has no definition for is skipped. The server already drops a task the
 * modal cannot launch, so this lists every pin, including one the selection rules out.
 *
 * @returns {Array<Record<string, unknown>>}
 */
function pinnedTaskDefs() {
    return appState.pinnedTaskKeys
        .map((id) => /** @type {Record<string, unknown> | null} */ (getTaskDefByKey(id)))
        .filter((d) => d !== null);
}

/**
 * The Pinned view, which lists every pinned task as a tile with a drag handle.
 *
 * A task the selection rules out stays in the list, dimmed with the reason, so it can still
 * be reordered or unpinned here.
 *
 * @param {HTMLElement} container
 */
function renderPinnedTiles(container) {
    const defs = pinnedTaskDefs();
    if (defs.length === 0) {
        container.innerHTML = emptyLineHtml("No tasks are pinned. Pin a task from its tile in any category.");
        return;
    }

    const eligibleIds = new Set(getEligibleTasks().map((d) => String(d.key || "")));
    const pinnedSet = new Set(appState.pinnedTaskKeys);
    const orderHtml = appState.pinnedTaskOrder === "custom"
        ? `<span>Your order.</span>
           <button type="button" class="btn btn--ghost btn--xs" data-action="task-picker.sort-pins">Sort Alphabetically</button>`
        : "<span>Alphabetical. Drag the task handle to set your own order.</span>";

    const tilesHtml = defs.map((d) => {
        const refusal = eligibleIds.has(String(d.key || ""))
            ? taskRefusalReason(d)
            : d.targets_table_view === true
                ? "This task runs from the Media Table."
                : "This task runs on one file or folder at a time.";
        return buildTileHtml(d, pinnedSet, {pinRow: true, refusal});
    }).join("");

    container.innerHTML = accessNoticeHtml(defs.filter((d) => eligibleIds.has(String(d.key || ""))))
        + calloutHtml(orderHtml, {tone: "guide", icon: "guide", small: true, extra: "task-picker-pinned-order", markup: true, bodyTag: ""})
        + `<div class="task-picker-tile-group">${tilesHtml}</div>`;
}

/** @type {HTMLElement | null} */
let _pinOrderHost = null;

/** Listens for reordering on the tiles container, once per container. */
function ensurePinOrder() {
    const host = document.getElementById("task-picker-tiles");
    if (!host || host === _pinOrderHost) {
        return;
    }
    _pinOrderHost = host;
    installPinOrder({
        host,
        values: () => pinnedTaskDefs().map((d) => String(d.key || "")),
        commit: (next) => void reorderPinnedTasks(next),
    });
}

/** @param {string} value */
function filterTaskPicker(value) {
    appState.pickerFilter = value;
    renderTaskTiles(value);
}

/** @param {string} taskKey */
function selectPickerTask(taskKey) {
    const def = getTaskDefByKey(taskKey);
    if (!def) {
        return;
    }
    // The tile that reaches this is live, and a pinned task launched from a context menu
    // does not go through one at all, so the reason is stated once more here rather than
    // left to the launch to report after the modal has already moved on.
    const refusal = taskRefusalSentence(/** @type {Record<string, unknown>} */ (def));
    if (refusal !== "") {
        toast.error(refusal);
        return;
    }

    appState.pickerTaskKey = taskKey;

    // Opened for folders, the task comes first and its folders second, so the folder step
    // knows which task it serves.
    if (needsFolderStep(/** @type {Record<string, unknown>} */ (def))) {
        showTaskPickerFolders();
        return;
    }

    // It launches straight away only where there is nothing to configure. The server appends
    // the master fields into options_schema, so with the master section on that is false for
    // almost every task and a finder gets a configure step rather than firing on the click.
    // Running at once was a side effect of having no schema, and it put dry-run and the
    // filters out of reach.
    proceedWithTask(/** @type {Record<string, unknown>} */ (def));
}

/**
 * Shows a task's options. `keepOptions` leaves the form as it is, for a return from the folder
 * step that Change opened.
 * @param {Record<string, unknown>} def
 * @param {{keepOptions?: boolean}} [options]
 */
function showTaskPickerConfigure(def, {keepOptions = false} = {}) {
    appState.pickerTaskKey = String(def.key || "");
    const browsePanel = document.getElementById("task-picker-browse");
    const configPanel = document.getElementById("task-picker-configure");
    const backBtn = document.getElementById("task-picker-back-btn");
    const title = document.getElementById("task-picker-title");
    const subtitle = document.getElementById("task-picker-subtitle");

    if (browsePanel) {
        browsePanel.hidden = true;
    }
    showFoldersFooter(false);
    if (configPanel) {
        configPanel.hidden = false;
    }
    if (backBtn) {
        // Edit Options opens one task's options, so there are no tasks to go back to.
        backBtn.hidden = _edit !== null;
    }
    if (title) {
        title.textContent = String(def.label || def.key);
    }
    if (subtitle) {
        // The target row carries the count on this step, so the subtitle holds only the labels.
        subtitle.innerHTML = taskLabelsHtml(def.labels);
    }
    pointHelpAt(def);
    renderTargetPreview(def);
    void refreshNarrowedCount();
    renderChangeFoldersAffordance();
    disableLaunchButtons(nothingLeftToEdit(def));
    _changingTarget = false;
    renderNotices(def);
    if (keepOptions) {
        refreshRunSummary(def);
        return;
    }

    // The remembered changes go over the task's current defaults, so an untouched field follows
    // the default.
    const taskDefaults = /** @type {Record<string, unknown>} */ ((typeof def.default_options === "object" && def.default_options !== null) ? def.default_options : {});
    if (_edit) {
        // Edit Options fills the form from the dry run's own options, and never from the
        // remembered ones, and Edit Tracks chooses the presets the dry run used.
        renderPickerOptionFields(def, {...taskDefaults, ..._edit.options});
        pickerEditor(def)?.openTab("task");
        renderSavedSettingsBanner(false, Number(_edit.job_id || 0), _edit.banner ?? "");
        void pickerEditor(def)?.loadPresets(null, _edit.preset_ids, {keepOptions: true});
        return;
    }
    const savedOptions = loadRememberedPickerOptions(def);
    const hasSavedOptions = Object.keys(savedOptions).length > 0;
    renderPickerOptionFields(def, {...taskDefaults, ...savedOptions});
    pickerEditor(def)?.openTab("task");

    // Show a chip where remembered changes replace some of the task's defaults.
    renderSavedSettingsBanner(hasSavedOptions);

    // The preset bar, loaded through an HTMX partial.
    void pickerEditor(def)?.loadPresets();
}

/**
 * Whether Edit Options opened on a dry run none of whose files and folders exists any more, so
 * there is nothing to run on, which the dialog's line above the options says.
 * @param {Record<string, unknown>} def
 */
function nothingLeftToEdit(def) {
    return _edit !== null && _edit.targets.length === 0 && _edit.scope === "" && !takesNoTargets(def);
}

/**
 * Disables or enables the dialog's two Run buttons.
 * @param {boolean} disabled
 */
function disableLaunchButtons(disabled) {
    for (const id of ["task-picker-launch-btn", "task-picker-launch-monitor-btn"]) {
        const button = document.getElementById(id);
        if (button instanceof HTMLButtonElement) {
            button.disabled = disabled;
        }
    }
}

// The markers beside a field whose value is away from the default.

/** @type {ReturnType<typeof createTaskOptionsEditor>|null} */
let optionsEditor = null;

/** Returns the editor mounted on the current Run Task form. */
function pickerEditor(def = getTaskDefByKey(String(appState.pickerTaskKey || ""))) {
    const host = dom.taskPickerOptionFields();
    if (!(host instanceof HTMLElement)) {
        return null;
    }
    const definition = def ?? (optionsEditor?.fields === host ? optionsEditor.def : {key: appState.pickerTaskKey || ""});
    const mounted = getTaskOptionsEditor(host);
    if (mounted?.def === definition) {
        if (optionsEditor !== mounted) {
            optionsEditor?.destroy();
        }
        optionsEditor = mounted;
        return mounted;
    }
    optionsEditor?.destroy();
    if (mounted !== optionsEditor) {
        mounted?.destroy();
    }
    optionsEditor = createTaskOptionsEditor(host, definition, {
        presetHost: document.getElementById("task-picker-preset-bar"), idPrefix: "",
        runModeHost: document.getElementById("task-picker-run-mode-host"),
        onPresetSelected: () => renderSavedSettingsBanner(false),
        onChange: () => {
            setInlineStatus(document.getElementById("task-picker-launch-status"), "");
            refreshChangedCount(definition);
            refreshLaunchButtons();
            refreshRunSummary(definition);
        },
    });
    return optionsEditor;
}

/** Renders the shared editor with the Run Task selection context. */
function renderPickerOptionFields(def, values) { pickerEditor(def)?.render(values); }
/** Releases the editor's open filter menu when Run Task changes steps. */
function closeAddFilterMenu() { optionsEditor?.closeMenus(); }
/** Collects the current Run Task options for launch. */
function collectPickerOptions() { return pickerEditor()?.collect() ?? {}; }

// Remembered options.

/** The localStorage key prefix for a task's remembered options. */
const REMEMBERED_OPTIONS_KEY_PREFIX = "media_ui_task_options_";

/**
 * The stored shape's version. An entry without it holds every field, including values equal
 * to an older default, so reading it would pin that default forever. Such an entry reads as
 * empty and the next launch replaces or removes it.
 */
const REMEMBERED_OPTIONS_VERSION = 3;

/** The version whose options carry the keys schema step 238 renamed. Reading one stores it as the current version. */
const OLD_KEYS_VERSION = 2;

/** Old option key to new, as V238TaskOptionKeys::RENAMES has them. `V238TaskOptionKeysTest` holds the two equal. */
const RENAMED_OPTION_KEYS = Object.freeze({
    cleanup: "remove_temp_tracks",
    rename: "update_version_tag",
    logging: "write_log_file",
    verbose: "log_reasoning",
    delay: "delay_seconds",
    include_exts: "include_extensions",
    exclude_exts: "exclude_extensions",
    subcleaner: "clean_first",
    trim_percentage: "outlier_ratio",
    black_min_duration: "black_min_seconds",
    audio_bitrate: "audio_bitrate_kbps",
    minimum_duration_ms: "min_duration_ms",
    sub_exts: "subtitle_extensions",
    subtitle_types: "subtitle_formats",
    hidden_subtitles: "hidden_files",
    overwrite_subtitles: "overwrite_existing",
    purge_regex_credits: "remove_credits",
    purge_regex_email: "remove_email",
    purge_regex_names: "remove_names",
    purge_regex_phrases: "remove_phrases",
    purge_regex_release_tags: "remove_release_tags",
    purge_regex_spam: "remove_spam",
    purge_regex_websites: "remove_websites",
    whitelist_regex_companies: "keep_companies",
    whitelist_regex_phrases: "keep_phrases",
    whitelist_regex_websites: "keep_websites",
    warning_regex_credits: "score_credits",
    warning_regex_names: "score_names",
    warning_regex_phrases: "score_phrases",
    warning_regex_release_tags: "score_release_tags",
    warning_regex_spam: "score_spam",
    warning_regex_symbols: "score_symbols",
    warning_regex_websites: "score_websites",
    always_warn_regex_credits: "flag_credits",
    always_warn_regex_phrases: "flag_phrases",
});

/** Split Multi-Episode Files, whose remembered `force` becomes Split Evenly When No Break Is Found. */
const SPLIT_TASK_KEY = "0dd0c39e";

/**
 * Remembered options of the older version under the new keys. A bitrate such as `448k` becomes
 * kbps, `force` is kept only by Split Multi-Episode Files, and a key no task has any more goes.
 * @param {string} taskKey
 * @param {Record<string, unknown>} options
 * @returns {Record<string, unknown>}
 */
function withRenamedOptionKeys(taskKey, options) {
    /** @type {Record<string, unknown>} */
    const renamed = {};
    Object.entries(options).forEach(([key, value]) => {
        if (key === "force") {
            if (taskKey === SPLIT_TASK_KEY) {
                renamed.allow_unconfirmed_cuts = value === true;
            }
            return;
        }
        const next = Object.hasOwn(RENAMED_OPTION_KEYS, key) ? RENAMED_OPTION_KEYS[/** @type {keyof typeof RENAMED_OPTION_KEYS} */ (key)] : key;
        renamed[next] = next === "audio_bitrate_kbps" ? kbpsOf(value) : value;
    });
    return renamed;
}

/**
 * A bitrate as ffmpeg takes it, such as `448k`, in kbps, where 0 is blank or unreadable.
 * @param {unknown} value
 * @returns {number}
 */
function kbpsOf(value) {
    const match = /^\s*(\d+(?:\.\d+)?)\s*([kKmM]?)\s*$/.exec(String(value ?? ""));
    if (!match) {
        return 0;
    }
    const number = Number(match[1]);
    const unit = match[2].toLowerCase();
    return Math.round(unit === "k" ? number : (unit === "m" ? number * 1000 : number / 1000));
}

/** This per-run push choice starts at its default on each launch. */
const UNREMEMBERED_RUN_OPTIONS = new Set(["ask_connections_to_rescan"]);

/**
 * The options whose value differs from the task's current default, limited to schema fields.
 * @param {Record<string, unknown>} def
 * @param {Record<string, unknown>} options  values in the shape readFieldValue() produces
 * @returns {Record<string, unknown>}
 */
function changedPickerOptions(def, options) {
    const schema = Array.isArray(def.options_schema) ? def.options_schema : [];
    const defaults = /** @type {Record<string, unknown>} */ ((typeof def.default_options === "object" && def.default_options !== null) ? def.default_options : {});
    /** @type {Record<string, unknown>} */
    const changed = {};
    schema.forEach((/** @type {Record<string, unknown>} */ field) => {
        const key = String(field.key || "");
        if (key !== "" && !UNREMEMBERED_RUN_OPTIONS.has(key)
            && options[key] !== undefined && differsFromFieldDefault(field, defaults, options[key])) {
            changed[key] = options[key];
        }
    });
    return changed;
}

/**
 * Remembers the launched options that differ from the task's default, and forgets the task
 * when none do.
 * @param {Record<string, unknown>} def
 * @param {Record<string, unknown>} options
 */
function saveRememberedPickerOptions(def, options) {
    const key = REMEMBERED_OPTIONS_KEY_PREFIX + String(def.key || "");
    const changed = changedPickerOptions(def, options);
    try {
        if (Object.keys(changed).length === 0) {
            localStorage.removeItem(key);
            return;
        }
        localStorage.setItem(key, JSON.stringify({version: REMEMBERED_OPTIONS_VERSION, options: changed}));
    } catch { /* storage is unavailable, so the next launch starts from the defaults */ }
}

/**
 * The task's remembered options that still differ from its current default. An entry in
 * another shape, or unreadable, yields none.
 * @param {Record<string, unknown>} def
 * @returns {Record<string, unknown>}
 */
function loadRememberedPickerOptions(def) {
    try {
        const raw = localStorage.getItem(REMEMBERED_OPTIONS_KEY_PREFIX + String(def.key || ""));
        const parsed = raw ? JSON.parse(raw) : null;
        if (typeof parsed !== "object" || parsed === null
            || (parsed.version !== REMEMBERED_OPTIONS_VERSION && parsed.version !== OLD_KEYS_VERSION)
            || typeof parsed.options !== "object" || parsed.options === null) {
            return {};
        }
        if (parsed.version === OLD_KEYS_VERSION) {
            const renamed = withRenamedOptionKeys(String(def.key || ""), parsed.options);
            saveRememberedPickerOptions(def, {...(def.default_options ?? {}), ...renamed});
            return changedPickerOptions(def, renamed);
        }
        return changedPickerOptions(def, parsed.options);
    } catch {
        return {};
    }
}

/**
 * Offers Reset All while any option differs from the task's defaults, counting the ones inside a
 * closed fold, on the other tab, and the run mode.
 * @param {Record<string, unknown>} def
 */
function refreshChangedCount(def) {
    const resetAll = document.getElementById("task-picker-reset-all");
    if (resetAll) {
        resetAll.hidden = (pickerEditor(def)?.changedCount() ?? 0) === 0;
    }
}

/** Colors the launch button as a warning while a dry run is chosen. */
function refreshLaunchButtons() {
    const dry = optionsEditor?.isDryRun() ?? false;
    const launchMonitor = document.getElementById("task-picker-launch-monitor-btn");
    launchMonitor?.classList.toggle("btn--primary", !dry);
    launchMonitor?.classList.toggle("btn--primary-warning", dry);
}

// Preset bar helpers.

/**
 * The saved-settings indicator, a chip in the preset row. Reset All, in the same row, undoes it.
 * Edit Options' chip names the dry run the options came from instead.
 *
 * @param {boolean} hasSavedOptions
 * @param {number} [dryRunId]  the dry run Edit Options filled the form from
 */
function renderSavedSettingsBanner(hasSavedOptions, dryRunId = 0, editBanner = "") {
    const banner = document.getElementById("task-picker-saved-banner");
    if (!banner) {
        return;
    }
    if (editBanner !== "") {
        banner.hidden = false;
        banner.innerHTML = `${iconHtml("recent-items")}<span>${escapeHtml(editBanner)}</span>`;
        return;
    }
    if (dryRunId > 0) {
        banner.hidden = false;
        banner.innerHTML = `${iconHtml("recent-items")}<span>Filled from dry run #${escapeHtml(String(dryRunId))}</span>`;
        return;
    }
    if (!hasSavedOptions) {
        banner.hidden = true;
        banner.innerHTML = "";
        return;
    }
    banner.hidden = false;
    banner.innerHTML = `${iconHtml("recent-items")}<span>Filled from your last run</span>`;
}

function resetPickerSavedToDefaults() {
    const def = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    if (!def) {
        return;
    }
    // Edit Options filled the form from a dry run and never from the remembered options, so its
    // Reset All resets the form alone and leaves those for the next Run Task.
    if (_edit === null) {
        try {
            localStorage.removeItem(REMEMBERED_OPTIONS_KEY_PREFIX + String(def.key || ""));
        } catch {
        }
    }
    resetPickerToDefaults();
}

function resetPickerToDefaults() {
    const def = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    if (!def) {
        return;
    }
    const taskDefaults = /** @type {Record<string, unknown>} */ ((typeof def.default_options === "object" && def.default_options !== null) ? def.default_options : {});
    // Edit Options starts a new dry run, so its Reset All keeps Dry Run on, and Live stays a
    // switch the person turns themselves. Run Again with Other Options runs for real.
    const defaults = _edit === null || _edit.staged_ids !== undefined ? taskDefaults : {...taskDefaults, dry_run: true};
    renderPickerOptionFields(def, defaults);
    // The fields hold the defaults rather than any preset's options, so no preset is selected.
    void pickerEditor(def)?.loadPresets();
    // Hide the saved-settings chip, because the defaults are back.
    renderSavedSettingsBanner(false);
}

// Collecting the options, and launching.

function launchPickerTask() {
    void launchPickerTaskWithMonitor(false);
}

function launchPickerTaskMonitor() {
    void launchPickerTaskWithMonitor(true);
}

/**
 * Launches the chosen task, or shows the option the launch still needs.
 * @param {boolean} monitor  whether to open the task monitor modal after the launch
 */
async function launchPickerTaskWithMonitor(monitor) {
    const taskKey = appState.pickerTaskKey;
    if (!taskKey) {
        return;
    }
    const editor = pickerEditor();
    const missing = editor?.missing() ?? null;
    if (missing !== null) {
        editor?.reveal(missing.keys[0] ?? "");
        setInlineStatus(document.getElementById("task-picker-launch-status"), missing.message, {tone: "error"});
        return;
    }
    const options = collectPickerOptions();
    const def = getTaskDefByKey(taskKey);
    if (def) {
        // A value a chosen preset gave goes with the preset, so the next run does not start with it.
        const ofPresets = new Set(editor?.presetOptionKeys() ?? []);
        saveRememberedPickerOptions(def, Object.fromEntries(Object.entries(options).filter(([key]) => !ofPresets.has(key))));
    }
    await launchBulkTask(taskKey, options, monitor);
}

/**
 * @param {string} taskKey
 * @param {Record<string, unknown>} options
 * @param {boolean} [monitor]  whether to open the task monitor modal after the launch
 */
async function launchBulkTask(taskKey, options, monitor = false) {
    if (_edit) {
        await launchEditedRun(_edit, taskKey, options, monitor);
        return;
    }
    const def = getTaskDefByKey(taskKey);
    if (def?.targets_table_view === true) {
        await launchViewTask(taskKey, options, monitor);
        return;
    }
    const targets = fixedTarget(def) !== "" ? {ids: [], folderPaths: []} : await chosenLaunchTargets();
    if ("error" in targets) {
        reportLaunchFailure(targets.error);
        closeTaskPicker();
        return;
    }
    const {ids, folderPaths} = targets;

    recordRecentTask(taskKey);
    closeTaskPicker();
    setActionsStatus("Queuing…", "busy");

    const token = csrfToken();
    /** @type {{task_key: string, media_file_ids: number[], folder_paths: string[], trigger_source: string, options: Record<string, unknown>, preset_ids?: string[], _csrf?: string}} */
    const bodyObj = {task_key: taskKey, media_file_ids: ids, folder_paths: folderPaths, trigger_source: "manual", options};
    if (taskKey === roleKey("editTracks") && Array.isArray(options.preset_ids)) {
        bodyObj.preset_ids = options.preset_ids.map(String);
        delete options.preset_ids;
    }
    if (token !== "") {
        bodyObj._csrf = token;
    }
    liveUpdateLog("task.launch.request", {
        taskKey, selectedFileCount: ids.length, selectedFolderCount: folderPaths.length, selectedFileIdsPreview: ids.slice(0, 10), folderPathsPreview: folderPaths.slice(0, 5), options,
    });

    const posted = await postLaunch("/tasks/launch", bodyObj);
    if (posted === null) {
        setActionsStatus("");
        return;
    }
    const {response, payload} = posted;

    if (!response.ok || !payload?.ok) {
        const msg = extractErrorMessage(payload, "Failed to queue task.");
        liveUpdateLog("task.launch.failed", {
            taskKey, payload, message: msg,
        }, "warn");
        reportLaunchFailure(msg);
        return;
    }

    const jobId = payload?.data?.job_id;
    liveUpdateLog("task.launch.queued", {
        taskKey, jobId, payload,
    });
    queueAffectedRowsForTask(taskKey, ids, folderPaths, jobId ? String(jobId) : "");
    markJobLaunchedFromSelection(jobId ? String(jobId) : "");
    // The picker hides the Run button pressed, so a toast placed by that press has no place and
    // goes to the corner stack. Run & Monitor shows none, because the task monitor it opens names
    // the task, its number, and that it is queued, and a toast in the corner would cover its buttons.
    const monitorOpens = monitorOpensFor(monitor, jobId);
    setActionsStatus(monitorOpens ? "" : `Task queued${jobId ? " (#" + jobId + ")" : ""}.${removalSentence(payload?.data?.removed_tracks)}`, "success", {placement: "stack"});

    // Open the task monitor modal where the caller asked for it.
    if (monitorOpens) {
        window.htmx.ajax("GET", "/partials/task-monitor/" + jobId, {target: "#task-log-modal-anchor", swap: "innerHTML"});
    }
}

/**
 * Posts a launch, and answers a library whose first scan has not finished, which answers with a
 * notice instead of a job: Run Anyway posts the same launch again, acknowledged.
 * @param {string} url
 * @param {Record<string, unknown>} bodyObj
 * @returns {Promise<{response: Awaited<ReturnType<typeof requestJson>>, payload: any}|null>}  null when
 *     the person kept the launch back
 */
async function postLaunch(url, bodyObj) {
    let response = await requestJson(url, {json: bodyObj});
    let payload = response.data;
    const notice = response.ok && payload?.ok ? firstScanNotice(payload) : "";
    if (notice !== "") {
        const runAnyway = await confirmDialog({
            title: "First Scan Not Finished",
            variant: "warning",
            message: notice,
            okLabel: "Run Anyway",
            okVariant: "warning",
        });
        if (!runAnyway) {
            return null;
        }
        response = await requestJson(url, {json: {...bodyObj, first_scan_acknowledged: true}});
        payload = response.data;
    }
    return {response, payload};
}

/**
 * Launches the run Edit Options starts from a dry run, with the options the form holds. The
 * server takes the dry run's files, folders, scope, and the options the form does not show. Run &
 * Monitor opens the new run's monitor, and Run goes back to the dry run's.
 * @param {DryRunEdit} edit
 * @param {string} taskKey
 * @param {Record<string, unknown>} options
 * @param {boolean} monitor  whether to open the new run's monitor
 */
async function launchEditedRun(edit, taskKey, options, monitor) {
    edit.launching = true;
    recordRecentTask(taskKey);
    closeTaskPicker();
    setActionsStatus("Queuing…", "busy");
    /** @type {Record<string, unknown>} */
    const sent = {...options};
    /** @type {Record<string, unknown>} */
    const bodyObj = {options: sent};
    if (Array.isArray(sent.preset_ids)) {
        bodyObj.preset_ids = sent.preset_ids.map(String);
        delete sent.preset_ids;
    }
    const token = csrfToken();
    if (token !== "") {
        bodyObj._csrf = token;
    }
    if (edit.staged_ids !== undefined) {
        bodyObj.ids = edit.staged_ids.map(String);
    }
    const url = edit.staged_ids !== undefined ? "/ui/staged/rerun" : `/ui/tasks/${encodeURIComponent(String(edit.job_id))}/edit-options`;
    const posted = await postLaunch(url, bodyObj);
    if (posted === null) {
        setActionsStatus("");
        returnFromEdit(edit, false, 0);
        return;
    }
    const {response, payload} = posted;
    if (!response.ok || !payload?.ok) {
        reportLaunchFailure(extractErrorMessage(payload, "Failed to queue task."));
        returnFromEdit(edit, false, 0);
        return;
    }
    const jobId = Number(payload?.data?.job_id || 0);
    queueAffectedRowsForTask(taskKey, [], Array.isArray(payload?.data?.target_paths) ? payload.data.target_paths : [], jobId > 0 ? String(jobId) : "");
    const monitorOpens = monitorOpensFor(monitor, jobId);
    const stopped = payload?.data?.stopped_dry_run === true ? ` Dry run #${edit.job_id} stopped.` : "";
    setActionsStatus(monitorOpens && stopped === "" ? "" : `Task queued${jobId > 0 ? " (#" + jobId + ")" : ""}.${stopped}${removalSentence(payload?.data?.removed_tracks)}`, "success", {placement: "stack"});
    // Run goes back to the dry run's monitor, which Edit Options opened Run Task from, so the
    // focus goes back to Edit Options, as it does when Run Task closes without a launch.
    returnFromEdit(edit, monitorOpens, jobId);
}

/**
 * Whether the launch's targets are rows of the Media Table, a selection or a right-clicked row,
 * rather than folders the folder step chose.
 * @returns {boolean}
 */
function targetsFromTable() {
    if (_edit || _folderSelectionOwnsScope || !isMediaTablePage()) {
        return false;
    }
    const override = appState.pickerContextOverride;
    return (override !== null && override !== undefined && override.length > 0) || getUnifiedSelection().length > 0;
}

/**
 * The files and folders a launch on rows of the Media Table names. A checked folder stands for
 * every file in it only while the table shows every one of them. While a filter, a search, or a
 * run's results hide some of a folder's files, the folder stands for the files of it the table
 * shows, as the selection band counts them, so the launch names those files and not the folder.
 *
 * @param {number[]} ids
 * @param {string[]} folderPaths
 * @returns {Promise<{ids: number[], folderPaths: string[]} | {error: string}>}
 */
async function tableLaunchTargets(ids, folderPaths) {
    if (folderPaths.length === 0 || !tableMayNarrow()) {
        return {ids, folderPaths};
    }
    const params = collectFilterParams();
    params.delete("sort");
    params.delete("dir");
    const response = await requestJson("/ui/media/selection/task-files?" + params.toString(), {json: {files: ids, folders: folderPaths}});
    const data = response.data;
    if (!response.ok || !data?.ok) {
        return {error: extractErrorMessage(data, "The files of the selected folders could not be read.")};
    }
    if (data.narrows !== true) {
        return {ids, folderPaths};
    }
    const matched = Array.isArray(data.ids) ? data.ids.map(Number).filter((id) => id > 0) : [];
    const whole = Array.isArray(data.folders) ? data.folders.map(String).filter((path) => path !== "") : [];

    return matched.length > 0 || whole.length > 0 ? {ids: matched, folderPaths: whole} : {error: "No file in the selected folders matches the filter."};
}

/**
 * Says how many tracks the launched presets remove, or "".
 * @param {{tracks?: number, files?: number}|undefined} removed
 * @returns {string}
 */
function removalSentence(removed) {
    const tracks = Number(removed?.tracks || 0);
    return tracks > 0 ? ` It removes ${countText(tracks, "track", "tracks")} of ${countText(Number(removed?.files || 0), "file", "files")}.` : "";
}

/**
 * Launches a task whose target is the table's view, with the view's query string in its
 * `view` option and no files or folders.
 * @param {string} taskKey
 * @param {Record<string, unknown>} options
 * @param {boolean} monitor  whether to open the task monitor modal after the launch
 */
async function launchViewTask(taskKey, options, monitor) {
    recordRecentTask(taskKey);
    closeTaskPicker();
    setActionsStatus("Queuing…", "busy");
    /** @type {Record<string, unknown>} */
    const bodyObj = {task_key: taskKey, media_file_ids: [], folder_paths: [], trigger_source: "manual", options: {...options, view: tableViewQuery(), view_summary: tableViewWords()}};
    const token = csrfToken();
    if (token !== "") {
        bodyObj._csrf = token;
    }
    const response = await requestJson("/tasks/launch", {json: bodyObj});
    const payload = response.data;
    if (!response.ok || !payload?.ok) {
        reportLaunchFailure(extractErrorMessage(payload, "Failed to queue task."));
        return;
    }
    const jobId = payload?.data?.job_id;
    const monitorOpens = monitorOpensFor(monitor, jobId);
    setActionsStatus(monitorOpens ? "" : `Task queued${jobId ? " (#" + jobId + ")" : ""}.`, "success", {placement: "stack"});
    if (monitorOpens) {
        window.htmx.ajax("GET", "/partials/task-monitor/" + jobId, {target: "#task-log-modal-anchor", swap: "innerHTML"});
    }
}

/**
 * Whether a launch opens the task monitor: Run & Monitor asked for it, the launch queued a run,
 * and the page has the monitor's anchor.
 *
 * @param {boolean} monitor whether the person pressed Run & Monitor
 * @param {unknown} jobId the queued run's number
 * @returns {boolean}
 */
function monitorOpensFor(monitor, jobId) {
    return Boolean(monitor && jobId) && document.getElementById("task-log-modal-anchor") !== null && typeof window.htmx !== "undefined";
}

/**
 * The files and folders a launch names, from the picker's targets, or the reason there are none.
 * @returns {Promise<{ids: number[], folderPaths: string[]} | {error: string}>}
 */
async function chosenLaunchTargets() {
    const unified = pickerTargets();
    const chosenIds = /** @type {number[]} */ (unified.filter((i) => i.type === "file").map((i) => i.id).filter((id) => id !== null && id !== undefined));
    const chosenFolders = /** @type {string[]} */ (unified.filter((i) => i.type === "folder").map((i) => i.path));
    if (chosenIds.length === 0 && chosenFolders.length === 0) {
        return {error: "No files or folders are selected."};
    }
    return targetsFromTable() ? tableLaunchTargets(chosenIds, chosenFolders) : {ids: chosenIds, folderPaths: chosenFolders};
}

/**
 * The first-scan notice a launch answered with, or "" when it queued a job.
 *
 * @param {unknown} payload
 * @returns {string}
 */
function firstScanNotice(payload) {
    const data = /** @type {{data?: {first_scan_notice?: {message?: unknown}}}} */ (payload).data;
    const message = data?.first_scan_notice?.message;
    return typeof message === "string" ? message : "";
}

/**
 * Reports a launch that did not queue, on every page.
 *
 * The picker has closed by now, and the actions line exists on the media page alone, so the
 * toast is what the user sees anywhere else.
 *
 * @param {string} message plain text
 */
function reportLaunchFailure(message) {
    toast.error(message);
    setActionsLine(escapeHtml(message), "error");
}

/** The toast that says the last message the hidden actions line could not, until the next one. */
let actionsToast = null;

/**
 * Writes the media page's actions line, a status line under the selection toolbar. The line
 * sits in the selection panel, which is hidden while nothing is selected, such as for a
 * folder's own menu, and the page has no line off the media page. A message the line cannot
 * show goes to a toast in its tone, and the next message replaces that toast.
 *
 * @param {string} html The message, as markup the caller escaped.
 * @param {"" | "error" | "success" | "warning" | "busy"} [tone] The tone, or a spinner while
 *     the action runs.
 * @param {import("app/toast").ToastOptions} [toastOptions] Where the toast goes, such as the
 *     corner stack for a message the task monitor repeats.
 */
function setActionsStatus(html, tone = "", toastOptions = undefined) {
    if (setActionsLine(html, tone) || html === "") {
        return;
    }
    const template = document.createElement("template");
    template.innerHTML = html;
    const text = String(template.content.textContent || "").trim();
    if (text === "") {
        return;
    }
    const say = {error: toast.error, success: toast.success, warning: toast.warning}[tone] || toast.info;
    actionsToast = toastOptions ? say(text, toastOptions) : say(text);
}

/**
 * Writes the actions line alone, for a caller that says the message in its own toast. Either
 * way the toast an earlier message left goes, as the line's old message does.
 *
 * @param {string} html The message, as markup the caller escaped.
 * @param {"" | "error" | "success" | "warning" | "busy"} [tone]
 * @returns {boolean} whether the line is on the page to show it
 */
function setActionsLine(html, tone = "") {
    if (actionsToast !== null) {
        dismissToast(actionsToast);
        actionsToast = null;
    }
    const line = document.getElementById("actions-status");
    if (!(line instanceof HTMLElement)) {
        return false;
    }
    if (line.closest("[hidden]") !== null) {
        // An older message must not show again when the panel next opens.
        setInlineStatus(line, "");
        return false;
    }
    setInlineStatus(line, html, tone === "busy" ? {busy: true, markup: true} : {tone, markup: true});
    return true;
}

function taskPickerBack() {
    const task = getTaskDefByKey(String(appState.pickerTaskKey || ""));
    if (_folderSelectionOwnsScope && task !== null && !takesNoTargets(task)) {
        changeSelectedFolders();
        return;
    }
    appState.pickerTaskKey = null;
    showTaskPickerBrowse();
}

/** Redraws everything that lists the pinned tasks after the list changes. */
function renderPinnedTaskViews() {
    renderPinnedTasksStrip();
    const browsePanel = document.getElementById("task-picker-browse");
    const modal = document.getElementById("task-picker-modal");
    if (browsePanel && !browsePanel.hidden && modal && !modal.hidden) {
        const search = /** @type {HTMLInputElement | null} */ (document.getElementById("task-picker-search"));
        renderCategorySidebar();
        renderTaskTiles(search?.value || "");
    }
}

const RECENT_TASKS_KEY = "media_ui_recent_tasks";
const RECENT_TASKS_MAX = 6;

function getRecentTaskKeys() {
    try {
        const raw = localStorage.getItem(RECENT_TASKS_KEY);
        if (!raw) {
            return [];
        }
        const parsed = JSON.parse(raw);
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

/** @param {string} taskKey */
function recordRecentTask(taskKey) {
    const ids = getRecentTaskKeys().filter(id => id !== taskKey);
    ids.unshift(taskKey);
    if (ids.length > RECENT_TASKS_MAX) {
        ids.length = RECENT_TASKS_MAX;
    }
    try {
        localStorage.setItem(RECENT_TASKS_KEY, JSON.stringify(ids));
    } catch {
    }
}

/** @param {string} taskKey */
function launchPinnedTask(taskKey) {
    const def = getTaskDefByKey(taskKey);
    if (!def) {
        return;
    }
    // A pinned task is pressed without its tile, so a refused one says why here, before its
    // options open with Run ready.
    const refusal = taskRefusalSentence(/** @type {Record<string, unknown>} */ (def));
    if (refusal !== "") {
        toast.error(refusal);
        return;
    }
    const hasOptions = taskDefinitionsLoaded
        ? Array.isArray(def.options_schema) && def.options_schema.length > 0
        : def.has_options === true;
    if (!hasOptions) {
        return launchBulkTask(taskKey, {});
    }
    return openTaskPickerAtFolderStep(getPageId() === "dashboard" && hasNoMediaSelection(), taskKey);
}

/**
 * Opens a task's options for the selected rows, as a results view's own task buttons do. While
 * no checkbox is checked it opens them for the row a click selected, because the checkboxes are
 * hidden by default, and with no row selected either it says so in the results bar and opens
 * nothing.
 * @param {string} taskKey
 */
function configureTaskForSelection(taskKey) {
    if (!getTaskDefByKey(taskKey)) {
        return;
    }
    const status = document.getElementById("task-result-actions-status");
    if (getSelectionCount() === 0) {
        const focused = focusedFileId();
        if (focused === 0) {
            setInlineStatus(status, "Select the rows first.", {tone: "warning"});
            return;
        }
        const path = gridFileRowElement(focused)?.getAttribute("data-file-path") || "";
        appState.pickerContextOverride = [{type: "file", id: focused, path, name: pathBaseName(path) || "File"}];
    }
    setInlineStatus(status, "");
    return openTaskPickerAtFolderStep(false, taskKey);
}

// The right-click context menu.

const _activeContextMenu = null;
const _activeCtxDialog = null;

// The delegated actions of the two task picker modals, the preset bar they share, the Run
// Task button on the dashboard panel and the history modal's close.
//
// Two partials render the picker, one for the Media Table's selection and one for the
// dashboard, and they name the same actions, because the difference between them is which
// controls they render rather than what those controls do.
onOutsideChange(() => refreshFoldersSelectionControls());
onPinnedTasksChange(() => renderPinnedTaskViews());

registerActions({
    "task-picker.open": () => void openTaskPicker(),
    "task-picker.open-folders": () => void openTaskPickerForFolders(),
    "task-picker.close": () => closeTaskPicker(),
    "task-picker.back": () => taskPickerBack(),
    "task-picker.change-folders": () => changeSelectedFolders(),
    "task-picker.use-folders": () => useSelectedFoldersForTaskPicker(),
    "task-picker.folders-back": () => foldersStepBack(),
    "task-picker.folders-scope": (element) => setFoldersScope(element.dataset.foldersScope === "outside" ? "outside" : "libraries"),
    "task-picker.outside-path": (element) => outsidePathChanged(element instanceof HTMLInputElement ? element.value : ""),
    "task-picker.filter": (element) => filterTaskPicker(element instanceof HTMLInputElement ? element.value : ""),
    "task-picker.launch": () => void launchPickerTask(),
    "task-picker.launch-monitor": () => void launchPickerTaskMonitor(),
    // The controls this module builds in the browser. Each reads its subject from the
    // element rather than from an argument, which is the whole difference between a
    // `data-action` and the `onclick` these carried: an attribute can only name a global
    // and has to bake its argument into markup, so the value is escaped into a JavaScript
    // string literal inside an HTML attribute and read back by the parser.
    "task-picker.more-pinned": (element) => {
        const strip = element.parentElement;
        if (strip?.parentElement) {
            toggleFoldMenu(
                element,
                strip.parentElement,
                /** @type {HTMLElement[]} */ (Array.from(strip.querySelectorAll("[data-task-key][hidden]"))),
                (item) => ({label: item.title}),
            );
        }
    },
    "task-picker.launch-pinned": (element) => void launchPinnedTask(String(element.dataset.taskKey || "")),
    "task-picker.configure-selection": (element) => void configureTaskForSelection(String(element.dataset.taskKey || "")),
    "task-picker.set-category": (element) => setPickerCategory(String(element.dataset.category || "")),
    "task-picker.select-task": (element) => selectPickerTask(String(element.dataset.taskKey || "")),
    "task-picker.toggle-pin": (element) => void togglePinnedTask(String(element.dataset.taskKey || "")),
    "task-picker.sort-pins": () => void sortPinnedTasksAlphabetically(),
    // A click on a Pinned row's handle focuses it for Alt and an arrow key, rather than
    // reaching the row's own action, which would start the task.
    "task-picker.focus-pin-handle": (element) => element.focus(),
    "task-picker.reset-saved": () => resetPickerSavedToDefaults(),
    "task-picker.toggle-paths": (element) => togglePickerPaths(element),
});

export {
    buildTileHtml,
    taskMatchesSearch,
    changeSelectedFolders,
    closeTaskPicker,
    connectionRefusal,
    settingRefusal,
    toolRefusal,
    collectPickerOptions,
    filterTaskPicker,
    getEligibleTasks,
    getRecentTaskKeys,
    getTaskDefByKey,
    getTaskPickerSelectionSubtitle,
    launchBulkTask,
    launchPickerTask,
    launchPickerTaskMonitor,
    launchPinnedTask,
    loadRememberedPickerOptions,
    tableLaunchTargets,
    tableMayNarrow,
    openDryRunOptions,
    openStagedRerun,
    openTaskPicker,
    openTaskPickerForFolders,
    recordRecentTask,
    renderCategorySidebar,
    renderOptionFields,
    renderPinnedTasksStrip,
    renderSavedSettingsBanner,
    renderTaskTiles,
    resetPickerSavedToDefaults,
    resetPickerToDefaults,
    saveRememberedPickerOptions,
    selectPickerTask,
    setActionsLine,
    setActionsStatus,
    setPickerCategory,
    showTaskPickerBrowse,
    showTaskPickerConfigure,
    showTaskPickerFolders,
    taskLabelsHtml,
    taskPickerBack,
    useSelectedFoldersForTaskPicker,
};
