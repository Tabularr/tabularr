/**
 * The sortable heads of a data table that a script sorts.
 *
 * The twin of App\Web\Presenters\DataTable::sortHead(): the view draws the heads, and this
 * keeps their order, button state and arrow in step once a script has sorted the rows.
 */
import {iconClasses} from "app/icons";

/** The icon key of each order a head can show. */
const SORT_ICONS = {
    asc: "column-sort-asc",
    desc: "column-sort-desc",
};

/**
 * Marks one head as the column the rows are sorted by, in one direction.
 *
 * Every other head of its row turns back to unsorted. The arrow is written only when the
 * order differs from the head's `data-sort-default`, which the view writes on the column
 * that sorts the rows when the table opens.
 *
 * @param {HTMLTableCellElement} heading
 * @param {"asc" | "desc"} direction
 */
export function setSortState(heading, direction) {
    const row = heading.parentElement;
    if (!row) {
        return;
    }
    row.querySelectorAll(":scope > th[aria-sort]").forEach((cell) => {
        const sorted = cell === heading;
        cell.setAttribute("aria-sort", sorted ? (direction === "asc" ? "ascending" : "descending") : "none");
        const button = cell.querySelector(".data-table__sort");
        const changed = sorted && cell.getAttribute("data-sort-default") !== direction;
        button?.classList.toggle("is-sorted", changed);
        button?.querySelector(".data-table__sort-icon")?.remove();
        if (button && changed) {
            const icon = document.createElement("i");
            icon.className = `${iconClasses(SORT_ICONS[direction])} data-table__sort-icon`;
            icon.setAttribute("aria-hidden", "true");
            button.append(icon);
        }
    });
}

/**
 * The direction the rows are sorted by this head, or `null` when another head sorts them.
 *
 * @param {HTMLTableCellElement} heading
 * @returns {"asc" | "desc" | null}
 */
export function sortDirectionOf(heading) {
    const sort = heading.getAttribute("aria-sort");

    return sort === "ascending" ? "asc" : sort === "descending" ? "desc" : null;
}
