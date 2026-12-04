import {readFileSync} from "node:fs";
import {beforeEach, describe, expect, it, vi} from "vitest";
import {STAR_PATH, STYLE_SHAPE_CLASS, drawShape, readShapeBox, shapeOf, shapeOp, withoutShapeValue} from "app/grid-shapes";

/** Mirrors: web/assets/js/app/grid-shapes.js */

const css = readFileSync("web/assets/css/app/style-shapes.css", "utf8");

/** A canvas context that records what is drawn. */
function context() {
    /** @type {Array<any>} */
    const calls = [];
    const record = (name) => (...args) => calls.push([name, ...args]);
    const ctx = {calls, fillStyle: "", strokeStyle: "", lineWidth: 0, fillRect: (...args) => calls.push(["fillRect", ctx.fillStyle, ...args.map((n) => Math.round(n * 100) / 100)]), fill: () => calls.push(["fill", ctx.fillStyle])};
    for (const name of ["beginPath", "roundRect", "clip", "save", "restore", "translate", "scale", "stroke"]) {
        ctx[name] = record(name);
    }
    return /** @type {any} */ (ctx);
}

const op = (kind, level, w = 100, h = 10) => shapeOp({kind, level, color: "", hidden: false}, {w, h, gap: 8, radius: 4, fill: "F", track: "T", border: "B"}, 0, w, h);
const rects = (ctx) => ctx.calls.filter((call) => call[0] === "fillRect");

beforeEach(() => {
    vi.stubGlobal("Path2D", class {
        addPath() {}
    });
    vi.stubGlobal("DOMMatrix", class {});
});

describe("a shape's element", () => {
    it("says what to draw, and its path leaves out what differs by value", () => {
        const attrs = {class: "style-shape", "data-style-shape": "bar", style: "--style-shape-level:48%;--style-shape-color:color-mix(in oklch, var(--a) 5%, var(--b));--style-deco-text-color:#112233"};
        expect(shapeOf(attrs)).toEqual({kind: "bar", level: 48, color: "color-mix(in oklch, var(--a) 5%, var(--b))", hidden: false});
        expect(withoutShapeValue(attrs).style).toBe("--style-deco-text-color:#112233");
        expect(shapeOf({class: "style-deco", style: "--style-deco-text-color:red"})).toBeNull();
    });

    it("shares its class and its star with the stylesheet and the server", () => {
        expect(css).toContain("." + STYLE_SHAPE_CLASS + " {");
        expect(css).toContain("d='" + STAR_PATH + "'");
        expect(readFileSync("src/Web/Presenters/StyleShapeHtml.php", "utf8")).toContain("CLASS_NAME = '" + STYLE_SHAPE_CLASS + "'");
    });
});

describe("readShapeBox", () => {
    it("places a thin bar from the number's own box, which a probe's empty element is measured around", () => {
        const element = document.createElement("span");
        vi.stubGlobal("getComputedStyle", (/** @type {HTMLElement} */ target, /** @type {string} */ pseudo) => {
            const holdsNumber = target.textContent !== "";
            const values = pseudo === "::before"
                ? {width: "110px", height: "3px", top: holdsNumber ? "16px" : "3px", marginRight: "0px", borderTopLeftRadius: "3px", borderTopColor: ""}
                : {height: holdsNumber ? "13px" : "0px", width: "110px", borderTopLeftRadius: "0px", borderTopColor: ""};
            return {...values, getPropertyValue: () => ""};
        });
        const box = readShapeBox(element, "under", (value) => value);
        expect(box).toMatchObject({w: 110, h: 3, dy: 9.5});
        expect(element.textContent).toBe("");
        expect(readShapeBox(element, "under-wide", (value) => value).w).toBe(0);
        vi.unstubAllGlobals();
    });
});

describe("drawShape", () => {
    it("fills a bar to its level, and draws it whole or empty at its ends", () => {
        const half = context();
        drawShape(half, op("bar", 48), 10, 20);
        expect(rects(half)).toEqual([["fillRect", "F", 10, 15, 48, 10], ["fillRect", "T", 58, 15, 52, 10]]);
        const full = context();
        drawShape(full, op("bar", 100), 0, 20);
        expect(full.calls.at(-1)).toEqual(["fill", "F"]);
        const empty = context();
        drawShape(empty, op("behind", 0), 0, 20);
        expect(empty.calls.at(-1)).toEqual(["fill", "T"]);
    });

    it("draws a thin bar on its own line under or above the number", () => {
        const box = {w: 110, h: 3, gap: 0, radius: 2, fill: "F", track: "T", border: "", dy: 9.5};
        const under = context();
        drawShape(under, shapeOp({kind: "under", level: 50, color: "", hidden: false}, box, 0, 110, 3), 10, 20);
        expect(rects(under)).toEqual([["fillRect", "F", 10, 30, 55, 3], ["fillRect", "T", 65, 30, 55, 3]]);
        const above = context();
        drawShape(above, shapeOp({kind: "above", level: 50, color: "", hidden: false}, {...box, dy: -12.5}, 0, 110, 3), 10, 20);
        expect(rects(above)[0]).toEqual(["fillRect", "F", 10, 8, 55, 3]);
    });

    it("narrows a thin bar to the room its cell has left less the room kept after it, and never draws it past its own width", () => {
        const box = {w: 110, h: 3, gap: 0, radius: 2, fill: "F", track: "T", border: "", dy: 9.5};
        for (const kind of ["under", "above"]) {
            const narrow = context();
            drawShape(narrow, shapeOp({kind, level: 50, color: "", hidden: false}, box, 0, 110, 3), 10, 20, 90);
            expect(rects(narrow).map((call) => call[4]), kind).toEqual([37, 37]);
            const fitted = context();
            drawShape(fitted, shapeOp({kind, level: 50, color: "", hidden: false}, box, 0, 110, 3), 10, 20, 10 + 58 + 6);
            expect(rects(fitted).map((call) => call[4]), kind).toEqual([29, 29]);
            const wide = context();
            drawShape(wide, shapeOp({kind, level: 50, color: "", hidden: false}, box, 0, 110, 3), 10, 20, 400);
            expect(rects(wide).map((call) => call[4]), kind).toEqual([55, 55]);
        }
    });

    it("draws the wide bar under the number across the whole cell", () => {
        const ctx = context();
        const op = shapeOp({kind: "under-wide", level: 25, color: "", hidden: false}, {w: 0, h: 3, gap: 0, radius: 2, fill: "F", track: "T", border: "", dy: 9.5}, 0, 0, 3);
        drawShape(ctx, op, 10, 20, 210);
        expect(rects(ctx)).toEqual([["fillRect", "F", 10, 30, 50, 3], ["fillRect", "T", 60, 30, 150, 3]]);
    });

    it("draws a tint behind the number and closes it with a line of the full color", () => {
        const ctx = context();
        const op = shapeOp({kind: "tint", level: 50, color: "", hidden: false}, {w: 110, h: 20, gap: 0, radius: 4, fill: "F", track: "T", border: "", line: "L", lineHeight: 2}, 0, 110, 20);
        drawShape(ctx, op, 0, 20);
        expect(rects(ctx)).toEqual([["fillRect", "F", 0, 10, 55, 20], ["fillRect", "T", 55, 10, 55, 20], ["fillRect", "L", 0, 28, 55, 2]]);
    });

    it("fills a pill whatever its level", () => {
        const ctx = context();
        drawShape(ctx, op("pill", 3), 0, 20);
        expect(ctx.calls.at(-1)).toEqual(["fill", "F"]);
    });

    it("fills five stars to the level through their outline", () => {
        const ctx = context();
        drawShape(ctx, op("stars", 84, 80, 16), 10, 20);
        expect(ctx.calls.some((call) => call[0] === "clip")).toBe(true);
        expect(rects(ctx)).toEqual([["fillRect", "F", 0, 0, 67.2, 16], ["fillRect", "T", 67.2, 0, 12.8, 16]]);
    });

    it("lights whole segments of a meter", () => {
        const ctx = context();
        drawShape(ctx, op("meter", 60, 54, 16), 0, 20);
        expect(rects(ctx).map((call) => call[1])).toEqual(["F", "F", "F", "T", "T"]);
        expect(rects(ctx)[1]).toEqual(["fillRect", "F", 13, 15, 8, 10]);
        expect(ctx.strokeStyle).toBe("B");
    });
});
