/**
 * Fits the name of a season's or title's row in the task monitor, so the shortened title runs into
 * where the unit is and its season, as "Learned t…: Season 01" rather than "Learned t… : Season 01".
 *
 * partials/task-monitor-unit.php splits the name into a head, the title, and a tail, as " in Anime
 * Shows Dual: Season 01", which keeps its width while the head shrinks to an ellipsis. A browser cuts
 * the head's text before the last character that does not fit beside the ellipsis and leaves the rest
 * of the head's width empty, up to a character's width, between the ellipsis and the tail. So the head
 * is given the width of the characters that fit and the ellipsis, measured on the page, and the
 * browser's own ellipsis then ends where the tail begins.
 *
 * A pull patches the row's attributes back to the server's, so the monitor fits its rows again after
 * each pull, and one ResizeObserver on the list fits them again when the list's width changes.
 */

const NAME_SELECTOR = ".tmr-name--unit";

const ELLIPSIS = "…";

/** @type {ResizeObserver|null} */
let observer = null;

/** @type {WeakSet<Element>} */
const watched = new WeakSet();

/**
 * The width the head takes: that of its first characters that fit with the ellipsis in `room`, up
 * to the last that is not a space, so the title reads "Strongest…" and never "Strongest …", or null
 * when the whole text fits and the head keeps its own width.
 *
 * @param {(count: number) => number} widthOf the width of the head's first `count` characters
 * @param {string} text the head's text
 * @param {number} room the width the row leaves the head
 * @param {number} ellipsisWidth the width of the ellipsis
 * @returns {number|null}
 */
export function fittedHeadWidth(widthOf, text, room, ellipsisWidth) {
    const length = text.length;
    if (widthOf(length) <= room) {
        return null;
    }
    let low = 0;
    let high = length;
    // The widths grow with the count, so the largest count that fits is found by halving.
    while (low < high) {
        const middle = Math.ceil((low + high) / 2);
        if (widthOf(middle) + ellipsisWidth <= room) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }
    while (low > 0 && /\s/.test(text[low - 1])) {
        low--;
    }

    return Math.min(room, widthOf(low) + ellipsisWidth);
}

/**
 * Fits one row's name.
 *
 * @param {HTMLElement} name a `.tmr-name--unit`
 */
export function fitUnitName(name) {
    const head = /** @type {HTMLElement|null} */ (name.querySelector(":scope > .tmr-name-head"));
    const tail = /** @type {HTMLElement|null} */ (name.querySelector(":scope > .tmr-name-tail"));
    if (!head || !tail) {
        return;
    }
    head.style.removeProperty("flex");
    head.style.removeProperty("width");
    // The measured boxes are drawn sizes, which a scale animation shrinks while the monitor opens
    // without a resize to fit the row again after it, so each is divided by the row's drawn scale.
    const scale = drawnScale(name);
    // Fractions count, because a whole-pixel width would cut a title that fits to the pixel.
    const room = (name.getBoundingClientRect().width - tail.getBoundingClientRect().width) / scale;
    if (room <= 0 || head.scrollWidth <= Math.floor(room)) {
        return;
    }
    const text = firstText(head);
    if (!text) {
        return;
    }
    const range = document.createRange();
    const start = head.getBoundingClientRect().left;
    const widthOf = (/** @type {number} */ count) => {
        range.setStart(text, 0);
        range.setEnd(text, count);
        const box = range.getBoundingClientRect();

        return count === 0 ? 0 : (box.right - start) / scale;
    };
    // Half a pixel of slack, so a title the browser draws whole is never measured as cut.
    if (widthOf(text.length) <= room + 0.5) {
        return;
    }
    const width = fittedHeadWidth(widthOf, text.data, room, ellipsisWidth(head) / scale);
    if (width === null) {
        return;
    }
    // Rounded up to half a pixel, so rounding never cuts one character more than measured.
    head.style.flex = "0 0 auto";
    head.style.width = `${Math.min(room, Math.ceil(width * 2) / 2)}px`;
}

/**
 * Fits every row name under `root` and watches the list it sits in for a change of width.
 *
 * @param {ParentNode} root
 */
export function fitUnitNames(root) {
    root.querySelectorAll(NAME_SELECTOR).forEach((node) => {
        const name = /** @type {HTMLElement} */ (node);
        fitUnitName(name);
        const list = name.closest("#tm-rows");
        if (observer && list && !watched.has(list)) {
            watched.add(list);
            observer.observe(list);
        }
    });
}

/** The page-level wiring of the observer and of the web font that arrives late and widens each name. */
export function initUnitNameFit() {
    if (typeof ResizeObserver === "function") {
        observer = new ResizeObserver((entries) => entries.forEach((entry) => fitUnitNames(entry.target)));
    }
    void document.fonts?.ready.then(() => fitUnitNames(document));
}

/**
 * How many drawn pixels a pixel of the page's layout takes in `element`, which is below 1 while a
 * transform shrinks it and 1 otherwise.
 *
 * @param {HTMLElement} element
 * @returns {number}
 */
function drawnScale(element) {
    const style = getComputedStyle(element);
    let laidOut = parseFloat(style.width);
    if (style.boxSizing !== "border-box") {
        for (const side of ["paddingLeft", "paddingRight", "borderLeftWidth", "borderRightWidth"]) {
            laidOut += parseFloat(style[/** @type {any} */ (side)]) || 0;
        }
    }
    const drawn = element.getBoundingClientRect().width;

    return laidOut > 0 && drawn > 0 ? drawn / laidOut : 1;
}

/**
 * The first text node of `element`, which holds the title.
 *
 * @param {HTMLElement} element
 * @returns {Text|null}
 */
function firstText(element) {
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
    const node = walker.nextNode();

    return node instanceof Text && node.length > 0 ? node : null;
}

/**
 * The width of the ellipsis in the head's font, measured in a hidden copy beside it.
 *
 * @param {HTMLElement} head
 * @returns {number}
 */
function ellipsisWidth(head) {
    const probe = document.createElement("span");
    probe.textContent = ELLIPSIS;
    probe.style.position = "absolute";
    probe.style.visibility = "hidden";
    probe.style.whiteSpace = "pre";
    head.after(probe);
    const width = probe.getBoundingClientRect().width;
    probe.remove();

    return width;
}
