/**
 * The after options of a dialog footer, rendered by `partials/ctx-dialog-after-options.php`.
 *
 * The Options button opens a popover of the checkboxes, and the line beside it says what
 * follows the action, such as "Ask connections to rescan". A box that differs from how the
 * dialog opened lights the button's changed mark, and a box that follows another, such as
 * the rename under its rescan, is live only while that one is checked. The listeners are delegated from the
 * document, because the dialogs that carry the footer arrive by several routes. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */

import {openMenu} from "app/menu-controller";
import {setOptionOff} from "app/option-reason";
import {pinPopoverToAnchor} from "app/popover-anchor";

/**
 * @typedef {object} OpenAfterOptions
 * @property {HTMLElement} popover
 * @property {HTMLButtonElement} button
 * @property {import("app/menu-controller").MenuHandle} layer
 */

/** @type {OpenAfterOptions|null} */
let open = null;

let installed = false;

/** Closes the open popover and gives its layer back. */
function closeAfterOptions() {
    if (!open) {
        return;
    }
    const {popover, button, layer} = open;
    open = null;
    popover.hidden = true;
    button.setAttribute("aria-expanded", "false");
    layer.release();
}

/**
 * Opens the popover of one footer over its button.
 *
 * @param {HTMLElement} root
 * @param {HTMLButtonElement} button
 */
function openAfterOptions(root, button) {
    const popover = root.querySelector("[data-after-options-popover]");
    if (!(popover instanceof HTMLElement)) {
        return;
    }
    closeAfterOptions();
    popover.hidden = false;
    button.setAttribute("aria-expanded", "true");
    pinPopoverToAnchor(button, popover, {above: true});
    open = {
        popover,
        button,
        layer: openMenu({element: popover, anchor: button, dismiss: closeAfterOptions, returnFocus: button}),
    };
    const first = popover.querySelector("input:not([disabled])");
    if (first instanceof HTMLElement) {
        first.focus();
    }
}

/**
 * Rewrites the line from the checked boxes and shows the changed mark when a box differs from
 * how the dialog opened.
 *
 * @param {Element} root a `[data-after-options]` element
 */
export function refreshAfterOptions(root) {
    const boxes = [...root.querySelectorAll('[data-after-options-popover] input[type="checkbox"]')]
        .filter((box) => box instanceof HTMLInputElement);
    // A box that follows another, such as a rename that needs its rescan, is live only while
    // that one is checked. One the server found unavailable stays off either way.
    boxes.forEach((box) => {
        const required = box.dataset.afterRequires;
        if (!required || box.hasAttribute("data-after-unavailable")) {
            return;
        }
        const parent = boxes.find((other) => other.name === required);
        const live = parent instanceof HTMLInputElement && parent.checked && !parent.disabled;
        setOptionOff(box, !live);
    });
    const phrases = boxes
        .filter((box) => box.checked && !box.disabled && box.dataset.afterSummary)
        .map((box) => String(box.dataset.afterSummary));
    const summary = root.querySelector("[data-after-options-summary]");
    if (summary) {
        const line = phrases.join(", ");
        summary.textContent = line.charAt(0).toUpperCase() + line.slice(1);
    }
    const changed = root.querySelector("[data-after-options-changed]");
    if (changed instanceof HTMLElement) {
        changed.hidden = !boxes.some((box) => !box.disabled && box.checked !== box.defaultChecked);
    }
}

/** Installs the delegated listeners once. */
export function installAfterOptions() {
    if (installed) {
        return;
    }
    installed = true;

    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const button = target?.closest("[data-after-options-toggle]");
        if (button instanceof HTMLButtonElement) {
            const root = button.closest("[data-after-options]");
            const reopening = open !== null && open.button === button && open.popover.isConnected;
            if (reopening) {
                closeAfterOptions();
            } else if (root instanceof HTMLElement) {
                openAfterOptions(root, button);
            }
            return;
        }
        if (open && !open.popover.isConnected) {
            closeAfterOptions();
        }
    });

    // The popover is pinned once, where the button was, so a resize that moves the button
    // closes it rather than leaving it behind.
    window.addEventListener("resize", closeAfterOptions);

    document.addEventListener("change", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const root = target?.closest("[data-after-options]");
        if (root) {
            refreshAfterOptions(root);
        }
    });
}
