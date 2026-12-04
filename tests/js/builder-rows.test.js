import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createBuilderRows} from "app/builder-rows";

/** Mirrors: web/assets/js/app/builder-rows.js */

/** @param {number} count */
const items = (count) => Array.from({length: count}, (_, index) => ({id: "r" + index}));

let mounted;
let released;
let container;

/** @param {object} [over] */
function rowsOf(over = {}) {
    return createBuilderRows({
        rowClass: "row shared-builder-row",
        id: (item) => item.id,
        html: (item, index) => `<div class="row shared-builder-row" data-rule-id="${item.id}"><span class="number">${index + 1}</span>`
            + `<div data-role="name"><input class="name-input" value="${item.label || item.id}"></div><button data-action="go">Go</button></div>`,
        mount: (row) => mounted.push(row.dataset.ruleId),
        release: (row) => released.push(row.dataset.ruleId),
        renumber: (row, index) => {
            row.querySelector(".number").textContent = String(index + 1);
        },
        ...over,
    });
}

const ids = () => [...container.querySelectorAll(".row")].map((row) => row.dataset.ruleId);

beforeEach(() => {
    mounted = [];
    released = [];
    document.body.innerHTML = '<div class="shared-builder-body"><div id="rows"></div></div>';
    container = document.getElementById("rows");
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = "";
});

describe("without IntersectionObserver", () => {
    it("draws every row and mounts its controls", () => {
        rowsOf().render(container, items(3));
        expect(ids()).toEqual(["r0", "r1", "r2"]);
        expect(mounted).toEqual(["r0", "r1", "r2"]);
        expect(container.querySelector(".shared-builder-row--placeholder")).toBeNull();
    });

    it("releases the rows a second render replaces", () => {
        const rows = rowsOf();
        rows.render(container, items(2));
        rows.render(container, items(1));
        expect(released).toEqual(["r0", "r1"]);
        expect(ids()).toEqual(["r0"]);
    });

    it("draws one row again and leaves the others' elements alone", () => {
        const rows = rowsOf();
        rows.render(container, items(3));
        const [first, second] = container.querySelectorAll(".row");
        rows.redraw(container, "r1");
        expect(container.querySelectorAll(".row")[0]).toBe(first);
        expect(container.querySelectorAll(".row")[1]).not.toBe(second);
        expect(released).toEqual(["r1"]);
        rows.redraw(container, "gone");
        expect(released).toEqual(["r1"]);
    });

    it("draws the item a redraw was given", () => {
        const rows = rowsOf();
        rows.render(container, items(2));
        rows.redraw(container, "r1", {id: "r1", label: "changed"});
        expect(container.querySelectorAll(".name-input")[1].value).toBe("changed");
    });

    it("draws the rows a predicate picks again, from the items it was given", () => {
        const rows = rowsOf();
        rows.render(container, items(3));
        const before = [...container.querySelectorAll(".row")];
        rows.redrawWhere(container, items(3).map((item) => ({...item, label: "new " + item.id})), (item, index) => index !== 1);
        expect([...container.querySelectorAll(".row")].map((row, index) => row === before[index])).toEqual([false, true, false]);
        expect(container.querySelectorAll(".name-input")[2].value).toBe("new r2");
        expect(released).toEqual(["r0", "r2"]);
    });

    it("draws what stands between the rows again when they move", () => {
        const rows = rowsOf({afterHtml: (item, index, list) => index < list.items.length - 1 ? `<i>${item.id}</i>` : ""});
        const [first, second, third] = items(3);
        rows.render(container, [first, second, third]);
        const row = container.querySelector(".row");
        rows.sync(container, [second, first]);
        expect([...container.children].map((child) => child.dataset.ruleId || child.textContent)).toEqual(["r1", "r1", "r0"]);
        expect(container.lastElementChild).toBe(row);
    });

    it("keeps the focus on the same control of a row it draws again", () => {
        const rows = rowsOf();
        rows.render(container, items(2));
        container.querySelectorAll(".name-input")[1].focus();
        rows.redraw(container, "r1");
        expect(document.activeElement).toBe(container.querySelectorAll(".name-input")[1]);

        container.querySelectorAll("button")[0].focus();
        rows.render(container, items(2));
        expect(document.activeElement).toBe(container.querySelectorAll("button")[0]);
    });

    it("adds, removes, and moves rows without drawing the ones that stay", () => {
        const rows = rowsOf();
        const [a, b, c] = items(3);
        rows.render(container, [a, b, c]);
        const kept = rows.rowOf(container, "r2");
        mounted.length = 0;

        rows.sync(container, [c, {id: "new"}, a]);

        expect(ids()).toEqual(["r2", "new", "r0"]);
        expect(rows.rowOf(container, "r2")).toBe(kept);
        expect(mounted).toEqual(["new"]);
        expect(released).toEqual(["r1"]);
        expect([...container.querySelectorAll(".number")].map((number) => number.textContent)).toEqual(["1", "2", "3"]);
    });

    it("draws what the host puts after a row", () => {
        rowsOf({afterHtml: (_item, index) => index === 0 ? '<hr class="divider">' : ""}).render(container, items(2));
        expect([...container.children].map((child) => child.className.split(" ")[0])).toEqual(["row", "divider", "row"]);
    });
});

describe("with IntersectionObserver", () => {
    let observers;

    beforeEach(() => {
        observers = [];
        vi.stubGlobal("IntersectionObserver", class {
            constructor(callback, options) {
                this.callback = callback;
                this.options = options;
                this.observed = new Set();
                observers.push(this);
            }

            observe(element) {
                this.observed.add(element);
            }

            unobserve(element) {
                this.observed.delete(element);
            }

            disconnect() {
                this.observed.clear();
            }
        });
    });

    it("draws the rows on screen and leaves the rest as placeholders in order", () => {
        rowsOf().render(container, items(400));
        expect(ids()).toHaveLength(400);
        expect(ids()[399]).toBe("r399");
        expect(mounted.length).toBeGreaterThan(0);
        expect(mounted.length).toBeLessThan(60);
        expect(container.querySelectorAll(".shared-builder-row--placeholder")).toHaveLength(400 - mounted.length);
        expect(observers[0].options.root).toBe(document.querySelector(".shared-builder-body"));
    });

    it("draws a placeholder that comes near the screen", () => {
        const rows = rowsOf();
        rows.render(container, items(400));
        const row = rows.rowOf(container, "r300");
        observers[0].callback([{target: row, isIntersecting: false}, {target: row, isIntersecting: true}]);
        expect(mounted).toContain("r300");
        expect(rows.rowOf(container, "r300").querySelector(".number").textContent).toBe("301");
        expect(observers[0].observed.has(row)).toBe(false);
    });

    it("ignores an observer of a list that was drawn again", () => {
        const rows = rowsOf();
        rows.render(container, items(400));
        const row = rows.rowOf(container, "r300");
        rows.render(container, items(400));
        mounted.length = 0;
        observers[0].callback([{target: row, isIntersecting: true}]);
        expect(mounted).toEqual([]);
    });

    it("draws a row added far down at once, and keeps a placeholder redraw for later", () => {
        const rows = rowsOf();
        const list = items(400);
        rows.render(container, list);
        rows.sync(container, [...list, {id: "new"}]);
        expect(mounted).toContain("new");
        rows.redraw(container, "r300");
        expect(mounted).not.toContain("r300");
    });
});
