/**
 * Reordering the rows of the Run Task modal's Pinned view, by dragging a row's handle or by
 * Alt and the up or down arrow on a focused handle.
 *
 * A drop marks the side it lands on with the drop line STYLE_GUIDELINES documents, and the
 * view commits the new order through the context.
 */

import {markDropLine} from "app/drop-line";

/**
 * What reordering reads from the view.
 * @typedef {Object} PinOrderContext
 * @property {HTMLElement} host  the element holding the rows
 * @property {() => string[]} values  the task ids in their current order
 * @property {(next: string[]) => void} commit  saves the new order and redraws the rows
 */

const ROW = ".task-picker-tile[data-pin-row]";
const HANDLE = ".shared-builder-drag-handle";

/**
 * Listens on the host for drags and for Alt and an arrow key, and returns the function that
 * stops listening.
 * @param {PinOrderContext} context
 * @returns {() => void}
 */
export function installPinOrder(context) {
    const {host} = context;
    /** @type {HTMLElement | null} */
    let dragged = null;

    /** @param {EventTarget | null} target @returns {HTMLElement | null} */
    const rowOf = (target) => {
        const row = target instanceof Element ? target.closest(ROW) : null;
        return row instanceof HTMLElement && host.contains(row) ? row : null;
    };

    /** @param {HTMLElement} row @param {number} step */
    const moveRow = (row, step) => {
        const values = context.values();
        const from = values.indexOf(row.dataset.taskKey || "");
        const to = from + step;
        if (from < 0 || to < 0 || to >= values.length) {
            return;
        }
        const next = [...values];
        next.splice(to, 0, ...next.splice(from, 1));
        context.commit(next);
        const moved = [...host.querySelectorAll(ROW)][to];
        /** @type {HTMLElement | null | undefined} */ (moved?.querySelector(HANDLE))?.focus();
    };

    /** @param {KeyboardEvent} event */
    const onKeydown = (event) => {
        const handle = event.target instanceof Element ? event.target.closest(HANDLE) : null;
        const row = rowOf(handle);
        if (!row || !event.altKey || (event.key !== "ArrowUp" && event.key !== "ArrowDown")) {
            return;
        }
        event.preventDefault();
        moveRow(row, event.key === "ArrowUp" ? -1 : 1);
    };

    /** Clears text selection before the browser chooses a handle's drag source. @param {PointerEvent} event */
    const onPointerdown = (event) => {
        const handle = event.target instanceof Element ? event.target.closest(HANDLE) : null;
        if (event.button !== 0 || !rowOf(handle)) {
            return;
        }
        host.ownerDocument.getSelection()?.removeAllRanges();
    };

    /** @param {DragEvent} event */
    const onDragstart = (event) => {
        const handle = event.target instanceof Element ? event.target.closest(HANDLE) : null;
        const row = rowOf(handle);
        if (!row) {
            return;
        }
        dragged = row;
        row.classList.add("is-dragging");
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = "move";
            event.dataTransfer.setData("text/plain", row.dataset.taskKey || "");
            if (typeof event.dataTransfer.setDragImage === "function") {
                event.dataTransfer.setDragImage(row, 16, row.offsetHeight / 2);
            }
        }
    };

    /** @param {DragEvent} event @returns {{row: HTMLElement, after: boolean} | null} */
    const dropTarget = (event) => {
        const row = rowOf(event.target);
        if (!dragged || !row || row === dragged) {
            return null;
        }
        const rect = row.getBoundingClientRect();
        return {row, after: event.clientY > rect.top + rect.height / 2};
    };

    const clearDropMarks = () => {
        host.querySelectorAll(".is-drag-over-before, .is-drag-over-after")
            .forEach((row) => row.classList.remove("is-drag-over-before", "is-drag-over-after"));
    };

    /** @param {DragEvent} event */
    const onDragover = (event) => {
        if (!dragged) {
            return;
        }
        event.preventDefault();
        const target = dropTarget(event);
        clearDropMarks();
        if (target) {
            markDropLine(target.row, target.after);
        }
    };

    /** @param {DragEvent} event */
    const onDrop = (event) => {
        const target = dropTarget(event);
        const moving = dragged?.dataset.taskKey || "";
        clearDropMarks();
        if (!target || moving === "") {
            return;
        }
        event.preventDefault();
        const next = context.values().filter((value) => value !== moving);
        const at = next.indexOf(target.row.dataset.taskKey || "") + (target.after ? 1 : 0);
        next.splice(at, 0, moving);
        context.commit(next);
    };

    const onDragend = () => {
        dragged?.classList.remove("is-dragging");
        dragged = null;
        clearDropMarks();
    };

    host.addEventListener("keydown", onKeydown);
    host.addEventListener("pointerdown", onPointerdown);
    host.addEventListener("dragstart", onDragstart);
    host.addEventListener("dragover", onDragover);
    host.addEventListener("drop", onDrop);
    host.addEventListener("dragend", onDragend);

    return () => {
        host.removeEventListener("keydown", onKeydown);
        host.removeEventListener("pointerdown", onPointerdown);
        host.removeEventListener("dragstart", onDragstart);
        host.removeEventListener("dragover", onDragover);
        host.removeEventListener("drop", onDrop);
        host.removeEventListener("dragend", onDragend);
    };
}
