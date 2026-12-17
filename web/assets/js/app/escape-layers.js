/**
 * The one authority for the Escape key, which closes the topmost open layer and nothing
 * else.
 *
 * A layer is anything Escape backs out of: a modal, a popover, a menu, a combobox list, an
 * inline edit, the detail panel. A module pushes a layer when the surface opens and releases
 * it in the one function that closes the surface, so a click outside or an HTMX swap
 * releases it too. The stack is the open order, and the newest layer is the top. A background
 * layer, a state of the page rather than a surface, stays under every surface.
 *
 * One `window` capture listener reads the key before any other listener on the page can, so
 * listener phases and registration order no longer decide which surface closes. When a layer
 * takes the key, the press is consumed with `stopImmediatePropagation()`, so nothing behind
 * it hears the same press. With no layer open the key passes through untouched.
 *
 * A dialog over the page that put no layer on the stack, such as a swapped-in partial, still
 * closes: while no surface layer is open, the press clicks the top dialog's own Close button,
 * so it does all a click on it does and stands in front of the background layers.
 *
 * Every other module asks this one. `tests/js/escape-ownership-contract.test.js` fails the
 * build on any other module that names the key, because a second listener is exactly what
 * let one press close a popover and the dialog underneath it.
 */

import {syncModalFocus, topModalDialog} from "app/modal-focus";

/**
 * @typedef {object} EscapeLayerSpec
 * @property {() => void} dismiss closes the surface and releases the layer; one that asks
 *     first, or refuses as a busy confirm dialog does, keeps its layer, and the press is
 *     consumed either way
 * @property {Element|null} [element] the surface; a layer whose element has left the page or
 *     sits under `[hidden]` is dropped as stale before the key is routed
 * @property {HTMLElement|null|(() => HTMLElement|null)} [returnFocus] where focus goes once
 *     the layer has closed, usually the control that opened it
 * @property {boolean} [passive] closes on every Escape without taking the key, for a surface
 *     nobody asked for, such as a hover tooltip
 * @property {boolean} [background] a state of the page rather than a surface, such as quick
 *     select mode or the detail panel; it sits under every surface, so Escape reaches it only
 *     once nothing is open over it
 */

/**
 * @typedef {object} EscapeLayer
 * @property {() => void} release removes the layer; calling it again does nothing
 * @property {() => boolean} isOpen whether the layer is still on the stack, which a surface
 *     that has left the page or been hidden is not
 */

/** @type {Array<EscapeLayerSpec>} */
const stack = [];

/**
 * Puts a layer on top of the stack.
 *
 * A layer for an element that is already on the stack replaces that entry, so a surface
 * reopened without closing first is never counted twice.
 *
 * @param {EscapeLayerSpec} spec
 * @returns {EscapeLayer}
 */
export function pushLayer(spec) {
    if (spec.element) {
        for (let index = stack.length - 1; index >= 0; index -= 1) {
            if (stack[index].element === spec.element) {
                stack.splice(index, 1);
            }
        }
    }
    const entry = {...spec};
    if (entry.background) {
        const firstSurface = stack.findIndex((layer) => !layer.background);
        stack.splice(firstSurface === -1 ? stack.length : firstSurface, 0, entry);
    } else {
        stack.push(entry);
    }
    return {
        release() {
            const index = stack.indexOf(entry);
            if (index !== -1) {
                stack.splice(index, 1);
            }
        },
        isOpen() {
            dropStaleLayers();
            return stack.includes(entry);
        },
    };
}

/**
 * The control that has focus now, which a layer opened from it returns focus to, or null when
 * focus rests on the page itself.
 *
 * @returns {HTMLElement|null}
 */
export function focusedOpener() {
    const active = document.activeElement;
    return active instanceof HTMLElement && active !== document.body ? active : null;
}

/**
 * Whether any layer that takes the key is open.
 *
 * @returns {boolean}
 */
export function hasOpenLayer() {
    dropStaleLayers();
    return stack.some((entry) => !entry.passive);
}

/**
 * Whether a surface is open, such as a dialog, a popover or a menu.
 *
 * A background layer is a state of the page rather than a surface, and a passive one is a
 * surface nobody asked for, so neither counts. `app/shortcuts` asks this before a shortcut runs.
 *
 * @returns {boolean}
 */
export function hasOpenSurface() {
    dropStaleLayers();
    return stack.some((entry) => !entry.passive && !entry.background);
}

/**
 * Whether a layer of a surface inside `within` holds `element`, such as an inline editor that
 * put its layer on the stack before it took the focus. `app/subtitle-step-table` asks it before
 * it gives a text box of Edit Subtitles a layer of its own.
 *
 * @param {Element} within
 * @param {Element} element
 * @returns {boolean}
 */
export function hasLayerWithin(within, element) {
    dropStaleLayers();
    return stack.some((entry) => !entry.passive && !entry.background && entry.element instanceof Element
        && entry.element !== within && within.contains(entry.element) && entry.element.contains(element));
}

/**
 * The element of the topmost open surface, or null when no surface is open or the topmost one
 * named no element. `app/builder-keys` asks it which builder is in front.
 *
 * @returns {Element|null}
 */
export function topSurfaceElement() {
    dropStaleLayers();
    for (let index = stack.length - 1; index >= 0; index -= 1) {
        const entry = stack[index];
        if (!entry.passive && !entry.background) {
            return entry.element ?? null;
        }
    }
    return null;
}

/**
 * Empties the stack, so one test's open layers never answer the next test's key.
 *
 * @returns {void}
 */
export function resetEscapeLayersForTests() {
    stack.length = 0;
}

/**
 * Takes the key listener off the window, for a test that imports this module afresh, so the
 * copy before it answers no press. The page holds one copy and never calls it.
 *
 * @returns {void}
 */
export function uninstallEscapeLayersForTests() {
    window.removeEventListener("keydown", onKeydown, true);
}

/**
 * Whether a layer's surface has gone without the module that opened it releasing it.
 *
 * @param {EscapeLayerSpec} entry
 * @returns {boolean}
 */
function isStale(entry) {
    const element = entry.element;
    if (!element) {
        return false;
    }
    return !element.isConnected || element.closest("[hidden]") !== null;
}

/** Drops every layer whose surface has gone. */
function dropStaleLayers() {
    for (let index = stack.length - 1; index >= 0; index -= 1) {
        if (isStale(stack[index])) {
            stack.splice(index, 1);
        }
    }
}

/**
 * @param {EscapeLayerSpec} entry
 * @returns {HTMLElement|null}
 */
function focusTargetOf(entry) {
    const target = typeof entry.returnFocus === "function" ? entry.returnFocus() : entry.returnFocus;
    return target instanceof HTMLElement && target.isConnected ? target : null;
}

/**
 * The Close button of the top dialog over the page, which a press closes when no surface
 * layer is open, or null when no dialog shows or its own Close button is gone or off.
 *
 * @returns {HTMLButtonElement|null}
 */
function layerlessDialogClose() {
    syncModalFocus();
    const dialog = topModalDialog();
    if (dialog === null) {
        return null;
    }
    const close = Array.from(dialog.querySelectorAll(".modal-close"))
        .find((button) => button.closest('[aria-modal="true"]') === dialog);
    return close instanceof HTMLButtonElement && !close.disabled ? close : null;
}

/**
 * Routes one Escape press to the top layer.
 *
 * Focus moves to the layer's opener only when the module that opened the layer released it
 * during the dismissal. A layer that asks first, or refuses, keeps its place and its focus,
 * so a discard prompt opened from here gives focus back to the dialog it asked about.
 *
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    if (event.key !== "Escape" || event.isComposing) {
        return;
    }
    dropStaleLayers();
    stack.filter((entry) => entry.passive).forEach((entry) => {
        entry.dismiss();
    });

    let top = null;
    for (let index = stack.length - 1; index >= 0; index -= 1) {
        if (!stack[index].passive) {
            top = stack[index];
            break;
        }
    }
    const close = top === null || top.background ? layerlessDialogClose() : null;
    if (close !== null) {
        event.preventDefault();
        event.stopImmediatePropagation();
        close.click();
        return;
    }
    if (!top) {
        return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();

    const target = focusTargetOf(top);
    top.dismiss();
    if (!stack.includes(top)) {
        syncModalFocus();
        target?.focus();
    }
}

window.addEventListener("keydown", onKeydown, true);
