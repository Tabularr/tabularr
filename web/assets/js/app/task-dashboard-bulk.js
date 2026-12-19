/**
 * Row selection and the bulk actions on the task dashboard.
 *
 * It tracks which history runs are checked, shows and hides the bulk-action bar, and posts
 * the bulk status, delete and review requests, the row's review button and Review All. The
 * selection is held in a Set at module scope, so it survives an HTMX inner swap of the
 * dashboard content, and the checkboxes are brought back into step with the Set after every swap.
 *
 * After the header checkbox selects the page, the bar offers Select All, which selects every
 * run the filter matches. The bulk actions then send `scope=matching` and the filter fields,
 * and the server resolves the runs.
 *
 * A row that stands for several runs that failed the same way lists their ids in
 * `data-job-ids`, and its checkbox and review button act on all of them.
 *
 * A Failed row's Retry runs the whole task again, and its answer is toasted here.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {confirmDialog} from "app/confirm";
import {confirmLines} from "app/confirm-lines";
import {csrfToken} from "app/csrf";
import {toast} from "app/toast";
import {refreshTaskDashboardRegions} from "app/task-activity-refresh";

/** @type {Set<number>} */
const selectedJobIds = new Set();

/**
 * The selected runs that were unfinished when their row last rendered. A run selected on an
 * earlier page keeps the state its row had there.
 *
 * @type {Set<number>}
 */
const unfinishedJobIds = new Set();

/**
 * The runs whose group disclosure is open, so a refresh of the history keeps it open.
 *
 * @type {Set<number>}
 */
const openGroupJobIds = new Set();

/**
 * The runs a row's control acts on: every run of a group, or the row's own run.
 *
 * @param {HTMLElement} element  a row checkbox, a review button or a group disclosure
 * @returns {number[]}
 */
function elementJobIds(element) {
    const list = element.dataset.jobIds;
    const ids = list ? list.split(",").map(Number) : [Number(element.dataset.jobId || 0)];

    return ids.filter((id) => id > 0);
}

/**
 * The filter fields Select All was taken under, or null while the selection is the checked
 * runs. While set, the bulk actions act on every run these fields match.
 *
 * @type {Record<string, string> | null}
 */
let matchingFilter = null;

function bulkBar() {
    return document.getElementById("td-bulk-bar");
}

/** The runs the filter matches, as the server counted them for the rendered list. */
function matchingCount() {
    return Number(bulkBar()?.dataset.matchingCount || 0);
}

/** The number of runs the bulk actions act on. */
function selectionSize() {
    return matchingFilter !== null ? matchingCount() : selectedJobIds.size;
}

/**
 * The request fields naming the selection: the filter with `scope=matching` after Select
 * All, else the checked runs' ids.
 *
 * @returns {Record<string, unknown>}
 */
function selectionBody() {
    return matchingFilter !== null ? {...matchingFilter, scope: "matching"} : {job_ids: Array.from(selectedJobIds)};
}

function countEl() {
    return document.getElementById("td-bulk-count-num");
}

function refreshBulkBar() {
    if (matchingFilter !== null && matchingCount() === 0) {
        matchingFilter = null;
    }
    const boxes = document.querySelectorAll(".td-row-checkbox");
    const allChecked = boxes.length > 0 && Array.from(boxes).every((b) => /** @type {HTMLInputElement} */ (b).checked);
    const bar = bulkBar();
    const count = countEl();
    if (count) {
        count.textContent = formatCount(selectionSize());
    }
    if (bar) {
        bar.hidden = selectionSize() === 0;
        // The status overrides clear a run whose worker is gone, so a finished run never needs one.
        const holdsUnfinished = matchingFilter !== null
            ? bar.dataset.matchingUnfinished === "1"
            : Array.from(selectedJobIds).some((id) => unfinishedJobIds.has(id));
        bar.querySelectorAll("[data-action='dashboard.bulk-status']").forEach((button) => {
            /** @type {HTMLElement} */ (button).hidden = !holdsUnfinished;
        });
        // Select All is offered once the page is checked and the filter matches more runs than are selected.
        const selectMatchingButton = /** @type {HTMLElement | null} */ (bar.querySelector("[data-action='dashboard.select-matching']"));
        if (selectMatchingButton) {
            selectMatchingButton.hidden = matchingFilter !== null || !allChecked || matchingCount() <= selectedJobIds.size;
        }
    }
    // Bring the select-all checkbox into step.
    const selectAll = /** @type {HTMLInputElement | null} */ (document.getElementById("td-select-all"));
    if (selectAll) {
        selectAll.checked = allChecked;
        selectAll.indeterminate = !allChecked && selectedJobIds.size > 0;
    }
}

/**
 * Records whether a row's run is unfinished, from the checkbox the row rendered.
 *
 * @param {number} jobId
 * @param {HTMLElement} box
 */
function noteRowState(jobId, box) {
    if (box.dataset.unfinished === "1") {
        unfinishedJobIds.add(jobId);
    } else {
        unfinishedJobIds.delete(jobId);
    }
}

/**
 * Checks or clears a row's checkbox and marks its row, which draws the selected wash.
 *
 * @param {Element} box
 * @param {boolean} checked
 */
function setRowChecked(box, checked) {
    /** @type {HTMLInputElement} */ (box).checked = checked;
    box.closest(".td-row")?.classList.toggle("is-selected", checked);
}

/**
 * Checks the boxes again from the kept Set after an HTMX swap. A group's box is checked when
 * all its runs are. After Select All every row is checked and joins the Set, and a changed
 * filter ends Select All, because the runs it named are no longer the list.
 */
function resyncCheckboxes() {
    if (matchingFilter !== null && JSON.stringify(dashboardFilterFields()) !== JSON.stringify(matchingFilter)) {
        matchingFilter = null;
    }
    document.querySelectorAll(".td-row-checkbox").forEach((box) => {
        const ids = elementJobIds(/** @type {HTMLElement} */ (box));
        if (ids.length > 0) {
            if (matchingFilter !== null) {
                ids.forEach((id) => selectedJobIds.add(id));
            }
            setRowChecked(box, ids.every((id) => selectedJobIds.has(id)));
            ids.forEach((id) => noteRowState(id, /** @type {HTMLElement} */ (box)));
        }
    });
    refreshBulkBar();
}

/** Selects every run the filter matches, on every page, as the filter stands now. */
function selectMatching() {
    if (matchingCount() === 0) {
        return;
    }
    matchingFilter = dashboardFilterFields();
    refreshBulkBar();
}

/** Opens each group disclosure again whose runs were open before an HTMX swap. */
function resyncGroups() {
    document.querySelectorAll(".td-row-group > details").forEach((node) => {
        const details = /** @type {HTMLDetailsElement} */ (node);
        if (elementJobIds(details).some((id) => openGroupJobIds.has(id))) {
            details.open = true;
        }
    });
}

/**
 * Remembers a group disclosure opening or closing. The `toggle` event does not bubble, so a
 * capture listener on the document hears it.
 *
 * @param {Event} event
 */
function noteGroupToggle(event) {
    const details = event.target;
    if (!(details instanceof HTMLDetailsElement) || details.parentElement?.classList.contains("td-row-group") !== true) {
        return;
    }
    elementJobIds(details).forEach((id) => {
        if (details.open) {
            openGroupJobIds.add(id);
        } else {
            openGroupJobIds.delete(id);
        }
    });
}

/**
 * @param {boolean} checked
 */
function toggleSelectAll(checked) {
    if (!checked) {
        matchingFilter = null;
    }
    document.querySelectorAll(".td-row-checkbox").forEach((box) => {
        setRowChecked(box, checked);
        elementJobIds(/** @type {HTMLElement} */ (box)).forEach((id) => {
            noteRowState(id, /** @type {HTMLElement} */ (box));
            if (checked) {
                selectedJobIds.add(id);
            } else {
                selectedJobIds.delete(id);
            }
        });
    });
    refreshBulkBar();
}

/**
 * @param {number | number[]} jobIds  the row's run, or every run of a group
 * @param {boolean} checked
 * @param {boolean} [unfinished]  whether the row's run had not finished when it rendered
 */
function rowToggle(jobIds, checked, unfinished = false) {
    if (!checked) {
        matchingFilter = null;
    }
    for (const jobId of Array.isArray(jobIds) ? jobIds : [jobIds]) {
        if (unfinished) {
            unfinishedJobIds.add(jobId);
        } else {
            unfinishedJobIds.delete(jobId);
        }
        if (checked) {
            selectedJobIds.add(jobId);
        } else {
            selectedJobIds.delete(jobId);
        }
    }
    refreshBulkBar();
}

function clearSelection() {
    matchingFilter = null;
    selectedJobIds.clear();
    document.querySelectorAll(".td-row-checkbox").forEach((box) => setRowChecked(box, false));
    refreshBulkBar();
}

/**
 * The toast for a status override. A run that had finished keeps its status, and so does a
 * run whose worker is still running, which Cancel stops instead.
 *
 * @param {string} status   "completed", "failed" or "canceled"
 * @param {number} changed  runs the override changed
 * @param {number} finished runs left because they had finished
 * @param {number} live     runs left because their worker is still running
 * @returns {string}
 */
function statusSetMessage(status, changed, finished, live) {
    const parts = [];
    if (changed > 0 || (finished === 0 && live === 0)) {
        parts.push(countText(changed, "run", "runs") + " marked " + status + ".");
    }
    if (finished > 0) {
        parts.push(countText(finished, "run had finished and was", "runs had finished and were") + " left unchanged.");
    }
    if (live > 0) {
        parts.push(countText(live, "run is still running and was", "runs are still running and were")
            + " left unchanged. Stop " + (live === 1 ? "it" : "them") + " with Cancel.");
    }

    return parts.join(" ");
}

/**
 * @param {string} status  "completed", "failed" or "canceled"
 */
async function bulkStatus(status) {
    if (selectionSize() === 0) {
        return;
    }
    const selection = selectionBody();
    const response = await requestJson("/ui/tasks/bulk-status", {json: {...selection, set_status: status, _csrf: csrfToken()}});
    const json = response.data;
    if (!response.ok || !json?.ok) {
        toast.error(extractErrorMessage(json, "The runs could not be marked."));
        return;
    }
    try {
        // The bar is the toast's host while it is shown, so the selection clears first.
        clearSelection();
        const changed = Number(json?.data?.changed ?? 0);
        const finished = Number(json?.data?.finished ?? 0);
        const live = Number(json?.data?.live ?? 0);
        const message = statusSetMessage(status, changed, finished, live);
        if (live > 0) {
            toast.warning(message);
        } else if (finished > 0) {
            toast.info(message);
        } else {
            toast.success(message);
        }
        refreshTaskDashboardRegions("bulk-status");
    } catch {
        toast.error("Network error while marking runs.");
    }
}

/**
 * The toast for a bulk delete that kept runs holding staged files.
 *
 * A staged file is accepted with the options its run recorded, so that run is kept until
 * every staged file it holds is accepted or rejected.
 *
 * @param {number} deleted  runs the request deleted
 * @param {number} kept     runs kept for their staged files
 * @returns {string}
 */
function keptForStagedFilesMessage(deleted, kept) {
    const one = kept === 1;
    const keptText = "Kept " + countText(kept, "run that has", "runs that have") + " staged files waiting";
    const deletedText = deleted > 0 ? ", and deleted " + formatCount(deleted) : "";
    const next = one
        ? "Accept or reject its staged files, then delete it."
        : "Accept or reject their staged files, then delete them.";

    return keptText + deletedText + ". " + next;
}

/**
 * The toast for a bulk delete that kept runs, whether still queued or running or holding
 * staged files.
 *
 * A queued or running run's worker still writes it, so it is kept until it finishes.
 *
 * @param {number} deleted  runs the request deleted
 * @param {number} kept     runs kept for their staged files
 * @param {number} active   runs kept because they are still queued or running
 * @returns {string}
 */
function keptJobsMessage(deleted, kept, active) {
    if (active === 0) {
        return keptForStagedFilesMessage(deleted, kept);
    }
    const activeText = "Kept " + countText(active, "run that is", "runs that are") + " still queued or running";
    const stagedText = kept > 0 ? " and " + countText(kept, "run that has", "runs that have") + " staged files waiting" : "";
    const deletedText = deleted > 0 ? ", and deleted " + formatCount(deleted) : "";
    let next;
    if (kept > 0) {
        next = "Delete each one once it finishes and its staged files are accepted or rejected.";
    } else {
        next = active === 1 ? "Delete it once it finishes." : "Delete them once they finish.";
    }

    return activeText + stagedText + deletedText + ". " + next;
}

/** The history filter fields Review All and the other `scope=matching` actions send. */
const FILTER_FIELDS = ["status", "trigger_source", "search", "date_range", "kind", "show_reviewed"];

/**
 * The history filter as the list last sent it, read from the page's own controls, so the
 * server resolves the same runs the list shows.
 *
 * @returns {Record<string, string>}
 */
function dashboardFilterFields() {
    /** @type {Record<string, string>} */
    const fields = {};
    const content = document.getElementById("task-activity-content");
    if (!content) {
        return fields;
    }
    content.querySelectorAll("input[name]").forEach((node) => {
        const input = /** @type {HTMLInputElement} */ (node);
        if (!FILTER_FIELDS.includes(input.name)) {
            return;
        }
        if ((input.type === "radio" || input.type === "checkbox") && !input.checked) {
            return;
        }
        fields[input.name] = input.value;
    });

    return fields;
}

/**
 * The toast for a review request, which says how many runs changed. A run the mark does not
 * apply to, or one already in the asked state, stays as it was.
 *
 * @param {boolean} reviewed
 * @param {number} changed
 * @param {number} requested
 * @returns {string}
 */
function reviewedMessage(reviewed, changed, requested) {
    const state = reviewed ? "reviewed" : "unreviewed";
    if (requested === 0) {
        return "No runs match the filter.";
    }
    if (changed === requested) {
        return countText(changed, "run", "runs") + " marked " + state + ".";
    }
    if (changed === 0 && requested === 1) {
        return reviewed ? "The run has no errors or is reviewed already." : "The run is not reviewed.";
    }
    if (changed === 0) {
        return reviewed
            ? "None of the " + formatCount(requested) + " runs changed. They have no errors or are reviewed already."
            : "None of the " + formatCount(requested) + " runs are reviewed.";
    }
    const one = requested - changed === 1;
    let rest;
    if (reviewed) {
        rest = one ? "The other had no errors or was reviewed already." : "The others had no errors or were reviewed already.";
    } else {
        rest = one ? "The other was not reviewed." : "The others were not reviewed.";
    }

    return formatCount(changed) + " of " + countText(requested, "run", "runs") + " marked " + state + ". " + rest;
}

/**
 * Shows the toast for a review request's answer: success when every run changed, else info.
 *
 * @param {boolean} reviewed
 * @param {{changed: number, requested: number}} outcome
 */
function toastReviewed(reviewed, outcome) {
    const message = reviewedMessage(reviewed, outcome.changed, outcome.requested);
    if (outcome.changed > 0 && outcome.changed === outcome.requested) {
        toast.success(message);
    } else {
        toast.info(message);
    }
}

/**
 * Posts a review request and refreshes the history and its counts.
 *
 * @param {Record<string, unknown>} body  `job_ids` or `scope=matching` with the filter fields
 * @param {boolean} reviewed
 * @returns {Promise<{changed: number, requested: number} | null>}
 */
async function postReview(body, reviewed) {
    const response = await requestJson("/ui/tasks/bulk-review", {json: {...body, reviewed: reviewed ? "1" : "0", _csrf: csrfToken()}});
    const json = response.data;
    if (!response.ok || !json?.ok) {
        toast.error(extractErrorMessage(json, "The runs could not be marked."));
        return null;
    }
    try {
        refreshTaskDashboardRegions("review");
        return {changed: Number(json?.data?.changed ?? 0), requested: Number(json?.data?.requested ?? 0)};
    } catch {
        toast.error("Network error while marking runs.");
        return null;
    }
}

/**
 * The row's review button, which marks every run of a group. The refresh redraws the row
 * dimmed or not, and on an error filter a reviewed row leaves the list for the hidden-runs line.
 *
 * @param {number | number[]} jobIds
 * @param {boolean} reviewed
 */
async function reviewRow(jobIds, reviewed) {
    const ids = (Array.isArray(jobIds) ? jobIds : [jobIds]).filter((id) => id > 0);
    if (ids.length === 0) {
        return;
    }
    await postReview({job_ids: ids}, reviewed);
}

/**
 * @param {boolean} reviewed
 */
async function bulkReview(reviewed) {
    if (selectionSize() === 0) {
        return;
    }
    const selection = selectionBody();
    clearSelection();
    const outcome = await postReview(selection, reviewed);
    if (outcome === null) {
        return;
    }
    toastReviewed(reviewed, outcome);
}

/**
 * Review All marks every unreviewed run the filter matches, on every page, after a
 * confirmation that states the count.
 *
 * @param {number} count  unreviewed runs the filter matches, as the server counted them
 */
async function reviewAll(count) {
    if (count < 1) {
        return;
    }
    if (!await confirmDialog({
        title: "Review All",
        message: countText(count, "run is", "runs are") + " marked reviewed.",
        variant: "info",
        okLabel: "Mark Reviewed",
    })) {
        return;
    }
    const outcome = await postReview({...dashboardFilterFields(), scope: "matching"}, true);
    if (outcome !== null) {
        toastReviewed(true, outcome);
    }
}

/**
 * Deletes the selected runs after a confirmation that states the count. The server keeps a
 * queued or running run and a run holding staged files, and the toast says so.
 */
async function bulkDelete() {
    const count = selectionSize();
    if (count === 0) {
        return;
    }
    const selection = selectionBody();
    if (!await confirmDialog({
        title: "Delete Runs",
        message: "This deletes " + countText(count, "run", "runs") + " from the task history. No media file is touched.",
        variant: "danger",
        okLabel: "Delete",
        detail: "Runs still queued or running, and runs with staged files waiting or rejected files that can return, are kept. This cannot be undone.",
        listLabel: "What is deleted:",
        list: confirmLines("deleteRuns"),
    })) {
        return;
    }
    const response = await requestJson("/ui/tasks/bulk-delete", {json: {...selection, _csrf: csrfToken()}});
    const json = response.data;
    if (!response.ok || !json?.ok) {
        toast.error(extractErrorMessage(json, "The runs could not be deleted."));
        return;
    }
    try {
        // The bar is the toast's host while it is shown, so the selection clears first and
        // the toast lands where the reader still sees it.
        clearSelection();
        const kept = Number(json?.data?.kept ?? 0);
        const active = Number(json?.data?.active ?? 0);
        if (kept > 0 || active > 0) {
            toast.warning(keptJobsMessage(Number(json?.data?.deleted ?? 0), kept, active));
        } else {
            toast.success(countText(Number(json?.data?.deleted ?? 0), "run", "runs") + " deleted.");
        }
        refreshTaskDashboardRegions("bulk-delete");
    } catch {
        toast.error("Network error while deleting runs.");
    }
}

/**
 * The toast for a Run Again that started the whole task again: the new run's number, and whether
 * it waits in the queue or joined a run already queued with the same work.
 *
 * @param {{job_id?: number, status?: string, deduplicated?: boolean}} data  the launch payload
 * @returns {string}
 */
function retriedMessage(data) {
    const jobId = Number(data?.job_id || 0);
    if (data?.deduplicated === true) {
        return "Running again in task #" + jobId + ", which was already queued.";
    }
    if (data?.status === "queued") {
        return "Running again as task #" + jobId + ", which waits in the queue.";
    }

    return "Running again as task #" + jobId + ".";
}

/**
 * Handles the answer to a Failed row's Retry: toasts the new run, or why the retry did not
 * start, and refreshes the history so the row shows the retry.
 *
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 */
function handleRetried(event) {
    /** @type {{ok?: boolean, data?: {job_id?: number, status?: string, deduplicated?: boolean}, error?: {message?: string} | string}} */
    let body = {};
    try {
        body = JSON.parse(String(event?.detail?.xhr?.responseText || "{}"));
    } catch {
        body = {};
    }
    if (!event?.detail?.successful || body.ok !== true) {
        const error = extractErrorMessage(body, "");
        toast.error(error !== "" ? error : "The retry did not start.");
        return;
    }
    toast.success(retriedMessage(body.data ?? {}));
    refreshTaskDashboardRegions("retry");
}

export function installDashboardBulk() {
    document.addEventListener("htmx:afterSettle", () => {
        if (document.getElementById("task-activity-content")) {
            resyncCheckboxes();
            resyncGroups();
        }
    });
    document.addEventListener("toggle", noteGroupToggle, true);
    resyncCheckboxes();
}

// The dashboard's own controls. A row checkbox already carries the job it is for as
// `data-job-id`, which is what the bulk bar reads too, so the action takes nothing from
// markup that the row was not already saying.
registerActions({
    "dashboard.select-all": (element) => toggleSelectAll(element instanceof HTMLInputElement && element.checked),
    "dashboard.select-matching": () => selectMatching(),
    "dashboard.row-toggle": (element) => {
        const checked = element instanceof HTMLInputElement && element.checked;
        setRowChecked(element, checked);
        rowToggle(elementJobIds(element), checked, element.dataset.unfinished === "1");
    },
    "dashboard.bulk-status": (element) => void bulkStatus(String(element.dataset.status || "")),
    "dashboard.bulk-delete": () => void bulkDelete(),
    "dashboard.bulk-review": (element) => void bulkReview(element.dataset.reviewed === "1"),
    "dashboard.review": (element) => void reviewRow(elementJobIds(element), element.dataset.reviewed === "1"),
    "dashboard.review-all": (element) => void reviewAll(Number(element.dataset.count || 0)),
    "dashboard.clear": () => clearSelection(),
    "dashboard.retried": (element, event) => handleRetried(
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
    ),
});

export {
    toggleSelectAll as dashboardToggleSelectAll,
    selectMatching as dashboardSelectMatching,
    rowToggle as dashboardRowToggle,
    bulkStatus as dashboardBulkStatus,
    bulkDelete as dashboardBulkDelete,
    bulkReview as dashboardBulkReview,
    reviewRow as dashboardReviewRow,
    reviewAll as dashboardReviewAll,
    reviewedMessage as dashboardReviewedMessage,
    retriedMessage as dashboardRetriedMessage,
    handleRetried as dashboardHandleRetried,
    statusSetMessage as dashboardStatusSetMessage,
    dashboardFilterFields,
    keptForStagedFilesMessage as dashboardKeptForStagedFilesMessage,
    keptJobsMessage as dashboardKeptJobsMessage,
};
