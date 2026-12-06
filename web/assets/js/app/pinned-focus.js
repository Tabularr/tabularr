/**
 * Keeps the control that keyboard focus moves to clear of the rows pinned over a scrolling list.
 *
 * A pinned list toolbar, the Title Tags selection bar, the Settings action bar, and a table's
 * sticky column headings stay at the top of the page's scroll area while the list scrolls under
 * them. A browser scrolls a focused control into view only when the control is outside the scroll
 * area, so a control that Shift+Tab reaches just under a pinned row stays hidden behind that row.
 * When keyboard focus lands on a control that a pinned row covers, the list scrolls back by the
 * covered height and a little more, so the control shows just under the lowest pinned row.
 *
 * A pinned row is any element in the scroll area whose position is sticky, so a page that pins a
 * row of its own needs nothing here. Only focus that the keyboard moves counts, because a click
 * lands on what is in sight, and a control in a dialog or a menu is left alone, because those draw
 * over the pinned rows. The scroll area's own padding is left as it is, because the sections of a
 * Settings page scroll to their place by margins of their own, which padding would push further
 * down.
 */

/** What draws over the pinned rows, so a control inside it is never covered by them. */
const ABOVE_PINNED = "dialog, [role='dialog'], .modal, .menu, [role='menu'], [role='listbox']";

/** The room left between the lowest pinned row and the control, in px. */
const ROOM = 8;

/** How many pinned rows can stand one under another, such as a toolbar over a table's headings. */
const MOST_STACKED = 4;

/**
 * @typedef {{top: number, bottom: number, left: number, right: number}} Box
 */

/**
 * How far the pinned rows cover a control from above, in px, or 0 when none crosses it. A row
 * covers the control where their boxes cross, and the lowest such row's bottom edge is how far
 * down the control must show.
 *
 * @param {Box} control
 * @param {Box[]} rows
 * @returns {number}
 */
export function coveredHeight(control, rows) {
    let lowest = -Infinity;
    for (const row of rows) {
        const crosses = row.left < control.right && row.right > control.left
            && row.top < control.bottom && row.bottom > control.top;
        if (crosses) {
            lowest = Math.max(lowest, row.bottom);
        }
    }
    return lowest === -Infinity ? 0 : Math.max(0, lowest - control.top);
}

/**
 * The pinned row in front of a control: the element the browser draws at the control's top, or
 * the nearest element around it, that sticks while the scroll area scrolls. A row is found by its
 * sticky position rather than by its class, so every pinned row counts, whichever page draws it.
 *
 * @param {Element} front what the browser draws at the control's top edge
 * @param {HTMLElement} control
 * @param {HTMLElement} scroller
 * @returns {HTMLElement|null}
 */
export function pinnedRowInFront(front, control, scroller) {
    for (let element = /** @type {Element|null} */ (front); element !== null && element !== scroller; element = element.parentElement) {
        if (element.contains(control)) {
            return null;
        }
        if (element instanceof HTMLElement && getComputedStyle(element).position === "sticky") {
            return element;
        }
    }
    return null;
}

/**
 * Moves the scroll area so the focused control shows under the pinned rows that cover it. A
 * control that comes out from under one row can sit under the row below it, such as a table's
 * headings under a toolbar, so it looks again after each move.
 *
 * @param {FocusEvent} event
 */
export function keepFocusClear(event) {
    const control = event.target;
    if (!(control instanceof HTMLElement) || !control.matches(":focus-visible") || control.closest(ABOVE_PINNED)) {
        return;
    }
    const scroller = control.closest(".app-layout");
    if (!(scroller instanceof HTMLElement)) {
        return;
    }
    for (let looked = 0; looked < MOST_STACKED; looked++) {
        const box = control.getBoundingClientRect();
        // The browser draws what is in front, so a control in front of a pinned row is not covered.
        const front = document.elementFromPoint((box.left + box.right) / 2, box.top + 1);
        const row = front instanceof Element ? pinnedRowInFront(front, control, scroller) : null;
        const covered = row === null ? 0 : coveredHeight(box, [row.getBoundingClientRect()]);
        if (covered <= 0) {
            return;
        }
        scroller.scrollTop -= covered + ROOM;
    }
}

document.addEventListener("focusin", keepFocusClear);
