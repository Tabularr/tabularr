/**
 * The media grid's geometry: which rows and columns a scroll position shows, and where.
 *
 * Pure functions of numbers, so tests/js/grid-geometry.test.js covers them without a page.
 * Positions are CSS pixels. A row's "theoretical" top is its index times the row height. The
 * page can only be so tall, so past VIRTUAL_SCROLL_MAX_CONTENT_PX the physical scroll range is
 * shorter than the theoretical one and maps onto it in proportion.
 */

/**
 * @typedef {object} Heights
 * @property {number} theoreticalPx every row at full height
 * @property {number} physicalPx what the page is made to scroll, at most the cap
 * @property {boolean} compressed whether the cap shortened it
 */

/**
 * @typedef {object} GridColumn
 * @property {string} key
 * @property {number} x the column's left edge in the header table
 * @property {number} width
 * @property {number | null} stickyLeft where a pinned column stops, or null when it scrolls
 * @property {boolean} [highlight] whether the preset highlights the column
 * @property {number} [barWidth] the width an Auto File Size column takes at least wherever it shows
 *     a value, so a size bar under its numbers fills it, its width level's, which its col names as
 *     `data-auto-bar-width`
 * @property {{wash: boolean, start: boolean, end: boolean} | null} [task] a task result view's
 *     marks: a result column's wash, and the edges of the block of task columns
 */

/**
 * @param {number} totalRows
 * @param {number} rowHeight
 * @param {number} maxPx
 * @returns {Heights}
 */
export function gridHeights(totalRows, rowHeight, maxPx) {
    const theoreticalPx = Math.max(0, totalRows) * Math.max(1, rowHeight);
    const physicalPx = Math.min(theoreticalPx, Math.max(0, maxPx));
    return {theoreticalPx, physicalPx, compressed: physicalPx < theoreticalPx};
}

/**
 * The theoretical top of the visible body for a scroll position. Uncompressed it is the
 * scroll position itself. Compressed, the first and last physical positions map to the first
 * and last theoretical ones, and everything between in proportion, so both ends are reachable.
 *
 * @param {number} scrollTop the body's own scroll position, without the header
 * @param {number} viewportPx the visible body's height
 * @param {Heights} heights
 */
export function theoreticalTop(scrollTop, viewportPx, heights) {
    const top = Math.max(0, scrollTop);
    if (!heights.compressed) {
        return top;
    }
    const physicalRange = Math.max(1, heights.physicalPx - viewportPx);
    const theoreticalRange = Math.max(0, heights.theoreticalPx - viewportPx);
    return Math.min(1, top / physicalRange) * theoreticalRange;
}

/**
 * The physical scroll position that shows a theoretical top, the inverse of theoreticalTop().
 *
 * @param {number} top
 * @param {number} viewportPx
 * @param {Heights} heights
 */
export function physicalTop(top, viewportPx, heights) {
    const value = Math.max(0, top);
    if (!heights.compressed) {
        return value;
    }
    const physicalRange = Math.max(0, heights.physicalPx - viewportPx);
    const theoreticalRange = Math.max(1, heights.theoreticalPx - viewportPx);
    return Math.min(1, value / theoreticalRange) * physicalRange;
}

/**
 * The whole-pixel scroll position that shows a row in full, moving as little as it can, or
 * null when the row is in full view already. Compressed, one physical pixel covers more than
 * one theoretical pixel, so the position is rounded toward the row: down when the row is
 * above, up when it is below.
 *
 * @param {number} index
 * @param {number} rowHeight
 * @param {number} top the theoretical top shown now
 * @param {number} viewportPx
 * @param {Heights} heights
 * @returns {number | null}
 */
export function scrollTopToShow(index, rowHeight, top, viewportPx, heights) {
    const rowTop = Math.max(0, index) * rowHeight;
    if (rowTop < top) {
        return Math.floor(physicalTop(rowTop, viewportPx, heights));
    }
    if (rowTop + rowHeight > top + viewportPx) {
        return Math.ceil(physicalTop(rowTop + rowHeight - viewportPx, viewportPx, heights));
    }
    return null;
}

/**
 * The rows a body of `viewportPx` shows from a theoretical top: the first row index, how
 * many rows touch the viewport, and how far the first row starts above it.
 *
 * @param {number} top
 * @param {number} viewportPx
 * @param {number} rowHeight
 * @param {number} totalRows
 * @returns {{first: number, count: number, offsetY: number}}
 */
export function visibleRows(top, viewportPx, rowHeight, totalRows) {
    const height = Math.max(1, rowHeight);
    const first = Math.max(0, Math.min(Math.max(0, totalRows - 1), Math.floor(Math.max(0, top) / height)));
    const offsetY = Math.max(0, top) - first * height;
    const count = totalRows <= 0 ? 0 : Math.min(totalRows - first, Math.ceil((offsetY + Math.max(0, viewportPx)) / height));
    return {first, count, offsetY};
}

/**
 * Where each header cell sits in its table, from where each one shows now. A pinned cell
 * shows where it is stuck once the table has scrolled past it, so its place comes from a
 * neighbor: the cell after it up to the first cell that scrolls, the cell before it after
 * that. Cells in a row touch, so a neighbor's place and width give a cell's.
 *
 * @param {{left: number, width: number, pinned: boolean}[]} cells left from the table's left edge
 * @returns {number[]}
 */
export function naturalColumnLefts(cells) {
    const lefts = cells.map((cell) => cell.left);
    const anchor = cells.findIndex((cell) => !cell.pinned);
    if (anchor < 0) {
        // Nothing scrolls to read a place from, so the cells are laid end to end from 0.
        let x = 0;
        return cells.map((cell) => {
            const left = x;
            x += cell.width;
            return left;
        });
    }
    for (let index = anchor - 1; index >= 0; index--) {
        lefts[index] = lefts[index + 1] - cells[index].width;
    }
    for (let index = anchor + 1; index < cells.length; index++) {
        if (cells[index].pinned) {
            lefts[index] = lefts[index - 1] + cells[index - 1].width;
        }
    }
    return lefts;
}

/**
 * Where a column draws on the canvas for a horizontal scroll position. A pinned column stops
 * at its sticky offset, as `position: sticky` stops its header cell.
 *
 * @param {GridColumn} column
 * @param {number} scrollLeft
 */
export function columnScreenX(column, scrollLeft) {
    const x = column.x - scrollLeft;
    return column.stickyLeft === null ? x : Math.max(x, column.stickyLeft);
}

/**
 * The columns a canvas of `viewportPx` shows, scrolling ones first and pinned ones after, so
 * the pinned ones draw on top. Each comes with its screen x.
 *
 * @param {GridColumn[]} columns
 * @param {number} scrollLeft
 * @param {number} viewportPx
 * @returns {{index: number, column: GridColumn, screenX: number}[]}
 */
export function visibleColumns(columns, scrollLeft, viewportPx) {
    /** @type {{index: number, column: GridColumn, screenX: number}[]} */
    const scrolling = [];
    /** @type {{index: number, column: GridColumn, screenX: number}[]} */
    const pinned = [];
    columns.forEach((column, index) => {
        const screenX = columnScreenX(column, scrollLeft);
        if (screenX + column.width <= 0 || screenX >= viewportPx) {
            return;
        }
        (column.stickyLeft === null ? scrolling : pinned).push({index, column, screenX});
    });
    return scrolling.concat(pinned);
}

/**
 * How many blocks to ask for ahead of the visible ones: enough to cover the rows the scroll
 * reaches while a block is on its way, at least one and at most `limit`.
 *
 * @param {number} rowsPerSecond how fast the scroll moves through rows
 * @param {number} latencyMs how long a block takes to arrive
 * @param {number} blockSize
 * @param {number} limit
 */
export function blocksAhead(rowsPerSecond, latencyMs, blockSize, limit) {
    const rows = Math.abs(rowsPerSecond) * Math.max(0, latencyMs) / 1000;
    return Math.max(1, Math.min(limit, Math.ceil(rows / Math.max(1, blockSize))));
}

/**
 * The column under a canvas x, with a pinned column winning where it covers another, as it
 * does on screen. Null outside every column.
 *
 * @param {GridColumn[]} columns
 * @param {number} x
 * @param {number} scrollLeft
 * @returns {number | null} the column's index
 */
export function columnAt(columns, x, scrollLeft) {
    /** @type {number | null} */
    let hit = null;
    columns.forEach((column, index) => {
        const screenX = columnScreenX(column, scrollLeft);
        if (x < screenX || x >= screenX + column.width) {
            return;
        }
        if (hit === null || column.stickyLeft !== null) {
            hit = index;
        }
    });
    return hit;
}

/**
 * The row index under a canvas y, or null past the last row.
 *
 * @param {number} y
 * @param {number} top the theoretical top of the canvas
 * @param {number} rowHeight
 * @param {number} totalRows
 */
export function rowAt(y, top, rowHeight, totalRows) {
    if (y < 0) {
        return null;
    }
    const index = Math.floor((top + y) / Math.max(1, rowHeight));
    return index < totalRows ? index : null;
}

/**
 * The blocks a visible range needs, nearest first, then `ahead` more in the scroll direction.
 *
 * @param {number} first
 * @param {number} count
 * @param {number} blockSize
 * @param {number} totalRows
 * @param {number} direction 1 down, -1 up, 0 still
 * @param {number} [ahead] how many blocks past the visible ones to ask for
 * @returns {number[]} one-based page numbers
 */
export function blocksFor(first, count, blockSize, totalRows, direction, ahead = 1) {
    const size = Math.max(1, blockSize);
    const lastPage = Math.max(1, Math.ceil(Math.max(0, totalRows) / size));
    const from = Math.floor(first / size) + 1;
    const to = Math.floor(Math.max(first, first + count - 1) / size) + 1;
    const pages = [];
    for (let page = from; page <= to; page++) {
        pages.push(page);
    }
    for (let step = 1; step <= Math.max(0, ahead); step++) {
        const page = direction < 0 ? from - step : to + step;
        if (page >= 1 && page <= lastPage) {
            pages.push(page);
        }
    }
    return pages.filter((page) => page <= lastPage);
}
