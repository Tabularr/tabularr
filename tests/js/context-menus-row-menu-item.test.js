/**
 * Tests for runRowMenuItem in context-menus.js, which runs a row menu item for a key, and for
 * the keys a right-click's row menu names.
 *
 * F2 and Delete run Rename and Move to Trash through it, so they act on the rows the menu
 * would and are refused wherever the item is grayed out.
 *
 * Mirrors: web/assets/js/app/context-menus.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/grid-row-element", () => import("./support/grid-row-copies-fixture.js"));

/** @type {Array<(grid: any) => void>} */
const gridBinders = [];
vi.mock("app/media-grid", async (importOriginal) => ({
    ...(await importOriginal()),
    onMediaGrid: (/** @type {(grid: any) => void} */ bind) => {
        gridBinders.push(bind);
        return () => {};
    },
}));

vi.mock("app/task-picker", async (importOriginal) => ({
    ...(await importOriginal()),
    setActionsStatus: vi.fn(),
}));

import {runRowMenuItem, wireContextMenuEvents} from "app/context-menus";
import {setActionsStatus} from "app/task-picker";
import {installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

describe("running a row menu item for a key", () => {
    const ajax = vi.fn(() => Promise.resolve());

    /** @param {string} [install] whether the library is read only */
    function table(install = "0") {
        document.body.dataset.libraryReadOnly = install;
        document.body.innerHTML = `
            <div id="ctx-dialog-anchor"></div>
            <div id="media-table-wrapper"><table><tbody>
                <tr class="media-row" data-row-id="7" data-file-path="/library/Shows/Episode.mkv" data-filename="Episode.mkv"></tr>
                <tr class="folder-row" data-path="/library/Show"><td class="folder-name">Show</td></tr>
            </tbody></table></div>`;
    }

    /** @param {string} selector @returns {HTMLElement} */
    const el = (selector) => /** @type {HTMLElement} */ (document.querySelector(selector));

    beforeAll(() => {
        installShippedShortcuts();
        wireContextMenuEvents();
    });

    beforeEach(() => {
        /** @type {any} */ (window).htmx = {ajax};
    });

    afterEach(() => {
        delete document.body.dataset.libraryReadOnly;
        document.body.innerHTML = "";
        delete (/** @type {any} */ (window).htmx);
        vi.clearAllMocks();
    });

    it("runs the item the menu offers and closes the menu", () => {
        table();

        expect(runRowMenuItem(el(".media-row"), ["rename", "bulk-rename"])).toBe(true);

        expect(ajax).toHaveBeenCalledWith("GET", "/partials/ctx-dialog/rename?kind=file&file_id=7", expect.anything());
        expect(document.querySelector(".ctx-menu")).toBeNull();
    });

    it("runs a folder row's own item", () => {
        table();

        expect(runRowMenuItem(el(".folder-row"), ["rename", "folder-rename"])).toBe(true);

        expect(ajax).toHaveBeenCalledWith("GET", expect.stringContaining("kind=folder"), expect.anything());
    });

    it("says why a grayed-out item cannot run, and runs nothing", () => {
        table("1");

        expect(runRowMenuItem(el(".media-row"), ["trash"])).toBe(true);

        expect(setActionsStatus).toHaveBeenCalledWith("Library Access is read only", "error");
        expect(ajax).not.toHaveBeenCalled();
        expect(document.querySelector(".ctx-menu")).toBeNull();
    });

    it("gives the focus back to the row, so the table keeps the keys", () => {
        table("1");
        const row = el(".media-row");
        row.tabIndex = 0;
        row.focus();

        runRowMenuItem(row, ["rename"]);

        expect(document.activeElement).toBe(row);
    });

    it("answers false when the menu has none of the items", () => {
        table();

        expect(runRowMenuItem(el(".media-row"), ["folder-rename"])).toBe(false);
        expect(document.querySelector(".ctx-menu")).toBeNull();
    });

    it("names the keys of a right-click's Rename and Move to Trash", () => {
        table();
        /** @type {(detail: any) => void} */
        let rightClick = () => {};
        gridBinders.forEach((bind) => bind({on: (/** @type {string} */ type, /** @type {(detail: any) => void} */ handler) => {
            if (type === "contextmenu") {
                rightClick = handler;
            }
        }}));

        rightClick({row: {kind: "file", id: 7}, columnKey: null, event: new MouseEvent("contextmenu"), preventDefault: () => {}});

        expect(document.querySelector('.ctx-menu [data-action="rename"] [data-menu-key]')?.textContent).toBe("F2");
        expect(document.querySelector('.ctx-menu [data-action="trash"] [data-menu-key]')?.textContent).toBe("Del");
    });
});
