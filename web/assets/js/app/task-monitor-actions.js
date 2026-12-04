/**
 * The delegated actions of the task monitor's two modal bodies, and the one close path both
 * of them take.
 *
 * The file body and the stage checklist share the modal shell and differ only in their
 * contents, so the partial picks its own init and both name the same close. It lives here
 * rather than in `task-monitor`, because closing also withdraws the stage monitor's topics
 * from the shared Mercure stream, which that module knows nothing about, and the two cannot
 * import each other.
 *
 * @see app/actions for the dispatcher and the attribute table.
 */

import {registerActions} from "app/actions";
import {dom} from "app/dom";
import {applySidePanelPreference, closeTaskMonitorModal, initTaskMonitor} from "app/task-monitor";
import {initTaskStageMonitor, stopTaskStageMonitor} from "app/task-stage-monitor";

let durationTimer = null;
let durationEventHandler = null;

/** The run duration uses the same units as the stage durations. */
export function formatRunDuration(seconds) {
    const whole = Math.max(0, Math.floor(seconds));
    if (whole < 60) {
        return `${whole}s`;
    }
    if (whole < 3600) {
        return `${Math.floor(whole / 60)}m ${whole % 60}s`;
    }
    return `${Math.floor(whole / 3600)}h ${String(Math.floor(whole / 60) % 60).padStart(2, "0")}m`;
}

export function stopRunDuration() {
    if (durationTimer !== null) {
        window.clearInterval(durationTimer);
        durationTimer = null;
    }
    if (durationEventHandler !== null) {
        window.removeEventListener("task-progress-event", durationEventHandler);
        durationEventHandler = null;
    }
}

export function startRunDuration() {
    stopRunDuration();
    const modal = dom.taskMonitorModal();
    const footer = dom.taskMonitorFooter();
    const value = dom.taskMonitorDuration();
    const label = dom.taskMonitorDurationLabel();
    if (!modal || !value || !label) {
        return;
    }

    const update = (status = "") => {
        if (!modal.isConnected) {
            stopRunDuration();
            return;
        }
        const progressStatus = footer?.dataset.jobStatus || dom.taskMonitorProgress()?.getAttribute("data-job-status") || "";
        const currentStatus = status || progressStatus;
        const terminal = ["completed", "completed_with_errors", "failed", "canceled"].includes(currentStatus)
            || (currentStatus === "" && modal.dataset.runOver === "1");
        if (!value.dataset.startedAt && ["running", "cancel_requested"].includes(currentStatus)) {
            value.dataset.startedAt = new Date().toISOString();
        }
        if (terminal && !value.dataset.finishedAt) {
            value.dataset.finishedAt = new Date().toISOString();
        }
        const waiting = currentStatus === "queued" || currentStatus === "starting";
        label.textContent = waiting ? "Waiting" : (terminal ? "Total time" : "Elapsed");
        modal.dataset.runOver = terminal ? "1" : "0";
        if (footer && currentStatus !== "") {
            footer.dataset.jobStatus = currentStatus;
            const state = dom.taskMonitorProgressStatus();
            if (state) {
                const nothingDone = currentStatus === "completed" && footer.dataset.nothingDone === "1";
                state.textContent = nothingDone ? "Nothing done" : currentStatus.charAt(0).toUpperCase() + currentStatus.slice(1).replace(/_/g, " ");
                state.classList.toggle("tm-status--completed", currentStatus === "completed" && !nothingDone);
                state.classList.toggle("tm-status--completed-with-errors", currentStatus === "completed_with_errors" || nothingDone);
                state.classList.toggle("tm-status--failed", currentStatus === "failed");
            }
            const cancel = dom.taskMonitorCancelBtn();
            if (cancel) {
                cancel.hidden = terminal;
                cancel.disabled = currentStatus === "cancel_requested";
                cancel.textContent = cancel.disabled ? "Cancel requested" : "Cancel Task";
            }
        }
        const start = Date.parse(waiting ? "" : (value.dataset.startedAt || ""));
        const end = value.dataset.finishedAt ? Date.parse(value.dataset.finishedAt) : Date.now();
        if (Number.isFinite(start) && Number.isFinite(end)) {
            value.textContent = formatRunDuration((end - start) / 1000);
        } else if (waiting) {
            value.textContent = "—";
        }
        if (terminal) {
            stopRunDuration();
        }
    };

    durationEventHandler = (event) => {
        let payload = event.detail;
        try {
            if (typeof payload === "string") {
                payload = JSON.parse(payload);
            }
        } catch {
            return;
        }
        if (!payload || typeof payload !== "object" || Number(payload.task_job_id) !== Number(modal.dataset.jobId)) {
            return;
        }
        const status = String(payload.status || "");
        const previousStatus = footer?.dataset.jobStatus || "";
        update(status);
        if (modal.dataset.monitorMode === "stages" && status !== "" && status !== previousStatus) {
            footer?.dispatchEvent(new CustomEvent("task-monitor-footer-refresh", {bubbles: true}));
        }
    };
    window.addEventListener("task-progress-event", durationEventHandler);
    durationTimer = window.setInterval(() => update(), 1000);
    update();
}

/**
 * Closes whichever monitor body is open.
 *
 * The stage monitor's listener cleans itself up on the next event, and its topics would
 * otherwise stay subscribed until one arrived, which on a finished job is never.
 *
 * @param {string} [reason] What closed it, for the diagnostic log.
 */
export function closeTaskMonitor(reason) {
    stopRunDuration();
    stopTaskStageMonitor();
    closeTaskMonitorModal(reason);
}

registerActions({
    "task-monitor.mount-footer": () => startRunDuration(),
    "task-monitor.close": (element) => closeTaskMonitor(String(element.dataset.reason || "button")),
    // Both bodies start themselves when they land. The modal is swapped in, never rendered
    // with a page, so the start used to be an inline `<script>` at the end of the partial.
    // That cannot work under an enforced policy: the nonce it carries is the swap request's
    // and the document's policy names the page's.
    "task-monitor.mount": (element) => {
        initTaskMonitor(
            String(element.dataset.jobId || ""),
            String(element.dataset.mercureUrl || ""),
        );
        // A batch run's stages sit in the side panel. The file monitor already subscribes
        // to the run's topics, and mercure.js forwards their progress to the window
        // event, so the stage monitor listens there without a subscription of its own.
        initTaskStageMonitor(String(element.dataset.jobId || ""), "");
    },
    "task-monitor.mount-stages": (element) => {
        applySidePanelPreference();
        initTaskStageMonitor(
            String(element.dataset.jobId || ""),
            String(element.dataset.liveUrl || ""),
        );
    },
});
