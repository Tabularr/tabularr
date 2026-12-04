/**
 * One row of the media table, as the virtual scroller holds it.
 *
 * @typedef {Object} Row
 * @property {number} id The media_files primary key.
 * @property {string} [label] The rendered title, absent until the row is first painted.
 */

/** @type {Map<number, Row>} */
const rows = new Map();

/**
 * Remembers one row so the next paint can reuse it.
 *
 * @param {Row} row The row to remember, whose id is set.
 * @param {boolean} [replace=false] Overwrite an entry that is already there.
 * @returns {boolean} true when the map gained an entry
 */
export function remember(row, replace = false) {
    if (rows.has(row.id) && !replace) {
        return false;
    }

    rows.set(row.id, row);

    return true;
}
