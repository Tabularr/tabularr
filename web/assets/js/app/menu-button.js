/**
 * A button in the top bar that opens a menu of rows, as the System Menu and the More Pages button do.
 *
 * The button carries `aria-haspopup="menu"` and the panel `role="menu"`, and that pair promises
 * the arrow keys, so this gives both of them the same keys. ArrowDown and ArrowUp on the closed
 * button open the menu with the first or the last row focused, which a plain click does not,
 * because a pointer is already where it is wanted. Inside the menu the arrows move from row to
 * row and wrap at both ends, Home and End jump to the first and the last row, and Escape closes
 * the menu and puts the focus back on the button through `app/menu-controller`. Choosing a row
 * closes the menu, and so does the page hiding the button while its menu is open.
 *
 * The button is found under `root` on every event rather than held, because the More Pages button
 * lives in a live region whose refresh may hand the page a new element for it. A row the page does
 * not draw, such as a More Pages row whose page still shows in the bar, is not one the keys reach. The open state is
 * the button's `aria-expanded`, which `app/dom-morph` keeps through such a refresh.
 */

import {openMenu} from "app/menu-controller";

/**
 * @typedef {object} MenuButtonSpec
 * @property {HTMLElement} root a stable element that holds the button and its menu
 * @property {string} toggle the selector of the button under `root`
 * @property {HTMLElement} panel the menu
 * @property {string} items the selector of the rows the keys move between
 */

/**
 * @typedef {object} MenuButton
 * @property {(shouldOpen: boolean) => void} setOpen opens or closes the menu
 * @property {() => boolean} isOpen whether the menu is open
 */

/**
 * Binds the button and its menu.
 *
 * @param {MenuButtonSpec} spec
 * @returns {MenuButton}
 */
export function bindMenuButton(spec) {
    const {root, panel} = spec;
    let open = false;

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let menuHandle = null;

    /** @type {ResizeObserver|null} */
    let drawnWatch = null;

    /** @returns {HTMLElement|null} */
    const toggle = () => /** @type {HTMLElement|null} */ (root.querySelector(spec.toggle));

    /**
     * Whether the button is still drawn. A button the page hides, as the top bar hides the More
     * Pages button once the window is wide enough for every alert, leaves its open menu hanging
     * from nothing, so the menu closes with it.
     *
     * @returns {boolean}
     */
    const toggleIsDrawn = function () {
        const button = toggle();
        const view = panel.ownerDocument.defaultView;
        if (!button || !button.isConnected || button.closest("[hidden]")) {
            return false;
        }
        return !view || view.getComputedStyle(button).display !== "none";
    };

    /**
     * Watches the button and the box around it while the menu is open, because hiding the button
     * changes the size of both, and closes the menu once the button is no longer drawn.
     *
     * @param {boolean} watch
     */
    const watchDrawn = function (watch) {
        drawnWatch?.disconnect();
        drawnWatch = null;
        if (!watch || typeof ResizeObserver !== "function") {
            return;
        }
        drawnWatch = new ResizeObserver(() => {
            if (open && !toggleIsDrawn()) {
                setOpen(false);
            }
        });
        drawnWatch.observe(root);
        const button = toggle();
        if (button) {
            drawnWatch.observe(button);
        }
    };

    /** @param {boolean} shouldOpen */
    const setOpen = function (shouldOpen) {
        // The menu controller closes any other open menu, closes this one on an outside click,
        // and gives Escape back to the button.
        menuHandle?.release();
        menuHandle = shouldOpen
            ? openMenu({element: panel, anchor: toggle(), dismiss: () => setOpen(false), returnFocus: toggle})
            : null;
        watchDrawn(shouldOpen);
        open = shouldOpen;
        panel.hidden = !open;
        const button = toggle();
        button?.classList.toggle("is-open", open);
        button?.setAttribute("aria-expanded", String(open));
    };

    /** @returns {HTMLElement[]} the focusable rows the menu draws, in visual order */
    const menuItems = function () {
        /** @type {HTMLElement[]} */
        const rows = Array.prototype.slice.call(panel.querySelectorAll(spec.items));
        const view = panel.ownerDocument.defaultView;

        return view ? rows.filter((row) => view.getComputedStyle(row).display !== "none") : rows;
    };

    /**
     * Focuses the row at `index`, wrapping at both ends, where -1 addresses the last row. It does
     * nothing where the menu has no row, such as the System Menu that holds only a note.
     *
     * @param {number} index
     */
    const focusItem = function (index) {
        const list = menuItems();
        if (list.length === 0) {
            return;
        }
        list[((index % list.length) + list.length) % list.length].focus();
    };

    root.addEventListener("click", function (event) {
        const target = /** @type {Element|null} */ (event.target);
        if (target && target.closest(spec.toggle) && root.contains(target)) {
            setOpen(!open);
        }
    });

    root.addEventListener("keydown", function (event) {
        const target = /** @type {Element|null} */ (event.target);
        const key = /** @type {KeyboardEvent} */ (event).key;
        if (key !== "ArrowDown" && key !== "ArrowUp") {
            return;
        }
        if (!target || !target.closest(spec.toggle)) {
            return;
        }
        event.preventDefault();
        setOpen(true);
        focusItem(key === "ArrowDown" ? 0 : -1);
    });

    panel.addEventListener("keydown", function (event) {
        const key = /** @type {KeyboardEvent} */ (event).key;
        const handled = key === "ArrowDown" || key === "ArrowUp" || key === "Home" || key === "End";
        if (!handled) {
            return;
        }
        event.preventDefault();

        if (key === "Home") {
            focusItem(0);
            return;
        }
        if (key === "End") {
            focusItem(-1);
            return;
        }

        const current = menuItems().indexOf(/** @type {HTMLElement} */ (document.activeElement));
        if (current === -1) {
            // The focus is inside the menu and not on a row, which it should never be, so the
            // arrows enter the list rather than doing nothing.
            focusItem(key === "ArrowDown" ? 0 : -1);
            return;
        }
        focusItem(key === "ArrowDown" ? current + 1 : current - 1);
    });

    // Close as soon as a row is chosen, so a dialog the row raises is not opened behind an open
    // menu. The row stays in the document and only the menu is hidden.
    panel.addEventListener("click", function (event) {
        const target = /** @type {Element|null} */ (event.target);
        if (target && target.closest(spec.items)) {
            setOpen(false);
        }
    });

    return {setOpen, isOpen: () => open};
}
