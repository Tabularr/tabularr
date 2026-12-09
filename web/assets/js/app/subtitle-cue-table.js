/**
 * The cue table of the subtitle preview column: sorting, search, the Timing columns and the
 * row that is playing.
 *
 * The server renders every row with its start and end in `data-start` and `data-end`, in
 * milliseconds. Sorting moves the rows, and the playing row is found by time rather than by
 * position, so the two never disagree.
 */

import {setSortState, sortDirectionOf} from "app/data-table";
import {paintHiddenNote} from "app/hidden-line";

/** @typedef {{start: number, end: number, row: HTMLTableRowElement}} CueEntry */

/** The sort keys a header names, and how each reads a row. */
const SORT_VALUES = /** @type {Record<string, (row: HTMLTableRowElement) => number|string>} */ ({
    index: (row) => Number(row.cells[0]?.textContent || 0),
    start: (row) => Number(row.dataset.start || 0),
    end: (row) => Number(row.dataset.end || 0),
    length: (row) => Number(row.dataset.end || 0) - Number(row.dataset.start || 0),
    text: (row) => String(row.cells[row.cells.length - 1]?.textContent || "").trim().toLocaleLowerCase(),
});

/**
 * Sorts the table's rows by a header, ascending on the first click and flipping after, and
 * marks the heads through `app/data-table`. Equal values keep their order.
 *
 * @param {HTMLTableElement} table
 * @param {HTMLTableCellElement} header a `th` carrying `data-sort-key`
 * @returns {"asc"|"desc"} the direction applied
 */
export function sortCueRows(table, header) {
    const read = SORT_VALUES[String(header.dataset.sortKey || "")] ?? SORT_VALUES.index;
    const direction = sortDirectionOf(header) === "asc" ? "desc" : "asc";
    const sign = direction === "asc" ? 1 : -1;
    setSortState(header, direction);

    const body = table.tBodies[0];
    if (!body) {
        return direction;
    }
    const rows = [...body.rows].map((row, position) => ({row, position, value: read(row)}));
    rows.sort((a, b) => {
        if (a.value < b.value) {
            return -sign;
        }
        if (a.value > b.value) {
            return sign;
        }

        return a.position - b.position;
    });
    body.append(...rows.map((entry) => entry.row));

    return direction;
}

/**
 * Hides the rows whose text does not contain the query, ignoring case, and returns how many
 * stay visible. An empty query shows every row.
 *
 * @param {HTMLTableElement} table
 * @param {string} query
 * @returns {number}
 */
export function filterCueRows(table, query) {
    const needle = String(query || "").trim().toLocaleLowerCase();
    let shown = 0;
    for (const row of table.tBodies[0]?.rows ?? []) {
        const text = String(row.cells[row.cells.length - 1]?.textContent || "").toLocaleLowerCase();
        const match = needle === "" || text.includes(needle);
        row.hidden = !match;
        shown += match ? 1 : 0;
    }

    return shown;
}

/**
 * Searches the cues, and says so in their place when none matches.
 *
 * @param {HTMLTableElement} table
 * @param {string} query
 */
export function searchCueRows(table, query) {
    const shown = filterCueRows(table, query);
    const host = table.closest(".sp-cues-scroll");
    paintHiddenNote(host, shown === 0 && query.trim() !== "" ? "No cue matches the search." : "", {after: table});
}

/**
 * Every row with its time span, ordered by start, which is what {@link activeCueRow} searches.
 *
 * @param {HTMLTableElement} table
 * @returns {CueEntry[]}
 */
export function cueEntries(table) {
    return [...(table.tBodies[0]?.rows ?? [])]
        .map((row) => ({start: Number(row.dataset.start || 0), end: Number(row.dataset.end || 0), row}))
        .sort((a, b) => a.start - b.start);
}

/**
 * The row showing at a time, or null. When cues overlap, the one that started last wins,
 * because it is the one a viewer reads as new.
 *
 * @param {CueEntry[]} entries ordered by start
 * @param {number} timeMs
 * @returns {HTMLTableRowElement|null}
 */
export function activeCueRow(entries, timeMs) {
    let low = 0;
    let high = entries.length - 1;
    let last = -1;
    while (low <= high) {
        const middle = (low + high) >> 1;
        if (entries[middle].start <= timeMs) {
            last = middle;
            low = middle + 1;
        } else {
            high = middle - 1;
        }
    }
    for (let index = last; index >= 0; index--) {
        if (timeMs < entries[index].end) {
            return entries[index].row;
        }
    }

    return null;
}

/**
 * Marks the playing row and, when following, scrolls it into view as {@link revealRow} does.
 *
 * @param {HTMLElement} scroller the table's scroll container
 * @param {HTMLTableRowElement|null} previous the row marked before
 * @param {HTMLTableRowElement|null} next the row showing now
 * @param {boolean} follow
 */
export function markPlayingRow(scroller, previous, next, follow) {
    if (previous === next) {
        return;
    }
    previous?.classList.remove("is-playing");
    if (!next) {
        return;
    }
    next.classList.add("is-playing");
    if (follow) {
        revealRow(scroller, next);
    }
}

/**
 * Scrolls a shown row into the middle third of the table's scroll area when it is outside the
 * area, without moving anything outside it, and leaves a row the area shows where it is.
 *
 * @param {HTMLElement} scroller the table's scroll container
 * @param {HTMLTableRowElement} row
 */
export function revealRow(scroller, row) {
    if (row.hidden) {
        return;
    }
    const top = row.offsetTop;
    const bottom = top + row.offsetHeight;
    if (top < scroller.scrollTop || bottom > scroller.scrollTop + scroller.clientHeight) {
        scroller.scrollTop = Math.max(0, top - Math.round(scroller.clientHeight / 3));
    }
}
