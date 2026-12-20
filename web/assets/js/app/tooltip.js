/**
 * The app's help tooltip and its pinned sibling, the help popover.
 *
 * A native `title` renders after the browser's own delay, in the browser's font, on one
 * unstyled line, never takes keyboard focus and goes away on its own schedule. This module
 * replaces it for help, meaning the prose that says what a control does. Text a reader can
 * see but not read whole, such as a clipped file name, keeps its native `title`, because
 * that is a value rather than help.
 *
 * `data-tooltip` on any element is a hover: one sentence, shown after a short delay, at once
 * on a keyboard focus, gone on leave, blur or Escape. Its lines break as app/tooltip-lines lays
 * them out before it shows: each sentence on a line of its own once the text runs past one line,
 * and never one word alone on a sentence's last line. It sits on the control, on the label
 * that holds it, or on the label beside it, and a focus on the control finds it on any of
 * the three. The focused control is described by it, so a screen reader hears it.
 *
 * `data-help` on a button is the popover form, for help that runs longer than a sentence: the
 * body is the button's next sibling, carrying `data-help-body`, and the button opens a small
 * dialog beside itself. A hover opens it after the delay and leaving closes it, a keyboard
 * focus opens it at once and moving on closes it, and a click pins it open until a second
 * click, an outside click or Escape.
 *
 * Both are placed through app/popover-anchor, so they escape the `overflow: auto` of a modal
 * body instead of being clipped by it, and they flip and clamp at the viewport edges. One
 * element serves every tooltip and one serves every popover, so a page with four hundred
 * icons carries two extra nodes rather than eight hundred.
 *
 * With `development_mode` on, it also reports every native `title` the page draws outside a
 * clipped value, as `watchNativeTitles` says.
 *
 * docs/STYLE_GUIDELINES.md "Help tooltip" is the design.
 */

import {createLogger} from "app/debug";
import {pushLayer} from "app/escape-layers";
import {requestJson} from "app/json-request";
import {describeBy} from "app/option-reason";
import {fixedOriginFor, pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {openMenu} from "app/menu-controller";
import {WIDEST_TOOLTIP, tooltipLines} from "app/tooltip-lines";
import {VALUE_TITLE_MARK} from "app/value-title";

/** How long the pointer rests on a trigger before its tooltip opens, in ms. */
const HOVER_DELAY_MS = 300;

/**
 * How long a hovered help popover waits after the pointer leaves, in ms.
 *
 * The pointer crosses the gap between the icon and the panel on its way to read or select the
 * body, and the panel would close under it without this grace.
 */
const HELP_CLOSE_DELAY_MS = 150;

/** Gap between a trigger and the layer it opens, in px. */
const GAP = 8;

/** Keep this much clearance from the viewport edges, in px. */
const VIEWPORT_MARGIN = 8;

const TOOLTIP_ID = "app-tooltip";

/** The hidden element that holds the help of the focused control, for a screen reader. */
const DESCRIPTION_ID = "app-control-help";

/**
 * --z-overlay rather than --z-popover, because help sits on controls inside a modal, a
 * context dialog and the task monitor, and --z-popover is below --z-modal.
 */
const LAYER_Z_INDEX = "var(--z-overlay)";

/** A confirm dialog outranks --z-overlay, so help on a control inside one rises above it. */
const CONFIRM_LAYER_Z_INDEX = "var(--z-over-confirm)";

/** Where a native title outside a clipped value is reported, as a warning the Events page lists. */
export const NATIVE_TITLE_REPORT_URL = "/settings/events/native-title";

/** The elements that carry a native title without the value mark, which is help in the wrong place. */
const UNMARKED_TITLE = `[title]:not([${VALUE_TITLE_MARK}])`;

/** How many native titles one page reports at most, so a list of a thousand rows sends a few. */
const NATIVE_TITLE_REPORT_LIMIT = 20;

const nativeTitleLog = createLogger("native-title", "Native titles drawn outside a clipped value, in development mode");

/** @type {HTMLElement | null} */
let tooltipEl = null;
/** @type {HTMLElement | null} */
let tooltipTrigger = null;
/** The words the open tooltip was opened with, which a live patch of its trigger may change. */
let tooltipText = "";
/** @type {(() => void) | null} */
let stopTrackingTooltip = null;
/** @type {number | null} */
let hoverTimer = null;
/** The control the description element describes, or null. @type {HTMLElement | null} */
let describedControl = null;
/** Whether the last key or press was a Tab, so a focus on a text field came from the keyboard. */
let tabbed = false;

/** @type {HTMLElement | null} */
let popoverEl = null;
/** @type {HTMLElement | null} */
let popoverTrigger = null;
/** @type {(() => void) | null} */
let stopTrackingPopover = null;
/** Whether a click pinned the open popover. A hovered or focused one is only peeking. */
let helpPinned = false;
/**
 * What opened a peeking popover, so the matching leave closes it.
 * @type {"hover" | "focus" | null}
 */
let helpPeekSource = null;
/** @type {number | null} */
let helpHoverTimer = null;
/** @type {number | null} */
let helpCloseTimer = null;
/** @type {import("app/escape-layers").EscapeLayer|null} */
let helpPeekLayer = null;
/** Whether closeHelp is handing focus back to the trigger, which opens nothing. */
let returningFocus = false;

/** @type {import("app/escape-layers").EscapeLayer|null} */
let tooltipEscapeLayer = null;
/** @type {import("app/menu-controller").MenuHandle|null} */
let helpEscapeLayer = null;

/**
 * Whether a reader types into this control.
 *
 * The input types that are not text entry are the ones a reader activates rather than
 * fills, plus the two other spellings of a button.
 *
 * @param {HTMLElement} el
 * @returns {boolean}
 */
function isTextEntry(el) {
    if (el.isContentEditable) {
        return true;
    }
    if (el.tagName === "TEXTAREA") {
        return true;
    }
    if (el.tagName !== "INPUT") {
        return false;
    }
    const type = /** @type {HTMLInputElement} */ (el).type;

    return !["checkbox", "radio", "button", "submit", "reset"].includes(type);
}

/**
 * Whether this focus is a reader asking for the tooltip.
 *
 * A click focuses the button it pressed, and a tooltip that opens on every click is in the
 * way of the work. `:focus-visible` is the browser's own answer to which focus was a keyboard
 * one. An engine without the selector throws on `matches`, and there the tooltip shows, since
 * a tooltip too often beats a keyboard path with no help at all. Every focus on a text field
 * is `:focus-visible`, so there the Tab key is the answer.
 *
 * @param {HTMLElement} control
 * @returns {boolean}
 */
function focusAsksForHelp(control) {
    if (isTextEntry(control)) {
        return tabbed;
    }
    try {
        return control.matches(":focus-visible");
    } catch {
        return true;
    }
}

/**
 * The element whose tooltip is the help of a focused control: the control itself, a label of
 * it, or an element around it.
 *
 * @param {Element | null} control
 * @returns {HTMLElement | null}
 */
function tooltipFor(control) {
    if (!(control instanceof HTMLElement)) {
        return null;
    }
    if (control.dataset.tooltip) {
        return control;
    }
    const labels = /** @type {{labels?: NodeListOf<HTMLLabelElement> | null}} */ (control).labels || [];
    for (const label of labels) {
        const trigger = /** @type {HTMLElement | null} */ (label.closest("[data-tooltip]"));
        if (trigger) {
            return trigger;
        }
    }

    return /** @type {HTMLElement | null} */ (control.closest("[data-tooltip]"));
}

/**
 * Describes the focused control by its help. The text goes in an element of its own rather
 * than the tooltip, because a focus that opens no tooltip still carries the help.
 *
 * @param {HTMLElement} control
 * @param {string} text
 */
function describeControl(control, text) {
    undescribeControl();
    // Only when it adds something. The help of an icon-only button is the button's own name,
    // and describing an element with its own name reads it out twice.
    if (text === "" || (control.getAttribute("aria-label") || "") === text) {
        return;
    }
    let el = document.getElementById(DESCRIPTION_ID);
    if (el === null) {
        el = document.createElement("div");
        el.id = DESCRIPTION_ID;
        el.hidden = true;
        document.body.appendChild(el);
    }
    el.textContent = text;
    describeBy(control, DESCRIPTION_ID, true);
    describedControl = control;
}

function undescribeControl() {
    if (describedControl) {
        describeBy(describedControl, DESCRIPTION_ID, false);
        describedControl = null;
    }
}

/**
 * The single tooltip element, created on first use.
 * @returns {HTMLElement}
 */
function ensureTooltip() {
    if (tooltipEl && tooltipEl.isConnected) {
        return tooltipEl;
    }
    tooltipEl = document.createElement("div");
    tooltipEl.id = TOOLTIP_ID;
    tooltipEl.className = "tooltip";
    tooltipEl.setAttribute("role", "tooltip");
    tooltipEl.hidden = true;
    document.body.appendChild(tooltipEl);

    return tooltipEl;
}

/** The canvas the tooltip's lines are measured on, made on first use. @type {CanvasRenderingContext2D | null | undefined} */
let measureContext;

/**
 * Breaks the tooltip's text into the lines app/tooltip-lines lays out, and widens the tooltip as
 * far as they need, before it shows. The text is measured on a canvas set to the tooltip's font,
 * which a browser without a canvas does not have, and there the text wraps where the stylesheet's
 * limit falls.
 *
 * @param {HTMLElement} el
 * @param {string} text
 */
function layOutLines(el, text) {
    el.style.maxWidth = "";
    if (measureContext === undefined) {
        measureContext = document.createElement("canvas").getContext("2d");
    }
    const context = measureContext;
    const style = getComputedStyle(el);
    const limit = parseFloat(style.maxWidth);
    if (context === null || !Number.isFinite(limit)) {
        return;
    }
    context.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
    const chrome = ["paddingLeft", "paddingRight", "borderLeftWidth", "borderRightWidth"]
        .reduce((sum, side) => sum + (parseFloat(style[/** @type {"paddingLeft"} */ (side)]) || 0), 0);
    /** @type {Map<string, number>} */
    const widths = new Map();
    const measure = (/** @type {string} */ run) => {
        let width = widths.get(run);
        if (width === undefined) {
            width = context.measureText(run).width;
            widths.set(run, width);
        }
        return width;
    };
    const laid = tooltipLines(text, measure, limit - chrome, WIDEST_TOOLTIP - chrome);
    if (laid === null) {
        return;
    }
    el.textContent = laid.lines.join("\n");
    // A line measured to fit can come out a pixel wider on the page, which would wrap its last
    // word, so the tooltip gets that pixel and one more.
    el.style.maxWidth = `${Math.ceil(laid.width + chrome) + 2}px`;
}

/**
 * Centers an already pinned layer on its trigger and points its arrow at the same midpoint.
 *
 * `pinPopoverToAnchor` aligns left edges, which is right for a menu and wrong for a tooltip:
 * a 280px panel hanging off a 16px icon reads as belonging to whatever is to its right. The
 * recenter is clamped to the viewport, and `--arrow-x` carries the midpoint in the layer's
 * own pixels so the arrow still points at the trigger after the clamp moved the layer.
 *
 * The left offset is counted from the origin the layer's own fixed position resolves against,
 * which is the window for a layer that hangs from the body. A transformed box around the
 * trigger, such as the media panel's Metadata line, holds only the trigger's fixed children,
 * so counted from that box the layer opened that far to the left of its trigger.
 *
 * @param {HTMLElement} trigger
 * @param {HTMLElement} layer
 */
function centerOnTrigger(trigger, layer) {
    const rect = trigger.getBoundingClientRect();
    const origin = fixedOriginFor(layer);
    const width = layer.offsetWidth;
    const midpoint = rect.left + rect.width / 2;

    const left = Math.max(
        VIEWPORT_MARGIN,
        Math.min(midpoint - width / 2, window.innerWidth - width - VIEWPORT_MARGIN),
    );
    layer.style.left = `${Math.round(left - origin.left)}px`;
    layer.style.setProperty("--arrow-x", `${Math.round(midpoint - left)}px`);

    // `pinPopoverToAnchor` opens downwards and flips up when the room below runs out, and it
    // says which it chose by whether it set `top` or `bottom`. The arrow reads that class.
    layer.classList.toggle("is-below", layer.style.top !== "auto" && layer.style.top !== "");
}

/**
 * Pins a layer under its trigger, or over it, and keeps it there while it is open.
 *
 * @param {HTMLElement} trigger
 * @param {HTMLElement} layer
 * @returns {() => void} call to stop tracking
 */
function openLayer(trigger, layer) {
    const options = {
        gap: GAP,
        zIndex: trigger.closest(".confirm-backdrop") ? CONFIRM_LAYER_Z_INDEX : LAYER_Z_INDEX,
        afterPin: () => centerOnTrigger(trigger, layer),
    };
    layer.hidden = false;
    pinPopoverToAnchor(trigger, layer, options);
    centerOnTrigger(trigger, layer);

    return trackAnchor(trigger, layer, options);
}

/**
 * Whether a trigger, the control it labels or one inside it has its popup open. The control
 * already shows what it opened, and the tooltip would cover it.
 *
 * @param {HTMLElement} trigger
 * @returns {boolean}
 */
function popupIsOpen(trigger) {
    const named = trigger instanceof HTMLLabelElement ? trigger.control : null;

    return [trigger, named].some((el) => el?.getAttribute("aria-expanded") === "true")
        || trigger.querySelector('[aria-expanded="true"]') !== null;
}

/**
 * Whether a popover is open on the page, such as the open menu of a combobox. A popover is drawn
 * in the browser's top layer, above every z-index on the page, so a tooltip over one of its
 * options, or over a control beside it such as an icon in the combobox's own field, has to open
 * in the top layer too, or it is drawn under the menu.
 *
 * @param {HTMLElement} trigger
 * @returns {boolean}
 */
function besideOpenPopover(trigger) {
    for (const node of trigger.ownerDocument.querySelectorAll("[popover]")) {
        if (node === tooltipEl) {
            continue;
        }
        try {
            if (node.matches(":popover-open")) {
                return true;
            }
        } catch {
            // A browser without popovers has no top layer to rise above.
            return false;
        }
    }

    return false;
}

/**
 * Shows the tooltip for one trigger, replacing whatever it was showing.
 * @param {HTMLElement} trigger
 */
function showTooltip(trigger) {
    const text = trigger.dataset.tooltip || "";
    if (text === "") {
        return;
    }
    // A swap can take the trigger away while its hover delay runs, and a detached trigger has
    // no place to anchor the panel, which would then hang in the corner of the page.
    if (!trigger.isConnected || popupIsOpen(trigger)) {
        return;
    }
    hideTooltip();

    const el = ensureTooltip();
    el.textContent = text;
    layOutLines(el, text);
    tooltipTrigger = trigger;
    tooltipText = text;

    // A popover opened after the menu is drawn above it, and it must be open before it is
    // placed, because the placement measures it.
    if (besideOpenPopover(trigger) && typeof el.showPopover === "function") {
        el.setAttribute("popover", "manual");
        el.hidden = false;
        el.showPopover();
    }
    stopTrackingTooltip = openLayer(trigger, el);
    el.classList.add("is-visible");
    // The hover tooltip was never asked for, so it may not take a keypress: Escape hides it
    // and goes on to whatever is open underneath.
    tooltipEscapeLayer = pushLayer({element: el, dismiss: hideTooltip, passive: true});
}

function hideTooltip() {
    cancelHover();
    tooltipEscapeLayer?.release();
    tooltipEscapeLayer = null;
    if (stopTrackingTooltip) {
        stopTrackingTooltip();
        stopTrackingTooltip = null;
    }
    tooltipTrigger = null;
    tooltipText = "";
    if (tooltipEl) {
        tooltipEl.classList.remove("is-visible");
        if (tooltipEl.hasAttribute("popover")) {
            tooltipEl.hidePopover?.();
            tooltipEl.removeAttribute("popover");
        }
        tooltipEl.hidden = true;
        unpinPopover(tooltipEl);
    }
}

function cancelHover() {
    if (hoverTimer !== null) {
        window.clearTimeout(hoverTimer);
        hoverTimer = null;
    }
}

/**
 * The body of a help popover, cloned from the hidden element that holds it.
 *
 * The copy lives in the view beside the button rather than in this module, so the copy test
 * reads it where every other string is read. A `<template>` keeps its content off the page
 * entirely; a `hidden` element is the simpler spelling and the one the presenter emits.
 *
 * The body is the button's next sibling and carries `data-help-body`, so nothing has to be
 * named: an id would have to be unique across a page that assembles itself from partials
 * fetched by HTMX out of two worker processes. A `data-help` naming an id still works, for a
 * trigger written by hand.
 *
 * @param {HTMLElement} trigger
 * @returns {DocumentFragment}
 */
function helpBody(trigger) {
    const fragment = document.createDocumentFragment();
    const sibling = trigger.nextElementSibling;
    const source = sibling && sibling.hasAttribute("data-help-body")
        ? sibling
        : document.getElementById(trigger.dataset.help || "");
    if (source instanceof HTMLTemplateElement) {
        fragment.appendChild(source.content.cloneNode(true));

        return fragment;
    }
    if (source) {
        for (const node of Array.from(source.childNodes)) {
            fragment.appendChild(node.cloneNode(true));
        }
    }

    return fragment;
}

/**
 * Writes what a trigger says into its popover, and marks the trigger as open.
 *
 * A live update can patch the trigger in place while its popover is open, with another title,
 * another body, and the closed state the server draws, so the swap handler calls this again. The
 * panel and its close button stay the same elements, so the focus inside it stays where it is.
 *
 * @param {HTMLElement} panel
 * @param {HTMLElement} trigger
 */
function writeHelp(panel, trigger) {
    const heading = trigger.dataset.helpTitle || "Help";
    panel.setAttribute("aria-label", heading);
    const title = panel.querySelector(".help-popover__title");
    if (title) {title.textContent = heading;}
    const body = panel.querySelector(".help-popover__body");
    const words = helpBody(trigger);
    // A body that says the same keeps its elements, so a selection or a link in it keeps its place.
    if (body && !sameContent(body, words)) {body.replaceChildren(...words.childNodes);}
    trigger.setAttribute("aria-expanded", "true");
}

/**
 * Whether an element holds exactly the nodes of a fragment.
 *
 * @param {Element} element
 * @param {DocumentFragment} fragment
 * @returns {boolean}
 */
function sameContent(element, fragment) {
    return element.childNodes.length === fragment.childNodes.length
        && Array.from(element.childNodes).every((node, index) => node.isEqualNode(fragment.childNodes[index]));
}

/**
 * Opens the help popover for one trigger, pinned by a click or peeking on a hover or a focus.
 *
 * @param {HTMLElement} trigger
 * @param {"click" | "hover" | "focus"} source what asked for it
 */
function openHelp(trigger, source = "click") {
    closeHelp();
    hideTooltip();

    popoverEl = document.createElement("div");
    popoverEl.className = "help-popover";
    popoverEl.setAttribute("role", "dialog");
    popoverEl.innerHTML = '<div class="help-popover__head">'
        + '<span class="help-popover__title"></span>'
        + '<button type="button" class="help-popover__close" aria-label="Dismiss">&times;</button>'
        + "</div>"
        + '<div class="help-popover__body"></div>';
    writeHelp(popoverEl, trigger);

    document.body.appendChild(popoverEl);
    popoverTrigger = trigger;
    stopTrackingPopover = openLayer(trigger, popoverEl);
    if (source !== "click") {
        // A peek was never asked for, so it takes no other menu down with it and no keypress:
        // Escape closes it and goes on to whatever is open underneath, as the tooltip's does.
        helpPeekSource = source;
        helpPeekLayer = pushLayer({element: popoverEl, dismiss: closeHelp, passive: true});

        return;
    }
    pinHelp();
}

/**
 * Pins the open popover, so only a second click, an outside click or Escape closes it.
 */
function pinHelp() {
    if (popoverEl === null || popoverTrigger === null || helpPinned) {
        return;
    }
    cancelHelpClose();
    helpPeekLayer?.release();
    helpPeekLayer = null;
    helpPeekSource = null;
    helpPinned = true;
    // Help someone asked for is a popover under the menu controller, so opening another menu
    // closes it, a click outside it closes it, and Escape inside a dialog closes the help alone.
    helpEscapeLayer = openMenu({element: popoverEl, anchor: popoverTrigger, dismiss: closeHelp});

    // It says `role="dialog"`, so a reader has to be able to get into it. It hangs off `body`
    // rather than beside its trigger, to escape a modal body's overflow clip, so Tab from the
    // trigger goes to the next control on the page instead. There is no focus trap, because
    // the panel holds a heading, a sentence and one button.
    const close = popoverEl.querySelector(".help-popover__close");
    if (close instanceof HTMLElement) {
        close.focus();
    }
}

function cancelHelpHover() {
    if (helpHoverTimer !== null) {
        window.clearTimeout(helpHoverTimer);
        helpHoverTimer = null;
    }
}

function cancelHelpClose() {
    if (helpCloseTimer !== null) {
        window.clearTimeout(helpCloseTimer);
        helpCloseTimer = null;
    }
}

/** Closes a peeking popover once the pointer has been gone for the grace period. */
function scheduleHelpClose() {
    cancelHelpClose();
    helpCloseTimer = window.setTimeout(() => {
        helpCloseTimer = null;
        if (!helpPinned) {
            closeHelp();
        }
    }, HELP_CLOSE_DELAY_MS);
}

/**
 * Whether a node is the open popover's trigger or inside the panel.
 * @param {Node | null} node
 * @returns {boolean}
 */
function insideOpenHelp(node) {
    if (node === null) {
        return false;
    }

    return (popoverTrigger !== null && popoverTrigger.contains(node))
        || (popoverEl !== null && popoverEl.contains(node));
}

function closeHelp() {
    cancelHelpHover();
    cancelHelpClose();
    helpEscapeLayer?.release();
    helpEscapeLayer = null;
    helpPeekLayer?.release();
    helpPeekLayer = null;
    helpPeekSource = null;
    helpPinned = false;
    if (stopTrackingPopover) {
        stopTrackingPopover();
        stopTrackingPopover = null;
    }
    // Only when the reader is inside the panel that is going away. Clicking elsewhere on the
    // page closes the popover too, and pulling focus back to the icon would take the reader
    // away from what they just pressed.
    const returnFocus = popoverEl !== null
        && popoverTrigger !== null
        && popoverTrigger.isConnected
        && document.activeElement instanceof Node
        && popoverEl.contains(document.activeElement);
    const trigger = popoverTrigger;

    if (popoverTrigger) {
        popoverTrigger.setAttribute("aria-expanded", "false");
        popoverTrigger = null;
    }
    if (popoverEl) {
        popoverEl.remove();
        popoverEl = null;
    }
    if (returnFocus && trigger) {
        // The focus this hands back is not a reader asking for help. After an Escape the
        // browser counts it as a keyboard focus, and the popover would open again at once.
        returningFocus = true;
        try {
            trigger.focus();
        } finally {
            returningFocus = false;
        }
    }
}

/**
 * Installs the delegated listeners, once.
 *
 * Delegation rather than a listener per icon: the settings pages alone render hundreds of
 * these, they arrive and leave with every HTMX swap, and a per-element listener would have
 * to be reinstalled on each one.
 */
export function initTooltips() {
    watchNativeTitles();
    document.addEventListener("mouseover", (event) => {
        // A trigger that was swapped away while it was hovered never sends a `mouseout`, and
        // `trackAnchor` gives up repositioning a detached anchor rather than hiding what it
        // was tracking, so the panel would hang over the new content until something else
        // opened one.
        if (tooltipTrigger && !tooltipTrigger.isConnected) {
            hideTooltip();
        }
        const target = event.target instanceof Element ? event.target : null;
        if (hoverHelp(target)) {
            return;
        }
        const trigger = /** @type {HTMLElement | null} */ (target ? target.closest("[data-tooltip]") : null);
        if (!trigger || trigger === tooltipTrigger) {
            return;
        }
        cancelHover();
        hoverTimer = window.setTimeout(() => {
            hoverTimer = null;
            showTooltip(trigger);
        }, HOVER_DELAY_MS);
    });

    document.addEventListener("mouseout", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const to = event.relatedTarget instanceof Element ? event.relatedTarget : null;
        leaveHelp(target, to);
        const trigger = /** @type {HTMLElement | null} */ (target ? target.closest("[data-tooltip]") : null);
        if (!trigger) {
            return;
        }
        if (to && trigger.contains(to)) {
            return;
        }
        hideTooltip();
    });

    // A keyboard focus shows at once. A reader who tabbed to the control asked for it, and a
    // delay on a keyboard path is a pause with nothing to show for it. A mouse focus is the
    // click that reader just made, which asked for the control and not for the help.
    document.addEventListener("focusin", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        focusHelp(target);
        const icon = target ? target.closest("[data-help]") : null;
        if (icon instanceof HTMLElement) {
            describeControl(icon, helpBody(icon).textContent || "");
        }
        const trigger = tooltipFor(target);
        if (trigger) {
            describeControl(/** @type {HTMLElement} */ (target), trigger.dataset.tooltip || "");
        }
        if (trigger && focusAsksForHelp(/** @type {HTMLElement} */ (target))) {
            showTooltip(trigger);

            return;
        }
        hideTooltip();
    });

    document.addEventListener("focusout", (event) => {
        if (helpPeekSource === "focus") {
            const to = event.relatedTarget instanceof Node ? event.relatedTarget : null;
            if (!insideOpenHelp(to)) {
                closeHelp();
            }
        }
        undescribeControl();
        hideTooltip();
    });

    // Typing is the work the caret is there for, and the panel would hang over the next field.
    document.addEventListener("keydown", (event) => {
        tabbed = event.key === "Tab";
        const typing = !["Tab", "Shift", "Control", "Alt", "Meta"].includes(event.key)
            && event.target instanceof HTMLElement && isTextEntry(event.target);
        if (typing) {
            hideTooltip();
        }
    }, true);
    document.addEventListener("pointerdown", () => {
        tabbed = false;
    }, true);

    // A swap that takes a trigger away takes its help with it. The tooltip has the mouseover
    // guard above as well, because a pointer that never moves again sends no event; a pinned
    // popover has no such guard, so this is the only path that can find it orphaned.
    document.addEventListener("htmx:afterSwap", () => {
        // A live update patches its region in place, so a trigger can stay in the page with
        // another tooltip, and the open one would go on saying the old words.
        if (tooltipTrigger && (!tooltipTrigger.isConnected || (tooltipTrigger.dataset.tooltip || "") !== tooltipText)) {
            hideTooltip();
        }
        if (popoverTrigger && !popoverTrigger.isConnected) {
            closeHelp();
        } else if (popoverTrigger && popoverEl) {
            writeHelp(popoverEl, popoverTrigger);
        }
        if (describedControl && !describedControl.isConnected) {
            undescribeControl();
        }
    });

    // HTMX keeps a copy of the page for Back and Forward just before a link it follows pushes a
    // new address, and the tooltip and the popover live in that page, so help open on the link
    // that was clicked would come back open with the page, over a control nobody points at.
    document.addEventListener("htmx:beforeHistorySave", () => {
        hideTooltip();
        closeHelp();
        undescribeControl();
    });

    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const trigger = /** @type {HTMLElement | null} */ (target ? target.closest("[data-help]") : null);
        if (trigger) {
            cancelHelpHover();
            if (trigger !== popoverTrigger) {
                openHelp(trigger);
            } else if (helpPinned) {
                closeHelp();
            } else {
                pinHelp();
            }

            return;
        }
        if (target?.closest(".help-popover__close")) {
            closeHelp();
        }
    });
}

/**
 * Starts or keeps a hovered help popover, and reports whether the pointer is on one.
 *
 * @param {Element | null} target
 * @returns {boolean} true when the pointer is on a popover trigger or inside the open panel
 */
function hoverHelp(target) {
    if (target === null) {
        return false;
    }
    if (popoverEl !== null && popoverEl.contains(target)) {
        cancelHelpClose();

        return true;
    }
    const trigger = /** @type {HTMLElement | null} */ (target.closest("[data-help]"));
    if (trigger === null) {
        return false;
    }
    if (trigger === popoverTrigger) {
        cancelHelpClose();

        return true;
    }
    if (helpPinned || helpHoverTimer !== null) {
        return true;
    }
    helpHoverTimer = window.setTimeout(() => {
        helpHoverTimer = null;
        if (trigger.isConnected && !helpPinned) {
            openHelp(trigger, "hover");
        }
    }, HOVER_DELAY_MS);

    return true;
}

/**
 * Drops a pending hover, and closes a hovered popover once the pointer has left both its
 * trigger and its panel.
 *
 * @param {Element | null} from
 * @param {Element | null} to
 */
function leaveHelp(from, to) {
    if (from === null) {
        return;
    }
    const trigger = from.closest("[data-help]");
    if (trigger !== null && !(to !== null && trigger.contains(to))) {
        cancelHelpHover();
    }
    if (popoverEl === null || helpPinned || helpPeekSource !== "hover") {
        return;
    }
    if (!insideOpenHelp(from) || insideOpenHelp(to)) {
        return;
    }
    scheduleHelpClose();
}

/**
 * Opens a popover on a keyboard focus of its trigger, and closes a peeking one when the focus
 * lands anywhere else.
 *
 * @param {Element | null} target
 */
function focusHelp(target) {
    const trigger = /** @type {HTMLElement | null} */ (target ? target.closest("[data-help]") : null);
    if (returningFocus) {
        return;
    }
    if (trigger !== null && trigger !== popoverTrigger && !helpPinned && focusAsksForHelp(trigger)) {
        openHelp(trigger, "focus");

        return;
    }
    if (popoverEl !== null && !helpPinned && !insideOpenHelp(target)) {
        closeHelp();
    }
}

/**
 * Reports each native `title` the page draws outside a clipped value, while development mode
 * is on.
 *
 * A source scan cannot read a title built at run time from a server message or a provider's
 * text, so this looks where the page puts one. Each element that carries a `title` without the
 * mark app/value-title writes is logged as a console error and sent to the server, which records
 * it as a warning the Events page lists, so a browser check sees it. An element is reported once,
 * and a page reports a few at most. Without development mode nothing is watched, so a shipped
 * page pays nothing.
 *
 * @param {ParentNode} [root]
 * @returns {() => void} call to stop watching
 */
export function watchNativeTitles(root = document) {
    if (document.body?.dataset.developmentMode === undefined) {
        return () => {};
    }
    /** @type {WeakSet<Element>} */
    const reported = new WeakSet();
    let sent = 0;

    /** @param {Element} element */
    const report = (element) => {
        if (reported.has(element) || sent >= NATIVE_TITLE_REPORT_LIMIT || element.hasAttribute(VALUE_TITLE_MARK)) {
            return;
        }
        reported.add(element);
        sent += 1;
        const html = element.outerHTML;
        const tag = html.slice(0, html.indexOf(">") + 1);
        nativeTitleLog.error("A native title outside a clipped value. Help belongs in a data-tooltip, and a clipped value's title in app/value-title.", element);
        void requestJson(NATIVE_TITLE_REPORT_URL, {json: {page: window.location.pathname, element: tag}});
    };
    /** @param {Element} element */
    const scan = (element) => {
        if (element.matches(UNMARKED_TITLE)) {
            report(element);
        }
        element.querySelectorAll(UNMARKED_TITLE).forEach(report);
    };

    root.querySelectorAll(UNMARKED_TITLE).forEach(report);
    const observer = new MutationObserver((records) => {
        for (const record of records) {
            if (record.type === "attributes" && record.target instanceof Element) {
                scan(record.target);
            }
            record.addedNodes.forEach((node) => {
                if (node instanceof Element) {
                    scan(node);
                }
            });
        }
    });
    observer.observe(root, {subtree: true, childList: true, attributes: true, attributeFilter: ["title", VALUE_TITLE_MARK]});

    return () => observer.disconnect();
}

/** The open state, for a test and for a module that has to know. */
export function tooltipIsOpen() {
    return tooltipTrigger !== null;
}

/** The trigger whose help popover is open, or null. */
export function openHelpTrigger() {
    return popoverTrigger;
}
