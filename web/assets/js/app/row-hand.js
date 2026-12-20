/**
 * Whether the person's hand is on the rows of the table now: a drag that began on the page, or a
 * range of rows being checked, with Shift held or while the server says which rows it holds. A
 * row that left the library waits until then before it goes, so no row goes from under the hand.
 */

/** Whether a drag that began on the page is under way. */
let dragging = false;

/** Whether Shift is held, which is how a person checks a range with the mouse or the keys. */
let shiftHeld = false;

/** How many ranges wait for rows from the server. */
let rangesLoading = 0;

let installed = false;

/** Follows the drags and the Shift key of the page. */
export function installRowHand() {
    if (installed) {
        return;
    }
    installed = true;
    document.addEventListener("dragstart", () => {
        dragging = true;
    }, true);
    for (const type of ["dragend", "drop"]) {
        document.addEventListener(type, () => {
            dragging = false;
        }, true);
    }
    for (const type of ["keydown", "keyup", "pointerdown"]) {
        document.addEventListener(type, (event) => {
            shiftHeld = /** @type {KeyboardEvent | PointerEvent} */ (event).shiftKey === true;
        }, true);
    }
    // A key let go in another window sends no event here.
    window.addEventListener("blur", () => {
        shiftHeld = false;
    });
}

/** Whether rows are being dragged or checked as a range. */
export function handIsOnRows() {
    return dragging || shiftHeld || rangesLoading > 0;
}

/**
 * Counts a range as being checked until its rows arrived.
 *
 * @template T
 * @param {Promise<T>} loading
 * @returns {Promise<T>}
 */
export async function whileRangeLoads(loading) {
    rangesLoading += 1;
    try {
        return await loading;
    } finally {
        rangesLoading -= 1;
    }
}
