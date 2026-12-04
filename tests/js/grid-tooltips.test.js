/**
 * The hover text of the canvas grid's cells: the lane's text and a cell element's
 * `data-tooltip` through the anchor app/tooltip shows beside, and a cut value's text and a
 * cell element's `title` on the canvas, where the browser shows it at the pointer.
 *
 * Mirrors: web/assets/js/app/grid-tooltips.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {Map<string, string>} */
const laneTexts = new Map();

vi.mock("app/row-status", () => ({
    laneRowForFile: (/** @type {number | string} */ id) => ({id: String(id)}),
    laneTooltipText: (/** @type {{id: string}} */ row) => laneTexts.get(row.id) || "",
}));
vi.mock("app/media-grid", () => ({onMediaGrid: () => () => {}}));

const {bindGridTooltips, cellText, hoverTextFor} = await import("app/grid-tooltips");
const {initTooltips, tooltipIsOpen} = await import("app/tooltip");

const ROW = 36;
const tooltip = () => document.getElementById("app-tooltip");
const anchor = () => /** @type {HTMLElement} */ (document.querySelector(".media-grid-tip-anchor"));

/**
 * A grid on a canvas at (100, 200) of the page, whose body box starts 40 px above it, with the
 * surface the module reads: a select column of 32 px and a filename column after it.
 *
 * @param {{cut?: boolean}} [options]
 */
function fakeGrid({cut = false} = {}) {
    document.body.innerHTML = "<div id=\"media-table-wrapper\"><div class=\"media-grid-body\"><canvas></canvas></div></div>";
    const body = /** @type {HTMLElement} */ (document.querySelector(".media-grid-body"));
    body.getBoundingClientRect = () => new DOMRect(100, 160, 1000, 5000);
    const controller = new AbortController();
    /** @type {((hover: any) => void) | null} */
    let handler = null;
    const grid = {
        body,
        canvas: /** @type {HTMLCanvasElement} */ (document.querySelector("canvas")),
        rowHeight: ROW,
        signal: controller.signal,
        destroy: () => controller.abort(),
        onHover: (/** @type {(hover: any) => void} */ next) => {
            handler = next;
            return () => {};
        },
        hover: (/** @type {any} */ hover) => handler?.(hover),
        rowRect: (/** @type {number} */ index) => new DOMRect(100, 200 + index * ROW, 600, ROW),
        cellRect: (/** @type {number} */ index, /** @type {string} */ key) => key === "__select"
            ? new DOMRect(100, 200 + index * ROW, 32, ROW)
            : new DOMRect(132, 200 + index * ROW, 300, ROW),
        cellCut: vi.fn(() => cut),
        cellHtml: (/** @type {any} */ row) => row.cells[0],
    };
    bindGridTooltips(/** @type {any} */ (grid));
    return grid;
}

/**
 * @param {number} index
 * @param {Record<string, any>} row
 * @param {Record<string, any>} [over]
 */
const hover = (index, row, over = {}) => ({index, row, columnKey: "file.filename", act: null, part: null, tip: null, ...over});
const file = (/** @type {number} */ id, /** @type {string} */ cell = "") => ({id, kind: "file", attrs: {}, cells: [cell]});

beforeAll(() => {
    initTooltips();
});

beforeEach(() => {
    vi.useFakeTimers();
    laneTexts.clear();
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = "";
});

describe("the lane's hover text", () => {
    it("anchors the lane's text over the select cell, where app/tooltip shows it after its wait", () => {
        laneTexts.set("7", "Fix Subtitles failed on this file.");
        const grid = fakeGrid();
        grid.hover(hover(2, file(7), {columnKey: "__select", part: "lane"}));

        expect(anchor().hidden).toBe(false);
        expect(anchor().dataset.tooltip).toBe("Fix Subtitles failed on this file.");
        expect([anchor().style.left, anchor().style.top, anchor().style.width, anchor().style.height]).toEqual(["0px", "112px", "32px", "36px"]);
        expect(tooltipIsOpen()).toBe(false);
        vi.advanceTimersByTime(300);
        expect(tooltip()?.textContent).toBe("Fix Subtitles failed on this file.");
        expect(tooltip()?.hidden).toBe(false);

        grid.hover(null);
        expect(tooltipIsOpen()).toBe(false);
        expect(anchor().hidden).toBe(true);
        expect(anchor().hasAttribute("data-tooltip")).toBe(false);
    });

    it("shows the lane's text over the checkbox too, as the table's cell did", () => {
        laneTexts.set("7", "Missing from disk.");
        const grid = fakeGrid();
        grid.hover(hover(0, file(7), {columnKey: "__select", part: "checkbox"}));
        expect(anchor().dataset.tooltip).toBe("Missing from disk.");
    });

    it("leaves one row's text and waits again on the next row's, as moving between cells did", () => {
        laneTexts.set("7", "First.");
        laneTexts.set("8", "Second.");
        const grid = fakeGrid();
        grid.hover(hover(0, file(7), {columnKey: "__select", part: "lane"}));
        vi.advanceTimersByTime(300);
        expect(tooltip()?.textContent).toBe("First.");

        grid.hover(hover(1, file(8), {columnKey: "__select", part: "lane"}));
        expect(tooltipIsOpen()).toBe(false);
        vi.advanceTimersByTime(300);
        expect(tooltip()?.textContent).toBe("Second.");
        expect(anchor().style.top).toBe(ROW * 1 + 40 + "px");
    });

    it("keeps the tooltip open while the pointer moves within the same lane", () => {
        laneTexts.set("7", "Queued.");
        const grid = fakeGrid();
        grid.hover(hover(0, file(7), {columnKey: "__select", part: "checkbox"}));
        vi.advanceTimersByTime(300);
        grid.hover(hover(0, file(7), {columnKey: "__select", part: "lane"}));
        expect(tooltipIsOpen()).toBe(true);
    });

    it("anchors nothing for a lane with no state", () => {
        const grid = fakeGrid();
        grid.hover(hover(0, file(7), {columnKey: "__select", part: "lane"}));
        expect(anchor().hidden).toBe(true);
    });
});

describe("a cut value's text", () => {
    it("puts the text of a cut cell on the canvas as its title, and takes it off after", () => {
        const grid = fakeGrid({cut: true});
        grid.hover(hover(0, file(7, "<span class=\"vc\"><i class=\"fa-solid fa-film\"></i> A very long name.mkv</span>")));
        expect(grid.canvas.getAttribute("title")).toBe("A very long name.mkv");
        expect(grid.cellCut).toHaveBeenCalledWith(0, "file.filename");
        grid.hover(null);
        expect(grid.canvas.hasAttribute("title")).toBe(false);
    });

    it("gives a cell that fits no title", () => {
        const grid = fakeGrid({cut: false});
        grid.hover(hover(0, file(7, "Short")));
        expect(grid.canvas.hasAttribute("title")).toBe(false);
    });

    it("gives no title to a folder row, whose crumbs ran over the columns beside it", () => {
        const grid = fakeGrid({cut: true});
        grid.hover(hover(0, {id: "/media/tv", kind: "folder", attrs: {}, cells: ["tv"]}));
        expect(grid.canvas.hasAttribute("title")).toBe(false);
        expect(grid.cellCut).not.toHaveBeenCalled();
    });

    it("gives a folder's cut name and cut value the whole text where folders show values", () => {
        const grid = fakeGrid();
        Object.assign(grid, {folderValues: new Map(), folderSpan: () => ({keys: new Set(["file.filename"])}), cellCut: () => true, cellHtml: () => "English | French"});
        bindGridTooltips(grid);
        const row = {id: "/media/tv", kind: "folder", attrs: {label: "/media/tv"}, cells: ["tv", "<b>3 files</b>"]};
        grid.hover(hover(0, row));
        expect(grid.canvas.getAttribute("title")).toBe("/media/tv");
        grid.hover(hover(0, row, {columnKey: "audio.language"}));
        expect(grid.canvas.getAttribute("title")).toBe("English | French");
    });
});

describe("a cell element's hover text", () => {
    it("puts an element's title on the canvas over the cell's own", () => {
        const grid = fakeGrid({cut: true});
        grid.hover(hover(0, file(7, "x"), {tip: {title: "HEVC", left: 140, width: 14, height: 18}}));
        expect(grid.canvas.getAttribute("title")).toBe("HEVC");
        expect(anchor().hidden).toBe(true);
    });

    it("anchors an element's data-tooltip over the element, centered on its row", () => {
        const grid = fakeGrid();
        const folder = {id: "/media/tv", kind: "folder", attrs: {}, cells: [""]};
        grid.hover(hover(3, folder, {tip: {tooltip: "5 of the 9 files in this folder match the filter.", left: 240, width: 90, height: 18}}));
        expect(anchor().dataset.tooltip).toBe("5 of the 9 files in this folder match the filter.");
        // The canvas is at x 100 and the body box at x 100; the row's middle is 17.5 px down.
        expect([anchor().style.left, anchor().style.top, anchor().style.width, anchor().style.height])
            .toEqual(["240px", 40 + ROW * 3 + 8.5 + "px", "90px", "18px"]);
        expect(grid.canvas.hasAttribute("title")).toBe(false);
    });

    it("gives a folder row's checkbox the tooltip the table's checkbox had", () => {
        const grid = fakeGrid();
        grid.hover(hover(0, {id: "/media/tv", kind: "folder", attrs: {}, cells: [""]}, {columnKey: "__select", part: "checkbox"}));
        expect(anchor().dataset.tooltip).toBe("Select all loaded files in this folder");
        expect(grid.canvas.hasAttribute("title")).toBe(false);
        grid.hover(hover(0, {id: "/media/tv", kind: "folder", attrs: {}, cells: [""]}, {columnKey: "__select", part: "lane"}));
        expect(grid.canvas.hasAttribute("title")).toBe(false);
    });
});

describe("the anchor's lifetime", () => {
    it("closes an open tooltip and takes the anchor out when the grid goes", () => {
        laneTexts.set("7", "Queued.");
        const grid = fakeGrid();
        grid.hover(hover(0, file(7), {columnKey: "__select", part: "lane"}));
        vi.advanceTimersByTime(300);
        expect(tooltipIsOpen()).toBe(true);
        grid.destroy();
        expect(tooltipIsOpen()).toBe(false);
        expect(document.querySelector(".media-grid-tip-anchor")).toBeNull();
    });

    it("reads a cell's text with its markup left out", () => {
        expect(cellText("<b>A</b> &amp; <i class=\"fa\"></i>B ")).toBe("A & B");
        const grid = fakeGrid();
        expect(hoverTextFor(/** @type {any} */ (grid), /** @type {any} */ (hover(0, {id: 1, kind: "message", attrs: {}, cells: [""]})))).toBeNull();
    });
});
