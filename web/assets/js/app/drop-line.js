/**
 * Marks where a dragged item lands in a list it is reordered in. The look is the drop line
 * component in drop-line.css.
 */

/**
 * Draws the drop line inside the leading or trailing edge of the item under the pointer.
 *
 * @param {Element} item The item the dragged one lands beside.
 * @param {boolean} after The dragged item lands after it rather than before it.
 * @param {boolean} [row] The list runs in a row, so the line is drawn at a side.
 */
export function markDropLine(item, after, row = false) {
    item.classList.add("drop-line");
    item.classList.toggle("drop-line--x", row);
    item.classList.add(after ? "is-drag-over-after" : "is-drag-over-before");
}
