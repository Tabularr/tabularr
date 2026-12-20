/**
 * The media table's row highlight, which says the row is what the next action is about, and
 * the one owner of it.
 *
 * A row can look highlighted in two ways. A check mark is checkbox truth, which the selection model
 * holds, and any number of rows carry it. The focus follows a pointer gesture: clicking or
 * right-clicking a row, or checking its checkbox, makes that row the focused row, and one row
 * carries it at a time. Keeping the two apart is what lets them coexist: moving the focus
 * never takes a checked row's highlight with it, and a context menu is about one row.
 *
 * The canvas grid draws the focus from a key, a file id or `path:` and a folder path, which
 * every listener of {@link onFocusKeyChange} is told about. The detail panel's active file is
 * a focus too, and app/detail-panel clears it through here.
 *
 * It also says whether the person's hand is on the rows now: a drag that began on the page, or a
 * range of rows being checked, with Shift held or while the server says which rows it holds. A
 * row that left the library waits until then before it goes, so no row goes from under the hand.
 */

/**
 * The focused row's file id, or `path:` and its folder path for a folder row, or "".
 * @type {string}
 */
let focusedKey = "";

/** @type {Set<(key: string) => void>} */
const keyListeners = new Set();

/**
 * Sets the focused key and tells every listener when it changed.
 * @param {string} key
 */
function setKey(key) {
    if (key === focusedKey) {
        return;
    }
    focusedKey = key;
    keyListeners.forEach((listener) => listener(key));
}

/**
 * Makes the row a key names the focused row: a file id, or `path:` and a folder path.
 * @param {string} key
 * @returns {void}
 */
export function focusRowKey(key) {
    setKey(key);
}

/**
 * Drops the focus only when the key names the focused row, for a caller that knows one row
 * stopped being a target, such as an unchecked checkbox, and must not disturb a focus that has
 * moved elsewhere.
 * @param {string} key
 * @returns {void}
 */
export function clearRowFocusKey(key) {
    if (key !== "" && key === focusedKey) {
        clearRowFocus();
    }
}

/**
 * Tells a listener each time the focused key changes, with the new key or "".
 * @param {(key: string) => void} listener
 * @returns {() => void} a function that stops telling it
 */
export function onFocusKeyChange(listener) {
    keyListeners.add(listener);
    return () => {
        keyListeners.delete(listener);
    };
}

/**
 * Returns the focused row's key, or "".
 * @returns {string}
 */
export function getFocusedKey() {
    return focusedKey;
}

/**
 * The focused row's file id, or 0 while no row or a folder row has the focus. An action that
 * takes the selected files falls back to it when nothing is checked, because the checkboxes are
 * hidden by default and a click on a row is how a person picks one.
 *
 * @returns {number}
 */
export function focusedFileId() {
    return /^[1-9]\d*$/.test(focusedKey) ? Number(focusedKey) : 0;
}

/**
 * Drops the focus.
 * @returns {void}
 */
export function clearRowFocus() {
    setKey("");
}

/**
 * Points the focus at the file that replaced the focused file, so its row takes the focus
 * when the grid holds it.
 * @param {number} oldId
 * @param {number} newId
 * @returns {void}
 */
export function carryRowFocusToReplacement(oldId, newId) {
    if (focusedKey !== "" && focusedKey === String(oldId) && newId > 0) {
        setKey(String(newId));
    }
}

/** Whether a drag that began on the page is under way. */
let dragging = false;

/** Whether Shift is held, which is how a person checks a range with the mouse or the keys. */
let shiftHeld = false;

/** How many ranges wait for rows from the server. */
let rangesLoading = 0;

let handInstalled = false;

/** Follows the drags and the Shift key of the page. */
export function installRowHand() {
    if (handInstalled) {
        return;
    }
    handInstalled = true;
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
