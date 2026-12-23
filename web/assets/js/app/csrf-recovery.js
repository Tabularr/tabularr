/**
 * Recovers a request the server refused for a stale CSRF token, once, with no word to the user.
 *
 * A token goes stale when the browser is handed a new session while a page keeps the old one.
 * Every later POST from that page, and every playback address, is refused with a 403 whose code
 * is `csrf`. The page reads
 * the session's current token from `GET /ui/session/csrf-token`, writes it through
 * applyCsrfToken(), and sends the refused request again.
 *
 * A `fetch()` is recovered in the fetch guard core.js installs, so every call site is covered,
 * including one added later. An HTMX request is recovered by replaying it through the
 * `issueRequest` HTMX hands to `htmx:confirm`. A second refusal, a cross-site refusal and a
 * token the server will not hand back reach the caller as they arrived, and the message in
 * them is the error the user sees.
 *
 * The module also shows the server's sentence for an HTMX save it refused while Optimize Databases
 * compacts a database, see {@link installCompactionRefusal}.
 */

import {applyCsrfToken, csrfHeaders, sentCsrfToken, withCsrfToken} from "app/csrf";
import {requestJson} from "app/json-request";
import {toast} from "app/toast";

/** The endpoint that answers the session's current token. */
const TOKEN_URL = "/ui/session/csrf-token";

/** The refusal code a fresh token can fix. A cross-site refusal carries another one. */
const STALE_TOKEN_CODE = "csrf";

/** Shown when the token cannot be renewed, which is also the server's own refusal text. */
const UNRECOVERED_MESSAGE = "This request could not be verified. Reload the page and try again.";

/** @type {Promise<{token: string, status: number}> | null} */
let refreshing = null;

/**
 * Reads the session's current token and writes it into the page.
 *
 * Requests refused together share one read. The read goes through the guarded `fetch`, so a
 * session that has signed out reaches the login page from here as from any other request.
 *
 * @returns {Promise<{token: string, status: number}>} the token, or "" when none came back
 */
export function refreshCsrfToken() {
    if (refreshing === null) {
        refreshing = requestJson(TOKEN_URL, {headers: {Accept: "application/json"}, cache: "no-store"})
            .then((result) => {
                const token = result.ok ? String(result.data?.data?.token || "") : "";
                applyCsrfToken(token);
                return {token, status: result.status};
            })
            .finally(() => {
                refreshing = null;
            });
    }

    return refreshing;
}

/**
 * Whether a response body is a stale-token refusal.
 *
 * @param {string} text the body
 * @returns {boolean}
 */
function isStaleTokenBody(text) {
    try {
        return JSON.parse(text)?.code === STALE_TOKEN_CODE;
    } catch {
        return false;
    }
}

/**
 * Whether a fetch body can be sent a second time. A stream is read once and cannot.
 *
 * @param {RequestInit["body"]} body
 * @returns {boolean}
 */
function isResendable(body) {
    return body === undefined
        || body === null
        || typeof body === "string"
        || body instanceof FormData
        || body instanceof URLSearchParams
        || body instanceof Blob
        || body instanceof ArrayBuffer
        || ArrayBuffer.isView(body);
}

/** The query parameter a playback address carries its token in. */
const TOKEN_PARAMETER = "_csrf";

/**
 * The token an address carries, or "" when it carries none.
 *
 * @param {RequestInfo | URL} input
 * @returns {string}
 */
function addressToken(input) {
    return new URL(String(input), window.location.href).searchParams.get(TOKEN_PARAMETER) || "";
}

/**
 * The address with `token` in place of the one it carries, or as it came without one.
 *
 * @param {RequestInfo | URL} input
 * @param {string} token
 * @returns {RequestInfo | URL}
 */
function withAddressToken(input, token) {
    if (addressToken(input) === "") {
        return input;
    }
    const url = new URL(String(input), window.location.href);
    url.searchParams.set(TOKEN_PARAMETER, token);

    return url;
}

/**
 * Whether a fetch is a request to this app that the server checks a token of and that a retry
 * may repeat: one that changes state, or one whose address carries its token, as playback does.
 *
 * A `Request` object is left alone, because its body may already have been read.
 *
 * @param {RequestInfo | URL} input
 * @param {RequestInit | undefined} init
 * @returns {boolean}
 */
function isRetryableFetch(input, init) {
    if (input instanceof Request) {
        return false;
    }
    if (new URL(String(input), window.location.href).origin !== window.location.origin) {
        return false;
    }
    const method = String(init?.method || "GET").toUpperCase();
    if (method === "GET" || method === "HEAD") {
        return addressToken(input) !== "";
    }

    return isResendable(init?.body);
}

/**
 * The response a refused fetch settles with: the retry's when a stale token was renewed,
 * otherwise the original.
 *
 * The retry is sent once. It is skipped when the server hands back the token the request
 * already carried, because sending it again would be refused again.
 *
 * @param {Response} response
 * @param {RequestInfo | URL} input
 * @param {RequestInit | undefined} init
 * @param {(input: RequestInfo | URL, init?: RequestInit) => Promise<Response>} transport the
 *   unguarded fetch, so the retry is not recovered a second time
 * @returns {Promise<Response>}
 */
export async function recoverStaleCsrfRefusal(response, input, init, transport) {
    if (response.status !== 403 || !isRetryableFetch(input, init)) {
        return response;
    }
    let body = "";
    try {
        body = await response.clone().text();
    } catch {
        return response;
    }
    if (!isStaleTokenBody(body)) {
        return response;
    }

    const {token} = await refreshCsrfToken();
    if (token === "" || token === (sentCsrfToken(init) || addressToken(input))) {
        return response;
    }

    return transport(withAddressToken(input, token), withCsrfToken(init, token));
}

/**
 * Whether a value can name one HTMX request, which its `etc` object does.
 *
 * @param {unknown} value
 * @returns {value is object}
 */
function isRequestKey(value) {
    return typeof value === "object" && value !== null;
}

/**
 * Sends every state-changing HTMX request with the current token and replays one refused
 * for a stale token.
 *
 * The header is set in `htmx:configRequest`, so a renewed token reaches every element
 * without rewriting the `hx-headers` each one inherits. The refused response is withheld
 * from every other listener, so no handler reports a failure the replay is about to fix.
 */
export function installHtmxCsrfRecovery() {
    // Keyed by the request's own `etc` object, which HTMX hands to every event of one request
    // and to nothing else. An element can send a second request, or hold one in its `hx-sync`
    // queue, before the first is answered, so the element would name the wrong request.
    /** @type {WeakMap<object, (skipConfirmation?: boolean) => unknown>} */
    const issuers = new WeakMap();
    /** @type {WeakSet<Function>} */
    const replayed = new WeakSet();
    /** @type {WeakSet<XMLHttpRequest>} */
    const withheld = new WeakSet();

    document.addEventListener("htmx:configRequest", (event) => {
        const detail = /** @type {any} */ (event).detail;
        if (detail?.headers && String(detail.verb || "get").toLowerCase() !== "get") {
            Object.assign(detail.headers, csrfHeaders());
        }
    });

    // HTMX fires htmx:confirm before every request, with a function that sends the same
    // request again without asking. It is recorded here and nothing else is touched.
    document.addEventListener("htmx:confirm", (event) => {
        const detail = /** @type {any} */ (event).detail;
        if (isRequestKey(detail?.etc) && typeof detail.issueRequest === "function") {
            issuers.set(detail.etc, detail.issueRequest);
        }
    }, true);

    document.addEventListener("htmx:beforeSwap", (event) => {
        const detail = /** @type {any} */ (event).detail;
        const xhr = detail?.xhr;
        if (!xhr || xhr.status !== 403 || !isRequestKey(detail?.etc) || !isStaleTokenBody(String(xhr.responseText || ""))) {
            return;
        }
        const issueRequest = issuers.get(detail.etc);
        if (!issueRequest || replayed.has(issueRequest)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        withheld.add(xhr);
        replayed.add(issueRequest);
        void refreshCsrfToken().then(({token, status}) => {
            if (token !== "") {
                issueRequest(true);
                return;
            }
            // A 401 is already on its way to the login page through the fetch guard.
            if (status !== 401) {
                toast.error(UNRECOVERED_MESSAGE);
            }
        });
    }, true);

    ["htmx:afterRequest", "htmx:afterOnLoad"].forEach((type) => {
        document.addEventListener(type, (event) => {
            if (withheld.has(/** @type {any} */ (event).detail?.xhr)) {
                event.stopImmediatePropagation();
            }
        }, true);
    });
}

/** The header of a save the server refused during a compaction, `SaveDuringCompactionGate::HEADER`. */
const NOT_SAVED_HEADER = "X-Tabularr-Not-Saved";

/**
 * Says why an HTMX save was not made while Optimize Databases compacts a database.
 *
 * The server answers such a save with a 503 before any of it was done. HTMX swaps no error answer
 * in, so the page keeps what the person typed, and says nothing by itself. A `fetch()` gets the
 * sentence as the `error` of its JSON, which its caller shows as it shows any other failure.
 */
export function installCompactionRefusal() {
    document.addEventListener("htmx:responseError", (event) => {
        const xhr = /** @type {any} */ (event).detail?.xhr;
        if (xhr?.status !== 503 || !xhr.getResponseHeader?.(NOT_SAVED_HEADER)) {
            return;
        }
        const answer = new DOMParser().parseFromString(String(xhr.responseText || ""), "text/html");
        toast.error(String(answer.body.textContent || "").trim());
    });
}
