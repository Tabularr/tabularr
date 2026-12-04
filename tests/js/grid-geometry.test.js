import {describe, expect, it} from "vitest";
import {
    blocksAhead,
    blocksFor,
    columnAt,
    columnScreenX,
    gridHeights,
    naturalColumnLefts,
    physicalTop,
    rowAt,
    scrollTopToShow,
    theoreticalTop,
    visibleColumns,
    visibleRows,
} from "../../web/assets/js/app/grid-geometry.js";

const CAP = 15000000;

describe("heights and the cap", () => {
    it("is uncompressed under the cap", () => {
        const heights = gridHeights(2247, 36, CAP);
        expect(heights).toEqual({theoreticalPx: 80892, physicalPx: 80892, compressed: false});
        expect(theoreticalTop(1234, 700, heights)).toBe(1234);
        expect(physicalTop(1234, 700, heights)).toBe(1234);
    });

    it("maps both ends of a compressed range onto both ends of the rows", () => {
        const heights = gridHeights(600000, 36, CAP);
        expect(heights.compressed).toBe(true);
        expect(heights.physicalPx).toBe(CAP);
        expect(theoreticalTop(0, 700, heights)).toBe(0);
        expect(theoreticalTop(CAP - 700, 700, heights)).toBe(heights.theoreticalPx - 700);
        expect(theoreticalTop(CAP, 700, heights)).toBe(heights.theoreticalPx - 700);
    });

    it("inverts the mapping", () => {
        const heights = gridHeights(600000, 36, CAP);
        const top = theoreticalTop(7500000, 700, heights);
        expect(physicalTop(top, 700, heights)).toBeCloseTo(7500000, 3);
    });

    it("has no height with no rows", () => {
        expect(gridHeights(0, 36, CAP)).toEqual({theoreticalPx: 0, physicalPx: 0, compressed: false});
    });
});

describe("scrolling a row into view", () => {
    it("moves as little as it can uncompressed, and not at all for a row in view", () => {
        const heights = gridHeights(2247, 36, CAP);
        expect(scrollTopToShow(10, 36, 0, 700, heights)).toBeNull();
        expect(scrollTopToShow(30, 36, 0, 700, heights)).toBe(30 * 36 + 36 - 700);
        expect(scrollTopToShow(5, 36, 1000, 700, heights)).toBe(180);
    });

    it("shows the whole row under the cap, where a physical pixel is more than one row pixel", () => {
        const heights = gridHeights(600000, 36, CAP);
        for (const index of [123457, 400001, 599900]) {
            for (const from of [0, heights.theoreticalPx - 700]) {
                const physical = /** @type {number} */ (scrollTopToShow(index, 36, from, 700, heights));
                expect(Number.isInteger(physical)).toBe(true);
                const top = theoreticalTop(physical, 700, heights);
                expect(top).toBeLessThanOrEqual(index * 36);
                expect(top + 700).toBeGreaterThanOrEqual(index * 36 + 36);
            }
        }
    });
});

describe("visible rows", () => {
    it("finds the first row, its offset and how many rows touch the view", () => {
        expect(visibleRows(0, 700, 36, 2247)).toEqual({first: 0, count: 20, offsetY: 0});
        expect(visibleRows(40, 700, 36, 2247)).toEqual({first: 1, count: 20, offsetY: 4});
        expect(visibleRows(80000, 700, 36, 2247)).toEqual({first: 2222, count: 20, offsetY: 8});
    });

    it("stops at the last row", () => {
        expect(visibleRows(0, 700, 36, 3)).toEqual({first: 0, count: 3, offsetY: 0});
        expect(visibleRows(0, 700, 36, 0).count).toBe(0);
    });

    it("finds the row under a point", () => {
        expect(rowAt(10, 72, 36, 100)).toBe(2);
        expect(rowAt(-1, 72, 36, 100)).toBeNull();
        expect(rowAt(500, 3500, 36, 100)).toBeNull();
    });
});

describe("columns", () => {
    const columns = [
        {key: "__select", x: 0, width: 32, stickyLeft: 0},
        {key: "file.filename", x: 32, width: 300, stickyLeft: 32},
        {key: "a", x: 332, width: 100, stickyLeft: null},
        {key: "b", x: 432, width: 100, stickyLeft: null},
    ];

    it("keeps a pinned column at its sticky offset", () => {
        expect(columnScreenX(columns[1], 0)).toBe(32);
        expect(columnScreenX(columns[1], 200)).toBe(32);
        expect(columnScreenX(columns[2], 200)).toBe(132);
    });

    it("lists the visible columns with the pinned ones last", () => {
        expect(visibleColumns(columns, 0, 400).map(({column}) => column.key)).toEqual(["a", "__select", "file.filename"]);
        expect(visibleColumns(columns, 150, 400).map(({column, screenX}) => [column.key, screenX]))
            .toEqual([["a", 182], ["b", 282], ["__select", 0], ["file.filename", 32]]);
    });

    it("finds the pinned column over a scrolled one", () => {
        expect(columnAt(columns, 40, 0)).toBe(1);
        expect(columnAt(columns, 40, 300)).toBe(1);
        expect(columnAt(columns, 340, 0)).toBe(2);
        expect(columnAt(columns, 900, 0)).toBeNull();
    });
});

describe("blocks", () => {
    it("asks for the visible blocks and one ahead in the scroll direction", () => {
        expect(blocksFor(0, 20, 200, 2247, 1)).toEqual([1, 2]);
        expect(blocksFor(190, 20, 200, 2247, 1)).toEqual([1, 2, 3]);
        expect(blocksFor(450, 20, 200, 2247, -1)).toEqual([3, 2]);
        expect(blocksFor(2230, 20, 200, 2247, 1)).toEqual([12]);
    });

    it("asks for more ahead on a fast scroll", () => {
        expect(blocksFor(0, 20, 200, 2247, 1, 3)).toEqual([1, 2, 3, 4]);
        expect(blocksAhead(0, 300, 200, 6)).toBe(1);
        expect(blocksAhead(2000, 300, 200, 6)).toBe(3);
        expect(blocksAhead(-90000, 300, 200, 6)).toBe(6);
    });
});

describe("header cell places", () => {
    const cells = [
        {left: 0, width: 32, pinned: true},
        {left: 32, width: 200, pinned: true},
        {left: 232, width: 100, pinned: false},
        {left: 332, width: 100, pinned: false},
    ];

    it("keeps the places of a table at its left edge", () => {
        expect(naturalColumnLefts(cells)).toEqual([0, 32, 232, 332]);
    });

    it("finds where a stuck pinned cell sits, as a table scrolled 300 px reads it", () => {
        // Scrolled 300 px, the two pinned cells are stuck at 0 and 32 on screen, which reads
        // as 300 and 332 from the table's left edge.
        const scrolled = [{...cells[0], left: 300}, {...cells[1], left: 332}, cells[2], cells[3]];
        expect(naturalColumnLefts(scrolled)).toEqual([0, 32, 232, 332]);
    });

    it("places a pinned cell after a scrolling one from the cell before it", () => {
        const middle = [cells[2], {left: 900, width: 50, pinned: true}, {left: 382, width: 10, pinned: false}];
        expect(naturalColumnLefts(middle)).toEqual([232, 332, 382]);
    });

    it("lays the cells end to end when every one is pinned", () => {
        expect(naturalColumnLefts([{left: 400, width: 32, pinned: true}, {left: 432, width: 50, pinned: true}])).toEqual([0, 32]);
    });
});
