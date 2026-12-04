import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {Array<(grid: any) => void>} */
const builders = [];
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/media-grid", () => ({onMediaGrid: (/** @type {(grid: any) => void} */ bind) => builders.push(bind), getMediaGrid: () => null}));

const {requestJson} = await import("app/json-request");
const {installTitleLanes, laneOfTitle, resetTitleLanesForTests} = await import("../../web/assets/js/app/title-lanes.js");
installTitleLanes();
const bind = builders[builders.length - 1];

/**
 * A grid with a store of the file states a test sets.
 *
 * @param {string} [view]
 */
function makeGrid(view = "posters") {
    const controller = new AbortController();
    const shell = document.createElement("div");
    shell.dataset.view = view;
    const states = new Map();
    const grid = {
        shell,
        signal: controller.signal,
        invalidate: vi.fn(),
        store: {entries: () => states.entries(), onChange: () => {}},
    };
    return {
        grid,
        controller,
        /**
         * @param {number | string} id
         * @param {string} status
         * @param {string} [icon]
         */
        set(id, status, icon = undefined) {
            states.set(String(id), {lane: status, laneIcon: icon});
            grid.store.onChange();
        },
    };
}

/** @param {Record<string, string>} folders */
const answer = (folders) => vi.mocked(requestJson).mockResolvedValue(/** @type {any} */ ({ok: true, data: {data: {folders}}}));

beforeEach(() => {
    vi.useFakeTimers();
    vi.mocked(requestJson).mockReset();
    resetTitleLanesForTests();
});

afterEach(() => vi.useRealTimers());

describe("title lanes", () => {
    it("asks again later for files whose request failed, rather than placing them in no title", async () => {
        const {grid, set} = makeGrid();
        vi.mocked(requestJson).mockResolvedValueOnce(/** @type {any} */ ({ok: false, status: 503, message: "busy"}));
        answer({1: "/m/A"});
        bind(grid);
        set(1, "failed");
        await vi.advanceTimersByTimeAsync(1000);
        expect(requestJson).toHaveBeenCalledTimes(1);
        expect(laneOfTitle(/** @type {any} */ (grid), "/m/A")).toBeNull();

        await vi.advanceTimersByTimeAsync(3000);

        expect(requestJson).toHaveBeenCalledTimes(2);
        expect(laneOfTitle(/** @type {any} */ (grid), "/m/A")?.state).toBe("failed");
    });

    it("waits longer after each failure in a row", async () => {
        const {grid, set} = makeGrid();
        vi.mocked(requestJson).mockResolvedValue(/** @type {any} */ ({ok: false, status: 0, message: "offline"}));
        bind(grid);
        set(1, "failed");
        await vi.advanceTimersByTimeAsync(20000);

        expect(vi.mocked(requestJson).mock.calls.length).toBeLessThanOrEqual(5);
        expect(vi.mocked(requestJson).mock.calls.length).toBeGreaterThanOrEqual(3);
    });

    it("shows a title the highest state of its files, from one request for a burst", async () => {
        const {grid, set} = makeGrid();
        answer({1: "/m/A", 2: "/m/A", 3: "/m/B"});
        bind(grid);
        set(1, "updated");
        set(2, "scanning");
        set(3, "queued");
        set(4, "failed");
        await vi.advanceTimersByTimeAsync(1000);

        expect(requestJson).toHaveBeenCalledTimes(1);
        expect(requestJson).toHaveBeenCalledWith("/ui/media/title-folders", {json: {files: [1, 2, 3, 4]}});
        expect(laneOfTitle(/** @type {any} */ (grid), "/m/A")?.state).toBe("running");
        expect(laneOfTitle(/** @type {any} */ (grid), "/m/B")?.state).toBe("queued");
        expect(laneOfTitle(/** @type {any} */ (grid), "/m/C")).toBeNull();
    });

    it("shows the icon of the task whose result it shows", async () => {
        const {grid, set} = makeGrid();
        answer({1: "/m/A", 2: "/m/A"});
        bind(grid);
        set(1, "unchanged", "fa-tags");
        set(2, "updated", "fa-film");
        await vi.advanceTimersByTimeAsync(1000);
        expect(laneOfTitle(/** @type {any} */ (grid), "/m/A")).toEqual({state: "updated", files: 2, icon: "fa-film"});
    });

    it("asks for a file once, though it belongs to no title", async () => {
        const {grid, set} = makeGrid();
        answer({});
        bind(grid);
        set(9, "queued");
        await vi.advanceTimersByTimeAsync(1000);
        set(9, "scanning");
        await vi.advanceTimersByTimeAsync(1000);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    it("asks for at most the server's limit at a time", async () => {
        const {grid, set} = makeGrid();
        answer({});
        bind(grid);
        for (let id = 1; id <= 700; id++) {
            set(id, "queued");
        }
        await vi.advanceTimersByTimeAsync(2000);
        expect(vi.mocked(requestJson).mock.calls.map((call) => /** @type {any} */ (call[1]).json.files.length)).toEqual([500, 200]);
    });

    it("asks for nothing in another view or after the grid goes", async () => {
        const other = makeGrid("folder");
        bind(other.grid);
        other.set(1, "queued");
        const gone = makeGrid();
        bind(gone.grid);
        gone.set(1, "queued");
        gone.controller.abort();
        await vi.advanceTimersByTimeAsync(1000);
        expect(requestJson).not.toHaveBeenCalled();
        expect(laneOfTitle(/** @type {any} */ (gone.grid), "/m/A")).toBeNull();
    });
});
