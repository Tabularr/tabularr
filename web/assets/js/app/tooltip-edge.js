/**
 * Edge-aware tooltip positioning for the library panel's chips.
 *
 * The CSS centers a tooltip on its chip, and a chip near the viewport's edge then overflows
 * it. This module sets the horizontal position on a hover or a click, so the tooltip stays
 * inside the viewport with an 8px margin.
 *
 * Before it measures, it holds the last two words of each text in the tooltip together, as
 * app/tooltip-lines says, so a value that wraps in a table cell never leaves one word alone on its
 * last line.
 */
import {registerPageInit} from "app/page-init";
import {openMenu} from "app/menu-controller";
import {glueLastWords} from "app/tooltip-lines";

const MARGIN = 8;
let documentListenersBound = false;

/**
 * Holds the last two words of each text in a tooltip together. Holding them again changes nothing,
 * so a tooltip whose content a swap replaced gets its new texts held on the next hover.
 *
 * @param {HTMLElement} tooltip
 */
export function glueTooltipTexts(tooltip) {
    const walker = document.createTreeWalker(tooltip, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
        const text = node.nodeValue ?? "";
        const glued = glueLastWords(text);
        if (glued !== text) {
            node.nodeValue = glued;
        }
    }
}

/**
 * @param {HTMLElement} chip  the .chip-tooltip-host element
 */
function repositionTooltip(chip) {
    const tooltip = /** @type {HTMLElement|null} */ (chip.querySelector(":scope > .chip-tooltip"));
    if (!tooltip) {
        return;
    }
    glueTooltipTexts(tooltip);

    const chipRect = chip.getBoundingClientRect();
    // Make the tooltip visible, so it can be measured.
    const prevVisibility = tooltip.style.visibility;
    const prevOpacity = tooltip.style.opacity;
    tooltip.style.visibility = "hidden";
    tooltip.style.opacity = "0";
    // Remove the inline left and transform a previous hover set, so offsetWidth reports the
    // size the CSS gives it.
    tooltip.style.left = "";
    tooltip.style.transform = "";
    tooltip.style.maxHeight = "";
    const tooltipWidth = tooltip.offsetWidth;
    tooltip.style.visibility = prevVisibility;
    tooltip.style.opacity = prevOpacity;

    if (tooltipWidth === 0) {
        return;
    }

    const viewportW = document.documentElement.clientWidth;
    const viewportH = document.documentElement.clientHeight;

    // The tooltip is centered on the chip.
    const desiredLeft = chipRect.left + chipRect.width / 2 - tooltipWidth / 2;

    // Clamp it to the viewport.
    const minLeft = MARGIN;
    const maxLeft = viewportW - tooltipWidth - MARGIN;
    const clampedLeft = Math.max(minLeft, Math.min(maxLeft, desiredLeft));

    // The pixel offset from the chip's left edge.
    const offsetFromChip = clampedLeft - chipRect.left;

    tooltip.style.left = offsetFromChip + "px";
    // The clamped pixel offset replaces translateX; keep the visible Y/scale state.
    tooltip.style.transform = "translateY(0) scale(1)";
    const tooltipTop = tooltip.getBoundingClientRect().top;
    tooltip.style.maxHeight = Math.max(MARGIN, viewportH - tooltipTop - MARGIN) + "px";
}

/**
 * Reset a tooltip back to CSS defaults.
 * @param {HTMLElement} chip
 */
function resetTooltip(chip) {
    const tooltip = /** @type {HTMLElement|null} */ (chip.querySelector(":scope > .chip-tooltip"));
    if (!tooltip) {
        return;
    }
    tooltip.style.left = "";
    tooltip.style.transform = "";
    tooltip.style.maxHeight = "";
}

/** @type {WeakMap<HTMLElement, import("app/menu-controller").MenuHandle>} */
const escapeLayers = new WeakMap();

/**
 * Set whether a chip's tooltip is pinned open.
 * @param {HTMLElement} chip
 * @param {boolean} open
 */
function setTooltipOpen(chip, open) {
    const tooltip = /** @type {HTMLElement|null} */ (chip.querySelector(":scope > .chip-tooltip"));
    if (!tooltip) {
        return;
    }

    chip.classList.toggle("is-open", open);
    chip.setAttribute("aria-expanded", open ? "true" : "false");
    tooltip.setAttribute("aria-hidden", open ? "false" : "true");

    escapeLayers.get(chip)?.release();
    escapeLayers.delete(chip);
    if (open) {
        // A pinned tooltip is a popover under the menu controller, so opening another menu or
        // a click outside its chip closes it. Escape closes it and leaves focus on its chip.
        escapeLayers.set(chip, openMenu({element: tooltip, anchor: chip, dismiss: () => setTooltipOpen(chip, false), returnFocus: chip}));
        repositionTooltip(chip);
        return;
    }
    resetTooltip(chip);
}

/**
 * Re-clamp every pinned tooltip against the current viewport.
 *
 * repositionTooltip() bakes the viewport size into two inline values: a pixel
 * `left` offset and a `max-height` measured from the tooltip's top down to the
 * viewport bottom. A pinned tooltip survives a window resize, so both go stale
 * the moment the window changes size. A popup opened in a tall window keeps
 * its old height and hangs past the new viewport bottom, and one opened in a
 * wide window keeps its old offset and runs off the side. The overflow is
 * unreachable either way: the tooltip is absolutely positioned, so the page
 * cannot scroll to it.
 */
function repositionPinnedTooltips() {
    document.querySelectorAll(".chip-tooltip-host.is-open").forEach((element) => {
        repositionTooltip(/** @type {HTMLElement} */ (element));
    });
}

/**
 * Close every pinned tooltip except an optional chip.
 * @param {HTMLElement|null} except
 */
function closePinnedTooltips(except = null) {
    document.querySelectorAll(".chip-tooltip-host.is-open").forEach((element) => {
        const chip = /** @type {HTMLElement} */ (element);
        if (chip !== except) {
            setTooltipOpen(chip, false);
        }
    });
}

/**
 * Attach hover, click, and keyboard listeners to a single chip.
 * @param {HTMLElement} chip
 */
function attachToChip(chip) {
    if (chip.dataset.tooltipEdge) {
        return;
    } // already attached
    chip.dataset.tooltipEdge = "1";
    chip.setAttribute("tabindex", "0");
    chip.setAttribute("aria-expanded", chip.classList.contains("is-open") ? "true" : "false");
    chip.addEventListener("mouseenter", () => repositionTooltip(chip));
    chip.addEventListener("mouseleave", () => {
        if (!chip.classList.contains("is-open")) {
            resetTooltip(chip);
        }
    });
    chip.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;

        // Links and controls inside the popup keep their native click and bubble to
        // delegated handlers such as temp-filter.js. Media-row handlers already ignore them.
        if (target?.closest("a, button, input, select, textarea")) {
            return;
        }

        event.stopPropagation();
        if (target?.closest(".chip-tooltip")) {
            return;
        }

        const shouldOpen = !chip.classList.contains("is-open");
        closePinnedTooltips(chip);
        setTooltipOpen(chip, shouldOpen);
    });
    chip.addEventListener("keydown", (event) => {
        if (event.key !== "Enter" && event.key !== " ") {
            return;
        }
        if (event.target instanceof Element && event.target.closest("a, button, input, select, textarea")) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const shouldOpen = !chip.classList.contains("is-open");
        closePinnedTooltips(chip);
        setTooltipOpen(chip, shouldOpen);
    });
}

/**
 * Scan the DOM for .chip-tooltip-host and attach listeners.
 */
function scanAndAttach() {
    document.querySelectorAll(".chip-tooltip-host").forEach(chip => attachToChip(/** @type {HTMLElement} */ (chip)));
}

/**
 * Page-scoped init for the Media Table page.
 */
export function initTooltipChips() {
    scanAndAttach();
    if (documentListenersBound) {
        return;
    }

    documentListenersBound = true;
    // Re-scan after HTMX swaps (e.g. library panel reload).
    document.addEventListener("htmx:afterSettle", scanAndAttach);
    window.addEventListener("resize", repositionPinnedTooltips);
}

registerPageInit("media-table", initTooltipChips);
