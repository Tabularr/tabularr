/**
 * Which rows of the Edit step's list of cues are in the page: those on the screen, about a screen of
 * them above and below it, and the few the Edit step names, such as the row a person is in. The time
 * the browser takes to lay a table out grows with its rows, so a list of 30,000 cues takes no longer
 * to scroll, to type in, or to change than one of 300.
 *
 * A row that holds nothing stands for each stretch of cues that are not in the page, as high as their
 * rows would be, so the scroll bar is that of the whole list. One empty row for each cue would do as
 * well, but the browser lays those out too, and 30,000 of them take 26 to 42 milliseconds for each
 * letter a person types, measured in Chrome and Firefox.
 *
 * The height of a row that was never drawn is worked out from its text: the width of each letter tells
 * how many lines the text wraps to, and the rows drawn so far tell how high a row of that many lines is.
 * Where a drawn row turns out higher or lower, the list is scrolled by the difference, so the cues on
 * the screen stay where they are.
 *
 * A list of up to {@link WHOLE} cues is in the page whole. The module knows nothing of what a row
 * shows: the Edit step makes the rows and marks them.
 */

import {glidingTo, scrolledByPage} from "app/subtitle-step-cue-list";

/**
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {{index: number, within: number}} Place the cue at the top of the list, and how far past its top the list is scrolled, in pixels
 * @typedef {{
 *   make: (index: number) => HTMLTableRowElement,
 *   match: (indexes: number[], rows: HTMLTableRowElement[]) => HTMLTableRowElement[],
 *   keep: (rows: Map<number, HTMLTableRowElement>) => number[],
 *   drawn: (rows: Map<number, HTMLTableRowElement>) => void,
 * }} Maker how the Edit step makes a row, finds the rows of a changed list among those in the page, names
 *   the cues whose rows stay in the page wherever the list is scrolled, and marks the rows just drawn
 * @typedef {{width: number, font: string, line: number}} Look the room a line of text has, its font, and its height
 * @typedef {{list: HTMLElement, body: HTMLTableSectionElement, cues: EditedCue[], maker: Maker, rows: Map<number, HTMLTableRowElement>,
 *   from: number, to: number, heights: Float64Array, tops: Float64Array | null, at: Place, look: Look | null,
 *   lines: WeakMap<EditedCue, number>, measured: WeakMap<EditedCue, number>, dragged: WeakMap<EditedCue, string>,
 *   byLines: Map<number, number>, gaps: HTMLTableRowElement[], size: ResizeObserver | null}} Drawn `from` and `to` are the first
 *   cue of the stretch around the screen and the one after its last, and `tops` where each row starts
 */

/** The longest list that is in the page whole, so a short subtitle is drawn as it always was. */
export const WHOLE = 60;

/** How high a row of one line and each further line are taken to be until a row is drawn, in pixels. */
const FIRST_ROW = 41;
const FIRST_LINE = 18;

/** How high the list is taken to be while it has no height, as in a dialog that is not shown yet. */
const FIRST_VIEW = 600;

/** The least and the most drawn above and below the screen, in pixels. */
const LEAST_OVER = 300;
const MOST_OVER = 900;

/** @type {WeakMap<HTMLElement, Drawn>} */
const lists = new WeakMap();

/**
 * Draws the list of cues into the body of its table, or brings a drawn one to a changed list. The cue
 * at the top of the screen stays there when cues above it come or go.
 *
 * @param {HTMLElement} list the element that scrolls
 * @param {HTMLTableSectionElement} body
 * @param {EditedCue[]} cues a cue that did not change is the same object as before
 * @param {Maker} maker
 * @param {Place | null} [place] where a list drawn for the first time is scrolled to
 * @returns {Place} where the list is scrolled, which changes as it scrolls
 */
export function drawCues(list, body, cues, maker, place = null) {
    let drawn = lists.get(list);
    if (!drawn || drawn.body !== body) {
        drawn?.size?.disconnect();
        drawn = {
            list, body, cues, maker, rows: new Map(), from: 0, to: 0, heights: new Float64Array(0), tops: null, at: {index: 0, within: 0}, look: null,
            lines: new WeakMap(), measured: new WeakMap(), dragged: new WeakMap(), byLines: new Map(), gaps: [], size: null,
        };
        if (!lists.has(list)) {
            list.addEventListener("scroll", () => {
                const now = lists.get(list);
                if (now) {
                    follow(now);
                }
            });
        }
        lists.set(list, drawn);
        drawn.size = watchSize(drawn);
        Object.assign(drawn.at, place ?? {});
    } else {
        Object.assign(drawn.at, isWhole(drawn) ? {} : placeIn(drawn, cues));
        for (const [index, row] of drawn.rows) {
            remember(drawn, drawn.cues[index], row);
        }
    }
    drawn.cues = cues;
    drawn.maker = maker;
    drawn.at.index = Math.max(0, Math.min(drawn.at.index, cues.length - 1));
    const rows = [...drawn.rows.values()];
    drawn.rows = new Map();
    takeHeights(drawn);
    render(drawn, (indexes) => maker.match(indexes, rows));
    return drawn.at;
}

/**
 * The row of a cue, which is drawn at its place when it is not in the page.
 *
 * @param {HTMLElement} list
 * @param {number} index
 * @returns {HTMLTableRowElement | null} null for a cue the list does not have
 */
export function reachRow(list, index) {
    const drawn = lists.get(list);
    if (!drawn || !drawn.cues[index]) {
        return null;
    }
    if (!drawn.rows.has(index)) {
        render(drawn, null, [index]);
    }
    return drawn.rows.get(index) ?? null;
}

/**
 * Draws the rows around where the list is scrolled now, for a caller that scrolled it and goes on with
 * the rows before the browser tells of the scroll, and after the focus moved to another row.
 *
 * @param {HTMLElement} list
 * @param {boolean} [always] whether the rows the Edit step keeps changed, so the rows on the screen are not enough
 */
export function settleRows(list, always = false) {
    const drawn = lists.get(list);
    if (drawn) {
        follow(drawn, always);
    }
}

/** @param {Drawn} drawn @returns {boolean} whether every row of the list is in the page */
function isWhole(drawn) {
    return drawn.cues.length <= WHOLE;
}

/**
 * Where the list stands among the changed cues: at the first cue from the top of the screen that the
 * change left as it is, as far below the top as it was. A cue that changed may have moved far away.
 *
 * @param {Drawn} drawn
 * @param {EditedCue[]} cues
 * @returns {Place}
 */
function placeIn(drawn, cues) {
    const {index, within} = drawn.at;
    if (cues.length === drawn.cues.length && cues[index] === drawn.cues[index]) {
        return {index, within};
    }
    const tops = topsOf(drawn);
    const places = new Map();
    for (let old = index; old < Math.min(drawn.to, drawn.cues.length); old++) {
        places.set(drawn.cues[old], old);
    }
    let first = Infinity;
    let place = {index, within};
    cues.forEach((cue, now) => {
        const old = places.get(cue);
        if (old !== undefined && old < first) {
            first = old;
            place = {index: now, within: within - (tops[old] - tops[index])};
        }
    });
    return place;
}

/**
 * Draws the rows around where the list is scrolled, once those in the page reach too little past the
 * screen.
 *
 * @param {Drawn} drawn
 * @param {boolean} [always]
 */
function follow(drawn, always = false) {
    const {list} = drawn;
    if (isWhole(drawn) || !list.isConnected || list.clientHeight === 0) {
        return;
    }
    const tops = topsOf(drawn);
    const top = list.scrollTop;
    const index = indexAt(tops, top);
    Object.assign(drawn.at, {index, within: top - tops[index]});
    const {view, over} = roomOf(list);
    const enough = tops[drawn.from] <= Math.max(0, top - over / 2) && tops[drawn.to] >= Math.min(tops[drawn.cues.length], top + view + over / 2);
    if (always || !enough) {
        render(drawn, null);
    }
}

/**
 * @param {HTMLElement} list
 * @returns {{view: number, over: number}} how much of the list shows below its head, and how much is drawn past each end of that
 */
function roomOf(list) {
    const head = list.querySelector("thead");
    const view = list.clientHeight > 0 ? list.clientHeight - (head instanceof HTMLElement ? head.offsetHeight : 0) : FIRST_VIEW;
    return {view, over: Math.max(LEAST_OVER, Math.min(MOST_OVER, view))};
}

/**
 * Puts the rows around the list's place in the page, and takes the others out. The rows are measured
 * once they are in the page, and where that moves the cue at the top of the screen, the list scrolls
 * along with it. A list drawn for the first time learns its look from its first rows, which changes the
 * height of every other one, so it is drawn once more.
 *
 * @param {Drawn} drawn
 * @param {((indexes: number[]) => HTMLTableRowElement[]) | null} match gives the rows of a changed list, or null where the list is the same
 * @param {number[]} [also] cues whose rows are drawn as well
 */
function render(drawn, match, also = []) {
    const {list, cues, maker, rows, at} = drawn;
    const whole = isWhole(drawn);
    const tops = topsOf(drawn);
    const {view, over} = roomOf(list);
    const top = cues.length === 0 ? 0 : tops[at.index] + at.within;
    drawn.from = whole ? 0 : indexAt(tops, Math.max(0, top - over));
    drawn.to = whole ? cues.length : Math.min(cues.length, indexAt(tops, top + view + over) + 1);
    const wanted = new Set();
    for (let index = drawn.from; index < drawn.to; index++) {
        wanted.add(index);
    }
    if (!whole) {
        const gliding = glidingTo(list);
        const named = [0, cues.length - 1, ...also, ...maker.keep(rows), ...(gliding ? [Number(gliding.dataset.editRow)] : [])];
        named.filter((index) => index >= 0 && index < cues.length).forEach((index) => wanted.add(index));
    }
    const indexes = [...wanted].sort((a, b) => a - b);
    const matched = match === null ? null : match(indexes);
    /** @type {Map<number, HTMLTableRowElement>} */
    const next = new Map();
    /** @type {Map<number, HTMLTableRowElement>} */
    const fresh = new Map();
    indexes.forEach((index, position) => {
        const row = matched?.[position] ?? rows.get(index) ?? maker.make(index);
        if (row !== rows.get(index)) {
            fresh.set(index, row);
            wear(drawn, cues[index], row);
        }
        next.set(index, row);
    });
    rows.forEach((row, index) => {
        if (!next.has(index)) {
            remember(drawn, cues[index], row);
        }
    });
    drawn.rows = next;
    place(drawn, indexes);
    maker.drawn(fresh);
    const learned = measure(drawn);
    if (whole) {
        return;
    }
    list.style.overflowAnchor = "none";
    if (learned) {
        render(drawn, null, also);
        return;
    }
    const wantedTop = topsOf(drawn)[at.index] + at.within;
    const before = list.scrollTop;
    if (Math.abs(wantedTop - before) > 0.5) {
        list.scrollTop = wantedTop;
        scrolledByPage(list, list.scrollTop - before);
    }
}

/**
 * Puts the rows in the page in their order, with a row of no cue for each stretch between them. The
 * rows that leave and those of no cue go first, and a row that is at its place stays there, because
 * moving a row takes the focus from it.
 *
 * @param {Drawn} drawn
 * @param {number[]} indexes the cues whose rows are drawn, in their order
 */
function place(drawn, indexes) {
    const {body, cues, rows, gaps} = drawn;
    /** @type {HTMLTableRowElement[]} */
    const order = [];
    let used = 0;
    let after = 0;
    for (const index of [...indexes, cues.length]) {
        if (index > after) {
            const gap = gaps[used] ?? gapRow();
            gaps[used++] = gap;
            gap.dataset.from = String(after);
            gap.dataset.to = String(index);
            order.push(gap);
        }
        const row = rows.get(index);
        if (row) {
            order.push(row);
        }
        after = index + 1;
    }
    gaps.length = used;
    const staying = new Set(rows.values());
    for (const row of [...body.rows]) {
        if (!staying.has(row)) {
            row.remove();
        }
    }
    let next = body.firstElementChild;
    for (const row of order) {
        if (row === next) {
            next = next.nextElementSibling;
        } else {
            body.insertBefore(row, next);
        }
    }
    sizeGaps(drawn);
}

/** @returns {HTMLTableRowElement} a row that stands for cues that are not in the page, which a screen reader passes over */
function gapRow() {
    const row = document.createElement("tr");
    row.className = "sm-edit-gap";
    row.setAttribute("aria-hidden", "true");
    row.insertCell().colSpan = 8;
    return row;
}

/** @param {Drawn} drawn */
function sizeGaps(drawn) {
    const tops = topsOf(drawn);
    for (const gap of drawn.gaps) {
        const height = `${(tops[Number(gap.dataset.to)] - tops[Number(gap.dataset.from)]).toFixed(2)}px`;
        if (gap.cells[0].style.height !== height) {
            gap.cells[0].style.height = height;
        }
    }
}

/**
 * Keeps what a row that leaves the page had from a person and its cue does not: the height they gave its
 * text box.
 *
 * @param {Drawn} drawn
 * @param {EditedCue} cue
 * @param {HTMLTableRowElement} row
 */
function remember(drawn, cue, row) {
    const height = row.querySelector("textarea")?.style.height ?? "";
    if (height === "") {
        drawn.dragged.delete(cue);
    } else {
        drawn.dragged.set(cue, height);
    }
}

/**
 * Gives a row that comes back the height its text box had.
 *
 * @param {Drawn} drawn
 * @param {EditedCue} cue
 * @param {HTMLTableRowElement} row
 */
function wear(drawn, cue, row) {
    const height = drawn.dragged.get(cue);
    const text = row.querySelector("textarea");
    if (height !== undefined && text && text.style.height === "") {
        text.style.height = height;
    }
}

/**
 * Where each row starts, with the list's whole height last.
 *
 * @param {Drawn} drawn
 * @returns {Float64Array}
 */
function topsOf(drawn) {
    if (drawn.tops === null) {
        const {heights} = drawn;
        const tops = new Float64Array(heights.length + 1);
        for (let index = 0; index < heights.length; index++) {
            tops[index + 1] = tops[index] + heights[index];
        }
        drawn.tops = tops;
    }
    return drawn.tops;
}

/**
 * @param {Float64Array} tops
 * @param {number} top
 * @returns {number} the cue whose row is at this height of the list
 */
function indexAt(tops, top) {
    let low = 0;
    let high = Math.max(0, tops.length - 2);
    while (low < high) {
        const middle = (low + high + 1) >> 1;
        if (tops[middle] <= top) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }
    return low;
}

/** @param {Drawn} drawn Works out the height of every row of the list again. */
function takeHeights(drawn) {
    const {cues, measured} = drawn;
    const heights = new Float64Array(cues.length);
    for (let index = 0; index < cues.length; index++) {
        heights[index] = measured.get(cues[index]) ?? heightOf(drawn, linesOf(drawn, cues[index]));
    }
    drawn.heights = heights;
    drawn.tops = null;
}

/**
 * The height of a row of this many lines, as one that was drawn had, or else that of the nearest one and
 * the lines between them.
 *
 * @param {Drawn} drawn
 * @param {number} lines
 * @returns {number}
 */
function heightOf(drawn, lines) {
    const known = drawn.byLines.get(lines);
    if (known !== undefined) {
        return known;
    }
    let near = 0;
    for (const other of drawn.byLines.keys()) {
        // A row of one line is as high as its time boxes, so a row of more lines tells more.
        if (near === 0 || (near === 1 && lines > 1) || (other > 1 && Math.abs(other - lines) < Math.abs(near - lines))) {
            near = other;
        }
    }
    const line = drawn.look?.line ?? FIRST_LINE;
    return near === 0 ? FIRST_ROW + (lines - 1) * line : Math.max(1, Number(drawn.byLines.get(near)) + (lines - near) * line);
}

/**
 * Takes the heights the rows in the page have now.
 *
 * @param {Drawn} drawn
 * @returns {boolean} whether the rows told how every other row looks, so the heights of all were worked out again
 */
function measure(drawn) {
    const {cues, rows, heights, byLines} = drawn;
    if (isWhole(drawn)) {
        return false;
    }
    const look = lookOf(rows);
    let learned = look !== null && (drawn.look === null || look.width !== drawn.look.width || look.font !== drawn.look.font || look.line !== drawn.look.line);
    if (learned) {
        drawn.look = look;
        drawn.lines = new WeakMap();
        drawn.measured = new WeakMap();
        byLines.clear();
    }
    rows.forEach((row, index) => {
        const {height} = row.getBoundingClientRect();
        if (height === 0) {
            return;
        }
        const text = row.querySelector("textarea");
        const lines = linesOf(drawn, cues[index]);
        if (!byLines.has(lines) && text?.style.height === "" && text.value === cues[index].text) {
            byLines.set(lines, height);
            learned = true;
        }
        drawn.measured.set(cues[index], height);
        if (Math.abs(height - heights[index]) > 0.01) {
            heights[index] = height;
            drawn.tops = null;
        }
    });
    if (learned) {
        takeHeights(drawn);
    }
    sizeGaps(drawn);
    return learned;
}

/**
 * The room a line of text has in the rows, and its font, which tell how many lines a cue's text takes.
 *
 * @param {Map<number, HTMLTableRowElement>} rows
 * @returns {Look | null} null while the rows have no size
 */
function lookOf(rows) {
    const text = rows.values().next().value?.querySelector("textarea");
    if (!text || text.clientWidth === 0) {
        return null;
    }
    const css = getComputedStyle(text);
    const line = parseFloat(css.lineHeight);
    return {
        width: text.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight),
        font: `${css.fontStyle} ${css.fontWeight} ${css.fontSize} ${css.fontFamily}`,
        line: Number.isFinite(line) ? line : parseFloat(css.fontSize) * 1.2,
    };
}

/**
 * How many lines a cue's text takes in its box: its own, and those each of them wraps to.
 *
 * @param {Drawn} drawn
 * @param {EditedCue} cue
 * @returns {number}
 */
function linesOf(drawn, cue) {
    const known = drawn.lines.get(cue);
    if (known !== undefined) {
        return known;
    }
    const look = drawn.look;
    const lines = cue.text.split("\n").reduce((sum, line) => sum + (look === null ? 1 : wrappedLines(line, look.width, widthsOf(look.font))), 0);
    drawn.lines.set(cue, lines);
    return lines;
}

/** @type {Map<string, (letter: string) => number>} how wide each letter of a font is */
const fonts = new Map();

/**
 * @param {string} font
 * @returns {(letter: string) => number}
 */
function widthsOf(font) {
    const known = fonts.get(font);
    if (known) {
        return known;
    }
    const pen = document.createElement("canvas").getContext("2d");
    /** @type {Map<string, number>} */
    const widths = new Map();
    const measureLetter = (/** @type {string} */ letter) => {
        let width = widths.get(letter);
        if (width === undefined) {
            if (pen) {
                pen.font = font;
            }
            width = pen?.measureText(letter).width ?? 0;
            widths.set(letter, width);
        }
        return width;
    };
    fonts.set(font, measureLetter);
    return measureLetter;
}

/**
 * How many lines a line of text wraps to: a word that no longer fits goes to the next one, as does the
 * rest of a word longer than a whole line.
 *
 * @param {string} text
 * @param {number} room
 * @param {(letter: string) => number} widthOf
 * @returns {number}
 */
export function wrappedLines(text, room, widthOf) {
    let lines = 1;
    let across = 0;
    let word = 0;
    for (const letter of text) {
        const width = widthOf(letter);
        if (letter === " ") {
            // A space at the end of a line takes no room on the next one.
            across += width;
            word = 0;
            continue;
        }
        if (across + width > room && across > 0) {
            lines++;
            across = word + width > room ? 0 : word;
            word = across;
        }
        across += width;
        word += width;
        if (letter === "-" || letter > "\u2E7F") {
            word = 0;
        }
    }
    return lines;
}

/**
 * Keeps the heights true while a person types a line, makes a text box taller, or makes the window
 * narrower. The rows below one that grew move down by themselves, and a list whose width changed is
 * drawn again at the cue it stood at. That waits for the next frame, because a size changed while the
 * browser tells of sizes is one it tells of again, which it reports as an error.
 *
 * @param {Drawn} drawn
 * @returns {ResizeObserver | null}
 */
function watchSize(drawn) {
    if (typeof ResizeObserver === "undefined") {
        return null;
    }
    let waiting = 0;
    const observer = new ResizeObserver(() => {
        cancelAnimationFrame(waiting);
        waiting = requestAnimationFrame(() => {
            if (lists.get(drawn.list) !== drawn || !drawn.list.isConnected) {
                observer.disconnect();
            } else if (!isWhole(drawn) && drawn.list.clientHeight > 0) {
                if (measure(drawn)) {
                    render(drawn, null);
                } else {
                    follow(drawn);
                }
            }
        });
    });
    observer.observe(drawn.body);
    observer.observe(drawn.list);
    return observer;
}
