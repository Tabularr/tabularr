import {afterEach, describe, expect, it, vi} from "vitest";
import {FRESH_REQUEST_HEADERS, installHtmxFreshGets} from "app/fresh-requests";
import {requestJson} from "app/json-request";

/**
 * Chrome lets six tabs that ask for one address at once ask one after another, each waiting for the
 * answer headers of the tab before it, unless the request goes past its HTTP cache. These tests hold
 * the two ways Tabularr's pages send their reads past it. The measurement is in the private notes,
 * verify/table-first-block-plan-guards-2026-12-05, section "Six tabs at once".
 */

afterEach(() => {
    vi.unstubAllGlobals();
});

/** Fires `htmx:configRequest` on a fresh document with the hook installed, and returns the request's headers. */
function headersOfAnHtmxRequest(verb) {
    const doc = document.implementation.createHTMLDocument("");
    installHtmxFreshGets(doc);
    const detail = {verb, headers: {"HX-Request": "true"}};
    doc.dispatchEvent(new CustomEvent("htmx:configRequest", {detail}));
    return detail.headers;
}

describe("installHtmxFreshGets", () => {
    it("sends every GET past the browser's cache with the Cache-Control: no-cache request header", () => {
        expect(FRESH_REQUEST_HEADERS).toEqual({"Cache-Control": "no-cache"});
        expect(headersOfAnHtmxRequest("get")).toEqual({"HX-Request": "true", "Cache-Control": "no-cache"});
    });

    it("leaves a request of another verb as it is, because only a GET is read from the cache", () => {
        expect(headersOfAnHtmxRequest("post")).toEqual({"HX-Request": "true"});
    });
});

describe("requestJson past the browser's cache", () => {
    it("reads with the no-store cache mode when the caller names none", async () => {
        const transport = vi.fn().mockResolvedValue(new Response("{}", {status: 200}));
        await requestJson("/ui/media/rows?page=2", {}, transport);
        expect(transport).toHaveBeenCalledWith("/ui/media/rows?page=2", expect.objectContaining({method: "GET", cache: "no-store"}));
    });

    it("keeps a cache mode the caller names", async () => {
        const transport = vi.fn().mockResolvedValue(new Response("{}", {status: 200}));
        await requestJson("/read", {cache: "default"}, transport);
        expect(transport).toHaveBeenCalledWith("/read", expect.objectContaining({cache: "default"}));
    });
});
