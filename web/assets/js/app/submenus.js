/**
 * The submenu every menu shares: a `.ctx-submenu-parent` row that holds its `.ctx-submenu`
 * list, which opens beside the row on hover or from the keyboard.
 *
 * The list sits inside its row, so the pointer moving from the row into the list never
 * leaves the row. It is fixed in place, so it opens beside the row whatever clips the menu.
 */

/** How long a list stays open after the pointer leaves it or its row, in milliseconds. */
const HIDE_DELAY_MS = 150;

/**
 * Opens a row's list on hover and closes it a moment after the pointer leaves both.
 *
 * @param {HTMLElement} menu the menu that holds the rows
 */
export function wireSubmenus(menu) {
    menu.querySelectorAll(".ctx-submenu-parent").forEach((item) => {
        const itemEl = /** @type {HTMLElement} */ (item);
        const submenu = itemEl.querySelector(":scope > .ctx-submenu");
        if (!submenu) {
            return;
        }
        /** @type {number | null} */
        let hideTimer = null;
        const hideSoon = () => {
            hideTimer = window.setTimeout(() => {
                /** @type {HTMLElement} */ (submenu).hidden = true;
                itemEl.classList.remove("is-highlighted");
                itemEl.setAttribute("aria-expanded", "false");
            }, HIDE_DELAY_MS);
        };
        const keep = () => {
            if (hideTimer !== null) {
                clearTimeout(hideTimer);
                hideTimer = null;
            }
        };

        itemEl.addEventListener("mouseenter", () => {
            keep();
            showSubmenu(menu, itemEl);
        });
        itemEl.addEventListener("mouseleave", hideSoon);
        submenu.addEventListener("mouseenter", keep);
        submenu.addEventListener("mouseleave", hideSoon);
    });
}

/**
 * Opens the list of `itemEl` beside it and closes the other lists of its level.
 *
 * It opens toward the end edge, or toward the start edge in a menu that asks for it with
 * `data-submenus="start"` or where the end edge has no room, and its bottom stays inside the
 * window.
 *
 * @param {HTMLElement} menu the menu that holds the row
 * @param {HTMLElement} itemEl a `.ctx-submenu-parent` row
 * @returns {HTMLElement | null} the list
 */
export function showSubmenu(menu, itemEl) {
    const subEl = itemEl.querySelector(":scope > .ctx-submenu");
    if (!(subEl instanceof HTMLElement)) {
        return null;
    }
    itemEl.parentElement?.querySelectorAll(":scope > .ctx-submenu-parent").forEach((sibling) => {
        if (sibling !== itemEl) {
            hideSubmenu(/** @type {HTMLElement} */ (sibling));
        }
    });
    subEl.hidden = false;
    itemEl.classList.add("is-highlighted");
    itemEl.setAttribute("aria-expanded", "true");
    const itemRect = itemEl.getBoundingClientRect();
    const vw = window.innerWidth;
    const vh = window.innerHeight;
    subEl.style.position = "fixed";
    subEl.style.top = itemRect.top + "px";
    const subW = subEl.offsetWidth || 210;
    let left = itemRect.right;
    if (menu.dataset.submenus === "start" && itemRect.left - subW >= 4) {
        left = itemRect.left - subW;
    } else if (left + subW > vw - 8) {
        left = itemRect.left - subW;
    }
    subEl.style.left = Math.max(4, left) + "px";
    const subH = subEl.offsetHeight || 100;
    if (itemRect.top + subH > vh - 8) {
        subEl.style.top = Math.max(4, vh - subH - 8) + "px";
    }
    return subEl;
}

/**
 * Closes the list of `itemEl`, and the lists open inside it.
 *
 * @param {HTMLElement} itemEl a `.ctx-submenu-parent` row
 */
export function hideSubmenu(itemEl) {
    const subEl = itemEl.querySelector(":scope > .ctx-submenu");
    if (subEl instanceof HTMLElement) {
        subEl.hidden = true;
        subEl.querySelectorAll(".ctx-submenu-parent").forEach((inner) => hideSubmenu(/** @type {HTMLElement} */ (inner)));
    }
    itemEl.classList.remove("is-highlighted");
    itemEl.setAttribute("aria-expanded", "false");
}
