/** Returns a cell's values, including values represented by icons. */
export function readCellText(cell) {
    if (!cell) {
        return "";
    }
    if (!cell.querySelector('.style-deco[data-style-icon-only="true"]')) {
        return String(cell.textContent || "").trim();
    }
    const copy = /** @type {HTMLElement} */ (cell.cloneNode(true));
    copy.querySelectorAll('.style-deco[data-style-icon-only="true"]').forEach((decoration) => {
        decoration.replaceWith(document.createTextNode(decoration.getAttribute("data-tooltip") || decoration.getAttribute("title") || ""));
    });
    return String(copy.textContent || "").trim();
}
