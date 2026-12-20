import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=flat&sort=filename")}));
vi.mock("app/detail-panel", async () => {
    const {clearRowFocus} = await import("app/row-focus");
    // The real panel clears the focus when it opens a file that has no row element.
    return {openDetailForFile: vi.fn(() => clearRowFocus())};
});
vi.mock("app/tree-view", () => ({navigateToFolderPath: vi.fn()}));
vi.mock("app/temp-filter", () => ({applyTempFilterFromUrl: vi.fn(() => false)}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const {requestJson} = await import("app/json-request");
const {MediaGrid, initMediaGrid, onMediaGrid, mixColors, ease, layoutCut, layoutFitRoom, renamedRow} = await import("../../web/assets/js/app/media-grid.js");
const {insetShadow, secondsOf} = await import("../../web/assets/js/app/grid-probe.js");
const {textState} = await import("../../web/assets/js/app/grid-cells.js");
const {clearRowFocus, focusRowKey, getFocusedKey} = await import("app/row-focus");

/**
 * The grid in jsdom: a canvas context that draws nothing and measures 7 px a character,
 * frames run by hand, and a shell five rows tall below a 36 px header.
 */
const ROW = 36;

/** @type {Array<FrameRequestCallback>} */
let frames = [];
const runFrames = () => {
    const due = frames;
    frames = [];
    due.forEach((callback) => callback(performance.now()));
};
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

function contextStub() {
    /** @type {Record<string | symbol, unknown>} */
    const state = {};
    return new Proxy(state, {
        get(target, key) {
            if (key in target) {
                return target[key];
            }
            if (key === "measureText") {
                return (/** @type {string} */ text) => ({width: String(text).length * 7, fontBoundingBoxAscent: 10, fontBoundingBoxDescent: 3});
            }
            return () => {};
        },
        set(target, key, value) {
            target[key] = value;
            return true;
        },
    });
}

/**
 * @param {number} page
 * @param {number} size
 * @param {number} total
 * @param {(index: number) => object} [make]
 */
function block(page, size, total, make) {
    const rows = [];
    for (let i = 0; i < size && (page - 1) * size + i < total; i++) {
        const index = (page - 1) * size + i;
        rows.push(make ? make(index) : {id: 1000 + index, kind: "file", attrs: {}, cells: ["Row " + index]});
    }
    return {total_rows: total, total_files: total, total_matches: null, page, per_page: size, column_keys: ["file.filename"], rows};
}

/**
 * Builds a shell holding the first block, with the header's places as a table scrolled by
 * `scrollLeft` reports them: the pinned select column stuck at 0.
 *
 * @param {object} first
 * @param {{scrollLeft?: number, view?: string}} [options]
 */
function mount(first, {scrollLeft = 0, view = "flat"} = {}) {
    document.body.innerHTML = `<div id="media-table-wrapper"><div class="virtual-table-shell media-grid-shell" data-grid="canvas" data-row-height="${ROW}" data-view="${view}">`
        + "<table class=\"media-table\"><thead><tr><th class=\"col-select\"></th><th data-column-key=\"file.filename\"></th></tr></thead></table>"
        + "<div class=\"media-grid-body\"><canvas class=\"media-grid-canvas\"></canvas></div>"
        + "<script type=\"application/json\" class=\"media-grid-block\"></script></div></div>";
    const shell = /** @type {HTMLElement} */ (document.querySelector(".virtual-table-shell"));
    /** @type {HTMLElement} */ (shell.querySelector(".media-grid-block")).textContent = JSON.stringify(first);
    const table = /** @type {HTMLElement} */ (shell.querySelector("table"));
    // jsdom has no canvas drawing, so the grid's canvas gets a context that draws nothing.
    const context = contextStub();
    /** @type {HTMLCanvasElement} */ (shell.querySelector("canvas")).getContext = /** @type {any} */ (() => context);
    Object.defineProperty(shell, "clientHeight", {value: ROW * 6});
    Object.defineProperty(shell, "clientWidth", {value: 600});
    Object.defineProperty(table, "offsetHeight", {value: ROW});
    Object.defineProperty(table, "offsetWidth", {value: 1000});
    shell.scrollLeft = scrollLeft;
    table.getBoundingClientRect = () => new DOMRect(-scrollLeft, 0, 1000, ROW);
    const [select, name] = Array.from(table.querySelectorAll("th"));
    select.style.left = "0px";
    // A pinned cell is stuck at the shell's left edge however far the table has scrolled.
    select.getBoundingClientRect = () => new DOMRect(0, 0, 32, ROW);
    name.getBoundingClientRect = () => new DOMRect(32 - scrollLeft, 0, 968, ROW);
    return {shell, grid: new MediaGrid(shell)};
}

beforeEach(() => {
    frames = [];
    vi.stubGlobal("requestAnimationFrame", (/** @type {FrameRequestCallback} */ callback) => frames.push(callback));
    vi.stubGlobal("cancelAnimationFrame", () => {});
    vi.stubGlobal("requestIdleCallback", () => 0);
    vi.stubGlobal("ResizeObserver", class {
        observe() {}
        disconnect() {}
    });
    vi.stubGlobal("matchMedia", () => ({matches: false, addEventListener() {}, removeEventListener() {}}));
    vi.mocked(requestJson).mockReset();
    vi.mocked(requestJson).mockImplementation(() => new Promise(() => {}));
});

afterEach(() => {
    clearRowFocus();
    vi.unstubAllGlobals();
    document.body.innerHTML = "";
});

describe("MediaGrid hover", () => {
    it("shows the hover again on the same row once a scroll stops", () => {
        const {grid} = mount(block(1, 50, 50));
        runFrames();
        grid.pointer = {x: 100, y: ROW * 2 + 5};
        grid.applyHover();
        expect(grid.store.get(1002).hovered).toBe(true);

        grid.onScroll();
        expect(grid.store.get(1002).hovered).toBeUndefined();
        grid.applyHover();
        expect(grid.store.get(1002).hovered).toBe(true);
    });

    it("clears one row on a scroll rather than walking every row the store holds", () => {
        const {grid} = mount(block(1, 50, 50));
        grid.store.setMany(Array.from({length: 5000}, (_, i) => i), {selected: true});
        const clearKey = vi.spyOn(grid.store, "clearKey");
        grid.onScroll();
        expect(clearKey).not.toHaveBeenCalled();
    });
});

describe("MediaGrid hover handlers", () => {
    it("tells its handlers what the resting pointer is over, once each time it changes", () => {
        const {grid} = mount(block(1, 50, 50));
        runFrames();
        /** @type {Array<any>} */
        const told = [];
        grid.onHover((hover) => told.push(hover && {id: hover.row.id, index: hover.index, columnKey: hover.columnKey, part: hover.part, tip: hover.tip}));
        grid.pointer = {x: 100, y: ROW * 2 + 5};
        grid.applyHover();
        grid.pointer = {x: 120, y: ROW * 2 + 9};
        grid.applyHover();
        expect(told).toEqual([{id: 1002, index: 2, columnKey: "file.filename", part: null, tip: null}]);

        // The select column tells the checkbox from the lane right of it.
        grid.pointer = {x: 12, y: ROW * 2 + 5};
        grid.applyHover();
        grid.pointer = {x: 28, y: ROW * 2 + 5};
        grid.applyHover();
        expect(told.slice(1).map((hover) => hover.part)).toEqual(["checkbox", "lane"]);
    });

    it("tells its handlers nothing is hovered while the table scrolls and once the pointer leaves", () => {
        const {grid} = mount(block(1, 50, 50));
        runFrames();
        /** @type {Array<any>} */
        const told = [];
        grid.onHover((hover) => told.push(hover ? hover.row.id : null));
        grid.pointer = {x: 100, y: 5};
        grid.applyHover();
        grid.onScroll();
        grid.onScroll();
        grid.applyHover();
        grid.canvas.dispatchEvent(new Event("pointerleave"));
        expect(told).toEqual([1000, null, 1000, null]);
    });

    it("names the innermost element with hover text under the pointer, and where it draws", () => {
        const cell = "<span data-tooltip=\"Outer\">ab<span title=\"Inner\">cd</span></span>ef";
        const {grid} = mount(block(1, 10, 10, (index) => ({id: 1000 + index, kind: "file", attrs: {}, cells: [cell]})));
        runFrames();
        /** @type {Array<any>} */
        const tips = [];
        grid.onHover((hover) => tips.push(hover?.tip ?? null));
        const left = grid.cellPlacement(/** @type {any} */ (grid.rowAt(0)), grid.columns[1])?.left ?? 0;
        for (const x of [3, 17, 10, 31]) {
            grid.pointer = {x: left + x, y: 5};
            grid.applyHover();
        }
        // The pointer crossed the outer element's own text, the inner one inside it, the outer
        // one again and the text after both.
        // jsdom gives an element no height, so a tip takes the row's.
        expect(tips).toEqual([
            {tooltip: "Outer", left, width: 28, height: ROW},
            {title: "Inner", left: left + 14, width: 14, height: ROW},
            {tooltip: "Outer", left, width: 28, height: ROW},
            null,
        ]);
        grid.destroy();
        expect(grid.hoverHandlers.size).toBe(0);
    });
});

describe("MediaGrid cut cells", () => {
    it("says whether a cell's content runs past its column", () => {
        const long = "x".repeat(200);
        const {grid} = mount(block(1, 10, 10, (index) => ({id: 1000 + index, kind: "file", attrs: {}, cells: [index === 1 ? long : "Row " + index]})));
        runFrames();
        expect(grid.cellCut(0, "file.filename")).toBe(false);
        expect(grid.cellCut(1, "file.filename")).toBe(true);
        expect(grid.cellCut(1, "__select")).toBe(false);
        expect(grid.cellCut(40, "file.filename")).toBe(false);
    });

    it("measures a folder row's one cell to the canvas's right edge", () => {
        const first = block(1, 10, 10, (index) => index < 2
            ? {id: "/media/" + index, kind: "folder", attrs: {}, cells: ["<span class=\"folder-name\">" + (index === 0 ? "short" : "y".repeat(90)) + "</span>"]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        // 90 characters are 630 px, past the 568 px from the select column to the canvas's edge.
        expect(grid.cellCut(0, "file.filename")).toBe(false);
        expect(grid.cellCut(1, "file.filename")).toBe(true);
    });

    it("cuts text where drawing cuts it and any other op that passes the edge", () => {
        expect(layoutCut([{t: "text", x: 0, w: 50}], 50)).toBe(false);
        expect(layoutCut([{t: "text", x: 0, w: 50}], 49.5)).toBe(true);
        expect(layoutCut([{t: "glyph", x: 40, w: 14}], 54)).toBe(false);
        expect(layoutCut([{t: "glyph", x: 40, w: 14}], 50)).toBe(true);
        expect(layoutCut([{t: "link", x: 0, w: 500}, {t: "tip", x: 0, w: 500}], 50)).toBe(false);
    });
});

describe("MediaGrid fitting a column", () => {
    it("gives the least room in which layoutCut cuts nothing", () => {
        /** @type {Array<Array<any>>} */
        const cells = [
            [{t: "text", x: 0, w: 49.2}],
            [{t: "text", x: 3.5, w: 20}],
            [{t: "glyph", x: 40, w: 14}],
            [{t: "rect", x: 2, w: 30.25}, {t: "text", x: 6, w: 18.6}],
            [{t: "link", x: 0, w: 500}, {t: "tip", x: 0, w: 500}, {t: "text", x: 0, w: 10}],
        ];
        for (const ops of cells) {
            const room = layoutFitRoom(ops);
            expect(layoutCut(ops, room)).toBe(false);
            expect(layoutCut(ops, room - 1)).toBe(true);
        }
        expect(layoutFitRoom([])).toBe(0);
    });

    it("fits a thin bar under or above a number to the number, and keeps a little room after it", () => {
        const text = {t: "text", s: "214.70 KB", x: 0, w: 57.3};
        expect(layoutFitRoom([text, {t: "shape", kind: "under", x: 0, w: 110, fit: 57.3}])).toBe(64);
        expect(layoutFitRoom([{...text, x: 4}, {t: "shape", kind: "above", x: 4, w: 110, fit: 57.3}])).toBe(68);
        expect(layoutFitRoom([{t: "shape", kind: "under", x: 0, w: 40, fit: 57.3}])).toBe(46);
    });

    it("fits a thin bar with no number to the bar, and keeps a little room after it", () => {
        expect(layoutFitRoom([{t: "shape", kind: "under", x: 0, w: 110}])).toBe(115.5);
        expect(layoutFitRoom([{t: "shape", kind: "above", x: 4, w: 110}])).toBe(119.5);
        expect(layoutFitRoom([{t: "shape", kind: "bar", x: 0, w: 90}])).toBe(89.5);
    });

    it("counts a thin bar under or above a number as drawn shorter, never as cut", () => {
        const ops = [{t: "text", s: "5.53 TB", x: 0, w: 44}, {t: "shape", kind: "under", x: 0, w: 110, fit: 44}];
        expect(layoutCut(ops, 60)).toBe(false);
        expect(layoutCut(ops, 30)).toBe(true);
        expect(layoutCut([{t: "shape", kind: "bar", x: 0, w: 90}], 60)).toBe(true);
    });

    it("measures the widest held file cell and leaves folder rows out", () => {
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/a", kind: "folder", attrs: {}, cells: ["<span class=\"folder-name\">" + "y".repeat(90) + "</span>"]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [index === 4 ? "x".repeat(30) : "Row " + index]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        const width = grid.fitWidth("file.filename");
        // 30 characters at 7 px, after the filename column's 22 px icon slot and its gap.
        expect(width).toBeGreaterThanOrEqual(210);
        expect(width).toBeLessThan(90 * 7);
        grid.columns[1].width = width;
        expect(grid.cellCut(4, "file.filename")).toBe(false);
        grid.columns[1].width = width - 1;
        expect(grid.cellCut(4, "file.filename")).toBe(true);
        expect(grid.fitWidth("__select")).toBe(0);
        expect(grid.fitWidth("no.such_column")).toBe(0);
        grid.destroy();
        expect(grid.fitWidth("file.filename")).toBe(0);
    });

    it("measures a folder row's value in a column its name leaves, so a folder's size wider than every file's is not cut", () => {
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/a", kind: "folder", attrs: {path: "/media/a"}, cells: ["<span class=\"folder-name\">a</span>"]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: ["Row " + index]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        const files = grid.fitWidth("file.filename");
        // Folder view shows the folder's own value, such as its size, in a column its name does not run over.
        grid.folderValues = new Map([["/media/a", {"file.filename": "x".repeat(30)}]]);
        grid.folderSpan = () => ({keys: new Set(["file.title"]), width: 200});
        const width = grid.fitWidth("file.filename");
        expect(width).toBeGreaterThan(files);
        expect(width).toBeGreaterThanOrEqual(210);
        grid.columns[1].width = width;
        expect(grid.cellCut(0, "file.filename")).toBe(false);
        grid.columns[1].width = width - 1;
        expect(grid.cellCut(0, "file.filename")).toBe(true);
        expect(grid.fitWidth("file.filename", [first.rows[0]])).toBe(width);
        // A folder whose name runs over the column shows no value in it.
        grid.folderSpan = () => ({keys: new Set(["file.filename"]), width: 200});
        expect(grid.fitWidth("file.filename")).toBe(files);
    });

    it("gives a number, with or without a thin bar under it, the width an Auto column's level holds, where the column's col names one", () => {
        const {grid} = mount(block(1, 10, 10));
        runFrames();
        grid.table.insertAdjacentHTML("afterbegin", "<colgroup><col class=\"col-select\"><col data-column-key=\"file.filename\" data-auto-bar-width=\"120px\"></colgroup>");
        grid.readColumns();
        const number = {t: "text", s: "5.53 GB", x: 0, w: 49};
        const bar = {t: "shape", kind: "under", x: 0, w: 110, fit: 49};
        /** @type {any[]} */
        let ops = [number, bar];
        grid.rowLayout = () => ({ops, width: 0, clip: false});
        grid.probe.style = /** @type {any} */ (() => ({paddingLeft: 8, paddingRight: 8}));
        expect(grid.fitWidth("file.filename")).toBe(120);
        // A number with no bar, such as the size of a file no title is matched to, takes the
        // level too, so a bar in a row loaded later is as long as the column; a number wider
        // than the level fits the number.
        ops = [number];
        expect(grid.fitWidth("file.filename")).toBe(120);
        ops = [{...number, w: 200}];
        expect(grid.fitWidth("file.filename")).toBe(216);
        ops = [{...number, w: 200}, {...bar, fit: 200}];
        expect(grid.fitWidth("file.filename")).toBe(216);
        // A column whose col names no width, as Overall Bit Rate's, fits the number and the room after the bar.
        grid.table.querySelector("col[data-column-key=\"file.filename\"]")?.removeAttribute("data-auto-bar-width");
        grid.readColumns();
        ops = [number, bar];
        expect(grid.fitWidth("file.filename")).toBe(71);
    });

    it("reads the columns again when a header cell's width changes", () => {
        /** @type {Array<{callback: ResizeObserverCallback, targets: Element[]}>} */
        const observers = [];
        vi.stubGlobal("ResizeObserver", class {
            /** @param {ResizeObserverCallback} callback */
            constructor(callback) {
                this.entry = {callback, targets: /** @type {Element[]} */ ([])};
                observers.push(this.entry);
            }
            /** @param {Element} target */
            observe(target) {
                this.entry.targets.push(target);
            }
            disconnect() {}
        });
        const {shell, grid} = mount(block(1, 10, 10));
        const name = /** @type {HTMLElement} */ (shell.querySelector("th[data-column-key]"));
        expect(observers[0].targets).toContain(name);
        name.getBoundingClientRect = () => new DOMRect(32, 0, 400, ROW);
        observers[0].callback([], /** @type {any} */ (null));
        expect(grid.columns[1].width).toBe(400);

        // A feature that wrote a width reads it at once, before any frame draws.
        name.getBoundingClientRect = () => new DOMRect(32, 0, 250, ROW);
        grid.columnsChanged();
        expect(grid.columns[1].width).toBe(250);
        grid.destroy();
        name.getBoundingClientRect = () => new DOMRect(32, 0, 90, ROW);
        grid.columnsChanged();
        expect(grid.columns[1].width).toBe(250);
    });
});

describe("MediaGrid reload", () => {
    it("keeps the rows drawn, counts again and keeps the anchor in place", async () => {
        const {shell, grid} = mount(block(1, 50, 50));
        runFrames();
        /** @type {string[]} */
        const urls = [];
        /** @type {Array<(value: any) => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation((url) => {
            urls.push(String(url));
            return new Promise((done) => { answers.push(done); });
        });

        grid.reload({anchor: 1003});
        runFrames();
        expect(grid.rowAt(3)?.id).toBe(1003);
        expect(urls).toHaveLength(1);
        expect(urls[0]).not.toContain("known_total_rows");

        // Two rows above the anchor went, so it moved up two places and the table shrank.
        const fresh = block(1, 50, 48, (index) => ({id: 1000 + index + 2, kind: "file", attrs: {}, cells: [""]}));
        answers[0]({ok: true, data: {data: fresh}, message: "", status: 200});
        await flush();
        expect(grid.totalRows).toBe(48);
        expect(grid.rowAt(1)?.id).toBe(1003);
        expect(shell.scrollTop).toBe(0);
    });

    it.each([[true, 4], [false, 0]])("keeps the place most rows moved to where folders show values: %s", async (values, place) => {
        const {shell, grid} = mount(block(1, 50, 50));
        runFrames();
        grid.folderValues = values ? new Map() : null;
        shell.scrollTop = ROW * 10;
        grid.onScroll();
        runFrames();
        const answers = [];
        vi.mocked(requestJson).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        grid.reload();
        runFrames();
        // The top row went to the start, and six rows above the others went away.
        const ids = [1010, ...Array.from({length: 49}, (_, index) => 1000 + index).filter((id) => id !== 1010).slice(6)];
        const fresh = block(1, 50, ids.length, (index) => ({id: ids[index], kind: "file", attrs: {}, cells: [""]}));
        answers[0]({ok: true, data: {data: fresh}, message: "", status: 200});
        await flush();
        expect(shell.scrollTop).toBe(ROW * place);
    });

    it("gives the anchor up once the visible blocks are in without it", async () => {
        const {shell, grid} = mount(block(1, 10, 200));
        runFrames();
        /** @type {Map<number, (value: any) => void>} */
        const answers = new Map();
        vi.mocked(requestJson).mockImplementation((url) => {
            const page = Number(new URL(String(url), "http://x").searchParams.get("page"));
            return new Promise((done) => { answers.set(page, done); });
        });
        grid.reload({anchor: 1003});
        runFrames();
        const answer = (/** @type {number} */ page, /** @type {number} */ offset) => {
            answers.get(page)?.({ok: true, data: {data: block(page, 10, 200, (index) => ({id: 5000 + index + offset, kind: "file", attrs: {}, cells: [""]}))}, message: "", status: 200});
        };
        answer(1, 0);
        await flush();
        expect(grid.pendingAnchor).toBeNull();

        // The reader scrolls on, and the block that holds the anchor arrives with nothing to move.
        shell.scrollTop = ROW * 30;
        grid.onScroll();
        runFrames();
        expect(answers.has(4)).toBe(true);
        answers.get(4)?.({ok: true, data: {data: block(4, 10, 200, (index) => ({id: index === 35 ? 1003 : 6000 + index, kind: "file", attrs: {}, cells: [""]}))}, message: "", status: 200});
        await flush();
        expect(shell.scrollTop).toBe(ROW * 30);
    });
});

describe("MediaGrid reload after rows left", () => {
    /** Answers each block with the rows `ids` holds now, 10 a block, and records the pages asked for. */
    function serve(/** @type {number[]} */ ids) {
        /** @type {string[]} */
        const asked = [];
        vi.mocked(requestJson).mockImplementation((url) => {
            const params = new URL(String(url), "http://x").searchParams;
            const page = Number(params.get("page"));
            asked.push(page + (params.has("known_total_rows") ? " counted before" : ""));
            const held = ids.slice((page - 1) * 10, page * 10);
            const fresh = {...block(page, 10, ids.length), rows: held.map((id) => ({id, kind: "file", attrs: {}, cells: [""]}))};
            return Promise.resolve({ok: true, data: {data: fresh}, message: "", status: 200});
        });
        return asked;
    }
    const ids = (/** @type {number} */ from, /** @type {number} */ to) => Array.from({length: to - from}, (_, index) => 1000 + from + index);

    /** A table of 200 rows scrolled to row 100, with the blocks on screen held. */
    async function scrolled() {
        serve(ids(0, 200));
        const {shell, grid} = mount(block(1, 10, 200));
        shell.scrollTop = ROW * 100;
        grid.onScroll();
        runFrames();
        await flush();
        runFrames();
        expect(grid.rowAt(100)?.id).toBe(1100);
        return {shell, grid};
    }

    it("keeps the top row in place where the caller says that its block is, whatever went above", async () => {
        const {shell, grid} = await scrolled();
        // Ninety rows above the screen went, so the top row is the eleventh.
        const asked = serve([...ids(0, 10), ...ids(100, 200)]);
        const locate = vi.fn(() => Promise.resolve(10));

        const arrived = await grid.reloadAfterRemoval({locate});
        runFrames();

        expect(locate.mock.calls[0][0][0]).toMatchObject({server: 100, row: {id: 1100}});
        expect(arrived?.rows[0].id).toBe(1100);
        expect(asked.slice(0, 2)).toEqual(["11", "2"]);
        expect(grid.totalRows).toBe(110);
        expect(shell.scrollTop).toBe(ROW * 10);
        expect(grid.rowAt(grid.visibleRange().first)?.id).toBe(1100);
    });

    it("looks in the blocks before when nothing says where the top row is, as far back as the rows that went reach", async () => {
        const {shell, grid} = await scrolled();
        const asked = serve([...ids(0, 70), ...ids(100, 200)]);

        await grid.reloadAfterRemoval();

        expect(asked.slice(0, 4)).toEqual(["11", "10", "9", "8"]);
        expect(shell.scrollTop).toBe(ROW * 70);
    });

    it("keeps the top row in place when a run brings rows above it, whether or not the caller says where it is", async () => {
        for (const locate of [undefined, () => Promise.resolve(150)]) {
            const {shell, grid} = await scrolled();
            const asked = serve([...ids(0, 10), ...ids(500, 550), ...ids(10, 200)]);

            await grid.reloadAfterRemoval(locate ? {locate} : {});
            runFrames();

            expect(asked.slice(0, 2)).toEqual(["11", "16"]);
            expect(shell.scrollTop).toBe(ROW * 150);
            expect(grid.rowAt(grid.visibleRange().first)?.id).toBe(1100);
        }
    });

    it("gives the place of a whole screen of rows that went to the next row that stayed", async () => {
        const {shell, grid} = await scrolled();
        const {count} = grid.visibleRange();
        const last = 100 + count + 2;
        expect(grid.rowAt(last)).not.toBeNull();
        serve([...ids(0, 95), ...ids(last, 200)]);

        await grid.reloadAfterRemoval();
        runFrames();

        expect(shell.scrollTop).toBe(ROW * 95);
        expect(grid.rowAt(grid.visibleRange().first)?.id).toBe(1000 + last);
    });

    it("keeps the row that the reader scrolled to while the block was on its way", async () => {
        const {shell, grid} = await scrolled();
        serve([...ids(0, 98), ...ids(100, 200)]);
        const reload = grid.reloadAfterRemoval();
        shell.scrollTop = ROW * 102;
        grid.onScroll();
        runFrames();
        await reload;
        expect(shell.scrollTop).toBe(ROW * 100);
        expect(grid.rowAt(100)?.id).toBe(1102);
    });

    it("leaves the work to a plain reload when no row of the screen is found, or the request fails", async () => {
        const {grid} = await scrolled();
        const reload = vi.spyOn(grid, "reload");
        serve(ids(500, 520));
        expect(await grid.reloadAfterRemoval()).toBeNull();
        expect(reload).toHaveBeenCalledTimes(1);

        vi.mocked(requestJson).mockResolvedValue({ok: false, data: null, message: "", status: 500});
        expect(await grid.reloadAfterRemoval()).toBeNull();
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it("gives way to a newer change", async () => {
        const {grid} = await scrolled();
        serve([...ids(0, 98), ...ids(100, 200)]);
        const first = grid.reloadAfterRemoval();
        const second = grid.reloadAfterRemoval();
        expect(await first).toBeNull();
        expect((await second)?.total_rows).toBe(198);
    });
});

describe("MediaGrid lifetime", () => {
    it("draws and fetches nothing after destroy", () => {
        const {shell, grid} = mount(block(1, 10, 200));
        runFrames();
        const asked = vi.mocked(requestJson).mock.calls.length;
        grid.destroy();
        shell.scrollTop = ROW * 100;
        grid.store.set(1001, {selected: true});
        grid.invalidate();
        expect(frames).toHaveLength(0);
        expect(requestJson).toHaveBeenCalledTimes(asked);
    });

    it("reads its colors again when Grid Lines changes on the wrapper, and not after destroy", async () => {
        const {grid} = mount(block(1, 10, 200));
        const wrapper = /** @type {HTMLElement} */ (document.getElementById("media-table-wrapper"));
        const restyle = vi.spyOn(grid, "restyle");
        wrapper.setAttribute("data-grid-lines", "0");
        await flush();
        expect(restyle).toHaveBeenCalledTimes(1);
        wrapper.setAttribute("data-row-checkboxes", "1");
        await flush();
        expect(restyle).toHaveBeenCalledTimes(1);
        grid.destroy();
        wrapper.setAttribute("data-grid-lines", "1");
        await flush();
        expect(restyle).toHaveBeenCalledTimes(1);
    });

    it("fetches where a drag of the scrollbar stops, not the pages it passes", () => {
        vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout", "performance"]});
        try {
            const {shell, grid} = mount(block(1, 10, 2000));
            runFrames();
            const asked = () => vi.mocked(requestJson).mock.calls
                .map(([url]) => Number(new URL(String(url), "http://x").searchParams.get("page")));
            const before = asked().length;
            for (const row of [300, 600, 900, 1200, 1500]) {
                shell.scrollTop = ROW * row;
                grid.onScroll();
                runFrames();
                vi.advanceTimersByTime(16);
            }
            // The first jump fetches at once, as a click on the track would, and the drag's
            // later frames fetch nothing.
            const during = asked().slice(before);
            expect(during.length).toBeGreaterThan(0);
            expect(during.every((page) => page >= 31 && page <= 37)).toBe(true);

            vi.advanceTimersByTime(150);
            runFrames();
            expect(asked().slice(before + during.length)[0]).toBe(151);
            expect(asked().some((page) => page > 37 && page < 151)).toBe(false);
        } finally {
            vi.useRealTimers();
        }
    });

    it("gives a block request a deadline and cancels it on destroy", () => {
        const {shell, grid} = mount(block(1, 10, 200));
        runFrames();
        /** @type {AbortSignal | undefined} */
        let signal;
        vi.mocked(requestJson).mockImplementation((url, options) => {
            signal = options?.signal ?? undefined;
            return new Promise(() => {});
        });
        shell.scrollTop = ROW * 30;
        grid.onScroll();
        runFrames();
        expect(signal?.aborted).toBe(false);
        grid.destroy();
        expect(signal?.aborted).toBe(true);
    });
});

describe("MediaGrid columns and hit testing", () => {
    it("places a pinned column where it sits even when read while the table is scrolled", () => {
        const {grid} = mount(block(1, 10, 10), {scrollLeft: 300});
        expect(grid.columns.map((column) => [column.key, column.x])).toEqual([["__select", 0], ["file.filename", 32]]);
    });

    it("hits a folder row's crumb where it draws while the table is scrolled sideways", () => {
        const crumb = "<span class=\"folder-name\"><span class=\"path-crumb path-crumb--clickable\" data-path=\"/media/tv\">tv</span></span>";
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {}, cells: [crumb]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {scrollLeft: 300, view: "folder"});
        runFrames();
        // The folder's cell starts right of the select column, so its first crumb is there.
        expect(grid.hit(32 + 5, 5)?.act).toEqual({path: "/media/tv"});
        expect(grid.hit(32 + 40, 5)?.act).toBeNull();
    });
});

describe("MediaGrid surface for the keys", () => {
    it("tells its settle handlers once it stops drawing, and not after it goes", () => {
        vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout"]});
        const {grid} = mount(block(1, 10, 200));
        const settled = vi.fn();
        grid.onSettle(settled);
        runFrames();
        grid.invalidate();
        runFrames();
        vi.advanceTimersByTime(100);
        expect(settled).not.toHaveBeenCalled();
        vi.advanceTimersByTime(100);
        expect(settled).toHaveBeenCalledTimes(1);
        grid.invalidate();
        runFrames();
        grid.destroy();
        vi.advanceTimersByTime(500);
        expect(settled).toHaveBeenCalledTimes(1);
        vi.useRealTimers();
    });

    it("gives the page's whole rows, the column keys and cells, and a row's place", () => {
        const {grid} = mount(block(1, 10, 200));
        runFrames();
        expect(grid.pageRows()).toBe(5);
        expect(grid.columnKeys()).toEqual(["file.filename"]);
        const row = /** @type {any} */ (grid.rowAt(2));
        expect(grid.cellHtml(row, "file.filename")).toBe("Row 2");
        expect(grid.cellHtml(row, "file.size")).toBe("");
        expect(grid.rowRect(2)?.y).toBe(ROW * 2);
        expect(grid.rowRect(40)).toBeNull();
    });

    it("scrolls to a row and reads its new top at once, so a second move starts from there", () => {
        const {shell, grid} = mount(block(1, 10, 200));
        runFrames();
        grid.scrollToIndex(20);
        expect(shell.scrollTop).toBe(ROW * 21 - ROW * 5);
        expect(grid.visibleRange().first).toBe(16);
        grid.scrollToIndex(20);
        expect(shell.scrollTop).toBe(ROW * 16);
    });
});

/**
 * A folder view's block: a folder row every `every` rows, followed by its files.
 *
 * @param {number} page
 * @param {number} size
 * @param {number} total
 * @param {number} every
 * @param {number} [shift] how many rows were removed before this block's first row
 */
function folderBlock(page, size, total, every, shift = 0) {
    return block(page, size, total, (index) => {
        const at = index + shift;
        return at % every === 0
            ? {id: "/f" + at, kind: "folder", attrs: {file_count: every - 1}, cells: [""]}
            : {id: 1000 + at, kind: "file", attrs: {}, cells: [""]};
    });
}

describe("MediaGrid collapsing every folder at once", () => {
    /** Every folder of a folderBlock() view of `total` rows, as Folder view's outline places them. */
    const everyFolder = (/** @type {number} */ total) => {
        /** @type {Array<[string, number, number]>} */
        const runs = [];
        for (let at = 0; at < total; at += 10) {
            runs.push(["/f" + at, at + 1, 9]);
        }
        return runs;
    };

    it("collapses every folder in one change, keeps the top row's folder in place, and expands them all again", () => {
        // A file row names its folder, as Folder view's rows do.
        const {shell, grid} = mount(block(1, 100, 100, (index) => index % 10 === 0
            ? {id: "/f" + index, kind: "folder", attrs: {file_count: 9}, cells: [""]}
            : {id: 1000 + index, kind: "file", attrs: {parent_path: "/f" + (index - index % 10)}, cells: [""]}), {view: "folder"});
        runFrames();
        shell.scrollTop = ROW * 12;
        grid.onScroll();
        runFrames();

        expect(grid.collapseFolders(everyFolder(100))).toBe(10);
        expect(grid.rowCount).toBe(10);
        expect(grid.rowAt(1)?.id).toBe("/f10");
        expect(grid.rowAt(9)?.id).toBe("/f90");
        expect(grid.store.get("/f50").collapsed).toBe(true);
        // The top row was a file of /f10, whose row was two rows above the top and stays there.
        expect(shell.scrollTop).toBe(ROW + 2 * ROW);

        expect(grid.expandFolders()).toBe(10);
        expect(grid.rowCount).toBe(100);
        expect(grid.rowAt(11)?.id).toBe(1011);
        expect(grid.store.get("/f50").collapsed).toBeFalsy();
        expect(grid.expandFolders()).toBe(0);
    });

    it("moves a run the held rows place elsewhere to where they put it, and forgets a folder collapsed before", () => {
        const {grid} = mount(folderBlock(1, 100, 100, 10), {view: "folder"});
        runFrames();
        grid.collapse("/f90");
        const runs = everyFolder(100).filter(([key]) => key !== "/f90").map(([key, from, count]) => (key === "/f20" ? [key, from + 1, count] : [key, from, count]));

        expect(grid.collapseFolders(/** @type {Array<[string, number, number]>} */ (runs))).toBe(9);

        expect(grid.rowMap.get("/f20")).toEqual({from: 21, count: 9});
        expect(grid.isCollapsed("/f90")).toBe(false);
        expect(grid.store.get("/f90").collapsed).toBeFalsy();
        expect(grid.rowCount).toBe(100 - 9 * 9);
    });
});

describe("MediaGrid collapsed folders", () => {
    it("hides a folder's files, maps every index past them and keeps the folder in place", () => {
        const {shell, grid} = mount(folderBlock(1, 100, 100, 10), {view: "folder"});
        runFrames();
        shell.scrollTop = ROW * 12;
        grid.onScroll();
        runFrames();
        expect(grid.collapse("/f10")).toBe(true);
        expect(grid.rowCount).toBe(91);
        expect(grid.rowAt(10)?.id).toBe("/f10");
        expect(grid.rowAt(11)?.id).toBe("/f20");
        expect(grid.indexOfId(1015)).toBe(-1);
        expect(grid.indexOfId(1021)).toBe(12);
        expect(grid.store.get("/f10").collapsed).toBe(true);
        // The folder row was two rows above the top, and stays there.
        expect(shell.scrollTop).toBe(ROW * 12);

        expect(grid.expand("/f10")).toBe(true);
        expect(grid.rowCount).toBe(100);
        expect(grid.rowAt(11)?.id).toBe(1011);
        expect(grid.store.get("/f10").collapsed).toBeUndefined();
        expect(grid.expand("/f10")).toBe(false);
    });

    it("refuses a file row and a folder row it does not hold", () => {
        const {grid} = mount(folderBlock(1, 100, 100, 10), {view: "folder"});
        expect(grid.collapse(1001)).toBe(false);
        expect(grid.collapse("/elsewhere")).toBe(false);
        expect(grid.rowCount).toBe(100);
    });

    it("keeps the folder in place under the height cap, where the count moves every row", () => {
        const total = 1_000_000;
        const {shell, grid} = mount(folderBlock(1, 100, total, 10), {view: "folder"});
        runFrames();
        expect(grid.heights.compressed).toBe(true);
        expect(grid.collapse("/f0")).toBe(true);
        runFrames();
        expect(grid.rowAt(0)?.id).toBe("/f0");
        expect(grid.visibleRange().first).toBe(0);
        expect(shell.scrollTop).toBe(0);
    });

    it("asks for no page a collapsed folder hides", () => {
        const first = block(1, 10, 1000, (index) => index === 0
            ? {id: "/big", kind: "folder", attrs: {file_count: 500}, cells: [""]}
            : {id: 1000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        /** @type {number[]} */
        const pages = [];
        vi.mocked(requestJson).mockImplementation((url) => {
            pages.push(Number(new URL(String(url), "http://x").searchParams.get("page")));
            return new Promise(() => {});
        });
        grid.collapse("/big");
        runFrames();
        // Shown rows 1 to 5 are server rows 501 to 505, on page 51, then a block ahead.
        expect(pages).toEqual([51, 52]);
    });

    it("moves a collapsed folder a block finds elsewhere, and expands one no longer there", async () => {
        const {grid} = mount(folderBlock(1, 50, 50, 10), {view: "folder"});
        runFrames();
        grid.collapse("/f10");
        grid.collapse("/f30");
        /** @type {Array<(value: any) => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        grid.reload();
        runFrames();
        // The block now starts two rows later, and holds no "/f30".
        const fresh = folderBlock(1, 50, 48, 10, 2);
        fresh.rows = fresh.rows.filter((row) => row.id !== "/f30");
        answers[0]({ok: true, data: {data: fresh}, message: "", status: 200});
        await flush();
        expect(grid.isCollapsed("/f30")).toBe(false);
        expect(grid.store.get("/f30").collapsed).toBeUndefined();
        expect(grid.rowMap.get("/f10")).toEqual({from: 9, count: 9});
        expect(grid.rowAt(8)?.id).toBe("/f10");
        expect(grid.rowAt(9)?.id).toBe("/f20");
    });

    it("expands a collapsed folder off the reloaded pages once the row count changed", async () => {
        const {shell, grid} = mount(folderBlock(1, 10, 200, 10), {view: "folder"});
        runFrames();
        grid.collapse("/f0");
        /** @type {Map<number, (value: any) => void>} */
        const answers = new Map();
        vi.mocked(requestJson).mockImplementation((url) => {
            const page = Number(new URL(String(url), "http://x").searchParams.get("page"));
            return new Promise((done) => { answers.set(page, done); });
        });
        shell.scrollTop = ROW * 30;
        grid.onScroll();
        runFrames();
        grid.reload();
        runFrames();
        expect(grid.reloadPages?.has(1)).toBe(false);
        const page = Math.min(...grid.reloadPages || []);
        answers.get(page)?.({ok: true, data: {data: folderBlock(page, 10, 199, 10)}, message: "", status: 200});
        await flush();
        expect(grid.isCollapsed("/f0")).toBe(false);
        expect(grid.rowCount).toBe(199);
    });

    it("hits the folder's button as a toggle and its name as nothing", () => {
        // jsdom has no icon font, so a character stands in for the button's icons.
        const button = "<button class=\"folder-expand-btn\">F</button><span class=\"folder-name\">Season 01</span>";
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {file_count: 9}, cells: [button]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        expect(grid.hit(32 + 2, 5)?.act).toEqual({toggle: true});
        expect(grid.hit(32 + 30, 5)?.act).toBeNull();
    });
});

describe("MediaGrid default click", () => {
    it("focuses a folder row as it does a file row, and moves the focus between them", () => {
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {file_count: 9}, cells: [""]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        const click = (/** @type {number} */ y) => grid.dispatch("click", /** @type {any} */ ({offsetX: 300, offsetY: y, detail: 1}));
        click(ROW + 5);
        expect(grid.store.get(2001).focused).toBe(true);
        click(5);
        expect(grid.store.get("/media/tv").focused).toBe(true);
        expect(grid.store.get(2001).focused).toBeUndefined();
    });
});

describe("MediaGrid surface for features", () => {
    it("hands each new grid to a feature and tells it the rows of each block that arrives", async () => {
        const {shell} = mount(block(1, 10, 30));
        const bound = vi.fn();
        const stop = onMediaGrid(bound);
        const grid = /** @type {any} */ (initMediaGrid());
        stop();
        expect(bound).toHaveBeenCalledWith(grid);
        expect([...grid.heldRows()].map((/** @type {any} */ row) => row.id)).toHaveLength(10);
        expect(grid.allRows()).toBeNull();

        const arrived = vi.fn();
        grid.onRows(arrived);
        vi.mocked(requestJson).mockImplementation((url) => {
            const page = Number(new URL(String(url), "http://x").searchParams.get("page"));
            return Promise.resolve({ok: true, data: {data: block(page, 10, 30)}, message: "", status: 200});
        });
        for (const top of [ROW * 8, ROW * 20]) {
            shell.scrollTop = top;
            grid.onScroll();
            runFrames();
            await flush();
        }
        expect(arrived).toHaveBeenCalledTimes(2);
        expect(grid.allRows()?.map((/** @type {any} */ row) => row.id)).toEqual(Array.from({length: 30}, (_, i) => 1000 + i));
        grid.destroy();
    });

    it("draws the focus app/row-focus names, a folder by its path, and a click moves it", () => {
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {}, cells: [""]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        focusRowKey("path:/media/tv");
        expect(grid.store.get("/media/tv").focused).toBe(true);

        grid.dispatch("click", /** @type {any} */ ({offsetX: 200, offsetY: ROW * 2 + 5}));
        expect(getFocusedKey()).toBe("2002");
        expect(grid.store.get("/media/tv").focused).toBeUndefined();
        expect(grid.store.get(2002).focused).toBe(true);

        grid.destroy();
        focusRowKey("2003");
        expect(grid.store.get(2003).focused).toBeUndefined();
    });
});

/**
 * A tree view's list: a library root, a folder in it with two files, a message row.
 */
function treeList() {
    return [
        {id: "/lib", kind: "folder", attrs: {path: "/lib", depth: 1, library_root: true}, cells: [""]},
        {id: "/lib/Show", kind: "folder", attrs: {path: "/lib/Show", depth: 2}, cells: [""]},
        {id: 3001, kind: "file", attrs: {depth: 3, parent_path: "/lib/Show"}, cells: ["a"]},
        {id: 3002, kind: "file", attrs: {depth: 3, parent_path: "/lib/Show", placeholder: true}, cells: ["b"]},
        {id: "message:/lib/Show", kind: "message", attrs: {depth: 3, parent_path: "/lib/Show"}, cells: ["No files"]},
    ];
}

describe("MediaGrid list mode", () => {
    it("holds every row of the list and fetches nothing, a reload included", () => {
        const rows = treeList();
        const {grid} = mount({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows, source: "list"}, {view: "tree"});
        runFrames();
        expect(grid.listMode).toBe(true);
        expect(grid.rowCount).toBe(5);
        expect(grid.allRows()?.map((row) => row.id)).toEqual(rows.map((row) => row.id));
        grid.reload();
        runFrames();
        expect(requestJson).not.toHaveBeenCalled();
        expect(grid.rowAt(4)?.kind).toBe("message");
    });

    it("replaces its rows, keeps a row in place and hands the added rows on", () => {
        const many = Array.from({length: 40}, (_, index) => ({id: "/lib/" + index, kind: "folder", attrs: {depth: 2}, cells: [""]}));
        const {shell, grid} = mount({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows: many, source: "list"}, {view: "tree"});
        runFrames();
        shell.scrollTop = ROW * 20;
        grid.onScroll();
        runFrames();
        const arrived = vi.fn();
        grid.onRows(arrived);
        const added = Array.from({length: 5}, (_, index) => ({id: 9000 + index, kind: "file", attrs: {depth: 3}, cells: [""]}));
        // Five rows open above the kept row, which stays where it was on screen.
        const next = [...many.slice(0, 10), ...added, ...many.slice(10)];
        expect(grid.setRows(next, {keep: "/lib/22", added})).toBe(true);
        expect(grid.rowCount).toBe(45);
        expect(grid.indexOfId("/lib/22")).toBe(27);
        expect(shell.scrollTop).toBe(ROW * 25);
        expect(arrived).toHaveBeenCalledWith(added);
    });

    it("refuses new rows on a paged grid", () => {
        const {grid} = mount(block(1, 10, 10));
        expect(grid.setRows([])).toBe(false);
        expect(grid.rowCount).toBe(10);
    });

    /**
     * Tree Guide Lines: each row draws the lines of the open folders it lies in from its own depth
     * and the next row's, a line ending halfway down the last row of its folder, and a tick into
     * each row from the folder that holds it.
     */
    describe("tree guide lines", () => {
        const depths = [1, 2, 3, 2, 1];
        const rows = depths.map((depth, index) => ({id: "/r/" + index, kind: index === 2 || index === 3 ? "file" : "folder", attrs: {depth}, cells: [""]}));
        const listBlock = () => ({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows, source: "list"});

        /** @param {string} guides the wrapper's data-tree-guide-lines, or "" for none */
        function drawn(guides, view = "tree") {
            const {grid} = mount(listBlock(), {view});
            const wrapper = /** @type {HTMLElement} */ (document.getElementById("media-table-wrapper"));
            if (guides !== "") {
                wrapper.dataset.treeGuideLines = guides;
            }
            grid.guideLines = guides === "1";
            grid.colors.guide = "guide-color";
            vi.spyOn(grid, "guideOffset").mockImplementation((/** @type {number} */ level) => level * 100);
            vi.spyOn(grid, "folderCellX").mockReturnValue(0);
            /** @type {number[][]} */
            const rects = [];
            const ctx = /** @type {any} */ (grid.ctx);
            ctx.fillRect = (/** @type {number} */ x, /** @type {number} */ y, /** @type {number} */ w, /** @type {number} */ h) => {
                if (ctx.fillStyle === "guide-color") {
                    rects.push([x, y, w, h]);
                }
            };
            grid.invalidate();
            runFrames();
            return rects;
        }

        it("draws each open folder's line down to its last row, and a tick into each row it holds", () => {
            const half = ROW / 2;
            const line = (/** @type {number} */ level, /** @type {number} */ row, /** @type {boolean} */ full) => [level * 100, row * ROW, 1, full ? ROW : half + 1];
            const tick = (/** @type {number} */ level, /** @type {number} */ row) => [level * 100 + 1, row * ROW + half, 8, 1];
            expect(drawn("1")).toEqual([
                line(1, 1, true), tick(1, 1),
                line(1, 2, true), line(2, 2, false), tick(2, 2),
                line(1, 3, false), tick(1, 3),
            ]);
        });

        it("draws nothing while the setting is off or outside Tree view", () => {
            expect(drawn("0")).toEqual([]);
            expect(drawn("1", "folder")).toEqual([]);
        });

        it("follows the setting on the wrapper", async () => {
            const {grid} = mount(listBlock(), {view: "tree"});
            expect(grid.guideLines).toBe(false);
            const wrapper = /** @type {HTMLElement} */ (document.getElementById("media-table-wrapper"));
            wrapper.dataset.treeGuideLines = "1";
            await flush();
            expect(grid.guideLines).toBe(true);
            wrapper.dataset.treeGuideLines = "0";
            await flush();
            expect(grid.guideLines).toBe(false);
        });
    });

    it("measures a tree row at its depth, with its root and placeholder classes", () => {
        const rows = treeList();
        const {grid} = mount({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows, source: "list"}, {view: "tree"});
        const column = /** @type {any} */ (grid.columns.find((candidate) => candidate.key === "file.filename"));
        expect(grid.folderContext(rows[0])).toBe("folder+folder-row--library-root");
        expect(grid.folderContext(rows[1])).toBe("folder@2");
        expect(grid.contextFor(column, rows[2])).toBe("lead-filename@3");
        expect(grid.contextFor(column, rows[3])).toBe("lead-filename@3+row-placeholder");
        // A tree view search lists files with no depth, one level in.
        expect(grid.contextFor(column, {id: 1, kind: "file", attrs: {}, cells: []})).toBe("lead-filename@1");

        const root = grid.probe.rootFor("lead-filename@3+row-placeholder");
        const row = /** @type {HTMLElement} */ (root.closest("tr"));
        expect(row.style.getPropertyValue("--tree-depth")).toBe("3");
        expect(row.classList.contains("row-placeholder")).toBe(true);
        expect(grid.probe.rootFor("lead-filename@3+row-placeholder")).toBe(root);
        expect(grid.probe.rootFor("no such context")).toBe(grid.probe.contexts.cell);
    });

    it("hits nothing on a message row", () => {
        const rows = treeList();
        const {grid} = mount({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows, source: "list"}, {view: "tree"});
        runFrames();
        expect(grid.hit(100, ROW * 4 + 5)?.row).toBeNull();
        expect(grid.hit(100, ROW * 2 + 5)?.row?.id).toBe(3001);
    });
});

describe("MediaGrid list context", () => {
    it("keeps what a list's first block names for its holder, and nothing for a paged grid", () => {
        const {grid} = mount({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows: [], source: "list", tree: {library_id: 3, column_preset_id: "8"}}, {view: "tree"});
        expect(grid.listContext).toEqual({library_id: 3, column_preset_id: "8"});
        const paged = mount(block(1, 10, 10)).grid;
        expect(paged.listContext).toBeNull();
    });
});

describe("MediaGrid surface for the status lane", () => {
    it("hands each grid the page builds to a feature until it stops", () => {
        mount(block(1, 10, 10));
        /** @type {unknown[]} */
        const seen = [];
        const stop = onMediaGrid((grid) => seen.push(grid));
        const first = initMediaGrid();
        stop();
        initMediaGrid();
        expect(seen).toEqual([first]);
    });

    it("tells a click in the select column whether it landed on the checkbox or the lane", () => {
        const {grid} = mount(block(1, 10, 10));
        runFrames();
        /** @type {Array<string | null>} */
        const parts = [];
        grid.on("click", (event) => {
            parts.push(event.part);
            event.preventDefault();
        });
        const click = (/** @type {number} */ x) => grid.dispatch("click", /** @type {any} */ ({offsetX: x, offsetY: 5}));
        click(15);
        click(28);
        click(100);
        grid.checkboxesShown = false;
        click(15);
        expect(parts).toEqual(["checkbox", "lane", null, "lane"]);
    });

    it("puts a fresh copy of a held row in place and draws again", () => {
        const {grid} = mount(block(1, 10, 10));
        runFrames();
        const fresh = {id: 1003, kind: /** @type {"file"} */ ("file"), attrs: {}, cells: ["New"]};
        expect(grid.replaceRow(fresh)).toBe(true);
        expect(grid.rowAt(3)).toBe(fresh);
        expect(frames).toHaveLength(1);
    });

    it("hands a replaced row to the onReplace handlers before it holds the row", () => {
        const {grid} = mount(block(1, 10, 10));
        runFrames();
        /** @type {Array<[any, any]>} */
        const seen = [];
        const stop = grid.onReplace((row) => seen.push([row, grid.rowAt(3)]));
        const fresh = {id: 1003, kind: /** @type {"file"} */ ("file"), attrs: {}, cells: ["New"]};
        grid.replaceRow(fresh);
        expect(seen).toHaveLength(1);
        expect(seen[0][0]).toBe(fresh);
        expect(seen[0][1]).not.toBe(fresh);

        stop();
        grid.replaceRow({...fresh});
        expect(seen).toHaveLength(1);
    });

    it("sets the footer counts from a reload's recount", async () => {
        const {grid} = mount(block(1, 10, 10));
        document.body.insertAdjacentHTML("beforeend", "<div id=\"media-table-meta-summary\"><span data-footer-files=\"total\">10</span><span data-footer-matches>4</span></div>");
        runFrames();
        /** @type {Array<(value: any) => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        grid.reload();
        runFrames();
        answers[0]({ok: true, data: {data: {...block(1, 10, 9), total_files: 9, total_matches: 3}}, message: "", status: 200});
        await flush();
        expect(document.querySelector("[data-footer-files=\"total\"]")?.textContent).toBe("9");
        expect(document.querySelector("[data-footer-matches]")?.textContent).toBe("3");
    });

    it("lays a folder row out again when the badge the store gives it changes", () => {
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {}, cells: ["<span class=\"folder-name\">tv</span>"]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        const folder = /** @type {any} */ (grid.rowAt(0));
        const column = grid.columns[1];
        const text = () => /** @type {any} */ (grid.rowLayout(folder, column)).ops.filter((/** @type {any} */ op) => op.t === "text").map((/** @type {any} */ op) => op.s).join(" ");
        expect(text()).toBe("tv");
        grid.store.set("/media/tv", {badge: "<span class=\"badge\">Edit Tracks 1 of 2</span>"});
        expect(text()).toBe("tv Edit Tracks 1 of 2");
    });
});

describe("MediaGrid count after the page", () => {
    const pendingFooter = () => document.body.insertAdjacentHTML("beforeend", "<span id=\"media-table-meta-summary\"><span data-footer-count=\"pending\">Tabularr is counting the files.</span></span>");

    it("asks for the first page again with no total, which counts the view, and shows the count", async () => {
        const {grid} = mount({...block(1, 10, 10), counted: false}, {view: "folder"});
        pendingFooter();
        /** @type {string[]} */
        const urls = [];
        /** @type {Array<(value: any) => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation((url) => {
            urls.push(String(url));
            return new Promise((done) => { answers.push(done); });
        });

        runFrames();
        expect(urls).toHaveLength(1);
        expect(urls[0]).toContain("page=1");
        expect(urls[0]).not.toContain("known_total_rows");
        expect(grid.rowAt(0)).not.toBeNull();

        answers[0]({ok: true, data: {data: {...block(1, 10, 40), total_files: 30, counted: true}}, message: "", status: 200});
        await flush();
        expect(grid.totalRows).toBe(40);
        expect(document.querySelector("#media-table-meta-summary")?.textContent).toBe("Showing 30 files");
    });

    it("keeps the first page usable and says so when the count fails", async () => {
        const {grid} = mount({...block(1, 10, 10), counted: false}, {view: "folder"});
        pendingFooter();
        vi.mocked(requestJson).mockImplementation(() => Promise.resolve({ok: false, data: null, message: "The count failed.", status: 500}));

        runFrames();
        await flush();
        expect(grid.rowAt(0)).not.toBeNull();
        expect(grid.totalRows).toBe(10);
        expect(document.querySelector("[data-footer-count]")?.getAttribute("data-footer-count")).toBe("failed");
    });

    it("asks for nothing when the page was counted", () => {
        mount(block(1, 10, 10), {view: "folder"});
        /** @type {string[]} */
        const urls = [];
        vi.mocked(requestJson).mockImplementation((url) => {
            urls.push(String(url));
            return new Promise(() => {});
        });

        runFrames();
        expect(urls).toHaveLength(0);
    });
});

describe("MediaGrid motion", () => {
    /** @param {any} grid */
    const spinningLane = (grid) => {
        grid.probe.lane = () => ({ch: "x", font: "10px sans-serif", color: "#fff", background: "#00f", size: 18, left: 34, right: null, spinMs: 1000});
    };

    it("turns a running row's chip in frames that draw no row", () => {
        const {grid} = mount(block(1, 10, 10));
        spinningLane(grid);
        grid.store.set(1002, {lane: "scanning"});
        runFrames();
        expect(grid.spinners.map((spinner) => spinner.id)).toEqual(["1002"]);
        const draw = vi.spyOn(grid, "draw");
        const turn = vi.spyOn(grid, "drawSpinners");
        runFrames();
        runFrames();
        expect(draw).not.toHaveBeenCalled();
        expect(turn).toHaveBeenCalledTimes(2);

        grid.store.set(1002, {lane: "updated"});
        grid.probe.lane = () => ({ch: "x", font: "10px sans-serif", color: "#fff", background: "#0f0", size: 18, left: 34, right: null, spinMs: 0});
        runFrames();
        expect(draw).toHaveBeenCalledTimes(1);
        expect(frames).toHaveLength(0);
    });

    it("settles while a running row's chip keeps turning", () => {
        vi.useFakeTimers({toFake: ["setTimeout", "clearTimeout"]});
        const {grid} = mount(block(1, 10, 10));
        spinningLane(grid);
        const settled = vi.fn();
        grid.onSettle(settled);
        grid.store.set(1002, {lane: "scanning"});
        runFrames();
        for (let frame = 0; frame < 20; frame++) {
            vi.advanceTimersByTime(16);
            runFrames();
        }
        expect(settled).toHaveBeenCalledTimes(1);
        grid.destroy();
        vi.useRealTimers();
    });

    it("keeps drawing full frames while a row flashes, and stops after", () => {
        const {grid} = mount(block(1, 10, 10));
        grid.colors.flash = {ms: 1500, from: "rgb(0, 128, 128)"};
        const now = vi.spyOn(performance, "now");
        now.mockReturnValue(1000);
        grid.store.set(1001, {flashAt: 1000});
        runFrames();
        expect(grid.nextMotionAt).toBe(1000);
        expect(frames).toHaveLength(1);
        now.mockReturnValue(2600);
        runFrames();
        expect(grid.nextMotionAt).toBe(Infinity);
        expect(frames).toHaveLength(0);
        now.mockRestore();
    });

    it("holds a task label open on a timer rather than drawing every frame", () => {
        const {grid} = mount(block(1, 10, 10));
        grid.probe.lane = () => ({ch: "x", font: "10px sans-serif", color: "#fff", background: "#00f", size: 18, left: 34, right: null, spinMs: 0});
        grid.probe.laneLabel = () => ({
            font: "10px sans-serif", letterSpacing: "0px", color: "#fff", background: "#00f", left: 34, height: 18, radius: 9,
            paddingLeft: 24, paddingLeftClosed: 18, paddingRight: 8, maxWidth: 160, transitionMs: 400,
        });
        const now = vi.spyOn(performance, "now");
        now.mockReturnValue(5000);
        grid.store.set(1001, {lane: "queued", laneLabel: "Edit Tracks", laneLabelAt: 4000, laneLabelMs: 1500});
        runFrames();
        expect(grid.nextMotionAt).toBe(5500);
        expect(frames).toHaveLength(0);
        expect(grid.wakeTimer).not.toBe(0);
        now.mockRestore();
    });
});

describe("Grid colors and timings", () => {
    it("mixes two computed colors and leaves an unreadable one alone", () => {
        expect(mixColors("rgb(0, 100, 200)", "rgba(100, 100, 0, 0.5)", 0.5)).toBe("rgba(50, 100, 100, 0.750)");
        expect(mixColors("var(--x)", "rgb(1, 2, 3)", 0.5)).toBe("rgb(1, 2, 3)");
    });

    it("eases slowly at both ends and stays within its range", () => {
        expect(ease(-1)).toBe(0);
        expect(ease(0.5)).toBe(0.5);
        expect(ease(0.1)).toBeLessThan(0.1);
        expect(ease(2)).toBe(1);
    });

    it("reads the first duration of a computed list in milliseconds", () => {
        expect(secondsOf("0.4s, 0.4s, 0.4s")).toBe(400);
        expect(secondsOf("150ms")).toBe(150);
        expect(secondsOf("")).toBe(0);
    });

    it("reads the color and offsets of the first shadow in a computed list", () => {
        expect(insetShadow("oklch(0.84 0.15 84) 4px 0px 0px 0px inset")).toEqual({color: "oklch(0.84 0.15 84)", x: 4, y: 0});
        expect(insetShadow("rgb(1, 2, 3) 0px 2px 0px 0px inset, rgb(1, 2, 3) 0px -2px 0px 0px inset"))
            .toEqual({color: "rgb(1, 2, 3)", x: 0, y: 2});
        expect(insetShadow("none")).toEqual({color: null, x: 0, y: 0});
    });
});

describe("MediaGrid task result marks", () => {
    it("reads a result column's wash and the task block's edges from the header", () => {
        const {grid} = mount(block(1, 10, 10));
        const head = /** @type {HTMLTableRowElement} */ (grid.table.tHead?.rows[0]);
        head.insertAdjacentHTML("beforeend", "<th data-column-key=\"task_result.match\" data-task-result=\"1\" data-task-block=\"1\"></th>"
            + "<th data-column-key=\"video.format\" data-task-block=\"1\" data-task-block-end=\"1\"></th><th data-column-key=\"file.size\"></th>");
        for (const cell of Array.from(head.cells).slice(2)) {
            cell.getBoundingClientRect = () => new DOMRect(0, 0, 100, ROW);
        }
        grid.readColumns();
        expect(grid.columns.map((column) => column.task)).toEqual([
            null, null, {wash: true, start: true, end: false}, {wash: false, start: false, end: true}, null,
        ]);
    });
});

describe("MediaGrid style text", () => {
    const html = "<span class=\"style-deco\" style=\"--style-deco-text-color:var(--style-red-text)\">HEVC</span>";

    /** The state each draw of the row asked the probe's shade for. @param {Partial<import("../../web/assets/js/app/media-grid.js").GridColumn>} [marks] */
    function states(marks = {}) {
        const {grid} = mount(block(1, 1, 1, () => ({id: 7, kind: "file", attrs: {}, cells: [html]})));
        Object.assign(/** @type {object} */ (grid.columns.at(-1)), marks);
        const ink = vi.spyOn(grid.probe, "ink");
        const drawn = vi.spyOn(grid, "drawText");
        const row = [...grid.heldRows()][0];
        const columns = grid.columns.map((column, index) => ({index, column, screenX: column.x}));
        /** @type {number[]} */
        const seen = [];
        for (const state of [{}, {hovered: true}, {selected: true}, {selected: true, hovered: true}, {focused: true}]) {
            grid.store.set(7, {selected: false, hovered: false, focused: false, ...state});
            ink.mockClear();
            drawn.mockClear();
            grid.drawFileRow(row, 0, 600, columns);
            expect(drawn.mock.calls.some((call) => call[0].s === "HEVC")).toBe(true);
            seen.push(...ink.mock.calls.map((call) => call[2]));
        }
        return seen;
    }

    it("draws in the shade of the row's state, and at rest in its own", () => {
        expect(states()).toEqual([1, 2, 3, 2]);
    });

    it("draws a highlighted column in its own shades, and a result column a step on", () => {
        expect(states({highlight: true})).toEqual([4, 5, 6, 7, 6]);
        expect(states({task: {wash: true, start: false, end: false}})).toEqual([1, 2, 3, 7, 3]);
    });

    it("reads the shade from the state's token", () => {
        const {grid} = mount(block(1, 1, 1));
        const style = vi.spyOn(grid.probe, "style").mockReturnValue(/** @type {any} */ ({color: "deep"}));
        const color = vi.spyOn(grid.probe, "color").mockReturnValue("mixed");

        expect(grid.probe.ink("cell", {path: "span{--style-deco-text-color:var(--style-red-text)}"}, 2)).toBe("deep");
        expect(style).toHaveBeenCalledWith("cell", "span{--style-deco-text-color:var(--style-red-text-selected)}");
        expect(grid.probe.ink("cell", {color: "var(--style-red-text)"}, 3)).toBe("mixed");
        expect(color).toHaveBeenCalledWith("var(--style-red-text-selected-hover)");
    });
});

describe("MediaGrid ellipsis on a cut cell", () => {
    /**
     * The text ops of a Subtitle Format cell of three values, ASS, SRT, and WEBVTT, as the row
     * presenter writes them with a divider between each two, every character 7 pixels wide, as
     * the context stub measures.
     */
    const ops = () => {
        let x = 0;
        return ["ASS", " ", "|", " ", "SRT", " ", "|", " ", "WEBVTT"].map((s) => {
            const op = {t: "text", x, w: s.length * 7, s, font: s === "|" ? "11px sans" : "14px sans", color: "#000"};
            x += op.w;
            return op;
        });
    };

    /**
     * What the grid draws of the cell at each width, as one string.
     *
     * @param {any} grid
     * @param {number} width
     */
    const drawnAt = (grid, width) => {
        const ctx = /** @type {any} */ (grid.ctx);
        /** @type {string[]} */
        const drawn = [];
        ctx.fillText = (/** @type {string} */ text) => {
            drawn.push(text);
        };
        grid.drawLayout({ops: ops(), clip: false}, "cell", 0, 0, width, false, 0);
        return drawn.join("");
    };

    it("ends a cut cell with an ellipsis at every width, whether the edge falls in a value, a space, or a divider, as a table cell's ellipsis does", () => {
        const {grid} = mount(block(1, 1, 1));
        vi.spyOn(grid.probe, "style").mockReturnValue(/** @type {any} */ ({paddingLeft: 0, paddingRight: 0, font: "14px sans", color: "#000"}));
        const whole = ops().map((op) => op.s).join("");
        /** @type {string[]} */
        const silent = [];
        for (let width = 7; width <= whole.length * 7 + 7; width++) {
            const drawn = drawnAt(grid, width);
            const cut = width < whole.length * 7;
            if (cut ? !drawn.endsWith("\u2026") || !whole.startsWith(drawn.slice(0, -1)) : drawn !== whole) {
                silent.push(`${width}: ${drawn}`);
            }
        }

        expect(silent).toEqual([]);
    });

    it("cuts into the value before a divider rather than draw past the edge, so the ellipsis stays inside the cell", () => {
        const {grid} = mount(block(1, 1, 1));
        vi.spyOn(grid.probe, "style").mockReturnValue(/** @type {any} */ ({paddingLeft: 0, paddingRight: 0, font: "14px sans", color: "#000"}));

        // "ASS | SRT" ends at 63 pixels, so at 63 the divider after it has no room, and the
        // ellipsis takes the place of the last letter of SRT.
        expect(drawnAt(grid, 63)).toBe("ASS | SR\u2026");
        expect(drawnAt(grid, 70)).toBe("ASS | SRT\u2026");
    });

    it("gives a flag the ellipsis falls on its place, as a table cell's ellipsis takes an image's, so a Subtitle Language cell cut at a flag still ends with one", () => {
        const {grid} = mount(block(1, 1, 1));
        vi.spyOn(grid.probe, "style").mockReturnValue(/** @type {any} */ ({paddingLeft: 0, paddingRight: 0, font: "14px sans", color: "#000"}));
        const images = vi.spyOn(grid, "drawImage").mockImplementation(() => {});
        const flag = (/** @type {number} */ x) => ({t: "img", x, w: 16, h: 12, src: "/flags/us.svg"});
        const text = (/** @type {string} */ s, /** @type {number} */ x) => ({t: "text", x, w: s.length * 7, s, font: "14px sans", color: "#000"});
        const ops = [flag(0), text("EN", 22), text(" ", 36), text("|", 43), text(" ", 50), flag(57), text("EN", 79)];
        const ctx = /** @type {any} */ (grid.ctx);
        /** @type {{text: string, x: number}[]} */
        const drawn = [];
        ctx.fillText = (/** @type {string} */ s, /** @type {number} */ x) => {
            drawn.push({text: s, x});
        };

        // The second flag ends at 73 pixels, past the room the ellipsis leaves in 75, so the
        // ellipsis takes the flag's place.
        grid.drawLayout({ops, clip: false}, "cell", 0, 0, 75, false, 0);
        expect(drawn.map((op) => op.text).join("")).toBe("EN | \u2026");
        expect(drawn.at(-1)?.x).toBe(57);
        expect(images).toHaveBeenCalledTimes(1);

        // In 80 the flag fits, and the ellipsis stands after it, where the cut language starts.
        drawn.length = 0;
        images.mockClear();
        grid.drawLayout({ops, clip: false}, "cell", 0, 0, 80, false, 0);
        expect(drawn.map((op) => op.text).join("")).toBe("EN | \u2026");
        expect(images).toHaveBeenCalledTimes(2);
    });
});

describe("MediaGrid style icons", () => {
    const html = "<span class=\"style-deco\" style=\"--style-deco-icon-color:var(--style-amber)\"><span class=\"style-deco-icon-wrap\"><i class=\"fa-solid fa-star\" aria-hidden=\"true\"></i></span><span class=\"style-deco-text\">HEVC</span></span>";

    it("draws an icon on a selected row in its color's selected shade, and on any other row in the color itself", () => {
        const {grid} = mount(block(1, 1, 1, () => ({id: 7, kind: "file", attrs: {}, cells: [html]})));
        const ink = vi.spyOn(grid.probe, "ink").mockImplementation((context, given, state) => (state >= 2 ? "selected shade" : "own"));
        vi.spyOn(grid.probe, "glyph").mockReturnValue({ch: "★", font: "900 13px FA", width: 14});
        const row = [...grid.heldRows()][0];
        const columns = grid.columns.map((column, index) => ({index, column, screenX: column.x}));
        const ctx = /** @type {any} */ (grid.ctx);
        /** @type {string[]} */
        const painted = [];
        const fillText = ctx.fillText;
        ctx.fillText = function (/** @type {string} */ text, /** @type {number[]} */ ...rest) {
            if (text === "★") {
                painted.push(String(ctx.fillStyle));
            }
            return fillText?.call(this, text, ...rest);
        };
        for (const state of [{}, {hovered: true}, {selected: true}, {selected: true, hovered: true}]) {
            grid.store.set(7, {selected: false, hovered: false, focused: false, ...state});
            grid.drawFileRow(row, 0, 600, columns);
        }

        expect(ink.mock.calls.filter((call) => call[1].path?.includes("fa-star")).map((call) => call[2])).toEqual([1, 2, 3]);
        expect(painted.slice(-2)).toEqual(["selected shade", "selected shade"]);
    });

    it("draws stars on a selected row in the selected shade of their color, and at rest in the color itself", () => {
        const stars = "<span class=\"style-shape\" data-style-shape=\"stars\" data-style-number=\"hidden\" title=\"8.4\" style=\"--style-shape-level:84%;--style-shape-color:var(--accent2-icon)\">8.4</span>";
        vi.stubGlobal("Path2D", class {
            addPath() {}
        });
        vi.stubGlobal("DOMMatrix", class {});
        const {grid} = mount(block(1, 1, 1, () => ({id: 7, kind: "file", attrs: {}, cells: [stars]})));
        const color = vi.spyOn(grid.probe, "color");
        const row = [...grid.heldRows()][0];
        const columns = grid.columns.map((column, index) => ({index, column, screenX: column.x}));
        const asked = (/** @type {object} */ state) => {
            grid.store.set(7, {selected: false, hovered: false, focused: false, ...state});
            color.mockClear();
            grid.drawFileRow(row, 0, 600, columns);
            return color.mock.calls.map((call) => call[0]);
        };

        expect(asked({})).not.toContain("var(--accent2-icon-selected, var(--accent2-icon))");
        expect(asked({selected: true})).toContain("var(--accent2-icon-selected, var(--accent2-icon))");
    });

    it("reads the selected shade from the color's own token, with the color after it", () => {
        const {grid} = mount(block(1, 1, 1));
        const style = vi.spyOn(grid.probe, "style").mockReturnValue(/** @type {any} */ ({color: "deep", background: "deep fill"}));

        expect(grid.probe.ink("cell", {path: "span{--style-deco-icon-color:var(--style-amber)} > i.fa-star"}, 2)).toBe("deep");
        expect(style).toHaveBeenCalledWith("cell", "span{--style-deco-icon-color:var(--style-amber-icon-selected, var(--style-amber))} > i.fa-star");
        expect(grid.probe.ink("cell", {path: "span{--style-deco-icon-color:var(--style-amber)} > span.style-deco-icon-mask", fill: true}, 3)).toBe("deep fill");
        style.mockClear();
        grid.probe.ink("cell", {path: "span{--style-deco-icon-color:var(--style-amber)} > i.fa-star"}, 1);
        expect(style).toHaveBeenCalledWith("cell", "span{--style-deco-icon-color:var(--style-amber)} > i.fa-star");
    });
});

describe("MediaGrid folder values", () => {
    it("covers a scrolled value with the row's color under a pinned column before drawing the pinned one", () => {
        const {grid} = mount(block(1, 1, 1));
        const row = {id: 1, kind: "folder", attrs: {path: "/m/Show"}, cells: [""]};
        grid.folderValues = new Map([["/m/Show", {"file.mtime": "1 year ago", "audio.forced": "Yes | No"}]]);
        grid.rowFill = "#123";
        /** @type {string[]} */
        const calls = [];
        grid.ctx = /** @type {any} */ ({fillStyle: "", fillRect: (/** @type {number} */ x) => calls.push(`fill ${grid.ctx.fillStyle} ${x}`)});
        vi.spyOn(grid, "layoutFor").mockImplementation((html) => /** @type {any} */ (html));
        vi.spyOn(grid, "drawLayout").mockImplementation((layout, _context, x) => {
            calls.push(`text ${layout} ${x}`);
        });
        const pinned = {key: "file.mtime", x: 300, width: 100, stickyLeft: 300, highlight: false, task: null};
        const scrolled = {key: "audio.forced", x: 900, width: 120, stickyLeft: null, highlight: false, task: null};
        // A scroll of 600 brings the scrolled column to 300, under the pinned one, which the
        // grid draws last.
        grid.drawFolderValues(row, 0, [{index: 2, column: scrolled, screenX: 300}, {index: 1, column: pinned, screenX: 300}], {keys: new Set(["file.filename"])}, 200);

        expect(calls).toEqual(["text Yes | No 300", "fill #123 300", "text 1 year ago 300"]);
    });

    it("draws a style's text in the shade a file row's takes on the row's hover and selection", () => {
        const {grid} = mount(block(1, 1, 1));
        const row = {id: 1, kind: "folder", attrs: {path: "/m/Show"}, cells: [""]};
        grid.folderValues = new Map([["/m/Show", {"file.file_extension": "<span class=\"style-deco\">mkv</span>"}]]);
        grid.ctx = /** @type {any} */ ({fillStyle: "", fillRect: () => {}});
        vi.spyOn(grid, "layoutFor").mockImplementation((html) => /** @type {any} */ (html));
        /** @type {(number | undefined)[]} */
        const states = [];
        vi.spyOn(grid, "drawLayout").mockImplementation((...args) => {
            states.push(args[9]);
        });
        const column = {key: "file.file_extension", x: 300, width: 100, stickyLeft: null, highlight: false, task: null};
        const draw = () => grid.drawFolderValues(row, 0, [{index: 1, column, screenX: 300}], {keys: new Set(["file.filename"])}, 200);

        draw();
        grid.store.set(1, {hovered: true});
        draw();
        grid.store.set(1, {hovered: false, focused: true});
        draw();

        expect(states).toEqual([textState(false, false), textState(false, true), textState(true, false)]);
    });
});

describe("MediaGrid column tints", () => {
    const column = {key: "video.format", x: 100, width: 80, stickyLeft: null, highlight: false, task: null};

    it("reads a highlighted column from its header cell", () => {
        const {grid} = mount(block(1, 10, 10));
        const head = /** @type {HTMLTableRowElement} */ (grid.table.tHead?.rows[0]);
        head.insertAdjacentHTML("beforeend", "<th data-column-key=\"video.format\" data-highlight=\"1\"></th><th data-column-key=\"file.size\"></th>");
        for (const cell of Array.from(head.cells).slice(2)) {
            cell.getBoundingClientRect = () => new DOMRect(0, 0, 100, ROW);
        }
        grid.readColumns();
        expect(grid.columns.slice(2).map((entry) => entry.highlight)).toEqual([true, false]);
    });

    it("tints a highlighted column's cell and no other", () => {
        const {grid} = mount(block(1, 10, 10));
        grid.colors.columnTints = {highlight: "#0f0", added: "#00f"};
        const fill = vi.fn();
        grid.ctx = /** @type {any} */ ({fillRect: fill, globalAlpha: 1, fillStyle: ""});
        grid.drawColumnTint(column, 100, 20);
        expect(fill).not.toHaveBeenCalled();
        grid.drawColumnTint({...column, highlight: true}, 100, 20);
        expect(fill).toHaveBeenCalledWith(100, 20, 80, ROW - 1);
        expect(grid.ctx.fillStyle).toBe("#0f0");
    });

    it("fades an added column's tint after a hold, and then stops asking for frames", () => {
        const {grid} = mount(block(1, 10, 10));
        grid.colors.flash = {ms: 1500, from: "#000"};
        grid.colors.columnTints = {highlight: "#0f0", added: "#00f"};
        const key = grid.columns.at(-1).key;
        const now = vi.spyOn(performance, "now").mockReturnValue(1000);
        grid.flashColumn(key);
        const header = [...grid.table.tHead.rows[0].cells].find((cell) => cell.dataset.columnKey === key);
        expect(header.classList.contains("is-column-added")).toBe(true);
        header.dispatchEvent(new Event("animationend"));
        expect(header.classList.contains("is-column-added")).toBe(false);
        runFrames();
        expect(grid.nextMotionAt).toBe(1000);
        now.mockReturnValue(2300);
        runFrames();
        expect(grid.nextMotionAt).toBe(Infinity);
        now.mockRestore();
    });

    it("flashes nothing where motion is off or the column is not shown", () => {
        const {grid} = mount(block(1, 10, 10));
        grid.colors.flash = {ms: 0, from: "#000"};
        grid.flashColumn(grid.columns.at(-1).key);
        expect(grid.columnFlash).toBeNull();
        grid.colors.flash = {ms: 1500, from: "#000"};
        grid.flashColumn("no.such");
        expect(grid.columnFlash).toBeNull();
    });
});

describe("MediaGrid folder view depth", () => {
    it("measures a folder view's files at the depth its probe rows have", () => {
        const {grid} = mount(block(1, 10, 10), {view: "folder"});
        const column = /** @type {any} */ (grid.columns.find((candidate) => candidate.key === "file.filename"));
        expect(grid.contextFor(column, {id: 1, kind: "file", attrs: {}, cells: []})).toBe("lead-filename");
    });
});

describe("MediaGrid spinning icons", () => {
    it("turns a folder's running total spinner in frames that draw no row", () => {
        const spinner = "<span class=\"folder-name\">Season 01</span><span class=\"badge badge--sm badge--info folder-file-count\"><i class=\"fa-solid fa-spinner fa-spin\" aria-hidden=\"true\"></i> Task 3 of 9</span>";
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {file_count: 9}, cells: [spinner]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        // jsdom has no icon font or its animation, so the probe says the spinner spins.
        const style = grid.probe.style.bind(grid.probe);
        grid.probe.style = (/** @type {string} */ context, /** @type {string} */ path) => path.includes("fa-spin")
            ? {...style(context, path), spinMs: 2000, rotate: 0}
            : style(context, path);
        grid.probe.glyph = () => ({ch: "S", font: "900 13px FA", width: 14});
        const turned = vi.spyOn(grid, "drawGlyphTurned");
        const draw = vi.spyOn(grid, "draw");
        runFrames();
        expect(grid.spinners.filter((entry) => entry.glyph)).toHaveLength(1);
        expect(turned).toHaveBeenCalledTimes(1);
        // The next frame turns the spinner without drawing the rows again.
        expect(frames).toHaveLength(1);
        runFrames();
        expect(draw).toHaveBeenCalledTimes(1);
        expect(turned).toHaveBeenCalledTimes(2);
        expect(frames).toHaveLength(1);
    });
});

describe("MediaGrid surface for drag and drop", () => {
    it("tells what is under a point of the page, and nothing off the canvas", () => {
        const {grid} = mount(block(1, 10, 10));
        runFrames();
        grid.canvas.getBoundingClientRect = () => new DOMRect(100, 200, 600, ROW * 5);

        const hit = grid.hitAt(100 + 120, 200 + ROW * 2 + 5);
        expect(hit?.index).toBe(2);
        expect(hit?.row.id).toBe(1002);
        expect(hit?.columnKey).toBe("file.filename");
        expect(grid.hitAt(100 + 15, 200 + 5)?.part).toBe("checkbox");
        expect(grid.hitAt(99, 205)).toBeNull();
        expect(grid.hitAt(150, 200 + ROW * 5)).toBeNull();
    });

    it("draws a folder row a drag is over with the drop target's fill and a ring around it", () => {
        const first = block(1, 10, 10, (index) => index === 0
            ? {id: "/media/tv", kind: "folder", attrs: {}, cells: ["<span class=\"folder-name\">tv</span>"]}
            : {id: 2000 + index, kind: "file", attrs: {}, cells: [""]});
        const {grid} = mount(first, {view: "folder"});
        runFrames();
        grid.colors.dropTarget = {background: "rgb(1, 2, 3)", rule: "rgb(9, 9, 9)", ruleWidth: 2};
        /** @type {Array<[string, number, number, number, number]>} */
        const fills = [];
        grid.ctx.fillRect = (/** @type {number} */ x, /** @type {number} */ y, /** @type {number} */ w, /** @type {number} */ h) => {
            fills.push([String(grid.ctx.fillStyle), x, y, w, h]);
        };

        grid.store.set("/media/tv", {dropTarget: true});
        runFrames();

        expect(fills.filter(([style]) => style === "rgb(1, 2, 3)").length).toBeGreaterThan(0);
        const ring = fills.filter(([style]) => style === "rgb(9, 9, 9)");
        expect(ring.map(([, , y, , h]) => [y, h])).toEqual([[0, 2], [ROW - 2, 2], [0, ROW], [0, ROW]]);
        const width = ring[0][3];
        expect(ring.slice(2).map(([, x, , w]) => [x, w])).toEqual([[0, 2], [width - 2, 2]]);

        fills.length = 0;
        grid.store.set("/media/tv", {dropTarget: false});
        runFrames();
        expect(fills.some(([style]) => style === "rgb(1, 2, 3)" || style === "rgb(9, 9, 9)")).toBe(false);
    });
});

describe("MediaGrid pending changes", () => {
    it("takes a pending removal out of the shown rows, keeps the top row in place and settles it back", () => {
        const {shell, grid} = mount(folderBlock(1, 100, 100, 10), {view: "folder"});
        runFrames();
        shell.scrollTop = ROW * 12;
        grid.onScroll();
        runFrames();
        expect(grid.rowAt(12)?.id).toBe(1012);

        grid.setPending([[1003, {remove: true}], [1004, {remove: true}], [1013, {remove: true}]]);

        expect(grid.rowCount).toBe(97);
        expect(grid.indexOfId(1003)).toBe(-1);
        expect(grid.indexOfId(1013)).toBe(-1);
        expect(grid.store.get(1003).pending).toEqual({remove: true});
        // Two rows above the top left, so the top row moved up two places and stayed on screen.
        expect(grid.rowAt(10)?.id).toBe(1012);
        expect(shell.scrollTop).toBe(ROW * 10);

        grid.setPending([[1003, null], [1004, null], [1013, null]]);
        expect(grid.rowCount).toBe(100);
        expect(grid.rowAt(3)?.id).toBe(1003);
        expect(grid.store.get(1003).pending).toBeUndefined();
        expect(shell.scrollTop).toBe(ROW * 12);
    });

    it("hides a pending row wherever a reloaded block puts it", async () => {
        const {grid} = mount(folderBlock(1, 50, 50, 10), {view: "folder"});
        runFrames();
        grid.setPending([[1005, {remove: true}]]);
        /** @type {Array<(value: any) => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation(() => new Promise((done) => { answers.push(done); }));
        grid.reload();
        runFrames();
        answers[0]({ok: true, data: {data: folderBlock(1, 50, 52, 10, 2)}, message: "", status: 200});
        await flush();

        expect(grid.rowCount).toBe(51);
        expect(grid.indexOfId(1005)).toBe(-1);
        expect(grid.rowAt(2)?.id).toBe(1004);
        expect(grid.rowAt(3)?.id).toBe(1006);
    });

    it("lets a folder collapse over a pending row and keeps the row hidden when it opens", () => {
        const {grid} = mount(folderBlock(1, 30, 30, 10), {view: "folder"});
        runFrames();
        grid.setPending([[1015, {remove: true}]]);
        expect(grid.rowCount).toBe(29);

        expect(grid.collapse("/f10")).toBe(true);
        expect(grid.rowCount).toBe(21);
        expect(grid.rowAt(11)?.id).toBe("/f20");

        expect(grid.expand("/f10")).toBe(true);
        expect(grid.rowCount).toBe(29);
        expect(grid.indexOfId(1015)).toBe(-1);
        expect(grid.rowAt(15)?.id).toBe(1016);
    });

    it("draws a row under its pending name, and its own name once settled", () => {
        const first = block(1, 10, 10, (index) => ({id: 1000 + index, kind: "file", attrs: {file_path: "/m/old" + index + ".mkv", filename: "old" + index + ".mkv"}, cells: ["<span class=\"x\">old" + index + ".mkv</span>"]}));
        const {grid} = mount(first);
        runFrames();

        grid.setPending([[1002, {name: "new.mkv"}]]);
        const shown = grid.rowAt(2);
        expect(shown?.id).toBe(1002);
        expect(shown?.cells[0]).toBe("<span class=\"x\">new.mkv</span>");
        expect(shown?.attrs.file_path).toBe("/m/new.mkv");
        expect(grid.rowAt(2)).toBe(shown);
        expect(grid.rowCount).toBe(10);

        grid.setPending([[1002, null]]);
        expect(grid.rowAt(2)?.cells[0]).toBe("<span class=\"x\">old2.mkv</span>");
    });
});

describe("renamedRow", () => {
    it("renames a file row's name cell as the table does, its text when it has no span", () => {
        const row = {id: 7, kind: /** @type {"file"} */ ("file"), attrs: {file_path: "C:\\m\\a.mkv"}, cells: ["x", "a.mkv"]};
        const renamed = renamedRow(row, "b.mkv", 1);
        expect(renamed.cells).toEqual(["x", "b.mkv"]);
        expect(renamed.attrs).toEqual({file_path: "C:\\m\\b.mkv", filename: "b.mkv"});
        expect(row.cells[1]).toBe("a.mkv");
        expect(renamedRow(row, "b.mkv", undefined).cells).toEqual(["x", "a.mkv"]);
    });

    it("renames a folder row's name", () => {
        const row = {id: "/m/Old", kind: /** @type {"folder"} */ ("folder"), attrs: {path: "/m/Old"}, cells: ["<button></button><span class=\"folder-name\"><a>m</a> / <a>Old</a></span>"]};
        expect(renamedRow(row, "New", undefined).cells[0]).toBe("<button></button><span class=\"folder-name\">New</span>");
    });
});

describe("MediaGrid list refreshes", () => {
    /** @param {object[]} rows */
    const listBlock = (rows) => ({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows, source: "list"});

    it("asks the rows route for nothing when a list grid's rows change", () => {
        const {grid} = mount(listBlock(treeList()), {view: "tree"});
        runFrames();
        grid.refreshRows([3001]);
        runFrames();
        runFrames();
        expect(requestJson).not.toHaveBeenCalled();
        expect(grid.rowAt(2)?.id).toBe(3001);
    });

    it("hands a list grid's refreshes to the list's holder, a reload as every row", () => {
        const {grid} = mount(listBlock(treeList()), {view: "tree"});
        runFrames();
        const asked = vi.fn();
        const stop = grid.onListRefresh(asked);
        grid.refreshRows([3001, "/lib/Show"]);
        grid.reload();
        stop();
        grid.reload();
        expect(asked.mock.calls).toEqual([[["3001", "/lib/Show"], []], [null, []]]);
    });

    it("hands a paged grid's refreshes to no holder", () => {
        const {grid} = mount(block(1, 10, 200));
        runFrames();
        const asked = vi.fn();
        grid.onListRefresh(asked);
        grid.refreshRows([1003]);
        grid.reload();
        expect(asked).not.toHaveBeenCalled();
    });
});

describe("MediaGrid row lookups", () => {
    it("finds held rows by id without reading every held block for each one", () => {
        const {grid} = mount(block(1, 10, 200));
        runFrames();
        const held = vi.spyOn(grid.blocks, "held");
        for (let index = 0; index < 50; index++) {
            expect(grid.indexOfId(1000 + (index % 10))).toBe(index % 10);
        }
        expect(grid.indexOfId(1050)).toBe(-1);
        expect(held.mock.calls.length).toBeLessThanOrEqual(1);
    });

    it("finds a row a block brought, one a refresh still draws, and none an eviction dropped", async () => {
        const {shell, grid} = mount(block(1, 10, 200));
        runFrames();
        expect(grid.indexOfId(1003)).toBe(3);
        /** @type {Map<number, (value: any) => void>} */
        const answers = new Map();
        vi.mocked(requestJson).mockImplementation((url) => {
            const page = Number(new URL(String(url), "http://x").searchParams.get("page"));
            return new Promise((done) => { answers.set(page, done); });
        });
        shell.scrollTop = ROW * 50;
        grid.onScroll();
        runFrames();
        expect(grid.indexOfId(1052)).toBe(-1);
        answers.get(6)?.({ok: true, data: {data: block(6, 10, 200)}, message: "", status: 200});
        await flush();
        expect(grid.indexOfId(1052)).toBe(52);

        // A refreshed page still draws its rows, and a replaced row keeps its place.
        grid.refreshRows([1052]);
        expect(grid.indexOfId(1052)).toBe(52);
        grid.replaceRow({id: 1052, kind: "file", attrs: {}, cells: ["fresh"]});
        expect(grid.indexOfId(1052)).toBe(52);

        grid.blocks.reset();
        expect(grid.indexOfId(1003)).toBe(-1);
        grid.blocks.put(1, block(1, 10, 200).rows);
        expect(grid.indexOfId(1003)).toBe(3);
    });

    it("finds a list grid's rows again after they are replaced", () => {
        const {grid} = mount({total_rows: 0, total_files: 0, total_matches: null, page: 1, per_page: null, column_keys: ["file.filename"], rows: treeList(), source: "list"}, {view: "tree"});
        runFrames();
        expect(grid.indexOfId(3002)).toBe(3);
        grid.setRows(treeList().filter((row) => row.id !== 3001));
        expect(grid.indexOfId(3002)).toBe(2);
        expect(grid.indexOfId(3001)).toBe(-1);
    });
});

describe("MediaGrid teardown", () => {
    it("frees the canvas's pixels and the caches it filled when it goes", () => {
        const {shell, grid} = mount(block(1, 10, 200));
        runFrames();
        const canvas = /** @type {HTMLCanvasElement} */ (shell.querySelector("canvas"));
        expect(canvas.width).toBeGreaterThan(0);
        grid.layouts.set("x", {ops: [], width: 0, clip: false});
        grid.widths.set("x", 1);
        grid.destroy();
        expect(canvas.width).toBe(0);
        expect(canvas.height).toBe(0);
        expect(grid.layouts.size).toBe(0);
        expect(grid.widths.size).toBe(0);
    });

    /** WebKitGTK, the Linux window's engine, has no requestIdleCallback, as Safari has none. */
    it("builds and compiles its rows where the browser has no requestIdleCallback", () => {
        vi.stubGlobal("requestIdleCallback", undefined);
        vi.useFakeTimers({toFake: ["setTimeout"]});
        try {
            const {grid} = mount(block(1, 10, 200));
            const compile = vi.spyOn(grid, "rowLayout");
            runFrames();
            vi.advanceTimersByTime(50);
            expect(compile).toHaveBeenCalled();
            grid.destroy();
        } finally {
            vi.useRealTimers();
        }
    });

    it("compiles nothing in idle time once it has gone", () => {
        /** @type {Array<(deadline: IdleDeadline) => void>} */
        const idle = [];
        vi.stubGlobal("requestIdleCallback", (/** @type {(deadline: IdleDeadline) => void} */ callback) => idle.push(callback));
        const {grid} = mount(block(1, 10, 200));
        runFrames();
        expect(idle.length).toBeGreaterThan(0);
        const compile = vi.spyOn(grid, "rowLayout");
        grid.destroy();
        idle.forEach((callback) => callback(/** @type {any} */ ({timeRemaining: () => 50, didTimeout: false})));
        expect(compile).not.toHaveBeenCalled();
    });
});
