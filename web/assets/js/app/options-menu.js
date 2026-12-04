/**
 * The open and close behavior every quick options menu shares.
 *
 * An options menu is a non-modal popover of switches. It opens under its button or at the
 * pointer, and it closes on a second press of the button, a click outside it and Escape.
 */

import {focusedOpener} from "app/escape-layers";
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";

/** Keep this much clearance from the window's edges, in px, as app/popover-anchor does. */
const VIEWPORT_MARGIN = 8;

/** The smallest height, in px, a menu that scrolls inside itself keeps. */
const MIN_SCROLL_HEIGHT = 120;

/**
 * @typedef {object} OptionsMenuSpec
 * @property {() => HTMLElement|null} menu the menu, looked up on every use
 * @property {() => HTMLElement|null} button the button that opens it, looked up on every use,
 *     because an HTMX swap can replace the button while the menu stays open
 * @property {() => void} syncMenuState brings the rows up to date before the menu shows
 * @property {boolean} [below] opens the menu under its button and under the pointer always,
 *     and lets it scroll inside itself when it is taller than the room there, so it never
 *     covers what lies above, such as the page's header in a short window
 */

/**
 * @typedef {object} OptionsMenu
 * @property {(anchor?: HTMLElement|null) => void} toggle opens the menu under the anchor, the
 *     button by default, or closes it when it is open
 * @property {(x: number, y: number) => void} openAtPointer opens the menu at a viewport point
 * @property {(restoreFocus?: boolean) => void} close closes the menu, and with `restoreFocus`
 *     returns focus to what opened it
 */

/**
 * Builds the open and close behavior for one options menu.
 *
 * A menu open under its button follows the button through scrolling and through an HTMX swap
 * that replaces it. A menu open at the pointer has nothing to follow, so a scroll or resize
 * outside it closes it.
 *
 * @param {OptionsMenuSpec} spec
 * @returns {OptionsMenu}
 */
export function createOptionsMenu(spec) {
    /** @type {{open: boolean, mode: "anchor" | "pointer", anchor: HTMLElement|null, stopTracking: (() => void) | null, returnFocus: HTMLElement | null, escapeLayer: import("app/menu-controller").MenuHandle | null}} */
    const state = {open: false, mode: "anchor", anchor: null, stopTracking: null, returnFocus: null, escapeLayer: null};
    const pin = spec.below ? {below: true} : {};

    /** @param {boolean} [restoreFocus] */
    function close(restoreFocus = false) {
        if (!state.open) {
            return;
        }
        const menu = spec.menu();
        state.stopTracking?.();
        state.stopTracking = null;
        if (menu) {
            menu.hidden = true;
            unpinPopover(menu);
        }
        state.escapeLayer?.release();
        state.escapeLayer = null;
        document.removeEventListener("htmx:afterSettle", onAfterSettle);
        window.removeEventListener("resize", onPointerViewportChange);
        window.removeEventListener("scroll", onPointerViewportChange, true);
        spec.button()?.setAttribute("aria-expanded", "false");
        state.anchor?.setAttribute("aria-expanded", "false");
        state.anchor = null;
        state.open = false;
        const target = state.returnFocus;
        state.returnFocus = null;
        if (restoreFocus && target?.isConnected) {
            target.focus();
        }
    }

    /** @param {Event} event */
    function onPointerViewportChange(event) {
        if (event.type === "scroll" && event.target instanceof Node && spec.menu()?.contains(event.target)) {
            return;
        }
        if (state.mode === "pointer") {
            close(false);
        }
    }

    /** A swap that replaced the button moves the open menu to the new one. */
    function onAfterSettle() {
        if (state.mode !== "anchor") {
            return;
        }
        const button = spec.button();
        const menu = spec.menu();
        if (!button || !menu || button === state.anchor) {
            return;
        }
        state.stopTracking?.();
        pinPopoverToAnchor(button, menu, pin);
        state.stopTracking = trackAnchor(button, menu, pin);
        button.setAttribute("aria-expanded", "true");
        state.anchor = button;
        state.returnFocus = button;
    }

    /** @param {HTMLElement} menu */
    function show(menu) {
        if (state.open) {
            const returnFocus = state.returnFocus;
            close(false);
            state.returnFocus = returnFocus;
        }
        spec.syncMenuState();
        menu.hidden = false;
        state.open = true;
        // The menu controller closes any other open menu and closes this one on a click outside
        // it and its button. Escape closes it alone and returns focus to what opened it.
        state.escapeLayer = openMenu({
            element: menu,
            isInside: (node) => Boolean(spec.button()?.contains(node)),
            dismiss: () => close(true),
            close: () => close(false),
        });
    }

    /** @param {HTMLElement} menu */
    function focusFirstCheckbox(menu) {
        const input = menu.querySelector('input[type="checkbox"]:not(:disabled)');
        if (input instanceof HTMLInputElement) {
            input.focus();
        }
    }

    /** @param {HTMLElement} anchor */
    function openAtAnchor(anchor) {
        const menu = spec.menu();
        if (!menu) {
            return;
        }
        show(menu);
        pinPopoverToAnchor(anchor, menu, pin);
        state.stopTracking = trackAnchor(anchor, menu, pin);
        state.mode = "anchor";
        state.anchor = anchor;
        anchor.setAttribute("aria-expanded", "true");
        document.addEventListener("htmx:afterSettle", onAfterSettle);
        focusFirstCheckbox(menu);
    }

    /** @param {HTMLElement|null} [anchor] */
    function toggle(anchor = spec.button()) {
        if (state.open) {
            close(false);
        } else if (anchor) {
            state.returnFocus = anchor;
            openAtAnchor(anchor);
        }
    }

    /**
     * Places a menu that opens below at the pointer and caps it to the room under the pointer,
     * so it scrolls inside itself rather than moving up over what lies above. Only when less
     * than the smallest scrolling height is left under the pointer does it move up, by as much
     * as that height needs.
     *
     * @param {HTMLElement} menu
     * @param {number} y
     */
    function placeBelowPointer(menu, y) {
        const height = menu.scrollHeight;
        const floor = Math.min(height, MIN_SCROLL_HEIGHT);
        const top = Math.max(VIEWPORT_MARGIN, Math.min(y, window.innerHeight - VIEWPORT_MARGIN - floor));
        const room = window.innerHeight - VIEWPORT_MARGIN - top;
        menu.style.top = `${Math.floor(top)}px`;
        if (height > room) {
            menu.style.maxHeight = `${Math.floor(room)}px`;
            menu.style.overflowY = "auto";
        }
    }

    /** @param {number} x @param {number} y */
    function openAtPointer(x, y) {
        const menu = spec.menu();
        if (!menu) {
            return;
        }
        // A reopen from inside the menu keeps the focus target of the first open.
        if (!menu.contains(document.activeElement)) {
            state.returnFocus = focusedOpener();
        }
        show(menu);
        menu.style.left = `${Math.max(8, Math.min(x, window.innerWidth - menu.offsetWidth - 8))}px`;
        if (spec.below) {
            placeBelowPointer(menu, y);
        } else {
            menu.style.top = `${Math.max(8, Math.min(y, window.innerHeight - menu.offsetHeight - 8))}px`;
        }
        state.mode = "pointer";
        window.addEventListener("resize", onPointerViewportChange);
        window.addEventListener("scroll", onPointerViewportChange, true);
        focusFirstCheckbox(menu);
    }

    return {toggle, openAtPointer, close};
}
