/**
 * The task log viewer used by dashboard and monitor entry points.
 *
 * It sources the lines: the saved log the modal carries, the live follower while the run is
 * going, and the saved log again once it is finalized. `app/log-pane` draws them.
 *
 * The live follower reads the job's own live file. While Debug lines is on, each read asks
 * the run for its debug lines too, which reach this view and nothing durable.
 */

import {requestJson} from "app/json-request";
import {NOT_REACHED, setParts} from "app/core";
import {registerActions} from "app/actions";
import {dom} from "app/dom";
import {createLogFollower} from "app/log-tail";
import {parseLines, taskLogLine} from "app/log-lines";
import {createLogPane} from "app/log-pane";
import {copyTextToClipboard} from "app/clipboard";

const WAITING = "(waiting for task output)";
const LIVE_LINES = 2000;
// The lines the modal and TaskLogStitcher write around the records: a blank, a rule, a
// `--- output ---` or `=== Task Job ===` banner, a per-file `File: path` header and the
// placeholder for a pruned per-file log.
const FRAME = /^(?:|-{3,}.*|=== .* ===|File(?: \(\d+\/\d+\))?(?:: .*)?|\(per-file log no longer available\))$/;
const STAMP = /^\[[A-Z]+] (\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3})/;

/**
 * An age in seconds, such as how long ago the run last showed it was working, in the largest
 * whole unit.
 *
 * @param {number} seconds
 */
export function lineAge(seconds) {
    if (seconds < 60) {
        return `${seconds} s`;
    }
    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)} min`;
    }
    return `${Math.floor(seconds / 3600)} h`;
}

/** The view of each mounted task log, so the copy action reads the one it sits in. */
const views = new WeakMap();

/**
 * Splits stored text into display records, keeping each record's identity apart.
 *
 * The frame lines around the records, such as `--- end output ---`, are not log records, so
 * they read at info rather than at the level of the record above them.
 *
 * @param {string} text
 * @returns {Array<{id: string, text: string, level: string}>}
 */
function records(text) {
    const parsed = parseLines(text.endsWith("\n") ? text : text + "\n", "", "INFO");
    return parsed.lines.map((line) => {
        const record = taskLogLine(line.text);
        return {id: record.id, text: record.text, level: FRAME.test(line.text) ? "INFO" : line.level};
    });
}

/**
 * The log of a run, scoped to one file when a media file id is given. The twin of
 * `App\Web\Presenters\TaskLogLink::url()`.
 *
 * @param {string|number} jobId
 * @param {string|number} [mediaFileId]
 */
export function taskLogUrl(jobId, mediaFileId = "") {
    const query = Number(mediaFileId) > 0 ? `?media_file_id=${encodeURIComponent(String(mediaFileId))}` : "";
    return `/partials/task-log/${encodeURIComponent(String(jobId))}${query}`;
}

/** @param {string} text */
function stampOf(text) {
    return STAMP.exec(text)?.[1];
}

/**
 * The saved log with the live-only records placed by their time.
 *
 * A record the saved log never held, such as one below its level, stays where it happened
 * rather than after the end. Both lists are in time order, so one pass merges them, and a
 * record lands after the saved lines that share its time.
 *
 * @template {{text: string}} T
 * @param {T[]} saved
 * @param {T[]} extra
 * @returns {T[]}
 */
export function mergeByTime(saved, extra) {
    const merged = [];
    let next = 0;
    for (const line of saved) {
        const at = stampOf(line.text);
        while (at !== undefined && next < extra.length && (stampOf(extra[next].text) ?? "") < at) {
            merged.push(extra[next++]);
        }
        merged.push(line);
    }
    return [...merged, ...extra.slice(next)];
}

/** Loads captured output and appends records belonging to the current job. */
export function mountTaskLog() {
    const modal = dom.taskLogModal();
    const pane = dom.taskLogBody();
    const source = dom.taskLogSaved();
    if (!(modal instanceof HTMLElement) || !(pane instanceof HTMLElement) || modal.dataset.mounted) {
        return;
    }
    modal.dataset.mounted = "true";
    document.body.style.overflow = "hidden";

    const tailUrl = modal.dataset.tailUrl;
    const bottom = dom.taskLogBottom();
    const view = createLogPane(pane, {
        jump: bottom instanceof HTMLElement ? bottom : null,
        maxLines: tailUrl ? LIVE_LINES : Infinity,
    });
    views.set(modal, view);

    const seen = new Set();
    let waiting = false;
    const saved = records(source instanceof HTMLTextAreaElement ? source.value : "").filter((record) => {
        if (record.id) {
            seen.add(record.id);
        }
        if (record.text === WAITING) {
            waiting = true;
            return false;
        }
        return true;
    });
    view.replace(saved);
    if (waiting) {
        view.notice(WAITING);
    }
    view.jumpToEnd();

    const times = dom.taskLogTimes();
    if (times instanceof HTMLInputElement) {
        times.addEventListener("change", () => view.setHideTimes(!times.checked));
        view.setHideTimes(!times.checked);
    }

    if (!tailUrl) {
        return;
    }

    const status = dom.taskLogStatus();
    const progress = dom.taskLogProgress();
    const detail = dom.taskLogDetail();
    const follow = dom.taskLogFollow();
    const jobId = modal.dataset.jobId;
    let following = true;
    let carry = "";
    let previousLevel = "INFO";
    let quietTerminalReads = 0;
    let finishing = false;
    let finalized = false;
    let finalRequest = null;
    let nextFinalRead = 0;
    let finalBackoff = 2000;
    /** @type {Map<string, {text: string, level: string}>} */
    const liveRecords = new Map();

    function setStatus(text) {
        if (status) {
            status.textContent = text;
        }
    }

    /**
     * The run's line and how long ago it last showed it was working: its newest log line, debug
     * lines included, or the newest change to its line, so a run that writes only debug lines
     * never reads as stuck.
     *
     * @param {{progress?: string, lastActiveAge?: number|null}} data
     */
    function setProgress(data) {
        if (!progress) {
            return;
        }
        const parts = [];
        if (data.progress) {
            parts.push(data.progress);
        }
        if (typeof data.lastActiveAge === "number") {
            parts.push(`Last active ${lineAge(data.lastActiveAge)} ago`);
        }
        setParts(progress, parts);
    }

    function append(added) {
        if (!added.length) {
            return;
        }
        if (waiting) {
            waiting = false;
            for (const notice of pane.querySelectorAll(".log-pane-notice")) {
                if (notice.textContent === WAITING) {
                    notice.remove();
                }
            }
        }
        view.append(added);
    }

    async function finish() {
        if (Date.now() < nextFinalRead || document.hidden) {
            return;
        }
        finishing = true;
        const controller = new AbortController();
        finalRequest = controller;
        const response = await requestJson(`${tailUrl}?saved=1`, {headers: {Accept: "application/json"}, signal: controller.signal});
        try {
            if (!response.ok) {
                throw new Error(response.message);
            }
            const data = response.data?.data;
            if (!modal.isConnected || !following || document.hidden || controller.signal.aborted) {
                return;
            }
            if (typeof data?.saved !== "string") {
                throw new Error("Saved log read returned no output");
            }
            if (data.saved.trim()) {
                const final = records(data.saved);
                const finalIds = new Set(final.map((record) => record.id).filter(Boolean));
                const extra = [...liveRecords]
                    .filter(([id]) => !finalIds.has(id))
                    .map(([, record]) => record);
                const pinned = view.isPinned();
                view.setMaxLines(Infinity);
                view.replace(mergeByTime(final, extra));
                if (pinned) {
                    view.jumpToEnd();
                }
            }
            setStatus("Task finished");
            setProgress({});
            if (follow) {
                follow.hidden = true;
            }
            // A finished run writes no more lines, debug or otherwise.
            if (detail instanceof HTMLInputElement) {
                detail.disabled = true;
            }
            dispose();
        } catch (error) {
            if (!controller.signal.aborted) {
                nextFinalRead = Date.now() + finalBackoff;
                finalBackoff = Math.min(finalBackoff * 2, 30000);
                console.error("[task-log] saved log failed:", error);
                setStatus((error instanceof Error ? error.message : NOT_REACHED) + " Live output remains visible.");
            }
        } finally {
            finishing = false;
        }
    }

    const follower = createLogFollower({
        url: (offset, identity) => `${tailUrl}?offset=${offset}&identity=${encodeURIComponent(identity)}`
            + (detail instanceof HTMLInputElement && detail.checked ? "&detail=1" : ""),
        active: () => modal.isConnected && following && !finishing,
        chunk: (data) => {
            if (data.reset) {
                carry = "";
                previousLevel = "INFO";
                view.notice("Log file rotated. Following the new output.");
            }
            const parsed = parseLines(data.chunk || "", carry, previousLevel);
            carry = parsed.carry;
            previousLevel = parsed.prevLevel;
            const added = [];
            for (const line of parsed.lines) {
                const record = taskLogLine(line.text);
                if (record.job !== jobId || seen.has(record.id)) {
                    continue;
                }
                seen.add(record.id);
                if (modal.dataset.finalizedLine && record.text.endsWith(modal.dataset.finalizedLine)) {
                    finalized = true;
                    continue;
                }
                const display = {text: record.text, level: line.level};
                added.push(display);
                liveRecords.set(record.id, display);
            }
            while (liveRecords.size > LIVE_LINES) {
                liveRecords.delete(liveRecords.keys().next().value);
            }
            while (seen.size > 20000) {
                seen.delete(seen.values().next().value);
            }
            append(added);
            setStatus(data.waiting ? "Waiting for task output" : "Following live output");
            setProgress(data);
            quietTerminalReads = data.terminal && data.workerStopped && !data.truncated && added.length === 0 ? quietTerminalReads + 1 : 0;
            // `ended` says the run removed its live file after writing the saved log.
            if (data.ended || (data.terminal && finalized && !data.truncated) || quietTerminalReads >= 2) {
                void finish();
            }
        },
        missing: () => {
            setStatus("Task no longer available");
            dispose();
        },
        error: (error) => {
            console.error("[task-log] live read failed:", error);
            setStatus("Live connection interrupted; retrying");
        },
    });

    function toggleFollow() {
        following = !following;
        if (follow) {
            follow.textContent = following ? "Pause Updates" : "Resume Updates";
        }
        setStatus(following ? "Following live output" : "Live updates paused");
        if (following) {
            void follower.tick();
        } else {
            follower.cancel();
            finalRequest?.abort();
        }
    }

    function visibilityChanged() {
        if (document.hidden) {
            finalRequest?.abort();
        }
    }

    const observer = new MutationObserver(() => {
        if (!modal.isConnected) {
            dispose();
        }
    });
    function dispose() {
        follower.dispose();
        finalRequest?.abort();
        observer.disconnect();
        follow?.removeEventListener("click", toggleFollow);
        document.removeEventListener("visibilitychange", visibilityChanged);
    }

    follow?.addEventListener("click", toggleFollow);
    document.addEventListener("visibilitychange", visibilityChanged);
    observer.observe(document.body, {childList: true, subtree: true});
    void follower.tick();
}

registerActions({
    "task-log.mount": mountTaskLog,
    "task-log.copy": (element) => {
        const modal = element.closest("#task-log-modal");
        copyTextToClipboard(element, modal ? views.get(modal)?.text() ?? "" : "");
    },
});
