/**
 * Tests for row-status.js: status transitions, the lane's hover text, the task label, the rows
 * a launch queues and path normalization. A row is a file of the canvas grid's row store, read
 * and written through its attribute names; row-status-grid.test.js covers the grid's chip,
 * hover and a new grid's state.
 *
 * Mirrors: web/assets/js/app/row-status.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {GridStore} from "../../web/assets/js/app/grid-store.js";

/** @type {any} */
let grid = null;

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: () => () => {},
}));

const {
    applyRowStatus,
    canApplyRowStatusTransition,
    laneRowForFile,
    laneStateByFileId,
    laneTooltipText,
    nameRunOnRows,
    normalizeTaskPath,
    openRowTaskLog,
    pendingJobStatusMap,
    queueAffectedRowsForTask,
    queueRowStatus,
    renderRowLane,
    rowPathFallsUnderFolder,
    settleRowsOfEndedRun,
    transferRowLane,
} = await import("app/row-status");

/**
 * A grid holding these rows in order, with a real row store.
 *
 * @param {Array<{id: number | string, kind?: string, attrs?: Record<string, unknown>}>} rows
 */
function fakeGrid(rows) {
    const held = rows.map((row) => ({kind: "file", attrs: {}, cells: [], ...row}));
    return {
        store: new GridStore(() => {}),
        indexOfId: (/** @type {number | string} */ id) => held.findIndex((row) => String(row.id) === String(id)),
        rowAt: (/** @type {number} */ index) => held[index] ?? null,
        *heldRows() {
            yield* held;
        },
    };
}

/**
 * File 34 held by a fresh grid, with the facts and task state the attributes name, as
 * `MediaGridRows` and the lane write them.
 *
 * @param {string} [attrs] attributes as they read on a row, such as ` data-row-status="queued"`
 */
function fileRow(attrs = "") {
    /** @type {Record<string, string>} */
    const named = {};
    for (const match of attrs.matchAll(/([\w-]+)="([^"]*)"/g)) {
        named[match[1]] = match[2];
    }
    /** @type {Record<string, unknown>} */
    const facts = {file_path: "/m/a.mkv"};
    if (named["data-placeholder"] === "1") {
        facts.placeholder = true;
    }
    if (named["data-deleted"] === "1") {
        facts.missing = true;
    }
    if (named["data-stale"] === "1") {
        facts.stale = true;
    }
    const match = named["data-filter-match"];
    if (match !== undefined) {
        facts.filter_match = match === "1";
        facts.filter_stopped = match === "stopped";
    }
    grid = fakeGrid([{id: 34, attrs: facts}]);
    const row = /** @type {any} */ (laneRowForFile(34));
    for (const name of ["data-row-status", "data-task-job-id", "data-task-label", "data-task-reason"]) {
        if (named[name] !== undefined) {
            row.setAttribute(name, named[name]);
        }
    }
    return row;
}

/**
 * File 34 in a table shell that carries the Also Show mode the rows were loaded in while a
 * filter narrows the table, as media-table.php writes it.
 *
 * @param {string | null} context
 * @param {string} [attrs]
 */
function shellRow(context, attrs = "") {
    const shellAttrs = context === null ? "" : ` data-filter-narrows="1"${context ? ` data-additional-files="${context}"` : ""}`;
    document.body.innerHTML = `<section id="media-table-wrapper"><div class="virtual-table-shell"${shellAttrs}></div></section>`;
    return fileRow(attrs);
}

/** The label the grid draws for file 34, and whether it is open now. */
const label = () => grid.store.get("34").laneLabel;
const isOpen = () => grid.store.get("34").laneLabelAt !== undefined;

beforeEach(() => {
    laneStateByFileId.clear();
    pendingJobStatusMap.clear();
});

afterEach(() => {
    grid = null;
    document.body.innerHTML = "";
    window.appState.taskDefinitions = [];
});

// canApplyRowStatusTransition

describe('canApplyRowStatusTransition()', () => {
    it('returns false for empty next status', () => {
        expect(canApplyRowStatusTransition('idle', '')).toBe(false);
    });

    it('returns true when current === next', () => {
        expect(canApplyRowStatusTransition('idle', 'idle')).toBe(true);
        expect(canApplyRowStatusTransition('scanning', 'scanning')).toBe(true);
    });

    it('allows idle → queued (priority 0→1)', () => {
        expect(canApplyRowStatusTransition('idle', 'queued')).toBe(true);
    });

    it('allows queued → scanning (priority 1→2)', () => {
        expect(canApplyRowStatusTransition('queued', 'scanning')).toBe(true);
    });

    it('allows scanning → completed (priority 2→3)', () => {
        expect(canApplyRowStatusTransition('scanning', 'completed')).toBe(true);
    });

    it('rejects downgrade (completed → scanning) by default', () => {
        expect(canApplyRowStatusTransition('completed', 'scanning')).toBe(false);
    });

    it('rejects terminal → non-terminal transition', () => {
        expect(canApplyRowStatusTransition('completed', 'queued')).toBe(false);
        expect(canApplyRowStatusTransition('failed', 'idle')).toBe(false);
        expect(canApplyRowStatusTransition('updated', 'scanning')).toBe(false);
    });

    it('allows terminal → other terminal', () => {
        // completed=3, failed=3. Same priority, allows transition
        expect(canApplyRowStatusTransition('completed', 'failed')).toBe(true);
        expect(canApplyRowStatusTransition('failed', 'updated')).toBe(true);
    });

    it('never demotes a row within a run', () => {
        expect(canApplyRowStatusTransition('scanning', 'queued')).toBe(false);
        expect(canApplyRowStatusTransition('scanning', 'idle')).toBe(false);
    });

    it('handles case-insensitive status strings', () => {
        expect(canApplyRowStatusTransition('Idle', 'QUEUED')).toBe(true);
    });

    it('defaults missing current to "idle"', () => {
        // String(undefined) → "undefined", but String("" || "idle") is "idle"
        expect(canApplyRowStatusTransition('', 'queued')).toBe(true);
    });

    /**
     * Regression: "skipped" and "no-op" are final outcomes the server really
     * sends. "skipped" from the task engine's per-file file.updated event,
     * "no-op" as the DEFAULT of the Mercure file.status batch, and the lane
     * draws both. Neither was in ROW_STATUS_PRIORITY, so each took the `?? 0`
     * default and was refused from queued (1) and scanning (2), the only two
     * states a row is in when its file finishes. The paint was computed
     * correctly and then thrown away, leaving the row spinning forever.
     *
     * Third and fourth faces of the bug already fixed for "canceled" and
     * "completed_with_errors".
     */
    describe.each(['skipped', 'no-op'])('the %s outcome', (status) => {
        it('lands from the states a row is actually in when its file finishes', () => {
            expect(canApplyRowStatusTransition('queued', status)).toBe(true);
            expect(canApplyRowStatusTransition('scanning', status)).toBe(true);
        });

        it('lands on a row that never started', () => {
            expect(canApplyRowStatusTransition('idle', status)).toBe(true);
        });

        // It is terminal: nothing revisits a file the task chose not to act on.
        it('cannot be walked back to a running status', () => {
            expect(canApplyRowStatusTransition(status, 'scanning')).toBe(false);
            expect(canApplyRowStatusTransition(status, 'queued')).toBe(false);
        });

        it('sits at the same tier as the other final outcomes', () => {
            expect(canApplyRowStatusTransition('completed', status)).toBe(true);
            expect(canApplyRowStatusTransition(status, 'failed')).toBe(true);
        });
    });
});

// normalizeTaskPath

describe('normalizeTaskPath()', () => {
    it('converts backslashes to forward slashes', () => {
        expect(normalizeTaskPath('C:\\data\\movies')).toBe('c:/data/movies');
    });

    it('strips trailing slashes', () => {
        expect(normalizeTaskPath('/home/user/')).toBe('/home/user');
    });

    it('reads a Windows path in any letter case, and a POSIX path as it is written', () => {
        expect(normalizeTaskPath('M:/Media/TV')).toBe('m:/media/tv');
        expect(normalizeTaskPath('//NAS/Media')).toBe('//nas/media');
        expect(normalizeTaskPath('/media/TV')).toBe('/media/TV');
    });

    it('handles empty string', () => {
        expect(normalizeTaskPath('')).toBe('');
    });
});

// rowPathFallsUnderFolder

describe('rowPathFallsUnderFolder()', () => {
    it('returns true when file is directly in folder', () => {
        expect(rowPathFallsUnderFolder('/data/movies/file.mkv', '/data/movies')).toBe(true);
    });

    it('returns true when file is in subfolder', () => {
        expect(rowPathFallsUnderFolder('/data/movies/sub/file.mkv', '/data/movies')).toBe(true);
    });

    it('returns true when paths are identical', () => {
        expect(rowPathFallsUnderFolder('/data/movies', '/data/movies')).toBe(true);
    });

    it('returns false when file is in different folder', () => {
        expect(rowPathFallsUnderFolder('/data/tv/file.mkv', '/data/movies')).toBe(false);
    });

    it('returns false for empty file path', () => {
        expect(rowPathFallsUnderFolder('', '/data/movies')).toBe(false);
    });

    it('returns false for empty folder path', () => {
        expect(rowPathFallsUnderFolder('/data/movies/file.mkv', '')).toBe(false);
    });

    it('handles Windows paths', () => {
        expect(rowPathFallsUnderFolder('C:\\data\\movies\\file.mkv', 'C:\\data\\movies')).toBe(true);
    });

    it('prevents false prefix match (e.g. /data/movies2 not matching /data/movies)', () => {
        expect(rowPathFallsUnderFolder('/data/movies2/file.mkv', '/data/movies')).toBe(false);
    });

    it('leaves the rows of a folder that differs in letter case alone to their own runs', () => {
        expect(rowPathFallsUnderFolder('/data/TV/file.mkv', '/data/tv')).toBe(false);
        expect(rowPathFallsUnderFolder('M:/data/TV/file.mkv', 'm:/Data/tv')).toBe(true);
    });
});

// applyRowStatus

describe("applyRowStatus()", () => {
    it("returns false for a value that is not a lane row", () => {
        expect(applyRowStatus(/** @type {any} */ (null), "12", "queued")).toBe(false);
        expect(applyRowStatus(/** @type {any} */ ("string"), "12", "queued")).toBe(false);
    });

    it("sets the row's status and its run on a valid transition", () => {
        const row = fileRow();
        applyRowStatus(row, "12", "queued");
        expect(row.getAttribute("data-row-status")).toBe("queued");
        expect(grid.store.get("34")).toMatchObject({lane: "queued", taskJobId: "12"});
    });

    it("rejects an invalid transition and returns false", () => {
        const row = fileRow(' data-row-status="completed" data-task-job-id="12"');
        expect(applyRowStatus(row, "12", "idle")).toBe(false);
        expect(applyRowStatus(row, "12", "scanning")).toBe(false);
        expect(row.getAttribute("data-row-status")).toBe("completed");
    });

    it("clears a row the run has no result for", () => {
        const row = fileRow(' data-row-status="scanning" data-task-job-id="12" data-task-label="Library Scan"');
        expect(applyRowStatus(row, "12", "idle")).toBe(true);
        expect(row.hasAttribute("data-row-status")).toBe(false);
        expect(row.hasAttribute("data-task-job-id")).toBe(false);
        expect(laneTooltipText(row)).toBe("");
    });

    /** A bulk refresh and a status with no run in it say nothing a click could open the log of. */
    it.each(["", null, undefined])("draws nothing for an event that names no run (%s)", (job) => {
        const row = fileRow();
        expect(applyRowStatus(row, job, "updated")).toBe(false);
        expect(row.hasAttribute("data-row-status")).toBe(false);
        expect(laneStateByFileId.size).toBe(0);
    });

    /** The result stays with the run it belongs to, and never takes another run's name or log. */
    it("gives another run's result that run's job and name, not the last one's", () => {
        pendingJobStatusMap.set("13", {mappedStatus: "scanning", taskKey: "x", label: "Scan & Update"});
        const row = fileRow(' data-row-status="updated" data-task-job-id="12" data-task-label="Extract Audio"');
        applyRowStatus(row, "13", "failed");
        expect(laneTooltipText(row)).toBe("Scan & Update failed on this file. Select to see what the task did.");
        expect(row.getAttribute("data-task-job-id")).toBe("13");
    });

    it("does not keep the last run's name for a run whose name is not known yet", () => {
        const row = fileRow(' data-row-status="updated" data-task-job-id="12" data-task-label="Extract Audio"');
        applyRowStatus(row, "13", "failed");
        expect(laneTooltipText(row)).toBe("A task failed on this file. Select to see what the task did.");
    });

    it("gives back the last result when the run that took the row over has none", () => {
        const row = fileRow(' data-row-status="updated" data-task-job-id="12" data-task-label="Extract Audio"');
        applyRowStatus(row, "13", "scanning", {label: "Scan & Update"});
        expect(laneTooltipText(row)).toBe("Scan & Update is running on this file. Select to see what the task did.");
        applyRowStatus(row, "13", "idle");
        expect(laneTooltipText(row)).toBe("Extract Audio updated this file. Select to see what the task did.");
        expect(row.getAttribute("data-task-job-id")).toBe("12");
    });

    it("ignores another run's idle", () => {
        const row = fileRow(' data-row-status="scanning" data-task-job-id="12"');
        expect(applyRowStatus(row, "13", "idle")).toBe(false);
        expect(row.getAttribute("data-row-status")).toBe("scanning");
    });

    /** A progress event that arrives after its run ended takes over no row. */
    it("ignores a late event of a run that ended", () => {
        pendingJobStatusMap.set("12", {mappedStatus: "completed", taskKey: "x", label: "Extract Audio"});
        const row = fileRow(' data-row-status="updated" data-task-job-id="13" data-task-label="Remux"');
        expect(applyRowStatus(row, "12", "scanning")).toBe(false);
        expect(laneTooltipText(row)).toBe("Remux updated this file. Select to see what the task did.");
    });
});

// settleRowsOfEndedRun

describe("settleRowsOfEndedRun()", () => {
    /** @param {string} runStatus */
    function ended(runStatus) {
        grid = fakeGrid([{id: 1}, {id: 2}, {id: 3}, {id: 4}]);
        /** @param {number} id @param {string} status @param {string} job */
        const set = (id, status, job) => applyRowStatus(/** @type {any} */ (laneRowForFile(id)), job, status, {label: "Extract Audio"});
        set(1, "failed", "12");
        set(2, "scanning", "12");
        set(3, "queued", "12");
        set(4, "queued", "99");
        settleRowsOfEndedRun("12", runStatus);
        return [1, 2, 3, 4].map((id) => grid.store.get(id).lane ?? null);
    }

    it.each([
        ["completed", ["failed", "completed", null, "queued"]],
        ["failed", ["failed", "failed", null, "queued"]],
        ["completed_with_errors", ["failed", null, null, "queued"]],
        ["canceled", ["failed", null, null, "queued"]],
    ])("shows a result only for the files a %s run reached", (runStatus, lanes) => {
        expect(ended(runStatus)).toEqual(lanes);
    });

    it("gives a row it never reached the result it showed before", () => {
        const row = fileRow(' data-row-status="updated" data-task-job-id="11" data-task-label="Remux"');
        queueRowStatus(row, "t", "12");
        expect(row.getAttribute("data-row-status")).toBe("queued");
        settleRowsOfEndedRun("12", "completed");
        expect(laneTooltipText(row)).toBe("Remux updated this file. Select to see what the task did.");
    });
});

// laneTooltipText

describe("laneTooltipText()", () => {
    it.each([
        ["queued", "Edit Tracks is waiting to run on this file."],
        ["scanning", "Edit Tracks is running on this file."],
        ["completed", "Edit Tracks finished on this file."],
        ["updated", "Edit Tracks updated this file."],
        ["failed", "Edit Tracks failed on this file."],
        ["skipped", "Edit Tracks left this file unchanged."],
        ["no-op", "Edit Tracks left this file unchanged."],
    ])("names the task for %s", (status, sentence) => {
        const row = fileRow(` data-row-status="${status}" data-task-job-id="12" data-task-label="Edit Tracks"`);
        expect(laneTooltipText(row)).toBe(sentence + " Select to see what the task did.");
    });

    it("offers the log only when the row names a job", () => {
        const row = fileRow(' data-row-status="failed" data-task-label="Edit Tracks"');
        expect(laneTooltipText(row)).toBe("Edit Tracks failed on this file.");
    });

    it("says a task when the name is not known yet", () => {
        const row = fileRow(' data-row-status="queued"');
        expect(laneTooltipText(row)).toBe("A task is waiting to run on this file.");
    });

    it("is empty for an idle row", () => {
        expect(laneTooltipText(fileRow())).toBe("");
    });

    /** Every state that applies is listed, highest first, one per line. */
    it("lists a waiting task above awaiting scan", () => {
        const row = fileRow(' data-placeholder="1" data-row-status="queued" data-task-label="Library Scan"');
        expect(laneTooltipText(row).split("\n")).toEqual([
            "Library Scan is waiting to run on this file.",
            "Awaiting scan. The file is on disk and not in the library yet.",
        ]);
    });

    it.each([
        [' data-deleted="1"', "Missing from disk. The file is not at its path."],
        [' data-stale="1"', "Changed since the scan. The file on disk differs from what the scan recorded."],
    ])("explains a file that is%s", (attrs, sentence) => {
        expect(laneTooltipText(fileRow(attrs))).toBe(sentence);
    });

    it("lists a running task above a missing file", () => {
        const row = fileRow(' data-deleted="1" data-row-status="scanning" data-task-label="Edit Tracks"');
        expect(laneTooltipText(row).split("\n")).toEqual([
            "Edit Tracks is running on this file.",
            "Missing from disk. The file is not at its path.",
        ]);
    });

    /** A finished task outranks a change on disk, and the hover text keeps both. */
    it("lists a finished task above a changed file", () => {
        const row = fileRow(' data-stale="1" data-row-status="no-op" data-task-label="Edit Tracks"');
        expect(laneTooltipText(row).split("\n")).toEqual([
            "Edit Tracks left this file unchanged.",
            "Changed since the scan. The file on disk differs from what the scan recorded.",
        ]);
    });

    it("lists a finished task below awaiting scan", () => {
        const row = fileRow(' data-placeholder="1" data-row-status="completed" data-task-label="Library Scan"');
        expect(laneTooltipText(row).split("\n")).toEqual([
            "Awaiting scan. The file is on disk and not in the library yet.",
            "Library Scan finished on this file.",
        ]);
    });
});

// The filter match in the lane

describe("laneTooltipText() with a filter match", () => {
    it("names the match while an Also Show mode shows files around it", () => {
        expect(laneTooltipText(shellRow("title", ' data-filter-match="1"'))).toBe("Matches the filter.");
    });

    /** In Matching files every row matches, so the lane says nothing about it. */
    it("says nothing of a match in Matching files", () => {
        expect(laneTooltipText(shellRow("", ' data-filter-match="1"'))).toBe("");
    });

    it.each([
        ["title", "Shown with matching files for the same title."],
        ["folder", "Shown with matching files from the same folder."],
    ])("explains a context row in %s", (context, text) => {
        expect(laneTooltipText(shellRow(context, ' data-filter-match="0"'))).toBe(text);
    });

    it("explains a row that stopped matching in every mode", () => {
        const stopped = "No longer matches the filter. It changed after the table loaded.";
        expect(laneTooltipText(shellRow("title", ' data-filter-match="stopped"'))).toBe(stopped);
        expect(laneTooltipText(shellRow("", ' data-filter-match="stopped"'))).toBe(stopped);
        expect(laneTooltipText(shellRow("", ' data-filter-match="0"'))).toBe(stopped);
    });

    it("lists a task above the match it ran on", () => {
        const row = shellRow("title", ' data-filter-match="1" data-row-status="updated" data-task-label="Edit Tracks"');
        expect(laneTooltipText(row).split("\n")).toEqual(["Edit Tracks updated this file.", "Matches the filter."]);
    });

    it("lists why a row is dimmed after its task", () => {
        const row = shellRow("folder", ' data-filter-match="0" data-row-status="queued" data-task-label="Edit Tracks"');
        expect(laneTooltipText(row).split("\n")).toEqual([
            "Edit Tracks is waiting to run on this file.",
            "Shown with matching files from the same folder.",
        ]);
    });
});

// nameRunOnRows

describe("nameRunOnRows()", () => {
    it("names the run on its rows that have no name, and on no other", () => {
        grid = fakeGrid([{id: 1}, {id: 2}, {id: 3}]);
        const rows = [1, 2, 3].map((id) => /** @type {any} */ (laneRowForFile(id)));
        applyRowStatus(rows[0], "9", "scanning");
        applyRowStatus(rows[1], "9", "scanning", {label: "Remux"});
        applyRowStatus(rows[2], "8", "scanning");
        nameRunOnRows("9", "Convert to MKV");
        expect(rows.map((row) => row.getAttribute("data-task-label"))).toEqual(["Convert to MKV", "Remux", null]);
    });

    /** A Mercure file event carries the job but not the task, which its progress events named. */
    it("is not needed for a status of a run whose name the page knows", () => {
        pendingJobStatusMap.set("9", {mappedStatus: "scanning", taskKey: "x", label: "Edit Tracks"});
        const row = fileRow();
        applyRowStatus(row, "9", "scanning");
        expect(row.getAttribute("data-task-label")).toBe("Edit Tracks");
    });
});

// The record of each file's task state

describe("the task state recorded for a file", () => {
    it("forgets a file whose row went back to idle", () => {
        const row = fileRow();
        applyRowStatus(row, "12", "scanning");
        expect(laneStateByFileId.get("34")?.status).toBe("scanning");
        applyRowStatus(row, "12", "idle");
        expect(laneStateByFileId.size).toBe(0);
    });

    /** The record keeps the files a long run reached last. */
    it("drops the oldest file past its cap", () => {
        grid = fakeGrid([]);
        for (let id = 1; id <= 20001; id++) {
            const row = /** @type {any} */ (laneRowForFile(id));
            row.setAttribute("data-row-status", "completed");
            renderRowLane(row);
        }
        expect(laneStateByFileId.size).toBe(20000);
        expect(laneStateByFileId.has("1")).toBe(false);
        expect(laneStateByFileId.has("20001")).toBe(true);
    });
});

// queueRowStatus

describe("queueRowStatus()", () => {
    it("queues the row with its job and the task name", () => {
        window.appState.taskDefinitions = [{key: "task-1", label: "My Task"}];
        const row = fileRow();
        queueRowStatus(row, "task-1", "job-456");
        expect(row.getAttribute("data-row-status")).toBe("queued");
        expect(row.getAttribute("data-task-job-id")).toBe("job-456");
        expect(row.getAttribute("data-task-label")).toBe("My Task");
    });

    /** The run's own events can beat the launch response, and the launch knows less than they do. */
    it("keeps the result the run's own events gave the row", () => {
        const row = fileRow(' data-row-status="failed" data-task-job-id="job-456" data-task-label="My Task"');
        queueRowStatus(row, "task-1", "job-456");
        expect(row.getAttribute("data-row-status")).toBe("failed");
    });

    it("queues nothing for a launch that names no run", () => {
        const row = fileRow();
        queueRowStatus(row, "task-1", "");
        expect(row.hasAttribute("data-row-status")).toBe(false);
    });

    it("does not throw for a value that is not a lane row", () => {
        expect(() => queueRowStatus(/** @type {any} */ (null), "t1", "j1")).not.toThrow();
    });
});

// queueAffectedRowsForTask

describe("queueAffectedRowsForTask()", () => {
    /** A short run can end before its launch is answered. Its rows have their own results by then. */
    it.each(["completed", "failed"])("marks no row for a run that has already %s", (mappedStatus) => {
        pendingJobStatusMap.set("71", {mappedStatus, taskKey: "edit-tracks", label: "Edit Tracks"});
        grid = fakeGrid([{id: 5, attrs: {file_path: "/m/a.mkv"}}, {id: 6, attrs: {file_path: "/m/b.srt"}}]);

        queueAffectedRowsForTask("edit-tracks", [], ["/m"], "71");

        expect([5, 6].map((id) => grid.store.get(id).lane)).toEqual([undefined, undefined]);
    });

    it("queues the rows of a run that started before its launch was answered", () => {
        pendingJobStatusMap.set("71", {mappedStatus: "scanning", taskKey: "edit-tracks", label: "Edit Tracks"});
        grid = fakeGrid([{id: 5, attrs: {file_path: "/m/a.mkv"}}]);

        queueAffectedRowsForTask("edit-tracks", [5], [], "71");

        expect(laneTooltipText(/** @type {any} */ (laneRowForFile(5)))).toBe("Edit Tracks is waiting to run on this file. Select to see what the task did.");
    });

    it("queues nothing on a page with no grid", () => {
        expect(() => queueAffectedRowsForTask("edit-tracks", [5], ["/m"], "72")).not.toThrow();
    });
});

describe("openRowTaskLog()", () => {
    afterEach(() => {
        delete window.htmx;
    });

    /** The log opens in the page's modal anchor, so a second open replaces it rather than adding a second modal. */
    it("opens the file's task log in the modal anchor", () => {
        window.htmx = {ajax: vi.fn()};
        expect(openRowTaskLog(fileRow(' data-row-status="failed" data-task-job-id="12"'))).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/task-log/12?media_file_id=34", {
            target: "#task-log-modal-anchor", swap: "innerHTML",
        });
    });

    it("opens nothing for a row with no job", () => {
        window.htmx = {ajax: vi.fn()};
        expect(openRowTaskLog(fileRow(' data-row-status="queued"'))).toBe(false);
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

// The task label

describe("the task label", () => {
    it("keeps the task's name for the label while the row has a task state", () => {
        const row = fileRow();
        applyRowStatus(row, "12", "queued", {label: "Edit Tracks"});
        expect(label()).toBe("Edit Tracks");
        applyRowStatus(row, "12", "idle");
        expect(label()).toBeUndefined();
    });

    it("pops when the run reaches the file", async () => {
        applyRowStatus(fileRow(), "12", "scanning", {label: "Edit Tracks"});
        await Promise.resolve();
        expect(isOpen()).toBe(true);
        expect(grid.store.get("34").laneLabelMs).toBe(1500);
    });

    it("stays shut while the run works through the file and leaves it unchanged", async () => {
        const row = fileRow(' data-row-status="queued" data-task-label="Edit Tracks" data-task-job-id="12"');
        renderRowLane(row);
        applyRowStatus(row, "12", "scanning");
        applyRowStatus(row, "12", "unchanged", {reason: "The tracks already match"});
        await Promise.resolve();
        expect(isOpen()).toBe(false);
        expect(label()).toBe("The tracks already match");
    });

    it.each([
        ["updated", "Converted MP4 to MKV"],
        ["completed", "Read MediaInfo"],
        ["blocked", "A file with that name already exists"],
    ])("says what the run did to the file it finished as %s", async (status, reason) => {
        const row = fileRow(' data-row-status="scanning" data-task-label="Convert to MKV" data-task-job-id="12"');
        renderRowLane(row);
        applyRowStatus(row, "12", status, {reason});
        await Promise.resolve();
        expect(isOpen()).toBe(true);
        expect(label()).toBe(reason);
    });

    it.each([
        ["Name taken", "Blocked. Convert to MKV could not change this file: Name taken."],
        ["", "Blocked. Convert to MKV could not change this file."],
    ])("starts the hover text of a blocked file with the word the task monitor uses", (reason, text) => {
        const row = fileRow(' data-row-status="scanning" data-task-label="Convert to MKV" data-task-job-id="12"');
        renderRowLane(row);
        applyRowStatus(row, "12", "blocked", {reason});
        expect(laneTooltipText(row)).toContain(text);
    });

    it("stays shut for a finished file the run says nothing about", async () => {
        const row = fileRow(' data-row-status="scanning" data-task-label="Convert to MKV" data-task-job-id="12"');
        renderRowLane(row);
        applyRowStatus(row, "12", "updated");
        await Promise.resolve();
        expect(isOpen()).toBe(false);
        expect(label()).toBe("Convert to MKV");
    });

    it("draws the task's own icon in every state a task draws", () => {
        const row = fileRow();
        const icon = () => grid.store.get("34").laneIcon;
        for (const status of ["queued", "scanning", "completed", "updated", "unchanged", "skipped", "no-op", "blocked", "deferred"]) {
            applyRowStatus(row, "12", status, {label: "Library Scan", icon: "fa-magnifying-glass"});
            expect(icon(), status).toBe("fa-magnifying-glass");
        }
        applyRowStatus(row, "13", "failed", {label: "Edit Tracks", icon: "fa-sliders"});
        expect(icon()).toBe("fa-sliders");
    });

    it("draws the state's glyph while the page does not know the run's task", () => {
        applyRowStatus(fileRow(), "12", "failed");
        expect(grid.store.get("34").laneIcon).toBeUndefined();
    });

    it("takes the icon from the run's progress when its result came first", () => {
        applyRowStatus(fileRow(), "12", "updated", {reason: "Converted MP4 to MKV"});
        expect(grid.store.get("34").laneIcon).toBeUndefined();
        nameRunOnRows("12", "Convert to MKV", "fa-file-video");
        expect(grid.store.get("34").laneIcon).toBe("fa-file-video");
    });

    it("pops when the run fails on the file", async () => {
        const row = fileRow(' data-row-status="scanning" data-task-label="Edit Tracks" data-task-job-id="12"');
        renderRowLane(row);
        applyRowStatus(row, "12", "failed");
        await Promise.resolve();
        expect(isOpen()).toBe(true);
    });

    it("pops on every row a launch queues", async () => {
        window.appState.taskDefinitions = [{key: "edit-tracks", label: "Edit Tracks"}];
        const row = fileRow(' data-row-status="completed" data-task-label="Edit Tracks" data-task-job-id="12"');
        queueRowStatus(row, "edit-tracks", "13");
        await Promise.resolve();
        expect(isOpen()).toBe(true);
    });

    it("stays shut for a task with no name", async () => {
        applyRowStatus(fileRow(), "12", "scanning");
        await Promise.resolve();
        expect(label()).toBeUndefined();
        expect(isOpen()).toBe(false);
    });
});

describe("deferred lane results", () => {
    it.each(["updated", "unchanged", "deferred"])("replaces a queued row with %s", (lane) => {
        const row = fileRow(' data-row-status="queued" data-task-job-id="12"');
        expect(applyRowStatus(row, "12", lane)).toBe(true);
        expect(row.getAttribute("data-row-status")).toBe(lane);
        expect(applyRowStatus(row, "12", "scanning")).toBe(false);
    });

    it("names the deferral cause, opens the task label and records the cause", async () => {
        const row = fileRow(' data-row-status="queued" data-task-label="Edit Tracks" data-task-job-id="42"');
        applyRowStatus(row, "42", "deferred", {reason: "modified 2 s ago"});
        expect(laneTooltipText(row)).toBe("Edit Tracks did not change this file: modified 2 s ago. Select to see what the task did.");
        await Promise.resolve();
        expect(isOpen()).toBe(true);
        expect(laneStateByFileId.get("34")?.reason).toBe("modified 2 s ago");
    });

    it("explains a deferral without a supplied reason", () => {
        const row = fileRow();
        applyRowStatus(row, "42", "deferred", {label: "Edit Tracks"});
        expect(laneTooltipText(row)).toBe("Edit Tracks put off this file because another program was using it. Select to see what the task did.");
    });
});

it("carries a file's result to the file a change replaced it with", () => {
    applyRowStatus(fileRow(), "42", "updated", {label: "Edit Tracks"});
    transferRowLane(34, [35]);
    expect(laneStateByFileId.get("35")).toEqual({status: "updated", jobId: "42", label: "Edit Tracks", icon: "", reason: ""});
});
