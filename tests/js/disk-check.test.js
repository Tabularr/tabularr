/**
 * Tests for disk-check.js: Check Files on Disk asks about the rows in view once scrolling rests,
 * keeps each answer until it ages out or a scan finishes, lets a check the reader scrolled away
 * from finish and keeps its answers too, and marks the lane and a missing folder's cell.
 *
 * The grid is a stand-in holding rows in view order and recording its redraws. The request is
 * a stand-in too, which records each body and answers when the test says so.
 *
 * Mirrors: web/assets/js/app/disk-check.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {Array<(grid: any) => void>} */
const binders = [];

vi.mock("app/media-grid", () => ({
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        binders.push(bind);
        return () => {};
    },
}));

/** @type {Array<{body: any, signal: AbortSignal, settle: (result: any) => void}>} */
let requests = [];

vi.mock("app/json-request", () => ({
    requestJson: (/** @type {string} */ url, /** @type {any} */ options) => new Promise((settle) => {
        const request = {url, body: options.json, signal: options.signal, settle};
        requests.push(request);
        options.signal?.addEventListener("abort", () => settle({ok: false, data: null, message: "", status: 0}));
    }),
}));

const {ANSWER_LIFE_MS, checkView, installDiskCheck, LOST_CHECK_MS, markRows, MARGIN_ROWS, resetDiskCheckForTests, REST_MS, rowKey} = await import("app/disk-check");

const BADGE = "<span class=\"badge badge--danger folder-missing\">Missing</span>";

/** @param {number} id @param {string} [record] */
const file = (id, record = "100:1") => ({id, kind: "file", attrs: {file_path: `/library/Show/${id}.mkv`, disk_record: record}, cells: ["name"]});
/** @param {string} path */
const folder = (path) => ({id: path, kind: "folder", attrs: {path}, cells: ["<span>folder</span>"]});

/**
 * @param {any[]} rows the rows in view order
 * @param {number} [first] the first row on screen
 * @param {number} [count] how many rows the screen shows
 */
function fakeGrid(rows, first = 0, count = rows.length) {
    const controller = new AbortController();
    /** @type {Set<() => void>} */
    const settleHandlers = new Set();
    /** @type {Set<(rows: any[]) => void>} */
    const rowHandlers = new Set();
    /** @type {Set<(row: any) => void>} */
    const replaceHandlers = new Set();
    const fake = {
        rows,
        first,
        count,
        draws: 0,
        lastScrollAt: 0,
        shell: document.createElement("div"),
        get signal() {
            return controller.signal;
        },
        destroy() {
            controller.abort();
        },
        visibleRange() {
            return {first: fake.first, count: fake.count};
        },
        rowAt(/** @type {number} */ index) {
            return fake.rows[index] ?? null;
        },
        *heldRows() {
            yield* fake.rows.filter(Boolean);
        },
        onRows(/** @type {(rows: any[]) => void} */ handler) {
            rowHandlers.add(handler);
        },
        onSettle(/** @type {() => void} */ handler) {
            settleHandlers.add(handler);
        },
        settle() {
            for (const handler of settleHandlers) {
                handler();
            }
        },
        arrive(/** @type {any[]} */ arrived) {
            for (const handler of rowHandlers) {
                handler(arrived);
            }
        },
        onReplace(/** @type {(row: any) => void} */ handler) {
            replaceHandlers.add(handler);
        },
        replaceRow(/** @type {any} */ row) {
            for (const handler of replaceHandlers) {
                handler(row);
            }
            const index = fake.rows.findIndex((held) => held && held.id === row.id);
            if (index < 0) {
                return false;
            }
            fake.rows[index] = row;
            return true;
        },
        invalidate() {
            fake.draws += 1;
        },
    };
    return fake;
}

/** @param {boolean} on */
function setCheck(on) {
    document.body.innerHTML = `<section id="media-table-wrapper" data-check-file="${on ? "1" : "0"}"></section>`;
}

/** @param {any} grid */
function bind(grid) {
    for (const binder of binders) {
        binder(grid);
    }
}

/** @param {Record<string, string>} files @param {Record<string, string>} [folders] */
const answer = (files, folders = {}) => ({ok: true, data: {ok: true, data: {files, folders, folder_missing_badge_html: BADGE}}, message: "", status: 200});

/** Lets the awaited request settle, through microtasks alone, because the timers are fake. */
async function flush() {
    for (let turn = 0; turn < 5; turn++) {
        await Promise.resolve();
    }
}

beforeEach(() => {
    vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout", "performance"]});
    requests = [];
    resetDiskCheckForTests();
    setCheck(true);
    installDiskCheck();
});

afterEach(() => {
    vi.useRealTimers();
});

describe("when a check is asked", () => {
    it("waits for scrolling to rest, then asks about the rows in view and a margin", () => {
        const rows = Array.from({length: 100}, (_, index) => file(index + 1));
        const grid = fakeGrid(rows, 40, 20);
        grid.lastScrollAt = performance.now();
        bind(grid);

        grid.settle();
        vi.advanceTimersByTime(REST_MS - 50);
        expect(requests).toHaveLength(0);
        vi.advanceTimersByTime(60);

        expect(requests).toHaveLength(1);
        const ids = requests[0].body.files;
        expect(ids[0]).toBe(41 - MARGIN_ROWS);
        expect(ids).toHaveLength(20 + 2 * MARGIN_ROWS);
        expect(requests[0].body.folders).toEqual([]);
    });

    it("asks about folders by path and skips a placeholder and a folder with none", () => {
        const placeholder = {id: "placeholder:/library/x.mkv", kind: "file", attrs: {file_path: "/library/x.mkv", placeholder: true}, cells: []};
        const grid = fakeGrid([folder("/library/Show"), placeholder, folder("Unknown"), file(5)]);
        bind(grid);

        void checkView(grid);

        expect(requests[0].body).toEqual({files: [5], folders: ["/library/Show"]});
    });

    it("asks nothing while the check is off", () => {
        setCheck(false);
        const grid = fakeGrid([file(1)]);
        bind(grid);

        grid.settle();
        vi.advanceTimersByTime(REST_MS * 2);
        void checkView(grid);

        expect(requests).toHaveLength(0);
    });
});

describe("when the server answers", () => {
    it("marks a missing file and a changed one and redraws", async () => {
        const grid = fakeGrid([file(1), file(2), file(3)]);
        bind(grid);
        void checkView(grid);

        requests[0].settle(answer({1: "missing", 2: "stale", 3: "present"}));
        await flush();

        expect(grid.rows.map((row) => [row.attrs.missing ?? false, row.attrs.stale ?? false])).toEqual([[true, false], [false, true], [false, false]]);
        expect(grid.draws).toBe(1);
    });

    it("adds the Missing badge to a folder that is gone, in a new row", async () => {
        const gone = folder("/library/Gone");
        const grid = fakeGrid([gone, folder("/library/Here")]);
        bind(grid);
        void checkView(grid);

        requests[0].settle(answer({}, {"/library/Gone": "missing", "/library/Here": "present"}));
        await flush();

        expect(grid.rows[0]).not.toBe(gone);
        expect(grid.rows[0].attrs.missing).toBe(true);
        expect(grid.rows[0].cells[0]).toBe("<span>folder</span>" + BADGE);
        expect(grid.rows[1].cells[0]).toBe("<span>folder</span>");
    });

    it("keeps each answer, so a row scrolled back into view asks nothing", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "present", 2: "missing"}));
        await flush();

        void checkView(grid);

        expect(requests).toHaveLength(1);
    });

    it("marks a row that arrives again in a new block from the kept answer", async () => {
        const grid = fakeGrid([file(1)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "missing"}));
        await flush();

        const again = file(1);
        grid.arrive([again]);

        expect(again.attrs.missing).toBe(true);
    });

    it("marks a row a live update replaces from the kept answer, before it draws", async () => {
        const grid = fakeGrid([file(1), folder("/library/Gone")]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "missing"}, {"/library/Gone": "missing"}));
        await flush();
        const draws = grid.draws;

        grid.replaceRow(file(1));
        grid.replaceRow(folder("/library/Gone"));

        expect(grid.rows[0].attrs.missing).toBe(true);
        expect(grid.rows[1].attrs.missing).toBe(true);
        expect(grid.rows[1].cells[0]).toBe("<span>folder</span>" + BADGE);
        expect(grid.draws).toBe(draws);
        void checkView(grid);
        expect(requests).toHaveLength(1);
    });

    it("asks a new grid about the rows the last check left unanswered, without a scroll", async () => {
        const first = fakeGrid([file(1), file(2)]);
        bind(first);
        void checkView(first);
        requests[0].settle(answer({1: "present"}));
        await flush();
        first.destroy();

        const second = fakeGrid([file(1), file(2)]);
        bind(second);
        void checkView(second);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([2]);
    });

    it("asks again about a file whose record a scan changed", async () => {
        const grid = fakeGrid([file(1, "100:1")]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "stale"}));
        await flush();

        grid.rows[0] = file(1, "200:2");
        void checkView(grid);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([1]);
    });

    it("leaves a row the share did not answer unmarked until the reader scrolls and stops", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "present"}));
        await flush();
        vi.advanceTimersByTime(REST_MS);

        void checkView(grid);
        expect(grid.rows[1].attrs.missing).toBeUndefined();
        expect(requests).toHaveLength(1);

        grid.shell.dispatchEvent(new Event("scroll"));
        void checkView(grid);
        expect(requests[1].body.files).toEqual([2]);
    });

    it("asks about rows that arrived while a check was in flight once it answers", async () => {
        const grid = fakeGrid([file(1), null]);
        bind(grid);
        void checkView(grid);
        grid.rows[1] = file(2);
        void checkView(grid);
        expect(requests).toHaveLength(1);

        requests[0].settle(answer({1: "present"}));
        await flush();
        vi.advanceTimersByTime(REST_MS);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([2]);
    });
});

describe("when the reader moves on", () => {
    it("lets the check out finish after a scroll and marks the rows from its answers", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);

        grid.shell.dispatchEvent(new Event("scroll"));
        await flush();
        expect(requests[0].signal.aborted).toBe(false);

        requests[0].settle(answer({1: "missing", 2: "present"}));
        await flush();

        expect(grid.rows[0].attrs.missing).toBe(true);
        expect(grid.draws).toBe(1);
    });

    it("keeps the answers for rows scrolled out of view, so scrolling back asks nothing", async () => {
        const rows = Array.from({length: 100}, (_, index) => file(index + 1));
        const grid = fakeGrid(rows, 0, 20);
        bind(grid);
        void checkView(grid);
        const firstIds = [...requests[0].body.files];

        grid.shell.dispatchEvent(new Event("scroll"));
        grid.first = 60;
        requests[0].settle(answer(Object.fromEntries(firstIds.map((id) => [id, "present"]))));
        await flush();
        vi.advanceTimersByTime(REST_MS);
        requests[1].settle(answer(Object.fromEntries(requests[1].body.files.map((/** @type {number} */ id) => [id, "present"]))));
        await flush();

        grid.shell.dispatchEvent(new Event("scroll"));
        grid.first = 0;
        void checkView(grid);

        expect(requests).toHaveLength(2);
    });

    it("sends no second check while one is out, even after a scroll", () => {
        const grid = fakeGrid([file(1), file(2)], 0, 1);
        bind(grid);
        void checkView(grid);
        grid.rows.reverse();
        grid.shell.dispatchEvent(new Event("scroll"));
        void checkView(grid);
        vi.advanceTimersByTime(REST_MS * 3);

        expect(requests).toHaveLength(1);
    });

    it("asks, once the check answers, only about the rows in view that still have no answer", async () => {
        const rows = Array.from({length: 60}, (_, index) => file(index + 1));
        const grid = fakeGrid(rows, 0, 10);
        bind(grid);
        void checkView(grid);
        const firstIds = new Set(requests[0].body.files);

        grid.shell.dispatchEvent(new Event("scroll"));
        grid.first = 15;
        grid.settle();
        vi.advanceTimersByTime(REST_MS);
        expect(requests).toHaveLength(1);

        requests[0].settle(answer(Object.fromEntries([...firstIds].map((id) => [id, "present"]))));
        await flush();
        vi.advanceTimersByTime(REST_MS);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files.some((/** @type {number} */ id) => firstIds.has(id))).toBe(false);
        expect(requests[1].body.files).toEqual(Array.from({length: 35 - 20}, (_, index) => index + 21));
    });

    it("asks again at the next rest about a row the share left unanswered while the reader scrolled", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);

        grid.shell.dispatchEvent(new Event("scroll"));
        requests[0].settle(answer({1: "present"}));
        await flush();
        vi.advanceTimersByTime(REST_MS);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([2]);
    });

    it("keeps a check's answers when the grid goes, and marks the next grid's rows from them", async () => {
        const grid = fakeGrid([file(1)]);
        bind(grid);
        void checkView(grid);

        grid.destroy();
        const next = fakeGrid([file(1)]);
        bind(next);
        expect(requests[0].signal.aborted).toBe(false);

        requests[0].settle(answer({1: "missing"}));
        await flush();

        expect(next.rows[0].attrs.missing).toBe(true);
        expect(grid.draws).toBe(0);
    });

    it("stops waiting for a check that stays out too long, so the next can go", async () => {
        const grid = fakeGrid([file(1)]);
        bind(grid);
        void checkView(grid);

        vi.advanceTimersByTime(LOST_CHECK_MS);
        await flush();
        expect(requests[0].signal.aborted).toBe(true);

        grid.shell.dispatchEvent(new Event("scroll"));
        void checkView(grid);
        expect(requests).toHaveLength(2);
    });

    it("a scroll before the rest asks nothing until scrolling rests again", () => {
        const grid = fakeGrid([file(1)]);
        bind(grid);
        grid.lastScrollAt = performance.now();
        grid.settle();
        vi.advanceTimersByTime(REST_MS / 2);
        grid.lastScrollAt = performance.now();
        grid.shell.dispatchEvent(new Event("scroll"));
        vi.advanceTimersByTime(REST_MS);
        expect(requests).toHaveLength(0);

        grid.settle();
        vi.advanceTimersByTime(REST_MS);
        expect(requests).toHaveLength(1);
    });
});

describe("how long an answer lasts", () => {
    /** @param {boolean} finished */
    const scanStateChanged = (finished) => document.body.dispatchEvent(new CustomEvent("scan-state-changed", {bubbles: true, detail: {finished}}));

    it("asks again about a row whose answer has stood its whole life, at the next rest that shows it", async () => {
        const grid = fakeGrid([file(1)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "missing"}));
        await flush();

        vi.advanceTimersByTime(ANSWER_LIFE_MS - 1000);
        void checkView(grid);
        expect(requests).toHaveLength(1);

        vi.advanceTimersByTime(1000);
        void checkView(grid);
        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([1]);
        expect(grid.rows[0].attrs.missing).toBe(true);

        requests[1].settle(answer({1: "present"}));
        await flush();
        expect(grid.rows[0].attrs.missing).toBe(false);
    });

    it("drops every answer when a scan finishes and asks about the rows in view at the next rest", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "missing", 2: "present"}));
        await flush();
        vi.advanceTimersByTime(REST_MS);
        expect(requests).toHaveLength(1);

        scanStateChanged(true);
        expect(requests).toHaveLength(1);
        vi.advanceTimersByTime(REST_MS);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([1, 2]);
        expect(grid.rows[0].attrs.missing).toBe(true);
        requests[1].settle(answer({1: "present", 2: "present"}));
        await flush();
        expect(grid.rows[0].attrs.missing).toBe(false);
    });

    it("keeps every answer while a scan is queued or running", async () => {
        const grid = fakeGrid([file(1)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "missing"}));
        await flush();

        scanStateChanged(false);
        vi.advanceTimersByTime(REST_MS);
        void checkView(grid);

        expect(requests).toHaveLength(1);
    });

    it("sends no second check when a scan finishes while one is out", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({1: "present"}));
        await flush();
        grid.shell.dispatchEvent(new Event("scroll"));
        void checkView(grid);
        expect(requests).toHaveLength(2);

        scanStateChanged(true);
        vi.advanceTimersByTime(REST_MS);

        expect(requests).toHaveLength(2);
        requests[1].settle(answer({2: "present"}));
        await flush();
        vi.advanceTimersByTime(REST_MS);
        expect(requests).toHaveLength(3);
        expect(requests[2].body.files).toEqual([1, 2]);
    });

    it("asks again, once, about the rows a check answered across a scan's finish", async () => {
        const grid = fakeGrid([file(1), file(2)]);
        bind(grid);
        void checkView(grid);

        scanStateChanged(true);
        requests[0].settle(answer({1: "stale"}));
        await flush();
        expect(grid.rows[0].attrs.stale).toBe(true);
        vi.advanceTimersByTime(REST_MS);

        expect(requests).toHaveLength(2);
        expect(requests[1].body.files).toEqual([1, 2]);
        requests[1].settle(answer({1: "present"}));
        await flush();
        expect(grid.rows[0].attrs.stale).toBe(false);
        vi.advanceTimersByTime(REST_MS);
        expect(requests).toHaveLength(2);
    });

    it("takes the Missing badge off a folder that is back", async () => {
        const grid = fakeGrid([folder("/library/Gone")]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({}, {"/library/Gone": "missing"}));
        await flush();
        expect(grid.rows[0].cells[0]).toBe("<span>folder</span>" + BADGE);

        scanStateChanged(true);
        vi.advanceTimersByTime(REST_MS);
        expect(requests[1].body.folders).toEqual(["/library/Gone"]);
        requests[1].settle(answer({}, {"/library/Gone": "present"}));
        await flush();

        expect(grid.rows[0].cells[0]).toBe("<span>folder</span>");
        expect(grid.rows[0].attrs.missing).toBe(false);
    });

    it("badges a folder found gone once, however often it is asked", async () => {
        const grid = fakeGrid([folder("/library/Gone")]);
        bind(grid);
        void checkView(grid);
        requests[0].settle(answer({}, {"/library/Gone": "missing"}));
        await flush();

        vi.advanceTimersByTime(ANSWER_LIFE_MS);
        void checkView(grid);
        requests[1].settle(answer({}, {"/library/Gone": "missing"}));
        await flush();

        expect(grid.rows[0].cells[0]).toBe("<span>folder</span>" + BADGE);
    });
});

describe("rowKey", () => {
    it("names a file by id, path and record, and a folder by path", () => {
        expect(rowKey(file(7, "1:2"))).toBe("f\u00007\u0000/library/Show/7.mkv\u00001:2");
        expect(rowKey(folder("/library/Show"))).toBe("d\u0000/library/Show");
        expect(rowKey({...folder("/library/Film.mkv"), attrs: {...folder("/library/Film.mkv").attrs, loose: true}}), "a title of one loose file has no folder").toBe("");
        expect(rowKey({id: "m", kind: "message", attrs: {}, cells: []})).toBe("");
    });

    it("leaves out a folder the server already drew as missing", () => {
        const grid = fakeGrid([{...folder("/library/Gone"), attrs: {path: "/library/Gone", missing: true}}]);

        markRows(grid, grid.rows);

        expect(rowKey(grid.rows[0])).toBe("");
        expect(grid.draws).toBe(0);
    });
});
