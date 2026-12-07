// The Database settings page, which holds the backups and the database maintenance.
//
// Every destructive or long-running control follows one contract: it reports queued at
// once, running while the work is active, and its terminal state from the shared Mercure
// task-progress event. The action buttons are locked together, so two database operations
// cannot overlap.

import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {joinedList} from "app/list-words";
import {confirmAsk} from "app/confirm";
import {confirmLines} from "app/confirm-lines";
import {queuedJobAnswer} from "app/restore-job";
import {appState} from "app/state";
import {closeModal, openModal, setModalMessageEl, wireModalBackdropClose} from "app/settings-editor-core";
import {getCombobox} from "app/combobox";
import {gateFormCommit} from "app/dialog-commit";
import {setCallout} from "app/callout";
import {initSettingsBundle} from "app/settings-bundle";
import {fillCadenceFields, syncCadenceFields, syncIntervalFloor} from "app/settings-schedules";
import {showRestartOverlay} from "app/system-menu";
import {notifyHostOfRestart} from "app/desktop-shell";

const ACTION_SELECTOR = "[data-database-action]";
// The same element, restricted to a form's own submit control. See actionElementFrom().
const SUBMIT_ACTION_SELECTOR = "button[type=\"submit\"][data-database-action]";
// Every status a job can end on. One left out leaves the action busy and its buttons
// disabled, because no branch finishes it.
const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);
// The actions whose success changes the size of a database file: optimize vacuums, purge
// deletes rows the next vacuum reclaims, and restore swaps the file. A backup is absent,
// because it writes elsewhere and leaves these alone.
const SIZE_CHANGING_ACTIONS = new Set(["optimize", "purge", "remove-empty-titles", "remove-albums", "restore"]);

/**
 * Each action's status lines. `stopped` is the line for a run a person stopped, where the task's
 * own event says only "Job canceled.", and an action without one shows its `failed` line.
 *
 * @type {Record<string, {queued: string, running: string, complete: string, failed: string, stopped?: string, target: string}>}
 */
const ACTIONS = {
    backup: {
        queued: "Backup queued.",
        running: "Creating database backup...",
        complete: "Backup complete.",
        failed: "The backup failed, so no backup file was kept.",
        stopped: "The backup was stopped, so no backup file was kept.",
        target: "backup-actions-status",
    },
    restore: {
        queued: "Restore queued.",
        running: "Restoring database backup...",
        complete: "Restore complete.",
        failed: "Restore failed.",
        target: "backup-actions-status",
    },
    "support-export": {
        queued: "Support export queued.",
        running: "Copying the database and removing credentials...",
        complete: "Support export complete. Download its two files below.",
        failed: "The support export failed, so it wrote no new file.",
        stopped: "The support export was stopped, so it wrote no new file.",
        target: "support-export-status",
    },
    "support-logs-export": {
        queued: "Support log export queued.",
        running: "Collecting recent support logs...",
        complete: "Support log export complete. Download it below.",
        failed: "The support log export failed, so it wrote no new file.",
        stopped: "The support log export was stopped, so it wrote no new file.",
        target: "support-logs-export-status",
    },
    "library-list": {
        queued: "Export Library List queued.",
        running: "Writing the library list...",
        complete: "Library list written. It is under Library Lists below.",
        failed: "Export Library List failed.",
        target: "backup-actions-status",
    },
    optimize: {
        queued: "Database optimization queued.",
        running: "Optimizing database...",
        complete: "Database optimization complete.",
        failed: "Database optimization failed.",
        target: "maintenance-actions-status",
    },
    purge: {
        queued: "Orphaned-file purge queued.",
        running: "Purging orphaned files...",
        complete: "Purge orphaned files complete.",
        failed: "Purge orphaned files failed.",
        target: "maintenance-actions-status",
    },
    "remove-empty-titles": {
        queued: "Removal of empty titles queued.",
        running: "Removing the empty titles...",
        complete: "The empty titles were removed.",
        failed: "Removing the empty titles failed.",
        target: "maintenance-actions-status",
    },
    "remove-albums": {
        queued: "Removal of albums queued.",
        running: "Removing the albums...",
        complete: "The albums were removed.",
        failed: "Removing the albums failed.",
        target: "maintenance-actions-status",
    },
};

/** @type {{action: string, requestId: string, jobId: string, taskKey: string, phase: string} | null} */
let activeAction = null;
let htmxListenersInstalled = false;
const pendingTerminalPayloads = new Map();

function makeRequestId() {
    return String(Date.now()) + "-" + Math.random().toString(36).slice(2);
}

/**
 * Returns the database action an HTMX request belongs to, or null when it belongs to none.
 *
 * The resolution is narrow: the element that issued the request, an ancestor of it, or that
 * form's own submit button for a per-row Restore, where HTMX reports the `<form>` rather than
 * the submit button. It never searches an arbitrary container, because #backup-list-table
 * holds every row's Restore button and a plain list refresh, which finishActiveAction fires
 * after each successful backup, would then read as a restore being launched and leave every
 * database button disabled until the page was reloaded.
 *
 * The form branch takes that form's own submit button for the same reason. Every page
 * button here carries its own hx-post and arrives as the initiator itself, so a form is
 * the initiator only when its submit button is the action. The whole of Settings →
 * Database is one #settings-database-form holding Optimize and Purge, and matching any
 * descendant reads a plain Save as the first of them.
 *
 * @param {Element | null} element
 */
function actionElementFrom(element) {
    if (!element) {
        return null;
    }
    if (element.matches(ACTION_SELECTOR)) {
        return /** @type {HTMLElement} */ (element);
    }
    const owner = element.closest(ACTION_SELECTOR);
    if (owner) {
        return /** @type {HTMLElement} */ (owner);
    }
    if (element instanceof HTMLFormElement) {
        return /** @type {HTMLElement | null} */ (element.querySelector(SUBMIT_ACTION_SELECTOR));
    }
    return null;
}

/** @param {boolean} busy */
function setActionButtonsBusy(busy) {
    document.querySelectorAll("button.database-action-btn").forEach((button) => {
        const btn = /** @type {HTMLButtonElement} */ (button);
        if (busy) {
            btn.disabled = true;
            btn.classList.add("is-submerged");
            btn.setAttribute("aria-busy", "true");
            btn.dataset.databaseBusy = "true";
            return;
        }
        if (btn.dataset.databaseBusy !== "true") {
            return;
        }
        btn.disabled = false;
        btn.classList.remove("is-submerged");
        btn.setAttribute("aria-busy", "false");
        delete btn.dataset.databaseBusy;
    });
}

/**
 * @param {string} targetId
 * @param {string} action
 * @param {'queued'|'running'|'success'|'error'} state
 * @param {string} message
 */
function renderStatus(targetId, action, state, message) {
    const target = document.getElementById(targetId);
    if (!target) {
        return;
    }

    const active = state === "queued" || state === "running";
    target.dataset.databaseActionState = state;
    target.dataset.databaseAction = action;
    target.setAttribute("role", "status");
    target.setAttribute("aria-live", "polite");
    target.setAttribute("aria-busy", active ? "true" : "false");
    setCallout(target, message, {
        tone: state === "error" ? "danger" : (state === "success" ? "success" : ""),
        icon: state === "error" ? "error-alert" : "status-success",
        busy: active,
        extra: "database-action-status",
    });
}

/**
 * Empties a status banner.
 *
 * The measuring line has no terminal state of its own, because the dialog it was waiting for
 * takes over the screen and canceling leaves nothing to report. Without this the page keeps
 * a spinner running under a dialog that has opened, and keeps it after a cancel.
 * @param {string} targetId
 */
function clearStatus(targetId) {
    const target = document.getElementById(targetId);
    if (!target) {
        return;
    }
    target.className = "database-action-status";
    target.setAttribute("aria-busy", "false");
    delete target.dataset.databaseActionState;
    delete target.dataset.databaseAction;
    target.replaceChildren();
}

/** @param {HTMLElement} element @param {string} requestId */
function beginAction(element, requestId) {
    const action = String(element.dataset.databaseAction || "");
    const definition = ACTIONS[action];
    if (!definition) {
        return;
    }

    pendingTerminalPayloads.clear();
    activeAction = {
        action,
        requestId,
        jobId: "",
        taskKey: String(element.dataset.taskKey || ""),
        phase: "queued",
    };
    setActionButtonsBusy(true);
    const targetId = String(element.dataset.statusTarget || definition.target);
    renderStatus(targetId, action, "queued", definition.queued);
    // Several actions share the two status banners and rerender them in place, so the node
    // can still carry the previous action's job id. It is dropped, because
    // syncStatusFromServer() adopts whatever is there and a stale id correlates this run
    // against a job that has already reported its terminal status, so no event finishes it.
    const target = document.getElementById(targetId);
    if (target) {
        delete target.dataset.taskJobId;
    }

    setTimeout(() => {
        if (!activeAction || activeAction.action !== action || activeAction.requestId !== requestId || activeAction.phase !== "queued") {
            return;
        }
        activeAction.phase = "running";
        renderStatus(definition.target, action, "running", definition.running);
    }, 75);
}

/** @param {boolean} success @param {string} message */
function finishActiveAction(success, message = "") {
    if (!activeAction) {
        return;
    }
    const current = activeAction;
    const definition = ACTIONS[current.action];
    activeAction = null;
    pendingTerminalPayloads.clear();

    renderStatus(
        definition.target,
        current.action,
        success ? "success" : "error",
        message || (success ? definition.complete : definition.failed),
    );
    setActionButtonsBusy(false);

    // A backup that was stopped or that failed is listed too, for a day with its reason.
    if (current.action === "backup" || (success && current.action === "restore")) {
        document.getElementById("backup-list-table")?.dispatchEvent(new Event("refresh"));
    }
    // A finished support export replaced the files its row offers for download.
    if (success && current.action === "support-export") {
        document.getElementById("support-database-files")?.dispatchEvent(new Event("refresh"));
    }
    if (success && current.action === "support-logs-export") {
        document.getElementById("support-logs-files")?.dispatchEvent(new Event("refresh"));
    }
    // A backup writes a library list too when Export Library List with Each Backup is on.
    if (success && (current.action === "backup" || current.action === "library-list")) {
        document.getElementById("library-list-table")?.dispatchEvent(new Event("refresh"));
    }

    // Measure again after something changed the files on disk. A vacuum that reclaimed
    // gigabytes is the moment the size card is read, and it would otherwise show the figure
    // from before the optimize until the page was reloaded.
    if (success && SIZE_CHANGING_ACTIONS.has(current.action)) {
        document.getElementById("database-size-card")?.dispatchEvent(new Event("refresh"));
    }
}

/** @param {any} payload */
function matchesActiveAction(payload) {
    if (!activeAction || !payload || typeof payload !== "object") {
        return false;
    }
    const payloadRequestId = String(payload.request_id || "");
    if (payloadRequestId !== "") {
        return payloadRequestId === activeAction.requestId;
    }
    const payloadJobId = String(payload.task_job_id || "");
    if (activeAction.jobId !== "") {
        return payloadJobId === activeAction.jobId;
    }

    const status = String(payload.status || "").toLowerCase();
    return !TERMINAL_STATUSES.has(status)
        && activeAction.taskKey !== ""
        && String(payload.task_key || "") === activeAction.taskKey;
}

/**
 * Called by main.js, which owns the global window event wiring.
 * @param {Event} event
 */
export function handleDatabaseTaskProgressEvent(event) {
    const payload = parsePayload(/** @type {CustomEvent} */ (event).detail);
    followBackupHistory(payload);
    if (!matchesActiveAction(payload)) {
        const status = String(payload?.status || "").toLowerCase();
        const payloadJobId = String(payload?.task_job_id || "");
        if (activeAction
            && activeAction.jobId === ""
            && TERMINAL_STATUSES.has(status)
            && payloadJobId !== ""
            && String(payload?.task_key || "") === activeAction.taskKey) {
            pendingTerminalPayloads.set(payloadJobId, payload);
        }
        return;
    }

    applyTaskProgressPayload(payload);
}

/**
 * Keeps Backup History in step with every backup. While a backup runs and the list does not show
 * it yet, which a backup that started after the list was drawn needs, this page's own included,
 * the list fetches itself again, so the run's Creating row is there to show how far it is. The
 * list marks that row with `data-backup-creating`, so the events of one run refresh it once.
 * When a backup this page did not start ends, such as one another tab, a schedule, or the page
 * before a reload started, the list fetches itself again so its row stops saying Creating. A
 * backup this page started is finished by its own action, which refreshes the list.
 *
 * @param {any} payload
 */
function followBackupHistory(payload) {
    const list = document.getElementById("backup-list-table");
    const backupKey = String(document.getElementById("backup-create-btn")?.dataset.taskKey || "");
    if (!list || backupKey === "" || !payload || String(payload.task_key || "") !== backupKey) {
        return;
    }
    showBackupProgress(list, payload);
    const status = String(payload.status || "").toLowerCase();
    if (status === "running" && !list.querySelector("[data-backup-creating]")) {
        list.dispatchEvent(new Event("refresh"));
        return;
    }
    if (activeAction && matchesActiveAction(payload)) {
        return;
    }
    if (TERMINAL_STATUSES.has(status)) {
        list.dispatchEvent(new Event("refresh"));
    }
}

/**
 * The run's own message, or "" when the event carries only the generic "Job failed." that a
 * status sent without the task, such as a time limit's stop, says, which names nothing.
 *
 * @param {any} payload
 * @param {string} status
 */
function ownMessage(payload, status) {
    const message = String(payload.message || "").trim();
    return message === "Job " + status + "." ? "" : message;
}

/**
 * Writes how far a running backup is on its Creating row, as "Creating, 45%", with the step it is
 * on, such as the copy's size so far, as the badge's tooltip. The run reports its copy, its check,
 * and its compression, which take minutes on a large library.
 *
 * @param {HTMLElement} list
 * @param {any} payload
 */
function showBackupProgress(list, payload) {
    const badge = /** @type {HTMLElement | null} */ (list.querySelector("[data-backup-creating] [data-backup-status]"));
    const percent = Number(payload.percent);
    if (!badge || String(payload.status || "").toLowerCase() !== "running" || !Number.isFinite(percent) || percent <= 0) {
        return;
    }
    badge.textContent = "Creating, " + formatCount(Math.min(99, Math.round(percent))) + "%";
    const message = String(payload.message || "").trim();
    if (message !== "") {
        badge.dataset.tooltip = message;
    }
}

/**
 * Reads the running action's job and Backup History again, because an update sent while live
 * updates were down reached nobody. main.js calls it each time they open.
 *
 * @returns {Promise<void>}
 */
export async function rereadDatabaseActions() {
    document.getElementById("backup-list-table")?.dispatchEvent(new Event("refresh"));
    const jobId = activeAction?.jobId || "";
    if (jobId === "") {
        return;
    }
    const response = await requestJson("/ui/tasks/" + encodeURIComponent(jobId), {cache: "no-store"});
    const job = response.ok ? response.data?.data?.job : null;
    if (job && activeAction?.jobId === jobId) {
        applyTaskProgressPayload({task_job_id: jobId, status: String(job.status || ""), message: String(job.errorMessage || "")});
    }
}

/** @param {any} payload */
function applyTaskProgressPayload(payload) {
    if (!activeAction) {
        return;
    }
    const status = String(payload.status || "").toLowerCase();
    if (status === "queued") {
        return;
    }
    if (status === "starting" || status === "running" || status === "cancel_requested") {
        const definition = ACTIONS[activeAction.action];
        activeAction.phase = "running";
        renderStatus(definition.target, activeAction.action, "running", definition.running);
        return;
    }
    if (status === "completed") {
        finishActiveAction(true);
        return;
    }
    if (status === "completed_with_errors") {
        finishActiveAction(false, ownMessage(payload, status) || ACTIONS[activeAction.action].failed);
        return;
    }
    if (status === "canceled") {
        const definition = ACTIONS[activeAction.action];
        finishActiveAction(false, definition.stopped || definition.failed);
        return;
    }
    if (status === "failed") {
        finishActiveAction(false, ownMessage(payload, status) || ACTIONS[activeAction.action].failed);
    }
}

function syncStatusFromServer() {
    if (!activeAction) {
        return;
    }
    const definition = ACTIONS[activeAction.action];
    const status = document.getElementById(definition.target);
    if (!status || String(status.dataset.databaseAction || "") !== activeAction.action) {
        setActionButtonsBusy(true);
        return;
    }

    activeAction.jobId = String(status.dataset.taskJobId || activeAction.jobId);
    const pendingPayload = pendingTerminalPayloads.get(activeAction.jobId);
    if (pendingPayload) {
        pendingTerminalPayloads.delete(activeAction.jobId);
        applyTaskProgressPayload(pendingPayload);
        if (!activeAction) {
            return;
        }
    }
    const state = String(status.dataset.databaseActionState || "");
    if (state === "error") {
        finishActiveAction(false, status.textContent?.trim() || definition.failed);
        return;
    }
    if (state === "success") {
        finishActiveAction(true, status.textContent?.trim() || definition.complete);
        return;
    }
    if (state === "running") {
        activeAction.phase = "running";
    }
    setActionButtonsBusy(true);
}

/**
 * Opens the post-restore report when the page arrived with one.
 *
 * Settings, Backups draws the dialog into the page it sends whenever a restore waits to be
 * reported, and sends no dialog otherwise, so the dialog being there is the signal and there
 * is no flag to read. It opens at page init, because a dialog fetched after the page's other
 * sections waited behind them for seconds.
 */
function openRestoreReportIfPresent() {
    const modal = document.getElementById("restore-report-modal");
    if (!modal) {
        return; // Nothing to report, which is the ordinary visit.
    }
    modal.querySelectorAll("[data-restore-report-close]").forEach((button) => {
        // The Done button also posts the dismissal, which swaps this markup away. Close and
        // the backdrop hide it, so a stray click does not discard the report unread.
        button.addEventListener("click", () => closeModal(modal));
    });
    wireModalBackdropClose(modal, () => closeModal(modal));
    openModal(modal);
}

function installHtmxListeners() {
    if (htmxListenersInstalled) {
        return;
    }
    htmxListenersInstalled = true;

    // A restore that cannot replace the database file in place stages it and restarts the app.
    // The status response's HX-Trigger carries the `app-restarting` event, which HTMX dispatches.
    // The power menu's overlay waits for the app to go down and come back.
    // This keeps the page from reloading into a server that is seconds from stopping.
    document.body.addEventListener("app-restarting", () => {
        notifyHostOfRestart();
        showRestartOverlay();
    });

    document.body.addEventListener("htmx:configRequest", (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        const element = actionElementFrom(detail?.elt || null);
        if (!element) {
            return;
        }
        const requestId = makeRequestId();
        element.dataset.requestId = requestId;
        detail.parameters = detail.parameters || {};
        detail.parameters.request_id = requestId;
    });

    document.body.addEventListener("htmx:beforeRequest", (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        const element = actionElementFrom(detail?.elt || null);
        if (!element) {
            return;
        }
        beginAction(element, String(element.dataset.requestId || makeRequestId()));
    });

    document.body.addEventListener("htmx:afterSwap", syncStatusFromServer);
    document.body.addEventListener("htmx:afterSettle", () => {
        if (activeAction) {
            setActionButtonsBusy(true);
        }
    });

    const failRequest = (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        if (actionElementFrom(detail?.elt || null)) {
            finishActiveAction(false, "The database action could not be started.");
        }
    };
    document.body.addEventListener("htmx:responseError", failRequest);
    document.body.addEventListener("htmx:sendError", failRequest);
    document.body.addEventListener("htmx:timeout", failRequest);
}

/**
 * @typedef {{
 *   orphaned: number,
 *   misfiled_titles: number,
 *   misfiled_library_files: number,
 *   misfiled_deleted_files: number,
 *   live_total: number,
 *   percent: number,
 *   threshold_percent: number,
 *   mass: boolean,
 *   refusal: string,
 * }} OrphanPurgePreview
 */

/**
 * Returns what the purge would remove, measured before the dialog opens.
 *
 * Null means the measurement failed, which is not the same as finding nothing. The caller
 * reports it and offers no purge either way.
 * @returns {Promise<OrphanPurgePreview | null>}
 */
async function fetchOrphanPreview() {
    const response = await requestJson("/ui/libraries/purge-orphaned/preview", {method: "GET", headers: {"X-Requested-With": "XMLHttpRequest"}});
    if (!response.ok) {
        return null;
    }
    const json = response.data;
    if (!json?.ok || !json.data) {
        return null;
    }
    return /** @type {OrphanPurgePreview} */ (json.data);
}

/**
 * Returns how many file records the purge removes: the orphans and every row on a misfiled title.
 * @param {OrphanPurgePreview} preview
 */
function orphanPurgeFileCount(preview) {
    return preview.orphaned + preview.misfiled_library_files + preview.misfiled_deleted_files;
}

/**
 * Returns the sentence about the share that the dialog leads its detail with.
 *
 * A checkbox reads the same for eleven files and for a whole library, so the number goes
 * where the reader is looking as they check it.
 * @param {OrphanPurgePreview} preview
 */
function orphanShareSentence(preview) {
    const files = orphanPurgeFileCount(preview);
    if (preview.live_total <= 0) {
        return formatCount(files) + " file records will be removed.";
    }
    const share = preview.percent < 0.1 ? "under 0.1" : preview.percent.toFixed(1);
    return formatCount(files) + " of " + formatCount(preview.live_total)
        + " indexed files (" + share + "%) will be removed.";
}

/**
 * Lists the file records removed when the purge includes misfiled titles.
 * @param {OrphanPurgePreview} preview
 * @returns {string[]}
 */
function orphanPurgeBreakdown(preview) {
    if (preview.misfiled_titles <= 0) {
        return [];
    }
    const lines = [];
    if (preview.orphaned > 0) {
        lines.push(formatCount(preview.orphaned) + " file records outside every library, live and deleted.");
    }
    const onThem = preview.misfiled_titles === 1 ? " on the misfiled title" : " on the misfiled titles";
    const libraryFiles = preview.misfiled_library_files;
    if (libraryFiles > 0) {
        const one = libraryFiles === 1;
        lines.push(formatCount(libraryFiles) + (one ? " file" : " files") + onThem + (one ? " is" : " are")
            + " in a library. The next scan registers " + (one ? "it" : "them")
            + " again without " + (one ? "its" : "their") + " MediaInfo and task history.");
    }
    const deletedFiles = preview.misfiled_deleted_files;
    if (deletedFiles > 0) {
        lines.push(formatCount(deletedFiles) + " records of deleted library files" + onThem + ".");
    }
    return lines;
}

/**
 * Queues the purge of every media_files row whose path no longer belongs to a configured
 * library path, as a Purge Scanned Data job.
 *
 * The dialog shows the job's progress until it ends and the page banner says how it ended. A
 * dialog closed while the job runs hands the job to the banner, which follows it by its ID.
 *
 * The dialog opens once the scope has been measured. An install with no library path has no
 * basis for calling anything orphaned and is told so rather than offered its whole library,
 * and a purge that would take a large share of the library names that share before the
 * checkbox is checked.
 * @returns {Promise<void>}
 */
async function purgeOrphanedFiles() {
    const button = document.getElementById("purge-orphaned-btn");
    if (!(button instanceof HTMLElement)) {
        return;
    }

    setActionButtonsBusy(true);
    renderStatus("maintenance-actions-status", "purge", "running", "Measuring orphaned files...");
    const preview = await fetchOrphanPreview();
    setActionButtonsBusy(false);

    if (!preview) {
        renderStatus("maintenance-actions-status", "purge", "error", "Orphaned files could not be counted, so nothing was purged.");
        return;
    }
    if (preview.refusal) {
        renderStatus("maintenance-actions-status", "purge", "error", preview.refusal);
        return;
    }
    if (preview.orphaned <= 0 && preview.misfiled_titles <= 0) {
        renderStatus("maintenance-actions-status", "purge", "success", "No orphaned files were found.");
        return;
    }

    clearStatus("maintenance-actions-status");

    const detail = [
        {text: orphanShareSentence(preview), variant: preview.mass ? "danger" : "info"},
    ];
    if (preview.mass) {
        detail.push({
            text: "That is more than the " + preview.threshold_percent
                + "% this install allows an unattended pass to remove. Check that every library path is"
                + " spelled and mounted as this machine sees it before continuing.",
            variant: "danger",
            break: true,
        });
    }
    const misfiled = preview.misfiled_titles;
    if (misfiled > 0) {
        detail.push({
            text: misfiled === 1
                ? "1 misfiled title that names no folder will be removed with its files."
                : formatCount(misfiled) + " misfiled titles that name no folder will be removed with their files.",
            break: true,
        });
        orphanPurgeBreakdown(preview).forEach((line) => detail.push({text: line, break: true}));
    }
    const explanation = "This usually happens after a library path is changed or removed. The libraries, the files on disk, the copies in the trash, and the titles with their tags are kept"
        + (misfiled > 0 ? ", except for the misfiled titles" : "")
        + ". The removed data cannot be recovered.";

    const res = await confirmAsk({
        title: "Purge Orphaned Files",
        variant: "danger",
        okLabel: "Purge Orphaned Files",
        okVariant: "danger",
        message: "This permanently removes the scanned data of files whose path belongs to no library.",
        detail,
        listLabel: "What will be deleted:",
        list: confirmLines(misfiled > 0 ? "purgeTitles" : "purgeFiles"),
        confirmText: explanation,
        checkbox: {
            label: "I understand this permanently deletes scanned data for orphaned files and cannot be undone.",
            required: true,
        },
        task: {
            followJob: true,
            jobStarting: "The purge is queued, and it starts as soon as no scan is running.",
            submit: async function () {
                const response = await requestJson("/ui/libraries/purge-orphaned", {form: {}});
                return queuedJobAnswer(response.data, "Tabularr did not answer, so the purge may not be queued. The Tasks page shows whether it runs.");
            },
        },
    });
    if (!res.confirmed || !res.jobId) {
        return;
    }
    if (res.jobEnd === null || res.jobEnd === undefined) {
        // The dialog was closed while the purge ran, so the banner follows the job from here.
        beginAction(button, "");
        if (activeAction) {
            activeAction.jobId = res.jobId;
            activeAction.phase = "running";
            renderStatus("maintenance-actions-status", "purge", "running", ACTIONS.purge.running);
        }
        void rereadDatabaseActions();
        return;
    }
    const completed = res.jobEnd.status === "completed";
    renderStatus("maintenance-actions-status", "purge", completed ? "success" : "error",
        res.jobEnd.message || (completed ? ACTIONS.purge.complete : ACTIONS.purge.failed));
    document.getElementById("database-size-card")?.dispatchEvent(new Event("refresh"));
}

/**
 * What a removal says when its request got no answer. The work runs inside the request, so a
 * lost answer says nothing about whether it finished, and the page's counts do.
 * @param {string} work What ran, such as "removal".
 * @returns {string}
 */
function lostAnswer(work) {
    return "Tabularr did not answer, but the " + work + " may still be running, so reload the page in a minute to see whether it finished.";
}

/**
 * Reads what the emptied-title removal would take, before the dialog opens.
 * @returns {Promise<{titles: number, files: number, held: EmptiedTitleHeld[], live_total: number, percent: number,
 *   threshold_percent: number, mass: boolean, refusal: string} | null>}
 */
async function fetchEmptiedTitlesPreview() {
    const response = await requestJson("/ui/libraries/purge-emptied-titles/preview", {method: "GET", headers: {"X-Requested-With": "XMLHttpRequest"}});
    if (!response.ok) {
        return null;
    }
    const json = response.data;
    if (!json?.ok || !json.data) {
        return null;
    }
    return json.data;
}

/**
 * An empty title that holds tags or choices a person made, which the removal keeps unless checked.
 * @typedef {{id: number, title: string, title_path: string, holds: string[]}} EmptiedTitleHeld
 */

/** What each kind of a person's work on a title is called in the dialog. */
const HELD_WORK_NAMES = {
    tags: "tags",
    hidden_links: "hidden tag links",
    rule_exclusions: "rule tags removed by hand",
    folder_name: "a kept folder name",
    metadata_choices: "metadata choices",
    provider_choices: "provider matches",
    episode_matches: "episode matches",
};

/**
 * The option that removes one empty title holding a person's work, named by the title.
 * @param {EmptiedTitleHeld} held
 * @returns {{name: string, label: string, checked: boolean, help: string}}
 */
function heldTitleToggle(held) {
    const name = held.title !== "" ? held.title : held.title_path;
    return {
        name: "title-" + held.id,
        label: "Remove " + name,
        checked: false,
        help: "Holds " + joinedList(held.holds.map((key) => HELD_WORK_NAMES[key] || key)) + ". Folder: " + held.title_path,
    };
}

/**
 * Removes the titles whose every file moved somewhere else.
 *
 * The same preview-then-confirm shape as the orphaned-file purge, because it removes the same
 * kind of thing for the same kind of reason: a name with nothing under it, which only the user
 * may decide is not wanted. Identity is durable and no scan reaches this.
 * @returns {Promise<void>}
 */
async function purgeEmptiedTitles() {
    const button = document.getElementById("purge-emptied-titles-btn");
    if (!(button instanceof HTMLElement)) {
        return;
    }
    const mercureAvailable = Boolean(appState.mercureUrl) && !appState.debugDisableMercure;

    setActionButtonsBusy(true);
    renderStatus("maintenance-actions-status", "remove-empty-titles", "running", "Looking for empty titles...");
    const preview = await fetchEmptiedTitlesPreview();
    setActionButtonsBusy(false);

    if (!preview) {
        renderStatus("maintenance-actions-status", "remove-empty-titles", "error", "The empty titles could not be counted, so nothing was removed.");
        return;
    }
    if (preview.refusal) {
        renderStatus("maintenance-actions-status", "remove-empty-titles", "success", preview.refusal);
        return;
    }
    const held = Array.isArray(preview.held) ? preview.held : [];
    if (preview.titles <= 0 && held.length === 0) {
        renderStatus("maintenance-actions-status", "remove-empty-titles", "success", "There is no empty title to remove.");
        return;
    }
    clearStatus("maintenance-actions-status");

    const share = preview.live_total > 0 ? (preview.percent).toFixed(1) : "0.0";
    const detail = [{
        text: preview.titles > 0
            ? formatCount(preview.titles) + " of " + formatCount(preview.live_total)
                + " titles will be removed, along with "
                + formatCount(preview.files) + " file records that point at paths those titles no longer hold."
            : "No title will be removed unless you check it below.",
        variant: preview.mass ? "danger" : "info",
    }];
    if (held.length > 0) {
        detail.push({
            text: (held.length === 1
                ? "1 empty title holds tags or choices you made, and it is kept unless you check it below."
                : formatCount(held.length) + " empty titles hold tags or choices you made, and they are kept unless you check them below.")
                + " A checked title loses them with it.",
            variant: "warning",
            break: true,
        });
    }
    if (preview.mass) {
        detail.push({
            text: "The empty titles are " + share + "% of the library, more than the " + preview.threshold_percent
                + "% this install allows an unattended pass to remove. Check that the moves were the ones you intended"
                + " before continuing.",
            variant: "danger",
            break: true,
        });
    }
    detail.push({
        text: "These titles hold no files. Each file they held was matched at another path or placed in"
            + " another title by a Library Scan, so it is still in the library under the title that holds it"
            + " now. This cannot be undone.",
        break: true,
    });

    await confirmAsk({
        title: "Remove Empty Titles",
        variant: "danger",
        okLabel: "Remove Empty Titles",
        okVariant: "danger",
        message: "This permanently removes the titles that hold no file in the library.",
        detail,
        listLabel: "What will be deleted:",
        list: confirmLines("purgeTitles"),
        checkbox: {
            label: "I understand this permanently deletes these titles and their episode numbering and cannot be undone.",
            required: true,
        },
        toggles: held.map(heldTitleToggle),
        task: {
            waitForExternal: mercureAvailable,
            submit: async function (requestId, state) {
                beginAction(button, requestId);
                const checked = held.filter((title) => state.toggles["title-" + title.id] === true).map((title) => title.id);
                const response = await requestJson("/ui/libraries/purge-emptied-titles", {form: {request_id: requestId, include_title_ids: checked.join(",")}});
                const json = response.data;
                if (!json) {
                    finishActiveAction(false, lostAnswer("removal"));
                    return {ok: false, error: lostAnswer("removal")};
                }
                if (!mercureAvailable) {
                    finishActiveAction(Boolean(json?.ok), extractErrorMessage(json, ""));
                }
                return {ok: Boolean(json?.ok), error: extractErrorMessage(json, "The removal failed.")};
            },
        },
    });
}

/**
 * Reads the albums whose files never held audio or video, before the dialog opens.
 * @returns {Promise<Array<{id: number, title: string, artist: string, title_path: string, files: string[]}> | null>}
 */
async function fetchAlbumsWithoutMedia() {
    const response = await requestJson("/ui/libraries/purge-albums-without-media/preview", {method: "GET", headers: {"X-Requested-With": "XMLHttpRequest"}});
    const json = response.data;
    if (!response.ok || !json?.ok || !Array.isArray(json.data?.albums)) {
        return null;
    }
    return json.data.albums;
}

/**
 * The option that keeps or removes one album, named by its album and artist, with its folder
 * and the files it holds under it.
 * @param {{id: number, title: string, artist: string, title_path: string, files: string[]}} album
 * @returns {import("app/confirm").ConfirmToggle}
 */
function albumToggle(album) {
    const name = album.title !== "" ? album.title : album.title_path.split("/").filter(Boolean).pop() || album.title_path;
    const shown = album.files.slice(0, 5).join(", ");
    const more = album.files.length > 5 ? ", and " + formatCount(album.files.length - 5) + " more" : "";
    return {
        name: String(album.id),
        label: album.artist !== "" ? name + " by " + album.artist : name,
        checked: true,
        help: album.title_path + ". Holds " + shown + more + ".",
    };
}

/**
 * Removes the albums a person chooses from those whose files never held audio or video.
 *
 * A music library makes no album of a cover or an `artist.nfo` alone, and these were made
 * before that rule. The list shows what each holds, every album starts checked, and the purge
 * takes the checked ones through Purge Scanned Data's path. The files stay on disk.
 * @returns {Promise<void>}
 */
async function purgeAlbumsWithoutMedia() {
    const button = document.getElementById("purge-albums-without-media-btn");
    if (!(button instanceof HTMLElement)) {
        return;
    }
    const mercureAvailable = Boolean(appState.mercureUrl) && !appState.debugDisableMercure;

    setActionButtonsBusy(true);
    renderStatus("maintenance-actions-status", "remove-empty-titles", "running", "Looking for albums without audio or video...");
    const albums = await fetchAlbumsWithoutMedia();
    setActionButtonsBusy(false);

    if (albums === null) {
        renderStatus("maintenance-actions-status", "remove-empty-titles", "error", "The albums could not be read, so nothing was removed.");
        return;
    }
    if (albums.length === 0) {
        renderStatus("maintenance-actions-status", "remove-empty-titles", "success", "No album is without audio or video.");
        return;
    }
    clearStatus("maintenance-actions-status");

    await confirmAsk({
        title: "Remove Albums Without Audio or Video",
        variant: "danger",
        okLabel: "Remove Albums",
        okVariant: "danger",
        message: countText(albums.length, "album holds", "albums hold") + " files that are neither audio nor video, such as covers, and never held a track.",
        detail: [{
            text: "The checked albums are removed with their file records. The files stay on disk and in the library,"
                + " and the next scan lists them without an album. This cannot be undone.",
        }],
        listLabel: "What will be deleted:",
        list: confirmLines("purgeTitles"),
        toggles: albums.map(albumToggle),
        checkbox: {
            label: "I understand this permanently deletes the checked albums and cannot be undone.",
            required: true,
        },
        task: {
            waitForExternal: mercureAvailable,
            submit: async function (requestId, state) {
                const chosen = Object.entries(state.toggles).filter(([, checked]) => checked).map(([id]) => id);
                if (chosen.length === 0) {
                    return {ok: false, error: "Check an album to remove."};
                }
                beginAction(button, requestId);
                const form = new URLSearchParams({request_id: requestId});
                chosen.forEach((id) => form.append("title_ids[]", id));
                const response = await requestJson("/ui/libraries/purge-albums-without-media", {form});
                const json = response.data;
                if (!json) {
                    finishActiveAction(false, lostAnswer("removal"));
                    return {ok: false, error: lostAnswer("removal")};
                }
                if (!mercureAvailable) {
                    finishActiveAction(Boolean(json?.ok), extractErrorMessage(json, ""));
                }
                return {ok: Boolean(json?.ok), error: extractErrorMessage(json, "The removal failed.")};
            },
        },
    });
}

function wirePurgeAlbumsWithoutMediaButton() {
    const button = document.getElementById("purge-albums-without-media-btn");
    if (!button || button.dataset.databaseActionWired === "true") {
        return;
    }
    button.dataset.databaseActionWired = "true";
    button.addEventListener("click", function () {
        void purgeAlbumsWithoutMedia();
    });
}

function wirePurgeEmptiedTitlesButton() {
    const button = document.getElementById("purge-emptied-titles-btn");
    if (!button || button.dataset.databaseActionWired === "true") {
        return;
    }
    button.dataset.databaseActionWired = "true";
    button.addEventListener("click", function () {
        void purgeEmptiedTitles();
    });
}

function wirePurgeOrphanedButton() {
    const button = document.getElementById("purge-orphaned-btn");
    if (!button || button.dataset.databaseActionWired === "true") {
        return;
    }
    button.dataset.databaseActionWired = "true";
    button.addEventListener("click", function () {
        void purgeOrphanedFiles();
    });
}

// --- Backup schedule modal (shared #schedule-modal, backup-only view) ---

// The identity fields the backup schedule cannot change. It is the seeded system schedule,
// so only the cadence and the enabled flag apply, and each field's whole wrapper is hidden,
// as settings-schedules.js does for a system schedule.
const SCHEDULE_IDENTITY_FIELD_IDS = [
    "schedule-name",
    "schedule-preset-combo",
    "schedule-target-paths",
];

/** @param {boolean} hidden */
function toggleScheduleIdentityFields(hidden) {
    SCHEDULE_IDENTITY_FIELD_IDS.forEach((id) => {
        const el = document.getElementById(id);
        const field = el ? el.closest(".field") : null;
        if (field instanceof HTMLElement) {
            field.style.display = hidden ? "none" : "";
        }
        // The required Name input does not block a submit while it is hidden.
        if (id === "schedule-name" && el instanceof HTMLInputElement) {
            el.required = !hidden;
        }
    });
}

/**
 * Opens the shared schedule modal, filled from the backup-schedule card's data-sched-*
 * attributes.
 *
 * Only the cadence and the enabled fields are shown, and the form posts to
 * /settings/schedules/backup-card-save, which the server wires.
 */
function openBackupScheduleModal() {
    const modal = document.getElementById("schedule-modal");
    if (!modal) {
        return;
    }
    const card = document.querySelector("#backup-schedule-card .backup-schedule");
    const ds = card instanceof HTMLElement ? card.dataset : {};

    const title = document.getElementById("schedule-modal-title");
    if (title) {
        title.textContent = "Back Up Database Schedule";
    }

    const idInput = document.getElementById("schedule-edit-id");
    if (idInput instanceof HTMLInputElement) {
        idInput.value = ds.schedId || "0";
    }

    fillCadenceFields(ds, {value: "3", time: "01:00"});

    const enabled = ds.schedEnabled !== "0";
    const enabledCheckbox = document.getElementById("schedule-enabled");
    if (enabledCheckbox instanceof HTMLInputElement) {
        enabledCheckbox.checked = enabled;
    }
    const enabledHidden = document.getElementById("schedule-enabled-hidden");
    if (enabledHidden instanceof HTMLInputElement) {
        enabledHidden.value = enabled ? "1" : "0";
    }

    toggleScheduleIdentityFields(true);
    setModalMessageEl(document.getElementById("schedule-modal-message"), "", "");

    openModal(modal);
    // The backup schedule always exists, so the dialog only ever edits it.
    gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("schedule-form")), true);
}

function initBackupScheduleModal() {
    const modal = document.getElementById("schedule-modal");
    const card = document.getElementById("backup-schedule-card");
    if (!modal || !card) {
        return;
    }

    // The Edit button lives inside the HTMX-swapped card, so it is delegated from the stable
    // container and survives every rerender.
    card.addEventListener("click", (event) => {
        const trigger = event.target instanceof Element
            ? event.target.closest("[data-backup-schedule-edit]")
            : null;
        if (trigger) {
            openBackupScheduleModal();
        }
    });

    // The floor only bounds a minutes cadence, so it has to follow the unit here as well
    // as on the Schedules page. Without it the field on this page keeps whichever `min`
    // it was opened with.
    getCombobox("schedule-unit-combo")?.subscribe(syncIntervalFloor);
    getCombobox("schedule-unit-combo")?.subscribe(syncCadenceFields);

    document.getElementById("close-schedule-modal")?.addEventListener("click", () => closeModal(modal));
    document.getElementById("cancel-schedule-modal")?.addEventListener("click", () => closeModal(modal));
    wireModalBackdropClose(modal, () => closeModal(modal));
}

/**
 * Wires the Export Library List dialog: the history header's button opens it, Cancel and the
 * backdrop close it, and the file names follow the chosen day. Submitting closes it, and the
 * run reports on the Backup History status line like the other database actions.
 */
function initLibraryListExportModal() {
    const modal = document.getElementById("library-list-export-modal");
    const opener = document.getElementById("library-list-export-btn");
    if (!modal || !opener) {
        return;
    }
    const close = () => closeModal(modal);
    opener.addEventListener("click", () => openModal(modal));
    modal.querySelectorAll("[data-library-list-close]").forEach((button) => button.addEventListener("click", close));
    wireModalBackdropClose(modal, close);

    const date = /** @type {HTMLInputElement | null} */ (document.getElementById("library-list-export-date"));
    date?.addEventListener("input", () => {
        const day = date.value;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) {
            return;
        }
        modal.querySelectorAll("[data-library-list-name]").forEach((code) => {
            code.textContent = String(code.textContent || "").replace(/\d{4}-\d{2}-\d{2}/, day);
        });
    });
    document.getElementById("library-list-export-form")?.addEventListener("htmx:beforeRequest", close);
}

/**
 * Wires the Download Backup dialog. A finished row's Download button in Backup History opens it
 * with the backup's name. {@link wireDownloadDialog} says how the dialog saves the file.
 */
function initBackupDownloadModal() {
    wireDownloadDialog("backup", (opener) => {
        const id = String(opener.dataset.backupDownload || "");
        return /^\d+$/.test(id)
            ? {name: String(opener.dataset.backupName || ""), url: "/ui/system/backups/" + id + "/download"}
            : null;
    });
}

/**
 * Wires the Download Support Export dialog of the Logs page. Each file of a support export has a
 * Download button in the Support section, which opens the dialog with the file's name.
 */
function initSupportDownloadModal() {
    wireDownloadDialog("support", (opener) => {
        const name = String(opener.dataset.supportDownload || "");
        return name === ""
            ? null
            : {name, url: "/ui/system/support-exports/" + encodeURIComponent(name) + "/download"};
    });
}

/**
 * Wires a dialog that downloads one guarded file, the backup's or a support export's.
 *
 * The buttons that open it come and go with their list's swaps, so the click is caught on the
 * body, from any element with `data-<kind>-download`. The dialog's Download posts to the file's
 * address, which checks the current password while sign-in is on and answers with the address
 * and a ticket, and then saves the file from that address through a link, so the browser writes
 * it to disk a piece at a time rather than holding a large database in the page. A refusal, such
 * as a wrong password, stays in the dialog.
 *
 * @param {string} kind `backup` or `support`, the prefix of the dialog's ids and attributes.
 * @param {(opener: HTMLElement) => ({name: string, url: string} | null)} fileOf The file a button names.
 */
function wireDownloadDialog(kind, fileOf) {
    const modal = document.getElementById(kind + "-download-modal");
    const form = document.getElementById(kind + "-download-form");
    if (!modal || !form) {
        return;
    }
    const message = modal.querySelector("[data-" + kind + "-download-message]");
    const password = /** @type {HTMLInputElement | null} */ (document.getElementById(kind + "-download-current-password"));
    /** @type {{name: string, url: string} | null} */
    let file = null;
    const close = () => {
        if (password) {
            password.value = "";
        }
        closeModal(modal);
    };
    modal.querySelectorAll("[data-" + kind + "-download-close]").forEach((button) => button.addEventListener("click", close));
    wireModalBackdropClose(modal, close);

    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const opener = /** @type {HTMLElement | null} */ (target?.closest("[data-" + kind + "-download]") ?? null);
        if (!opener) {
            return;
        }
        file = fileOf(opener);
        const name = modal.querySelector("[data-" + kind + "-download-name]");
        if (name) {
            name.textContent = file?.name ?? "";
        }
        setModalMessageEl(message, "", "");
        openModal(modal);
        password?.focus();
    });

    form.addEventListener("submit", (event) => {
        event.preventDefault();
        if (file) {
            void download(file.url);
        }
    });

    /** @param {string} address */
    async function download(address) {
        setModalMessageEl(message, "Checking…", "pending");
        const answer = await requestJson(address, {
            form: password ? {current_password: password.value} : {},
            headers: {Accept: "application/json"},
        });
        const url = String(answer.data?.data?.url || "");
        if (!answer.ok || !url.startsWith(address.slice(0, address.lastIndexOf("/") + 1))) {
            setModalMessageEl(message, answer.message || "Tabularr did not answer with the address of the file.", "error");
            return;
        }
        const link = document.createElement("a");
        link.setAttribute("href", url);
        link.hidden = true;
        document.body.appendChild(link);
        link.click();
        link.remove();
        close();
    }
}

/** Initializes the support exports of the Logs page, which run as the Backups actions do. */
export function initSupportExports() {
    installHtmxListeners();
    initSupportDownloadModal();
}

export function initDatabasePage() {
    installHtmxListeners();
    wirePurgeOrphanedButton();
    wirePurgeEmptiedTitlesButton();
    wirePurgeAlbumsWithoutMediaButton();
    initBackupScheduleModal();
    initLibraryListExportModal();
    initBackupDownloadModal();
    initSettingsBundle();
    openRestoreReportIfPresent();
}
