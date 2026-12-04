import {openMenu} from "app/menu-controller";

/**
 * The left nav of the Title Tags page.
 *
 * The server renders the nav and every pane, and each nav item loads its pane with HTMX.
 * This module marks the item of the pane on show, which neither island can do alone: the
 * pane does not render the nav, and the nav refreshes on its own without knowing which
 * pane is open. It reads the pane's `data-view` after either one is swapped in.
 *
 * Below 960px the nav is a menu under the pane's views button. This module opens it, and fills
 * the button's icon and count from the marked item, so the two never disagree.
 */

/** The class the item of the open pane wears. */
const ACTIVE_CLASS = "is-active";

/**
 * Marks the nav item whose `data-view` matches the pane's, and unmarks the rest.
 *
 * @param {ParentNode} [root]
 * @returns {void}
 */
export function markActiveTagView(root = document) {
    const pane = root.querySelector("#ttag-pane");
    const nav = root.querySelector("#ttag-nav");
    if (!(pane instanceof HTMLElement) || !(nav instanceof HTMLElement)) {
        return;
    }
    const view = pane.dataset.view || "";
    fillViewsButton(pane, nav, view);
    nav.querySelectorAll(".ttag-nav-item").forEach(function (item) {
        if (!(item instanceof HTMLElement)) {
            return;
        }
        const active = item.dataset.view === view;
        item.classList.toggle(ACTIVE_CLASS, active);
        if (active) {
            item.setAttribute("aria-current", "page");
        } else {
            item.removeAttribute("aria-current");
        }
    });
}

/**
 * Copies the icon and the count of the view on show into the pane's views button.
 *
 * @param {HTMLElement} pane
 * @param {HTMLElement} nav
 * @param {string} view
 * @returns {void}
 */
function fillViewsButton(pane, nav, view) {
    const item = Array.from(nav.querySelectorAll(".ttag-nav-item")).find((candidate) => candidate instanceof HTMLElement && candidate.dataset.view === view);
    const label = item?.querySelector(".ttag-nav-label") || null;
    const icon = pane.querySelector("[data-ttag-views-icon]");
    const mark = item?.firstElementChild || null;
    if (icon) {
        icon.replaceChildren(...(mark && mark !== label ? [mark.cloneNode(true)] : []));
    }
    const count = pane.querySelector("[data-ttag-views-count]");
    if (count) {
        count.textContent = label?.nextElementSibling?.textContent?.trim() || "";
    }
}

/** @type {import("app/menu-controller").MenuHandle | null} */
let viewsMenu = null;

let viewsWired = false;

/** Whether the next pane takes the focus on its views button, because a view was chosen there. */
let focusViews = false;

/** @returns {HTMLButtonElement | null} */
function viewsButton() {
    const button = document.querySelector("[data-ttag-views]");
    return button instanceof HTMLButtonElement ? button : null;
}

/**
 * @param {boolean} [restoreFocus]
 * @returns {void}
 */
function closeViews(restoreFocus = false) {
    document.querySelector(".ttag-browser")?.classList.remove("is-views-open");
    viewsMenu?.release();
    viewsMenu = null;
    const button = viewsButton();
    button?.setAttribute("aria-expanded", "false");
    if (restoreFocus) {
        button?.focus();
    }
}

/**
 * @param {HTMLButtonElement} button
 * @returns {void}
 */
function openViews(button) {
    const nav = document.getElementById("ttag-nav");
    if (!nav) {
        return;
    }
    nav.closest(".ttag-browser")?.classList.add("is-views-open");
    // The nav is replaced when it refreshes, and adding the same listener again does nothing.
    nav.addEventListener("keydown", walkViews);
    button.setAttribute("aria-expanded", "true");
    viewsMenu = openMenu({
        element: nav,
        anchor: button,
        dismiss: () => closeViews(true),
        close: () => closeViews(),
    });
    const active = nav.querySelector(".ttag-nav-item.is-active") || nav.querySelector(".ttag-nav-item");
    if (active instanceof HTMLElement) {
        active.focus();
    }
}

/**
 * Opens and closes the views, walks them with the arrow keys, and opens the rest of a tag's links.
 *
 * @returns {void}
 */
function wireViews() {
    if (viewsWired) {
        return;
    }
    viewsWired = true;
    document.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const button = target?.closest("[data-ttag-views]");
        if (button instanceof HTMLButtonElement) {
            if (viewsMenu) {
                closeViews();
            } else {
                openViews(button);
            }
            return;
        }
        if (viewsMenu && target?.closest("#ttag-nav .ttag-nav-item")) {
            focusViews = true;
            closeViews();
            return;
        }
        const more = target?.closest("[data-ttag-more-links]");
        if (more instanceof HTMLButtonElement) {
            const list = more.parentElement;
            const open = list?.classList.toggle("is-open") === true;
            more.dataset.ttagMoreLabel ||= more.textContent || "";
            more.textContent = open ? "Fewer" : more.dataset.ttagMoreLabel;
            more.setAttribute("aria-expanded", open ? "true" : "false");
        }
    });
}

/**
 * Walks the open views with the arrow keys, Home and End.
 *
 * @param {KeyboardEvent} event
 * @returns {void}
 */
function walkViews(event) {
    const nav = event.currentTarget;
    if (!viewsMenu || !(nav instanceof HTMLElement) || !["ArrowDown", "ArrowUp", "Home", "End"].includes(event.key)) {
        return;
    }
    const items = /** @type {HTMLElement[]} */ (Array.from(nav.querySelectorAll(".ttag-nav-item")));
    const at = items.findIndex((item) => item === document.activeElement);
    const next = event.key === "Home" ? 0
        : event.key === "End" ? items.length - 1
            : (at + (event.key === "ArrowDown" ? 1 : -1) + items.length) % items.length;
    event.preventDefault();
    items[next]?.focus();
}

/**
 * Keeps the nav's mark on the open pane across swaps of the pane and of the nav.
 *
 * @returns {void}
 */
export function initTitleTagNav() {
    if (!document.getElementById("ttag-nav")) {
        return;
    }
    markActiveTagView();
    wireViews();
    // An outerHTML swap reports the element it replaced, so the mark is recomputed after
    // every settle rather than matched against the target. It is two lookups.
    document.body.addEventListener("htmx:afterSettle", function () {
        markActiveTagView();
        if (focusViews && viewsButton() !== null) {
            focusViews = false;
            viewsButton()?.focus();
        }
    });
}
