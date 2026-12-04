/**
 * The hover text of the canvas grid's cells, shown as the table's cells showed it.
 *
 * A table cell carried its hover text as attributes. The select cell's `data-tooltip` names
 * the lane's states, which app/tooltip shows beside the cell. A value cut by its ellipsis got
 * a `title` of its text, and an element such as an icon-only decoration or a flag carries a
 * `title`, which the browser shows at the pointer. An element such as a folder's badge
 * carries a `data-tooltip`. The canvas has no cells, so this module follows the grid's
 * hover. A `data-tooltip` goes on one anchor placed over the hovered cell or element, which
 * app/tooltip shows as it shows any other, and a `title` goes on the canvas, where the
 * browser shows it at the pointer.
 *
 * The anchor takes no pointer events, so a press, a drag and a drop still land on the canvas.
 * The grid's hover tells app/tooltip that the pointer came and went with a `mouseover` and a
 * `mouseout` on the anchor.
 */

import {onMediaGrid} from "app/media-grid";
import {laneRowForFile, laneTooltipText} from "app/row-status";

/**
 * @typedef {import("app/media-grid").MediaGrid} MediaGrid
 * @typedef {import("app/media-grid").GridHover} GridHover
 * @typedef {{title?: string, tooltip?: string, rect?: DOMRect | null}} HoverText
 */

/** The `title` of a folder row's checkbox, as the table's folder rows wrote it. */
const FOLDER_CHECKBOX_TITLE = "Select all loaded files in this folder";

let installed = false;

/** Shows the hover text of every canvas grid the page builds. */
export function installGridTooltips() {
    if (installed) {
        return;
    }
    installed = true;
    onMediaGrid(bindGridTooltips);
}

/**
 * A cell's text as the table's cell gave it to its `title`: every text node, markup left out.
 *
 * @param {string} html
 */
export function cellText(html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    return (template.content.textContent || "").trim();
}

/**
 * The hover text for what the pointer rests on, and where a `data-tooltip` is anchored. An
 * element's own text wins over its cell's, as an inner `title` wins over an outer one.
 *
 * @param {MediaGrid} grid
 * @param {GridHover} hover
 * @returns {HoverText | null}
 */
export function hoverTextFor(grid, hover) {
    const {index, row, columnKey, tip} = hover;
    if (tip) {
        const rowRect = grid.rowRect(index);
        const rect = rowRect === null ? null : new DOMRect(
            rowRect.left + tip.left,
            rowRect.top + (grid.rowHeight - 1 - tip.height) / 2,
            tip.width,
            tip.height,
        );
        return tip.tooltip ? {tooltip: tip.tooltip, rect} : {title: tip.title};
    }
    if (columnKey === "__select") {
        if (row.kind === "folder") {
            return hover.part === "checkbox" ? {title: FOLDER_CHECKBOX_TITLE} : null;
        }
        const lane = row.kind === "file" ? laneRowForFile(row.id) : null;
        const text = lane ? laneTooltipText(lane) : "";
        return text === "" ? null : {tooltip: text, rect: grid.cellRect(index, "__select")};
    }
    // A folder row whose name runs over the columns beside it has no ellipsis to explain.
    if (row.kind === "message" || (row.kind === "folder" && !grid.folderValues) || columnKey === null || !grid.cellCut(index, columnKey)) {
        return null;
    }
    const text = row.kind === "folder" && grid.folderSpan()?.keys.has(columnKey)
        ? String(row.attrs.label ?? row.id)
        : cellText(grid.cellHtml(row, columnKey));
    return text === "" ? null : {title: text};
}

/**
 * Follows one grid's hover with its anchor and its canvas `title`.
 *
 * @param {MediaGrid} grid
 */
export function bindGridTooltips(grid) {
    const anchor = document.createElement("span");
    anchor.className = "media-grid-tip-anchor";
    anchor.hidden = true;
    grid.body.append(anchor);
    let anchored = "";
    let title = "";

    /** @param {string} text */
    const setTitle = (text) => {
        if (text === title) {
            return;
        }
        title = text;
        if (text === "") {
            grid.canvas.removeAttribute("title");
        } else {
            grid.canvas.setAttribute("title", text);
        }
    };

    const leave = () => {
        if (anchored === "") {
            return;
        }
        anchored = "";
        anchor.dispatchEvent(new MouseEvent("mouseout", {bubbles: true, relatedTarget: grid.canvas}));
        anchor.hidden = true;
        anchor.removeAttribute("data-tooltip");
    };

    grid.onHover((hover) => {
        const text = hover ? hoverTextFor(grid, hover) : null;
        setTitle(text?.title || "");
        const rect = text?.tooltip ? text.rect : null;
        const key = hover && text?.tooltip && rect ? [hover.index, hover.columnKey, rect.left, text.tooltip].join("\u0000") : "";
        if (key === anchored) {
            return;
        }
        leave();
        if (!rect || !text?.tooltip) {
            return;
        }
        // The anchor sits in the body box, which scrolls with the rows, so its place is the
        // cell's less the body's.
        const origin = grid.body.getBoundingClientRect();
        anchor.style.left = rect.left - origin.left + "px";
        anchor.style.top = rect.top - origin.top + "px";
        anchor.style.width = rect.width + "px";
        anchor.style.height = rect.height + "px";
        anchor.dataset.tooltip = text.tooltip;
        anchor.hidden = false;
        anchored = key;
        anchor.dispatchEvent(new MouseEvent("mouseover", {bubbles: true, relatedTarget: grid.canvas}));
    });

    grid.signal.addEventListener("abort", () => {
        leave();
        anchor.remove();
    }, {once: true});
}
