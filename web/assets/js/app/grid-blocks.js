/**
 * The media grid's block cache: the rows it has, by page, fetched as the scroll needs them.
 *
 * A block is one page of the rows route. The cache keeps a bounded number of rows and evicts
 * the blocks farthest from the last requested page. It never asks for a page it holds, is
 * fetching or saw fail a moment ago. It fetches a few pages at once, in the order the last
 * request named them, and cancels the fetch of a page that request no longer names, so a drag
 * of the scrollbar never queues the pages it passed ahead of the page it stops on. A reset or
 * a refresh cancels every fetch, and a refresh keeps drawing the rows it held until their
 * pages arrive again.
 */

/**
 * @typedef {object} GridRow
 * @property {number | string} id
 * @property {"file" | "folder" | "message"} kind
 * @property {Record<string, unknown>} attrs
 * @property {string[]} cells
 */

/**
 * @typedef {object} GridBlock
 * @property {number} total_rows
 * @property {number} total_files
 * @property {number | null} total_matches
 * @property {boolean} [counted] false on a Folder view page shown before its view was counted
 * @property {number} page
 * @property {number | null} per_page
 * @property {string[]} column_keys
 * @property {GridRow[]} rows
 * @property {"list"} [source] "list" when the block is every row of a list the page holds
 * @property {Record<string, any>} [tree] what a tree view's children request names
 */

/** How long a failed page waits before it is asked for again, doubling to the longest. */
export const RETRY_FIRST_MS = 1000;
export const RETRY_LONGEST_MS = 30000;

/**
 * The most pages fetched at once. A browser opens six connections to a host over HTTP/1.1, and
 * the real-time stream holds one, so the rest of the page keeps one for itself.
 */
export const MAX_FETCHES = 4;

export class GridBlocks {
    /**
     * @param {object} options
     * @param {number} options.blockSize rows a page
     * @param {number} options.maxRows how many rows to keep before evicting
     * @param {(page: number, signal: AbortSignal) => Promise<GridBlock>} options.fetchBlock
     * @param {(block: GridBlock, page: number) => void} options.onArrive
     * @param {(page: number, error: unknown) => void} [options.onFail]
     * @param {() => void} [options.onRetry] called once a failed page the last request named may be asked for again
     * @param {() => number} [options.now] the clock the retry wait reads
     * @param {number} [options.maxFetches] the most pages fetched at once
     */
    constructor({blockSize, maxRows, fetchBlock, onArrive, onFail, onRetry, now, maxFetches}) {
        this.blockSize = Math.max(1, blockSize);
        this.maxBlocks = Math.max(4, Math.ceil(maxRows / this.blockSize));
        this.fetchBlock = fetchBlock;
        this.onArrive = onArrive;
        this.onFail = onFail || (() => {});
        this.onRetry = onRetry || (() => {});
        this.now = now || (() => performance.now());
        this.maxFetches = Math.max(1, maxFetches ?? MAX_FETCHES);
        /** @type {Map<number, GridRow[]>} */
        this.blocks = new Map();
        /**
         * The blocks a refresh replaces, shown until their pages arrive again.
         *
         * @type {Map<number, GridRow[]>}
         */
        this.stale = new Map();
        /**
         * The pages being fetched, each with the controller that cancels its fetch.
         *
         * @type {Map<number, AbortController>}
         */
        this.pending = new Map();
        /**
         * The pages the last request named that wait for a free fetch, in its order.
         *
         * @type {number[]}
         */
        this.queue = [];
        /** @type {ReturnType<typeof setTimeout> | null} the timer that calls onRetry */
        this.retryTimer = null;
        /** When the retry timer is due, on the `now` clock. */
        this.retryAt = 0;
        /**
         * Pages whose last fetch failed: how many times in a row, and when to ask again.
         *
         * @type {Map<number, {count: number, until: number}>}
         */
        this.failed = new Map();
        /**
         * The pages the last request named, which eviction never drops.
         *
         * @type {Set<number>}
         */
        this.wanted = new Set();
        this.generation = 0;
        this.lastPage = 1;
        /**
         * Counts every change to which rows are held where, so a lookup built from the held
         * rows knows when to build itself again.
         */
        this.version = 0;
    }

    /**
     * Holds a block that arrived some other way, such as the first block the page carries.
     *
     * @param {number} page
     * @param {GridRow[]} rows
     */
    put(page, rows) {
        this.blocks.set(page, rows);
        this.stale.delete(page);
        this.version += 1;
        this.evict();
    }

    /**
     * The row at an index, or null while its block has not arrived. A refreshed page shows
     * its earlier rows until it arrives again.
     *
     * @param {number} index
     * @returns {GridRow | null}
     */
    row(index) {
        const page = Math.floor(index / this.blockSize) + 1;
        const rows = this.blocks.get(page) || this.stale.get(page);
        return rows ? rows[index % this.blockSize] || null : null;
    }

    /** @param {number} page */
    has(page) {
        return this.blocks.has(page);
    }

    /**
     * Every held page with its rows, the current ones first and then the refreshed ones not
     * yet replaced, in the order a search for a row should read them.
     *
     * @returns {Generator<[number, GridRow[]]>}
     */
    *held() {
        yield* this.blocks;
        for (const [page, rows] of this.stale) {
            if (!this.blocks.has(page)) {
                yield [page, rows];
            }
        }
    }

    /**
     * Fetches the pages not held, in flight or waiting after a failure, in the order given and
     * a few at once. A fetch in flight for a page not given is canceled.
     *
     * @param {number[]} pages
     */
    request(pages) {
        if (pages.length > 0) {
            this.lastPage = pages[0];
        }
        this.wanted = new Set(pages);
        for (const [page, controller] of this.pending) {
            if (!this.wanted.has(page)) {
                this.pending.delete(page);
                controller.abort();
            }
        }
        const now = this.now();
        this.queue = [];
        for (const page of this.wanted) {
            if (this.blocks.has(page) || this.pending.has(page)) {
                continue;
            }
            const until = this.failed.get(page)?.until ?? 0;
            if (until > now) {
                this.scheduleRetry(until);
                continue;
            }
            this.queue.push(page);
        }
        this.pump();
    }

    /** Starts queued fetches while fewer than the most at once are in flight. */
    pump() {
        while (this.pending.size < this.maxFetches && this.queue.length > 0) {
            this.start(/** @type {number} */ (this.queue.shift()));
        }
    }

    /** @param {number} page */
    start(page) {
        const controller = new AbortController();
        this.pending.set(page, controller);
        const generation = this.generation;
        // A canceled fetch, or one from before a reset or refresh, settles unread.
        const current = () => generation === this.generation && this.pending.get(page) === controller;
        this.fetchBlock(page, controller.signal)
            .then((block) => {
                if (!current()) {
                    return;
                }
                this.pending.delete(page);
                this.failed.delete(page);
                this.blocks.set(page, block.rows);
                this.stale.delete(page);
                this.version += 1;
                this.evict();
                this.onArrive(block, page);
                this.pump();
            })
            .catch((error) => {
                if (!current()) {
                    return;
                }
                this.pending.delete(page);
                const count = (this.failed.get(page)?.count ?? 0) + 1;
                const until = this.now() + Math.min(RETRY_LONGEST_MS, RETRY_FIRST_MS * 2 ** (count - 1));
                this.failed.set(page, {count, until});
                this.onFail(page, error);
                // The page is still wanted, since a page the last request left out was canceled.
                this.scheduleRetry(until);
                this.pump();
            });
    }

    /**
     * Calls onRetry when the clock reaches a failed page's wait, unless a call is due sooner.
     *
     * @param {number} at
     */
    scheduleRetry(at) {
        if (this.retryTimer !== null && this.retryAt <= at) {
            return;
        }
        this.clearRetry();
        this.retryAt = at;
        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.onRetry();
        }, Math.max(0, at - this.now()));
    }

    clearRetry() {
        if (this.retryTimer !== null) {
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        }
    }

    /** Cancels every fetch in flight or queued. */
    cancelAll() {
        for (const controller of this.pending.values()) {
            controller.abort();
        }
        this.pending.clear();
        this.queue = [];
        this.clearRetry();
    }

    /** Drops every block and cancels every fetch, for a table state that changed. */
    reset() {
        this.generation += 1;
        this.version += 1;
        this.cancelAll();
        this.blocks.clear();
        this.stale.clear();
        this.failed.clear();
    }

    /**
     * Asks for every page again, for rows that changed in place. The rows held so far stay
     * drawn until their page arrives, and a fetch from before the refresh is canceled.
     */
    refresh() {
        this.generation += 1;
        this.version += 1;
        this.cancelAll();
        for (const [page, rows] of this.blocks) {
            this.stale.set(page, rows);
        }
        this.blocks.clear();
        this.failed.clear();
    }

    /**
     * Puts a fresh copy of a row in place of every held copy with its id, current or
     * refreshed. Returns whether any block held it.
     *
     * @param {GridRow} row
     */
    replace(row) {
        const wanted = String(row.id);
        let replaced = false;
        for (const rows of [...this.blocks.values(), ...this.stale.values()]) {
            const offset = rows.findIndex((candidate) => String(candidate.id) === wanted);
            if (offset >= 0) {
                rows[offset] = row;
                replaced = true;
            }
        }
        return replaced;
    }

    /**
     * Marks the held pages that hold any of these rows as refreshed: they keep drawing their
     * rows and are fetched again the next time a request names them.
     *
     * @param {Iterable<number | string>} ids
     */
    refreshRows(ids) {
        const wanted = new Set([...ids].map(String));
        if (wanted.size === 0) {
            return;
        }
        for (const [page, rows] of [...this.blocks]) {
            if (rows.some((row) => wanted.has(String(row.id)))) {
                this.blocks.delete(page);
                this.stale.set(page, rows);
                this.version += 1;
            }
        }
    }

    /**
     * Evicts the blocks farthest from the last requested page beyond the bound. A page the
     * last request named stays, even past the bound, or a fling asking for more pages than
     * the bound would drop each one as it arrives and fetch it again.
     */
    evict() {
        for (const page of this.stale.keys()) {
            if (this.stale.size + this.blocks.size <= this.maxBlocks) {
                break;
            }
            if (!this.wanted.has(page)) {
                this.stale.delete(page);
                this.version += 1;
            }
        }
        if (this.blocks.size <= this.maxBlocks) {
            return;
        }
        const pages = [...this.blocks.keys()]
            .filter((page) => !this.wanted.has(page))
            .sort((left, right) => Math.abs(right - this.lastPage) - Math.abs(left - this.lastPage));
        while (this.blocks.size > this.maxBlocks && pages.length > 0) {
            this.blocks.delete(/** @type {number} */ (pages.shift()));
            this.version += 1;
        }
    }
}
