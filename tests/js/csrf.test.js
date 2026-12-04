import {describe, it, expect, vi, beforeEach, afterEach} from "vitest";
import {appState} from "app/state";
import {csrfHeaders, csrfFormData, csrfToken, postForm, postFormBeacon, postJson} from "app/csrf";

/**
 * Every `/ui/*` endpoint validates CSRF, so a `fetch()` that forgets the token is a
 * dead button. `postForm()` exists so no call site has to remember; these tests pin
 * what it guarantees.
 */
describe("csrf", () => {
    let originalToken;
    let originalSendBeacon;

    beforeEach(() => {
        originalToken = appState.csrfToken;
        originalSendBeacon = navigator.sendBeacon;
        globalThis.fetch = vi.fn().mockResolvedValue({ok: true, json: () => Promise.resolve({ok: true})});
    });

    afterEach(() => {
        navigator.sendBeacon = originalSendBeacon;
        appState.csrfToken = originalToken;
        document.querySelectorAll('meta[name="csrf-token"]').forEach((el) => el.remove());
        vi.restoreAllMocks();
    });

    describe("csrfToken", () => {
        it("prefers appState", () => {
            appState.csrfToken = "from-state";
            expect(csrfToken()).toBe("from-state");
        });

        it("falls back to the meta tag when appState has none", () => {
            appState.csrfToken = "";
            window.mediaUiBootstrap.csrfToken = "";
            const meta = document.createElement("meta");
            meta.setAttribute("name", "csrf-token");
            meta.setAttribute("content", "from-meta");
            document.head.appendChild(meta);

            expect(csrfToken()).toBe("from-meta");

            window.mediaUiBootstrap.csrfToken = "test-csrf";
        });
    });

    describe("csrfHeaders", () => {
        it("uses the shared reader's precedence", () => {
            appState.csrfToken = "state-token";
            expect(csrfHeaders()).toEqual({"X-CSRF-Token": "state-token"});
        });

        it("omits the header for an explicitly absent token", () => {
            expect(csrfHeaders("")).toEqual({});
        });
    });

    describe("postFormBeacon", () => {
        /**
         * The reason this helper exists. `/ui/hls/stop-all` kills every running
         * transcode, so it is CSRF-checked, and the call that matters most is the one
         * on `pagehide`, where `sendBeacon` is the only send that survives teardown and
         * where NO header can be set. The token therefore has to be in the body, which
         * is the fallback CsrfService checks second.
         */
        it("sends the token in the body through sendBeacon", () => {
            appState.csrfToken = "tok-abc";
            const sendBeacon = vi.fn().mockReturnValue(true);
            navigator.sendBeacon = sendBeacon;

            expect(postFormBeacon("/ui/hls/stop-all")).toBe(true);

            const [url, body] = sendBeacon.mock.calls[0];
            expect(url).toBe("/ui/hls/stop-all");
            expect(body.get("_csrf")).toBe("tok-abc");
            expect(globalThis.fetch).not.toHaveBeenCalled();
        });

        /** Without sendBeacon it degrades to a keepalive fetch that still carries both. */
        it("falls back to a keepalive fetch that carries the token", () => {
            appState.csrfToken = "tok-def";
            navigator.sendBeacon = undefined;

            postFormBeacon("/ui/hls/stop-all", {reason: "teardown"});

            const [url, init] = globalThis.fetch.mock.calls[0];
            expect(url).toBe("/ui/hls/stop-all");
            expect(init.method).toBe("POST");
            expect(init.keepalive).toBe(true);
            expect(init.credentials).toBe("same-origin");
            expect(init.headers["X-CSRF-Token"]).toBe("tok-def");
            expect(init.body.get("_csrf")).toBe("tok-def");
            expect(init.body.get("reason")).toBe("teardown");
        });

        /** A sendBeacon that throws must not lose the request. */
        it("falls back to fetch when sendBeacon throws", () => {
            appState.csrfToken = "tok-ghi";
            navigator.sendBeacon = vi.fn(() => {
                throw new Error("blocked");
            });

            expect(postFormBeacon("/ui/hls/stop-all")).toBe(true);
            expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        });
    });

    describe("csrfFormData", () => {
        it("omits the field entirely when there is no token", () => {
            appState.csrfToken = "";
            window.mediaUiBootstrap.csrfToken = "";

            expect(csrfFormData({a: "1"}).get("_csrf")).toBeNull();

            window.mediaUiBootstrap.csrfToken = "test-csrf";
        });
    });

    describe("postForm", () => {
        it("sends the token in BOTH the header and the body", async () => {
            appState.csrfToken = "tok-123";

            await postForm("/ui/libraries/purge", {library_id: "7"});

            const [url, init] = globalThis.fetch.mock.calls[0];
            expect(url).toBe("/ui/libraries/purge");
            expect(init.method).toBe("POST");
            expect(init.headers["X-CSRF-Token"]).toBe("tok-123");
            expect(init.body.get("_csrf")).toBe("tok-123");
            expect(init.body.get("library_id")).toBe("7");
        });

        /**
         * Cookies are the pin. CsrfService compares against `$_SESSION`, and a
         * request without the session cookie has no token to compare to.
         */
        it("sends the session cookie", async () => {
            await postForm("/ui/libraries/scan-all", {scan_gates: "scan"});

            expect(globalThis.fetch.mock.calls[0][1].credentials).toBe("same-origin");
        });

        /**
         * An empty token must not be sent as an empty string. That reads as a real
         * (wrong) token rather than an absent one. The request still fails the server
         * check, which is the honest outcome, but nothing is fabricated on the way.
         */
        it("omits the token entirely when there is none", async () => {
            appState.csrfToken = "";
            window.mediaUiBootstrap.csrfToken = "";

            await postForm("/ui/libraries/scan-all", {scan_gates: "scan"});

            const init = globalThis.fetch.mock.calls[0][1];
            expect(init.headers["X-CSRF-Token"]).toBeUndefined();
            expect(init.body.get("_csrf")).toBeNull();
            expect(init.body.get("scan_gates")).toBe("scan");

            window.mediaUiBootstrap.csrfToken = "test-csrf";
        });

        it("stringifies numeric fields so FormData does not reject them", async () => {
            await postForm("/ui/libraries/purge", {library_id: 7, request_id: "req-1"});

            const body = globalThis.fetch.mock.calls[0][1].body;
            expect(body.get("library_id")).toBe("7");
            expect(body.get("request_id")).toBe("req-1");
        });
    });

    describe("postForm field containers", () => {
        it("preserves repeated FormData fields and files, replaces stale tokens, and leaves the caller's form intact", async () => {
            appState.csrfToken = "fresh-token";
            const fields = new FormData();
            const file = new File(["subtitle"], "track.srt");
            fields.append("precedence[]", "plex");
            fields.append("precedence[]", "jellyfin");
            fields.append("file", file);
            fields.append("_csrf", "stale-token");
            fields.append("_csrf", "another-stale-token");

            await postForm("/save", fields, {Accept: "application/json"});

            const init = globalThis.fetch.mock.calls[0][1];
            expect(init.body.getAll("precedence[]")).toEqual(["plex", "jellyfin"]);
            expect(init.body.get("file")).toBe(file);
            expect(init.body.getAll("_csrf")).toEqual(["fresh-token"]);
            expect(init.headers).toEqual({Accept: "application/json", "X-CSRF-Token": "fresh-token"});
            expect(fields.getAll("_csrf")).toEqual(["stale-token", "another-stale-token"]);
        });

        it("preserves URLSearchParams encoding and repeated fields with request-specific headers", async () => {
            appState.csrfToken = "fresh-token";
            const fields = new URLSearchParams([["ids[]", "7"], ["ids[]", "8"], ["_csrf", "stale-token"]]);

            await postForm("/save", fields, {"HX-Request": "true"});

            const init = globalThis.fetch.mock.calls[0][1];
            expect(init.body).toBeInstanceOf(URLSearchParams);
            expect(init.body.getAll("ids[]")).toEqual(["7", "8"]);
            expect(init.body.getAll("_csrf")).toEqual(["fresh-token"]);
            expect(init.headers).toEqual({"HX-Request": "true", "X-CSRF-Token": "fresh-token"});
            expect(init.credentials).toBe("same-origin");
            expect(fields.get("_csrf")).toBe("stale-token");
        });

        it.each([FormData, URLSearchParams])("removes stale container tokens when no source publishes a token", async (Container) => {
            const bootstrapToken = window.mediaUiBootstrap.csrfToken;
            appState.csrfToken = "";
            window.mediaUiBootstrap.csrfToken = "";
            try {
                const fields = new Container();
                fields.append("_csrf", "stale-token");
                fields.append("name", "Saved");
                await postForm("/save", fields);
                const init = globalThis.fetch.mock.calls[0][1];
                expect(init.body.get("_csrf")).toBeNull();
                expect(init.body.get("name")).toBe("Saved");
                expect(init.headers).toEqual({});
            } finally {
                window.mediaUiBootstrap.csrfToken = bootstrapToken;
            }
        });
    });

    describe("postJson", () => {
        it("sends the token in the header and the payload as JSON", async () => {
            appState.csrfToken = "tok-json";

            await postJson("/settings/connections/test", {type: "sonarr", port: 8989});

            const [url, init] = globalThis.fetch.mock.calls[0];
            expect(url).toBe("/settings/connections/test");
            expect(init.method).toBe("POST");
            expect(init.headers["X-CSRF-Token"]).toBe("tok-json");
            expect(init.headers["Content-Type"]).toBe("application/json");
            expect(JSON.parse(init.body)).toEqual({type: "sonarr", port: 8989});
        });

        /**
         * The body belongs to the caller. `/settings/connections/test` hands the whole
         * document to ConnectionTester as a connection record, so a `_csrf` key injected
         * here would be a field the caller never wrote. The header is the channel
         * CsrfService checks first, and it is enough.
         */
        it("does not put the token in the body", async () => {
            appState.csrfToken = "tok-json";

            await postJson("/settings/connections/test", {type: "sonarr"});

            expect(JSON.parse(globalThis.fetch.mock.calls[0][1].body)._csrf).toBeUndefined();
        });

        it("sends the session cookie", async () => {
            await postJson("/settings/connections/test", {type: "plex"});

            expect(globalThis.fetch.mock.calls[0][1].credentials).toBe("same-origin");
        });

        it("omits the token entirely when there is none", async () => {
            appState.csrfToken = "";
            window.mediaUiBootstrap.csrfToken = "";

            await postJson("/settings/connections/test", {type: "emby"});

            const init = globalThis.fetch.mock.calls[0][1];
            expect(init.headers["X-CSRF-Token"]).toBeUndefined();
            expect(init.headers["Content-Type"]).toBe("application/json");

            window.mediaUiBootstrap.csrfToken = "test-csrf";
        });
    });
});
