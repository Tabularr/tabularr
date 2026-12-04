/**
 * The one rule for menus and popovers: one is open at a time, and an outside click or Escape
 * closes it.
 *
 * A module calls `openMenu()` when its menu or popover opens and releases the handle in the
 * one function that closes it, as it would an escape layer. Opening a menu closes every
 * other open menu except the ones it opens from, so a combobox inside a popover or a submenu
 * of a menu leaves its parent open. One `window` capture listener closes a menu on a click
 * outside it, its anchor and the menus nested in it. It listens in the capture phase because
 * a trigger that stops its click from bubbling would otherwise hide that click from every
 * other open menu. Escape goes through `app/escape-layers`, which this module pushes for each
 * menu. `tests/js/menu-controller-contract.test.js` holds every other module to it.
 */

import {pushLayer} from "app/escape-layers";
import {isOutsideClick} from "app/outside-click";

/**
 * @typedef {object} MenuSpec
 * @property {Element} element the open menu or popover
 * @property {Element|null|Array<Element|null|undefined>} [anchor] the control that opened
 *     it; a click there is inside, so the control's own handler decides whether it toggles
 * @property {() => void} dismiss closes the menu for Escape and releases the handle
 * @property {() => void} [close] closes the menu for an outside click or another menu
 *     opening, without moving focus; defaults to `dismiss`
 * @property {HTMLElement|null|(() => HTMLElement|null)} [returnFocus] where Escape puts focus
 *     once the menu has closed
 * @property {(node: Node) => boolean} [isInside] whether a node outside the element and the
 *     anchor still counts as inside, such as a part the menu draws elsewhere in the page
 */

/**
 * @typedef {object} MenuHandle
 * @property {() => void} release forgets the menu; calling it again does nothing
 * @property {() => boolean} isOpen whether the menu is still open, which one that has left
 *     the page or been hidden is not
 */

/**
 * @typedef {object} MenuEntry
 * @property {MenuSpec} spec
 * @property {Element[]} anchors
 * @property {MenuEntry|null} parent the open menu this one opened from
 * @property {import("app/escape-layers").EscapeLayer} layer
 */

/** @type {MenuEntry[]} */
const open = [];

/**
 * Opens a menu under the one rule, closing every open menu it does not open from.
 *
 * Opening a menu that is already open, as a module re-pushing its own element does, replaces
 * its entry rather than closing it.
 *
 * @param {MenuSpec} spec
 * @returns {MenuHandle}
 */
export function openMenu(spec) {
    dropClosed();
    for (const entry of open.filter((candidate) => candidate.spec.element === spec.element)) {
        forget(entry);
    }
    const anchors = (Array.isArray(spec.anchor) ? spec.anchor : [spec.anchor])
        .filter((anchor) => anchor instanceof Element);
    const parent = parentOf(spec.element, anchors);
    const keep = new Set();
    for (let entry = parent; entry; entry = entry.parent) {
        keep.add(entry);
    }
    closeEntries(open.filter((entry) => !keep.has(entry)));

    /** @type {MenuEntry} */
    const entry = {
        spec,
        anchors,
        parent,
        layer: pushLayer({element: spec.element, dismiss: spec.dismiss, returnFocus: spec.returnFocus}),
    };
    open.push(entry);
    return {
        release() {
            forget(entry);
        },
        isOpen() {
            dropClosed();
            return open.includes(entry);
        },
    };
}

/**
 * Closes every open menu, newest first, as a page change does.
 *
 * @returns {void}
 */
export function closeAllMenus() {
    dropClosed();
    closeEntries(open.slice());
}

/**
 * Whether any menu or popover is open.
 *
 * @returns {boolean}
 */
export function hasOpenMenu() {
    dropClosed();
    return open.length > 0;
}

/**
 * Forgets every open menu without closing it, so one test's menus never answer the next
 * test's click.
 *
 * @returns {void}
 */
export function resetMenusForTests() {
    open.length = 0;
}

/**
 * The deepest open menu that holds the new menu or its anchor, or null for a menu that opens
 * on its own.
 *
 * @param {Element} element
 * @param {Element[]} anchors
 * @returns {MenuEntry|null}
 */
function parentOf(element, anchors) {
    for (let index = open.length - 1; index >= 0; index -= 1) {
        const entry = open[index];
        if ([element, ...anchors].some((node) => holds(entry, node))) {
            return entry;
        }
    }
    return null;
}

/**
 * Whether a node is inside an open menu, counting the menus nested in it.
 *
 * @param {MenuEntry} entry
 * @param {Node} node
 * @returns {boolean}
 */
function holds(entry, node) {
    if (entry.spec.element.contains(node) || entry.spec.isInside?.(node)) {
        return true;
    }
    return open.some((child) => child.parent === entry && holds(child, node));
}

/**
 * Closes the given menus, newest first, through each module's own close.
 *
 * @param {MenuEntry[]} entries
 */
function closeEntries(entries) {
    for (const entry of entries.slice().reverse()) {
        if (!open.includes(entry)) {
            continue;
        }
        (entry.spec.close ?? entry.spec.dismiss)();
        // A close that forgot to release the handle still ends the entry, so the menu is
        // never asked twice.
        forget(entry);
    }
}

/** @param {MenuEntry} entry */
function forget(entry) {
    const index = open.indexOf(entry);
    if (index !== -1) {
        open.splice(index, 1);
    }
    entry.layer.release();
}

/** Drops every menu whose element has left the page or been hidden without a release. */
function dropClosed() {
    for (const entry of open.slice()) {
        const element = entry.spec.element;
        if (!element.isConnected || element.closest("[hidden]") !== null) {
            forget(entry);
        }
    }
}

/**
 * Whether a click landed in a dialog raised over the menu, such as the confirm one of its
 * items asks. Answering that dialog is not turning away from the menu. A dialog that holds
 * the menu or its anchor is the page under it, and a click there is an ordinary outside one.
 *
 * @param {Event} event
 * @param {MenuEntry} entry
 * @returns {boolean}
 */
function isInDialogOver(event, entry) {
    const target = event.target instanceof Element ? event.target : null;
    const dialog = target?.closest(".modal-backdrop");
    if (!dialog) {
        return false;
    }
    return ![entry.spec.element, ...entry.anchors].some((node) => dialog.contains(node));
}

/**
 * Closes every open menu the click landed outside of.
 *
 * @param {MouseEvent} event
 */
function onClick(event) {
    dropClosed();
    if (open.length === 0) {
        return;
    }
    const outside = open.filter((entry) => !isInDialogOver(event, entry)
        && isOutsideClick(event, entry.spec.element, ...entry.anchors, ...nestedElements(entry))
        && !(event.target instanceof Node && entry.spec.isInside?.(event.target)));
    closeEntries(outside);
}

/**
 * The elements and anchors of every open menu nested in this one.
 *
 * @param {MenuEntry} entry
 * @returns {Element[]}
 */
function nestedElements(entry) {
    return open.filter((child) => child.parent === entry)
        .flatMap((child) => [child.spec.element, ...child.anchors, ...nestedElements(child)]);
}

window.addEventListener("click", onClick, true);
