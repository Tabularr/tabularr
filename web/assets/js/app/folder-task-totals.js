import {createLogger} from "app/debug";
import {badgeClass} from "app/badge";
import {escapeHtml} from "app/core";
import {iconHtml} from "app/icons";
import {requestJson} from "app/json-request";
import {formatCount} from "app/count-formatter";
import {getMediaGrid, onMediaGrid} from "app/media-grid";

const log = createLogger("folder-task-totals", "Folder task total requests");

/**
 * The task total on a folder row, such as "Edit Tracks 3 of 5", while a run works on the
 * folder's files and after it ends.
 *
 * A folder row can stand for files the grid does not hold: the grid holds a few blocks of a
 * folder, and a closed tree folder none of its subtree. So the totals come from the run's
 * file list on the server, asked again as the run's files finish. A run is followed from the
 * first file event or launch that names it, for the life of the page, as the lane keeps its
 * chips. A total reaches a folder row the canvas grid holds as a badge in the grid's row
 * store, which the grid draws at the end of the folder's cell.
 */

/** The runs followed at once. A folder shows the newest run that holds its files. */
const TRACKED_JOBS_MAX = 5;

/** The least time between two requests for one run, so a fast run asks at a steady rate. */
const REFRESH_INTERVAL_MS = 2000;

/**
 * The most folders one request names, the server's `FOLDER_TASK_TOTAL_MAX_FOLDERS`. A table
 * drawing more, such as a deep tree, asks in parts.
 */
const FOLDERS_PER_REQUEST = 2000;

/** The runs found to keep no file list, such as scans, which the page stops following. */
const RUNS_WITHOUT_FILES_MAX = 100;

/** @type {Set<string>} */
const runsWithoutFiles = new Set();

/**
 * @typedef {{total: number, finished: number, failed: number}} FolderTotal
 * @typedef {{active: boolean, ended: boolean, launched: boolean, label: string, tooLarge: boolean, subtree: boolean,
 *     totals: Map<string, FolderTotal>, asked: Set<string>, timer: ReturnType<typeof setTimeout> | null,
 *     inFlight: boolean, pending: boolean, lastAskedAt: number}} TrackedJob
 */

/** @type {Map<string, TrackedJob>} The runs followed, oldest first. */
const trackedJobs = new Map();

/** Whether a folder row counts its whole subtree, as a tree row and a title's card do. */
function countsSubtrees() {
    const input = /** @type {HTMLInputElement | null} */ (document.getElementById("view-mode"));
    return String(input?.value || "").toLowerCase() === "tree"
        || document.querySelector("#media-table-wrapper .virtual-table-shell[data-view=\"posters\"]") !== null;
}

/**
 * The paths of the folder rows the canvas grid holds.
 *
 * @returns {string[]}
 */
function folderPaths() {
    /** @type {string[]} */
    const paths = [];
    const grid = getMediaGrid();
    if (grid) {
        for (const row of grid.heldRows()) {
            if (row.kind === "folder") {
                paths.push(String(row.id));
            }
        }
    }
    return paths;
}

/**
 * Follows a run that works on files of the table, and asks for its totals.
 *
 * @param {string} jobId
 * @param {{active?: boolean, launched?: boolean}} [state] Whether the run is still working,
 *     and whether this page launched it. A run that ended is asked once more, for its final
 *     totals.
 */
function trackFolderTaskJob(jobId, state = {}) {
    const id = String(jobId || "");
    if (id === "" || runsWithoutFiles.has(id)) {
        return;
    }
    let job = trackedJobs.get(id);
    if (!job) {
        job = {
            active: true, ended: false, launched: false, label: "", tooLarge: false, subtree: false, totals: new Map(), asked: new Set(),
            timer: null, inFlight: false, pending: false, lastAskedAt: 0,
        };
        trackedJobs.set(id, job);
        if (trackedJobs.size > TRACKED_JOBS_MAX) {
            forgetJob(/** @type {string} */ (trackedJobs.keys().next().value));
        }
    }
    if (state.active === false) {
        job.active = false;
    }
    job.launched = job.launched || state.launched === true;
    scheduleRefresh(id);
}

/**
 * Asks a followed run again when its state changes, and starts following no run.
 *
 * Every task event reaches the page, scans and syncs included, so a run is followed only once
 * a file event or a launch names it.
 * @param {string} jobId
 * @param {{active?: boolean}} [state]
 */
function noteFolderTaskJobProgress(jobId, state = {}) {
    if (trackedJobs.has(String(jobId || ""))) {
        trackFolderTaskJob(jobId, state);
    }
}

/**
 * Whether the folder rows of the table show, or are about to show, how far a run is. A run too
 * large to total shows nothing, and so does one that ended.
 *
 * @param {number | string} jobId
 */
function runShowsFolderTotals(jobId) {
    const job = trackedJobs.get(String(jobId));
    return job !== undefined && job.active && !job.tooLarge;
}

/** @param {string} id */
function forgetJob(id) {
    const job = trackedJobs.get(id);
    if (job?.timer) {
        clearTimeout(job.timer);
    }
    trackedJobs.delete(id);
    renderFolderTaskTotals();
}

/** @param {string} id */
function scheduleRefresh(id) {
    const job = trackedJobs.get(id);
    if (!job || job.tooLarge || job.timer) {
        return;
    }
    const wait = Math.max(0, job.lastAskedAt + REFRESH_INTERVAL_MS - Date.now());
    job.timer = setTimeout(() => {
        job.timer = null;
        void refreshJob(id);
    }, wait);
}

/**
 * Asks the server for one run's totals in the folders the table draws now.
 * @param {string} id
 */
async function refreshJob(id) {
    const job = trackedJobs.get(id);
    if (!job) {
        return;
    }
    if (job.inFlight) {
        job.pending = true;
        return;
    }
    const paths = [...new Set(folderPaths().filter((path) => path !== ""))];
    if (paths.length === 0) {
        return;
    }
    job.inFlight = true;
    job.lastAskedAt = Date.now();
    const subtree = countsSubtrees();
    try {
        /** @type {Record<string, *>} */
        let data = {};
        /** @type {Record<string, *>} */
        const folders = {};
        for (let start = 0; start < paths.length; start += FOLDERS_PER_REQUEST) {
            const part = paths.slice(start, start + FOLDERS_PER_REQUEST);
            const result = await requestJson(`/ui/tasks/${encodeURIComponent(id)}/folder-totals`, {json: {folders: part, subtree}});
            if (!result.ok || trackedJobs.get(id) !== job) {
                if (!result.ok) {
                    log.debug("Folder totals request failed.", {jobId: id, status: result.status, message: result.message});
                }
                return;
            }
            data = result.data?.data ?? {};
            // Every part answers the same about the run itself, so a run with no totals stops here.
            if (data.holds_files === false || data.too_large === true) {
                break;
            }
            Object.assign(folders, data.folders ?? {});
        }
        // A run with no file list, such as a scan that names files in its events, has no totals.
        // A run launched here may not have listed its files yet, so it stays followed.
        if (data.holds_files === false && !job.launched) {
            runsWithoutFiles.add(id);
            if (runsWithoutFiles.size > RUNS_WITHOUT_FILES_MAX) {
                runsWithoutFiles.delete(/** @type {string} */ (runsWithoutFiles.values().next().value));
            }
            forgetJob(id);
            return;
        }
        job.label = String(data.task_label || job.label);
        job.active = job.active && data.active !== false;
        job.tooLarge = data.too_large === true;
        // A folder view's folder and a tree's folder of one path count different files.
        if (job.subtree !== subtree) {
            job.subtree = subtree;
            job.totals.clear();
            job.asked.clear();
        }
        // The first answer after a run ended names no folder that left the table with its files, and the
        // total known of it says how far the run was before. Such a folder is asked about when it is back.
        if (!job.active && !job.ended) {
            job.ended = true;
            job.asked.clear();
            job.totals.clear();
        }
        for (const path of paths) {
            job.asked.add(path);
            job.totals.delete(path);
        }
        for (const [path, total] of Object.entries(folders)) {
            job.totals.set(path, {
                total: Number(total.total) || 0, finished: Number(total.finished) || 0, failed: Number(total.failed) || 0,
            });
        }
        renderFolderTaskTotals();
    } finally {
        job.inFlight = false;
        if (job.pending) {
            job.pending = false;
            scheduleRefresh(id);
        }
    }
}

/**
 * The newest followed run with files in a folder, and its total there.
 * @param {string} path
 * @param {boolean} subtree
 * @returns {{job: TrackedJob, total: FolderTotal} | null}
 */
function totalFor(path, subtree) {
    const jobs = [...trackedJobs.values()].reverse();
    for (const job of jobs) {
        const total = job.subtree === subtree ? job.totals.get(path) : undefined;
        if (total && total.total > 0) {
            return {job, total};
        }
    }
    return null;
}

/**
 * The badge of a folder's total: its tone, icon, text and hover text.
 * @param {TrackedJob} job
 * @param {FolderTotal} total
 * @param {boolean} subtree
 */
function badgeOf(job, total, subtree) {
    const label = job.label || "A task";
    const where = subtree ? "under this folder" : "in this folder";
    const done = `${formatCount(total.finished)} of ${formatCount(total.total)}`;
    const failed = total.failed > 0 ? `, ${formatCount(total.failed)} failed` : "";
    const lines = [`${label} finished ${formatCount(total.finished)} of the ${formatCount(total.total)} files it runs on ${where}.`];
    if (total.failed > 0) {
        lines.push(`${formatCount(total.failed)} of them failed.`);
    }
    const unfinished = total.total - total.finished;
    const running = job.active && unfinished > 0;
    if (!running && unfinished > 0) {
        lines.push(`The run ended before it reached the other ${formatCount(unfinished)}.`);
    }
    // A failure colors the badge while the run still works, and the spinner says it works.
    const troubled = total.failed > 0 || (!running && unfinished > 0);
    const tone = troubled ? "danger" : (running ? "info" : "accent-highlight");
    const icon = running ? iconHtml("busy-spinner", "fa-spin") : iconHtml(troubled ? "status-failed" : "status-success");
    return {tone, icon, label, count: `${done}${failed}`, text: `${label} ${done}${failed}`, tip: lines.join("\n")};
}

/**
 * Draws each folder row's total from the totals already known, and asks for the folders the
 * grid received since the last answer. Each block of rows with a folder in it calls it.
 */
function renderFolderTaskTotals() {
    const subtree = countsSubtrees();
    renderGridFolderTotals(subtree);
    askForUnseenFolders(subtree);
}

/**
 * Gives each folder row the canvas grid holds its total as a badge in the row store, or
 * takes the badge off a folder no followed run has files in.
 *
 * @param {boolean} subtree
 */
function renderGridFolderTotals(subtree) {
    const grid = getMediaGrid();
    if (!grid) {
        return;
    }
    for (const row of grid.heldRows()) {
        if (row.kind !== "folder") {
            continue;
        }
        const found = totalFor(String(row.id), subtree);
        if (!found) {
            grid.store.set(row.id, {badge: undefined});
            continue;
        }
        const badge = badgeOf(found.job, found.total, subtree);
        const className = badgeClass({tone: /** @type {*} */ (badge.tone), small: true, extra: "folder-file-count"});
        grid.store.set(row.id, {
            badge: `<span class="${escapeHtml(className)}" data-folder-task-total data-count="${escapeHtml(badge.count)}" data-label="${escapeHtml(badge.label)}" data-tooltip="${escapeHtml(badge.tip)}">${badge.icon} ${escapeHtml(badge.text)}</span>`,
        });
    }
}

/**
 * Binds the totals to a new canvas grid: each block of rows it receives shows the totals of
 * its folders, and asks for the folders no run was asked about.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 */
function bindGridFolderTotals(grid) {
    grid.onRows((rows) => {
        if (trackedJobs.size > 0 && rows.some((row) => row.kind === "folder")) {
            renderFolderTaskTotals();
        }
    });
    if (trackedJobs.size > 0) {
        renderFolderTaskTotals();
    }
}

/** Whether the followed runs are asked again each time live updates open. */
let asksOnOpen = false;

/**
 * Shows the totals on every canvas grid the page builds from now on. Each time live updates
 * open, every followed run that still works is asked again, because the hub replays nothing a
 * tab missed while its connection was down, so a total would stay where it was and a run's end
 * would never reach the folders.
 */
function initFolderTaskTotals() {
    onMediaGrid(bindGridFolderTotals);
    if (!asksOnOpen) {
        asksOnOpen = true;
        document.addEventListener("live-updates-opened", () => {
            for (const [id, job] of trackedJobs) {
                if (job.active) {
                    scheduleRefresh(id);
                }
            }
        });
    }
}

/**
 * Asks each followed run for the folders drawn since its last answer.
 * @param {boolean} subtree
 */
function askForUnseenFolders(subtree) {
    const paths = folderPaths();
    for (const [id, job] of trackedJobs) {
        const unseen = job.subtree !== subtree || paths.some((path) => path !== "" && !job.asked.has(path));
        if (!job.tooLarge && unseen) {
            scheduleRefresh(id);
        }
    }
}

export {
    initFolderTaskTotals,
    noteFolderTaskJobProgress,
    renderFolderTaskTotals,
    runShowsFolderTotals,
    runsWithoutFiles,
    trackFolderTaskJob,
    trackedJobs,
};
