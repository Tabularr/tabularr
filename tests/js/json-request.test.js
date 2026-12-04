import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {lookupJson, requestJson} from "app/json-request";
import {NO_REASON, NOT_REACHED} from "app/core";
import {appState} from "app/state";

let transport;
let originalToken;
beforeEach(() => {
    transport = vi.fn();
    vi.stubGlobal("fetch", transport);
    originalToken = appState.csrfToken;
    appState.csrfToken = "request-token";
});
afterEach(() => {
    appState.csrfToken = originalToken;
    vi.unstubAllGlobals();
});

/** A failure as requestJson settles it: no answer at all is the server not reached, and an answer it cannot read gave no reason. */
const failure = status => ({ok: false, data: null, message: status === 0 ? NOT_REACHED : NO_REASON, status});

describe("requestJson", () => {
    it.each([{ok: true, data: {id: 9}}, {cards: []}, [1, 2], null])("preserves a 200 JSON payload: %j", async payload => {
        transport.mockResolvedValue(new Response(JSON.stringify(payload), {status: 200}));
        expect(await requestJson("/read")).toEqual({ok: true, data: payload, message: "", status: 200});
        expect(transport).toHaveBeenCalledWith("/read", expect.objectContaining({method: "GET", credentials: "same-origin"}));
    });

    it.each([
        [200, {ok: false, error: "Refused."}],
        [200, {ok: false, error: {message: "Refused."}}],
        [200, {ok: false, message: "Refused.", allowed: true}],
        [403, {error: "Refused."}],
        [500, {error: {message: "Refused."}}],
        [502, {ok: true, error: "Refused."}],
    ])("settles HTTP %i and server error %j", async (status, payload) => {
        transport.mockResolvedValue(new Response(JSON.stringify(payload), {status}));
        expect(await requestJson("/read")).toEqual({...failure(status), data: payload, message: "Refused."});
    });

    it.each([[502, "<html>Gateway error</html>"], [200, "not JSON"], [204, null]])("settles HTTP %i with a non-JSON body", async (status, body) => {
        transport.mockResolvedValue(new Response(body, {status}));
        expect(await requestJson("/read")).toEqual(failure(status));
    });

    it("settles a network failure", async () => {
        transport.mockRejectedValue(new TypeError("Failed to fetch"));
        expect(await requestJson("/read")).toEqual(failure(0));
    });

    it("settles an aborted request and forwards its signal", async () => {
        const controller = new AbortController();
        controller.abort();
        transport.mockRejectedValue(new DOMException("Aborted", "AbortError"));
        expect(await requestJson("/read", {signal: controller.signal})).toEqual(failure(0));
        expect(transport.mock.calls[0][1].signal).toBe(controller.signal);
    });

    it("keeps the HTTP status when reading the body is aborted", async () => {
        transport.mockResolvedValue({ok: true, status: 200, json: () => Promise.reject(new DOMException("Aborted", "AbortError"))});
        expect(await requestJson("/read")).toEqual(failure(200));
    });

    it.each([new URLSearchParams([["name", "first"], ["name", "second"]]), {name: "first"}])("posts a form with the shared CSRF token", async form => {
        const controller = new AbortController();
        transport.mockResolvedValue(new Response('{"ok":true}'));
        const result = await requestJson("/save", {form, headers: {Accept: "application/json"}, signal: controller.signal});
        expect(result.ok).toBe(true);
        const init = transport.mock.calls[0][1];
        expect(init.method).toBe("POST");
        expect(init.headers).toMatchObject({Accept: "application/json", "X-CSRF-Token": "request-token"});
        expect(init.body.get("_csrf")).toBe("request-token");
        expect(init.body.get("name")).toBe("first");
        if (form instanceof URLSearchParams) {
            expect(init.body.getAll("name")).toEqual(["first", "second"]);
            expect(form.has("_csrf")).toBe(false);
        }
        expect(init.signal).toBe(controller.signal);
    });

    it("posts JSON with the shared CSRF token and preserves request options", async () => {
        transport.mockResolvedValue(new Response('{"ok":true}'));
        const controller = new AbortController();
        const json = {name: "first"};
        await requestJson("/save", {json, signal: controller.signal, cache: "no-store", headers: {Accept: "application/json"}});
        expect(transport.mock.calls[0][1]).toMatchObject({
            method: "POST", credentials: "same-origin", cache: "no-store", signal: controller.signal,
            headers: {Accept: "application/json", "Content-Type": "application/json", "X-CSRF-Token": "request-token"},
            body: JSON.stringify(json),
        });
        expect(json).toEqual({name: "first"});
    });

    it.each(["form", "json"])("keeps the shared token authoritative for a %s POST", async kind => {
        transport.mockResolvedValue(new Response('{"ok":true}'));
        await requestJson("/save", {[kind]: {}, headers: {"x-csrf-token": "stale", "content-type": "text/plain"}});
        const headers = new Headers(transport.mock.calls[0][1].headers);
        expect(headers.get("X-CSRF-Token")).toBe("request-token");
        if (kind === "json") {
            expect(headers.get("Content-Type")).toBe("application/json");
        }
    });

    it("keeps files and repeated form fields", async () => {
        transport.mockResolvedValue(new Response('{"ok":true}'));
        const file = new File(["contents"], "subtitle.srt");
        const form = new FormData();
        form.append("files[]", file);
        form.append("names[]", "first");
        form.append("names[]", "second");
        await requestJson("/save", {form});
        const sent = transport.mock.calls[0][1].body;
        expect(sent.get("files[]")).toBe(file);
        expect(sent.getAll("names[]")).toEqual(["first", "second"]);
        expect(form.has("_csrf")).toBe(false);
    });

    it("preserves a null JSON request body", async () => {
        transport.mockResolvedValue(new Response('{"ok":true}'));
        await requestJson("/save", {json: null});
        expect(transport.mock.calls[0][1].body).toBe("null");
    });

    it("settles serialization errors without sending a request", async () => {
        const json = {};
        json.self = json;
        expect(await requestJson("/save", {json})).toEqual(failure(0));
        expect(transport).not.toHaveBeenCalled();
    });

    it("sends a raw POST body as given, with the CSRF header", async () => {
        transport.mockResolvedValue(new Response('{"ok":true}'));
        const body = new Blob(["bytes"]);
        await requestJson("/upload", {method: "POST", body});
        expect(transport.mock.calls[0][1]).toMatchObject({method: "POST", body, headers: {"X-CSRF-Token": "request-token"}});
    });

    it("preserves binary upload bodies and authenticates other methods", async () => {
        transport.mockResolvedValue(new Response('{"ok":true}'));
        const body = new Blob(["bytes"]);
        await requestJson("/chunk", {method: "PUT", body});
        expect(transport.mock.calls[0][1]).toMatchObject({method: "PUT", body, headers: {"X-CSRF-Token": "request-token"}});
    });
});

describe("lookupJson", () => {
    it("reads a 2xx body as the lookup's data, whether or not it says ok", () => {
        expect(lookupJson({ok: true, data: {ok: true, data: [1]}, message: "", status: 200})).toEqual({ok: true, data: [1]});
        expect(lookupJson({ok: false, data: {ok: false}, message: NO_REASON, status: 200})).toEqual({ok: false});
    });

    it("reads an HTTP error as no answer", () => {
        expect(lookupJson({ok: false, data: {ok: false, error: "Missing"}, message: "Missing", status: 404})).toBeNull();
    });

    it.each([0, 200])("rejects a status %i request with no readable body", (status) => {
        expect(() => lookupJson({ok: false, data: null, message: NOT_REACHED, status})).toThrow(NOT_REACHED);
    });
});
