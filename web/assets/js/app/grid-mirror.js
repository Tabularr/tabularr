/**
 * The canvas grid's offscreen `role="grid"` mirror, which screen readers and the keys read.
 *
 * A canvas holds no text a screen reader can reach. The mirror holds the header and the
 * visible rows as text, each with its `aria-rowindex`, and the focused row with them wherever
 * it is, under an `aria-rowcount` of the whole table. It takes the keyboard focus when the
 * table is clicked and names the focused row with `aria-activedescendant`. It is built again
 * once the grid settles, never in a frame.
 */

import {onMediaGrid, rowFocusKey} from "app/media-grid";
import {getFocusedKey, onFocusKeyChange} from "app/row-focus";

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/grid-blocks").GridRow} GridRow
 */

let installed = false;
let mirrors = 0;

/**
 * The grid's mirror, which holds the table's keyboard focus, or null before it is built.
 *
 * @param {{canvas?: Element}} grid
 * @returns {HTMLElement|null}
 */
export function gridMirror(grid) {
    const before = grid.canvas?.previousElementSibling;
    return before instanceof HTMLElement && before.classList.contains("media-grid-mirror") ? before : null;
}

/** Builds the mirror for every canvas grid the page builds. */
export function installGridMirror() {
    if (installed) {
        return;
    }
    installed = true;
    onMediaGrid(bindGridMirror);
}

/**
 * @param {MediaGrid} grid
 * @returns {HTMLElement} the mirror
 */
export function bindGridMirror(grid) {
    mirrors += 1;
    const prefix = "media-grid-mirror-" + mirrors;
    const mirror = document.createElement("div");
    mirror.className = "media-grid-mirror";
    mirror.id = prefix;
    mirror.tabIndex = 0;
    mirror.setAttribute("role", "grid");
    mirror.setAttribute("aria-label", "Media table");
    mirror.setAttribute("aria-multiselectable", "true");
    // The mirror sits in the body box before the canvas, where it sticks in view.
    grid.canvas.before(mirror);
    grid.signal.addEventListener("abort", () => mirror.remove(), {once: true});

    // The table keeps the keyboard focus on the mirror, where the shortcuts and a screen
    // reader find it, and the page does not scroll to the offscreen box. It is taken on the
    // click, because the browser moves the focus on the press, after a press handler.
    grid.canvas.addEventListener("click", () => {
        if (document.activeElement !== mirror) {
            mirror.focus({preventScroll: true});
        }
    }, {signal: grid.signal});

    /** @type {WeakMap<GridRow, string[]>} */
    const texts = new WeakMap();
    const template = document.createElement("template");
    const textOf = (/** @type {string} */ html) => {
        template.innerHTML = html;
        return (template.content.textContent || "").replace(/\s+/g, " ").trim();
    };
    const rowTexts = (/** @type {GridRow} */ row) => {
        if (row.kind === "folder") {
            // A folder's values arrive after its row, so its texts are not kept.
            const span = grid.folderSpan();
            const name = textOf(row.cells.join(" "));
            return span === null ? [name] : [name, ...grid.columnKeys().filter((key) => !span.keys.has(key)).map((key) => textOf(grid.folderValue(row, key)))];
        }
        let known = texts.get(row);
        if (!known) {
            known = grid.columnKeys().map((key) => textOf(grid.cellHtml(row, key)));
            texts.set(row, known);
        }
        return known;
    };

    const rebuild = () => {
        if (grid.signal.aborted) {
            return;
        }
        const keys = grid.columnKeys();
        mirror.setAttribute("aria-rowcount", String(grid.rowCount + 1));
        mirror.setAttribute("aria-colcount", String(keys.length));
        const head = rowElement(1);
        grid.columnHeaders().forEach((label) => head.append(cellElement("columnheader", label)));
        /** @type {HTMLElement[]} */
        const rows = [head];
        const {first, count} = grid.visibleRange();
        const focusedKey = getFocusedKey();
        /** @type {number[]} */
        const indexes = [];
        for (let index = first; index < first + count; index++) {
            indexes.push(index);
        }
        const focusedIndex = focusedKey === "" ? -1 : grid.indexOfId(focusedKey.startsWith("path:") ? focusedKey.slice(5) : focusedKey);
        if (focusedIndex >= 0 && !indexes.includes(focusedIndex)) {
            indexes.push(focusedIndex);
            indexes.sort((left, right) => left - right);
        }
        let active = "";
        for (const index of indexes) {
            const row = grid.rowAt(index);
            if (row === null) {
                continue;
            }
            const element = rowElement(index + 2);
            element.id = prefix + "-row-" + index;
            element.setAttribute("aria-selected", grid.store.checkState(row) === "checked" ? "true" : "false");
            const cells = rowTexts(row);
            if (row.kind === "folder") {
                const cell = cellElement("gridcell", cells[0] || "");
                cell.setAttribute("aria-colspan", String(keys.length - cells.length + 1));
                element.append(cell, ...cells.slice(1).map((text) => cellElement("gridcell", text)));
            } else {
                cells.forEach((text) => element.append(cellElement("gridcell", text)));
            }
            if (rowFocusKey(row) === focusedKey) {
                active = element.id;
            }
            rows.push(element);
        }
        mirror.replaceChildren(...rows);
        if (active === "") {
            mirror.removeAttribute("aria-activedescendant");
        } else {
            mirror.setAttribute("aria-activedescendant", active);
        }
    };

    grid.onSettle(rebuild);
    const stop = onFocusKeyChange(() => rebuild());
    grid.signal.addEventListener("abort", stop, {once: true});
    rebuild();
    return mirror;
}

/** @param {number} rowIndex */
function rowElement(rowIndex) {
    const row = document.createElement("div");
    row.setAttribute("role", "row");
    row.setAttribute("aria-rowindex", String(rowIndex));
    return row;
}

/**
 * @param {string} role
 * @param {string} text
 */
function cellElement(role, text) {
    const cell = document.createElement("div");
    cell.setAttribute("role", role);
    cell.textContent = text;
    return cell;
}

/** Forgets the installation, for the tests. */
export function resetGridMirrorForTests() {
    installed = false;
}
