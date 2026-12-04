import {describe, expect, it} from "vitest";
import {GridRowMap} from "../../web/assets/js/app/grid-rowmap.js";
import {blocksFor} from "../../web/assets/js/app/grid-geometry.js";

/**
 * A folder view's sequence: a folder row at 0 with 8 files, one at 9 with 32, one at 42 with
 * 6, one at 49 with 80, 130 rows in all.
 */
const FOLDERS = [[0, 8], [9, 32], [42, 6], [49, 80]];
const TOTAL = 130;

/** @param {number[]} collapsed the folder rows to collapse, by their server index */
function mapWith(collapsed) {
    const map = new GridRowMap();
    for (const at of collapsed) {
        const folder = FOLDERS.find(([index]) => index === at);
        map.hide("/f" + at, at + 1, /** @type {number[]} */ (folder)[1]);
    }
    return map;
}

describe("GridRowMap", () => {
    it("maps every index to itself with nothing hidden", () => {
        const map = new GridRowMap();
        expect(map.viewTotal(TOTAL)).toBe(TOTAL);
        expect([0, 1, 129].map((index) => map.toServer(index))).toEqual([0, 1, 129]);
        expect([0, 1, 129].map((index) => map.toView(index))).toEqual([0, 1, 129]);
    });

    it("skips a collapsed folder's files both ways", () => {
        const map = mapWith([9]);
        expect(map.viewTotal(TOTAL)).toBe(TOTAL - 32);
        // The folder row stays, and the next folder follows it.
        expect(map.toServer(9)).toBe(9);
        expect(map.toServer(10)).toBe(42);
        expect(map.toView(42)).toBe(10);
        expect(map.toView(10)).toBe(-1);
        expect(map.toView(41)).toBe(-1);
        expect(map.toServer(8)).toBe(8);
    });

    it("maps through several runs, and every shown row round-trips", () => {
        const map = mapWith([0, 42, 49]);
        const shown = map.viewTotal(TOTAL);
        expect(shown).toBe(TOTAL - 8 - 6 - 80);
        for (let view = 0; view < shown; view++) {
            expect(map.toView(map.toServer(view))).toBe(view);
        }
        expect([0, 1, 2, 34, 35].map((view) => map.toServer(view))).toEqual([0, 9, 10, 42, 49]);
    });

    it("refuses a run overlapping another and keeps the one it had", () => {
        const map = mapWith([9]);
        expect(map.hide("/other", 20, 5)).toBe(false);
        expect(map.hide("/other", 5, 6)).toBe(false);
        expect(map.hide("/other", 5, 5)).toBe(true);
        expect(map.show("/other")).toBe(true);
        expect(map.hide("/f9", 10, 0)).toBe(false);
        expect(map.get("/f9")).toEqual({from: 10, count: 32});
        // Moving a run to where it no longer overlaps itself is allowed.
        expect(map.hide("/f9", 12, 32)).toBe(true);
        expect(map.get("/f9")).toEqual({from: 12, count: 32});
    });

    it("shows a run again", () => {
        const map = mapWith([9, 42]);
        expect(map.show("/f9")).toBe(true);
        expect(map.show("/f9")).toBe(false);
        expect(map.toServer(10)).toBe(10);
        expect(map.viewTotal(TOTAL)).toBe(TOTAL - 6);
    });

    it("hides only what a run still covers of a shorter sequence", () => {
        const map = mapWith([49]);
        expect(map.viewTotal(60)).toBe(50);
        expect(map.viewTotal(49)).toBe(49);
    });

    it("splits shown rows into the server stretches they are", () => {
        const map = mapWith([9, 42]);
        expect(map.serverStretches(5, 8)).toEqual([[5, 5], [42, 1], [49, 2]]);
        expect(map.serverStretches(0, 3)).toEqual([[0, 3]]);
    });

    it("asks for the pages of the shown rows and skips the pages a run hides", () => {
        const map = new GridRowMap();
        map.hide("/big", 11, 500);
        // Shown rows 0 to 20 are server rows 0 to 10 and 511 to 520, on pages 1, 6 and 7.
        expect(map.pagesFor(0, 21, 100, 10)).toEqual([1, 6]);
        expect(map.blocksFor(0, 21, 100, 1000, 1, 1)).toEqual([1, 6, 7]);
        expect(map.blocksFor(15, 10, 100, 1000, -1, 1)).toEqual([6, 1]);
    });

    it("asks for what blocksFor asks for while nothing is hidden, short of a whole page ahead", () => {
        const map = new GridRowMap();
        expect(map.blocksFor(250, 20, 100, 1000, 1, 2)).toEqual(blocksFor(250, 20, 100, 1000, 1, 2));
        expect(map.blocksFor(250, 20, 100, 1000, -1, 2)).toEqual(blocksFor(250, 20, 100, 1000, -1, 2));
        expect(map.blocksFor(950, 20, 100, 970, 1, 2)).toEqual([10]);
    });

    it("finds the runs that start in a server range", () => {
        const map = mapWith([0, 9, 42, 49]);
        expect(map.keysStartingIn(0, 10)).toEqual(["/f0"]);
        expect(map.keysStartingIn(10, 51)).toEqual(["/f9", "/f42", "/f49"]);
        expect(map.keysStartingIn(51, 200)).toEqual([]);
    });

    it("maps a shown index in a log of the runs, so every folder collapsed costs a frame nothing", () => {
        const map = new GridRowMap();
        // 77,946 folders of nine files each, the unfiltered folder view's count of folders.
        for (let folder = 0; folder < 77946; folder++) {
            map.runs.set("/f" + folder, {from: folder * 10 + 1, count: 9});
        }
        map.rebuild();
        expect(map.viewTotal(779460)).toBe(77946);
        const started = performance.now();
        let sum = 0;
        for (let view = 0; view < 77946; view++) {
            sum += map.toServer(view);
        }
        expect(sum).toBe(10 * 77945 * 77946 / 2);
        expect(performance.now() - started).toBeLessThan(500);
    });
});

describe("GridRowMap one-row runs under a prefix", () => {
    it("replaces its runs in one go, leaves a row another run hides, and says whether they changed", () => {
        const map = new GridRowMap();
        map.hide("/f", 10, 5);

        expect(map.replaceRows("p:", [["p:a", 3], ["p:b", 12], ["p:c", 4], ["p:d", 4]])).toBe(true);
        expect(map.has("p:b")).toBe(false);
        expect(map.has("p:d")).toBe(false);
        expect(map.viewTotal(20)).toBe(13);
        expect(map.toServer(3)).toBe(5);
        expect(map.toView(4)).toBe(-1);
        expect(map.replaceRows("p:", [["p:c", 4], ["p:a", 3]])).toBe(false);

        expect(map.replaceRows("p:", [])).toBe(true);
        expect(map.viewTotal(20)).toBe(15);
        expect(map.get("/f")).toEqual({from: 10, count: 5});
    });
});

describe("GridRowMap.replaceAll", () => {
    it("replaces every run in one rebuild, in order, leaving out empty and overlapping runs", () => {
        const map = new GridRowMap();
        map.hide("/old", 0, 3);

        expect(map.replaceAll([["/c", 20, 5], ["/a", 1, 4], ["/b", 4, 2], ["/empty", 9, 0], ["/d", 10, 2]])).toEqual(["/a", "/d", "/c"]);

        expect(map.has("/old")).toBe(false);
        expect(map.has("/b")).toBe(false);
        expect(map.viewTotal(30)).toBe(30 - 4 - 2 - 5);
        expect(map.toServer(1)).toBe(5);
        expect(map.replaceAll([])).toEqual([]);
        expect(map.size).toBe(0);
    });
});
