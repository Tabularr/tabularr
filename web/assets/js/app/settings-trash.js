/**
 * The Trash page's restore feedback, its manual emptying action, and Find Unrecorded Files.
 *
 * The filters, the pager and the table swap use HTMX. Restore and manual emptying
 * post to JSON endpoints, so this module handles their feedback and the empty button state.
 * `/ui/files/{id}/restore` answers 200 with the queued Restore File Version job, or 409 with a message
 * for a refusal that can be acted on: the file is already live, or the library is read only.
 * The job's end, through app/restore-job, says whether the file is back or why it is not.
 * `hx-swap="none"` leaves those messages nowhere to land, so without this the dialog closes
 * and the page looks as though nothing was asked. The file-history modal speaks the same
 * messages through {@link historyHandleRestore} in app/history-modal, and this is that
 * contract on the one other surface offering the button.
 *
 * A row is keyed `file:123` or `copy:45`, because the two trash ledgers' ids overlap. A backup
 * copy's Restore posts to `/ui/trash-copies/{id}/restore`, which answers the same way, and its
 * button can name its own success message, as Return to Staged Files does.
 *
 * It is delegated from `#trash-table`, which is the container HTMX replaces rather than the
 * rows inside it, so the binding survives every swap. A per-button listener goes the moment
 * the first restore refreshes the table.
 */

import {requestJson} from "app/json-request";
import {countText} from "app/count-formatter";
import {format as formatBytes} from "app/byte-formatter";
import {joinedList} from "app/list-words";
import {escapeHtml, extractErrorMessage, isolate, isolatePath} from "app/core";
import {confirmDialog} from "app/confirm";
import {confirmLines} from "app/confirm-lines";
import {registerPageInit} from "app/page-init";
import {toast} from "app/toast";
import {followJob, followRestoreJob, restoreJobId} from "app/restore-job";
import {getCombobox, initComboboxAuto} from "app/combobox";
import {setCallout} from "app/callout";

const COLUMNS_STORAGE_KEY = "trash-visible-columns-v2";
const wiredColumnMenus = new WeakSet();

/**
 * Restores the browser's column choices after the ledger is rendered or swapped.
 * @param {HTMLElement} table
 */
export function restoreTrashColumns(table) {
    initComboboxAuto();
    const combo = getCombobox("trash-columns");
    if (!combo) {
        return;
    }
    if (!wiredColumnMenus.has(combo)) {
        wiredColumnMenus.add(combo);
        combo.subscribe(() => {
            applyTrashColumns(table);
            try {
                localStorage.setItem(COLUMNS_STORAGE_KEY, JSON.stringify(combo.getValue()));
            } catch {
                // Unavailable storage keeps the choice for this page visit.
            }
        });
    }
    try {
        const stored = JSON.parse(localStorage.getItem(COLUMNS_STORAGE_KEY) || "null");
        if (Array.isArray(stored)) {
            const allowed = combo.getOptions().map((option) => option.value);
            combo.setValue(stored.filter((column) => allowed.includes(column)), true);
        }
    } catch {
        // Unavailable storage keeps the rendered defaults.
    }
    applyTrashColumns(table);
}

/**
 * Applies the column menu's current selection to headers and cells.
 * @param {HTMLElement} table
 */
export function applyTrashColumns(table) {
    const selected = getCombobox("trash-columns")?.getValue();
    if (!Array.isArray(selected)) {
        return;
    }
    table.querySelectorAll("[data-trash-column]").forEach((cell) => {
        if (cell instanceof HTMLElement) {
            cell.hidden = !selected.includes(cell.dataset.trashColumn || "");
        }
    });
    table.querySelector("table")?.classList.toggle("data-table--stack-select", selected.includes("checkboxes"));
    table.dispatchEvent(new Event("trash-columns-changed"));
}

/**
 * How many copies an empty left that Forget can clear.
 *
 * @param {{offline: number, unrecorded?: unknown}} payload the `empty-offline` answer
 */
export function forgettable(payload) {
    return payload.offline + (Number.isInteger(payload.unrecorded) ? Number(payload.unrecorded) : 0);
}

/**
 * The Forget dialog's message: the copies whose trash folder is not reachable, and the copies
 * missing with no record of their drive.
 *
 * @param {{offline: number, offline_folders?: unknown, unrecorded?: unknown}} payload the `empty-offline` answer
 */
export function forgetMessage(payload) {
    const parts = [];
    if (payload.offline > 0) {
        parts.push(`${countText(payload.offline, "file stays", "files stay")} in trash because ${offlineFoldersText(payload.offline_folders)}.`);
    }
    const unrecorded = Number.isInteger(payload.unrecorded) ? Number(payload.unrecorded) : 0;
    if (unrecorded > 0) {
        parts.push(`${countText(unrecorded, "file was", "files were")} not found, and no record says which drive ${unrecorded === 1 ? "it was" : "they were"} on.`);
    }
    parts.push("Reconnect the drive or share and delete again.");
    return parts.join(" ");
}

/**
 * The toast for the copies a Delete or a Forget left because their trash folder gave no answer
 * in time, or an empty string when there are none.
 *
 * @param {unknown} silent the `silent` count of the answer
 * @param {boolean} forgetting whether the answer is Forget's
 */
export function silentMessage(silent, forgetting) {
    const count = Number.isInteger(silent) ? Number(silent) : 0;
    if (count < 1) {
        return "";
    }
    const subject = forgetting ? `${countText(count, "file", "files")} kept` : countText(count, "file stays", "files stay");
    return `${subject} in trash, because ${count === 1 ? "its trash folder" : "their trash folders"} did not answer. Try again once ${count === 1 ? "it answers" : "they answer"}.`;
}

/**
 * Whether a Find Unrecorded Trash Files listing found files to offer Record in Trash and Delete
 * for: it ended, and its sentence is not the one a run that found nothing starts with.
 *
 * @param {string} status the job's terminal status
 * @param {string} message the job's closing sentence
 * @param {string} allRecorded the sentence a run that found nothing starts with
 */
export function listingFoundFiles(status, message, allRecorded) {
    return (status === "completed" || status === "completed_with_errors")
        && allRecorded !== "" && !message.startsWith(allRecorded);
}

/**
 * The callout tone for how a Find Unrecorded Trash Files run ended.
 *
 * @param {string} status
 * @returns {"success" | "warning" | "danger"}
 */
export function findResultTone(status) {
    if (status === "completed") {
        return "success";
    }
    return status === "completed_with_errors" ? "warning" : "danger";
}

/** The restore control whose response needs feedback. */
const RESTORE_SELECTOR = "[data-trash-restore]";

/**
 * Reads the current page of the ledger again.
 *
 * After a restore the row flips to say it is restored and no longer restorable. After a
 * failure it shows what is true now, because every refusal means the row on screen describes
 * a state that has moved on.
 *
 * @param {HTMLElement} table
 */
/**
 * Names the trash folders an empty left alone because they did not answer, for the toast.
 *
 * @param {unknown} folders the `offline_folders` list of the empty answer
 */
export function offlineFoldersText(folders) {
    const list = Array.isArray(folders) ? folders.filter((f) => typeof f === "string" && f !== "") : [];
    if (list.length === 0) {
        return "its trash folder is not reachable";
    }
    if (list.length === 1) {
        return `the trash folder ${isolatePath(list[0])} is not reachable`;
    }
    return `the trash folders ${joinedList(list.map(isolatePath))} are not reachable`;
}

function refreshTable(table) {
    const page = table.querySelector("#trash-pagination")?.getAttribute("data-page") || "1";
    void window.htmx?.ajax("GET", "/settings/trash/table?page=" + page, {
        source: table,
        target: table,
        swap: "innerHTML",
    });
}

/** Updates the ledger sort and fetches its first page. */
export function sortTrashTable(table, filters, column) {
    const sort = filters.querySelector('input[name="sort"]');
    const direction = filters.querySelector('input[name="direction"]');
    if (!(sort instanceof HTMLInputElement) || !(direction instanceof HTMLInputElement)) {
        return;
    }
    direction.value = sort.value === column && direction.value === "asc" ? "desc" : "asc";
    sort.value = column;
    window.htmx?.trigger(table, "refresh");
}

/**
 * Turns a restore response into words.
 *
 * @param {*} event htmx:afterRequest
 * @returns {string} the message shown, for the tests to assert on
 */
export function restoreMessage(event) {
    if (event?.detail?.successful && restoreJobId(event) !== "") {
        return "Restore queued.";
    }

    const xhr = event?.detail?.xhr;
    if (xhr) {
        try {
            return extractErrorMessage(JSON.parse(xhr.responseText), "Restore failed.");
        } catch {
            // The body is not JSON, which is a proxy error page or a connection cut
            // mid-response. The generic message is the honest one.
        }
    }
    return "Restore failed.";
}

/**
 * @param {HTMLElement} table
 * @returns {(event: *) => void}
 */
function onAfterRequest(table) {
    return function (event) {
        // The table issues its own requests, the refresh below among them, and they bubble
        // through here as well. Only a restore button's request is this module's business.
        const source = event?.target;
        const button = source instanceof Element ? source.closest(RESTORE_SELECTOR) : null;
        if (!(button instanceof HTMLElement)) {
            return;
        }

        const message = restoreMessage(event);
        const jobId = event?.detail?.successful ? restoreJobId(event) : "";
        if (jobId === "") {
            toast.error(message);
            refreshTable(table);
            return;
        }
        toast.info(message);
        followRestoreJob(jobId, (end) => {
            if (end.success) {
                toast.success(button.dataset.trashRestoreDone || end.message, {placement: "stack"});
            } else {
                toast.error(end.message, {placement: "stack"});
            }
            refreshTable(table);
        });
    };
}

export function initTrashPage() {
    const table = document.getElementById("trash-table");
    if (!(table instanceof HTMLElement)) {
        return;
    }
    table.addEventListener("htmx:afterRequest", onAfterRequest(table));
    restoreTrashColumns(table);
    table.addEventListener("htmx:afterSwap", () => restoreTrashColumns(table));

    const filters = document.getElementById("trash-filters");
    const emptyButton = document.getElementById("trash-empty");
    const emptyTotal = document.getElementById("trash-empty-total");
    if (!(filters instanceof HTMLElement) || !(emptyButton instanceof HTMLButtonElement)) {
        return;
    }
    const selectedIds = new Set();

    /**
     * Restores page checkboxes and reflects partial selection in the master checkbox.
     *
     * A selected row that comes back without a checkbox has left the trash, through a
     * restore or another tab's delete, so it leaves the selection too.
     */
    function syncSelection() {
        for (const row of table.querySelectorAll("[data-trash-row]")) {
            if (row instanceof HTMLElement && row.querySelector("[data-trash-select]") === null) {
                selectedIds.delete(String(row.dataset.trashRow));
            }
        }
        const boxes = Array.from(table.querySelectorAll("[data-trash-select]"));
        for (const box of boxes) {
            box.checked = selectedIds.has(String(box.dataset.trashSelect));
        }
        const master = table.querySelector("[data-trash-select-all]");
        if (master instanceof HTMLInputElement) {
            const checked = boxes.filter((box) => box.checked).length;
            master.checked = boxes.length > 0 && checked === boxes.length;
            master.indeterminate = checked > 0 && checked < boxes.length;
            master.disabled = boxes.length === 0;
        }
        const summary = document.getElementById("trash-selection-count");
        if (summary) {
            summary.hidden = selectedIds.size === 0;
            summary.textContent = `${countText(selectedIds.size, "file", "files")} selected`;
        }
    }

    table.addEventListener("change", (event) => {
        const target = event.target;
        if (!(target instanceof HTMLInputElement)) {
            return;
        }
        const boxes = target.hasAttribute("data-trash-select-all")
            ? Array.from(table.querySelectorAll("[data-trash-select]")) : [target];
        for (const box of boxes) {
            const id = String(box.dataset.trashSelect || "");
            if (!id) {
                continue;
            }
            if (!target.checked) {
                selectedIds.delete(id);
            } else if (selectedIds.size < 250) {
                selectedIds.add(id);
            } else {
                toast.info("Select up to 250 files at a time.");
                break;
            }
        }
        syncSelection();
        scheduleCount(0);
    });
    table.addEventListener("click", (event) => {
        if (event.target instanceof Element && event.target.closest("[data-trash-select], [data-trash-select-all]")) {
            event.stopPropagation();
        }
    });
    table.addEventListener("trash-columns-changed", () => {
        if (table.querySelector('[data-trash-column="checkboxes"]')?.hasAttribute("hidden")) {
            selectedIds.clear();
        }
        syncSelection();
        scheduleCount(0);
    });
    table.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target.closest("[data-trash-delete]") : null;
        if (target instanceof HTMLElement) {
            void deleteRow(String(target.dataset.trashDelete || ""), String(target.dataset.trashDeleteName || ""));
        }
    });
    table.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target.closest("[data-trash-sort]") : null;
        if (target instanceof HTMLElement) {
            selectedIds.clear();
            syncSelection();
            sortTrashTable(table, filters, String(target.dataset.trashSort || ""));
            scheduleCount(0);
        }
    });
    let count = 0;
    let bytes = 0;
    let countRevision = 0;
    let countTimer = 0;
    let countLoading = true;
    let deleting = false;

    /** @returns {{q: string, state: string, source: string, task: string, selected_ids?: string}} */
    function values() {
        const value = (name) => {
            const input = filters.querySelector(`[name="${name}"]`);
            if (input instanceof HTMLInputElement) {
                return String(input.value || "");
            }
            const combo = document.getElementById(`trash-filter-${name}`);
            try {
                return String(JSON.parse(combo?.getAttribute("data-combo") || "{}").value || "");
            } catch {
                return "";
            }
        };
        const params = {q: value("q"), state: value("state"), source: value("source"), task: value("task")};
        if (selectedIds.size > 0) {
            params.selected_ids = JSON.stringify([...selectedIds]);
        }
        return params;
    }

    function updateButton() {
        const {q, state, source, task} = values();
        const label = selectedIds.size > 0 ? "Delete Selected" : (q.trim() || state || source || task ? "Delete Matches" : "Empty Trash");
        emptyButton.textContent = label;
        emptyButton.disabled = state === "removed" || count === 0 || deleting;
        if (countLoading && state !== "removed") {
            emptyButton.dataset.tooltip = "Counting matching files";
        } else {
            emptyButton.dataset.tooltip = state === "removed" || count === 0 ? "No matching files remain in the trash" : "";
        }
        if (emptyTotal) {
            emptyTotal.hidden = state === "removed";
            emptyTotal.textContent = countLoading ? "Counting…" : `${countText(count, "file", "files")}, ${formatBytes(bytes)}`;
            emptyTotal.dataset.tooltip = countLoading || count === 0 ? ""
                : "The count includes copies that may be skipped. Size excludes backups without recorded sizes.";
        }
    }

    /** @param {number} delay */
    function scheduleCount(delay) {
        countRevision++;
        window.clearTimeout(countTimer);
        count = 0;
        bytes = 0;
        countLoading = true;
        updateButton();
        const selected = values();
        if (selected.state === "removed") {
            countLoading = false;
            updateButton();
            return;
        }
        const revision = countRevision;
        countTimer = window.setTimeout(() => {
            void readCount(selected, revision);
        }, delay);
    }

    /** @param {{q: string, state: string, source: string, task: string, selected_ids?: string}} selected @param {number} revision */
    async function readCount(selected, revision) {
        const response = await requestJson(`/settings/trash/empty-count?${new URLSearchParams(selected)}`);
        const payload = response.data;
        if (revision !== countRevision || JSON.stringify(values()) !== JSON.stringify(selected)) {
            return;
        }
        count = response.ok && Number.isInteger(payload?.count) ? payload.count : 0;
        bytes = response.ok && Number.isInteger(payload?.bytes) ? payload.bytes : 0;
        countLoading = false;
        updateButton();
    }

    /** Clears selection only when the matching set changes. */
    function filterChanged(event) {
        const target = event.target;
        if (!(target instanceof HTMLInputElement) || !["q", "state", "source", "task"].includes(target.name)) {
            return;
        }
        selectedIds.clear();
        syncSelection();
        scheduleCount(event.type === "input" ? 400 : 0);
    }
    filters.addEventListener("input", filterChanged);
    filters.addEventListener("change", filterChanged);
    table.addEventListener("htmx:afterSwap", () => scheduleCount(0));
    scheduleCount(0);

    emptyButton.addEventListener("click", () => {
        void emptyTrash();
    });

    initFindUnrecorded(table, () => scheduleCount(0));

    async function emptyTrash() {
        const selected = values();
        const params = new URLSearchParams(selected);
        const countResponse = await requestJson(`/settings/trash/empty-count?${params}`);
        const countPayload = countResponse.data;
        if (!countResponse.ok || !countPayload || !Number.isInteger(countPayload.count)) {
            toast.error(extractErrorMessage(countPayload, "The files in the trash could not be counted."));
            return;
        }
        if (JSON.stringify(values()) !== JSON.stringify(selected)) {
            toast.info("Filters changed. Review the matching files and try again.");
            return;
        }
        const count = countPayload.count;
        if (count === 0) {
            toast.info("No matching files remain in the trash.");
            refreshTable(table);
            scheduleCount(0);
            return;
        }

        const filtered = Boolean(selected.q.trim() || selected.state || selected.source || selected.task);
        const label = selected.selected_ids ? "Delete Selected" : (filtered ? "Delete Matches" : "Empty Trash");
        const confirmed = await confirmDialog({
            title: label,
            message: `This permanently deletes ${countText(count, "file", "files")} from the trash, ${formatBytes(countPayload.bytes)} in all, not counting kept copies whose size was never recorded. A file that is already gone from the disk is marked as gone.`,
            listLabel: "What goes:",
            list: confirmLines("emptyTrash"),
            variant: "danger",
            okVariant: "danger",
            okLabel: label,
        });
        if (!confirmed) {
            return;
        }
        if (JSON.stringify(values()) !== JSON.stringify(selected)) {
            toast.info("Filters changed. Review the matching files and try again.");
            return;
        }

        await postEmpty(selected);
    }

    /**
     * Deletes one row's copy, through what Empty runs on a selection of one. The filters do not
     * apply, because the row is named.
     *
     * @param {string} key
     * @param {string} name
     */
    async function deleteRow(key, name) {
        if (key === "" || deleting) {
            return;
        }
        const confirmed = await confirmDialog({
            title: "Delete This Copy",
            message: `This permanently deletes ${isolate(name)} from the trash. It cannot be restored afterwards.`,
            variant: "danger",
            okVariant: "danger",
            okLabel: "Delete",
        });
        if (confirmed) {
            await postEmpty({q: "", state: "", source: "", task: "", selected_ids: JSON.stringify([key])});
        }
    }

    /**
     * Queues Empty Trash and follows its job. The delete runs in a task worker, because a copy on
     * a share that went silent holds the call that opens it until the mount gives up. A job that
     * ends with copies left asks which stayed because their folder is not reachable, and offers
     * to forget those.
     *
     * @param {{q: string, state: string, source: string, task: string, selected_ids?: string}} selected
     */
    async function postEmpty(selected) {
        deleting = true;
        updateButton();
        const response = await requestJson("/settings/trash/empty", {form: selected});
        const jobId = response.ok && Number.isInteger(response.data?.job_id) ? String(response.data.job_id) : "";
        if (jobId === "" || jobId === "0") {
            toast.error(extractErrorMessage(response.data, "The trash could not be emptied."));
            deleting = false;
            refreshTable(table);
            scheduleCount(0);
            return;
        }
        selectedIds.clear();
        syncSelection();
        toast.info("Deleting from the trash.");
        followJob(jobId, ({status, message}) => {
            deleting = false;
            refreshTable(table);
            scheduleCount(0);
            if (status === "completed") {
                toast.success(message || "The trash is empty.", {placement: "stack"});
                return;
            }
            if (status !== "completed_with_errors") {
                toast.error(message || "The trash could not be emptied.", {placement: "stack"});
                return;
            }
            toast.warning(message || "Some files stay in the trash.", {placement: "stack"});
            void offerForgetIfOffline(selected);
        });
    }

    /**
     * Asks which of the selection stayed because their trash folder is not reachable, or
     * because they are missing with no record of their drive, and offers to forget them when
     * any did.
     *
     * @param {{q: string, state: string, source: string, task: string, selected_ids?: string}} selected
     */
    async function offerForgetIfOffline(selected) {
        const response = await requestJson(`/settings/trash/empty-offline?${new URLSearchParams(selected)}`);
        const payload = response.data;
        if (response.ok && payload && silentMessage(payload.silent, false) !== "") {
            toast.info(silentMessage(payload.silent, false), {placement: "stack"});
        }
        if (response.ok && payload && Number.isInteger(payload.offline) && forgettable(payload) > 0) {
            await offerForget(selected, payload);
        }
    }

    /**
     * Says which copies an empty left because their trash folder is not reachable, or because
     * they are missing with no record of their drive, and offers to forget them for a drive
     * that is gone for good. Forgetting deletes nothing on any disk.
     *
     * @param {{q: string, state: string, source: string, task: string, selected_ids?: string}} selected
     * @param {{offline: number, offline_folders?: unknown, unrecorded?: unknown}} payload
     */
    async function offerForget(selected, payload) {
        const confirmed = await confirmDialog({
            title: payload.offline > 0 ? "Trash Folder Not Reachable" : "Trash Files Not Found",
            message: forgetMessage(payload),
            detail: "If the drive is gone for good, forget these files instead. They count as gone from the trash, so this page can no longer restore or delete them. Nothing on any disk is deleted, and a copy still on that drive stays there.",
            variant: "danger",
            okVariant: "danger",
            okLabel: "Forget Files",
            cancelLabel: "Keep Files",
        });
        if (!confirmed) {
            return;
        }
        const response = await requestJson("/settings/trash/forget", {form: selected});
        const result = response.data;
        if (!response.ok || !result || !Number.isInteger(result.forgotten)) {
            toast.error(extractErrorMessage(result, "The files could not be forgotten."));
        } else {
            if (result.forgotten > 0) {
                toast.success(`${countText(result.forgotten, "file", "files")} forgotten.`);
            }
            if (result.reachable > 0) {
                toast.info(`${countText(result.reachable, "file", "files")} kept, because the trash folder answers now. Use Delete instead.`);
            }
            if (silentMessage(result.silent, true) !== "") {
                toast.info(silentMessage(result.silent, true));
            }
        }
        refreshTable(table);
        scheduleCount(0);
    }
}

/**
 * Find Unrecorded Files: queues Find Unrecorded Trash Files to list, says what the listing
 * found, and offers Record in Trash and Delete for what it found. Each runs as a job the line
 * follows, because a trash folder on a share that went silent holds the call that lists it.
 *
 * @param {HTMLElement} table
 * @param {() => void} recount reads the Empty Trash count again
 */
function initFindUnrecorded(table, recount) {
    const button = document.getElementById("trash-find-unrecorded");
    const status = document.getElementById("trash-find-status");
    if (!(button instanceof HTMLButtonElement) || !(status instanceof HTMLElement)) {
        return;
    }
    const allRecorded = String(button.dataset.allRecorded || "");
    const working = {
        list: "Looking through the trash folders for files no record names.",
        record: "Recording the files no record names.",
        delete: "Deleting the files no record names.",
    };

    /** @param {boolean} busy */
    function setBusy(busy) {
        button.disabled = busy;
        status.querySelectorAll("button").forEach((control) => {
            control.disabled = busy;
        });
    }

    /** @param {"list" | "record" | "delete"} choice */
    async function run(choice) {
        setBusy(true);
        setCallout(status, working[choice], {busy: true});
        const response = await requestJson("/settings/trash/find-unrecorded", {form: {found_files: choice}});
        const jobId = response.ok && Number.isInteger(response.data?.job_id) ? String(response.data.job_id) : "";
        if (jobId === "" || jobId === "0") {
            setCallout(status, extractErrorMessage(response.data, "Find Unrecorded Trash Files could not be queued."), {tone: "danger", icon: "error-alert"});
            setBusy(false);
            return;
        }
        followJob(jobId, ({status: end, message}) => {
            setBusy(false);
            const text = message || (end === "completed" ? "Find Unrecorded Trash Files ended." : "Find Unrecorded Trash Files did not finish.");
            const tone = findResultTone(end);
            if (choice === "list" && listingFoundFiles(end, text, allRecorded)) {
                setCallout(status, `<div class="callout-body">${escapeHtml(text)}</div>`
                    + '<button type="button" class="btn btn--sm" data-find-unrecorded="record">Record in Trash</button>'
                    + '<button type="button" class="btn btn--sm btn--danger" data-find-unrecorded="delete">Delete</button>',
                {tone: "info", icon: "status-info", markup: true, bodyTag: ""});
                return;
            }
            setCallout(status, text, {tone, icon: tone === "success" ? "status-success" : "error-alert"});
            if (choice !== "list") {
                refreshTable(table);
                recount();
            }
        });
    }

    button.addEventListener("click", () => {
        void run("list");
    });
    status.addEventListener("click", (event) => {
        const control = event.target instanceof Element ? event.target.closest("[data-find-unrecorded]") : null;
        if (!(control instanceof HTMLButtonElement)) {
            return;
        }
        if (control.dataset.findUnrecorded === "record") {
            void run("record");
            return;
        }
        void confirmDialog({
            title: "Delete Unrecorded Files",
            message: "This permanently deletes the files in the trash that no record names. They cannot be restored afterwards.",
            variant: "danger",
            okVariant: "danger",
            okLabel: "Delete",
        }).then((confirmed) => {
            if (confirmed) {
                void run("delete");
            }
        });
    });
}

registerPageInit("trash", initTrashPage);
