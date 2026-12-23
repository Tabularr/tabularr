/**
 * A request refused for a stale CSRF token is renewed and sent again once, with no word to the
 * user, and every other refusal reaches the caller as it arrived. A save the server refused while it
 * compacts its database shows the server's sentence.
 *
 * Mirrors: web/assets/js/app/csrf-recovery.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";
import {appState} from "app/state";
import {installFetchGuard} from "app/core";
import {installCompactionRefusal, installHtmxCsrfRecovery, recoverStaleCsrfRefusal} from "app/csrf-recovery";
import {toast} from "app/toast";

const STALE = "stale-token";
const FRESH = "fresh-token";

/**
 * @param {number} status
 * @param {unknown} body
 * @returns {Response}
 */
function jsonResponse(status, body) {
    return new Response(JSON.stringify(body), {status, headers: {"Content-Type": "application/json"}});
}

const staleRefusal = () => jsonResponse(403, {ok: false, error: "This request could not be verified. Reload the page and try again.", code: "csrf"});
const crossSiteRefusal = () => jsonResponse(403, {ok: false, error: "This request came from another site and was refused.", code: "csrf_cross_site"});
const tokenAnswer = (token = FRESH) => jsonResponse(200, {ok: true, data: {token}});

/**
 * Installs the guard over a server stub that answers the token endpoint with `token` and
 * every other request from `answers`, in order.
 *
 * @param {Array<() => Response>} answers
 * @param {() => Response} [token]
 * @returns {import("vitest").Mock}
 */
function serve(answers, token = tokenAnswer) {
    const queue = [...answers];
    const server = vi.fn(async (input) => (String(input) === "/ui/session/csrf-token" ? token() : queue.shift()()));
    window.fetch = server;
    delete window.__fetchGuardInstalled;
    installFetchGuard(recoverStaleCsrfRefusal);
    return server;
}

/** @param {import("vitest").Mock} server @returns {Array<[string, RequestInit]>} */
const postsTo = (server, url) => server.mock.calls.filter(([input]) => String(input) === url);

describe("csrf-recovery", () => {
    let originalFetch;

    beforeEach(() => {
        originalFetch = window.fetch;
        appState.csrfToken = STALE;
        window.mediaUiBootstrap.csrfToken = STALE;
    });

    afterEach(() => {
        window.fetch = originalFetch;
        delete window.__fetchGuardInstalled;
        appState.csrfToken = "";
        window.mediaUiBootstrap.csrfToken = "test-csrf";
        document.head.querySelectorAll('meta[name="csrf-token"]').forEach((el) => el.remove());
        document.body.innerHTML = "";
        vi.restoreAllMocks();
    });

    describe("a fetch() refused for a stale token", () => {
        it("is sent again once with the session's token, and the caller sees the retry", async () => {
            const server = serve([staleRefusal, () => jsonResponse(200, {ok: true, data: {job_id: 7}})]);

            const response = await window.fetch("/tasks/launch", {method: "POST", headers: {"X-CSRF-Token": STALE}, body: "{}"});

            expect(response.status).toBe(200);
            const launches = postsTo(server, "/tasks/launch");
            expect(launches).toHaveLength(2);
            expect(new Headers(launches[1][1].headers).get("X-CSRF-Token")).toBe(FRESH);
            expect(launches[1][1].body).toBe("{}");
        });

        it("writes the renewed token into every copy the page holds", async () => {
            document.head.insertAdjacentHTML("beforeend", `<meta name="csrf-token" content="${STALE}">`);
            document.body.innerHTML = `
                <form><input type="hidden" name="_csrf" value="${STALE}"></form>
                <button hx-headers='{"X-CSRF-Token":"${STALE}","X-Other":"kept"}'></button>
                <div hx-headers="js:{a: 1}"></div>`;
            serve([staleRefusal, () => jsonResponse(200, {ok: true})]);

            await window.fetch("/ui/media/remembered-state", {method: "POST", headers: {"X-CSRF-Token": STALE}});

            expect(appState.csrfToken).toBe(FRESH);
            expect(window.mediaUiBootstrap.csrfToken).toBe(FRESH);
            expect(document.querySelector('meta[name="csrf-token"]').getAttribute("content")).toBe(FRESH);
            expect(document.querySelector('input[name="_csrf"]').value).toBe(FRESH);
            expect(JSON.parse(document.querySelector("button").getAttribute("hx-headers")))
                .toEqual({"X-CSRF-Token": FRESH, "X-Other": "kept"});
            expect(document.querySelector("div").getAttribute("hx-headers")).toBe("js:{a: 1}");
        });

        it("replaces the _csrf field of a form body without changing the caller's", async () => {
            const server = serve([staleRefusal, () => jsonResponse(200, {ok: true})]);
            const body = new FormData();
            body.append("_csrf", STALE);
            body.append("path", "/media/a.mkv");

            await window.fetch("/ui/path-lists/recent/add", {method: "POST", headers: {"X-CSRF-Token": STALE}, body});

            const retried = /** @type {FormData} */ (postsTo(server, "/ui/path-lists/recent/add")[1][1].body);
            expect(retried.get("_csrf")).toBe(FRESH);
            expect(retried.get("path")).toBe("/media/a.mkv");
            expect(body.get("_csrf")).toBe(STALE);
        });

        it("is sent again once only, and a second refusal reaches the caller", async () => {
            const server = serve([staleRefusal, staleRefusal]);

            const response = await window.fetch("/tasks/launch", {method: "POST", headers: {"X-CSRF-Token": STALE}});

            expect(response.status).toBe(403);
            expect(await response.json()).toMatchObject({code: "csrf"});
            expect(postsTo(server, "/tasks/launch")).toHaveLength(2);
            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(1);
        });

        it("is not sent again when the session hands back the token it already carried", async () => {
            const server = serve([staleRefusal], () => tokenAnswer(STALE));

            const response = await window.fetch("/tasks/launch", {method: "POST", headers: {"X-CSRF-Token": STALE}});

            expect(response.status).toBe(403);
            expect(postsTo(server, "/tasks/launch")).toHaveLength(1);
        });

        it("shares one token read between requests refused together", async () => {
            const server = serve([staleRefusal, staleRefusal, () => jsonResponse(200, {ok: true}), () => jsonResponse(200, {ok: true})]);
            const init = {method: "POST", headers: {"X-CSRF-Token": STALE}};

            const [first, second] = await Promise.all([window.fetch("/a", init), window.fetch("/b", init)]);

            expect([first.status, second.status]).toEqual([200, 200]);
            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(1);
        });

        it("reaches the caller unchanged when the token cannot be read", async () => {
            const server = serve([staleRefusal], () => jsonResponse(503, {ok: false, code: "csrf_unavailable"}));

            const response = await window.fetch("/tasks/launch", {method: "POST", headers: {"X-CSRF-Token": STALE}});

            expect(response.status).toBe(403);
            expect(await response.json()).toMatchObject({error: "This request could not be verified. Reload the page and try again."});
            expect(postsTo(server, "/tasks/launch")).toHaveLength(1);
        });
    });

    describe("a GET whose address carries its token", () => {
        const probe = (token) => `/ui/files/7/hls/0/probe?sid=a-1&_csrf=${token}&vcodec=h264`;

        it("is asked for again once with the session's token in its address", async () => {
            const server = serve([staleRefusal, () => jsonResponse(200, {ok: true, data: {ready: true}})]);

            const response = await window.fetch(probe(STALE), {credentials: "same-origin"});

            expect(response.status).toBe(200);
            const asked = server.mock.calls.map(([input]) => new URL(String(input), window.location.href));
            expect(asked.map((url) => url.pathname)).toEqual(["/ui/files/7/hls/0/probe", "/ui/session/csrf-token", "/ui/files/7/hls/0/probe"]);
            expect(asked[2].search).toBe(`?sid=a-1&_csrf=${FRESH}&vcodec=h264`);
        });

        it("is not asked for again with the token it already carried", async () => {
            const server = serve([staleRefusal], () => tokenAnswer(STALE));

            expect((await window.fetch(probe(STALE))).status).toBe(403);
            expect(server.mock.calls).toHaveLength(2);
        });
    });

    describe("a session that signed out", () => {
        it("reaches the login page through the token read, and the caller keeps the refusal", async () => {
            const assign = vi.fn();
            const realLocation = window.location;
            Object.defineProperty(window, "location", {configurable: true, writable: true, value: {assign, href: realLocation.href, origin: realLocation.origin}});
            const unauthenticated = () => new Response(JSON.stringify({ok: false, code: "unauthenticated"}), {status: 401, headers: {"HX-Redirect": "/login?returnUrl=%2Fmedia"}});
            const server = serve([staleRefusal], unauthenticated);

            const response = await window.fetch("/tasks/launch", {method: "POST", headers: {"X-CSRF-Token": STALE}});

            Object.defineProperty(window, "location", {configurable: true, writable: true, value: realLocation});
            expect(assign).toHaveBeenCalledWith("/login?returnUrl=%2Fmedia");
            expect(response.status).toBe(403);
            expect(postsTo(server, "/tasks/launch")).toHaveLength(1);
        });
    });

    describe("a refusal no token can fix", () => {
        it("is a cross-site refusal, which is never sent again", async () => {
            const server = serve([crossSiteRefusal]);

            const response = await window.fetch("/tasks/launch", {method: "POST", headers: {"X-CSRF-Token": STALE}});

            expect(response.status).toBe(403);
            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(0);
        });

        it("is a request to another origin, which is never sent again", async () => {
            const server = serve([staleRefusal]);

            await window.fetch("https://other.example/tasks/launch", {method: "POST"});

            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(0);
        });

        it("is a GET, which carries no token to renew", async () => {
            const server = serve([staleRefusal]);

            await window.fetch("/ui/media");

            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(0);
        });

        it("is a Request object, whose body may already be read", async () => {
            const server = serve([staleRefusal]);

            await window.fetch(new Request("http://localhost:3000/tasks/launch", {method: "POST", body: "{}"}));

            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(0);
        });
    });

    describe("an HTMX request", () => {
        beforeAll(() => {
            installHtmxCsrfRecovery();
        });

        /** @type {WeakMap<Element, object>} The `etc` object of the request each element last sent. */
        const requestOf = new WeakMap();

        /**
         * Dispatches the events HTMX fires for one request from `elt` that the server refused.
         *
         * @param {Element} elt
         * @param {(skip?: boolean) => void} issueRequest
         * @param {string} [body]
         */
        function refuse(elt, issueRequest, body = '{"ok":false,"code":"csrf"}') {
            // HTMX hands one request's `etc` object to each of its events.
            const etc = {};
            requestOf.set(elt, etc);
            elt.dispatchEvent(new CustomEvent("htmx:confirm", {bubbles: true, cancelable: true, detail: {elt, etc, issueRequest, verb: "post"}}));
            const xhr = {status: 403, responseText: body};
            const beforeSwap = new CustomEvent("htmx:beforeSwap", {bubbles: true, cancelable: true, detail: {xhr, etc, requestConfig: {elt}}});
            elt.dispatchEvent(beforeSwap);
            const afterRequest = new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {xhr, successful: false}});
            elt.dispatchEvent(afterRequest);
            return beforeSwap;
        }

        it("sends a state-changing request with the current token", () => {
            appState.csrfToken = FRESH;
            const post = {verb: "post", headers: {"X-CSRF-Token": STALE}};
            const get = {verb: "get", headers: {}};

            document.body.dispatchEvent(new CustomEvent("htmx:configRequest", {bubbles: true, detail: post}));
            document.body.dispatchEvent(new CustomEvent("htmx:configRequest", {bubbles: true, detail: get}));

            expect(post.headers["X-CSRF-Token"]).toBe(FRESH);
            expect(get.headers).toEqual({});
        });

        it("is replayed with no confirmation, and no other listener hears the refusal", async () => {
            const server = serve([]);
            document.body.innerHTML = "<button>Run</button>";
            const elt = document.querySelector("button");
            const issueRequest = vi.fn();
            const heard = vi.fn();
            document.body.addEventListener("htmx:beforeSwap", heard);
            document.body.addEventListener("htmx:afterRequest", heard);

            const beforeSwap = refuse(elt, issueRequest);

            expect(beforeSwap.defaultPrevented).toBe(true);
            expect(heard).not.toHaveBeenCalled();
            await vi.waitFor(() => expect(issueRequest).toHaveBeenCalledWith(true));
            expect(appState.csrfToken).toBe(FRESH);
            expect(postsTo(server, "/ui/session/csrf-token")).toHaveLength(1);
            document.body.removeEventListener("htmx:beforeSwap", heard);
            document.body.removeEventListener("htmx:afterRequest", heard);
        });

        it("is replayed once, and a second refusal takes the normal error path", async () => {
            serve([]);
            document.body.innerHTML = "<button>Run</button>";
            const elt = document.querySelector("button");
            const issueRequest = vi.fn();

            refuse(elt, issueRequest);
            await vi.waitFor(() => expect(issueRequest).toHaveBeenCalledTimes(1));
            const xhr = {status: 403, responseText: '{"ok":false,"code":"csrf"}'};
            const second = new CustomEvent("htmx:beforeSwap", {bubbles: true, cancelable: true, detail: {xhr, etc: requestOf.get(elt), requestConfig: {elt}}});
            elt.dispatchEvent(second);

            expect(second.defaultPrevented).toBe(false);
        });

        it("leaves a cross-site refusal to the normal error path", () => {
            serve([]);
            document.body.innerHTML = "<button>Run</button>";
            const elt = document.querySelector("button");
            const issueRequest = vi.fn();

            const beforeSwap = refuse(elt, issueRequest, '{"ok":false,"code":"csrf_cross_site"}');

            expect(beforeSwap.defaultPrevented).toBe(false);
            expect(issueRequest).not.toHaveBeenCalled();
        });

        it("shows the error when the token cannot be read", async () => {
            serve([], () => jsonResponse(503, {ok: false, code: "csrf_unavailable"}));
            const shown = vi.spyOn(toast, "error").mockImplementation(() => undefined);
            document.body.innerHTML = "<button>Run</button>";
            const elt = document.querySelector("button");
            const issueRequest = vi.fn();

            refuse(elt, issueRequest);

            await vi.waitFor(() => expect(shown).toHaveBeenCalledWith("This request could not be verified. Reload the page and try again."));
            expect(issueRequest).not.toHaveBeenCalled();
        });
    });
});

const SENTENCE = "Tabularr is compacting its database. Nothing was saved or started. Try again in a few minutes.";

/**
 * @param {number} status
 * @param {Record<string, string>} headers
 */
function refuse(status, headers) {
    document.body.dispatchEvent(new CustomEvent("htmx:responseError", {
        bubbles: true,
        detail: {xhr: {status, responseText: SENTENCE, getResponseHeader: (/** @type {string} */ name) => headers[name] ?? null}},
    }));
}

describe("a save refused during a compaction", () => {
    beforeAll(installCompactionRefusal);
    afterEach(() => {
        vi.restoreAllMocks();
        document.body.innerHTML = "";
    });

    it("shows the sentence and leaves the form as it was", () => {
        const said = vi.spyOn(toast, "error").mockImplementation(() => undefined);
        document.body.innerHTML = '<form><input value=""></form>';
        const input = /** @type {HTMLInputElement} */ (document.querySelector("input"));
        input.value = "typed";

        refuse(503, {"X-Tabularr-Not-Saved": "database_compaction"});

        expect(said).toHaveBeenCalledExactlyOnceWith(SENTENCE);
        expect(input.value).toBe("typed");
    });

    it("says nothing about another failure", () => {
        const said = vi.spyOn(toast, "error").mockImplementation(() => undefined);

        refuse(503, {});
        refuse(500, {"X-Tabularr-Not-Saved": "database_compaction"});

        expect(said).not.toHaveBeenCalled();
    });
});
