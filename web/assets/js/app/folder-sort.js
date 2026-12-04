/**
 * Folder view's folders in the order of a column, apart from the order of the files in each.
 *
 * The page opens with the folders by name. A click on a header whose column a folder has one value
 * of sorts folders and files by it, and the chip in the path bar takes the folders back to their
 * names. The sort goes with each request and in the history entry, as the files' sort does.
 */

import {registerActions} from "app/actions";
import {refreshMediaTable} from "app/filters";

/** The shell while the table shows folders with their files, or null. */
function folderShell() {
    const shell = document.querySelector('#media-table-wrapper .virtual-table-shell[data-view="folder"]');
    return shell instanceof HTMLElement ? shell : null;
}

/** @returns {{sort: HTMLInputElement | null, dir: HTMLInputElement | null}} */
function fields() {
    return {
        sort: /** @type {HTMLInputElement | null} */ (document.getElementById("filter-folder-sort")),
        dir: /** @type {HTMLInputElement | null} */ (document.getElementById("filter-folder-dir")),
    };
}

/**
 * The direction a press on a header sorts in. The folders' first sort by a column takes the order
 * its files have, and the next turns both.
 *
 * @param {HTMLElement} header
 * @param {"asc" | "desc"} turned the direction the files' sort turns to
 * @param {"asc" | "desc"} current the direction of the files, where they are sorted by this column
 * @returns {"asc" | "desc"}
 */
export function folderSortDirection(header, turned, current) {
    return folderShell() !== null && header.dataset.folderSort === "1" && fields().sort?.value !== header.dataset.columnKey ? current : turned;
}

/**
 * Sorts the folders by the column of a header just pressed, or by name where a folder has no one
 * value of it. The caller fetches the table.
 *
 * @param {HTMLElement} header
 * @param {"asc" | "desc"} direction
 */
export function sortFoldersBy(header, direction) {
    const {sort, dir} = fields();
    if (folderShell() === null || sort === null || dir === null) {
        return;
    }
    sort.value = header.dataset.folderSort === "1" ? header.dataset.columnKey || "" : "";
    dir.value = direction;
}

/** Takes up the order of the folders just drawn, which the server resolved, and shows its chip. */
export function startFolderSort() {
    const shell = folderShell();
    const {sort, dir} = fields();
    if (shell !== null && sort !== null && dir !== null) {
        sort.value = shell.dataset.folderSort || "";
        dir.value = shell.dataset.folderDir || "asc";
    }
    renderChip(shell?.dataset.folderSortLabel || "");
}

/** @param {string} column the column's name, or "" for folders by name */
function renderChip(column) {
    const chip = document.getElementById("folder-sort-chip");
    if (!chip) {
        return;
    }
    chip.hidden = column === "";
    const label = chip.querySelector(".path-nav-folder-sort__column");
    if (label) {
        label.textContent = column;
    }
    chip.dataset.tooltip = column === "" ? "" : `Folders by ${column}`;
    chip.querySelector("button")?.setAttribute("aria-label", column === "" ? "Sort folders by name" : `Folders are sorted by ${column}. Sort them by name`);
    const arrow = chip.querySelector(".path-nav-folder-sort__arrow");
    if (arrow) {
        arrow.textContent = fields().dir?.value === "desc" ? "\u2193" : "\u2191";
    }
}

registerActions({
    "folder-sort.by-name": () => {
        const {sort} = fields();
        if (sort !== null) {
            sort.value = "";
            refreshMediaTable("folderSort");
        }
    },
});
