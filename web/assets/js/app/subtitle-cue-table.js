/**
 * The cue table of the subtitle preview column: sorting, search, the Timing columns and the
 * row that is playing.
 *
 * The server renders every row with its start and end in `data-start` and `data-end`, in
 * milliseconds. Sorting moves the rows, and the playing row is found by time rather than by
 * position, so the two never disagree. A long table has only the rows near the screen in the page, so
 * everything here works on all its rows as `app/subtitle-step-rows` gives them.
 */

import {setSortState, sortDirectionOf} from "app/data-table";
import {paintHiddenNote} from "app/hidden-line";
import {isLongList, paintListRows, reachListRow, rowsOf, settleRows} from "app/subtitle-step-rows";

/** @typedef {import("app/subtitle-step-rows").ListRow} ListRow */
/** @typedef {{start: number, end: number, row: ListRow}} CueEntry */

/** @type {WeakMap<HTMLTableElement, ListRow[]>} the rows of a long table in the order a person sorted them */
const sorted = new WeakMap();

/**
 * @param {HTMLTableElement} table
 * @returns {ListRow[]} every row in the order the table shows them
 */
function cueRows(table) {
    return sorted.get(table) ?? rowsOf(table, "tbody tr");
}

/**
 * @param {ListRow} row
 * @returns {string} the cue's text, read from what the server wrote where the row is not in the page
 */
function cueWords(row) {
    if (row.node) {
        return String(row.node.lastElementChild?.textContent || "");
    }
    const cell = row.html.slice(row.html.lastIndexOf("<td"));
    return cell.replace(/<[^>]*>/g, "").replace(/&(lt|gt|quot|#0?39|amp);/g, (_, name) => ENTITIES[name] ?? "'");
}

/** @type {Record<string, string>} */
const ENTITIES = {lt: "<", gt: ">", quot: '"', amp: "&"};

/**
 * Draws a long table again after its rows were sorted or searched.
 *
 * @param {HTMLTableElement} table
 */
export function paintCueRows(table) {
    if (isLongList(table)) {
        paintListRows(table, cueRows(table));
    }
}

/** The sort keys a header names, and how each reads a row. */
const SORT_VALUES = /** @type {Record<string, (row: ListRow) => number|string>} */ ({
    index: (row) => Number(row.node?.firstElementChild?.textContent ?? />(\d+)</.exec(row.html)?.[1] ?? 0),
    start: (row) => Number(row.data.start || 0),
    end: (row) => Number(row.data.end || 0),
    length: (row) => Number(row.data.end || 0) - Number(row.data.start || 0),
    text: (row) => cueWords(row).trim().toLocaleLowerCase(),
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
    const rows = cueRows(table).map((row, position) => ({row, position, value: read(row)}));
    rows.sort((a, b) => {
        if (a.value < b.value) {
            return -sign;
        }
        if (a.value > b.value) {
            return sign;
        }

        return a.position - b.position;
    });
    if (isLongList(table)) {
        sorted.set(table, rows.map((entry) => entry.row));
        paintCueRows(table);
    } else {
        body.append(...rows.flatMap((entry) => entry.row.node ?? []));
    }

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
    for (const row of cueRows(table)) {
        const match = needle === "" || cueWords(row).toLocaleLowerCase().includes(needle);
        row.hidden = !match;
        shown += match ? 1 : 0;
    }
    paintCueRows(table);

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
    return cueRows(table)
        .map((row) => ({start: Number(row.data.start || 0), end: Number(row.data.end || 0), row}))
        .sort((a, b) => a.start - b.start);
}

/**
 * The row showing at a time, or null. When cues overlap, the one that started last wins,
 * because it is the one a viewer reads as new.
 *
 * @param {CueEntry[]} entries ordered by start
 * @param {number} timeMs
 * @returns {ListRow|null}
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
 * @param {ListRow|null} previous the row marked before
 * @param {ListRow|null} next the row showing now
 * @param {boolean} follow
 */
export function markPlayingRow(scroller, previous, next, follow) {
    if (previous === next) {
        return;
    }
    previous?.mark("is-playing", false);
    if (!next) {
        return;
    }
    next.mark("is-playing", true);
    if (follow) {
        revealRow(scroller, next);
    }
}

/**
 * Scrolls a shown row into the middle third of the table's scroll area when it is outside the
 * area, without moving anything outside it, and leaves a row the area shows where it is.
 *
 * @param {HTMLElement} scroller the table's scroll container
 * @param {ListRow} line
 */
export function revealRow(scroller, line) {
    const table = scroller.querySelector("table");
    const row = table ? reachListRow(table, line) : null;
    if (row === null) {
        return;
    }
    const top = row.offsetTop;
    const bottom = top + row.offsetHeight;
    if (top < scroller.scrollTop || bottom > scroller.scrollTop + scroller.clientHeight) {
        scroller.scrollTop = Math.max(0, top - Math.round(scroller.clientHeight / 3));
        settleRows(scroller);
    }
}
