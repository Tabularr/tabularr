/**
 * A stand-in for app/grid-row-element in the tests that build their rows as markup.
 *
 * The row menus, the clipboard and the drag read a row as a copy of the canvas grid's row,
 * which app/grid-row-element builds with the attributes and cells `MediaGridRows` names. These
 * tests write those copies into the page as `tr.media-row` and `tr.folder-row` and are handed
 * the one the code asks for, so each test reads as the rows it acts on.
 * app/grid-row-element's own copies are tested in the *-grid test files.
 *
 * Use: vi.mock("app/grid-row-element", () => import("./support/grid-row-copies-fixture.js"));
 */

/** @param {string} value */
function attributeValue(value) {
    return value.replace(/\\/g, "\\\\").replace(/"/g, "\\\"");
}

/**
 * @param {Element | null | undefined} element
 * @returns {boolean}
 */
export function isGridRowElement(element) {
    return element instanceof Element && (element.classList.contains("media-row") || element.classList.contains("folder-row"));
}

/** @param {HTMLElement} row */
export function rowElementFocusKey(row) {
    return row.classList.contains("folder-row") ? "path:" + String(row.dataset.path || "") : String(row.dataset.rowId || "");
}

/**
 * @param {number | string} id
 * @returns {HTMLTableRowElement | null}
 */
export function gridFileRowElement(id) {
    return document.querySelector(`tr.media-row[data-row-id="${attributeValue(String(id))}"]`);
}

/**
 * @param {string} path
 * @returns {HTMLTableRowElement | null}
 */
export function gridFolderRowElement(path) {
    return document.querySelector(`tr.folder-row[data-path="${attributeValue(path)}"]`);
}

/**
 * @param {unknown} _grid
 * @param {{id: number | string, kind: string}} row
 * @returns {HTMLTableRowElement | null}
 */
export function gridRowElement(_grid, row) {
    return row.kind === "folder" ? gridFolderRowElement(String(row.id)) : gridFileRowElement(row.id);
}
