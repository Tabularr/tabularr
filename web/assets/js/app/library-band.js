/**
 * The library band: the media panel's idle view, its shelf, the peek and the drawer.
 *
 * A mouse opens the first peek when it slides sideways from one poster into the next or comes to
 * rest on a poster, as app/peek-intent decides, so a pointer passing over the shelf opens
 * nothing. A touch opens it 280 ms after it lands on a poster. Once the peek is open, the next
 * poster opens 60 ms after the pointer reaches it, and the peek closes 220 ms after the pointer
 * has left both the poster and the card. Each title's card is fetched once from
 * `/partials/title/{id}/peek`. A poster click, or Open in the Table on the card, opens the title
 * in the table.
 *
 * The shelf scrolls sideways. A wheel turned over it scrolls it while it has further to go, a
 * trackpad or a touch swipes it, and a step button at an end with more past it moves it a row
 * less a poster. The strip carries `data-more-start` and `data-more-end` while there is more
 * either way, which fade that end. A scroll closes the peek, whose poster has moved.
 *
 * Explore Library opens the drawer under the header. The drawer is what the panel's sheet
 * holds under the library band, as the tabs' panes are under the others, so
 * app/media-panel-sheet holds whether it is open, sizes the frame through the shell's `data-sheet` and announces each change, and this
 * module shows the drawer while the library band does. Its chevron or a row click closes it,
 * the row click unless the panel's Keep Open pin is on, and Escape does not. With the pin a
 * sheet open at a band's tabs comes back as the drawer. A new render of the band, for another library or fresh
 * figures, keeps the drawer as it was, at the section last shown, and a page load opens it at
 * the section the browser last showed, with the pin on reopening it as it was left.
 *
 * The growth charts of Overview and History belong to app/growth-chart.
 */

import {registerActions} from "app/actions";
import {pushLayer} from "app/escape-layers";
import {closeSheet, drawerSection, openDrawerSheet, rememberDrawerSection, sheetIsOpen, syncKeepOpenButtons} from "app/media-panel-sheet";
import {pathNavOpenTitle} from "app/path-nav";
import {PeekIntent} from "app/peek-intent";

const OPEN_DELAY_MS = 280;
const SWITCH_DELAY_MS = 60;
const CLOSE_DELAY_MS = 220;
/** The gap the peek keeps from the band's right edge. */
const PEEK_EDGE_PX = 8;
/** How close to an end of the shelf counts as at it, against rounding of the scroll offset. */
const SHELF_END_PX = 2;

let shownSection = "";
/** @type {import("app/escape-layers").EscapeLayer|null} */
let peekLayer = null;
let openTimer = 0;
let closeTimer = 0;
let restTimer = 0;
let peekTitleId = "";
/** The kind of pointer that moved last, so a touch keeps its own delay. */
let pointerType = "mouse";
let intent = new PeekIntent();
/** @type {Map<string, Promise<string>>} */
const cards = new Map();
/** Watches the shown shelf's width, which decides whether it has more to show. */
const shelfResize = typeof ResizeObserver === "function" ? new ResizeObserver((entries) => entries.forEach((entry) => syncShelf(/** @type {HTMLElement} */ (entry.target)))) : null;
/** @returns {HTMLElement|null} */
function frame() {
    return document.querySelector("#media-panel-shell .media-panel-frame");
}

/** @returns {HTMLElement|null} */
function band() {
    return document.querySelector("#library-stats-panel .library-stats-panel");
}

/** @returns {HTMLElement|null} */
function peek() {
    return document.getElementById("library-stats-peek");
}

/**
 * Sets up a band HTMX has just swapped in.
 *
 * @param {HTMLElement} panel
 */
function mount(panel) {
    const section = drawerSection() || shownSection;
    if (section !== "") {
        showSection(panel, section);
    }
    mountShelf(panel);
    syncKeepOpenButtons();
    syncDrawer();
    closePeek();
}

/**
 * Lets a new band's shelf scroll: a wheel over it turns into a sideways scroll, and its ends
 * are marked as it moves or resizes.
 *
 * @param {HTMLElement} panel
 */
function mountShelf(panel) {
    const row = panel.querySelector(".library-stats-shelf__row");
    if (!(row instanceof HTMLElement)) {
        return;
    }
    row.addEventListener("scroll", () => {
        syncShelf(row);
        closePeek();
    }, {passive: true});
    ["pointerover", "pointerdown", "pointermove", "pointerleave"].forEach((type) => {
        row.addEventListener(type, (event) => shelfPointer(row, /** @type {PointerEvent} */ (event)));
    });
    row.addEventListener("wheel", (event) => {
        if (Math.abs(event.deltaY) <= Math.abs(event.deltaX)) {
            return;
        }
        const room = event.deltaY < 0 ? row.scrollLeft : row.scrollWidth - row.clientWidth - row.scrollLeft;
        if (room > SHELF_END_PX) {
            event.preventDefault();
            row.scrollLeft += event.deltaY;
        }
    }, {passive: false});
    shelfResize?.disconnect();
    shelfResize?.observe(row);
    syncShelf(row);
}

/**
 * Marks the ends of a shelf with more past them, and shows their step buttons.
 *
 * @param {HTMLElement} row
 */
function syncShelf(row) {
    const strip = row.parentElement;
    if (!strip) {
        return;
    }
    const moreStart = row.scrollLeft > SHELF_END_PX;
    const moreEnd = row.scrollWidth - row.clientWidth - row.scrollLeft > SHELF_END_PX;
    strip.toggleAttribute("data-more-start", moreStart);
    strip.toggleAttribute("data-more-end", moreEnd);
    const back = strip.querySelector(".library-stats-shelf__step--back");
    const next = strip.querySelector(".library-stats-shelf__step--next");
    if (back instanceof HTMLElement) {
        back.hidden = !moreStart;
    }
    if (next instanceof HTMLElement) {
        next.hidden = !moreEnd;
    }
}

/**
 * Moves the shelf a row less one poster toward the step button's end, so the last poster
 * seen stays in sight.
 *
 * @param {HTMLElement} button
 */
function stepShelf(button) {
    const row = button.closest(".library-stats-shelf__strip")?.querySelector(".library-stats-shelf__row");
    if (!(row instanceof HTMLElement)) {
        return;
    }
    const poster = row.querySelector(".library-stats-shelf__item");
    const distance = Math.max(row.clientWidth - (poster instanceof HTMLElement ? poster.offsetWidth * 2 : 0), row.clientWidth / 2);
    row.scrollBy({left: Number(button.dataset.step || 1) * distance, behavior: "smooth"});
}

/** @param {boolean} open */
function setDrawer(open) {
    if (open) {
        openDrawerSheet();
    } else {
        closeSheet();
    }
}

/** Shows the drawer while the panel's sheet is open under the library band. */
function syncDrawer() {
    const drawer = document.getElementById("library-stats-drawer");
    const shown = drawer !== null && sheetIsOpen() && frame()?.dataset.view === "idle";
    if (drawer) {
        drawer.hidden = !shown;
    }
    document.querySelectorAll('[data-action="library-band.toggle-drawer"]').forEach((button) => {
        button.setAttribute("aria-expanded", shown ? "true" : "false");
        button.classList.toggle("is-active", shown);
    });
}

/**
 * @param {HTMLElement} panel
 * @param {string} section
 */
function showSection(panel, section) {
    const chosen = panel.querySelector(`.library-stats-drawer__nav [data-section="${CSS.escape(section)}"]`);
    if (!(chosen instanceof HTMLElement)) {
        return;
    }
    shownSection = section;
    rememberDrawerSection(section);
    panel.querySelectorAll(".library-stats-drawer__nav [data-section]").forEach((item) => {
        const active = item === chosen;
        item.classList.toggle("is-active", active);
        item.setAttribute("aria-current", active ? "true" : "false");
    });
    panel.querySelectorAll("[data-library-section]").forEach((element) => {
        /** @type {HTMLElement} */ (element).hidden = element.getAttribute("data-library-section") !== section;
    });
}

/**
 * The card of one title, fetched once. A failed fetch is forgotten, so the next hover asks
 * again.
 *
 * @param {string} titleId
 * @returns {Promise<string>}
 */
function cardHtml(titleId) {
    let card = cards.get(titleId);
    if (!card) {
        card = fetch(`/partials/title/${encodeURIComponent(titleId)}/peek`, {
            credentials: "same-origin",
            headers: {"HX-Request": "true", "X-Requested-With": "XMLHttpRequest"},
        }).then((response) => {
            if (!response.ok) {
                throw new Error("Peek request failed with status " + response.status);
            }
            return response.text();
        });
        card.catch(() => cards.delete(titleId));
        cards.set(titleId, card);
    }
    return card;
}

/** @returns {boolean} Whether the peek is showing. */
function peekShown() {
    const card = peek();
    return card !== null && !card.hidden;
}

/**
 * Feeds a mouse's or a pen's move over the shelf's row to the intent rule, which opens the
 * first peek. A touch is left to its delay, and an open peek to its switch.
 *
 * @param {HTMLElement} row
 * @param {PointerEvent} event
 */
function shelfPointer(row, event) {
    pointerType = event.pointerType || "mouse";
    if (pointerType === "touch") {
        return;
    }
    const target = event.type === "pointerleave" || !(event.target instanceof Element) ? null : event.target.closest(".library-stats-shelf__item");
    const item = target instanceof HTMLElement && row.contains(target) ? target : null;
    const bounds = row.getBoundingClientRect();
    const verdict = intent.sample({
        t: event.timeStamp,
        x: event.clientX,
        y: event.clientY,
        titleId: item?.dataset.titleId || "",
        row: event.type !== "pointerleave" && event.clientY >= bounds.top && event.clientY <= bounds.bottom,
    });
    window.clearTimeout(restTimer);
    if (verdict === null || peekShown() || item === null) {
        return;
    }
    if ("open" in verdict) {
        window.clearTimeout(openTimer);
        void openPeek(item);
        return;
    }
    const restAt = verdict.restAt;
    restTimer = window.setTimeout(() => {
        if (intent.due(restAt) !== null && !peekShown()) {
            void openPeek(item);
        }
    }, Math.max(0, restAt + intent.figures.restSlackMs - event.timeStamp));
}

/** @param {HTMLElement} item */
function enterPoster(item) {
    window.clearTimeout(closeTimer);
    window.clearTimeout(openTimer);
    const open = peekShown();
    if (open && item.dataset.titleId === peekTitleId) {
        return;
    }
    if (open) {
        openTimer = window.setTimeout(() => void openPeek(item), SWITCH_DELAY_MS);
    } else if (pointerType === "touch") {
        openTimer = window.setTimeout(() => void openPeek(item), OPEN_DELAY_MS);
    }
}

function leavePeek() {
    window.clearTimeout(openTimer);
    window.clearTimeout(closeTimer);
    closeTimer = window.setTimeout(closePeek, CLOSE_DELAY_MS);
}

/** @param {HTMLElement} item */
async function openPeek(item) {
    const card = peek();
    const titleId = item.dataset.titleId || "";
    if (!card || titleId === "" || titleId === "0") {
        return;
    }
    peekTitleId = titleId;
    let html;
    try {
        html = await cardHtml(titleId);
    } catch {
        return;
    }
    if (peekTitleId !== titleId || !item.isConnected) {
        return;
    }
    card.innerHTML = html;
    card.hidden = false;
    document.querySelectorAll(".library-stats-shelf__item.is-active").forEach((other) => other.classList.remove("is-active"));
    item.classList.add("is-active");
    placePeek(card, item);
    if (!peekLayer?.isOpen()) {
        peekLayer = pushLayer({element: card, dismiss: closePeek, passive: true});
    }
}

/**
 * Hangs the peek under its poster, kept inside the band.
 *
 * @param {HTMLElement} card
 * @param {HTMLElement} item
 */
function placePeek(card, item) {
    const host = card.offsetParent;
    if (!(host instanceof HTMLElement)) {
        return;
    }
    const left = item.getBoundingClientRect().left - host.getBoundingClientRect().left;
    const widest = host.clientWidth - card.offsetWidth - PEEK_EDGE_PX;
    card.style.left = `${Math.max(PEEK_EDGE_PX, Math.min(left, widest))}px`;
}

function closePeek() {
    window.clearTimeout(openTimer);
    window.clearTimeout(closeTimer);
    window.clearTimeout(restTimer);
    intent = new PeekIntent();
    peekTitleId = "";
    const card = peek();
    if (card) {
        card.hidden = true;
    }
    document.querySelectorAll(".library-stats-shelf__item.is-active").forEach((item) => item.classList.remove("is-active"));
    peekLayer?.release();
    peekLayer = null;
}

/**
 * Opens a poster's title, which is a jump that drops what the Opening a Title switches say.
 *
 * @param {HTMLElement} element
 */
function openTitle(element) {
    const titleId = Number(element.dataset.titleId || 0);
    const titlePath = element.dataset.titlePath || "";
    if (titleId < 1 || titlePath === "") {
        return;
    }
    closePeek();
    pathNavOpenTitle(titleId, element.dataset.titleName || "", titlePath);
}

document.addEventListener("media-panel:sheet", syncDrawer);
document.addEventListener("media-panel:layout", (event) => {
    if (/** @type {CustomEvent} */ (event).detail?.layout !== "idle") {
        closePeek();
    }
    syncDrawer();
});

registerActions({
    "library-band.mount": (element) => mount(element),
    "library-band.toggle-drawer": () => setDrawer(!sheetIsOpen()),
    "library-band.close-drawer": () => setDrawer(false),
    "library-band.section": (element) => {
        const panel = band();
        if (panel) {
            showSection(panel, element.dataset.section || "");
        }
    },
    "library-band.peek-enter": (element) => {
        if (element.id === "library-stats-peek") {
            window.clearTimeout(closeTimer);
            return;
        }
        enterPoster(element);
    },
    "library-band.peek-leave": () => leavePeek(),
    "library-band.open-title": (element) => openTitle(element),
    "library-band.shelf-step": (element) => stepShelf(element),
});

export {closePeek, setDrawer};
