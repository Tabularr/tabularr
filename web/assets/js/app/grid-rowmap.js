/**
 * The media grid's hidden rows, and the map between a row's place on screen and its place in
 * the server's pages.
 *
 * The rows route pages one sequence, a folder row before its files. A collapsed folder hides
 * the rows after it, so the grid shows fewer rows than the server pages. A "view" index is a
 * row's place among the rows the grid shows, and a "server" index is its place in the
 * server's sequence, which picks its page. With nothing hidden the two are the same.
 *
 * Each hidden run is keyed by the row before it, a folder's path. Runs never overlap, because
 * the folder view's folders do not nest. Every lookup is a binary search over the runs, so a
 * frame costs the same with one folder collapsed or every one of them.
 */

export class GridRowMap {
    constructor() {
        /** @type {Map<string, {from: number, count: number}>} */
        this.runs = new Map();
        /** The first hidden server index of each run, ascending. */
        this.starts = /** @type {number[]} */ ([]);
        this.counts = /** @type {number[]} */ ([]);
        this.keys = /** @type {string[]} */ ([]);
        /** How many rows the runs before each run hide. */
        this.before = /** @type {number[]} */ ([]);
        /** Where each run would start among the shown rows: its first server index less the rows hidden before it. */
        this.viewStarts = /** @type {number[]} */ ([]);
    }

    /** How many runs are hidden. */
    get size() {
        return this.runs.size;
    }

    /** @param {string} key */
    has(key) {
        return this.runs.has(key);
    }

    /**
     * @param {string} key
     * @returns {{from: number, count: number} | null}
     */
    get(key) {
        return this.runs.get(key) || null;
    }

    /**
     * Hides `count` server rows from `from` under a key, replacing the run the key had. A run
     * that would overlap another is refused.
     *
     * @param {string} key
     * @param {number} from
     * @param {number} count
     * @returns {boolean} whether the run is hidden
     */
    hide(key, from, count) {
        if (!(count > 0) || !(from >= 0)) {
            return false;
        }
        const previous = this.runs.get(key);
        this.runs.delete(key);
        this.rebuild();
        const at = this.lastStartAtOrBefore(from + count - 1);
        if (at >= 0 && this.starts[at] + this.counts[at] > from) {
            if (previous) {
                this.runs.set(key, previous);
                this.rebuild();
            }
            return false;
        }
        this.runs.set(key, {from, count});
        this.rebuild();
        return true;
    }

    /**
     * @param {string} key
     * @returns {boolean} whether the key had a run
     */
    show(key) {
        if (!this.runs.delete(key)) {
            return false;
        }
        this.rebuild();
        return true;
    }

    clear() {
        this.runs.clear();
        this.rebuild();
    }

    /**
     * Replaces every run by these, in one rebuild, as Collapse All of every folder does. A run
     * with no rows, or one that would overlap a run before it, is left out.
     *
     * @param {Array<[string, number, number]>} runs each run's key, first hidden server index
     *   and length
     * @returns {string[]} the keys of the runs now hidden
     */
    replaceAll(runs) {
        this.runs.clear();
        let end = 0;
        /** @type {string[]} */
        const keys = [];
        for (const [key, from, count] of [...runs].sort((left, right) => left[1] - right[1])) {
            if (count > 0 && from >= end && !this.runs.has(key)) {
                this.runs.set(key, {from, count});
                keys.push(key);
                end = from + count;
            }
        }
        this.rebuild();
        return keys;
    }

    /**
     * Replaces every one-row run whose key starts with a prefix by one run for each of these
     * rows, in one rebuild. A row another run already hides is left to that run.
     *
     * @param {string} prefix
     * @param {Array<[string, number]>} rows each run's key and the server index it hides
     * @returns {boolean} whether the runs changed
     */
    replaceRows(prefix, rows) {
        const before = this.prefixed(prefix);
        for (const key of [...this.runs.keys()]) {
            if (key.startsWith(prefix)) {
                this.runs.delete(key);
            }
        }
        this.rebuild();
        const taken = new Set();
        for (const [key, server] of [...rows].sort((left, right) => left[1] - right[1])) {
            const at = this.lastStartAtOrBefore(server);
            if (server >= 0 && !taken.has(server) && !(at >= 0 && server < this.starts[at] + this.counts[at])) {
                taken.add(server);
                this.runs.set(key, {from: server, count: 1});
            }
        }
        this.rebuild();
        return this.prefixed(prefix) !== before;
    }

    /**
     * The one-row runs under a prefix, as text that changes whenever they do.
     *
     * @param {string} prefix
     */
    prefixed(prefix) {
        let text = "";
        for (const [key, run] of this.runs) {
            if (key.startsWith(prefix)) {
                text += key + "@" + run.from + ";";
            }
        }
        return text;
    }

    /**
     * How many rows show of a server sequence `serverTotal` long. A run past its end hides
     * only the rows it still covers.
     *
     * @param {number} serverTotal
     */
    viewTotal(serverTotal) {
        const total = Math.max(0, serverTotal);
        const at = this.lastStartAtOrBefore(total - 1);
        if (at < 0) {
            return total;
        }
        return total - this.before[at] - Math.min(this.counts[at], total - this.starts[at]);
    }

    /**
     * The server index of a shown row.
     *
     * @param {number} view
     */
    toServer(view) {
        const starts = this.viewStarts;
        if (starts.length === 0 || view < starts[0]) {
            return view;
        }
        let low = 0;
        let high = starts.length - 1;
        while (low < high) {
            const middle = (low + high + 1) >> 1;
            if (starts[middle] <= view) {
                low = middle;
            } else {
                high = middle - 1;
            }
        }
        return view + this.before[low] + this.counts[low];
    }

    /**
     * The view index of a server row, or -1 when a run hides it.
     *
     * @param {number} server
     */
    toView(server) {
        const at = this.lastStartAtOrBefore(server);
        if (at < 0) {
            return server;
        }
        if (server < this.starts[at] + this.counts[at]) {
            return -1;
        }
        return server - this.before[at] - this.counts[at];
    }

    /**
     * The server rows that `count` shown rows from `view` are, as contiguous stretches.
     *
     * @param {number} view
     * @param {number} count
     * @returns {Array<[number, number]>} each stretch's first server index and length
     */
    serverStretches(view, count) {
        /** @type {Array<[number, number]>} */
        const stretches = [];
        let remaining = Math.max(0, count);
        let server = this.toServer(Math.max(0, view));
        let next = this.lastStartAtOrBefore(server) + 1;
        while (remaining > 0) {
            const end = next < this.starts.length ? this.starts[next] : Infinity;
            const length = Math.min(remaining, end - server);
            if (length > 0) {
                stretches.push([server, length]);
                remaining -= length;
            }
            if (remaining > 0) {
                server = this.starts[next] + this.counts[next];
                next += 1;
            }
        }
        return stretches;
    }

    /**
     * The pages the shown rows from `view` need, in order and once each.
     *
     * @param {number} view
     * @param {number} count
     * @param {number} blockSize
     * @param {number} lastPage
     * @returns {number[]}
     */
    pagesFor(view, count, blockSize, lastPage) {
        const size = Math.max(1, blockSize);
        /** @type {number[]} */
        const pages = [];
        for (const [server, length] of this.serverStretches(view, count)) {
            const from = Math.floor(server / size) + 1;
            const to = Math.floor((server + length - 1) / size) + 1;
            for (let page = from; page <= Math.min(to, lastPage); page++) {
                if (pages[pages.length - 1] !== page) {
                    pages.push(page);
                }
            }
        }
        return pages;
    }

    /**
     * The blocks a visible range of shown rows needs, nearest first, then the blocks of
     * `ahead` blocks' worth of shown rows in the scroll direction. It is blocksFor() of
     * app/grid-geometry over the shown rows.
     *
     * @param {number} first
     * @param {number} count
     * @param {number} blockSize
     * @param {number} serverTotal
     * @param {number} direction 1 down, -1 up, 0 still
     * @param {number} [ahead]
     * @returns {number[]}
     */
    blocksFor(first, count, blockSize, serverTotal, direction, ahead = 1) {
        const size = Math.max(1, blockSize);
        const lastPage = Math.max(1, Math.ceil(Math.max(0, serverTotal) / size));
        const shown = this.viewTotal(serverTotal);
        const pages = this.pagesFor(first, count, size, lastPage);
        const rows = Math.max(0, ahead) * size;
        let extra;
        if (direction < 0) {
            const from = Math.max(0, first - rows);
            extra = this.pagesFor(from, first - from, size, lastPage).reverse();
        } else {
            const from = first + count;
            extra = this.pagesFor(from, Math.max(0, Math.min(rows, shown - from)), size, lastPage);
        }
        for (const page of extra) {
            if (!pages.includes(page)) {
                pages.push(page);
            }
        }
        return pages;
    }

    /**
     * The runs whose first hidden row falls in a server range, as their keys.
     *
     * @param {number} from
     * @param {number} to the first server index past the range
     * @returns {string[]}
     */
    keysStartingIn(from, to) {
        const keys = [];
        for (let at = this.lastStartAtOrBefore(from - 1) + 1; at < this.starts.length && this.starts[at] < to; at++) {
            keys.push(this.keys[at]);
        }
        return keys;
    }

    /**
     * The last run whose first hidden row is at or before a server index, or -1.
     *
     * @param {number} server
     */
    lastStartAtOrBefore(server) {
        const starts = this.starts;
        if (starts.length === 0 || server < starts[0]) {
            return -1;
        }
        let low = 0;
        let high = starts.length - 1;
        while (low < high) {
            const middle = (low + high + 1) >> 1;
            if (starts[middle] <= server) {
                low = middle;
            } else {
                high = middle - 1;
            }
        }
        return low;
    }

    rebuild() {
        const runs = [...this.runs].sort((left, right) => left[1].from - right[1].from);
        this.starts = runs.map(([, run]) => run.from);
        this.counts = runs.map(([, run]) => run.count);
        this.keys = runs.map(([key]) => key);
        this.before = [];
        this.viewStarts = [];
        let hidden = 0;
        for (let at = 0; at < runs.length; at++) {
            this.before.push(hidden);
            this.viewStarts.push(this.starts[at] - hidden);
            hidden += this.counts[at];
        }
    }
}
