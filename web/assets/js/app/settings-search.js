/**
 * The global settings search: the popover in the settings page header, and the highlight the
 * page it opens wears on arrival.
 *
 * HTMX fetches the results and swaps them into `#settings-search-results`, and each result
 * is a real link, so a click and a middle click already work with nothing running. This
 * module adds what markup cannot: opening and pinning the popover, the Search shortcut as the
 * way in, the arrow keys and Enter over the result list, Escape as the way out, and, on the
 * page a result opens, scrolling to that setting's row and marking it.
 *
 * It binds on every settings page, because the box is in every settings page header, and it
 * does nothing on a page that renders none.
 *
 * The contract is docs/SETTINGS_UI.md, "The global search".
 */

import {openOptionLines} from "app/option-lines";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {openMenu} from "app/menu-controller";
import {registerShortcut} from "app/shortcuts";

/** The box in the page header, the popover it opens, and the pieces inside it. */
const BOX_SELECTOR = "[data-settings-search-open]";
const POPOVER_ID = "settings-search-popover";
const INPUT_ID = "settings-search-input";
const RESULTS_ID = "settings-search-results";
const ROW_SELECTOR = ".settings-search-row";

/** The class on the result row the arrow keys are standing on. */
const HIGHLIGHT_CLASS = "is-highlighted";

/** The class the opened setting's row wears while the reader's eye finds it. */
const TARGET_CLASS = "is-search-target";

/** The query parameter a result link carries the opened setting's key in. */
const KEY_PARAM = "setting";

/** How long the arrival highlight stays on the row, in ms. Longer than the scroll. */
const TARGET_MS = 2600;

/**
 * How long a page that opened on a section waits for the row it names to load, in ms. A row
 * such as File History on Database arrives with the page's own first requests, so a row not
 * there by then is one this state of the page does not draw.
 */
const LATE_ROW_MS = 15000;

/** A setting target uses letters, digits, dots, underscores, and the hyphens of a section id. */
const KEY_PATTERN = /^[a-z0-9_.-]+$/i;

/**
 * Binds the settings search on the current page.
 *
 * @returns {void}
 */
export function initSettingsSearch() {
    highlightOpenedSetting();

    const box = document.querySelector(BOX_SELECTOR);
    const popover = document.getElementById(POPOVER_ID);
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById(INPUT_ID));
    const results = document.getElementById(RESULTS_ID);
    if (!(box instanceof HTMLElement) || !(popover instanceof HTMLElement) || !input || !results) {
        return;
    }

    /** @type {(() => void) | null} */
    let untrack = null;

    /** @returns {Array<HTMLAnchorElement>} */
    function rows() {
        return /** @type {Array<HTMLAnchorElement>} */ (Array.from(results.querySelectorAll(ROW_SELECTOR)));
    }

    /** @returns {HTMLAnchorElement | null} */
    function activeRow() {
        const row = results.querySelector(ROW_SELECTOR + "." + HIGHLIGHT_CLASS);
        return row instanceof HTMLAnchorElement ? row : null;
    }

    /**
     * Marks one row as the one Enter opens, and brings it into view.
     *
     * @param {HTMLAnchorElement | null} row
     */
    function activate(row) {
        for (const candidate of rows()) {
            const active = candidate === row;
            candidate.classList.toggle(HIGHLIGHT_CLASS, active);
            candidate.setAttribute("aria-selected", active ? "true" : "false");
        }
        if (row) {
            row.scrollIntoView({block: "nearest"});
        }
    }

    /**
     * Moves the active row by `step`, wrapping at both ends.
     *
     * @param {number} step
     */
    function move(step) {
        const all = rows();
        if (all.length === 0) {
            return;
        }
        const current = all.indexOf(/** @type {HTMLAnchorElement} */ (activeRow()));
        const next = current === -1
            ? (step > 0 ? 0 : all.length - 1)
            : (current + step + all.length) % all.length;
        activate(all[next]);
    }

    function isOpen() {
        return !popover.hidden;
    }

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let escapeLayer = null;

    /** Shows the popover under the box and puts the caret in its field. */
    function open() {
        if (isOpen()) {
            input.focus();
            input.select();
            return;
        }
        popover.hidden = false;
        box.setAttribute("aria-expanded", "true");
        box.classList.add("btn--active");
        // The menu controller closes any other open menu and closes the popover on an outside
        // click. Escape closes it rather than the modal or the panel underneath it.
        escapeLayer = openMenu({element: popover, anchor: box, dismiss: close});
        pinPopoverToAnchor(box, popover);
        untrack = trackAnchor(box, popover);
        input.focus();
        input.select();
    }

    /** Hides the popover, leaving the typed text so reopening resumes where it stopped. */
    function close() {
        if (!isOpen()) {
            return;
        }
        const hadFocus = popover.contains(document.activeElement);
        escapeLayer?.release();
        escapeLayer = null;
        popover.hidden = true;
        box.setAttribute("aria-expanded", "false");
        box.classList.remove("btn--active");
        if (untrack) {
            untrack();
            untrack = null;
        }
        unpinPopover(popover);
        if (hadFocus) {
            box.focus();
        }
    }

    box.addEventListener("click", function () {
        if (isOpen()) {
            close();
            return;
        }
        open();
    });

    input.addEventListener("keydown", function (event) {
        if (event.key === "ArrowDown") {
            event.preventDefault();
            move(1);
            return;
        }
        if (event.key === "ArrowUp") {
            event.preventDefault();
            move(-1);
            return;
        }
        if (event.key === "Enter") {
            // Always prevented: the field is outside every form, so the default would be
            // nothing, and a hit with no row activated opens the best one.
            event.preventDefault();
            const row = activeRow() || rows()[0];
            if (row) {
                window.location.assign(row.href);
            }
        }
    });

    // The first hit is activated as each result set lands, so Enter after typing opens the
    // best match without an arrow key first, and the popover is repinned because its height
    // has just changed.
    results.addEventListener("htmx:afterSwap", function () {
        activate(rows()[0] || null);
        if (isOpen()) {
            pinPopoverToAnchor(box, popover);
        }
    });

    results.addEventListener("mousemove", function (event) {
        const row = event.target instanceof Element ? event.target.closest(ROW_SELECTOR) : null;
        if (row instanceof HTMLAnchorElement && row !== activeRow()) {
            activate(row);
        }
    });

    // Search, which "/" runs by default, opens the settings search on a settings page. It is
    // registered after the top search's handler, so it runs first.
    registerShortcut("search.focus", "settings-search", {
        run: () => {
            if (!box.isConnected || isOpen()) {
                return false;
            }
            open();
            return true;
        },
    });

}

/**
 * Scrolls to the target named by `?setting=` and highlights its row, section, or button.
 * Controls use posted keys, a row, a section, or a button can declare a key, and a section
 * is also reached by its id.
 * Hidden advanced rows are revealed without changing the saved preference, and a folded
 * option list in the row opens, because the word the search matched may be in it.
 * @returns {void}
 */
function highlightOpenedSetting() {
    const key = new URLSearchParams(window.location.search).get(KEY_PARAM);
    if (!key || !KEY_PATTERN.test(key)) {
        return;
    }

    const row = rowForKey(key);
    if (!row) {
        return;
    }

    reveal(row);

    // The browser scrolls to the link's #section as the page finishes loading, which cancels
    // a scroll started before it and leaves a row low in a long section below the fold.
    const arrive = function () {
        mark(row);
        if (row.matches(".settings-section") && !sectionNamed(key)) {
            awaitLateRow(key, row);
        }
    };
    if (document.readyState === "complete") {
        arrive();
        return;
    }
    window.addEventListener("load", function () {
        window.requestAnimationFrame(arrive);
    }, {once: true});
}

/**
 * Shows a row the page hides as advanced, without changing the saved preference, and opens a
 * folded option list in it, because the word the search matched may be in it.
 *
 * @param {HTMLElement} row
 * @returns {void}
 */
function reveal(row) {
    const page = row.closest(".settings-page");
    if (page instanceof HTMLElement && row.offsetParent === null) {
        page.removeAttribute("data-hide-advanced");
        const toggle = /** @type {HTMLInputElement|null} */ (document.getElementById("show-advanced-toggle"));
        if (toggle) {
            toggle.checked = true;
        }
    }
    openOptionLines(row);
}

/**
 * Scrolls to a row, section, or button and highlights it for a moment.
 *
 * @param {HTMLElement} target
 * @returns {void}
 */
function mark(target) {
    target.scrollIntoView({block: "center", behavior: "smooth"});
    target.classList.add(TARGET_CLASS);
    window.setTimeout(function () {
        target.classList.remove(TARGET_CLASS);
    }, TARGET_MS);
}

/**
 * Marks the row a key names once the page loads it, when the page opened on its section
 * because the row was not there yet, such as a row a section fills in after the page opens.
 * The section keeps its mark until then, and the page stops waiting after {@see LATE_ROW_MS}.
 *
 * @param {string} key
 * @param {HTMLElement} section The section that stood in for the row.
 * @returns {void}
 */
function awaitLateRow(key, section) {
    const page = section.closest(".settings-page");
    if (!(page instanceof HTMLElement) || typeof MutationObserver !== "function") {
        return;
    }
    const observer = new MutationObserver(function () {
        const row = rowForKey(key);
        if (row === null || row.matches(".settings-section")) {
            return;
        }
        stop();
        section.classList.remove(TARGET_CLASS);
        reveal(row);
        mark(row);
    });
    const timer = window.setTimeout(stop, LATE_ROW_MS);
    function stop() {
        observer.disconnect();
        window.clearTimeout(timer);
    }
    observer.observe(page, {childList: true, subtree: true});
}

/**
 * The `.settings-row` holding one setting, the section or the button that declares it, the
 * section the key names, or null.
 *
 * A row the page draws only in some states, such as the Plex address while the provider is
 * off, is not there to find, so the section the link names stands in for it.
 *
 * @param {string} key
 * @returns {HTMLElement | null}
 */
function rowForKey(key) {
    const declared = document.querySelector(`.settings-page [data-setting-key~="${key}"]`);
    if (declared instanceof HTMLElement) {
        return declared;
    }

    const control = document.querySelector(`.settings-page [name="${key}"]`);
    const row = control instanceof HTMLElement ? control.closest(".settings-row") : null;
    if (row instanceof HTMLElement) {
        return row;
    }

    return sectionNamed(key) || sectionNamed(window.location.hash.slice(1));
}

/**
 * The settings section with this id on the page, or null.
 *
 * @param {string} id
 * @returns {HTMLElement | null}
 */
function sectionNamed(id) {
    if (!id || !KEY_PATTERN.test(id)) {
        return null;
    }
    const section = document.getElementById(id);
    return section instanceof HTMLElement && section.matches(".settings-page .settings-section") ? section : null;
}
