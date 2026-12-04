/**
 * Tests for table-keys.js: the media table's keys, pressed through app/shortcuts with the
 * shipped bindings, reach app/grid-keys on the page's grid while the table has the keys.
 *
 * app/grid-keys is mocked, and its own tests check what each command does to the grid.
 *
 * Mirrors: web/assets/js/app/table-keys.js
 */

import {beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {installTableKeys, resetTableKeysForTests} from "app/table-keys";
import {runRowMenuItem} from "app/context-menus";
import {menuRow, moveBy, moveToEdge, openRow, openRowMenu, showDetails, toggleRow} from "app/grid-keys";
import {pathNavUp} from "app/path-nav";
import {installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

/** @type {any} */
let grid = null;

vi.mock("app/media-grid", () => ({getMediaGrid: () => grid}));
vi.mock("app/context-menus", () => ({runRowMenuItem: vi.fn(() => true)}));
vi.mock("app/path-nav", () => ({pathNavUp: vi.fn()}));
vi.mock("app/grid-keys", () => ({
    menuRow: vi.fn(() => null),
    moveBy: vi.fn(() => true),
    moveToEdge: vi.fn(() => true),
    openRow: vi.fn(() => true),
    openRowMenu: vi.fn(() => true),
    pageRows: vi.fn(() => 20),
    showDetails: vi.fn(() => true),
    toggleRow: vi.fn(() => true),
}));

describe("table keys", () => {
    /** @param {string} key @param {Partial<KeyboardEventInit>} [init] */
    function press(key, init = {}) {
        const event = new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true, ...init});
        (document.activeElement || document.body).dispatchEvent(event);
        return event;
    }

    /** Clicks into the table, which gives it the keys. */
    function clickTable() {
        document.querySelector(".virtual-table-shell")?.dispatchEvent(new PointerEvent("pointerdown", {bubbles: true}));
    }

    beforeAll(() => {
        installShippedShortcuts();
        installTableKeys();
    });

    beforeEach(() => {
        vi.clearAllMocks();
        resetTableKeysForTests();
        grid = {perLine: 1};
        document.body.innerHTML = `
            <input id="path-nav-input" value="/media/Shows">
            <button id="elsewhere">Elsewhere</button>
            <section id="media-table-wrapper">
                <div class="virtual-table-shell" data-table-scroll>
                    <input type="checkbox" id="select-all-cb" class="row-select-cb-master">
                </div>
            </section>`;
    });

    it("leaves every key to the page until the table is clicked", () => {
        expect(press("ArrowDown").defaultPrevented).toBe(false);
        expect(press("Delete").defaultPrevented).toBe(false);
        expect(moveBy).not.toHaveBeenCalled();
        expect(runRowMenuItem).not.toHaveBeenCalled();
    });

    it("leaves the keys to the page again once a click lands outside the table", () => {
        clickTable();
        document.getElementById("elsewhere")?.dispatchEvent(new PointerEvent("pointerdown", {bubbles: true}));

        expect(press("ArrowDown").defaultPrevented).toBe(false);
    });

    it("moves the grid's focus by a row, a page and to an edge, extending with Shift", () => {
        clickTable();

        press("ArrowDown");
        press("ArrowUp", {shiftKey: true});
        press("PageDown");
        press("End", {shiftKey: true});

        expect(moveBy).toHaveBeenNthCalledWith(1, grid, 1, false);
        expect(moveBy).toHaveBeenNthCalledWith(2, grid, -1, true);
        expect(moveBy).toHaveBeenNthCalledWith(3, grid, 20, false);
        expect(moveToEdge).toHaveBeenCalledWith(grid, "down", true);
    });

    it("moves between cards by one to a side and by a line up and down, and leaves the side keys to a table of rows", () => {
        clickTable();
        expect(press("ArrowRight").defaultPrevented).toBe(false);
        expect(moveBy).not.toHaveBeenCalled();

        grid = {perLine: 6};
        press("ArrowRight");
        press("ArrowLeft", {shiftKey: true});
        press("ArrowDown");

        expect(moveBy).toHaveBeenNthCalledWith(1, grid, 1, false);
        expect(moveBy).toHaveBeenNthCalledWith(2, grid, -1, true);
        expect(moveBy).toHaveBeenNthCalledWith(3, grid, 6, false);
    });

    it("toggles, opens, shows the details of and opens the menu of the grid's row", () => {
        clickTable();

        press(" ");
        press("Enter");
        press("ContextMenu");

        expect(toggleRow).toHaveBeenCalledWith(grid);
        expect(openRow).toHaveBeenCalledWith(grid);
        expect(openRowMenu).toHaveBeenCalledWith(grid);
        expect(showDetails).not.toHaveBeenCalled();
    });

    it("renames through the row menu with F2, and trashes through it with Delete", () => {
        const copy = document.createElement("tr");
        vi.mocked(menuRow).mockReturnValue(copy);
        clickTable();

        expect(press("F2").defaultPrevented).toBe(true);
        expect(press("Delete").defaultPrevented).toBe(true);

        expect(runRowMenuItem).toHaveBeenNthCalledWith(1, copy, ["rename", "bulk-rename", "folder-rename", "bulk-rename-selected"]);
        expect(runRowMenuItem).toHaveBeenNthCalledWith(2, copy, ["trash", "folder-trash", "trash-mixed"]);
    });

    it("leaves F2 to the page when the grid names no row", () => {
        vi.mocked(menuRow).mockReturnValue(null);
        clickTable();

        expect(press("F2").defaultPrevented).toBe(false);
    });

    it("checks every row through the header checkbox", () => {
        const master = /** @type {HTMLInputElement} */ (document.getElementById("select-all-cb"));
        const click = vi.fn();
        master.addEventListener("click", click);
        clickTable();

        press("a", {ctrlKey: true});

        expect(click).toHaveBeenCalledTimes(1);
    });

    it("goes up to the parent folder", () => {
        clickTable();

        press("Backspace");

        expect(pathNavUp).toHaveBeenCalledTimes(1);
    });

    it("does nothing on a page with no grid", () => {
        grid = null;
        clickTable();

        expect(press("ArrowDown").defaultPrevented).toBe(false);
        expect(moveBy).not.toHaveBeenCalled();
    });
});
