/**
 * Which rows of a long list of Edit Subtitles are in the page: those on the screen, about a screen of
 * them above and below it, and the few the caller names, such as the row a person is in. The time the
 * browser takes to lay a list out grows with its rows, so a list of 30,000 cues takes no longer to
 * scroll, to type in, or to change than one of 300.
 *
 * An element that holds nothing stands for each stretch of rows that are not in the page, as high as
 * they would be, so the scroll bar is that of the whole list. One empty row for each cue would do as
 * well, but the browser lays those out too, and 30,000 of them take 26 to 42 milliseconds for each
 * letter a person types, measured in Chrome and Firefox.
 *
 * The height of a row that was never drawn is worked out from its text: the width of each letter tells
 * how many lines the text wraps to, and the rows drawn so far tell how high a row of that many lines is.
 * Where a drawn row turns out higher or lower, the list is scrolled by the difference, so the rows on
 * the screen stay where they are.
 *
 * A list of up to `whole` rows, which each list chooses, is in the page whole. {@link drawCues} knows
 * nothing of what a row shows: the caller makes the rows and marks them, as the Edit step does from its
 * cues. {@link rowsOf} and {@link paintListRows} are such a caller for every list the server writes, as the
 * comparisons of the other steps: a short one arrives as rows, and a long one as text that becomes
 * elements for the rows near the screen alone.
 */

/**
 * What `app/subtitle-step-cue-list` says of a list that glides to a row and takes of one the page moves. Only
 * the Edit step's list glides, so that module names itself here when the step loads it, and the Media page,
 * which draws the other lists, does not fetch it.
 */
const glides = {
    /** @type {(list: HTMLElement) => HTMLElement | null} */
    glidingTo: () => null,
    /** @type {(list: HTMLElement, by: number) => void} */
    scrolledByPage: () => {},
};

/** @param {typeof glides} known */
export function tellGlides(known) {
    Object.assign(glides, known);
}

/**
 * @typedef {object} Item what a row shows, such as a cue, which is the same object as long as it does not change
 * @typedef {{index: number, within: number}} Place the row at the top of the list, and how far past its top the list is scrolled, in pixels
 * @typedef {{width: number, letter: number, wrap: (line: string) => number}} Room the room a line of text
 *   has, how wide a letter is on average, and how many lines a line of text wraps to
 * @typedef {{
 *   whole: number,
 *   make: (index: number) => HTMLElement,
 *   gap: () => HTMLElement,
 *   text: (row: HTMLElement) => HTMLElement | null,
 *   lines: (item: any, room: Room | null) => number,
 *   keep: (rows: Map<number, HTMLElement>) => number[],
 *   drawn: (rows: Map<number, HTMLElement>) => void,
 *   match?: (indexes: number[], rows: HTMLElement[]) => HTMLElement[],
 *   sort?: (item: any) => string,
 *   asIs?: (item: any, row: HTMLElement) => boolean,
 *   left?: (item: any) => void,
 * }} Maker the longest list that is in the page whole, how the caller makes a row and an element that
 *   stands for rows, where a row's text wraps and to how many lines, which rows stay in the page
 *   wherever the list is scrolled, and how rows just drawn are marked. `match` finds the rows of a
 *   changed list among those in the page, which are those of the same items when it is left out. `sort`
 *   sets apart rows that differ in height for the same number of lines, and `asIs` says whether a row in
 *   the page is as high as its item alone makes it, and `left` hears of an item whose row left the page
 * @typedef {{width: number, font: string, line: number}} Look the room a line of text has, its font, and its height
 * @typedef {{list: HTMLElement, body: HTMLElement, cues: Item[], maker: Maker, rows: Map<number, HTMLElement>,
 *   from: number, to: number, heights: Float64Array, share: number, tops: Float64Array | null, at: Place, look: Look | null,
 *   lines: WeakMap<Item, number>, measured: WeakMap<Item, number>, dragged: WeakMap<Item, string>,
 *   byLines: Map<string, Map<number, number>>, gaps: HTMLElement[], size: ResizeObserver | null, set: number, scrolling: boolean, pushed: number}} Drawn `from` and `to` are the
 *   first row of the stretch around the screen and the one after its last, `tops` where each row starts, and
 *   `share` the part of its height a row that is not in the page takes, which is less than 1 in a list
 *   higher than a browser can show, `set` where the page last scrolled the list to, `scrolling` whether a
 *   person scrolls it now, and `pushed` how far the rows measured during that scroll have moved the list
 */

/** The longest list of the Edit step that is in the page whole, so a short subtitle is drawn as it always was. */
export const WHOLE = 60;

/** How high a row of one line and each further line are taken to be until a row is drawn, in pixels. */
const FIRST_ROW = 41;
const FIRST_LINE = 18;

/** How high the list is taken to be while it has no height, as in a dialog that is not shown yet. */
const FIRST_VIEW = 600;

/** The least and the most drawn above and below the screen, in pixels. */
const LEAST_OVER = 300;
const MOST_OVER = 900;

/**
 * The highest a list becomes, in pixels. Firefox shows no element higher than about 17.9 million and
 * Chrome none higher than 33.5 million, and the rows past that could not be scrolled to.
 */
const HIGHEST = 15_000_000;

/**
 * How often a list is drawn again at once because its rows turned out otherwise than worked out. Each
 * time the rows tell more of the others, and a list whose width changes with every redraw would never end.
 */
const REDRAWS = 4;

/** How long after its last step a scroll has ended. A browser says that a scroll ended for each place a script sets too. */
const SCROLL_RESTS_MS = 120;

/** @type {WeakMap<HTMLElement, Drawn>} */
const lists = new WeakMap();

/** @type {WeakMap<HTMLElement, Item>} what each row in the page shows */
const shows = new WeakMap();

/**
 * Draws the rows of a list into its body, or brings a drawn one to a changed list. The row at the top
 * of the screen stays there when rows above it come or go.
 *
 * @param {HTMLElement} list the element that scrolls
 * @param {HTMLElement} body the element that holds the rows and nothing else
 * @param {Item[]} cues
 * @param {Maker} maker
 * @param {Place | {scrolled: number} | null} [place] where a list drawn for the first time is scrolled to, or null for its start
 * @returns {Place} where the list is scrolled, which changes as it scrolls
 */
export function drawCues(list, body, cues, maker, place = null) {
    let drawn = lists.get(list);
    let wasLong = false;
    const opensAtRow = (!drawn || drawn.body !== body) && place !== null && "index" in place;
    if (!drawn || drawn.body !== body) {
        drawn?.size?.disconnect();
        drawn = {
            list, body, cues, maker, rows: new Map(), from: 0, to: 0, heights: new Float64Array(0), share: 1, tops: null, at: {index: 0, within: 0}, look: null,
            lines: new WeakMap(), measured: new WeakMap(), dragged: new WeakMap(), byLines: new Map(), gaps: [], size: null, set: -1, scrolling: false, pushed: 0,
        };
        if (!lists.has(list)) {
            let rests = 0;
            list.addEventListener("scroll", () => {
                const now = lists.get(list);
                if (now) {
                    now.scrolling ||= Math.abs(list.scrollTop - now.set) > 1;
                    follow(now);
                }
                clearTimeout(rests);
                rests = window.setTimeout(() => rest(list), SCROLL_RESTS_MS);
            });
        }
        lists.set(list, drawn);
        drawn.size = watchSize(drawn);
        Object.assign(drawn.at, place && "index" in place ? place : {index: 0, within: (place?.scrolled ?? 0) - leadOf(drawn)});
    } else {
        wasLong = !isWhole(drawn);
        drawn.maker = maker;
        if (!wasLong) {
            measure(drawn);
            Object.assign(drawn.at, placeOnScreen(drawn));
        }
        Object.assign(drawn.at, placeIn(drawn, cues));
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
    if (!opensAtRow && drawn.at.within > drawn.heights[drawn.at.index]) {
        // A place given as pixels from the start is that of the row there. A list that opens at a row may
        // have taken that row for lower than it is, and stays at it.
        const top = topsOf(drawn)[drawn.at.index] + drawn.at.within;
        drawn.at.index = indexAt(topsOf(drawn), top);
        drawn.at.within = top - topsOf(drawn)[drawn.at.index];
    }
    const same = new Map(rows.map((row) => [shows.get(row), row]));
    render(drawn, (indexes) => maker.match?.(indexes, rows) ?? indexes.map((index) => same.get(cues[index]) ?? maker.make(index)));
    if (maker.left) {
        const staying = new Set([...drawn.rows.values()].map((row) => shows.get(row)));
        same.forEach((_row, item) => item && !staying.has(item) && maker.left?.(item));
    }
    if (wasLong && isWhole(drawn)) {
        // A list that is in the page whole is the browser's to scroll, from where this one stood.
        const {at} = drawn;
        const before = list.scrollTop;
        list.scrollTop += at.within - placeOnScreen(drawn, at.index).within;
        glides.scrolledByPage(list, list.scrollTop - before);
    }
    return drawn.at;
}

/**
 * Ends a scroll at the top that stopped within the first row. The Home key scrolls over several frames, and
 * the browser moves the end of that scroll along with what the rows measured on the way push the list by.
 *
 * @param {HTMLElement} list
 */
function rest(list) {
    const drawn = lists.get(list);
    if (!drawn) {
        return;
    }
    if (!isWhole(drawn) && list.scrollTop > 0 && list.scrollTop <= Math.min(drawn.pushed + 1, drawn.heights[0])) {
        list.scrollTop = 0;
    }
    drawn.scrolling = false;
    drawn.pushed = 0;
}

/**
 * A row of the list, which is drawn at its place when it is not in the page.
 *
 * @param {HTMLElement} list
 * @param {number} index
 * @returns {HTMLElement | null} null for a row the list does not have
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
 * @param {boolean} [always] whether the rows the caller keeps changed, so the rows on the screen are not enough
 */
export function settleRows(list, always = false) {
    const drawn = lists.get(list);
    if (drawn) {
        follow(drawn, always);
    }
}

/** @param {Drawn} drawn @returns {boolean} whether every row of the list is in the page */
function isWhole(drawn) {
    return drawn.cues.length <= drawn.maker.whole;
}

/**
 * How much of the top of the list is covered by what stays there while the rows scroll, which is marked
 * `data-list-head`.
 *
 * @param {HTMLElement} list
 * @returns {number} in pixels
 */
function coveredOf(list) {
    return [...list.querySelectorAll("[data-list-head]")].reduce((sum, head) => sum + head.getBoundingClientRect().height, 0);
}

/**
 * How far the list is scrolled when its first row is at the top of what it shows, which is past 0 where
 * something stands above the rows and scrolls away with them, as what Sync to Audio found does.
 *
 * @param {Drawn} drawn
 * @returns {number} in pixels
 */
function leadOf({list, body}) {
    if (list.clientHeight === 0) {
        return 0;
    }
    const lead = body.getBoundingClientRect().top - list.getBoundingClientRect().top - list.clientTop + list.scrollTop - coveredOf(list);
    return Math.abs(lead) < 1 ? 0 : lead;
}

/**
 * Where a list that is in the page whole is scrolled, read from its rows.
 *
 * @param {Drawn} drawn
 * @param {number} [from] the first cue to look at, or the one to tell the place of
 * @returns {Place}
 */
function placeOnScreen({list, rows, cues}, from) {
    const edge = list.getBoundingClientRect().top + list.clientTop + coveredOf(list);
    for (let index = from ?? 0; index < cues.length; index++) {
        const box = rows.get(index)?.getBoundingClientRect();
        if (box && (from !== undefined || box.bottom > edge + 0.5)) {
            return {index, within: edge - box.top};
        }
    }
    return {index: 0, within: 0};
}

/**
 * Where the list stands among the rows of a changed list: at the first row from the top of the screen that
 * the change left as it is, as far below the top as it was. A cue that changed may have moved far away.
 *
 * @param {Drawn} drawn
 * @param {Item[]} cues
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
    const top = list.scrollTop - leadOf(drawn);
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
    const view = list.clientHeight > 0 ? list.clientHeight - coveredOf(list) : FIRST_VIEW;
    return {view, over: Math.max(LEAST_OVER, Math.min(MOST_OVER, view))};
}

/**
 * Puts the rows around the list's place in the page, and takes the others out. The rows are measured
 * once they are in the page, and where that moves the row at the top of the screen, the list scrolls
 * along with it. A list drawn for the first time learns its look from its first rows, which changes the
 * height of every other one, so it is drawn once more.
 *
 * @param {Drawn} drawn
 * @param {((indexes: number[]) => HTMLElement[]) | null} match gives the rows of a changed list, or null where the list is the same
 * @param {number[]} [also] rows that are drawn as well
 */
function render(drawn, match, also = []) {
    const {list, at} = drawn;
    const whole = isWhole(drawn);
    drawStretch(drawn, match, also);
    list.style.overflowAnchor = whole ? "" : "none";
    if (whole) {
        return;
    }
    for (let left = REDRAWS; measure(drawn) && left > 0; left--) {
        drawStretch(drawn, null, also);
    }
    const wantedTop = topsOf(drawn)[at.index] + at.within + leadOf(drawn);
    const before = list.scrollTop;
    if (Math.abs(wantedTop - before) > 0.5) {
        list.scrollTop = wantedTop;
        drawn.set = list.scrollTop;
        drawn.pushed += drawn.scrolling ? list.scrollTop - before : 0;
        glides.scrolledByPage(list, list.scrollTop - before);
    }
}

/**
 * Puts the rows around the list's place in the page as far as their heights are known now.
 *
 * @param {Drawn} drawn
 * @param {((indexes: number[]) => HTMLElement[]) | null} match
 * @param {number[]} also
 */
function drawStretch(drawn, match, also) {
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
        const gliding = glides.glidingTo(list);
        const named = [0, cues.length - 1, ...also, ...maker.keep(rows), ...(gliding ? [Number(gliding.dataset.editRow)] : [])];
        named.filter((index) => index >= 0 && index < cues.length).forEach((index) => wanted.add(index));
    }
    const indexes = [...wanted].sort((a, b) => a - b);
    const matched = match === null ? null : match(indexes);
    /** @type {Map<number, HTMLElement>} */
    const next = new Map();
    /** @type {Map<number, HTMLElement>} */
    const fresh = new Map();
    indexes.forEach((index, position) => {
        const row = matched?.[position] ?? rows.get(index) ?? maker.make(index);
        shows.set(row, cues[index]);
        if (row !== rows.get(index)) {
            fresh.set(index, row);
            wear(drawn, cues[index], row);
        }
        next.set(index, row);
    });
    rows.forEach((row, index) => {
        if (!next.has(index)) {
            remember(drawn, cues[index], row);
            maker.left?.(cues[index]);
            if (drawn.share < 1) {
                drawn.heights[index] = heightAlone(drawn, cues[index]) * drawn.share;
                drawn.tops = null;
            }
        }
    });
    drawn.rows = next;
    place(drawn, indexes);
    maker.drawn(fresh);
}

/**
 * Puts the rows in the page in their order, with an empty element for each stretch between them. The
 * rows that leave and the empty ones go first, and a row that is at its place stays there, because
 * moving a row takes the focus from it.
 *
 * @param {Drawn} drawn
 * @param {number[]} indexes the rows that are drawn, in their order
 */
function place(drawn, indexes) {
    const {body, cues, rows, gaps, maker} = drawn;
    /** @type {HTMLElement[]} */
    const order = [];
    let used = 0;
    let after = 0;
    for (const index of [...indexes, cues.length]) {
        if (index > after) {
            const gap = gaps[used] ?? emptyRow(maker);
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
    for (const row of /** @type {HTMLElement[]} */ ([...body.children])) {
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

/**
 * @param {Maker} maker
 * @returns {HTMLElement} an element that stands for rows that are not in the page, which a screen reader passes over
 */
function emptyRow(maker) {
    const row = maker.gap();
    row.setAttribute("aria-hidden", "true");
    return row;
}

/**
 * The gap of a table, which has no line and no padding of its own.
 *
 * @param {number} columns
 * @returns {HTMLTableRowElement}
 */
export function tableGap(columns) {
    const row = document.createElement("tr");
    row.className = "data-table__gap";
    row.insertCell().colSpan = columns;
    return row;
}

/** @param {Drawn} drawn */
function sizeGaps(drawn) {
    const tops = topsOf(drawn);
    for (const gap of drawn.gaps) {
        const height = `${(tops[Number(gap.dataset.to)] - tops[Number(gap.dataset.from)]).toFixed(2)}px`;
        const box = gap instanceof HTMLTableRowElement ? gap.cells[0] : gap;
        if (box.style.height !== height) {
            box.style.height = height;
        }
    }
}

/**
 * Keeps what a row that leaves the page had from a person and its item does not: the height they gave its
 * text box.
 *
 * @param {Drawn} drawn
 * @param {Item} cue
 * @param {HTMLElement} row
 */
function remember(drawn, cue, row) {
    const height = drawn.maker.text(row)?.style.height ?? "";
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
 * @param {Item} cue
 * @param {HTMLElement} row
 */
function wear(drawn, cue, row) {
    const height = drawn.dragged.get(cue);
    const text = drawn.maker.text(row);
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
 * @returns {number} the row that is at this height of the list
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
    const {cues, rows} = drawn;
    const heights = new Float64Array(cues.length);
    let whole = 0;
    for (let index = 0; index < cues.length; index++) {
        heights[index] = heightAlone(drawn, cues[index]);
        whole += heights[index];
    }
    drawn.share = Math.min(1, HIGHEST / Math.max(1, whole));
    if (drawn.share < 1) {
        for (let index = 0; index < cues.length; index++) {
            heights[index] *= rows.has(index) ? 1 : drawn.share;
        }
    }
    drawn.heights = heights;
    drawn.tops = null;
}

/**
 * The height of a row of the list, as it was measured or else as its lines tell.
 *
 * @param {Drawn} drawn
 * @param {Item} item
 * @returns {number}
 */
function heightAlone(drawn, item) {
    return drawn.measured.get(item) ?? heightOf(drawn, drawn.maker.sort?.(item) ?? "", linesOf(drawn, item));
}

/**
 * The height of a row of this many lines, as one that was drawn had, or else that of the nearest one and
 * the lines between them.
 *
 * @param {Drawn} drawn
 * @param {string} sort
 * @param {number} lines
 * @returns {number}
 */
function heightOf(drawn, sort, lines) {
    const byLines = drawn.byLines.get(sort) ?? drawn.byLines.values().next().value ?? new Map();
    const known = byLines.get(lines);
    if (known !== undefined) {
        return known;
    }
    let near = 0;
    for (const other of byLines.keys()) {
        // A row of one line is as high as its time boxes, so a row of more lines tells more.
        if (near === 0 || (near === 1 && lines > 1) || (other > 1 && Math.abs(other - lines) < Math.abs(near - lines))) {
            near = other;
        }
    }
    const line = drawn.look?.line ?? FIRST_LINE;
    return near === 0 ? FIRST_ROW + (lines - 1) * line : Math.max(1, Number(byLines.get(near)) + (lines - near) * line);
}

/**
 * Takes the heights the rows in the page have now. Rows of one sort and as many lines are taken to be as
 * high as those first drawn are on average, because the lines of a comparison are worked out from how many
 * letters they have.
 *
 * @param {Drawn} drawn
 * @returns {boolean} whether the rows told how every other row looks, so the heights of all were worked out again
 */
function measure(drawn) {
    const {cues, rows, heights, byLines, maker} = drawn;
    const look = lookOf(drawn);
    let learned = look !== null && (drawn.look === null || look.width !== drawn.look.width || look.font !== drawn.look.font || look.line !== drawn.look.line);
    if (learned) {
        drawn.look = look;
        drawn.lines = new WeakMap();
        drawn.measured = new WeakMap();
        byLines.clear();
    }
    /** @type {Map<string, Map<number, number[]>>} */
    const news = new Map();
    rows.forEach((row, index) => {
        const {height} = row.getBoundingClientRect();
        if (height === 0) {
            return;
        }
        const sort = maker.sort?.(cues[index]) ?? "";
        const lines = linesOf(drawn, cues[index]);
        if (!byLines.get(sort)?.has(lines) && (maker.asIs?.(cues[index], row) ?? true)) {
            const found = news.get(sort) ?? new Map();
            news.set(sort, found.set(lines, [...found.get(lines) ?? [], height]));
        }
        drawn.measured.set(cues[index], height);
        if (Math.abs(height - heights[index]) > 0.01) {
            heights[index] = height;
            drawn.tops = null;
        }
    });
    news.forEach((found, sort) => {
        const known = byLines.get(sort) ?? new Map();
        byLines.set(sort, known);
        found.forEach((high, lines) => known.set(lines, high.reduce((sum, height) => sum + height, 0) / high.length));
    });
    learned ||= news.size > 0;
    if (learned) {
        takeHeights(drawn);
    }
    sizeGaps(drawn);
    return learned;
}

/**
 * The room a line of text has in the rows, and its font, which tell how many lines a text takes.
 *
 * @param {Drawn} drawn
 * @returns {Look | null} null while the rows have no size
 */
function lookOf({rows, maker}) {
    /** @type {HTMLElement | null} */
    let text = null;
    for (const row of rows.values()) {
        text = maker.text(row);
        if (text !== null && text.clientWidth > 0) {
            break;
        }
    }
    if (text === null || text.clientWidth === 0) {
        return null;
    }
    const css = getComputedStyle(text);
    const font = `${css.fontStyle} ${css.fontWeight} ${css.fontSize} ${css.fontFamily}`;
    const line = parseFloat(css.lineHeight);
    return {
        width: text.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight),
        font,
        // A text box has the font's own line height, which no style names.
        line: Number.isFinite(line) ? line : lineOf(font) ?? parseFloat(css.fontSize) * 1.2,
    };
}

/**
 * How many lines a row's text takes: its own, and those each of them wraps to.
 *
 * @param {Drawn} drawn
 * @param {Item} cue
 * @returns {number}
 */
function linesOf(drawn, cue) {
    const known = drawn.lines.get(cue);
    if (known !== undefined) {
        return known;
    }
    const lines = drawn.maker.lines(cue, drawn.look === null ? null : roomIn(drawn.look));
    drawn.lines.set(cue, lines);
    return lines;
}

/** @type {WeakMap<Look, Room>} */
const rooms = new WeakMap();

/**
 * @param {Look} look
 * @returns {Room}
 */
function roomIn(look) {
    const known = rooms.get(look);
    if (known) {
        return known;
    }
    const widthOf = widthsOf(look.font);
    const common = "eeeeeeaaaaoooottttnniisshhrrdlu     ";
    const room = {
        width: look.width,
        letter: [...common].reduce((sum, letter) => sum + widthOf(letter), 0) / common.length,
        wrap: (/** @type {string} */ line) => wrappedLines(line, look.width, widthOf),
    };
    rooms.set(look, room);
    return room;
}

/** @type {Map<string, (letter: string) => number>} how wide each letter of a font is */
const fonts = new Map();

/** @returns {CanvasRenderingContext2D | null} what measures text, or null where there is none */
function penFor(/** @type {string} */ font) {
    const pen = document.createElement("canvas").getContext("2d");
    if (pen) {
        pen.font = font;
    }
    return pen;
}

/**
 * @param {string} font
 * @returns {number | null} the height of a line the font itself asks for, or null where the browser does not tell
 */
function lineOf(font) {
    const box = penFor(font)?.measureText("x");
    const height = box ? box.fontBoundingBoxAscent + box.fontBoundingBoxDescent : NaN;
    return Number.isFinite(height) && height > 0 ? height : null;
}

/**
 * @param {string} font
 * @returns {(letter: string) => number}
 */
function widthsOf(font) {
    const known = fonts.get(font);
    if (known) {
        return known;
    }
    const pen = penFor(font);
    /** @type {Map<string, number>} */
    const widths = new Map();
    const measureLetter = (/** @type {string} */ letter) => {
        let width = widths.get(letter);
        if (width === undefined) {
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

/** The element that scrolls a list the server writes. */
const SCROLLER = "[data-list-scroll]";

/** What ends each row of a long list the server writes, which a row's own text holds only escaped, as `LongList::END` in PHP. */
const ROW_END = "</row>";

/** A tag the rows repeat, written as its number, which escaped text holds nowhere, as `LongList::TAG` in PHP. */
const TAG = "&~";

/** What a row says of itself is in the attributes of its first tag, where `>` and `"` are escaped. */
const DATA = / data-([\w-]+)="([^"]*)"/g;

/** A row of a list the server writes, whether or not it is in the page. */
export class ListRow {
    /** @type {Record<string, string | undefined> | null} */
    #data = null;
    /** @type {Set<string>} */
    #marks = new Set();
    #hidden = false;

    /**
     * @param {HTMLElement | null} node the row in the page, if it is there
     * @param {string} html the row as the server wrote it, or empty for a row of a list that is in the page whole
     * @param {string[]} tags the tags the rows of the list repeat, in the order of their numbers
     */
    constructor(node, html = "", tags = []) {
        /** @type {HTMLElement | null} */
        this.node = node;
        this.html = html;
        this.tags = tags;
        /** @type {((node: HTMLElement) => void) | null} writes what only the page knows into the row, each time it is drawn */
        this.paint = null;
    }

    /** @returns {Record<string, string | undefined>} the row's `data-` attributes, as `dataset` names them */
    get data() {
        if (this.html === "") {
            return this.node?.dataset ?? {};
        }
        if (this.#data === null) {
            this.#data = {};
            const tag = this.html.slice(0, this.html.indexOf(">"));
            for (const [, name, value] of tag.matchAll(DATA)) {
                this.#data[name.replace(/-(\w)/g, (_, letter) => letter.toUpperCase())] = value;
            }
        }
        return this.#data;
    }

    get hidden() {
        return this.html === "" ? this.node?.hidden === true : this.#hidden;
    }

    set hidden(on) {
        this.#hidden = on;
        if (this.node && this.html === "") {
            this.node.hidden = on;
        }
    }

    /**
     * Gives the row a class, or takes it away, also when it is drawn later.
     *
     * @param {string} name
     * @param {boolean} on
     */
    mark(name, on) {
        if (on) {
            this.#marks.add(name);
        } else {
            this.#marks.delete(name);
        }
        this.node?.classList.toggle(name, on);
    }

    /** @param {string} name @returns {boolean} whether the row has a class the server or the page gave it */
    is(name) {
        return this.node ? this.node.classList.contains(name)
            : this.#marks.has(name) || (/ class="([^"]*)"/.exec(this.html.slice(0, this.html.indexOf(">")))?.[1] ?? "").split(" ").includes(name);
    }

    /**
     * Has the row written by `paint` each time it is drawn, and now if it is in the page.
     *
     * @param {(node: HTMLElement) => void} paint
     */
    paintWith(paint) {
        this.paint = paint;
        if (this.node) {
            paint(this.node);
        }
    }

    /** @returns {HTMLElement} the row as the server drew it, or a copy of it that is in no page */
    element() {
        return this.node ?? this.#build();
    }

    /** @returns {HTMLElement} the row to put in the page */
    draw() {
        this.node ??= this.#build();
        this.node.hidden = false;
        return this.node;
    }

    #build() {
        const template = document.createElement("template");
        template.innerHTML = this.html.replace(/&~(\w+);/g, (_, number) => this.tags[parseInt(number, 36)]);
        const node = /** @type {HTMLElement} */ (template.content.firstElementChild);
        this.#marks.forEach((name) => node.classList.add(name));
        this.paint?.(node);
        return node;
    }
}

/**
 * @typedef {{rows: ListRow[], body: HTMLElement, text: string, whole: number, wide: ListRow[], shown: ListRow[]}} Written
 *   the rows of a long list the server wrote as text, the element they are drawn into, where their text
 *   is, up to how many rows are in the page whole, the rows with the longest value of each column, and the
 *   rows drawn last
 */

/** @type {WeakMap<HTMLElement, Written | null>} */
const written = new WeakMap();

/** @type {WeakMap<HTMLElement, {row: number, within: number} | {scrolled: number}>} where a list not drawn yet opens */
const starts = new WeakMap();

/** @type {WeakSet<HTMLElement>} */
const heard = new WeakSet();

/**
 * @param {HTMLElement} host
 * @returns {Written | null} null for a list whose rows are in the page, as a short one's are
 */
function writtenIn(host) {
    const known = written.get(host);
    if (known !== undefined) {
        return known;
    }
    const script = host.querySelector("script[data-long-list]");
    const body = host.querySelector("[data-long-body]");
    if (!(script instanceof HTMLScriptElement) || !(body instanceof HTMLElement)) {
        return null;
    }
    /** @type {string[]} */
    const tags = [];
    /** @type {ListRow[]} */
    const rows = [];
    for (const html of String(script.textContent).split(ROW_END).slice(0, -1)) {
        if (html.startsWith(TAG)) {
            tags.push(...html.slice(TAG.length).split(TAG));
        } else {
            rows.push(new ListRow(null, html.trimStart(), tags));
        }
    }
    script.remove();
    const list = {
        rows, body, text: String(script.dataset.text), whole: Number(script.dataset.longList), shown: [],
        wide: String(script.dataset.wide ?? "").split(" ").filter((index) => index !== "").map((index) => rows[Number(index)]),
    };
    written.set(host, list);
    return list;
}

/**
 * The rows of a list the server wrote, in their order, whether or not they are in the page.
 *
 * @param {HTMLElement} host the element that holds the list, such as its table
 * @param {string} selector the rows of a list that is in the page whole
 * @returns {ListRow[]}
 */
export function rowsOf(host, selector) {
    return writtenIn(host)?.rows ?? Array.from(host.querySelectorAll(selector), (node) => new ListRow(/** @type {HTMLElement} */ (node)));
}

/**
 * Whether only the rows near the screen of a list are in the page.
 *
 * @param {HTMLElement} host
 * @returns {boolean}
 */
export function isLongList(host) {
    return writtenIn(host) !== null;
}

/**
 * Draws the rows of a long list that are not hidden, in the order given, where a person left it or at its
 * start. A list that is in the page whole has its rows drawn already.
 *
 * @param {HTMLElement} host
 * @param {ListRow[]} [order] every row of the list, when it is not the server's order
 */
export function paintListRows(host, order) {
    const list = writtenIn(host);
    const scroller = host.closest(SCROLLER);
    if (list === null || !(scroller instanceof HTMLElement)) {
        return;
    }
    const rows = (order ?? list.rows).filter((row) => !row.hidden);
    const places = new Map(rows.map((row, index) => [row, index]));
    const table = host.querySelector(":scope > [data-long-body]") instanceof HTMLTableSectionElement;
    const count = rows.length;
    const number = (/** @type {HTMLElement} */ node, /** @type {number} */ index) => {
        if (table) {
            node.setAttribute("aria-rowindex", String(index + 2));
        } else {
            node.setAttribute("role", "listitem");
            node.setAttribute("aria-setsize", String(count));
            node.setAttribute("aria-posinset", String(index + 1));
        }
    };
    if (table) {
        host.setAttribute("aria-rowcount", String(count + 1));
        host.querySelector("thead tr")?.setAttribute("aria-rowindex", "1");
    } else {
        list.body.setAttribute("role", "list");
    }
    list.shown = rows;
    const wide = list.wide.map((row) => places.get(row) ?? -1);
    const columns = host.querySelectorAll("thead th").length;
    drawCues(scroller, list.body, rows, {
        whole: list.whole,
        make: (index) => rows[index].draw(),
        gap: () => (table ? tableGap(columns) : document.createElement("div")),
        text: (node) => node.querySelector(list.text),
        lines: (row, room) => linesIn(String(row.data.size ?? "1"), room),
        sort: (row) => String(row.data.fold === undefined ? row.data.kind ?? "" : "fold"),
        // The row a person is in stays, with the rows beside it, which the Tab key goes to, and so does one
        // whose text they edit. A row with the longest value of a column keeps the column's width.
        keep: (drawn) => [...wide, ...Array.from(drawn).filter(([, node]) => node.contains(document.activeElement) || node.querySelector("textarea") !== null)
            .flatMap(([index]) => [index - 1, index, index + 1])],
        drawn: (drawn) => drawn.forEach(number),
        left: (row) => {
            row.node = null;
        },
    }, startOf(scroller, rows));
    lists.get(scroller)?.rows.forEach(number);
    if (!heard.has(scroller)) {
        heard.add(scroller);
        scroller.addEventListener("focusin", () => settleRows(scroller, true));
    }
}

/**
 * How many lines the text of a row takes, from the length of each of its lines: those of one side are a
 * space apart, and the sides, which stand beside each other, are set apart by `|`.
 *
 * @param {string} size
 * @param {Room | null} room
 * @returns {number}
 */
function linesIn(size, room) {
    const perLine = room === null ? Infinity : Math.max(1, room.width / Math.max(1, room.letter) - 2);
    return Math.max(...size.split("|").map((side) => side.split(" ").reduce((sum, letters) => sum + Math.max(1, Math.ceil(Number(letters) / perLine)), 0)));
}

/**
 * The row of a list in the page, which is drawn at its place when it is not there.
 *
 * @param {HTMLElement} host
 * @param {ListRow} row
 * @returns {HTMLElement | null} null for a row that is hidden
 */
export function reachListRow(host, row) {
    const list = writtenIn(host);
    const scroller = host.closest(SCROLLER);
    if (list === null || !(scroller instanceof HTMLElement) || row.node !== null) {
        return row.hidden ? null : row.node;
    }
    const index = list.shown.indexOf(row);
    return index < 0 ? null : reachRow(scroller, index);
}

/**
 * Where a list is scrolled: at a row, with how far that row stands above the top of the list, or at a place
 * in pixels for a list at its start or with no rows.
 *
 * @typedef {{row: number, within: number, scrolled: number} | {scrolled: number}} ListPlace
 */

/**
 * The number a row has in every drawing of its list, or null for a fold, which stands for other rows.
 *
 * @param {{fold?: string, pos?: string}} data
 * @param {number} position
 * @returns {number | null}
 */
function numberOf(data, position) {
    return data.fold === undefined ? Number(data.pos ?? position) : null;
}

/**
 * The rows of a list that is in the page whole.
 *
 * @param {HTMLElement} scroller
 * @returns {HTMLElement[]}
 */
function wholeRows(scroller) {
    if (!scroller.matches(SCROLLER)) {
        return [];
    }
    const rows = lists.get(scroller)?.rows.values() ?? /** @type {NodeListOf<HTMLElement>} */ (scroller.querySelectorAll(".diff-view__row, tbody tr"));
    return [...rows].filter((row) => row.dataset.fold === undefined);
}

/** @param {HTMLElement} scroller @param {HTMLElement} row @returns {number} how far the row starts above the top of the list */
function aboveTop(scroller, row) {
    return scroller.getBoundingClientRect().top - row.getBoundingClientRect().top;
}

/**
 * Where a list is scrolled, for {@link openListAt} once the server has drawn it again.
 *
 * @param {Element | null} scroller
 * @returns {ListPlace}
 */
export function listPlace(scroller) {
    const scrolled = scroller?.scrollTop ?? 0;
    if (!(scroller instanceof HTMLElement) || scrolled === 0) {
        return {scrolled};
    }
    const drawn = lists.get(scroller);
    if (drawn && !isWhole(drawn)) {
        const tops = topsOf(drawn);
        for (let index = drawn.at.index; index < drawn.cues.length && drawn.cues[index] instanceof ListRow; index++) {
            const row = numberOf(/** @type {ListRow} */ (drawn.cues[index]).data, index);
            if (row !== null) {
                return {row, within: drawn.at.within - (tops[index] - tops[drawn.at.index]), scrolled};
            }
        }
        return {scrolled};
    }
    const rows = wholeRows(scroller);
    const row = rows.findIndex((node) => node.getBoundingClientRect().height > 0 && aboveTop(scroller, node) < node.getBoundingClientRect().height);
    return row < 0 ? {scrolled} : {row: Number(rows[row].dataset.pos ?? row), within: aboveTop(scroller, rows[row]), scrolled};
}

/**
 * Has a list the server drew again open where the one before it was scrolled.
 *
 * @param {Element | null} scroller
 * @param {ListPlace} place
 */
export function openListAt(scroller, place) {
    if (scroller instanceof HTMLElement) {
        scroller.scrollTop = place.scrolled;
        starts.set(scroller, place);
    }
}

/**
 * Puts a list that is in the page whole back at its row once everything in it and around it is painted,
 * because a filter, a fold, and the width of the list change where a row stands. A long list is drawn at
 * its row.
 *
 * @param {Element | null} scroller
 * @param {ListPlace} place
 */
export function keepListAt(scroller, place) {
    const drawn = scroller instanceof HTMLElement ? lists.get(scroller) : undefined;
    if (!(scroller instanceof HTMLElement) || !("row" in place) || drawn && !isWhole(drawn)) {
        return;
    }
    const row = wholeRows(scroller).find((node, index) => Number(node.dataset.pos ?? index) >= place.row && node.getBoundingClientRect().height > 0);
    if (row) {
        scroller.scrollTop += place.within - aboveTop(scroller, row);
    }
}

/**
 * @param {HTMLElement} scroller
 * @param {ListRow[]} rows
 * @returns {Place | {scrolled: number} | null}
 */
function startOf(scroller, rows) {
    const start = starts.get(scroller);
    starts.delete(scroller);
    if (!start || !("row" in start)) {
        return start ?? null;
    }
    const index = rows.findIndex((row, position) => (numberOf(row.data, position) ?? -1) >= start.row);
    return index < 0 ? {scrolled: 0} : {index, within: start.within};
}

/** @type {Array<() => void>} what waits until nothing is held */
const held = [];

/** What a person holds: a press on a list of cues, or the letters an input method composes. @type {Set<"press" | "letters">} */
const holds = new Set();

/**
 * Runs `draw` at once, or when the press on a list of cues or the composition of letters ends. A browser
 * sends a click only to a row that stayed in its place from the press to the release, and it ends a
 * composition when the box moves in the page, so a list that is drawn again meanwhile loses either.
 *
 * @param {() => void} draw
 */
export function afterHold(draw) {
    if (holds.size > 0) {
        held.push(draw);
    } else {
        draw();
    }
}

/** @param {"press" | "letters"} hold */
function letGo(hold) {
    if (holds.delete(hold) && holds.size === 0) {
        // The click comes right after the release and is taken before anything moves.
        setTimeout(() => held.splice(0).forEach(afterHold), 0);
    }
}

/** @param {Event} event @param {string} selector */
const isIn = (event, selector) => event.target instanceof Element && event.target.closest(selector) !== null;

document.addEventListener("pointerdown", (event) => {
    if (isIn(event, "#subtitle-manager [data-edit-table], #subtitle-manager .sm-step-scroll")) {
        holds.add("press");
    }
}, true);
document.addEventListener("pointerup", () => letGo("press"), true);
document.addEventListener("pointercancel", () => letGo("press"), true);
// A release outside the window is not told, and the next move of the pointer holds no button.
document.addEventListener("pointermove", (event) => {
    if (event.buttons === 0) {
        letGo("press");
    }
}, true);
document.addEventListener("compositionstart", (event) => {
    if (isIn(event, "#subtitle-manager")) {
        holds.add("letters");
    }
}, true);
document.addEventListener("compositionend", () => letGo("letters"), true);
// A box that leaves the page or loses the focus ends its composition, which not every browser tells.
document.addEventListener("focusout", () => letGo("letters"), true);
