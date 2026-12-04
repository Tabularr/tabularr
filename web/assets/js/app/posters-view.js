/**
 * The Posters view's controls: what it sorts by, how large its cards are, and the place a step into
 * a title comes back to.
 *
 * The size is a setting, so a choice made here is the one the settings page shows and the next
 * visit opens with. The place is in the history entry the step leaves, as the sort is.
 */

import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {dom} from "app/dom";
import {chooseView, refreshMediaTable, setAdditionalFiles} from "app/filters";
import {physicalTop} from "app/grid-geometry";
import {getMediaGrid} from "app/media-grid";
import {focusRowKey, getFocusedKey} from "app/row-focus";
import {wireScrollEdges} from "app/scroll-edges";
import {setTempFilterRules} from "app/temp-filter";
import {TABLE_SORT_REASON} from "app/table-sort";
import {toast} from "app/toast";

/**
 * @typedef {object} PostersPlace where the Posters view stood when a step left it
 * @property {number} first the first title in view
 * @property {number} offset how far the view had scrolled into that title's line
 * @property {string} focus the focused card, as app/row-focus names it
 */

/** The shell while the table shows titles, or null. */
function postersShell() {
    const shell = document.querySelector("#media-table-wrapper .virtual-table-shell[data-view=\"posters\"]");
    return shell instanceof HTMLElement ? shell : null;
}

/**
 * Where the Posters view stands, or null when the table shows something else. A step into a title
 * comes back to that title's card.
 *
 * @param {string} [target] the folder the step goes to
 * @returns {PostersPlace | null}
 */
export function postersPlace(target = "") {
    const grid = postersShell() === null ? null : getMediaGrid();
    if (grid === null) {
        return null;
    }
    const first = grid.visibleRange().first;
    const entered = target !== "" && grid.indexOfId(target) >= 0;
    return {first, offset: grid.frame.top - grid.topOf(first), focus: entered ? "path:" + target : getFocusedKey()};
}

/**
 * Writes the place into the history entry a step is about to leave. The place is read before the
 * step clears the focus.
 *
 * @param {PostersPlace | null} place
 */
export function keepPostersPlace(place) {
    if (place !== null) {
        history.replaceState({...history.state, postersPlace: place}, "");
    }
}

/** The place the entry a history step came to holds, until the table it asked for is drawn. @type {PostersPlace | null} */
let returning = null;

/**
 * Says where the Posters view about to be drawn stood, which a history step reads from the entry it
 * came to and the path bar's Back and Forward from their own list.
 *
 * @param {PostersPlace | null | undefined} [place]
 */
export function returnToPostersPlace(place = /** @type {{postersPlace?: PostersPlace} | null} */ (history.state)?.postersPlace) {
    returning = place && Number.isFinite(place.first) ? place : null;
}

/** Puts a Posters view just drawn back where the history step left it. */
export function restorePostersPlace() {
    const place = returning;
    returning = null;
    const grid = place === null || postersShell() === null ? null : getMediaGrid();
    if (place === null || grid === null) {
        return;
    }
    const offset = Number.isFinite(place.offset) ? Math.max(0, Math.min(place.offset, grid.rowHeight)) : 0;
    const top = grid.topOf(Math.min(place.first, Math.max(0, grid.rowCount - 1))) + offset;
    grid.shell.scrollTop = physicalTop(top, grid.canvasHeight, grid.heights);
    grid.invalidate();
    if (place.focus !== "") {
        focusRowKey(place.focus);
    }
}

/**
 * Saves one of the view's settings.
 *
 * @param {string} key
 * @param {string} value
 * @returns {Promise<boolean>}
 */
async function save(key, value) {
    try {
        return (await postForm("/settings/save", {key, value})).ok;
    } catch {
        return false;
    }
}

/** @param {HTMLElement} button */
function sortBy(button) {
    const key = button.closest("th")?.dataset.columnKey || "";
    const sort = document.getElementById("filter-posters-sort");
    const dir = document.getElementById("filter-posters-dir");
    const page = document.getElementById("filter-page");
    if (key === "" || !(sort instanceof HTMLInputElement) || !(dir instanceof HTMLInputElement)) {
        return;
    }
    dir.value = sort.value === key && dir.value !== "desc" ? "desc" : "asc";
    sort.value = key;
    if (page instanceof HTMLInputElement) {
        page.value = "1";
    }
    markSortedHeader();
    refreshMediaTable(TABLE_SORT_REASON);
}

/** Marks the header the fields sort by, before the table drawn in that order arrives. */
function markSortedHeader() {
    const sort = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-posters-sort"));
    const dir = /** @type {HTMLInputElement | null} */ (document.getElementById("filter-posters-dir"));
    const headers = [...(postersShell()?.querySelectorAll("thead th[data-column-key]") ?? [])];
    // The options button stands in the tint of the name beside it.
    postersShell()?.querySelector("thead th.col-select")?.classList.toggle("is-before-pinned", headers[0]?.getAttribute("data-column-key") === sort?.value);
    headers.forEach((header) => {
        if (header instanceof HTMLElement && header.dataset.columnKey === sort?.value) {
            header.setAttribute("aria-sort", dir?.value === "desc" ? "descending" : "ascending");
        } else {
            header.removeAttribute("aria-sort");
        }
    });
}

/**
 * Takes up the strip of a table just drawn: the sort its titles are in, which the server resolved,
 * the marks at the edges it scrolls to, and the sorted name in sight.
 */
export function startPostersStrip() {
    const shell = postersShell();
    if (shell === null) {
        return;
    }
    const sort = document.getElementById("filter-posters-sort");
    const dir = document.getElementById("filter-posters-dir");
    if (sort instanceof HTMLInputElement && dir instanceof HTMLInputElement) {
        sort.value = shell.dataset.postersSort || "";
        dir.value = shell.dataset.postersDir || "asc";
    }
    markSortedHeader();
    const head = shell.querySelector(".posters-head");
    if (head instanceof HTMLElement) {
        wireScrollEdges(head, shell);
    }
    const sorted = shell.querySelector("thead th[aria-sort]");
    if (sorted instanceof HTMLElement) {
        bringNameIntoSight(shell, sorted);
    }
}

/**
 * Scrolls the strip until a name stands whole between the options button and the right edge.
 *
 * @param {HTMLElement} shell
 * @param {HTMLElement} header
 */
function bringNameIntoSight(shell, header) {
    const start = shell.querySelector("thead th.col-select")?.getBoundingClientRect().width ?? 0;
    const mark = Number.parseFloat(getComputedStyle(header).getPropertyValue("--posters-edge-width")) || 0;
    const left = header.offsetLeft - start - mark;
    const right = header.offsetLeft + header.offsetWidth - shell.clientWidth + mark;
    if (shell.scrollLeft > left) {
        shell.scrollLeft = Math.max(0, left);
    } else if (shell.scrollLeft < right) {
        shell.scrollLeft = right;
    }
}

/**
 * Draws the cards at a size and saves it. A failed save puts the size before back.
 *
 * @param {HTMLInputElement} input
 */
async function sizeCards(input) {
    const menu = dom.tableOptionsMenu();
    const before = menu?.dataset.postersCardSize || "medium";
    const apply = (/** @type {string} */ size) => {
        if (menu) {
            menu.dataset.postersCardSize = size;
        }
        const shell = postersShell();
        if (shell) {
            shell.dataset.cardSize = size;
            getMediaGrid()?.restyle();
        }
    };
    apply(input.value);
    if (!(await save("ui.posters_card_size", input.value))) {
        apply(before);
        const old = menu?.querySelector(`input[name="posters-card-size"][value="${before}"]`);
        if (old instanceof HTMLInputElement) {
            old.checked = true;
        }
        toast.error("Could not save Poster Size.");
    }
}

/**
 * Shows the files in no title in Flat view, in place. A click that opens a tab follows the link.
 *
 * @param {HTMLElement} link
 * @param {Event} event
 */
function showUntitled(link, event) {
    const mouse = event instanceof MouseEvent ? event : null;
    if (mouse?.ctrlKey || mouse?.metaKey || mouse?.shiftKey || !(link instanceof HTMLAnchorElement)) {
        return;
    }
    /** @type {unknown} */
    let rules;
    try {
        rules = JSON.parse(new URL(link.href).searchParams.get("temp_filters") ?? "");
    } catch {
        return;
    }
    if (!Array.isArray(rules)) {
        return;
    }
    event.preventDefault();
    setAdditionalFiles("");
    setTempFilterRules(rules, {silent: true});
    chooseView("flat");
}

registerActions({
    "posters-view.untitled": showUntitled,
    "posters-view.sort": (element) => {
        if (element instanceof HTMLElement) {
            sortBy(element);
        }
    },
    "posters-view.card-size": (element) => {
        if (element instanceof HTMLInputElement && element.checked) {
            void sizeCards(element);
        }
    },
});

document.addEventListener("table-sort-changed", markSortedHeader);
// The strip scrolls where the shell does, and a focused name may stand under the options button.
document.addEventListener("focusin", (event) => {
    const header = event.target instanceof Element ? event.target.closest("thead th.posters-head__cell") : null;
    const shell = header instanceof HTMLElement ? postersShell() : null;
    if (shell !== null && header instanceof HTMLElement) {
        bringNameIntoSight(shell, header);
    }
});
