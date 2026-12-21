/**
 * The Watch History section on Settings → Backups: its table of saves and its two dialogs.
 *
 * A dialog's content comes from the server when it opens. Save Watch History and Restore Watch
 * History are tasks, followed by their job. The Restore dialog starts a dry run as it opens, and
 * Restore stays off until a dry run of the options as they stand has ended. Its account boxes are
 * held while a dry run runs, because its answer brings the boxes as that run had them.
 *
 * Edit Options on a dry run of Restore Watch History opens the Restore dialog on any page, which
 * the layout gives the two dialogs' hosts, with the dry run's accounts, titles, and Clear Marks
 * Not in the Save, and the dry run that the dialog starts as it opens takes them.
 */

import {registerActions} from "app/actions";
import {requestJson} from "app/json-request";
import {parsePayload} from "app/json-payload";
import {taskKey} from "app/dom";
import {countText} from "app/count-formatter";
import {setInlineStatus} from "app/inline-status";
import {registerPageInit} from "app/page-init";
import {followJob} from "app/restore-job";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {createTokenField, getTokenField} from "app/token-field";
import {toast} from "app/toast";
import {DRY_RUN_EDIT_EVENT} from "app/dry-run-edit";

const SAVE_MODAL = "watch-history-save-modal";
const RESTORE_MODAL = "watch-history-restore-modal";
const TITLE_FIELD = "watch-history-title-field";
const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);

/** The dry run the open Restore dialog waits for, and whether its options changed since. */
let dryRun = {jobId: "", stale: false};

/**
 * The choices of the dry run that Edit Options opens the Restore dialog on, which the dialog takes
 * once it is drawn, or null for a dialog opened from its table.
 *
 * @type {{accounts: string[], titles: string[], clear: boolean}|null}
 */
let pendingEdit = null;

/** Whether the page listens for coming back into view, which it does once however often it opens. */
let watchingReturn = false;

/** @param {string} id @returns {HTMLElement|null} */
function modalContent(id) {
    return document.querySelector("#" + id + " .modal-content");
}

/** @returns {HTMLElement|null} the open Restore dialog's body */
function restoreBody() {
    return document.querySelector("#" + RESTORE_MODAL + " [data-watch-restore]");
}

/**
 * Opens a dialog and loads its content.
 * @param {string} id @param {string} url
 */
function openDialog(id, url) {
    const modal = document.getElementById(id);
    const content = modalContent(id);
    if (!modal || !content || !window.htmx) {
        return;
    }
    content.replaceChildren();
    // The dialogs open on any page through Edit Options, so a backdrop is wired as it first opens.
    if (!("watchWired" in modal.dataset)) {
        modal.dataset.watchWired = "";
        wireModalBackdropClose(modal, closeDialogs);
    }
    openModal(modal);
    window.htmx.ajax("GET", url, {target: content, swap: "innerHTML"});
}

/** Closes both dialogs. A dry run that still runs ends by itself and changes nothing. */
function closeDialogs() {
    dryRun = {jobId: "", stale: false};
    pendingEdit = null;
    [SAVE_MODAL, RESTORE_MODAL].forEach((id) => {
        const modal = document.getElementById(id);
        if (modal && !modal.hidden) {
            closeModal(modal);
        }
    });
}

function refreshTable() {
    document.getElementById("watch-history-table")?.dispatchEvent(new Event("refresh"));
}

/**
 * Says something in an open dialog.
 * @param {HTMLElement|null} dialog @param {string} message
 * @param {import("app/inline-status").StatusContentOptions} [options]
 */
function say(dialog, message, options = {}) {
    setInlineStatus(dialog?.querySelector("[data-watch-status]") ?? null, message, options);
}

/**
 * Whether an account box can be chosen: one that is on, or one only a running dry run holds.
 * @param {HTMLInputElement} box
 */
function isOpen(box) {
    return !box.disabled || "watchHeld" in box.dataset;
}

/**
 * The ids of the checked accounts, or none when every account that can be chosen is checked.
 * @param {HTMLElement|null} dialog
 * @returns {{ids: string[], none: boolean}}
 */
function chosenAccounts(dialog) {
    const boxes = /** @type {HTMLInputElement[]} */ ([...(dialog?.querySelectorAll("[data-watch-account]") ?? [])]);
    const open = boxes.filter(isOpen);
    const checked = open.filter((box) => box.checked).map((box) => String(box.dataset.watchAccount));

    return {ids: checked.length === open.length ? [] : checked, none: open.length > 0 && checked.length === 0};
}

/**
 * Shows in each head box under a root whether every account of its table is checked, some, or none.
 * Only the boxes that can be chosen count, and a table where none can be chosen shows them as they are.
 * A head box stays off while a dry run holds its table.
 * @param {Element|null} root
 */
function syncAll(root) {
    root?.querySelectorAll("[data-watch-all]").forEach((element) => {
        const all = /** @type {HTMLInputElement} */ (element);
        const boxes = /** @type {HTMLInputElement[]} */ ([...(all.closest("table")?.querySelectorAll("[data-watch-account]") ?? [])]);
        const open = boxes.filter(isOpen);
        const checked = open.filter((box) => box.checked).length;
        all.disabled = open.length === 0 || boxes.some((box) => "watchHeld" in box.dataset);
        all.checked = open.length > 0 ? checked === open.length : boxes.length > 0 && boxes.every((box) => box.checked);
        all.indeterminate = checked > 0 && checked < open.length;
    });
}

/**
 * Checks or clears every account of the head box's table that can be chosen.
 * @param {HTMLElement} element
 */
function checkAll(element) {
    const all = /** @type {HTMLInputElement} */ (element);
    all.closest("table")?.querySelectorAll("[data-watch-account]").forEach((box) => {
        const account = /** @type {HTMLInputElement} */ (box);
        if (!account.disabled) {
            account.checked = all.checked;
        }
    });
    syncAll(all.closest("table"));
    const body = restoreBody();
    if (body?.contains(all)) {
        optionsChanged();
    }
}

/** Turns the account boxes on for Chosen Accounts, and off it where a server names no account. */
function syncAccounts() {
    const content = modalContent(SAVE_MODAL);
    const chosen = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-chosen"));
    const every = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-every"));
    const boxes = /** @type {NodeListOf<HTMLInputElement>|undefined} */ (content?.querySelectorAll("[data-watch-account]"));
    if (!chosen || !every || !boxes) {
        return;
    }
    chosen.disabled = boxes.length === 0;
    if (boxes.length === 0) {
        every.checked = true;
    }
    boxes.forEach((box) => {
        box.disabled = !chosen.checked;
        box.checked = chosen.checked ? box.checked : true;
    });
    syncAll(content);
}

/**
 * Follows a run to its end and reports it.
 * @param {string} jobId @param {string} failed what to say when the run gives no reason
 */
function reportJob(jobId, failed) {
    followJob(jobId, ({status, message}) => {
        refreshTable();
        if (status === "completed") {
            toast.success(message, {placement: "stack"});
        } else if (status === "canceled") {
            toast.info("The run was canceled.", {placement: "stack"});
        } else {
            toast.error(message || failed, {placement: "stack"});
        }
    });
}

/** @param {HTMLElement} button */
async function save(button) {
    const content = modalContent(SAVE_MODAL);
    const server = /** @type {HTMLInputElement|null} */ (document.querySelector("#watch-history-server input[name=connection]"));
    const keep = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-keep"));
    const chosen = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-chosen"));
    const accounts = chosen?.checked ? chosenAccounts(content) : {ids: [], none: false};
    if (accounts.none) {
        say(content, "Choose an account.", {tone: "error"});
        return;
    }
    /** @type {HTMLButtonElement} */ (button).disabled = true;
    const response = await requestJson("/ui/settings/watch-history/save", {json: {
        connection: Number(server?.value ?? 0),
        account_ids: accounts.ids,
        keep: Number(keep?.value ?? 0),
    }});
    /** @type {HTMLButtonElement} */ (button).disabled = false;
    if (!response.ok) {
        say(content, response.message, {tone: "error"});
        return;
    }
    closeDialogs();
    toast.info("Save Watch History is queued.");
    reportJob(String(response.data?.data?.job_id ?? ""), "Save Watch History failed.");
}

/** Sets the two buttons of the Restore dialog as its dry run stands. */
function syncButtons() {
    const modal = modalContent(RESTORE_MODAL);
    const body = restoreBody();
    const commit = /** @type {HTMLButtonElement|null} */ (modal?.querySelector("[data-watch-commit]") ?? null);
    const again = /** @type {HTMLButtonElement|null} */ (modal?.querySelector("[data-watch-dry-run]") ?? null);
    if (!body || !commit || !again) {
        return;
    }
    const preview = /** @type {HTMLElement|null} */ (body.querySelector("[data-watch-preview]"));
    const changes = Number(preview?.dataset.watchChanges ?? 0);
    const current = preview !== null && !dryRun.stale && dryRun.jobId === "";
    commit.disabled = !current || changes === 0 || !("watchAllowed" in body.dataset);
    commit.textContent = current && changes > 0 ? "Restore " + countText(changes, "Mark", "Marks") : "Restore";
    again.disabled = dryRun.jobId !== "" || !("watchConnected" in body.dataset);
}

/** @returns {{account_ids: string[], title_ids: number[], clear: boolean}|null} null when nothing is chosen */
function restoreOptions() {
    const body = restoreBody();
    const accounts = chosenAccounts(body);
    const chosen = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-chosen-titles"));
    const clear = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-clear"));
    const titles = chosen?.checked ? (getTokenField(TITLE_FIELD)?.getValues() ?? []).map(Number) : [];
    if (accounts.none) {
        say(body, "Choose an account.", {tone: "error"});
        return null;
    }
    if (chosen?.checked && titles.length === 0) {
        say(body, "Choose a title.", {tone: "error"});
        return null;
    }

    return {account_ids: accounts.ids, title_ids: titles, clear: clear?.checked === true};
}

/** @param {boolean} dry @returns {Promise<string>} the job's id, '' when it did not start */
async function startRestore(dry) {
    const body = restoreBody();
    const options = restoreOptions();
    if (!body || !options) {
        return "";
    }
    const response = await requestJson("/ui/settings/watch-history/" + encodeURIComponent(String(body.dataset.watchRestore)) + "/restore", {json: {...options, dry_run: dry}});
    if (!response.ok) {
        say(body, response.message, {tone: "error"});
        return "";
    }

    return String(response.data?.data?.job_id ?? "");
}

/**
 * Turns the account boxes of the Restore dialog off while a dry run runs, or gives them back.
 * A box the server no longer has stays off.
 * @param {HTMLElement} body @param {boolean} held
 */
function holdAccounts(body, held) {
    body.querySelectorAll("[data-watch-account]").forEach((element) => {
        const box = /** @type {HTMLInputElement} */ (element);
        if (held && !box.disabled) {
            box.disabled = true;
            box.dataset.watchHeld = "";
        } else if (!held && "watchHeld" in box.dataset) {
            box.disabled = false;
            delete box.dataset.watchHeld;
        }
    });
    syncAll(body);
}

/** Compares the save with the server and shows what a restore would do. */
async function startDryRun() {
    const body = restoreBody();
    if (!body || !("watchConnected" in body.dataset) || dryRun.jobId !== "") {
        return;
    }
    const name = String(body.dataset.watchRestore);
    dryRun = {jobId: "starting", stale: false};
    syncButtons();
    say(body, "Comparing the save with the server…", {busy: true});
    holdAccounts(body, true);
    const jobId = await startRestore(true);
    if (restoreBody() !== body) {
        return;
    }
    dryRun = {jobId, stale: jobId === "" || dryRun.stale};
    syncButtons();
    if (jobId === "") {
        holdAccounts(body, false);
        return;
    }
    followJob(jobId, ({status, message}) => {
        if (restoreBody() !== body || dryRun.jobId !== jobId) {
            return;
        }
        const failed = status === "failed" || status === "canceled";
        if (!dryRun.stale && !failed) {
            void showPreview(body, name, jobId, message);
            return;
        }
        dryRun = {jobId: "", stale: true};
        holdAccounts(body, false);
        if (failed) {
            say(body, message || "The dry run did not finish.", {tone: "error"});
        } else {
            sayStale(body);
        }
        syncButtons();
    });
}

/**
 * @param {HTMLElement} body @param {string} name @param {string} jobId @param {string} message
 * @returns {Promise<void>}
 */
async function showPreview(body, name, jobId, message) {
    const url = "/partials/settings/watch-history/" + encodeURIComponent(name) + "/preview?job=" + encodeURIComponent(jobId);
    // htmx rejects when the request is lost, times out, or is aborted. An answer it does not swap,
    // such as a 404 or a 500, leaves an earlier dry run's table, marked with that run's job, because
    // the server marks a table only with the job it was asked for.
    const answered = await Promise.resolve(window.htmx.ajax("GET", url, {target: "#watch-history-preview", swap: "innerHTML"})).then(() => true, () => false);
    if (restoreBody() !== body || dryRun.jobId !== jobId) {
        return;
    }
    holdAccounts(body, false);
    const marked = /** @type {HTMLElement|null} */ (body.querySelector("[data-watch-preview]"))?.dataset.watchPreview;
    if (!answered || (marked !== undefined && marked !== jobId)) {
        dryRun = {jobId: "", stale: true};
        syncButtons();
        say(body, "The dry run finished, but its results did not load. Press Dry Run to compare again.", {tone: "error"});
        return;
    }
    const found = marked === jobId;
    const changed = dryRun.stale;
    dryRun = {jobId: "", stale: changed || !found};
    syncButtons();
    if (changed) {
        sayStale(body);
        return;
    }
    say(body, found ? message : "Another dry run of this save replaced this one. Run it again.", {tone: found ? "" : "error"});
}

/** @param {HTMLElement|null} body */
function sayStale(body) {
    say(body, "The options changed. Dry Run compares again.");
}

/** Notes that the dialog's options are no longer those the dry run had. */
function optionsChanged() {
    syncAll(restoreBody());
    dryRun.stale = true;
    sayStale(restoreBody());
    syncButtons();
}

/** Shows the titles field for Chosen Titles, built the first time it shows. */
function titlesChanged() {
    const host = document.getElementById(TITLE_FIELD);
    const chosen = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-chosen-titles"));
    if (!host || !chosen) {
        return;
    }
    host.hidden = !chosen.checked;
    if (chosen.checked && host.childElementCount === 0) {
        createTokenField(host, {
            source: {entries: JSON.parse(String(host.dataset.watchTitles || "[]")), library: null, hideValues: true},
            freeText: false,
            label: "Titles",
            placeholder: "Type a title",
            onChange: optionsChanged,
        });
    }
    optionsChanged();
}

/** Puts the save back as the dry run showed it. */
async function restore() {
    const body = restoreBody();
    if (!body || dryRun.stale || dryRun.jobId !== "") {
        return;
    }
    dryRun.jobId = "starting";
    syncButtons();
    const jobId = await startRestore(false);
    if (restoreBody() !== body) {
        return;
    }
    if (jobId === "") {
        dryRun = {jobId: "", stale: true};
        syncButtons();
        return;
    }
    closeDialogs();
    toast.info("Restore Watch History is queued.");
    reportJob(jobId, "Restore Watch History failed.");
}

/**
 * Sets the Restore dialog to the choices of the dry run Edit Options opened it on: the accounts it
 * restored, its chosen titles, and Clear Marks Not in the Save. An account or a title the save no
 * longer has stays out.
 */
function applyPendingEdit() {
    const edit = pendingEdit;
    pendingEdit = null;
    const body = restoreBody();
    if (!edit || !body) {
        return;
    }
    if (edit.accounts.length > 0) {
        body.querySelectorAll("[data-watch-account]").forEach((element) => {
            const box = /** @type {HTMLInputElement} */ (element);
            if (!box.disabled) {
                box.checked = edit.accounts.includes(String(box.dataset.watchAccount));
            }
        });
        syncAll(body);
    }
    const chosen = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-chosen-titles"));
    if (edit.titles.length > 0 && chosen && !chosen.disabled) {
        chosen.checked = true;
        titlesChanged();
        getTokenField(TITLE_FIELD)?.setValues(edit.titles);
    }
    const clear = /** @type {HTMLInputElement|null} */ (document.getElementById("watch-history-clear"));
    if (clear) {
        clear.checked = edit.clear;
    }
}

/**
 * Edit Options on a dry run of Restore Watch History: the Restore dialog of the dry run's save
 * opens on its choices, and the dry run it starts as it opens takes them.
 *
 * @param {import("app/dry-run-edit").DialogEdit} edit
 */
function openForDryRun(edit) {
    const save = String(edit.options.save ?? "");
    if (save === "") {
        toast.error("The watch history the dry run restored is not named, so its dialog cannot open.");
        return;
    }
    const list = (/** @type {unknown} */ value) => (Array.isArray(value) ? value.map(String) : []);
    pendingEdit = {accounts: list(edit.options.accounts), titles: list(edit.options.title_ids), clear: edit.options.clear === true};
    openDialog(RESTORE_MODAL, "/partials/settings/watch-history/" + encodeURIComponent(save) + "/restore");
}

document.addEventListener(DRY_RUN_EDIT_EVENT, (event) => {
    const edit = /** @type {CustomEvent} */ (event).detail;
    if (edit?.dialog === "watch-history-restore") {
        openForDryRun(edit);
    }
});

/** @param {HTMLElement} button */
function showGroup(button) {
    const group = String(button.dataset.watchGroup);
    button.parentElement?.querySelectorAll("[data-watch-group]").forEach((other) => other.setAttribute("aria-pressed", String(other === button)));
    document.querySelectorAll("#watch-history-lines [data-watch-lines]").forEach((lines) => {
        const part = /** @type {HTMLElement} */ (lines);
        part.hidden = part.dataset.watchLines !== group;
    });
}

registerActions({
    "watch-history.open-save": () => openDialog(SAVE_MODAL, "/partials/settings/watch-history/save"),
    "watch-history.open-restore": (button) => openDialog(RESTORE_MODAL, "/partials/settings/watch-history/" + encodeURIComponent(String(button.dataset.watchSave)) + "/restore"),
    "watch-history.close": closeDialogs,
    "watch-history.sync-accounts": syncAccounts,
    "watch-history.all": checkAll,
    "watch-history.account": (element) => syncAll(element.closest("table")),
    "watch-history.sync-all": (element) => syncAll(element.closest("table")),
    "watch-history.save": (button) => void save(button),
    "watch-history.restore-opened": () => {
        dryRun = {jobId: "", stale: false};
        applyPendingEdit();
        syncButtons();
        void startDryRun();
    },
    "watch-history.changed": optionsChanged,
    "watch-history.titles": titlesChanged,
    "watch-history.dry-run": () => void startDryRun(),
    "watch-history.restore": () => void restore(),
    "watch-history.group": showGroup,
});

/** Reads the table again when a save ends that this page did not start, such as a schedule's. */
function watchSaves() {
    window.addEventListener("task-progress-event", (event) => {
        const payload = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
        if (String(payload?.task_key || "") === taskKey("watchHistorySave") && TERMINAL_STATUSES.has(String(payload?.status || ""))) {
            refreshTable();
        }
    });
    // A save that ended while live updates were down sent its end to nobody.
    document.body.addEventListener("live-updates-opened", () => refreshTable());
}

/**
 * Reads the table again when the page comes back into view, because its answer brings Save Watch
 * History in the section header with it, so a media server added or turned on in another tab
 * lights the button up without a reload.
 */
function watchReturn() {
    if (watchingReturn) {
        return;
    }
    watchingReturn = true;
    document.addEventListener("visibilitychange", () => {
        if (document.visibilityState === "visible") {
            refreshTable();
        }
    });
}

registerPageInit("backups", () => {
    watchSaves();
    watchReturn();
});
