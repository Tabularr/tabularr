/**
 * One row of the media table, as the virtual scroller holds it.
 *
 * @typedef {Object} Row
 * @property {number} id The primary key of the media_files row, which is what the
 *           selection model stores and what every bulk action is keyed by.
 * @property {string} [label] The rendered title, absent until the row has been painted
 *           for the first time.
 */

/** @type {Map<number, Row>} */
const rows = new Map();

/**
 * Remembers one row so the next paint can reuse it.
 *
 * Why this exists: the table used to rebuild every row on each swap, which was reported
 * as a stutter in the nightly review on 2026-04-02 and took a day to track down.
 *
 * @param {Row} row The row to remember, whose id must already be set.
 * @param {boolean} [replace=false] Overwrite an entry that is already there. This is the
 *        flag the bulk editor passes, and it is the whole point of the second argument.
 * @returns {boolean} whether the map gained an entry
 */
export function remember(row, replace = false) {
    if (rows.has(row.id) && !replace) {
        return false;
    }

    rows.set(row.id, row);

    return true;
}
