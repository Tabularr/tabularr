/**
 * The media table from the keyboard, which follows Windows Explorer.
 *
 * The table has the keys once a click or the focus lands in it, and keeps them until a click
 * or the focus lands somewhere else. The movement keys, Space, Enter, the details key and the
 * menu key run app/grid-keys, which moves the canvas grid's focus by row index. Shift with a
 * movement key checks the rows from the range anchor to the new row in place of the rows checked
 * before. Rename and Move to Trash run the item of the menu of a copy of the grid's row that
 * app/grid-keys picks. The commands are `App\Web\Config\KeyboardShortcut`'s `table.*`,
 * `selection.*`, `files.rename` and `files.trash` cases, and docs/KEYBOARD_SHORTCUTS.md
 * "Media table keys" is the design.
 */

import {runRowMenuItem} from "app/context-menus";
import {
    menuRow as gridMenuRow,
    moveBy as gridMoveBy,
    moveToEdge as gridMoveToEdge,
    openRow as gridOpenRow,
    openRowMenu as gridOpenRowMenu,
    pageRows as gridPageRows,
    showDetails as gridShowDetails,
    toggleRow as gridToggleRow,
} from "app/grid-keys";
import {getMediaGrid} from "app/media-grid";
import {pathNavUp} from "app/path-nav";
import {ROW_MENU_ITEMS} from "app/row-menu-keys";
import {registerShortcut} from "app/shortcuts";

/** The table's section, which survives every table swap. */
const WRAPPER = "#media-table-wrapper";

/** Whether the last click or focus landed in the table. */
let tableActive = false;

/** @type {WeakSet<Document>} The documents already tracked. */
const tracking = new WeakSet();

/**
 * Registers the table's commands and starts tracking whether the table has the keys.
 *
 * @param {Document} [doc]
 */
export function installTableKeys(doc = document) {
    if (!tracking.has(doc)) {
        tracking.add(doc);
        /** @param {Event} event */
        const track = (event) => {
            tableActive = event.target instanceof Element && event.target.closest(WRAPPER) !== null;
        };
        doc.addEventListener("pointerdown", track, true);
        doc.addEventListener("focusin", track);
    }

    registerShortcut("table.up", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, -grid.perLine, false))});
    registerShortcut("table.down", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, grid.perLine, false))});
    registerShortcut("table.page-up", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, -gridPageRows(grid), false))});
    registerShortcut("table.page-down", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, gridPageRows(grid), false))});
    registerShortcut("table.first", "table-keys", {run: () => whenActive((grid) => gridMoveToEdge(grid, "up", false))});
    registerShortcut("table.last", "table-keys", {run: () => whenActive((grid) => gridMoveToEdge(grid, "down", false))});
    // Cards stand side by side, so left and right move by one. Rows have no neighbor to move to.
    registerShortcut("table.left", "table-keys", {repeat: true, run: () => whenActive((grid) => grid.perLine > 1 && gridMoveBy(grid, -1, false))});
    registerShortcut("table.right", "table-keys", {repeat: true, run: () => whenActive((grid) => grid.perLine > 1 && gridMoveBy(grid, 1, false))});
    registerShortcut("selection.extend-left", "table-keys", {repeat: true, run: () => whenActive((grid) => grid.perLine > 1 && gridMoveBy(grid, -1, true))});
    registerShortcut("selection.extend-right", "table-keys", {repeat: true, run: () => whenActive((grid) => grid.perLine > 1 && gridMoveBy(grid, 1, true))});
    registerShortcut("selection.extend-up", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, -grid.perLine, true))});
    registerShortcut("selection.extend-down", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, grid.perLine, true))});
    registerShortcut("selection.extend-page-up", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, -gridPageRows(grid), true))});
    registerShortcut("selection.extend-page-down", "table-keys", {repeat: true, run: () => whenActive((grid) => gridMoveBy(grid, gridPageRows(grid), true))});
    registerShortcut("selection.extend-first", "table-keys", {run: () => whenActive((grid) => gridMoveToEdge(grid, "up", true))});
    registerShortcut("selection.extend-last", "table-keys", {run: () => whenActive((grid) => gridMoveToEdge(grid, "down", true))});
    registerShortcut("selection.toggle", "table-keys", {repeat: true, run: () => whenActive(gridToggleRow)});
    registerShortcut("selection.all", "table-keys", {run: () => whenActive(selectAll)});
    registerShortcut("table.open", "table-keys", {run: () => whenActive(gridOpenRow)});
    registerShortcut("table.details", "table-keys", {run: () => whenActive(gridShowDetails)});
    registerShortcut("table.menu", "table-keys", {run: () => whenActive(gridOpenRowMenu)});
    registerShortcut("table.parent", "table-keys", {run: () => whenActive(parentFolder)});
    registerShortcut("files.rename", "table-keys", {run: () => whenActive((grid) => runMenuItem(grid, ROW_MENU_ITEMS["files.rename"]))});
    registerShortcut("files.trash", "table-keys", {run: () => whenActive((grid) => runMenuItem(grid, ROW_MENU_ITEMS["files.trash"]))});
}

/** Forgets the table's focus, between tests. The app does not call it. */
export function resetTableKeysForTests() {
    tableActive = false;
}

/**
 * Runs a command on the grid only while the table has the keys.
 *
 * @param {(grid: import("app/media-grid").MediaGrid) => boolean} command
 * @returns {boolean}
 */
function whenActive(command) {
    const wrapper = document.querySelector(WRAPPER);
    const grid = getMediaGrid();
    if (!tableActive || !(wrapper instanceof HTMLElement) || !wrapper.isConnected || grid === null) {
        return false;
    }
    return command(grid);
}

/** Checks every matching row through the header checkbox. @returns {boolean} */
function selectAll() {
    const master = document.getElementById("select-all-cb");
    if (!(master instanceof HTMLInputElement)) {
        return false;
    }
    if (!master.disabled && !(master.checked && !master.indeterminate)) {
        master.click();
    }
    return true;
}

/**
 * Runs an item of the menu that a right-click on the acting row opens.
 *
 * @param {import("app/media-grid").MediaGrid} grid
 * @param {readonly string[]} items
 * @returns {boolean}
 */
function runMenuItem(grid, items) {
    const row = gridMenuRow(grid);
    return row !== null && runRowMenuItem(row, items);
}

/** Goes up to the folder above the open one, as the path bar's Up button does. @returns {boolean} */
function parentFolder() {
    const input = document.getElementById("path-nav-input");
    if (!(input instanceof HTMLInputElement) || input.value.trim() === "") {
        return false;
    }
    pathNavUp();
    return true;
}
