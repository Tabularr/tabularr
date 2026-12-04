/**
 * Tests for folder-task-totals.js on the canvas grid, whose folder rows are the rows it holds
 * and whose totals are badges in its row store.
 *
 * Mirrors: web/assets/js/app/folder-task-totals.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {GridStore} from "../../web/assets/js/app/grid-store.js";

/** @type {any} */
let grid = null;
/** @type {Array<(grid: any) => void>} */
const binders = [];

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/media-grid", () => ({
    getMediaGrid: () => grid,
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
}));

const {requestJson} = await import("app/json-request");
const {initFolderTaskTotals, trackFolderTaskJob, trackedJobs} = await import("app/folder-task-totals");

/** @param {string[]} paths */
function fakeGrid(paths) {
    const held = paths.map((path) => ({id: path, kind: "folder", attrs: {path}, cells: [""]}));
    /** @type {Array<(rows: any[]) => void>} */
    const rowHandlers = [];
    return {
        store: new GridStore(() => {}),
        held,
        rowHandlers,
        *heldRows() {
            yield* held;
        },
        onRows(/** @type {(rows: any[]) => void} */ handler) {
            rowHandlers.push(handler);
            return () => {};
        },
    };
}

/** @param {Record<string, {total: number, finished: number, failed: number}>} folders */
const answer = (folders) => ({ok: true, status: 200, message: "", data: {ok: true, data: {task_label: "Edit Tracks", active: true, too_large: false, holds_files: true, folders}}});

describe("folder task totals on the grid", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.mocked(requestJson).mockReset();
        document.body.innerHTML = "<input id=\"view-mode\" value=\"folder\">";
    });

    afterEach(() => {
        for (const id of [...trackedJobs.keys()]) {
            clearTimeout(/** @type {any} */ (trackedJobs.get(id)).timer);
            trackedJobs.delete(id);
        }
        grid = null;
        vi.useRealTimers();
    });

    it("asks for the held folders and gives each a badge in the store", async () => {
        grid = fakeGrid(["/tv/A", "/tv/B"]);
        vi.mocked(requestJson).mockResolvedValue(answer({"/tv/A": {total: 4, finished: 1, failed: 0}}));
        trackFolderTaskJob("7");
        await vi.advanceTimersByTimeAsync(0);

        expect(vi.mocked(requestJson).mock.calls[0][1]).toEqual({json: {folders: ["/tv/A", "/tv/B"], subtree: false}});
        expect(grid.store.get("/tv/A").badge).toContain("Edit Tracks 1 of 4");
        expect(grid.store.get("/tv/A").badge).toContain("data-folder-task-total");
        expect(grid.store.get("/tv/B").badge).toBeUndefined();
    });

    it("shows the totals on a new grid and on the folders each block brings", async () => {
        grid = fakeGrid(["/tv/A"]);
        vi.mocked(requestJson).mockResolvedValue(answer({"/tv/A": {total: 2, finished: 2, failed: 0}, "/tv/C": {total: 1, finished: 0, failed: 1}}));
        trackFolderTaskJob("8");
        await vi.advanceTimersByTimeAsync(0);

        grid = fakeGrid(["/tv/A"]);
        initFolderTaskTotals();
        binders.forEach((bind) => bind(grid));
        expect(grid.store.get("/tv/A").badge).toContain("Edit Tracks 2 of 2");

        const arrived = {id: "/tv/C", kind: "folder", attrs: {}, cells: [""]};
        grid.held.push(arrived);
        grid.rowHandlers.forEach((/** @type {(rows: any[]) => void} */ handler) => handler([arrived]));
        await vi.advanceTimersByTimeAsync(2000);
        expect(vi.mocked(requestJson).mock.calls.at(-1)?.[1]).toEqual({json: {folders: ["/tv/A", "/tv/C"], subtree: false}});
        expect(grid.store.get("/tv/C").badge).toContain("1 failed");
    });
});
