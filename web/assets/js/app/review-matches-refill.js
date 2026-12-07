/**
 * Metadata Matches draws the page a person is on again in place after a Hide, a Hide All, or an
 * Unhide took rows off it, so the later rows move up into their place, and the heading's count and
 * the pager follow. The answer of such an action swaps nothing and raises the body event
 * `review-matches-refill`, and the page is fetched again from the address that draws it without
 * moving the address bar, which `#review-matches-params` holds in `data-refill-url`. The server
 * draws the page before it when the page is now past the last, and the address bar then takes that
 * page's address, `data-page-url`, in place of the one it had, so Back still leaves the view.
 *
 * The box that scrolls the page, the app's layout rather than the window, keeps its scroll
 * position through the redraw, because the rows a person reads stay where they were and only the
 * later ones move up.
 *
 * A decision made in another tab names the titles it took off their views in its live update,
 * and the card of each such title leaves this page, so a card that is already decided never waits
 * here for a second Confirm. The tab that decided puts a line saying what happened in place of the
 * card, which names no title, so that line stays. The live update can reach that tab before the
 * answer does, so the card a decision is sent from stays until its answer replaces it.
 *
 * A run of Set Episode Order in Plex names the series it set with `redraw`, because a series it set
 * may still belong to the view it is on, so a view that shows one of them is drawn again in place
 * and the server says which cards stay.
 *
 * A card whose episode order is still being fetched or set in Plex marks the spinner that stands in
 * an app's icon with `data-order-waiting`, and while one does, the page is drawn again in place when
 * a task ends, the body event `task-run-ended` that app/mercure raises, so the card shows the
 * order the app uses once the work has finished, or the failure's mark, and nothing polls.
 */

/** The body event a Hide, a Hide All, or an Unhide that took rows off the page raises. */
export const REFILL_EVENT = "review-matches-refill";

/**
 * @typedef {{ajax: (verb: string, url: string, options: object) => Promise<void>}} HtmxAjax
 */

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
 * Fetches the page shown again into its box, holding the box that scrolls it where it was.
 *
 * @param {HtmxAjax} htmx
 * @returns {Promise<void>|null} The redraw, or null when there is no page to draw.
 */
export function refillPage(htmx) {
    const url = param("refillUrl");
    const box = document.getElementById("review-matches");
    if (url === "" || !(box instanceof HTMLElement)) {
        return null;
    }
    const scroller = scrollerOf(box);
    const top = scroller.scrollTop;
    return Promise.resolve(htmx.ajax("GET", url, {target: box, swap: "innerHTML show:none", source: box})).then(() => {
        const address = param("pageUrl");
        if (address !== "" && address !== window.location.pathname + window.location.search) {
            history.replaceState(history.state, "", address);
        }
        if (scroller.scrollTop !== top) {
            scroller.scrollTop = top;
        }
    });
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
            void refillPage(htmx);
        }
        return;
    }
    for (const id of titleIds) {
        for (const card of box.querySelectorAll(`[data-match-title="${Number(id)}"]`)) {
            if (!(card instanceof HTMLElement) || card.dataset[DECIDING] === undefined) {
                card.remove();
            }
        }
    }
}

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

// A card that waits for an order to be fetched or set is drawn again once a task ends.
document.addEventListener("task-run-ended", () => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (htmx && document.querySelector("#review-matches [data-order-waiting]") !== null) {
        void refillPage(htmx);
    }
});

document.addEventListener(REFILL_EVENT, () => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (htmx) {
        void refillPage(htmx);
    }
});
