/**
 * Moving a rule of a ranked list in the Tracks Preset Builder: a sort rule or a custom rule.
 *
 * A list carries `data-tpb-rank-list` and each rule `data-tpb-rank-item`. The rule's drag
 * handle carries the htmx attributes of a `move` edit triggered by `tpb-move`. A drop or Alt
 * and an arrow key sets where the rule goes, and the server redraws the section in the new
 * order, so the page never reorders anything itself. The languages and formats of a rule
 * reorder inside their token field.
 */

import {markDropLine} from "app/drop-line";

/** The drag handle of a ranked rule. */
const HANDLE = "[data-tpb-rank-item] [draggable='true']";

/** @type {{handle: HTMLElement, item: HTMLElement, list: HTMLElement} | null} */
let dragged = null;

/** @type {{item: HTMLElement, placement: "before" | "after"} | null} */
let dropAt = null;

/** @param {HTMLElement} list @returns {HTMLElement[]} */
function itemsOf(list) {
    return /** @type {HTMLElement[]} */ ([...list.children].filter((node) => node instanceof HTMLElement && node.hasAttribute("data-tpb-rank-item")));
}

/**
 * The item a move handle moves, and the list that holds it.
 * @param {Element | null} handle
 * @returns {{item: HTMLElement, list: HTMLElement} | null}
 */
function rankedFrom(handle) {
    const item = handle?.closest("[data-tpb-rank-item]");
    const list = item?.parentElement;
    if (!(item instanceof HTMLElement) || !(list instanceof HTMLElement) || !list.hasAttribute("data-tpb-rank-list")) {
        return null;
    }
    return {item, list};
}

/**
 * Where an item lands when it is taken from `from` and dropped beside the item at `target`.
 * @param {number} from
 * @param {number} target
 * @param {"before" | "after"} placement
 * @returns {number}
 */
export function destinationIndex(from, target, placement) {
    let to = placement === "after" ? target + 1 : target;
    if (from < to) {
        to -= 1;
    }
    return to;
}

/**
 * Sends the move edit for the item a handle moves.
 * @param {HTMLElement} handle the element that carries the move edit's htmx attributes
 * @param {number} to
 */
export function requestMove(handle, to) {
    const ranked = rankedFrom(handle);
    if (!ranked) {
        return;
    }
    const from = itemsOf(ranked.list).indexOf(ranked.item);
    if (from < 0 || to < 0 || to === from || to >= itemsOf(ranked.list).length) {
        return;
    }
    handle.dataset.tpbMoveTo = String(to);
    handle.dispatchEvent(new CustomEvent("tpb-move", {bubbles: true}));
}

function clearDropIndicator() {
    dropAt?.item.classList.remove("is-drag-over-before", "is-drag-over-after");
    dropAt = null;
}

/** @param {DragEvent} event */
function onDragStart(event) {
    const origin = event.target instanceof Element ? event.target : null;
    const handle = origin?.closest(HANDLE);
    const ranked = rankedFrom(handle ?? null);
    if (!(handle instanceof HTMLElement) || !ranked) {
        return;
    }
    dragged = {handle, ...ranked};
    ranked.item.classList.add("is-dragging");
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = "move";
        // Firefox starts no drag unless dragstart sets transfer data.
        event.dataTransfer.setData("text/plain", ranked.item.dataset.value || "");
    }
}

/** @param {DragEvent} event */
function onDragOver(event) {
    if (!dragged) {
        return;
    }
    const over = event.target instanceof Element ? event.target.closest("[data-tpb-rank-item]") : null;
    if (!(over instanceof HTMLElement) || over === dragged.item || over.parentElement !== dragged.list) {
        clearDropIndicator();
        return;
    }
    event.preventDefault();
    const bounds = over.getBoundingClientRect();
    const placement = event.clientY - bounds.top > bounds.height / 2 ? "after" : "before";
    if (dropAt?.item !== over || dropAt.placement !== placement) {
        clearDropIndicator();
        dropAt = {item: over, placement};
        markDropLine(over, placement === "after");
    }
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = "move";
    }
}

/** @param {DragEvent} event */
function onDrop(event) {
    if (!dragged || !dropAt) {
        return;
    }
    event.preventDefault();
    const items = itemsOf(dragged.list);
    const to = destinationIndex(items.indexOf(dragged.item), items.indexOf(dropAt.item), dropAt.placement);
    const handle = dragged.handle;
    clearDropIndicator();
    requestMove(handle, to);
}

function onDragEnd() {
    clearDropIndicator();
    dragged?.item.classList.remove("is-dragging");
    dragged = null;
}

/**
 * Alt and an arrow key on a focused handle move its rule one place: Left and Up toward the
 * top, Right and Down away from it.
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    if (!event.altKey || !["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(event.key)) {
        return;
    }
    const handle = event.target instanceof HTMLElement && event.target.matches(HANDLE) ? event.target : null;
    const ranked = rankedFrom(handle);
    if (!handle || !ranked) {
        return;
    }
    event.preventDefault();
    const from = itemsOf(ranked.list).indexOf(ranked.item);
    requestMove(handle, from + (event.key === "ArrowLeft" || event.key === "ArrowUp" ? -1 : 1));
}

/**
 * Adds the destination of a move to the request its handle sends.
 * @param {CustomEvent} event
 */
function onConfigRequest(event) {
    const elt = event.detail?.elt;
    if (elt instanceof HTMLElement && elt.dataset.tpbMoveTo !== undefined && event.detail.parameters) {
        event.detail.parameters._to = elt.dataset.tpbMoveTo;
        delete elt.dataset.tpbMoveTo;
    }
}

/** Wires the ranked lists through listeners on the document, so a redrawn section needs nothing rewired. */
export function installTrackPresetRank() {
    document.addEventListener("dragstart", onDragStart);
    document.addEventListener("dragover", onDragOver);
    document.addEventListener("drop", onDrop);
    document.addEventListener("dragend", onDragEnd);
    document.addEventListener("keydown", onKeydown);
    document.addEventListener("htmx:configRequest", /** @type {EventListener} */ (onConfigRequest));
}
