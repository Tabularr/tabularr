/**
 * Tests for row-status.js on the canvas grid, where a row is the grid's row store rather than
 * a `<tr>`: the lane state each event writes there, the task label, the card a chip opens,
 * the state a new grid takes back, and the rows a launch queues.
 *
 * Mirrors: web/assets/js/app/row-status.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {GridStore} from "../../web/assets/js/app/grid-store.js";

/** @type {any} */
let grid = null;
/** @type {Array<(grid: any) => void>} */
const binders = [];

vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
}));

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
const {requestJson} = await import("app/json-request");

const {
    applyRowStatus,
    initRowLaneActions,
    laneRowForFile,
    laneRowsForJob,
    laneStateByFileId,
    laneTooltipText,
    openRowTaskCard,
    pendingJobStatusMap,
    queueAffectedRowsForTask,
    transferRowLane,
} = await import("app/row-status");

/**
 * A grid holding these rows in order, with a real row store and the surface row-status uses.
 *
 * @param {Array<{id: number | string, kind?: string, attrs?: Record<string, unknown>}>} rows
 */
function fakeGrid(rows) {
    const held = rows.map((row) => ({kind: "file", attrs: {}, cells: [], ...row}));
    /** @type {Map<string, Set<(event: any) => void>>} */
    const handlers = new Map();
    /** @type {Set<(hover: any) => void>} */
    const hoverHandlers = new Set();
    return {
        store: new GridStore(() => {}),
        handlers,
        hoverHandlers,
        onHover(/** @type {(hover: any) => void} */ handler) {
            hoverHandlers.add(handler);
            return () => hoverHandlers.delete(handler);
        },
        indexOfId: (/** @type {number | string} */ id) => held.findIndex((row) => String(row.id) === String(id)),
        rowAt: (/** @type {number} */ index) => held[index] ?? null,
        cellRect: () => new DOMRect(10, 20, 62, 36),
        *heldRows() {
            yield* held;
        },
        on(/** @type {string} */ type, /** @type {(event: any) => void} */ handler) {
            const set = handlers.get(type) ?? new Set();
            set.add(handler);
            handlers.set(type, set);
            return () => set.delete(handler);
        },
    };
}

beforeEach(() => {
    // The clock stands still, because a label counts from now, and a busy machine lets time pass between two lines.
    vi.spyOn(performance, "now").mockReturnValue(60_000);
    laneStateByFileId.clear();
    pendingJobStatusMap.clear();
    document.body.innerHTML = "<div id=\"task-log-modal-anchor\"></div>";
});

afterEach(() => {
    vi.restoreAllMocks();
    grid = null;
    vi.unstubAllGlobals();
});

describe("a grid row's lane", () => {
    it("moves forward through the store and never back from a final state", () => {
        grid = fakeGrid([{id: 7}]);
        const row = /** @type {any} */ (laneRowForFile(7));
        expect(applyRowStatus(row, "41", "scanning")).toBe(true);
        expect(grid.store.get(7).lane).toBe("scanning");
        expect(applyRowStatus(row, "41", "updated")).toBe(true);
        expect(applyRowStatus(row, "41", "scanning")).toBe(false);
        expect(grid.store.get(7).lane).toBe("updated");
        expect(laneStateByFileId.get("7")?.status).toBe("updated");
    });

    it("takes state for a file the grid does not hold yet", () => {
        grid = fakeGrid([]);
        applyRowStatus(/** @type {any} */ (laneRowForFile(99)), "41", "failed");
        expect(grid.store.get(99).lane).toBe("failed");
    });

    it("names the task, keeps the name the label shows, and opens the label", async () => {
        grid = fakeGrid([{id: 7}]);
        const row = /** @type {any} */ (laneRowForFile(7));
        applyRowStatus(row, "41", "queued", {label: "Edit Tracks"});
        expect(grid.store.get(7)).toMatchObject({taskJobId: "41", taskLabel: "Edit Tracks", laneLabel: "Edit Tracks"});

        applyRowStatus(row, "41", "failed");
        await Promise.resolve();
        expect(grid.store.get(7).laneLabelAt).toBeGreaterThan(0);
        // The second change finds the label open from the first and keeps it open from now.
        expect(grid.store.get(7).laneLabelMs).toBe(1500);
    });

    it("reads the server's facts from the held row for the hover text", () => {
        grid = fakeGrid([{id: 7, attrs: {missing: true}}]);
        const row = /** @type {any} */ (laneRowForFile(7));
        applyRowStatus(row, "41", "failed", {label: "Edit Tracks"});
        expect(laneTooltipText(row)).toBe("Edit Tracks failed on this file. Select to see what the task did.\nMissing from disk. The file is not at its path.");
    });

    it("names an awaiting scan placeholder in the hover text", () => {
        grid = fakeGrid([{id: 7, attrs: {placeholder: true}}]);
        expect(laneTooltipText(/** @type {any} */ (laneRowForFile(7)))).toBe("Awaiting scan. The file is on disk and not in the library yet.");
    });

    it("lists a run's rows in table order", () => {
        grid = fakeGrid([{id: 1}, {id: 2}, {id: 3}]);
        for (const id of [3, 1, 2]) {
            applyRowStatus(/** @type {any} */ (laneRowForFile(id)), id === 2 ? "8" : "9", "scanning");
        }
        expect(laneRowsForJob("9").map((row) => row.getAttribute("data-row-id"))).toEqual(["1", "3"]);
    });
});

describe("live updates that open again", () => {
    /** @param {string} status */
    const jobAnswer = (status) => ({ok: true, status: 200, message: "", data: {ok: true, data: {job: {id: 41, status}}}});

    /**
     * The hub replays nothing a tab missed while its connection was down, so a run that ended then
     * left its rows queued or running for the life of the page.
     */
    it("asks about each run its rows still wait on, and settles the rows of one that ended", async () => {
        grid = fakeGrid([{id: 7}, {id: 8}, {id: 9}]);
        initRowLaneActions();
        applyRowStatus(/** @type {any} */ (laneRowForFile(7)), "41", "updated");
        applyRowStatus(/** @type {any} */ (laneRowForFile(8)), "41", "scanning");
        applyRowStatus(/** @type {any} */ (laneRowForFile(9)), "41", "queued");
        vi.mocked(requestJson).mockReset();
        vi.mocked(requestJson).mockResolvedValue(jobAnswer("completed"));

        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.waitFor(() => expect(grid.store.get(9).lane ?? "idle").toBe("idle"));
        expect(vi.mocked(requestJson).mock.calls).toEqual([["/ui/tasks/41", {cache: "no-store"}]]);
        expect([7, 8].map((id) => grid.store.get(id).lane)).toEqual(["updated", "completed"]);
    });

    it("leaves the rows of a run that still works as they are, and asks about no run that ended", async () => {
        grid = fakeGrid([{id: 7}, {id: 8}]);
        initRowLaneActions();
        applyRowStatus(/** @type {any} */ (laneRowForFile(7)), "41", "scanning");
        applyRowStatus(/** @type {any} */ (laneRowForFile(8)), "42", "updated");
        vi.mocked(requestJson).mockReset();
        vi.mocked(requestJson).mockResolvedValue(jobAnswer("running"));

        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledTimes(1));
        await Promise.resolve();
        expect(vi.mocked(requestJson).mock.calls[0][0]).toBe("/ui/tasks/41");
        expect(grid.store.get(7).lane).toBe("scanning");
    });
});

describe("a new grid", () => {
    it("takes back the task state its files had and opens the card of what the task did from a chip, not the task log", () => {
        grid = fakeGrid([{id: 5}]);
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "updated", {label: "Fix Subtitles"});

        grid = fakeGrid([{id: 5}]);
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});
        initRowLaneActions();
        binders.forEach((bind) => bind(grid));
        expect(grid.store.get(5)).toMatchObject({lane: "updated", taskJobId: "12", laneLabel: "Fix Subtitles"});

        let prevented = 0;
        const click = (/** @type {string} */ part) => grid.handlers.get("click")?.forEach((handler) => handler({
            part, row: grid.rowAt(0), index: 0, preventDefault: () => {
                prevented += 1;
            },
        }));
        click("checkbox");
        expect(ajax).not.toHaveBeenCalled();
        click("lane");
        expect(prevented).toBeGreaterThan(0);
        expect(ajax).not.toHaveBeenCalledWith("GET", expect.anything(), expect.objectContaining({target: "#task-log-modal-anchor"}));
        const card = document.querySelector("[data-task-file-card]");
        expect(card).not.toBeNull();
        expect(ajax).toHaveBeenLastCalledWith("GET", "/partials/task-file-card/12?media_file_id=5&lane=updated", {target: card, swap: "innerHTML"});
        expect(card?.classList.contains("popover--fixed")).toBe(true);
    });

    it("opens the task log from the card's Open the Task Log, and closes the card", () => {
        grid = fakeGrid([{id: 5}]);
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "failed", {label: "Edit Tracks"});
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});
        openRowTaskCard(/** @type {any} */ (laneRowForFile(5)), new DOMRect(10, 20, 62, 36));
        const card = /** @type {HTMLElement} */ (document.querySelector("[data-task-file-card]"));
        expect(ajax).toHaveBeenLastCalledWith("GET", "/partials/task-file-card/12?media_file_id=5&lane=failed", expect.anything());
        card.innerHTML = "<div class=\"task-file-card\"><button type=\"button\" data-task-file-card-log>Open the Task Log</button></div>";
        /** @type {HTMLElement} */ (card.querySelector("[data-task-file-card-log]")).click();
        expect(document.querySelector("[data-task-file-card]")).toBeNull();
        expect(ajax).toHaveBeenLastCalledWith("GET", "/partials/task-log/12?media_file_id=5", expect.objectContaining({target: "#task-log-modal-anchor"}));
    });

    it("says the card could not be read when its request fails or swaps nothing in, and keeps a card that arrived", async () => {
        grid = fakeGrid([{id: 5}]);
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "updated", {label: "Edit Tracks"});
        const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
        const card = () => /** @type {HTMLElement} */ (document.querySelector("[data-task-file-card]"));

        // A server error: htmx swaps nothing in and its promise still settles.
        vi.stubGlobal("htmx", {ajax: vi.fn(() => Promise.resolve())});
        openRowTaskCard(/** @type {any} */ (laneRowForFile(5)), new DOMRect(10, 20, 62, 36));
        await settle();
        expect(card().textContent).toContain("Tabularr could not read what this run did to the file.");

        // A request that never reached the server.
        vi.stubGlobal("htmx", {ajax: vi.fn(() => Promise.reject(new Error("offline")))});
        openRowTaskCard(/** @type {any} */ (laneRowForFile(5)), new DOMRect(10, 20, 62, 36));
        await settle();
        expect(card().textContent).toContain("Tabularr could not read what this run did to the file.");

        // A card that arrived stays as it is.
        vi.stubGlobal("htmx", {ajax: vi.fn((/** @type {string} */ _method, /** @type {string} */ _url, /** @type {{target: HTMLElement}} */ options) => {
            options.target.innerHTML = "<div class=\"task-file-card\">Renamed the file.</div>";
            return Promise.resolve();
        })});
        openRowTaskCard(/** @type {any} */ (laneRowForFile(5)), new DOMRect(10, 20, 62, 36));
        await settle();
        expect(card().textContent).toBe("Renamed the file.");
    });

    it("keeps one card open at a time", () => {
        grid = fakeGrid([{id: 5}, {id: 6}]);
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "updated");
        applyRowStatus(/** @type {any} */ (laneRowForFile(6)), "12", "blocked");
        vi.stubGlobal("htmx", {ajax: vi.fn()});
        openRowTaskCard(/** @type {any} */ (laneRowForFile(5)), new DOMRect(10, 20, 62, 36));
        openRowTaskCard(/** @type {any} */ (laneRowForFile(6)), new DOMRect(10, 56, 62, 36));
        const cards = document.querySelectorAll("[data-task-file-card]");
        expect(cards).toHaveLength(1);
        expect(/** @type {HTMLElement} */ (cards[0]).dataset.taskFileCard).toBe("6");
    });

    it("gives a replacement file the lane of the file it replaced", () => {
        grid = fakeGrid([{id: 5}, {id: 6}]);
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "updated");
        transferRowLane(5, [6]);
        expect(grid.store.get(6).lane).toBe("updated");
    });
});

describe("the task label on hover", () => {
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
    // Each test binds the lanes once more, so a hover can reach two handlers; the second one
    // finds the label the first opened and keeps it open from its own now.
    /** @param {any} hover */
    const rest = (hover) => grid.hoverHandlers.forEach((/** @type {(hover: any) => void} */ handler) => handler(hover));

    it("opens when the pointer comes to rest on a chip, and not on the checkbox or another column", async () => {
        grid = fakeGrid([{id: 5}]);
        initRowLaneActions();
        binders.forEach((bind) => bind(grid));
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "updated", {label: "Fix Subtitles"});
        await settle();
        grid.store.set(5, {laneLabelAt: undefined, laneLabelMs: undefined});
        const row = grid.rowAt(0);

        rest({index: 0, row, columnKey: "__select", part: "checkbox", act: null, tip: null});
        rest({index: 0, row, columnKey: "file.filename", part: null, act: null, tip: null});
        rest(null);
        await Promise.resolve();
        expect(grid.store.get(5).laneLabelAt).toBeUndefined();

        rest({index: 0, row, columnKey: "__select", part: "lane", act: null, tip: null});
        await Promise.resolve();
        expect(grid.store.get(5).laneLabelAt).toBeGreaterThan(0);
        expect(grid.store.get(5).laneLabelMs).toBe(1500);
    });

    it("keeps an open label open from now rather than growing it again, and opens a closed one", async () => {
        grid = fakeGrid([{id: 5}]);
        initRowLaneActions();
        binders.forEach((bind) => bind(grid));
        applyRowStatus(/** @type {any} */ (laneRowForFile(5)), "12", "updated", {label: "Fix Subtitles"});
        await settle();
        const now = performance.now();
        grid.store.set(5, {laneLabelAt: now - 1000, laneLabelMs: 1500});
        const row = grid.rowAt(0);
        rest({index: 0, row, columnKey: "__select", part: "lane", act: null, tip: null});
        await Promise.resolve();
        expect(grid.store.get(5).laneLabelAt).toBe(now - 1000);
        expect(grid.store.get(5).laneLabelMs).toBeGreaterThanOrEqual(2500);

        grid.store.set(5, {laneLabelAt: now - 5000, laneLabelMs: 1500});
        rest(null);
        rest({index: 0, row, columnKey: "__select", part: "lane", act: null, tip: null});
        await Promise.resolve();
        expect(grid.store.get(5).laneLabelAt).toBeGreaterThanOrEqual(now);
        expect(grid.store.get(5).laneLabelMs).toBe(1500);
    });

    it("leaves a row with no task label alone", async () => {
        grid = fakeGrid([{id: 5}]);
        initRowLaneActions();
        binders.forEach((bind) => bind(grid));
        rest({index: 0, row: grid.rowAt(0), columnKey: "__select", part: "lane", act: null, tip: null});
        await Promise.resolve();
        expect(grid.store.get(5).laneLabelAt).toBeUndefined();
    });
});

describe("a launch on the grid", () => {
    it("queues the held rows it names or holds under its folders, and no other", () => {
        grid = fakeGrid([
            {id: 1, attrs: {file_path: "/tv/a/1.mkv"}},
            {id: 2, attrs: {file_path: "/tv/b/2.mkv"}},
            {id: 3, attrs: {file_path: "/tv/a/sub/3.mkv"}},
        ]);
        queueAffectedRowsForTask("edit_tracks", [2, 500], ["/tv/a"], "77");
        expect([1, 2, 3, 500].map((id) => grid.store.get(id).lane ?? null)).toEqual(["queued", "queued", "queued", null]);
        expect(grid.store.get(2).taskJobId).toBe("77");
    });
});
