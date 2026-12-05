/**
 * Sends the requests a page makes for Tabularr's own data past the browser's HTTP cache, so tabs that
 * ask for one address at the same moment are answered together rather than one after another.
 *
 * Chrome lets one request at a time fill the cache entry of an address, and a second request of the
 * same address waits until the first one's answer headers arrive, even when that answer says
 * `Cache-Control: no-store`, as every answer of Tabularr's pages, partials, and JSON reads does. Six
 * tabs that open one page therefore asked for its rows and its partials in turn, each waiting for
 * the whole time the server took to answer the tab before it. A request sent past the cache takes
 * no such turn: a fetch() whose cache mode is `no-store`, and an XMLHttpRequest, which HTMX sends,
 * that carries the `Cache-Control: no-cache` request header. Those answers are never kept, so going
 * past the cache costs nothing.
 *
 * Requests for media, artwork, and icons are left as they are, because their answers are kept on
 * purpose and a range of a media file is read through the cache.
 */

/** The cache mode of a fetch() that reads Tabularr's own data. */
export const FRESH_FETCH_CACHE = "no-store";

/** The request header that sends an XMLHttpRequest past the browser's HTTP cache. */
export const FRESH_REQUEST_HEADERS = Object.freeze({"Cache-Control": "no-cache"});

/**
 * Adds {@link FRESH_REQUEST_HEADERS} to every GET request HTMX sends from this document. A request
 * of another verb is never read from the cache, so it is left alone.
 *
 * @param {Document} doc
 */
export function installHtmxFreshGets(doc) {
    doc.addEventListener("htmx:configRequest", (event) => {
        const detail = /** @type {{verb?: string, headers?: Record<string, string>}|null} */ (/** @type {CustomEvent} */ (event).detail);
        if (detail && detail.headers && String(detail.verb || "").toLowerCase() === "get") {
            Object.assign(detail.headers, FRESH_REQUEST_HEADERS);
        }
    });
}
