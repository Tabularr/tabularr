import {describe, expect, it, vi} from "vitest";
import {GridBlocks, RETRY_FIRST_MS} from "../../web/assets/js/app/grid-blocks.js";
import {GridStore} from "../../web/assets/js/app/grid-store.js";

/** @param {number} page */
const block = (page) => ({
    total_rows: 1000, total_files: 1000, total_matches: null, page, per_page: 10, column_keys: [],
    rows: Array.from({length: 10}, (_, i) => ({id: (page - 1) * 10 + i, kind: /** @type {"file"} */ ("file"), attrs: {}, cells: []})),
});

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

describe("GridBlocks", () => {
    it("fetches a page once and serves its rows by index", async () => {
        const fetchBlock = vi.fn((/** @type {number} */ page) => Promise.resolve(block(page)));
        const onArrive = vi.fn();
        const blocks = new GridBlocks({blockSize: 10, maxRows: 1000, fetchBlock, onArrive});

        blocks.request([2, 2]);
        blocks.request([2]);
        expect(blocks.row(15)).toBeNull();
        await flush();

        expect(fetchBlock).toHaveBeenCalledTimes(1);
        expect(onArrive).toHaveBeenCalledTimes(1);
        expect(blocks.row(15)?.id).toBe(15);
    });

    it("drops a block that arrives after a reset", async () => {
        /** @type {(value: any) => void} */
        let resolve = () => {};
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive: vi.fn(),
            fetchBlock: () => new Promise((done) => { resolve = done; }),
        });
        blocks.request([1]);
        blocks.reset();
        resolve(block(1));
        await flush();

        expect(blocks.has(1)).toBe(false);
    });

    it("evicts the blocks farthest from the last request", () => {
        const blocks = new GridBlocks({blockSize: 10, maxRows: 40, fetchBlock: () => new Promise(() => {}), onArrive: vi.fn()});
        for (const page of [1, 2, 3, 4]) {
            blocks.put(page, block(page).rows);
        }
        blocks.request([4]);
        blocks.put(5, block(5).rows);

        expect([...blocks.blocks.keys()].sort((a, b) => a - b)).toEqual([2, 3, 4, 5]);
    });

    it("waits after a failed fetch before asking again, longer each time", async () => {
        let now = 0;
        const fetchBlock = vi.fn(() => Promise.reject(new Error("offline")));
        const onFail = vi.fn();
        const blocks = new GridBlocks({blockSize: 10, maxRows: 1000, fetchBlock, onArrive: vi.fn(), onFail, now: () => now});
        blocks.request([1]);
        await flush();
        // Every frame of a scroll asks again, and none of them fetches inside the wait.
        for (let frame = 0; frame < 30; frame++) {
            now += 16;
            blocks.request([1]);
        }
        expect(fetchBlock).toHaveBeenCalledTimes(1);
        expect(onFail).toHaveBeenCalledWith(1, expect.any(Error));

        now = RETRY_FIRST_MS;
        blocks.request([1]);
        await flush();
        expect(fetchBlock).toHaveBeenCalledTimes(2);

        now += RETRY_FIRST_MS;
        blocks.request([1]);
        expect(fetchBlock).toHaveBeenCalledTimes(2);
        now += RETRY_FIRST_MS;
        blocks.request([1]);
        expect(fetchBlock).toHaveBeenCalledTimes(3);
    });

    it("fetches a few pages at once, in the order the last request named them", async () => {
        /** @type {Map<number, (value: any) => void>} */
        const answers = new Map();
        /** @type {number[]} */
        const asked = [];
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive: vi.fn(), maxFetches: 2,
            fetchBlock: (page) => {
                asked.push(page);
                return new Promise((done) => answers.set(page, done));
            },
        });
        blocks.request([1, 2, 3, 4]);
        expect(asked).toEqual([1, 2]);

        // The view moved on before a fetch was free, so the queue follows the newer request.
        blocks.request([1, 2, 6, 5]);
        answers.get(1)?.(block(1));
        await flush();
        expect(asked).toEqual([1, 2, 6]);
        answers.get(2)?.(block(2));
        await flush();
        expect(asked).toEqual([1, 2, 6, 5]);
    });

    it("cancels the fetch of a page the scroll left, so the page it stops on goes first", async () => {
        /** @type {Map<number, AbortSignal>} */
        const signals = new Map();
        /** @type {number[]} */
        const asked = [];
        const onArrive = vi.fn();
        const onFail = vi.fn();
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive, onFail, maxFetches: 2,
            fetchBlock: (page, signal) => {
                asked.push(page);
                signals.set(page, signal);
                return new Promise((done, fail) => {
                    signal.addEventListener("abort", () => fail(new Error("aborted")));
                    if (page === 900) {
                        done(block(page));
                    }
                });
            },
        });
        // A drag of the scrollbar names new pages every frame.
        for (const page of [10, 200, 400, 600, 800]) {
            blocks.request([page, page + 1]);
        }
        blocks.request([900]);
        await flush();

        expect(asked).toEqual([10, 11, 200, 201, 400, 401, 600, 601, 800, 801, 900]);
        expect([...signals].filter(([page]) => page !== 900).every(([, signal]) => signal.aborted)).toBe(true);
        expect(onFail).not.toHaveBeenCalled();
        expect(blocks.failed.size).toBe(0);
        expect(onArrive).toHaveBeenCalledTimes(1);
        expect(blocks.has(900)).toBe(true);
    });

    it("cancels every fetch on a reset", () => {
        /** @type {AbortSignal[]} */
        const signals = [];
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive: vi.fn(),
            fetchBlock: (_page, signal) => {
                signals.push(signal);
                return new Promise(() => {});
            },
        });
        blocks.request([1, 2]);
        blocks.reset();

        expect(signals.map((signal) => signal.aborted)).toEqual([true, true]);
        expect(blocks.pending.size).toBe(0);
    });

    it("asks to be redrawn when a failed page it still wants may be fetched again", async () => {
        vi.useFakeTimers();
        try {
            let now = 0;
            const onRetry = vi.fn();
            const blocks = new GridBlocks({
                blockSize: 10, maxRows: 1000, onArrive: vi.fn(), onRetry, now: () => now,
                fetchBlock: () => Promise.reject(new Error("timed out")),
            });
            blocks.request([5]);
            await vi.advanceTimersByTimeAsync(0);
            expect(onRetry).not.toHaveBeenCalled();

            // Nothing scrolls, and the wait still ends in a call.
            now = RETRY_FIRST_MS;
            await vi.advanceTimersByTimeAsync(RETRY_FIRST_MS);
            expect(onRetry).toHaveBeenCalledTimes(1);

            // A frame inside the second, longer wait asks again and gets one call at its end.
            blocks.request([5]);
            await vi.advanceTimersByTimeAsync(0);
            blocks.request([5]);
            now += RETRY_FIRST_MS * 2;
            await vi.advanceTimersByTimeAsync(RETRY_FIRST_MS * 2);
            expect(onRetry).toHaveBeenCalledTimes(2);
        } finally {
            vi.useRealTimers();
        }
    });

    it("keeps every page a request names, even past the bound", async () => {
        // 2,000 rows a page holds four blocks, and a fling asks for eight.
        const fetchBlock = vi.fn((/** @type {number} */ page) => Promise.resolve(block(page)));
        const blocks = new GridBlocks({blockSize: 10, maxRows: 40, fetchBlock, onArrive: vi.fn()});
        const fling = [1, 2, 3, 4, 5, 6, 7, 8];
        blocks.request(fling);
        await flush();
        blocks.request(fling);
        await flush();

        expect(fetchBlock).toHaveBeenCalledTimes(8);
        expect([...blocks.blocks.keys()].sort((a, b) => a - b)).toEqual(fling);

        blocks.request([8]);
        blocks.put(9, block(9).rows);
        expect(blocks.blocks.size).toBe(4);
        expect(blocks.has(8)).toBe(true);
    });

    it("shows the rows it held while a refresh fetches them again", async () => {
        /** @type {Array<(value: any) => void>} */
        const answers = [];
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive: vi.fn(),
            fetchBlock: () => new Promise((done) => { answers.push(done); }),
        });
        blocks.put(1, block(1).rows);
        blocks.refresh();

        expect(blocks.row(3)?.id).toBe(3);
        expect(blocks.has(1)).toBe(false);
        blocks.request([1]);
        expect(answers).toHaveLength(1);

        const fresh = block(1);
        fresh.rows[3] = {...fresh.rows[3], id: 99};
        answers[0](fresh);
        await flush();
        expect(blocks.row(3)?.id).toBe(99);
        expect(blocks.stale.size).toBe(0);
    });

    it("lists the current rows before the refreshed ones a search reads", () => {
        const blocks = new GridBlocks({blockSize: 10, maxRows: 1000, fetchBlock: () => new Promise(() => {}), onArrive: vi.fn()});
        blocks.put(1, block(1).rows);
        blocks.put(2, block(2).rows);
        blocks.refresh();
        blocks.put(2, block(2).rows);

        expect([...blocks.held()].map(([page]) => page)).toEqual([2, 1]);
    });

    it("drops a fetch begun before a refresh", async () => {
        /** @type {(value: any) => void} */
        let resolve = () => {};
        const onArrive = vi.fn();
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive,
            fetchBlock: () => new Promise((done) => { resolve = done; }),
        });
        blocks.request([1]);
        blocks.refresh();
        resolve(block(1));
        await flush();

        expect(onArrive).not.toHaveBeenCalled();
        expect(blocks.has(1)).toBe(false);
    });

    it("puts a fresh row in place of every held copy, current or refreshed", () => {
        const blocks = new GridBlocks({blockSize: 10, maxRows: 1000, fetchBlock: () => new Promise(() => {}), onArrive: vi.fn()});
        blocks.put(1, block(1).rows);
        blocks.put(2, block(2).rows);
        blocks.refresh();
        blocks.put(2, block(2).rows);
        const fresh = {id: 3, kind: /** @type {"file"} */ ("file"), attrs: {fresh: true}, cells: []};

        expect(blocks.replace(fresh)).toBe(true);
        expect(blocks.row(3)).toBe(fresh);
        expect(blocks.replace({...fresh, id: 999})).toBe(false);
    });

    it("fetches the pages holding changed rows again when asked, drawing their rows meanwhile", () => {
        /** @type {number[]} */
        const asked = [];
        const blocks = new GridBlocks({
            blockSize: 10, maxRows: 1000, onArrive: vi.fn(),
            fetchBlock: (page) => {
                asked.push(page);
                return new Promise(() => {});
            },
        });
        blocks.put(1, block(1).rows);
        blocks.put(2, block(2).rows);
        blocks.refreshRows([14]);

        expect(blocks.has(1)).toBe(true);
        expect(blocks.has(2)).toBe(false);
        expect(blocks.row(14)?.id).toBe(14);
        blocks.request([1, 2]);
        expect(asked).toEqual([2]);
    });
});

describe("GridStore", () => {
    it("merges a change and tells its listener once", () => {
        const onChange = vi.fn();
        const store = new GridStore(onChange);
        store.set(7, {selected: true, hovered: true});
        store.set("7", {selected: true});

        expect(store.get(7)).toEqual({selected: true, hovered: true});
        expect(onChange).toHaveBeenCalledTimes(1);
    });

    it("removes a key set to false and forgets an empty row", () => {
        const store = new GridStore(vi.fn());
        store.set(7, {selected: true});
        store.set(7, {selected: false});

        expect(store.get(7)).toEqual({});
        expect(store.rows.size).toBe(0);
    });

    it("changes many rows with one notice and clears a key everywhere", () => {
        const onChange = vi.fn();
        const store = new GridStore(onChange);
        store.setMany([1, 2, 3], {hovered: true, lane: "running"});
        store.clearKey("hovered");

        expect(onChange).toHaveBeenCalledTimes(2);
        expect(store.get(2)).toEqual({lane: "running"});
    });

    it("reads a row's check state from the selection source once one is set", () => {
        const onChange = vi.fn();
        const store = new GridStore(onChange);
        const row = {id: 7, kind: /** @type {"file"} */ ("file"), attrs: {}, cells: []};
        store.set(7, {selected: true});
        expect(store.checkState(row)).toBe("checked");

        store.setSelection(() => "indeterminate");
        expect(store.checkState(row)).toBe("indeterminate");
        expect(onChange).toHaveBeenCalledTimes(2);

        store.setSelection(null);
        expect(store.checkState({...row, id: 8})).toBe("unchecked");
    });
});
