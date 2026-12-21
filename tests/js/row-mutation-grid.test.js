/**
 * Tests for row-mutation.js on the canvas grid: which changes fetch a row, which reload the
 * visible blocks, the flash a changed row shows, the filter match a fresh row keeps, and the
 * selection and lane a replacement file takes over.
 *
 * Mirrors: web/assets/js/app/row-mutation.js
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
vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=flat&sort=filename")}));
vi.mock("app/table-layout", () => ({fetchTableIfScanningOverlayShown: () => false, fetchTableIfRowsArrivedUnderEmptyOverlay: () => false}));
vi.mock("app/row-selection", () => ({syncMasterCheckbox: vi.fn()}));

const removeRows = vi.fn();
vi.mock("app/grid-removal", async (importOriginal) => ({...await importOriginal(), removeRows: (/** @type {any[]} */ ...args) => removeRows(...args)}));
/** The runs whose totals the folder rows show. @type {Set<number>} */
const shownRuns = new Set();
vi.mock("app/folder-task-totals", () => ({runShowsFolderTotals: (/** @type {number} */ run) => shownRuns.has(run)}));

const {requestJson} = await import("app/json-request");
const {resetGridPendingForTests, settleRun} = await import("app/grid-pending");
const {appState} = await import("app/state");
const {applyRowStatus, laneRowForFile, laneStateByFileId} = await import("app/row-status");
const {carryGridFilterMatch, handleRowMutation, initGridRowMutations, refreshActiveTaskResultRows} = await import("app/row-mutation");

/**
 * A grid of rows 1000 and up, of which `visible` from the top are on screen.
 *
 * @param {number} total
 * @param {number} visible
 */
function fakeGrid(total, visible) {
    const rows = Array.from({length: total}, (_, index) => ({id: 1000 + index, kind: "file", attrs: {}, cells: []}));
    /** @type {Array<(rows: any[]) => void>} */
    const rowHandlers = [];
    return {
        rows,
        rowHandlers,
        focusedId: null,
        store: new GridStore(() => {}),
        visibleRange: () => ({first: 0, count: visible}),
        rowAt: (/** @type {number} */ index) => rows[index] ?? null,
        indexOfId: (/** @type {number | string} */ id) => rows.findIndex((row) => String(row.id) === String(id)),
        *heldRows() {
            yield* rows;
        },
        reload: vi.fn(),
        pending: new Map(),
        setPending: vi.fn(),
        signal: new AbortController().signal,
        refreshRows: vi.fn(),
        replaceRow: vi.fn((/** @type {any} */ row) => {
            const index = rows.findIndex((held) => held.id === row.id);
            rows[index] = row;
            return index >= 0;
        }),
        onRows(/** @type {(rows: any[]) => void} */ handler) {
            rowHandlers.push(handler);
            return () => {};
        },
    };
}

/** @param {number} id @param {Record<string, unknown>} [attrs] */
const answer = (id, attrs = {}) => ({ok: true, status: 200, message: "", data: {ok: true, data: {id, row: {id, kind: "file", attrs, cells: ["fresh"]}}}});

beforeEach(() => {
    vi.useFakeTimers();
    vi.mocked(requestJson).mockReset();
    removeRows.mockClear();
    shownRuns.clear();
    resetGridPendingForTests();
    appState.selectedRowIds.clear();
    appState.selectedFileIdToPath.clear();
    laneStateByFileId.clear();
    document.body.innerHTML = "";
});

afterEach(() => {
    grid = null;
    vi.useRealTimers();
});

describe("live updates on the grid", () => {
    it("tells an open dialog that counts files that rows changed, with or without a grid", () => {
        const heard = vi.fn();
        document.addEventListener("media-rows-changed", heard);
        handleRowMutation({action: "remove", media_file_id: 1003, media_file_ids: [], old_media_file_id: null});
        document.removeEventListener("media-rows-changed", heard);

        expect(heard).toHaveBeenCalledTimes(1);
    });

    it("fetches a changed row on screen, swaps it in and flashes it", async () => {
        grid = fakeGrid(100, 20);
        vi.mocked(requestJson).mockResolvedValue(answer(1003));
        handleRowMutation({action: "replace", media_file_id: 1003, media_file_ids: [], old_media_file_id: null});
        expect(requestJson).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(150);

        expect(vi.mocked(requestJson).mock.calls[0][0]).toBe("/ui/media/rows/1003?view=flat&sort=filename");
        expect(grid.rows[3].cells).toEqual(["fresh"]);
        expect(grid.store.get(1003).flashAt).toBeGreaterThan(0);
        expect(grid.reload).not.toHaveBeenCalled();
    });

    it("refreshes a held row off screen without fetching it, and ignores a row it does not hold", async () => {
        grid = fakeGrid(100, 20);
        handleRowMutation({action: "replace", media_file_id: 1050, media_file_ids: [], old_media_file_id: null});
        handleRowMutation({action: "replace", media_file_id: 9999, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(requestJson).not.toHaveBeenCalled();
        expect(grid.refreshRows).toHaveBeenCalledWith([1050]);
    });

    it("reloads once for a burst of rows on screen, and flashes them as they arrive", async () => {
        grid = fakeGrid(4000, 30);
        for (let id = 1000; id < 1300; id++) {
            handleRowMutation({action: "replace", media_file_id: id, media_file_ids: [], old_media_file_id: null});
        }
        await vi.advanceTimersByTimeAsync(150);
        expect(requestJson).not.toHaveBeenCalled();
        expect(grid.reload).toHaveBeenCalledTimes(1);

        initGridRowMutations();
        binders.forEach((bind) => bind(grid));
        grid.rowHandlers.forEach((/** @type {(rows: any[]) => void} */ handler) => handler(grid.rows.slice(0, 40)));
        expect(grid.store.get(1005).flashAt).toBeGreaterThan(0);
        expect(grid.store.get(1035).flashAt).toBeUndefined();
    });

    /** A scan past its per-file threshold refreshes thousands of rows with one event. */
    it("refreshes the rows a bulk update names, on screen and held, and gives no row a task state", async () => {
        grid = fakeGrid(100, 20);
        applyRowStatus(/** @type {any} */ (laneRowForFile(1004)), "42", "updated", {label: "Extract Audio"});
        vi.mocked(requestJson).mockImplementation(async (url) => answer(Number(String(url).split("/").pop()?.split("?")[0])));
        handleRowMutation({action: "replace_many", media_file_id: 0, media_file_ids: [1003, 1004, 1050, 9999], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);

        expect(vi.mocked(requestJson).mock.calls.map(([url]) => url)).toEqual(["/ui/media/rows/1003?view=flat&sort=filename", "/ui/media/rows/1004?view=flat&sort=filename"]);
        expect([grid.rows[3].cells, grid.rows[4].cells]).toEqual([["fresh"], ["fresh"]]);
        expect(grid.refreshRows).toHaveBeenCalledWith([1050]);
        expect([1003, 1004, 1050].map((id) => grid.store.get(id).lane ?? null)).toEqual([null, "updated", null]);
        expect(grid.store.get(1004)).toMatchObject({taskJobId: "42", taskLabel: "Extract Audio"});
    });

    it("reloads once for a bulk update of many rows on screen", async () => {
        grid = fakeGrid(100, 20);
        handleRowMutation({action: "replace_many", media_file_id: 0, media_file_ids: grid.rows.map((/** @type {any} */ row) => row.id), old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(requestJson).not.toHaveBeenCalled();
        expect(grid.reload).toHaveBeenCalledTimes(1);
    });

    it("keeps the place for rows that come as for rows that go, with one change of the table", async () => {
        grid = fakeGrid(100, 20);
        handleRowMutation({action: "insert", media_file_id: 2000, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).not.toHaveBeenCalled();
        expect(removeRows).toHaveBeenCalledTimes(1);
        expect(removeRows).toHaveBeenCalledWith(grid, {files: [], folders: new Set()});
    });

    it("reloads for a row that goes without a word of its folder, keeping a context menu's row in place", async () => {
        grid = fakeGrid(100, 20);
        grid.focusedId = "1004";
        document.body.innerHTML = "<div class=\"ctx-menu\"></div>";
        handleRowMutation({action: "remove", media_file_id: 1001, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(1);
        expect(grid.reload).toHaveBeenCalledWith({anchor: "1004"});
    });

    /** A scan past its per-file threshold announces the files it adds thousands at a time. */
    it("reloads once for a batch of added rows, and flashes the ones that arrive", async () => {
        grid = fakeGrid(100, 20);
        const added = Array.from({length: 5000}, (_, index) => 1000 + index);
        handleRowMutation({action: "insert_many", media_file_id: 0, media_file_ids: added, old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(requestJson).not.toHaveBeenCalled();
        expect(removeRows).toHaveBeenCalledTimes(1);

        initGridRowMutations();
        binders.forEach((bind) => bind(grid));
        grid.rowHandlers.forEach((/** @type {(rows: any[]) => void} */ handler) => handler(grid.rows.slice(0, 40)));
        expect(grid.store.get(1005).flashAt).toBeGreaterThan(0);
    });

    it("moves the selection and the lane to the file that replaced a selected one", async () => {
        grid = fakeGrid(100, 20);
        appState.selectedRowIds.add(1002);
        laneStateByFileId.set("1002", {status: "updated", jobId: "5", label: "Edit Tracks", reason: ""});
        handleRowMutation({action: "add_remove", media_file_id: 3000, media_file_ids: [], old_media_file_id: 1002});
        await vi.advanceTimersByTimeAsync(150);
        expect(appState.selectedRowIds.has(3000)).toBe(true);
        expect(appState.selectedRowIds.has(1002)).toBe(false);
        expect(grid.store.get(3000).lane).toBe("updated");
        expect(grid.reload).toHaveBeenCalledTimes(1);
    });

    it("reloads when a fetched row is gone or its filter match changed", async () => {
        grid = fakeGrid(100, 20);
        grid.rows[2].attrs = {filter_match: true};
        vi.mocked(requestJson)
            .mockResolvedValueOnce({ok: true, status: 200, message: "", data: {ok: true, data: {id: 1001, row: null}}})
            .mockResolvedValueOnce(answer(1002, {filter_match: false}));
        handleRowMutation({action: "replace", media_file_id: 1001, media_file_ids: [], old_media_file_id: null});
        handleRowMutation({action: "replace", media_file_id: 1002, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.replaceRow).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(1);
    });

    it("keeps a row the request could not load", async () => {
        grid = fakeGrid(100, 20);
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 500, message: "failed", data: null});
        handleRowMutation({action: "replace", media_file_id: 1003, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(300);
        expect(grid.replaceRow).not.toHaveBeenCalled();
        expect(grid.reload).not.toHaveBeenCalled();
    });

    it("asks for at most four rows at once", async () => {
        grid = fakeGrid(100, 20);
        /** @type {Array<() => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation((url) => new Promise((done) => {
            const id = Number(String(url).split("/").pop()?.split("?")[0]);
            answers.push(() => done(answer(id)));
        }));
        for (let id = 1000; id < 1006; id++) {
            handleRowMutation({action: "replace", media_file_id: id, media_file_ids: [], old_media_file_id: null});
        }
        await vi.advanceTimersByTimeAsync(150);
        expect(requestJson).toHaveBeenCalledTimes(4);
        answers[0]();
        await vi.advanceTimersByTimeAsync(0);
        expect(requestJson).toHaveBeenCalledTimes(5);
        answers.slice(1).forEach((done) => done());
        await vi.advanceTimersByTimeAsync(0);
        answers.slice(5).forEach((done) => done());
        await vi.advanceTimersByTimeAsync(0);
    });

    it("gives a row request a deadline, so one that never answers frees its place", async () => {
        grid = fakeGrid(100, 20);
        /** @type {AbortSignal[]} */
        const signals = [];
        vi.mocked(requestJson).mockImplementation((url, options) => new Promise((done) => {
            signals.push(/** @type {AbortSignal} */ (options?.signal));
            options?.signal?.addEventListener("abort", () => done({ok: false, status: 0, message: "aborted", data: null}));
        }));
        handleRowMutation({action: "replace", media_file_id: 1003, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(signals[0].aborted).toBe(false);
        await vi.advanceTimersByTimeAsync(45000);
        expect(signals[0].aborted).toBe(true);
    });
});

describe("carryGridFilterMatch()", () => {
    /** @param {Record<string, unknown>} attrs */
    const row = (attrs) => ({id: 1, kind: /** @type {"file"} */ ("file"), attrs, cells: []});

    it("keeps the old mark when the fresh row has none", () => {
        const fresh = row({filter_match: null});
        expect(carryGridFilterMatch(row({filter_match: true}), fresh)).toBe(0);
        expect(fresh.attrs.filter_match).toBe(true);
    });

    it("marks a row that matched and no longer does, and counts one match fewer", () => {
        const fresh = row({filter_match: false});
        expect(carryGridFilterMatch(row({filter_match: true}), fresh)).toBe(-1);
        expect(fresh.attrs.filter_stopped).toBe(true);
    });

    it("leaves a row no filter judges alone", () => {
        expect(carryGridFilterMatch(row({}), row({filter_match: true}))).toBe(0);
    });
});

describe("a task result view on the grid", () => {
    it("refreshes the held rows of the run it shows, and nothing for another run", async () => {
        grid = fakeGrid(100, 20);
        document.body.innerHTML = "<input id=\"task-result-job-id\" value=\"46\">";
        vi.mocked(requestJson).mockImplementation((url) => Promise.resolve(answer(Number(String(url).split("/").pop()?.split("?")[0]))));

        expect(refreshActiveTaskResultRows(47, [1001])).toBe(0);
        expect(refreshActiveTaskResultRows(46, [1001, 1002, 9999])).toBe(2);
        await vi.advanceTimersByTimeAsync(150);
        expect(vi.mocked(requestJson).mock.calls.map(([url]) => String(url).split("?")[0])).toEqual(["/ui/media/rows/1001", "/ui/media/rows/1002"]);
        expect(grid.rows[1].cells).toEqual(["fresh"]);
    });
});

describe("live updates on a list grid", () => {
    /** A tree view's list grid, whose holder lists its rows again itself. */
    function listGrid() {
        const fake = /** @type {any} */ (fakeGrid(30, 20));
        fake.listMode = true;
        return fake;
    }

    it("hands the changed rows to the list's holder and fetches none of them", async () => {
        grid = listGrid();
        handleRowMutation({action: "replace", media_file_id: 1003, media_file_ids: [], old_media_file_id: null});
        handleRowMutation({action: "replace", media_file_id: 1025, media_file_ids: [], old_media_file_id: null});
        handleRowMutation({action: "replace", media_file_id: 9999, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);

        expect(requestJson).not.toHaveBeenCalled();
        expect(grid.replaceRow).not.toHaveBeenCalled();
        expect(grid.refreshRows).toHaveBeenCalledTimes(1);
        expect(grid.refreshRows.mock.calls[0][0].map(String).sort()).toEqual(["1003", "1025"]);
        expect(grid.reload).not.toHaveBeenCalled();

        // The fresh copies flash as the holder hands them over.
        initGridRowMutations();
        binders.forEach((bind) => bind(grid));
        grid.rowHandlers.forEach((/** @type {(rows: any[]) => void} */ handler) => handler([{id: 1003, kind: "file", attrs: {}, cells: []}]));
        expect(grid.store.get(1003).flashAt).toBeGreaterThan(0);
    });

    it("lists a removed or replaced row's folder again, and reloads for a row that came", async () => {
        grid = listGrid();
        handleRowMutation({action: "remove", media_file_id: 1004, media_file_ids: [], old_media_file_id: null});
        handleRowMutation({action: "add_remove", media_file_id: 5000, media_file_ids: [], old_media_file_id: 1005});
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.refreshRows.mock.calls[0][0].map(String).sort()).toEqual(["1004", "1005"]);
        expect(grid.reload).not.toHaveBeenCalled();

        handleRowMutation({action: "insert", media_file_id: 5001, media_file_ids: [], old_media_file_id: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(1);
    });
});

describe("live updates that open again", () => {
    /**
     * The hub replays nothing a tab missed while its connection was down, so a rename that ended
     * then sent its row changes to nobody, and the table kept the files' old names until it was
     * loaded again.
     */
    it("reads the rows on screen again each time live updates open, keeping the place", async () => {
        grid = fakeGrid(100, 20);
        grid.focusedId = "1004";
        document.body.innerHTML = "<div class=\"ctx-menu\"></div>";
        initGridRowMutations();
        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(1);
        expect(grid.reload).toHaveBeenCalledWith({anchor: "1004"});

        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(2);
    });

    it("has the holder of a list grid list its rows again when live updates open", async () => {
        grid = /** @type {any} */ (fakeGrid(30, 20));
        grid.listMode = true;
        initGridRowMutations();
        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(1);
    });

    it("reads nothing when live updates open on a page with no table", async () => {
        initGridRowMutations();
        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(150);
        expect(requestJson).not.toHaveBeenCalled();
    });

    /**
     * A page's first block comes in its own HTML, which the server read before the tab's topics
     * reached the hub, and live updates open before the grid is built from it.
     */
    it("reads the rows again once the grid is built when live updates opened before it", async () => {
        binders.length = 0;
        initGridRowMutations();
        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        await vi.advanceTimersByTimeAsync(150);
        grid = fakeGrid(100, 20);
        binders.forEach((bind) => bind(grid));
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).toHaveBeenCalledTimes(1);

        // The next grid comes from a request sent while live updates are open, so it is current.
        grid = fakeGrid(100, 20);
        binders.forEach((bind) => bind(grid));
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.reload).not.toHaveBeenCalled();
    });
});

describe("files that left their folder", () => {
    /** A file that a run took out of /m/A, to `arrived` or out of every library. */
    const leave = (/** @type {number} */ id, /** @type {{run?: number, arrived?: string}} */ {run = 41, arrived = ""} = {}) => handleRowMutation(arrived === ""
        ? {action: "remove", media_file_id: id, media_file_ids: [], old_media_file_id: null, task_job_id: run, left_folder: "/m/A", new_folder: null}
        : {action: "add_remove", media_file_id: id + 5000, media_file_ids: [], old_media_file_id: id, task_job_id: run, left_folder: "/m/A", new_folder: arrived});

    /** What the one change that took rows out names. */
    const taken = () => {
        expect(removeRows).toHaveBeenCalledTimes(1);
        const {files, folders} = removeRows.mock.calls[0][1];

        return {files: [...files].map(String).sort(), folders: [...folders].sort()};
    };

    function folderGrid() {
        const fake = /** @type {any} */ (fakeGrid(10, 10));
        fake.rows.unshift({id: "/m/A", kind: "folder", attrs: {}, cells: []});

        return fake;
    }

    it("keeps the folder until the run ends while its row shows how far the run is, and takes the files' rows out", async () => {
        grid = folderGrid();
        shownRuns.add(41);
        leave(1000);
        leave(1001, {arrived: "/m/B"});
        await vi.advanceTimersByTimeAsync(150);
        expect(grid.setPending).toHaveBeenCalledWith([["1000", {remove: true}], ["1001", {remove: true}]]);
        expect(grid.reload).not.toHaveBeenCalled();
        expect(removeRows).not.toHaveBeenCalled();

        settleRun(41);
        expect(taken().folders).toEqual(["/m/A", "/m/B"]);
    });

    it("waits with every later change of a run that waits, also of a folder the grid does not hold", async () => {
        grid = folderGrid();
        shownRuns.add(41);
        leave(1000);
        await vi.advanceTimersByTimeAsync(150);
        handleRowMutation({action: "remove", media_file_id: 9000, media_file_ids: [], old_media_file_id: null, task_job_id: 41, left_folder: "/m/Z", new_folder: null});
        await vi.advanceTimersByTimeAsync(150);
        expect(removeRows).not.toHaveBeenCalled();
        settleRun(41);
        expect(taken().folders).toEqual(["/m/A", "/m/Z"]);
    });

    it("takes the folder out at once for a run that shows no total, and for a library scan", async () => {
        grid = folderGrid();
        leave(1000);
        leave(1001, {run: 0});
        await vi.advanceTimersByTimeAsync(150);
        expect(taken()).toEqual({files: ["1000", "1001"], folders: ["/m/A"]});
        expect(grid.reload).not.toHaveBeenCalled();
    });

    it("shows what a run brings at once on a table that holds none of the folders it empties", async () => {
        grid = fakeGrid(10, 10);
        shownRuns.add(41);
        leave(9000, {arrived: "/m/B"});
        await vi.advanceTimersByTimeAsync(150);
        expect(taken()).toEqual({files: ["9000"], folders: ["/m/A", "/m/B"]});
    });

    it("tells the media panel the folders that files left, with the folders above them", async () => {
        grid = folderGrid();
        const heard = vi.fn();
        document.addEventListener("media-rows-redrawn", heard);
        leave(1000, {arrived: "/m/B"});
        await vi.advanceTimersByTimeAsync(150);
        document.removeEventListener("media-rows-redrawn", heard);
        expect([...heard.mock.calls[0][0].detail.leftFolders]).toEqual(["/m/A", "/m"]);
    });

    it("has the tree list the folders of a move again, and no reload", async () => {
        grid = folderGrid();
        grid.listMode = true;
        leave(1000, {arrived: "/m/B"});
        await vi.advanceTimersByTimeAsync(150);
        expect(taken()).toEqual({files: ["1000"], folders: ["/m/A", "/m/B"]});
        expect(grid.refreshRows).not.toHaveBeenCalled();
    });
});

describe("the rows a burst drew again, for the media panel", () => {
    /** @returns {{heard: any[], stop: () => void}} */
    function listen() {
        /** @type {any[]} */
        const heard = [];
        const listener = (/** @type {Event} */ event) => heard.push(/** @type {CustomEvent} */ (event).detail);
        document.addEventListener("media-rows-redrawn", listener);
        return {heard, stop: () => document.removeEventListener("media-rows-redrawn", listener)};
    }

    it("names every row a burst changed, once for the burst, however many rows it holds", async () => {
        grid = fakeGrid(4000, 30);
        const {heard, stop} = listen();
        handleRowMutation({action: "replace", media_file_id: 1003, media_file_ids: [], old_media_file_id: null});
        handleRowMutation({action: "replace_many", media_file_id: 0, media_file_ids: Array.from({length: 3000}, (_, index) => 1000 + index), old_media_file_id: null});
        handleRowMutation({action: "remove", media_file_id: 9000, media_file_ids: [], old_media_file_id: null});
        expect(heard).toEqual([]);
        await vi.advanceTimersByTimeAsync(150);
        stop();

        expect(heard).toHaveLength(1);
        expect(heard[0].ids.size).toBe(3001);
        expect(heard[0].ids.has(1003)).toBe(true);
        expect(heard[0].ids.has(9000)).toBe(true);
        expect(heard[0].replacedBy.size).toBe(0);
    });

    it("names the file that replaced another, on the canvas grid and on a list grid", async () => {
        grid = fakeGrid(100, 20);
        const {heard, stop} = listen();
        handleRowMutation({action: "add_remove", media_file_id: 5000, media_file_ids: [], old_media_file_id: 1005});
        await vi.advanceTimersByTimeAsync(150);
        grid = {...fakeGrid(100, 20), listMode: true};
        handleRowMutation({action: "add_remove_many", media_file_id: 0, media_file_ids: [6000, 6001], old_media_file_id: 1006});
        await vi.advanceTimersByTimeAsync(150);
        stop();

        expect(heard).toHaveLength(2);
        expect(heard[0].replacedBy.get(1005)).toBe(5000);
        expect(heard[0].ids.has(1005)).toBe(true);
        expect(heard[1].replacedBy.get(1006)).toBe(6000);
    });
});
