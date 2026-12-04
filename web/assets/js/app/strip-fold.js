/**
 * A strip of items that folds the ones that do not fit into a +N item at its end, which opens a
 * menu of them, and a wrapped list that folds past its first lines. The seasons over a comparison
 * and the selection band's pinned tasks fold the first way, an artist's genres the second, and each
 * folds again as the row it sits in changes width.
 *
 * A folded item is hidden rather than removed, and its menu row clicks it, so it does what it
 * does in the strip.
 */

import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor, trackAnchor} from "app/popover-anchor";
import {setValueTitle} from "app/value-title";

/**
 * The open menu of folded items, with the +N item that opened it.
 *
 * @type {{menu: HTMLElement, button: HTMLElement, layer: import("app/menu-controller").MenuHandle, stop: () => void}|null}
 */
let open = null;

/** What folds each watched row again. @type {WeakMap<Element, () => void>} */
const watched = new WeakMap();

const rows = typeof ResizeObserver === "undefined" ? null : new ResizeObserver((entries) => {
    entries.forEach(({target}) => {
        if (target.isConnected) {
            watched.get(target)?.();
        } else {
            rows?.unobserve(target);
        }
    });
});

/**
 * Hides the items that do not fit their strip, from the last, and names how many in the +N item.
 * A kept item always stays. A strip not shown measures nothing and is left whole until it shows.
 *
 * @param {HTMLElement} strip
 * @param {HTMLElement[]} items
 * @param {HTMLElement} more The +N item, which this puts at the strip's end while items are folded.
 * @param {(item: HTMLElement) => boolean} [kept]
 */
export function foldStrip(strip, items, more, kept = () => false) {
    more.remove();
    items.forEach((item) => {
        item.hidden = false;
    });
    if (strip.clientWidth === 0 || strip.scrollWidth <= strip.clientWidth) {
        return;
    }
    more.setAttribute("aria-haspopup", "menu");
    more.setAttribute("aria-expanded", "false");
    strip.append(more);
    let folded = 0;
    for (const item of items.slice().reverse()) {
        if (kept(item)) {
            continue;
        }
        item.hidden = true;
        folded += 1;
        more.textContent = `+${folded}`;
        more.dataset.tooltip = `${folded} more`;
        if (strip.scrollWidth <= strip.clientWidth) {
            break;
        }
    }
}

/**
 * Hides the items past a wrapped list's first lines, from the last, and names how many in the +N
 * item at its end, whose tooltip lists them. A list not shown measures nothing and is left whole
 * until it shows.
 *
 * @param {HTMLElement[]} items
 * @param {HTMLElement} more The +N item, which follows the items.
 * @param {number} lines
 */
export function foldLines(items, more, lines) {
    items.forEach((item) => {
        item.hidden = false;
    });
    more.hidden = true;
    const overflows = () => new Set([...items, more].filter((item) => !item.hidden).map((item) => item.offsetTop)).size > lines;
    const shown = items.slice();
    while (shown.length > 1 && overflows()) {
        /** @type {HTMLElement} */ (shown.pop()).hidden = true;
        more.hidden = false;
        more.textContent = `+${items.length - shown.length}`;
        setValueTitle(more, items.slice(shown.length).map((item) => item.textContent || "").join(", "));
    }
}

/**
 * Runs `refold` whenever the row's width changes, as its pane shows or the window resizes.
 *
 * @param {Element} row
 * @param {() => void} refold
 */
export function watchStrip(row, refold) {
    watched.set(row, refold);
    rows?.observe(row);
}

/**
 * Opens the menu of the folded items under the +N item, or closes it when it is open.
 *
 * @param {HTMLElement} button The +N item.
 * @param {HTMLElement} place The element the menu is added to.
 * @param {HTMLElement[]} items The folded items.
 * @param {(item: HTMLElement) => {label: string, meta?: string}} describe
 */
export function toggleFoldMenu(button, place, items, describe) {
    const wasOpen = open?.button === button;
    closeFoldMenu();
    if (wasOpen) {
        return;
    }
    const menu = document.createElement("div");
    menu.className = "menu strip-fold-menu";
    menu.setAttribute("role", "menu");
    items.forEach((item) => {
        const row = document.createElement("button");
        row.type = "button";
        row.className = "menu-item";
        row.setAttribute("role", "menuitem");
        const {label, meta} = describe(item);
        const text = document.createElement("span");
        text.className = "menu-item-label";
        text.textContent = label;
        row.append(text);
        if (meta) {
            const end = document.createElement("span");
            end.className = "menu-item-meta";
            end.textContent = meta;
            row.append(end);
        }
        row.addEventListener("click", (event) => {
            event.stopPropagation();
            closeFoldMenu();
            item.click();
        });
        menu.append(row);
    });
    place.append(menu);
    button.setAttribute("aria-expanded", "true");
    pinPopoverToAnchor(button, menu);
    open = {
        menu,
        button,
        layer: openMenu({dismiss: closeFoldMenu, element: menu, anchor: button, returnFocus: button}),
        stop: trackAnchor(button, menu),
    };
    /** @type {HTMLElement|null} */ (menu.querySelector(".menu-item"))?.focus();
}

/** Closes the open menu of folded items. */
export function closeFoldMenu() {
    if (!open) {
        return;
    }
    const {menu, button, layer, stop} = open;
    open = null;
    stop();
    layer.release();
    menu.remove();
    button.setAttribute("aria-expanded", "false");
}
