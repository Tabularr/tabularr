/**
 * The CSRF token, and the one way to post a form with it attached.
 *
 * An HTMX request is covered by the `hx-headers` on `<body>` in layout.php, which every
 * descendant inherits. A plain `fetch()` inherits nothing, so `postForm()` exists to keep a
 * caller from forgetting: it takes the fields, adds `_csrf` and the `X-CSRF-Token` header,
 * and sets `credentials`, which are the three things each of those call sites has to get
 * right. `app/csrf-recovery` replaces a stale token through {@link applyCsrfToken}.
 */

import {appState} from "app/state";

/**
 * Returns the session's CSRF token, or "" when the page published none.
 *
 * Three sources are read in precedence order, because they populate at different times:
 * `appState`, which bootstrap.js fills from `window.mediaUiBootstrap`; the bootstrap object
 * itself, which is there before bootstrap.js has run; and the `<meta>` tag, which layout.php
 * always renders and which is therefore the floor.
 *
 * @returns {string}
 */
export function csrfToken() {
    return String(
        appState?.csrfToken
        || window.mediaUiBootstrap?.csrfToken
        || document.querySelector('meta[name="csrf-token"]')?.getAttribute("content")
        || "",
    );
}

/**
 * The `X-CSRF-Token` header for a request {@link postForm} cannot make: a JSON body,
 * another method, an upload chunk. It is empty when there is no token, for the reason
 * postForm gives.
 *
 * @param {string} [token] a token the caller already read, so the header and a body field
 *   carry the same one
 * @returns {Record<string, string>}
 */
export function csrfHeaders(token = csrfToken()) {
    return token !== "" ? {"X-CSRF-Token": token} : {};
}

/**
 * Writes `token` into every copy of the token the page holds.
 *
 * Both appState and `window.mediaUiBootstrap` are written, because parseBootstrap() copies
 * the bootstrap value into appState on every table swap and would restore a stale one. An
 * empty token changes nothing.
 *
 * @param {string} token
 */
export function applyCsrfToken(token) {
    if (token === "") {
        return;
    }
    appState.csrfToken = token;
    if (window.mediaUiBootstrap) {
        window.mediaUiBootstrap.csrfToken = token;
    }
    document.querySelectorAll('meta[name="csrf-token"]').forEach((meta) => meta.setAttribute("content", token));
    document.querySelectorAll('input[name="_csrf"]').forEach((input) => {
        /** @type {HTMLInputElement} */ (input).value = token;
    });
    document.querySelectorAll("[hx-headers]").forEach((element) => {
        let headers;
        try {
            headers = JSON.parse(element.getAttribute("hx-headers") || "");
        } catch {
            // An hx-headers written as a js: expression is not JSON and carries no token.
            return;
        }
        if (headers && typeof headers === "object" && "X-CSRF-Token" in headers) {
            element.setAttribute("hx-headers", JSON.stringify({...headers, "X-CSRF-Token": token}));
        }
    });
}

/**
 * The token a `fetch()` request carried in its header, or "" when it carried none.
 *
 * @param {RequestInit | undefined} init
 * @returns {string}
 */
export function sentCsrfToken(init) {
    return new Headers(init?.headers).get("X-CSRF-Token") || "";
}

/**
 * A copy of `init` that carries `token`, in the header and in any `_csrf` body field.
 *
 * The caller's object is not changed. A body other than form data keeps its bytes, because
 * CsrfService reads the header first.
 *
 * @param {RequestInit | undefined} init
 * @param {string} token
 * @returns {RequestInit}
 */
export function withCsrfToken(init, token) {
    const headers = new Headers(init?.headers);
    headers.set("X-CSRF-Token", token);
    let body = init?.body;
    if (body instanceof FormData && body.has("_csrf")) {
        const copy = new FormData();
        body.forEach((value, key) => copy.append(key, value));
        copy.set("_csrf", token);
        body = copy;
    } else if (body instanceof URLSearchParams && body.has("_csrf")) {
        body = new URLSearchParams(body);
        body.set("_csrf", token);
    }

    return {...init, headers, body};
}

/**
 * Posts `fields` to `url` as form data, carrying the CSRF token.
 *
 * A record or a FormData goes as multipart and a URLSearchParams as URL-encoded, so a caller
 * keeps the encoding its endpoint reads. Repeated fields and files survive, the caller's
 * object is not changed, and an `_csrf` it already carries is replaced by the session's.
 *
 * The token goes in the header and in the body. CsrfService checks the header first and
 * falls back to the `_csrf` field, so sending both keeps a caller working whether or not a
 * proxy strips a custom header.
 *
 * An empty token sends neither, rather than an empty string that would read as a wrong
 * token. The request then fails the server check with the same 403 as any other request
 * without a token.
 *
 * @param {string} url
 * @param {Record<string, string|number>|FormData|URLSearchParams} fields
 * @param {Record<string, string>} [headers] more request headers, such as `HX-Request` or
 *   `Accept`; the CSRF header is set after them
 * @param {typeof fetch} [fetchImpl] the transport, which desktop-shell's quit request takes
 *   from its caller so a test can replace it
 * @returns {Promise<Response>}
 */
export function postForm(url, fields, headers = {}, fetchImpl = fetch) {
    const token = csrfToken();
    const body = fields instanceof URLSearchParams ? new URLSearchParams(fields) : csrfFormData(fields);
    if (body instanceof URLSearchParams) {
        body.delete("_csrf");
        if (token !== "") {
            body.set("_csrf", token);
        }
    }

    return fetchImpl(url, {
        method: "POST",
        headers: {...headers, ...csrfHeaders(token)},
        body,
        credentials: "same-origin",
    });
}

/**
 * Builds the multipart body {@link postForm} sends, on its own.
 *
 * It serves the one channel that cannot carry a header, because `navigator.sendBeacon()`
 * takes a body and nothing else. CsrfService falls back to the `_csrf` field, and this is
 * what puts the token there.
 *
 * @param {Record<string, string|number>|FormData|URLSearchParams} [fields]
 * @returns {FormData}
 */
export function csrfFormData(fields) {
    const token = csrfToken();
    const body = new FormData();
    if (fields instanceof FormData || fields instanceof URLSearchParams) {
        fields.forEach((value, key) => body.append(key, value));
    } else {
        Object.keys(fields || {}).forEach((key) => {
            body.append(key, String(fields[key]));
        });
    }
    body.delete("_csrf");
    if (token !== "") {
        body.append("_csrf", token);
    }

    return body;
}

/**
 * Posts `url` from a page that is going away, such as a `pagehide` handler or a modal
 * teardown that has to survive the navigation that triggered it.
 *
 * `navigator.sendBeacon()` is the only send that outlives teardown, so it is tried first. A
 * keepalive `fetch` is the fallback for a browser without it and for jsdom, where the tests
 * run. Both carry the CSRF token, the beacon in the body, because that call takes no
 * headers.
 *
 * @param {string} url
 * @param {Record<string, string|number>} [fields]
 * @returns {boolean} whether the send was handed off (never whether it arrived)
 */
export function postFormBeacon(url, fields) {
    const body = csrfFormData(fields);

    if (typeof navigator !== "undefined" && typeof navigator.sendBeacon === "function") {
        try {
            return navigator.sendBeacon(url, body);
        } catch {
            // Fall through to the fetch below.
        }
    }

    const token = csrfToken();
    fetch(url, {
        method: "POST",
        headers: token !== "" ? {"X-CSRF-Token": token} : {},
        body,
        credentials: "same-origin",
        keepalive: true,
    }).catch(() => {
    });

    return true;
}

/**
 * Posts `payload` to `url` as a JSON document, carrying the CSRF token.
 *
 * The token goes in the header alone, unlike {@link postForm}. The body is a document the
 * endpoint parses field by field, as `/settings/connections/test` parses a connection
 * record, so a `_csrf` key would add a field the caller never wrote and could collide with a
 * real one. The header is the channel CsrfService checks first, and the body fallback is
 * there for a form post.
 *
 * @param {string} url
 * @param {unknown} payload  serialized with JSON.stringify
 * @param {typeof fetch} [fetchImpl] the transport used by JSON requests
 * @returns {Promise<Response>}
 */
export function postJson(url, payload, fetchImpl = fetch) {
    const token = csrfToken();
    const headers = {"Content-Type": "application/json"};
    if (token !== "") {
        headers["X-CSRF-Token"] = token;
    }

    return fetchImpl(url, {
        method: "POST",
        headers,
        body: JSON.stringify(payload),
        credentials: "same-origin",
    });
}
