/**
 * The shared edge-resize and header-drag behavior of the large modals, and what the task log
 * does when it lands.
 *
 * The interaction is delegated from `document`, so it covers a dialog HTMX inserts later. The
 * selector below excludes the small forms, the confirms and the full-screen viewers.
 */

const INTERACTIVE_MODAL_SELECTOR = [
    ".modal-content.modal-size--lg",
    ".modal-content.modal-size--standard",
    ".modal-content.modal-size--builder",
    ".modal-content.modal-size--wide",
    ".modal-content.modal-size--elastic",
].join(", ");
const DRAG_HEADER_SELECTOR = ".modal-header";
/** The header's layout boxes, which are empty space wherever their contents leave room. */
const DRAG_SURFACE_SELECTOR = ".modal-header, .modal-header__main, .modal-header__actions, .modal-header__toolbar, .modal-art__id";
const INTERACTIVE_CONTROL_SELECTOR = "button, a, input, select, textarea, [contenteditable], [data-modal-no-drag]";
const POPOVER_SELECTOR = ".menu, .color-popover";
const EDGE_ZONE = 7;
const VIEWPORT_GUTTER = 16;
const MIN_WIDTH = 480;
const MIN_HEIGHT = 300;
const MIN_HORIZONTAL_VISIBLE = 160;

/** @type {WeakMap<HTMLElement, {x: number, y: number}>} */
const modalOffsets = new WeakMap();

/** @typedef {{type: "resize", modal: HTMLElement, edge: string, startX: number, startY: number, width: number, height: number} | {type: "drag", modal: HTMLElement, startX: number, startY: number, offsetX: number, offsetY: number, baseLeft: number, baseTop: number, width: number, height: number, headerHeight: number}} ModalInteraction */

/** @type {ModalInteraction | null} */
let activeInteraction = null;
/** @type {HTMLElement | null} */
let hoveredModal = null;
let installed = false;

/** Installs the delegated modal interactions. Calling it again is safe. */
export function initModalInteractions() {
    if (installed) {
        return;
    }

    installed = true;
    document.addEventListener("mousemove", onMouseMove);
    document.addEventListener("mousedown", onMouseDown, true);
    document.addEventListener("mouseup", finishInteraction);
    document.addEventListener("dblclick", onDoubleClick, true);
    window.addEventListener("blur", finishInteraction);
}

/** Removes the delegated listeners and clears the transient state. The tests use it. */
export function destroyModalInteractions() {
    if (!installed) {
        return;
    }

    installed = false;
    document.removeEventListener("mousemove", onMouseMove);
    document.removeEventListener("mousedown", onMouseDown, true);
    document.removeEventListener("mouseup", finishInteraction);
    document.removeEventListener("dblclick", onDoubleClick, true);
    window.removeEventListener("blur", finishInteraction);
    finishInteraction();
    clearHoveredModal();
}

/** @param {MouseEvent} event */
function onMouseMove(event) {
    if (activeInteraction?.type === "resize") {
        resizeModal(event, activeInteraction);
        return;
    }
    if (activeInteraction?.type === "drag") {
        dragModal(event, activeInteraction);
        return;
    }

    if (event.target instanceof Element && event.target.closest(POPOVER_SELECTOR)) {
        clearHoveredModal();
        return;
    }

    const modal = interactiveModalFromTarget(event.target);
    if (!modal) {
        clearHoveredModal();
        return;
    }

    const edge = edgeAtPoint(modal.getBoundingClientRect(), event.clientX, event.clientY);
    setHoveredEdge(modal, edge);
}

/** @param {MouseEvent} event */
function onMouseDown(event) {
    if (event.button !== 0) {
        return;
    }

    if (event.target instanceof Element && event.target.closest(POPOVER_SELECTOR)) {
        return;
    }

    const modal = interactiveModalFromTarget(event.target);
    if (!modal) {
        return;
    }

    const rect = modal.getBoundingClientRect();
    const edge = edgeAtPoint(rect, event.clientX, event.clientY);
    if (edge !== "") {
        event.preventDefault();
        event.stopPropagation();
        setHoveredEdge(modal, edge);
        activeInteraction = {
            type: "resize",
            modal,
            edge,
            startX: event.clientX,
            startY: event.clientY,
            width: rect.width,
            height: rect.height,
        };
        document.body.classList.add("is-modal-resizing");
        document.body.style.setProperty("--modal-resize-cursor", cursorForEdge(edge));
        return;
    }

    const target = event.target instanceof Element ? event.target : null;
    const header = dragHeaderAt(target, modal);
    if (!header) {
        return;
    }

    event.preventDefault();
    const offset = modalOffsets.get(modal) || {x: 0, y: 0};
    activeInteraction = {
        type: "drag",
        modal,
        startX: event.clientX,
        startY: event.clientY,
        offsetX: offset.x,
        offsetY: offset.y,
        baseLeft: rect.left - offset.x,
        baseTop: rect.top - offset.y,
        width: rect.width,
        height: rect.height,
        headerHeight: header.getBoundingClientRect().height || 48,
    };
    document.body.classList.add("is-modal-dragging");
}

/** @param {MouseEvent} event @param {Extract<ModalInteraction, {type: "resize"}>} interaction */
function resizeModal(event, interaction) {
    if (!interaction.modal.isConnected) {
        finishInteraction();
        return;
    }

    const horizontalDelta = event.clientX - interaction.startX;
    const verticalDelta = event.clientY - interaction.startY;
    const maxWidth = Math.max(0, window.innerWidth - (2 * VIEWPORT_GUTTER));
    const maxHeight = Math.max(0, window.innerHeight - (2 * VIEWPORT_GUTTER));

    if (interaction.edge.includes("e") || interaction.edge.includes("w")) {
        const direction = interaction.edge.includes("e") ? 1 : -1;
        const minimum = Math.min(MIN_WIDTH, maxWidth);
        const width = clamp(interaction.width + (2 * horizontalDelta * direction), minimum, maxWidth);
        interaction.modal.style.width = String(width) + "px";
        interaction.modal.style.minWidth = "0";
        interaction.modal.style.maxWidth = "none";
    }

    if (interaction.edge.includes("n") || interaction.edge.includes("s")) {
        const direction = interaction.edge.includes("s") ? 1 : -1;
        const minimum = Math.min(MIN_HEIGHT, maxHeight);
        const height = clamp(interaction.height + (2 * verticalDelta * direction), minimum, maxHeight);
        interaction.modal.style.height = String(height) + "px";
        interaction.modal.style.minHeight = "0";
        interaction.modal.style.maxHeight = "none";
    }
}

/** @param {MouseEvent} event @param {Extract<ModalInteraction, {type: "drag"}>} interaction */
function dragModal(event, interaction) {
    if (!interaction.modal.isConnected) {
        finishInteraction();
        return;
    }

    const desiredX = interaction.offsetX + event.clientX - interaction.startX;
    const desiredY = interaction.offsetY + event.clientY - interaction.startY;
    const modalCenterX = interaction.baseLeft + (interaction.width / 2);
    const modalCenterY = interaction.baseTop + (interaction.height / 2);
    const horizontalVisible = Math.min(MIN_HORIZONTAL_VISIBLE, window.innerWidth / 2);
    const centeredMinimumWidth = Math.max(0, Math.min(MIN_WIDTH, window.innerWidth - (2 * VIEWPORT_GUTTER)));
    const centeredMinimumHeight = Math.max(0, Math.min(MIN_HEIGHT, window.innerHeight - (2 * VIEWPORT_GUTTER)));
    const minX = Math.max(
        horizontalVisible - (interaction.baseLeft + interaction.width),
        VIEWPORT_GUTTER + (centeredMinimumWidth / 2) - modalCenterX,
    );
    const maxX = Math.min(
        window.innerWidth - horizontalVisible - interaction.baseLeft,
        window.innerWidth - VIEWPORT_GUTTER - (centeredMinimumWidth / 2) - modalCenterX,
    );
    const minY = Math.max(
        VIEWPORT_GUTTER - interaction.baseTop,
        VIEWPORT_GUTTER + (centeredMinimumHeight / 2) - modalCenterY,
    );
    const maxY = Math.min(
        window.innerHeight - VIEWPORT_GUTTER - interaction.headerHeight - interaction.baseTop,
        window.innerHeight - VIEWPORT_GUTTER - (centeredMinimumHeight / 2) - modalCenterY,
    );
    const x = clamp(desiredX, minX, maxX);
    const y = clamp(desiredY, minY, maxY);

    setModalOffset(interaction.modal, x, y);
}

/** @param {MouseEvent} event */
function onDoubleClick(event) {
    const modal = interactiveModalFromTarget(event.target);
    const target = event.target instanceof Element ? event.target : null;
    if (!modal || !dragHeaderAt(target, modal)) {
        return;
    }

    setModalOffset(modal, 0, 0);
}

/**
 * The header a press at `target` drags, or null.
 *
 * Only the header's empty space drags, so a press on the title, on other words in the header
 * or on a control starts a text selection or the control's own behavior instead.
 *
 * @param {Element | null} target
 * @param {HTMLElement} modal
 * @returns {Element | null}
 */
function dragHeaderAt(target, modal) {
    const header = target?.closest(DRAG_HEADER_SELECTOR) ?? null;
    if (!target || !header || header.closest(INTERACTIVE_MODAL_SELECTOR) !== modal || target.closest(INTERACTIVE_CONTROL_SELECTOR)) {
        return null;
    }
    return target.matches(DRAG_SURFACE_SELECTOR) && target.closest(DRAG_HEADER_SELECTOR) === header ? header : null;
}

function finishInteraction() {
    activeInteraction = null;
    document.body.classList.remove("is-modal-resizing", "is-modal-dragging");
    document.body.style.removeProperty("--modal-resize-cursor");
}

/** @param {HTMLElement} modal @param {number} x @param {number} y */
function setModalOffset(modal, x, y) {
    modalOffsets.set(modal, {x, y});
    modal.style.left = String(x) + "px";
    modal.style.top = String(y) + "px";
    modal.classList.toggle("is-modal-moved", x !== 0 || y !== 0);

    // Notify fixed-positioned overlays (combobox menus, color popovers) that
    // their trigger moved so they can stay pinned during the drag. Deliberately
    // use relative left/top offsets rather than transform/translate: transforms
    // make the modal a containing block and cause its overflow shell to clip
    // every fixed-positioned menu and tooltip until the page is refreshed.
    window.dispatchEvent(new CustomEvent("modaloffsetchange", {detail: {modal}}));
}

/** @param {EventTarget | null} target @returns {HTMLElement | null} */
function interactiveModalFromTarget(target) {
    if (!(target instanceof Element)) {
        return null;
    }
    const modal = target.closest(INTERACTIVE_MODAL_SELECTOR);
    return modal instanceof HTMLElement ? modal : null;
}

/** @param {DOMRect | {top: number, right: number, bottom: number, left: number}} rect @param {number} x @param {number} y */
function edgeAtPoint(rect, x, y) {
    if (x < rect.left || x > rect.right || y < rect.top || y > rect.bottom) {
        return "";
    }
    const north = y - rect.top <= EDGE_ZONE;
    const south = rect.bottom - y <= EDGE_ZONE;
    const west = x - rect.left <= EDGE_ZONE;
    const east = rect.right - x <= EDGE_ZONE;

    if (north && west) {
        return "nw";
    }
    if (north && east) {
        return "ne";
    }
    if (south && west) {
        return "sw";
    }
    if (south && east) {
        return "se";
    }
    if (north) {
        return "n";
    }
    if (south) {
        return "s";
    }
    if (west) {
        return "w";
    }
    if (east) {
        return "e";
    }
    return "";
}

/** @param {HTMLElement} modal @param {string} edge */
function setHoveredEdge(modal, edge) {
    if (hoveredModal && hoveredModal !== modal) {
        hoveredModal.removeAttribute("data-modal-resize-edge");
    }
    hoveredModal = modal;
    if (edge === "") {
        modal.removeAttribute("data-modal-resize-edge");
        return;
    }
    modal.dataset.modalResizeEdge = edge;
}

function clearHoveredModal() {
    hoveredModal?.removeAttribute("data-modal-resize-edge");
    hoveredModal = null;
}

/** @param {string} edge */
function cursorForEdge(edge) {
    if (edge === "n" || edge === "s") {
        return "ns-resize";
    }
    if (edge === "e" || edge === "w") {
        return "ew-resize";
    }
    if (edge === "ne" || edge === "sw") {
        return "nesw-resize";
    }
    return "nwse-resize";
}

/** @param {number} value @param {number} minimum @param {number} maximum */
function clamp(value, minimum, maximum) {
    return Math.min(Math.max(value, minimum), Math.max(minimum, maximum));
}
