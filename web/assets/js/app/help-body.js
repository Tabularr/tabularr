/**
 * What a help page's body does on its page and in the help panel: its tabs, its shots, and its
 * boxes that scroll sideways.
 *
 * The body is the markup `App\Web\Presenters\HelpPageMarkup` writes. Its tabs open on the
 * reader's system and keep the choice, as the website's do.
 */

import {registerActions} from "app/actions";
import {escapeHtml} from "app/core";
import {pushLayer} from "app/escape-layers";
import {modalCloseHtml, modalTitleHtml} from "app/modal-chrome";

/** Where a reader's choice of tab is kept, by the set's labels. */
const TAB_STORAGE_PREFIX = "tabularr.help-tab:";

/** The boxes that scroll sideways when what they hold is too wide. */
const SCROLL_BOXES = ".help-code pre, .help-table-box";

/** The class of a table box whose labels and code break between their words. */
const TIGHT = "help-table-box--tight";

/** @type {HTMLElement|null} The open lightbox. */
let lightbox = null;

/** @type {HTMLElement|null} The shot the lightbox shows. */
let lightboxOpener = null;

/** @type {import("app/escape-layers").EscapeLayer|null} */
let lightboxLayer = null;

registerActions({
    "help.tab": (element) => chooseHelpTab(element),
    "help.shot": (element) => openHelpShot(element),
    "help.shot-close": () => closeHelpShot(),
});

/**
 * Opens a body's tabs on the reader's choice, and gives each box that scrolls sideways a tab
 * stop. A page calls it once, and the panel for each body it shows.
 *
 * @param {ParentNode} [scope]
 * @returns {void}
 */
export function initHelpBody(scope = document) {
    for (const box of scope.querySelectorAll("[data-help-tabs]")) {
        box.addEventListener("keydown", (event) => onTabKey(/** @type {KeyboardEvent} */ (event)));
        const slugs = tabsOf(box).map((tab) => tab.dataset.helpTab ?? "");
        const start = [savedTab(tabSet(box)), readersSystem()].find((slug) => slug !== "" && slugs.includes(slug));
        if (start) {
            showTab(box, start);
        }
    }
    markScrollBoxes(scope);
}

/**
 * Loads a page's shots once the rest of it has loaded, because a shot the reader never scrolled
 * to prints as an empty frame. The other theme's files stay unloaded.
 *
 * @param {Document} [doc]
 * @returns {void}
 */
export function loadHelpShots(doc = document) {
    const view = doc.defaultView || window;
    const load = () => {
        for (const image of doc.querySelectorAll(".help-page img")) {
            if (image instanceof HTMLImageElement && view.getComputedStyle(image).display !== "none") {
                image.loading = "eager";
            }
        }
    };
    if (doc.readyState === "complete") {
        load();
    } else {
        view.addEventListener("load", load, {once: true});
    }
}

/**
 * Scrolls the help's menu to the page on screen, which a long menu hides.
 *
 * @param {Document} [doc]
 * @returns {void}
 */
export function showCurrentHelpPage(doc = document) {
    const current = doc.querySelector("[data-help-menu] [aria-current='page']");
    const menu = current?.closest("[data-help-menu]");
    if (!(current instanceof HTMLElement) || !(menu instanceof HTMLElement)) {
        return;
    }
    const box = menu.getBoundingClientRect();
    const link = current.getBoundingClientRect();
    if (link.bottom > box.bottom) {
        menu.scrollTop += link.top - box.top - box.height / 2;
    }
}

/**
 * Follows the widths of the boxes on a document.
 *
 * @param {Document} [doc]
 * @returns {void}
 */
export function installHelpBody(doc = document) {
    doc.addEventListener("toggle", () => markScrollBoxes(doc), true);
    (doc.defaultView || window).addEventListener("resize", () => markScrollBoxes(doc));
}

/**
 * Shows one version of a help page's step and keeps the choice. Every block in the same panel, or
 * on the same page outside it, with the same tabs switches with it, so a reader who chose Windows
 * reads Windows all the way down.
 *
 * @param {HTMLElement} button the tab that was chosen
 * @returns {void}
 */
export function chooseHelpTab(button) {
    const box = button.closest("[data-help-tabs]");
    const slug = button.dataset.helpTab;
    const scope = box?.closest("#help-panel") ?? box?.ownerDocument.body;
    if (!box || !scope || !slug) {
        return;
    }
    const set = tabSet(box);
    for (const candidate of scope.querySelectorAll("[data-help-tabs]")) {
        if (tabSet(candidate) === set) {
            showTab(candidate, slug);
        }
    }
    try {
        window.localStorage.setItem(TAB_STORAGE_PREFIX + set, slug);
    } catch {
        // A blocked store keeps the tabs working for this page.
    }
    markScrollBoxes(scope);
}

/**
 * The arrow keys, Home and End move among a step's tabs and choose the one they reach.
 *
 * @param {KeyboardEvent} event
 * @returns {void}
 */
function onTabKey(event) {
    const tab = event.target instanceof Element ? event.target.closest("[data-help-tab]") : null;
    const box = tab?.closest("[data-help-tabs]");
    if (!(tab instanceof HTMLElement) || !box || event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }
    const tabs = tabsOf(box);
    const at = tabs.indexOf(tab);
    /** @type {Record<string, number>} */
    const targets = {ArrowRight: at + 1, ArrowLeft: at - 1 + tabs.length, Home: 0, End: tabs.length - 1};
    const target = targets[event.key];
    if (target === undefined) {
        return;
    }
    event.preventDefault();
    const next = tabs[target % tabs.length];
    chooseHelpTab(next);
    next.focus();
}

/**
 * Opens a shot at its full size over everything else. A click anywhere or Escape closes it.
 *
 * @param {HTMLElement} button the shot
 * @returns {void}
 */
export function openHelpShot(button) {
    const doc = button.ownerDocument;
    const view = doc.defaultView || window;
    const shown = Array.from(button.querySelectorAll("img")).find((image) => view.getComputedStyle(image).display !== "none");
    if (!shown) {
        return;
    }
    closeHelpShot();
    lightboxOpener = button;
    lightbox = doc.createElement("div");
    lightbox.className = "modal-backdrop modal-backdrop--viewer";
    lightbox.setAttribute("role", "dialog");
    lightbox.setAttribute("aria-modal", "true");
    lightbox.setAttribute("aria-labelledby", "help-lightbox-title");
    lightbox.dataset.action = "help.shot-close";
    lightbox.innerHTML = '<div class="modal-content modal-content--viewer help-lightbox">'
        + `<div class="modal-header modal-header--sm">${modalTitleHtml(shown.alt, {id: "help-lightbox-title", extra: "modal-title--sm"})}`
        + `${modalCloseHtml({label: "Close picture", action: "help.shot-close"})}</div>`
        + `<img class="help-lightbox-image" src="${escapeHtml(shown.currentSrc || shown.src)}" alt="${escapeHtml(shown.alt)}" draggable="false"></div>`;
    doc.body.appendChild(lightbox);
    lightboxLayer = pushLayer({element: lightbox, dismiss: closeHelpShot, returnFocus: button});
    const close = lightbox.querySelector(".modal-close");
    if (close instanceof HTMLElement) {
        close.focus({preventScroll: true});
    }
}

/** Closes the open shot, and gives the focus back to it when the lightbox held it. */
export function closeHelpShot() {
    if (lightbox === null) {
        return;
    }
    const doc = lightbox.ownerDocument;
    const hadFocus = lightbox.contains(doc.activeElement);
    const opener = lightboxOpener;
    lightboxLayer?.release();
    lightboxLayer = null;
    lightbox.remove();
    lightbox = null;
    lightboxOpener = null;
    if (hadFocus && opener?.isConnected) {
        opener.focus({preventScroll: true});
    }
}

/**
 * @param {Element} box
 * @returns {HTMLElement[]}
 */
function tabsOf(box) {
    return Array.from(box.querySelectorAll("[data-help-tab]"), (tab) => /** @type {HTMLElement} */ (tab));
}

/**
 * The labels of a block's tabs, which tell its set from another.
 *
 * @param {Element} box
 * @returns {string}
 */
function tabSet(box) {
    return tabsOf(box).map((tab) => tab.dataset.helpTab).join(",");
}

/**
 * @param {Element} box
 * @param {string} slug
 * @returns {void}
 */
function showTab(box, slug) {
    for (const tab of tabsOf(box)) {
        const on = tab.dataset.helpTab === slug;
        tab.setAttribute("aria-selected", String(on));
        tab.classList.toggle("is-active", on);
        tab.tabIndex = on ? 0 : -1;
    }
    for (const panel of box.querySelectorAll("[data-help-tab-panel]")) {
        panel.toggleAttribute("hidden", /** @type {HTMLElement} */ (panel).dataset.helpTabPanel !== slug);
    }
}

/**
 * @param {string} set
 * @returns {string}
 */
function savedTab(set) {
    try {
        return window.localStorage.getItem(TAB_STORAGE_PREFIX + set) ?? "";
    } catch {
        return "";
    }
}

/**
 * The reader's own system as a tab names it, or "" for one no tab set names.
 *
 * An iPad names itself a Macintosh too, and only its touch screen tells it from a Mac, which is
 * how the website's download page tells the two apart.
 *
 * @returns {string}
 */
function readersSystem() {
    const agent = window.navigator.userAgent;
    if (agent.includes("Windows")) {
        return "windows";
    }
    if (agent.includes("Macintosh") && !(window.navigator.maxTouchPoints >= 2)) {
        return "mac";
    }
    return agent.includes("Linux") ? "linux" : "";
}

/**
 * A table too wide for its column breaks its labels and its code between their words. A box that
 * is still too wide takes the focus, so the arrow keys scroll it, because Safari gives such a box
 * no tab stop of its own.
 *
 * @param {ParentNode} scope
 * @returns {void}
 */
export function markScrollBoxes(scope) {
    const tables = Array.from(scope.querySelectorAll(".help-table-box"));
    for (const box of tables) {
        box.classList.remove(TIGHT);
    }
    // Every width is read before a class is set, so a page of tables is laid out twice at most.
    for (const box of tables.filter(isTooWide)) {
        box.classList.add(TIGHT);
    }
    for (const box of scope.querySelectorAll(SCROLL_BOXES)) {
        if (!(box instanceof HTMLElement)) {
            continue;
        }
        if (isTooWide(box)) {
            box.tabIndex = 0;
        } else {
            box.removeAttribute("tabindex");
        }
    }
}

/**
 * Whether what a box holds is wider than the box.
 *
 * @param {Element} box
 * @returns {boolean}
 */
function isTooWide(box) {
    return box.scrollWidth > box.clientWidth + 1;
}
