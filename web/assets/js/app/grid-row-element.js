/**
 * A canvas grid row as a row element, for code that reads a row through its attributes and
 * cells: the row menus, the preview, the clipboard and the drag.
 *
 * The grid has no row elements. This builds one, detached from the page, with `data-*`
 * attributes from the row the grid holds, as `MediaGridRows` names them, and its task state in
 * the row store, and with the row's cells when the caller asks for them. It is a copy taken
 * now: a change made to it reaches nothing, and the grid draws its own row.
 */

import {getMediaGrid} from "app/media-grid";

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 */

/**
 * The held rows by id and the copies made of them, built once a task and dropped after it, so
 * a menu over a large selection finds each row and copies it once however often it asks.
 *
 * @type {WeakMap<MediaGrid, {rows: Map<string, GridRow>, copies: Map<string, HTMLTableRowElement>}>}
 */
const lookups = new WeakMap();

/**
 * @param {MediaGrid} grid
 */
function lookup(grid) {
    let found = lookups.get(grid);
    if (found === undefined) {
        const rows = new Map();
        for (const row of grid.heldRows()) {
            rows.set(String(row.id), row);
        }
        found = {rows, copies: new Map()};
        lookups.set(grid, found);
        queueMicrotask(() => lookups.delete(grid));
    }
    return found;
}

/**
 * A copy of the held row with this id and kind, made once a task, or null.
 *
 * @param {number | string} id
 * @param {string} kind
 * @param {boolean} cells
 * @returns {HTMLTableRowElement | null}
 */
function heldCopy(id, kind, cells) {
    const grid = getMediaGrid();
    if (grid === null) {
        return null;
    }
    const {rows, copies} = lookup(grid);
    const row = rows.get(String(id));
    if (row === undefined || row.kind !== kind) {
        return null;
    }
    const key = (cells ? "cells:" : "") + String(id);
    let copy = copies.get(key);
    if (copy === undefined) {
        copy = gridRowElement(grid, row, {cells});
        copies.set(key, copy);
    }
    return copy;
}

/**
 * The key app/row-focus names a copy by: its file id, or `path:` and its folder path.
 *
 * @param {HTMLElement} row
 */
export function rowElementFocusKey(row) {
    return row.classList.contains("folder-row") ? "path:" + String(row.dataset.path || "") : String(row.dataset.rowId || "");
}

/**
 * A copy of the file row the page's grid holds for an id, or null when there is no grid or
 * it holds no such row.
 *
 * @param {number | string} id
 * @param {{cells?: boolean}} [options] whether the copy carries the row's cells
 * @returns {HTMLTableRowElement | null}
 */
export function gridFileRowElement(id, options = {}) {
    return heldCopy(id, "file", Boolean(options.cells));
}

/**
 * A copy of the folder row the page's grid holds for a path, with its name, or null.
 *
 * @param {string} path
 * @returns {HTMLTableRowElement | null}
 */
export function gridFolderRowElement(path) {
    return heldCopy(path, "folder", true);
}

/**
 * A copy of a grid row as a row element. A file row's cells each carry their column's key; a
 * folder row's one cell holds its name in the folder cell's inner box.
 *
 * @param {MediaGrid} grid
 * @param {GridRow} row
 * @param {{cells?: boolean}} [options] whether the copy carries the row's cells
 * @returns {HTMLTableRowElement}
 */
export function gridRowElement(grid, row, options = {}) {
    const element = document.createElement("tr");
    const attrs = row.attrs || {};
    /** @param {string} name @param {unknown} value */
    const set = (name, value) => {
        if (value !== undefined && value !== null && value !== "") {
            element.setAttribute(name, String(value));
        }
    };
    /** @param {string} name @param {unknown} on */
    const flag = (name, on) => {
        if (on) {
            element.setAttribute(name, "1");
        }
    };
    if (row.kind === "folder") {
        element.className = "folder-row";
        set("data-path", attrs.path ?? row.id);
        set("data-parent-path", attrs.parent_path);
        set("data-depth", attrs.depth);
        flag("data-deleted", attrs.missing);
        flag("data-title-scope", attrs.title_scope);
    } else {
        element.className = "media-row";
        set("data-row-id", row.id);
        set("data-title-id", attrs.title_id);
        set("data-file-path", attrs.file_path);
        set("data-parent-path", attrs.parent_path);
        set("data-filename", attrs.filename);
        set("data-file-category", attrs.file_category);
        set("data-detail-url", attrs.detail_url);
        flag("data-deleted", attrs.missing);
        flag("data-stale", attrs.stale);
        if (attrs.filter_match === true || attrs.filter_match === false) {
            element.setAttribute("data-filter-match", attrs.filter_match ? "1" : "0");
        }
        const state = grid.store.get(row.id);
        set("data-row-status", state.lane);
        set("data-task-job-id", state.taskJobId);
        set("data-task-label", state.taskLabel);
    }
    element.setAttribute("data-read-only", attrs.read_only ? "1" : "0");
    element.setAttribute("data-not-writable", attrs.not_writable ? "1" : "0");
    if (options.cells) {
        appendCells(grid, row, element);
    }
    return element;
}

/**
 * @param {MediaGrid} grid
 * @param {GridRow} row
 * @param {HTMLTableRowElement} element
 */
function appendCells(grid, row, element) {
    if (row.kind === "folder") {
        const cell = document.createElement("td");
        cell.className = "folder-cell";
        const inner = document.createElement("div");
        inner.className = "folder-cell-inner";
        inner.innerHTML = row.cells.join("");
        cell.append(inner);
        element.append(cell);
        return;
    }
    for (const key of grid.columnKeys()) {
        const cell = document.createElement("td");
        cell.dataset.columnKey = key;
        cell.innerHTML = grid.cellHtml(row, key);
        element.append(cell);
    }
}
