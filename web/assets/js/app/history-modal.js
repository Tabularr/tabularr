import {registerActions} from "app/actions";
import {extractErrorMessage, liveUpdateLog} from "app/core";
import {emptyStateHtml, loadingStateHtml} from "app/empty-state";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {hiddenSentence, offReason, paintHiddenLine} from "app/hidden-line";
import {followRestoreJob, restoreJobId} from "app/restore-job";
import {toast} from "app/toast";

/**
 * The file, folder, and title history modal: opening it on a file's versions, a folder's growth
 * chart, or a title's history, showing a folder's chart or its events, reading the timeline again after a restore, and closing it.
 *
 * The context menu and the media page open it, and the timeline's controls act through the
 * `history.*` actions registered here.
 */

/**
 * The open modal's place on the Escape stack, which closes it and returns focus to the
 * control that opened it.
 * @type {import("app/escape-layers").EscapeLayer|null}
 */
let escapeLayer = null;

/**
 * @param {"file"|"folder"|"title"} mode
 * @param {Record<string, unknown>|null} [params]
 */
function openHistoryModal(mode, params) {
    const modal = document.getElementById("history-modal");
    const body = document.getElementById("history-modal-body");
    const title = document.getElementById("history-modal-title");
    const subtitle = document.getElementById("history-modal-subtitle");
    if (!modal || !body || !title) {
        return;
    }
    if (modal.dataset.showsErrors !== "1") {
        modal.dataset.showsErrors = "1";
        modal.addEventListener("htmx:beforeSwap", showErrorAnswer);
    }

    let url = "";
    if (mode === "file") {
        const fileId = Number(params?.fileId || 0);
        if (!fileId) {
            return;
        }
        url = "/partials/history/file/" + fileId;
        title.textContent = "File History";
        if (subtitle) {
            subtitle.textContent = "Versions and task history";
        }
    } else if (mode === "title") {
        const titleId = Number(params?.titleId || 0);
        const path = String(params?.path || "");
        if (!titleId && !path) {
            return;
        }
        url = titleId ? "/partials/history/title/" + titleId : "/partials/history/title?path=" + encodeURIComponent(path);
        title.textContent = "Title History";
        if (subtitle) {
            subtitle.textContent = String(params?.name || "What happened to this title");
        }
    } else {
        const path = String(params?.path || "");
        if (!path) {
            return;
        }
        const granularity = String(params?.granularity || "week");
        url = "/partials/history/folder?path=" + encodeURIComponent(path) + "&granularity=" + encodeURIComponent(granularity);
        title.textContent = "Folder History";
        if (subtitle) {
            subtitle.textContent = String(params?.name || path);
        }
    }

    body.innerHTML = loadingStateHtml();
    if (modal.hidden) {
        escapeLayer = pushLayer({element: modal, dismiss: closeHistoryModal, returnFocus: focusedOpener()});
    }
    modal.hidden = false;
    modal.setAttribute("aria-hidden", "false");
    lastHistoryUrl = url;

    if (window.htmx && typeof window.htmx.ajax === "function") {
        window.htmx.ajax("GET", url, {target: "#history-modal-body", swap: "innerHTML"});
        return;
    }

    body.innerHTML = emptyStateHtml("HTMX is unavailable.", {icon: "error-alert", error: true});
}

/**
 * The URL the history modal's body was last loaded from, so an action taken inside the
 * timeline reads it again. The seed id in that URL stays valid after a restore, because the
 * server walks the whole lineage from whichever version it is handed, so the refreshed
 * timeline shows the same file with the new live version marked.
 * @type {string}
 */
let lastHistoryUrl = "";

/** The modal body's class while skipped tasks show, which the stylesheet reads. */
const SHOW_SKIPPED = "history-show-noimpact";

/** The Skipped switch. @param {HTMLElement} body @returns {Element|null} */
function skippedToggle(body) {
    return body.querySelector(`[data-action="history.toggle-rows"][data-reveal-class="${SHOW_SKIPPED}"]`);
}

/** Says how many tasks Skipped hides while it is off. @param {HTMLElement} body */
function paintHiddenTasks(body) {
    const hidden = body.classList.contains(SHOW_SKIPPED) ? 0 : body.querySelectorAll(".history-noimpact").length;
    paintHiddenLine(body.querySelector("[data-history-hidden]"), hiddenSentence(hidden, "task", "tasks", [offReason("Skipped")]));
}

/** Reads the history timeline on screen again, where there is one. */
function reloadHistoryModal() {
    const body = document.getElementById("history-modal-body");
    if (!body || lastHistoryUrl === "" || !window.htmx || typeof window.htmx.ajax !== "function") {
        return;
    }
    window.htmx.ajax("GET", lastHistoryUrl, {target: "#history-modal-body", swap: "innerHTML"});
}

/**
 * Handles the response from the timeline's per-version Restore control.
 *
 * The response names the queued Restore File Version job. When the job completes the whole timeline
 * is read again rather than patched in place. A restore changes which version is live,
 * retires another and adds an event node, which are three edits the server renders together.
 * @param {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} event
 * @param {number|string} fileId
 */
function historyHandleRestore(event, fileId) {
    const jobId = event?.detail?.successful ? restoreJobId(event) : "";
    if (jobId !== "") {
        toast.info("Restore queued.");
        followRestoreJob(jobId, (end) => {
            if (end.success) {
                toast.success("Version restored.", {placement: "stack"});
                reloadHistoryModal();
                return;
            }
            toast.error(end.message, {placement: "stack"});
            liveUpdateLog("history restore job " + jobId + " failed for media_file_id=" + String(fileId) + ": " + end.message);
        });
        return;
    }

    let message = "Restore failed.";
    const xhr = event?.detail?.xhr;
    if (xhr) {
        try {
            message = extractErrorMessage(JSON.parse(xhr.responseText), message);
        } catch { /* the body is not JSON, such as a proxy error page, so the generic message stands */
        }
    }
    toast.error(message);
    liveUpdateLog("history restore failed for media_file_id=" + String(fileId) + ": " + message);
}

/**
 * Shows one tab's panels of the folder history and hides the other's.
 *
 * @param {HTMLElement} tab
 */
function showPanel(tab) {
    tab.closest('[role="tablist"]')?.querySelectorAll('[role="tab"]').forEach((other) => {
        other.setAttribute("aria-selected", other === tab ? "true" : "false");
    });
    document.querySelectorAll("#history-modal-body [data-history-panel]").forEach((panel) => {
        /** @type {HTMLElement} */ (panel).hidden = panel.getAttribute("data-history-panel") !== tab.dataset.panel;
    });
}

/**
 * Shows the dialog's own answer to a request that failed, such as "No title holds this folder."
 * or "Path is outside any configured library.", in the place the request was to fill, because
 * HTMX leaves an error answer out and the dialog would otherwise go on saying "Loading…".
 * @param {Event} event
 */
function showErrorAnswer(event) {
    const detail = /** @type {{xhr?: XMLHttpRequest, shouldSwap?: boolean, isError?: boolean}} */ (/** @type {CustomEvent} */ (event).detail ?? {});
    const status = detail.xhr?.status ?? 0;
    if (status >= 400 && status < 600 && (detail.xhr?.responseText ?? "").trim() !== "") {
        detail.shouldSwap = true;
        detail.isError = false;
    }
}

function closeHistoryModal() {
    const modal = document.getElementById("history-modal");
    const body = document.getElementById("history-modal-body");
    const subtitle = document.getElementById("history-modal-subtitle");
    if (!modal || !body) {
        return;
    }
    body.innerHTML = "";
    if (subtitle) {
        subtitle.textContent = "";
    }
    lastHistoryUrl = "";
    escapeLayer?.release();
    escapeLayer = null;
    modal.hidden = true;
    modal.setAttribute("aria-hidden", "true");
}

registerActions({
    "history.close": () => closeHistoryModal(),
    "history.restored": (element, event) => historyHandleRestore(
        /** @type {{detail?: {successful?: boolean, xhr?: {responseText: string}}}} */ (event),
        Number(element.dataset.fileId || 0),
    ),
    // The folder history's tabs. The Events tab loads its first page itself, on its first click.
    "history.show-panel": (element) => showPanel(element),
    // The timeline's two reveal switches, each turning a class on the modal body that the
    // stylesheet reads. `aria-pressed` follows the class, so the control says which way it is.
    "history.toggle-rows": (element) => {
        const body = document.getElementById("history-modal-body");
        if (!body) {
            return;
        }
        const shown = body.classList.toggle(String(element.dataset.revealClass || ""));
        element.setAttribute("aria-pressed", shown ? "true" : "false");
        paintHiddenTasks(body);
    },
    // The modal's body keeps its switches when the timeline is read again, so a timeline
    // that lands follows them.
    "history.paint-hidden": () => {
        const body = document.getElementById("history-modal-body");
        if (body) {
            skippedToggle(body)?.setAttribute("aria-pressed", body.classList.contains(SHOW_SKIPPED) ? "true" : "false");
            paintHiddenTasks(body);
        }
    },
    "history.show-all": () => {
        const body = document.getElementById("history-modal-body");
        if (body) {
            body.classList.add(SHOW_SKIPPED);
            skippedToggle(body)?.setAttribute("aria-pressed", "true");
            paintHiddenTasks(body);
        }
    },
});

export {closeHistoryModal, historyHandleRestore, openHistoryModal};
