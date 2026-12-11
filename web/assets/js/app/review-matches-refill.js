/**
 * Metadata Matches draws the page a person is on again in place after a Hide or an Unhide took
 * rows off it, so the later rows move up into their place, and the heading's count and
 * the pager follow. The answer of such an action swaps nothing and raises the body event
 * `review-matches-refill`, and the page is fetched again from the address that draws it without
 * moving the address bar, which `#review-matches-params` holds in `data-refill-url`. The server
 * draws the page before it when the page is now past the last, and the address bar then takes that
 * page's address, `data-page-url`, in place of the one it had, so Back still leaves the view.
 *
 * The answer patches the box in place through `app/live-morph` rather than replacing it, so only
 * the rows that left and the rows that come up from below change. Each row pairs by its
 * `data-morph-key`, or a card by its id, and a row that stays is left exactly as it was, with its
 * open Details and a card still open on an order. The card the action was sent from stands where
 * it stood on the screen after the page is drawn again, and when it left the list, the card that
 * took its place in the list stands there, so the box that scrolls the page, the app's layout rather
 * than the window, never jumps, not even to the top. `holdPlace` keeps that place for every redraw
 * of this page: a refill, a card drawn again, a decided card leaving on a live update, and any other
 * swap inside the page, where the first card on the screen keeps its place when nobody acted on
 * one. When the element that held the focus left
 * with its row, the focus moves to the same button of the next row, or of the row before where no
 * row follows, so a person who hides one row after another stays in the list.
 *
 * The page the refill fetches holds the heading `#review-matches-head` with its count, so the
 * heading's own request on the count event of the same action is canceled, and so is the one on
 * the live update of that action, which names the title of the row the action was sent from. Each
 * Hide or Unhide then reads the page once, and a count event of any other change still
 * draws the heading again.
 *
 * A decision made in another tab names the titles it took off their views in its live update,
 * and the card of each such title leaves this page, so a card that is already decided never waits
 * here for a second Confirm. The tab that decided puts a line saying what happened in place of the
 * card, which names no title, so that line stays. The live update can reach that tab before the
 * answer does, so the card a decision is sent from stays until its answer replaces it.
 *
 * An Episode Matching card never leaves the page because of what was done on it: a run of Set
 * Episode Order in Plex names the series it set with `redraw`, and a card whose episode order is
 * still being fetched or set in Plex marks its spinner with `data-order-waiting`, and each such
 * card is drawn again in its own place when the run ends or a task ends, the body event
 * `task-run-ended` that app/mercure raises, open on the order it was open on, which its `hx-vals`
 * holds as `card_order`. The card is a live region, so the answer patches it in place and the
 * element that held the focus stays. The card keeps its place on the screen and every other card
 * stays where it is, and a card moves to the view it now belongs to only when the list is loaded again.
 * Until then it says where its series now belongs, from the group of its view, which its `hx-vals`
 * holds as `view_group`. A view with no Episode Matching card, such as the files under Hidden, is
 * drawn again in place instead.
 *
 * Nothing remembers the order a card was open on, so every load of the list draws each card
 * closed. A browser that shows the page again from its back-forward cache shows it as it was left,
 * so on that `pageshow` each open card is drawn again closed.
 */

import {patchLiveRegion} from "app/live-morph";

/** The body event that draws the Episode Matching cards of the titles it names again in place, which Set Episode Order in Media Servers raises when its run ends. */
export const CARDS_EVENT = "episode-order-cards-redraw";

/** The body event a Hide or an Unhide that took rows off the page raises. */
export const REFILL_EVENT = "review-matches-refill";

/**
 * @typedef {{ajax: (verb: string, url: string, options: object) => Promise<void>}} HtmxAjax
 */

/**
 * The title rows and cards of the page, which a patch leaves exactly as they are where they stay.
 * A series of the files under Hidden is patched instead, because an Unhide takes one file row out of it.
 */
const KEPT_ROW = "[data-match-target]";

/** A row the focus can move between: one with a key, or a card with an id. */
const KEYED_ROW = "[data-morph-key], [data-match-target][id]";

/**
 * @param {Element} row
 * @returns {string} The key a row pairs by, as `app/dom-morph` pairs it.
 */
function keyOf(row) {
    return row.getAttribute("data-morph-key") || (row.id !== "" ? "#" + row.id : "");
}

/**
 * Each keyed row that holds an element, the innermost first, with the keys of the rows after and
 * before it, nearest first, so the focus can move on when the row leaves: to another file of the
 * same series first, and to another series when the whole series left.
 *
 * @param {Element|null} element
 * @param {HTMLElement} box
 * @returns {Array<{after: string[], before: string[]}>}
 */
function rowsAround(element, box) {
    const around = [];
    let row = element instanceof Element && box.contains(element) ? element.closest(KEYED_ROW) : null;
    while (row !== null && box.contains(row)) {
        const siblings = Array.from(row.parentElement?.children ?? []).filter((one) => keyOf(one) !== "");
        const at = siblings.indexOf(row);
        around.push({after: siblings.slice(at + 1).map(keyOf), before: siblings.slice(0, at).reverse().map(keyOf)});
        row = row.parentElement?.closest(KEYED_ROW) ?? null;
    }
    return around;
}

/**
 * The live row of a key, as {@see keyOf} names it.
 *
 * @param {HTMLElement} box
 * @param {string} key
 * @returns {Element|null}
 */
function rowByKey(box, key) {
    return key.startsWith("#") ? document.getElementById(key.slice(1)) : box.querySelector(`[data-morph-key="${CSS.escape(key)}"]`);
}

/**
 * Moves the focus to the same button in the row nearest the one that left, the next row first.
 *
 * @param {HTMLElement} box
 * @param {Array<{after: string[], before: string[]}>} around
 * @param {Element} left The element that held the focus.
 */
function focusNearest(box, around, left) {
    const action = left.getAttribute("data-row-action");
    for (const key of around.flatMap((level) => [...level.after, ...level.before])) {
        const row = rowByKey(box, key);
        if (row === null || !box.contains(row)) {
            continue;
        }
        const same = action !== null ? row.querySelector(`[data-row-action="${CSS.escape(action)}"]`) : null;
        const target = same ?? row.querySelector("button:not([disabled]), a[href]");
        if (target instanceof HTMLElement) {
            target.focus({preventScroll: true});
            return;
        }
    }
}

/**
 * Patches the page box to match the page the server drew, leaving every row that stays as it is.
 * A response the patch cannot take, such as one with out-of-band parts, replaces the box's inside.
 *
 * @param {HTMLElement} box
 * @param {string} html
 */
export function patchPage(box, html) {
    const focused = document.activeElement;
    const around = rowsAround(focused, box);
    if (!patchLiveRegion(box, html, "", {keep: KEPT_ROW})) {
        box.innerHTML = html;
        /** @type {{htmx?: {process: (element: Element) => void}}} */ (/** @type {unknown} */ (window)).htmx?.process(box);
    }
    if (around.length > 0 && focused instanceof Element && !focused.isConnected) {
        focusNearest(box, around, focused);
    }
}

/**
 * @param {string} name The data attribute's name in camel case.
 * @returns {string} The value `#review-matches-params` holds, or '' when no view of the page is shown.
 */
function param(name) {
    const params = document.getElementById("review-matches-params");
    return params instanceof HTMLElement ? params.dataset[name] ?? "" : "";
}

/**
 * The nearest box around an element that scrolls, or the document's own scroller when none does.
 *
 * @param {HTMLElement} element
 * @returns {Element}
 */
export function scrollerOf(element) {
    for (let node = element.parentElement; node !== null; node = node.parentElement) {
        if (/(auto|scroll)/.test(getComputedStyle(node).overflowY)) {
            return node;
        }
    }
    return document.scrollingElement ?? document.documentElement;
}

/**
 * The top of the box that scrolls the page on the screen, 0 for the document's own scroller.
 *
 * @param {Element} scroller
 * @returns {number}
 */
function screenTopOf(scroller) {
    return scroller === document.scrollingElement || scroller === document.documentElement ? 0 : scroller.getBoundingClientRect().top;
}

/**
 * The key a card of the page keeps across a redraw: its id, its morph key, or its title.
 *
 * @param {Element} card
 * @returns {string}
 */
function cardKeyOf(card) {
    return keyOf(card) || "title-" + (card.getAttribute("data-match-title") ?? "");
}

/**
 * Notes where a card of the page stands on the screen, and answers the step that puts the page
 * back so it stands there again after a redraw, whatever the redraw did to the scroll. The card is
 * the one an action was sent from, or the first card the screen shows where nobody acted on one.
 * When that card left the list, the card that took its place in the list stands there instead, and
 * a page that has no card left keeps the scroll it had.
 *
 * @param {HTMLElement} box The page's box, `#review-matches`.
 * @param {Element|null} [acted] An element of the card the action was sent from.
 * @returns {() => void}
 */
export function holdPlace(box, acted = null) {
    const scroller = scrollerOf(box);
    const top = scroller.scrollTop;
    const cards = [...box.querySelectorAll(KEPT_ROW)];
    const actedCard = acted instanceof Element ? acted.closest(KEPT_ROW) : null;
    const anchor = actedCard !== null && box.contains(actedCard)
        ? actedCard
        : cards.find((card) => card.getBoundingClientRect().bottom > screenTopOf(scroller)) ?? null;
    if (anchor === null) {
        return () => {
            if (scroller.scrollTop !== top) {
                scroller.scrollTop = top;
            }
        };
    }
    const index = cards.indexOf(anchor);
    const key = cardKeyOf(anchor);
    const offset = anchor.getBoundingClientRect().top - screenTopOf(scroller);
    return () => {
        const now = [...box.querySelectorAll(KEPT_ROW)];
        const same = now.find((card) => cardKeyOf(card) === key) ?? now[Math.min(index, now.length - 1)] ?? null;
        if (same === null) {
            scroller.scrollTop = top;
            return;
        }
        const moved = same.getBoundingClientRect().top - screenTopOf(scroller) - offset;
        if (moved !== 0) {
            scroller.scrollTop += moved;
        }
    };
}

/**
 * Fetches the page shown again into its box, holding the card acted on, or the first card on the
 * screen, where it stood.
 *
 * @param {HtmxAjax} htmx
 * @param {Element|null} [acted] An element of the card the action that took rows off was sent from.
 * @returns {Promise<void>|null} The redraw, or null when there is no page to draw.
 */
export function refillPage(htmx, acted = null) {
    const url = param("refillUrl");
    const box = document.getElementById("review-matches");
    if (url === "" || !(box instanceof HTMLElement)) {
        return null;
    }
    const restore = holdPlace(box, acted);
    const handler = (/** @type {Element} */ _target, /** @type {{xhr: {status: number, responseText: string}}} */ info) => {
        if (info.xhr.status >= 200 && info.xhr.status < 300) {
            patchPage(box, info.xhr.responseText);
        }
    };
    return Promise.resolve(htmx.ajax("GET", url, {target: box, swap: "none", source: box, handler})).then(() => {
        const address = param("pageUrl");
        if (address !== "" && address !== window.location.pathname + window.location.search) {
            history.replaceState(history.state, "", address);
        }
        restore();
    });
}

/**
 * A value an Episode Matching card's `hx-vals` holds: `card_order`, the order it is open on, or
 * `view_group`, the group of the view it stands in, or ''.
 *
 * @param {HTMLElement} card
 * @param {"card_order"|"view_group"} name
 * @returns {string}
 */
function cardValOf(card, name) {
    try {
        const vals = JSON.parse(card.getAttribute("hx-vals") || "{}");
        return typeof vals[name] === "string" ? vals[name] : "";
    } catch {
        return "";
    }
}

/**
 * The order an Episode Matching card is open on, which its `hx-vals` holds as `card_order`, or ''.
 *
 * @param {HTMLElement} card
 * @returns {string}
 */
function cardOrderOf(card) {
    return cardValOf(card, "card_order");
}

/**
 * Draws an Episode Matching card again in its own place, open on the order it was open on,
 * holding the box that scrolls the page where it was. The card carries the group of its view, so
 * the card drawn again says where its series moved. The card is a live region (`data-live-morph`),
 * so the answer patches it rather than replacing it, and the element that held the focus, its open
 * panels, and what a script filled in stay as they were.
 *
 * @param {HtmxAjax} htmx
 * @param {HTMLElement} card
 * @returns {Promise<void>}
 */
export function redrawCard(htmx, card) {
    const id = Number(card.dataset.matchTitle);
    const box = card.closest("#review-matches");
    const restore = box instanceof HTMLElement ? holdPlace(box, card) : () => {};
    const url = `/partials/title/${id}/episode-order-card?card_order=${encodeURIComponent(cardOrderOf(card))}&view_group=${encodeURIComponent(cardValOf(card, "view_group"))}`;
    return Promise.resolve(htmx.ajax("GET", url, {target: card, swap: "outerHTML show:none", source: card})).then(restore);
}

/**
 * Draws every open Episode Matching card on the page again closed.
 *
 * @param {HtmxAjax} htmx
 */
export function closeOpenCards(htmx) {
    for (const card of episodeCards()) {
        if (cardOrderOf(card) !== "") {
            card.setAttribute("hx-vals", JSON.stringify({card_order: "", view_group: cardValOf(card, "view_group")}));
            void redrawCard(htmx, card);
        }
    }
}

/**
 * The Episode Matching cards on the page, of the titles given or of every title.
 *
 * @param {Array<number|string>|null} titleIds
 * @returns {HTMLElement[]}
 */
function episodeCards(titleIds = null) {
    const box = document.getElementById("review-matches");
    if (!(box instanceof HTMLElement)) {
        return [];
    }
    const wanted = titleIds === null ? null : new Set(titleIds.map((id) => String(Number(id))));
    return [...box.querySelectorAll("[data-episode-card][data-match-title]")].filter((card) => card instanceof HTMLElement && (wanted === null || wanted.has(card.dataset.matchTitle ?? "")));
}

/**
 * Draws the Episode Matching cards of these titles again in place, or the whole page in place on
 * a view that shows no such card.
 *
 * @param {HtmxAjax} htmx
 * @param {Array<number|string>} titleIds
 */
export function redrawTitles(htmx, titleIds) {
    const cards = episodeCards(titleIds);
    if (cards.length > 0) {
        for (const card of cards) {
            void redrawCard(htmx, card);
        }
    } else if (episodeCards().length === 0) {
        void refillPage(htmx);
    }
}

/**
 * The data attribute a card carries while a decision sent from it waits for its answer, as
 * `data-deciding`.
 */
const DECIDING = "deciding";

/**
 * The card of Metadata Matches an htmx request is sent from, or null for any other request.
 *
 * @param {Event} event An htmx request event, whose `detail.elt` is the element that sent it.
 * @returns {HTMLElement|null}
 */
function cardOf(event) {
    const source = event instanceof CustomEvent && event.detail ? event.detail.elt : null;
    const card = source instanceof Element ? source.closest("#review-matches [data-match-title]") : null;
    return card instanceof HTMLElement ? card : null;
}

/**
 * Takes away the cards of the titles a decision took off their views, except a card whose own
 * decision still waits for its answer.
 *
 * @param {Event} event The body event `provider-matches-changed`, whose live form names the titles.
 */
export function dropDecidedCards(event) {
    const detail = event instanceof CustomEvent ? event.detail : null;
    const titleIds = detail && Array.isArray(detail.titleIds) ? detail.titleIds : [];
    const box = document.getElementById("review-matches");
    if (titleIds.length === 0 || !(box instanceof HTMLElement)) {
        return;
    }
    if (detail.redraw === true) {
        const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
        if (htmx && titleIds.some((id) => box.querySelector(`[data-match-title="${Number(id)}"]`) !== null)) {
            redrawTitles(htmx, titleIds);
        }
        return;
    }
    const restore = holdPlace(box);
    for (const id of titleIds) {
        for (const card of box.querySelectorAll(`[data-match-title="${Number(id)}"]`)) {
            if (!(card instanceof HTMLElement) || card.dataset[DECIDING] === undefined) {
                card.remove();
            }
        }
    }
    restore();
}

/**
 * The place an htmx answer swapped into a card or a row of the page puts back once it settles,
 * keyed by the element swapped, so the card acted on stands where it stood. A swap of the whole
 * box, such as the other half of the switch or another page, starts at its top as a new list does.
 *
 * @type {WeakMap<Element, () => void>}
 */
const swapPlaces = new WeakMap();

document.addEventListener("htmx:beforeSwap", (event) => {
    const detail = event instanceof CustomEvent ? event.detail : null;
    const target = detail?.target;
    const box = document.getElementById("review-matches");
    if (!(target instanceof Element) || !(box instanceof HTMLElement) || target === box || !box.contains(target)) {
        return;
    }
    const source = detail.elt instanceof Element && box.contains(detail.elt) ? detail.elt : target;
    swapPlaces.set(target, holdPlace(box, source));
});
document.addEventListener("htmx:afterSettle", (event) => {
    const target = event instanceof CustomEvent ? event.detail?.target : null;
    const restore = target instanceof Element ? swapPlaces.get(target) : undefined;
    if (restore !== undefined && target instanceof Element) {
        swapPlaces.delete(target);
        restore();
    }
});

document.addEventListener("provider-matches-changed", dropDecidedCards);
document.addEventListener("htmx:beforeRequest", (event) => {
    const card = cardOf(event);
    if (card !== null) {
        card.dataset[DECIDING] = "";
    }
});
// A request that failed swaps nothing in, so its card is an ordinary card again.
document.addEventListener("htmx:afterRequest", (event) => {
    const card = cardOf(event);
    if (card !== null && event instanceof CustomEvent && event.detail.failed) {
        delete card.dataset[DECIDING];
    }
});

// A card that waits for an order to be fetched or set is drawn again in its place once a task
// ends, and a row of Set by You that waits draws its page again.
document.addEventListener("task-run-ended", () => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (!htmx) {
        return;
    }
    const waiting = episodeCards().filter((card) => card.querySelector("[data-order-waiting]") !== null);
    for (const card of waiting) {
        void redrawCard(htmx, card);
    }
    if (waiting.length === 0 && document.querySelector("#review-matches [data-order-waiting]") !== null) {
        void refillPage(htmx);
    }
});

document.addEventListener(CARDS_EVENT, (event) => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    const titleIds = event instanceof CustomEvent && Array.isArray(event.detail?.titleIds) ? event.detail.titleIds : [];
    if (htmx) {
        redrawTitles(htmx, titleIds);
    }
});

window.addEventListener("pageshow", (event) => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (htmx && event instanceof PageTransitionEvent && event.persisted) {
        closeOpenCards(htmx);
    }
});

/** The heading of a view, which draws its count again on the count events of Metadata Matches. */
const HEAD = "review-matches-head";

/** The count event a decision raises, in its answer and in its live update. */
const CHANGED_EVENT = "provider-matches-changed";

/**
 * How long after a refill the heading still takes a count event as the refill's own, in
 * milliseconds. The answer's event comes at once and the live update a moment later, so a count
 * event this late belongs to another change.
 */
const CARRIED_FOR_MS = 5000;

/**
 * What the last refill carries to the heading: the count event of its own answer, which names no
 * title, and the titles of the row it was sent from, which the live update of the same change
 * names. Null where no refill is that recent.
 *
 * @type {{plain: boolean, titles: Set<string>, until: number}|null}
 */
let carried = null;

/**
 * Whether the heading's request on a count event is one the refill already carries, and if so
 * marks that event as taken, so each Hide or Unhide reads the page once. A count event
 * that names a title the refill's row is not, or one with no refill before it, still draws the
 * heading again.
 *
 * @param {Event} event The htmx event `htmx:confirm`.
 * @returns {boolean}
 */
export function carriedByRefill(event) {
    const detail = event instanceof CustomEvent ? event.detail : null;
    const source = detail?.elt;
    const trigger = detail?.triggeringEvent;
    if (carried === null || !(source instanceof Element) || source.id !== HEAD || !(trigger instanceof Event) || trigger.type !== CHANGED_EVENT) {
        return false;
    }
    if (Date.now() > carried.until) {
        carried = null;
        return false;
    }
    const named = trigger instanceof CustomEvent && Array.isArray(trigger.detail?.titleIds) ? trigger.detail.titleIds.map((id) => String(Number(id))) : [];
    const taken = named.length === 0 ? carried.plain : named.every((id) => carried?.titles.has(id));
    if (taken) {
        carried.plain = false;
        named.forEach((id) => carried?.titles.delete(id));
    }
    return taken;
}

document.addEventListener("htmx:confirm", (event) => {
    if (carriedByRefill(event)) {
        event.preventDefault();
    }
});

document.addEventListener(REFILL_EVENT, (event) => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    const row = event.target instanceof Element ? event.target.closest("[data-match-title]") : null;
    const title = row instanceof HTMLElement ? row.dataset.matchTitle ?? "" : "";
    carried = {plain: true, titles: new Set(title === "" ? [] : [String(Number(title))]), until: Date.now() + CARRIED_FOR_MS};
    if (htmx) {
        void refillPage(htmx, event.target instanceof Element ? event.target : null);
    }
});
