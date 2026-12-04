/**
 * Reordering the tokens of an orderable token field, by drag or by Alt and an arrow key on a
 * focused token.
 *
 * `app/token-field` installs it on a field built with `orderable`. A drop marks the side it
 * lands on with the drop line STYLE_GUIDELINES documents, and the field commits the new order
 * through the context.
 */

import {markDropLine} from "app/drop-line";

/**
 * What reordering reads from its field.
 * @typedef {Object} TokenFieldOrderContext
 * @property {HTMLElement} host
 * @property {() => string[]} values
 * @property {(next: string[]) => void} commit  stores the values in the new order and redraws the tokens
 */

/** The tokens a person may move, which are the values and never the fixed tokens before them. */
const MOVABLE = ":scope > .token-field-token:not([data-token-field-fixed])";

/**
 * Listens on the field's host for drags and for Alt and an arrow key, and returns the
 * function that stops listening.
 * @param {TokenFieldOrderContext} context
 * @returns {() => void}
 */
export function installTokenFieldOrder(context) {
    const {host} = context;
    /** @type {HTMLElement | null} */
    let dragged = null;

    /** @param {EventTarget | null} target @returns {HTMLElement | null} */
    const movableChip = (target) => {
        const chip = target instanceof Element ? target.closest(".token-field-token") : null;
        return chip instanceof HTMLElement && chip.parentElement === host && !chip.dataset.tokenFieldFixed ? chip : null;
    };

    /** @param {HTMLElement} chip @param {number} step */
    const moveChip = (chip, step) => {
        const values = context.values();
        const from = values.indexOf(chip.dataset.value || "");
        const to = from + step;
        if (from < 0 || to < 0 || to >= values.length) {
            return;
        }
        const next = [...values];
        next.splice(to, 0, ...next.splice(from, 1));
        context.commit(next);
        /** @type {HTMLElement | undefined} */ ([...host.querySelectorAll(MOVABLE)][to])?.focus();
    };

    /** @param {KeyboardEvent} event */
    const onKeydown = (event) => {
        const chip = movableChip(event.target);
        if (!chip || chip !== event.target || !event.altKey ||!["ArrowLeft", "ArrowUp", "ArrowRight", "ArrowDown"].includes(event.key)) {
            return;
        }
        event.preventDefault();
        moveChip(chip, event.key === "ArrowLeft" || event.key === "ArrowUp" ? -1 : 1);
    };

    /** @param {DragEvent} event */
    const onDragstart = (event) => {
        const chip = movableChip(event.target);
        if (!chip) {
            return;
        }
        dragged = chip;
        chip.classList.add("is-dragging");
        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = "move";
            event.dataTransfer.setData("text/plain", chip.dataset.value || "");
        }
    };

    /** @param {DragEvent} event @returns {{chip: HTMLElement, after: boolean} | null} */
    const dropTarget = (event) => {
        const chip = movableChip(event.target);
        if (!dragged || !chip || chip === dragged) {
            return null;
        }
        const rect = chip.getBoundingClientRect();
        return {chip, after: event.clientX > rect.left + rect.width / 2};
    };

    const clearDropMarks = () => {
        host.querySelectorAll(".is-drag-over-before, .is-drag-over-after")
            .forEach((chip) => chip.classList.remove("is-drag-over-before", "is-drag-over-after"));
    };

    /** @param {DragEvent} event */
    const onDragover = (event) => {
        const target = dropTarget(event);
        if (!target) {
            return;
        }
        event.preventDefault();
        clearDropMarks();
        markDropLine(target.chip, target.after, true);
    };

    /** @param {DragEvent} event */
    const onDrop = (event) => {
        const target = dropTarget(event);
        const moving = dragged?.dataset.value || "";
        clearDropMarks();
        if (!target) {
            return;
        }
        event.preventDefault();
        const next = context.values().filter((value) => value !== moving);
        const at = next.indexOf(target.chip.dataset.value || "") + (target.after ? 1 : 0);
        next.splice(at, 0, moving);
        context.commit(next);
    };

    const onDragend = () => {
        dragged?.classList.remove("is-dragging");
        dragged = null;
        clearDropMarks();
    };

    host.addEventListener("keydown", onKeydown);
    host.addEventListener("dragstart", onDragstart);
    host.addEventListener("dragover", onDragover);
    host.addEventListener("drop", onDrop);
    host.addEventListener("dragend", onDragend);

    return () => {
        host.removeEventListener("keydown", onKeydown);
        host.removeEventListener("dragstart", onDragstart);
        host.removeEventListener("dragover", onDragover);
        host.removeEventListener("drop", onDrop);
        host.removeEventListener("dragend", onDragend);
    };
}
