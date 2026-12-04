import {requestJson} from "app/json-request";
import {registerActions} from "app/actions";
import {dom, taskKey} from "app/dom";
import {setInlineStatus} from "app/inline-status";
import {isMercureLive, onMercureOpen} from "app/mercure-stream";
import {registerPageInit} from "app/page-init";


const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);
const FALLBACK_INTERVAL_MS = 5000;
/** @type {Map<string, boolean>} */
const terminalJobs = new Map();
let activeJobId = "";
let fallbackTimer = 0;
let listenersInstalled = false;

/** Returns the inline status of whichever page holds the Measure Now button. */
function measureStatus() {
    return dom.statusMeasureStatus() || dom.trashMeasureStatus();
}

/** Locks measurement buttons until the queued task finishes.
 * @param {boolean} busy
 */
function setBusy(busy) {
    document.querySelectorAll('[hx-post="/settings/task-config/measure-folder-sizes"]').forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = busy;
            button.setAttribute("aria-busy", String(busy));
        }
    });
}

/** Refreshes storage, health and the topbar badge from their shared report. */
function refreshStorage() {
    document.body.dispatchEvent(new Event("storage-measured", {bubbles: true}));
}

/** Settles the active measurement without requiring a page reload.
 * @param {boolean} success
 */
function finishMeasurement(success) {
    activeJobId = "";
    window.clearInterval(fallbackTimer);
    fallbackTimer = 0;
    setBusy(false);
    setInlineStatus(measureStatus(), success
        ? "Directory sizes updated."
        : "Directory measurement failed; use Measure Now to retry.", {tone: success ? "success" : "error"});
}

/** Accepts task completion from push events or the fallback job query.
 * @param {{task_key?: string, status?: string, task_job_id?: string|number, job_id?: string|number}|null|undefined} payload
 */
function acceptTask(payload) {
    const measuring = [taskKey("measureFolderSizes"), taskKey("fileCleanup")];
    if (!payload || !measuring.includes(String(payload.task_key || "")) || !TERMINAL_STATUSES.has(String(payload.status || ""))) {
        return;
    }
    const jobId = String(payload.task_job_id || payload.job_id || "");
    const success = payload.status === "completed";
    if (jobId === activeJobId && activeJobId !== "") {
        finishMeasurement(success);
    }
    if (terminalJobs.has(jobId)) {
        return;
    }
    terminalJobs.set(jobId, success);
    if (terminalJobs.size > 50) {
        const oldest = terminalJobs.keys().next().value;
        if (oldest !== undefined) {
            terminalJobs.delete(oldest);
        }
    }
    if (success || payload.status === "completed_with_errors") {
        refreshStorage();
    }
}

/** Reads one known job when push is unavailable or a launch response arrives late. */
async function reconcileMeasurement() {
    const jobId = activeJobId;
    if (jobId === "") {
        return;
    }
    const response = await requestJson("/ui/tasks/" + encodeURIComponent(jobId), {cache: "no-store"});
    try {
        if (activeJobId !== jobId) {
            return;
        }
        if (response.status === 404) {
            finishMeasurement(false);
            return;
        }
        if (!response.ok) {
            return;
        }
        const payload = response.data;
        if (activeJobId === jobId) {
            const job = payload?.data?.job;
            acceptTask({task_key: job?.taskKey, status: job?.status, task_job_id: jobId});
        }
    } catch {
        // A later degraded tick retries the same job.
    }
}

/** Tracks a measurement started by Measure Now or manual trash deletion.
 * @param {string|number|undefined} jobId
 */
export function watchDirectoryMeasurement(jobId) {
    const id = String(jobId || "");
    if (!/^\d+$/.test(id) || id === "0" || activeJobId === id) {
        return;
    }
    activeJobId = id;
    if (terminalJobs.has(id)) {
        finishMeasurement(terminalJobs.get(id) === true);
        return;
    }
    setBusy(true);
    setInlineStatus(measureStatus(), "Measuring directory sizes.", {busy: true});
    window.clearInterval(fallbackTimer);
    fallbackTimer = window.setInterval(() => {
        if (!isMercureLive()) {
            void reconcileMeasurement();
        }
    }, FALLBACK_INTERVAL_MS);
    void reconcileMeasurement();
}

/** Installs one listener shared by the Status and Trash pages. */
export function initStorageMeasurement() {
    if (listenersInstalled) {
        return;
    }
    listenersInstalled = true;
    window.addEventListener("task-progress-event", (event) => {
        let payload = /** @type {CustomEvent} */ (event).detail;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        acceptTask(payload);
    });
    onMercureOpen(() => {
        void reconcileMeasurement();
    });
    document.body.addEventListener("htmx:afterSettle", () => {
        if (activeJobId !== "") {
            setBusy(true);
        }
    });
}

registerActions({
    "storage.watch-measurement": (element) => watchDirectoryMeasurement(element.dataset.jobId),
});
registerPageInit("status", initStorageMeasurement);
registerPageInit("trash", initStorageMeasurement);
