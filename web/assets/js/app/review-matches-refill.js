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

document.addEventListener(REFILL_EVENT, () => {
    const htmx = /** @type {{htmx?: HtmxAjax}} */ (/** @type {unknown} */ (window)).htmx;
    if (htmx) {
        void refillPage(htmx);
    }
});
