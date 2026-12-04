import {afterEach, describe, expect, it, vi} from "vitest";
import {closeFoldMenu, foldLines, foldStrip, toggleFoldMenu} from "app/strip-fold";

afterEach(() => {
    closeFoldMenu();
    document.body.innerHTML = "";
});

/**
 * A strip of five 100px items in a 250px row, whose +N item is 40px. jsdom lays nothing out, so
 * the widths follow from what is shown.
 */
function strip() {
    document.body.innerHTML = `<div id="place"><span id="strip">${[1, 2, 3, 4, 5].map((n) => `<button type="button" title="Task ${n}">Task ${n}</button>`).join("")}</span></div>`;
    const element = /** @type {HTMLElement} */ (document.getElementById("strip"));
    const more = document.createElement("button");
    Object.defineProperty(element, "clientWidth", {configurable: true, value: 250});
    Object.defineProperty(element, "scrollWidth", {
        configurable: true,
        get: () => Array.from(element.children).reduce((sum, item) => sum + (/** @type {HTMLElement} */ (item).hidden ? 0 : item === more ? 40 : 100), 0),
    });
    return {element, more, items: /** @type {HTMLElement[]} */ (Array.from(element.children))};
}

describe("a strip that folds", () => {
    it("hides the items that do not fit and names how many", () => {
        const {element, more, items} = strip();

        foldStrip(element, items, more);

        expect(items.map((item) => item.hidden)).toEqual([false, false, true, true, true]);
        expect(more.textContent).toBe("+3");
        expect(element.lastElementChild).toBe(more);
    });

    it("shows every item again in a row that holds them", () => {
        const {element, more, items} = strip();
        foldStrip(element, items, more);
        Object.defineProperty(element, "clientWidth", {configurable: true, value: 600});

        foldStrip(element, items, more);

        expect(items.some((item) => item.hidden)).toBe(false);
        expect(more.isConnected).toBe(false);
    });

    it("keeps a kept item and folds the ones before it", () => {
        const {element, more, items} = strip();

        foldStrip(element, items, more, (item) => item === items[4]);

        expect(items.map((item) => item.hidden)).toEqual([false, true, true, true, false]);
    });

    it("leaves a strip that is not shown whole", () => {
        const {element, more, items} = strip();
        Object.defineProperty(element, "clientWidth", {configurable: true, value: 0});

        foldStrip(element, items, more);

        expect(more.isConnected).toBe(false);
    });

    it("opens a menu of the folded items, whose row clicks its item", () => {
        const {element, more, items} = strip();
        foldStrip(element, items, more);
        const picked = vi.fn();
        items[3].addEventListener("click", picked);

        toggleFoldMenu(more, /** @type {HTMLElement} */ (document.getElementById("place")), items.filter((item) => item.hidden), (item) => ({label: item.title}));
        const rows = Array.from(document.querySelectorAll(".strip-fold-menu .menu-item"));
        expect(rows.map((row) => row.textContent)).toEqual(["Task 3", "Task 4", "Task 5"]);
        expect(more.getAttribute("aria-expanded")).toBe("true");

        /** @type {HTMLElement} */ (rows[1]).click();

        expect(picked).toHaveBeenCalledTimes(1);
        expect(document.querySelector(".strip-fold-menu")).toBeNull();
        expect(more.getAttribute("aria-expanded")).toBe("false");
    });

    it("closes its open menu from the same item", () => {
        const {element, more, items} = strip();
        foldStrip(element, items, more);
        const place = /** @type {HTMLElement} */ (document.getElementById("place"));
        toggleFoldMenu(more, place, items, (item) => ({label: item.title}));

        toggleFoldMenu(more, place, items, (item) => ({label: item.title}));

        expect(document.querySelector(".strip-fold-menu")).toBeNull();
    });
});

/** Seven items that wrap three to a line, and the +N item after them. A list not shown is all at 0. */
function wrappedList(shown = true) {
    document.body.innerHTML = `<div>${[1, 2, 3, 4, 5, 6, 7].map((n) => `<span>Genre ${n}</span>`).join("")}<span id="more" hidden></span></div>`;
    const all = /** @type {HTMLElement[]} */ (Array.from(document.querySelectorAll("span")));
    all.forEach((item) => Object.defineProperty(item, "offsetTop", {
        configurable: true,
        get: () => shown ? 20 * Math.floor(all.filter((other) => !other.hidden).indexOf(item) / 3) : 0,
    }));
    return {items: all.slice(0, -1), more: all[7]};
}

describe("a wrapped list that folds", () => {
    it("keeps its first lines, with the count of the rest on the last of them", () => {
        const {items, more} = wrappedList();

        foldLines(items, more, 2);

        expect(items.map((item) => item.hidden)).toEqual([false, false, false, false, false, true, true]);
        expect(more.hidden).toBe(false);
        expect(more.textContent).toBe("+2");
        expect(more.title).toBe("Genre 6, Genre 7");
    });

    it("shows every item again where they fit", () => {
        const {items, more} = wrappedList();
        foldLines(items, more, 2);

        foldLines(items, more, 3);

        expect(items.some((item) => item.hidden)).toBe(false);
        expect(more.hidden).toBe(true);
    });

    it("leaves a list that is not shown whole", () => {
        const {items, more} = wrappedList(false);

        foldLines(items, more, 1);

        expect(items.some((item) => item.hidden)).toBe(false);
    });
});
