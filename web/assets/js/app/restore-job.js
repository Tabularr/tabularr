/**
 * Follows a job a button on the Trash page queued, and reports how it ended. A Restore File Version or
 * Restore Backup Copy job ends in a restore, and an Empty Trash job in its closing sentence. The New
 * Subtitles page follows Mark New Subtitles as Checked through {@link followJob} as well, and the
 * confirm dialog follows a purge it queued, so its progress shows where the person started it.
 *
 * `/ui/files/{id}/restore` answers the queued job's id, and the restore runs in a task worker
 * because a restore from a trash on another filesystem copies the whole file. The job's
 * terminal task event says how it ended. While the event stream is down, the job is read from
 * `/ui/tasks/{id}` every five seconds, as Measure Now does.
 */

import {requestJson} from "app/json-request";
import {parsePayload} from "app/json-payload";
import {isMercureLive, onMercureOpen} from "app/mercure-stream";

const TERMINAL_STATUSES = new Set(["completed", "completed_with_errors", "failed", "canceled"]);
const FALLBACK_INTERVAL_MS = 5000;

/** @typedef {{success: boolean, message: string}} RestoreEnd */
/** @typedef {{status: string, message: string}} JobEnd */

/** @type {Map<string, (end: JobEnd) => void>} */
const followed = new Map();

/** @type {Map<string, (message: string) => void>} the progress line of each followed job that asked for it */
const progressOf = new Map();
let fallbackTimer = 0;
let listenersInstalled = false;

/**
 * The job id a restore response carries, or an empty string.
 *
 * @param {*} event htmx:afterRequest
 * @returns {string}
 */
export function restoreJobId(event) {
    try {
        const id = String(JSON.parse(event?.detail?.xhr?.responseText || "null")?.data?.job_id ?? "");
        return /^[1-9]\d*$/.test(id) ? id : "";
    } catch {
        return "";
    }
}

/**
 * Settles a followed job from a task event or a job read.
 *
 * @param {string} jobId
 * @param {string} status
 * @param {string} message
 */
function settle(jobId, status, message) {
    const done = followed.get(jobId);
    if (done === undefined) {
        return;
    }
    if (!TERMINAL_STATUSES.has(status)) {
        if (status === "running" && message !== "") {
            progressOf.get(jobId)?.(message);
        }
        return;
    }
    followed.delete(jobId);
    progressOf.delete(jobId);
    if (followed.size === 0) {
        window.clearInterval(fallbackTimer);
        fallbackTimer = 0;
    }
    done({status, message});
}

/** Reads every followed job once, for a stream that is down or has just reopened. */
async function reconcile() {
    for (const jobId of [...followed.keys()]) {
        const response = await requestJson("/ui/tasks/" + encodeURIComponent(jobId), {cache: "no-store"});
        if (response.status === 404) {
            settle(jobId, "failed", "The job is gone.");
            continue;
        }
        const job = response.ok ? response.data?.data?.job : null;
        if (job) {
            settle(jobId, String(job.status || ""), String(job.errorMessage || job.latestLogLine || ""));
        }
    }
}

function installListeners() {
    if (listenersInstalled) {
        return;
    }
    listenersInstalled = true;
    window.addEventListener("task-progress-event", (event) => {
        const payload = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
        if (payload === null) {
            return;
        }
        settle(String(payload.task_job_id || payload.job_id || ""), String(payload.status || ""), String(payload.message || ""));
    });
    onMercureOpen(() => {
        void reconcile();
    });
}

/**
 * Calls `done` once the job ends, with whether the file is back and the words to show.
 *
 * @param {string} jobId
 * @param {(end: RestoreEnd) => void} done
 */
export function followRestoreJob(jobId, done) {
    followJob(jobId, ({status, message}) => {
        const success = status === "completed";
        done({success, message: success ? "File restored." : (message || "Restore failed.")});
    });
}

/**
 * Calls `done` once the job ends, with its terminal status and closing sentence, and `progress`
 * with each progress line the job reports while it runs.
 *
 * @param {string} jobId
 * @param {(end: JobEnd) => void} done
 * @param {(message: string) => void} [progress]
 */
export function followJob(jobId, done, progress) {
    installListeners();
    followed.set(jobId, done);
    if (progress) {
        progressOf.set(jobId, progress);
    }
    if (fallbackTimer === 0) {
        fallbackTimer = window.setInterval(() => {
            if (!isMercureLive()) {
                void reconcile();
            }
        }, FALLBACK_INTERVAL_MS);
    }
    // A job that ended before this listener existed is read once now.
    void reconcile();
}

/** Forgets every followed job. The app does not call it. */
export function resetRestoreJobsForTests() {
    followed.clear();
    progressOf.clear();
    window.clearInterval(fallbackTimer);
    fallbackTimer = 0;
}

/**
 * Calls `onProgress` with the job's latest progress while it runs, from its task events, and from
 * a read of the job every five seconds while the event stream is down, as {@link followJob} does
 * for the job's end. It answers the function that stops following.
 *
 * @param {string} jobId
 * @param {(progress: {percent: number, message: string}) => void} onProgress
 * @returns {() => void}
 */
export function followJobProgress(jobId, onProgress) {
    /** @param {*} status @param {*} percent @param {*} message */
    const report = (status, percent, message) => {
        const text = String(message || "").trim();
        if (String(status || "") === "running" && text !== "") {
            onProgress({percent: Number(percent || 0), message: text});
        }
    };
    /** @param {Event} event */
    const listener = (event) => {
        const payload = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
        if (payload !== null && String(payload.task_job_id || "") === jobId) {
            report(payload.status, payload.percent, payload.message);
        }
    };
    window.addEventListener("task-progress-event", listener);
    const timer = window.setInterval(() => {
        if (isMercureLive()) {
            return;
        }
        void requestJson("/ui/tasks/" + encodeURIComponent(jobId), {cache: "no-store"}).then((response) => {
            const job = response.ok ? response.data?.data?.job : null;
            if (job) {
                report(job.status, job.percent, job.latestLogLine);
            }
        });
    }, FALLBACK_INTERVAL_MS);

    return () => {
        window.removeEventListener("task-progress-event", listener);
        window.clearInterval(timer);
    };
}

/**
 * The answer a confirm dialog's `followJob` task gives for a request that queued a job: the
 * job's ID from `data.job_id`, or the error the request answered.
 *
 * @param {*} json the request's JSON body, or null when it answered none
 * @param {string} lostAnswer the error to show when the request answered nothing
 * @returns {{ok: boolean, error?: string, jobId?: string}}
 */
export function queuedJobAnswer(json, lostAnswer) {
    if (!json || typeof json !== "object") {
        return {ok: false, error: lostAnswer};
    }
    if (!json.ok) {
        return {ok: false, error: String(json.error || json.message || lostAnswer)};
    }
    const jobId = String(json.data?.job_id ?? "");
    return /^[1-9]\d*$/.test(jobId) ? {ok: true, jobId} : {ok: true};
}

/**
 * Calls `then` once the job a confirm dialog followed has ended. A dialog closed while its job
 * ran resolves before the job ends, so the job is followed on from here, and `closedEarly` runs
 * at once, for the caller to say where the job's progress shows. A dialog that queued no job
 * calls `then` at once.
 *
 * @param {{jobId?: string, jobEnd?: JobEnd | null}} res the dialog's result
 * @param {() => void} then
 * @param {() => void} [closedEarly]
 */
export function whenFollowedJobEnds(res, then, closedEarly) {
    if (res.jobId && res.jobEnd === null) {
        closedEarly?.();
        followJob(res.jobId, () => then());
        return;
    }
    then();
}
