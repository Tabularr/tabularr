/**
 * Tests for app/page-sent-requests, which marks every request an open page sends by itself so the
 * server does not count a live update's refresh or a timer's request as a person using the app.
 *
 * Mirrors: web/assets/js/app/page-sent-requests.js
 *
 * Why this matters: one tab left on Settings > Status while a task ran sent thousands of refreshes,
 * and each kept every web worker from its idle release.
 */

import {readFileSync, readdirSync} from "node:fs";
import path from "node:path";
import {describe, it, expect, vi, beforeEach} from "vitest";
import {
    PAGE_SENT_HEADER,
    PERSON_GRACE_MS,
    PERSON_INPUT_EVENTS,
    createPersonClock,
    installPageSentRequests,
    isOwnAddress,
    markFetch,
} from "app/page-sent-requests";
import {installFetchGuard} from "app/core";

const ROOT = path.resolve(import.meta.dirname, "../..");
const APP = path.join(ROOT, "web/assets/js/app");

/** A clock the test moves by hand. */
function handClock() {
    let at = 0;
    return {now: () => at, advance: (ms) => { at += ms; }};
}

/**
 * Sends what HTMX sends before a request, and answers the headers the request leaves with.
 *
 * @param {Document} doc
 * @param {string} requestPath
 */
function configRequest(doc, requestPath = "/partials/scan-activity") {
    const detail = {headers: {"HX-Request": "true"}, path: requestPath, verb: "get"};
    doc.body.dispatchEvent(new CustomEvent("htmx:configRequest", {bubbles: true, detail}));
    return detail.headers;
}

describe("createPersonClock()", () => {
    it("counts the page's own opening as a person's, then marks what the page sends after the grace", () => {
        const time = handClock();
        const clock = createPersonClock(time.now);
        expect(clock.sentByPage()).toBe(false);
        time.advance(PERSON_GRACE_MS + 1);
        expect(clock.sentByPage()).toBe(true);
        clock.personActed();
        expect(clock.sentByPage()).toBe(false);
    });
});

describe("installPageSentRequests()", () => {
    let doc;
    let time;

    beforeEach(() => {
        doc = document.implementation.createHTMLDocument("page");
        Object.defineProperty(doc, "defaultView", {configurable: true, value: window});
        time = handClock();
        installPageSentRequests(doc, time.now);
    });

    it("marks a live update's refresh and a timer's request sent with nobody at the page", () => {
        time.advance(60_000);
        expect(configRequest(doc)[PAGE_SENT_HEADER]).toBe("1");
        time.advance(75_000);
        expect(configRequest(doc, "/partials/library-stats")[PAGE_SENT_HEADER]).toBe("1");
    });

    it("leaves unmarked the requests sent when the page opens", () => {
        time.advance(400);
        expect(configRequest(doc)).not.toHaveProperty(PAGE_SENT_HEADER);
    });

    it.each(PERSON_INPUT_EVENTS)("leaves unmarked a request a %s starts, and debounced typing after it", (type) => {
        time.advance(60_000);
        doc.body.dispatchEvent(new Event(type, {bubbles: true}));
        expect(configRequest(doc, "/ui/tasks/launch")).not.toHaveProperty(PAGE_SENT_HEADER);
        time.advance(500);
        expect(configRequest(doc, "/media/search")).not.toHaveProperty(PAGE_SENT_HEADER);
        time.advance(PERSON_GRACE_MS);
        expect(configRequest(doc)[PAGE_SENT_HEADER]).toBe("1");
    });

    it("counts the page coming to the front as a person's", () => {
        time.advance(60_000);
        Object.defineProperty(doc, "visibilityState", {configurable: true, value: "visible"});
        doc.dispatchEvent(new Event("visibilitychange"));
        expect(configRequest(doc)).not.toHaveProperty(PAGE_SENT_HEADER);
    });

    it("never marks a request to another site", () => {
        time.advance(60_000);
        expect(configRequest(doc, "https://api.iconify.design/search")).not.toHaveProperty(PAGE_SENT_HEADER);
    });
});

describe("markFetch()", () => {
    const origin = "http://localhost";
    const base = "http://localhost/settings/status";

    it("marks a fetch the page sends by itself to Tabularr, keeping its own headers", () => {
        const clock = {sentByPage: () => true, personActed: () => {}};
        const [, init] = markFetch(clock, ["/partials/topbar-health", {headers: {"HX-Request": "true"}}], origin, base);
        const headers = new Headers(init?.headers);
        expect(headers.get(PAGE_SENT_HEADER)).toBe("1");
        expect(headers.get("HX-Request")).toBe("true");
    });

    it("leaves a person's fetch and a fetch to another site as they were", () => {
        const args = /** @type {Parameters<typeof fetch>} */ (["/ui/title-by-path", {method: "GET"}]);
        expect(markFetch({sentByPage: () => false, personActed: () => {}}, args, origin, base)).toBe(args);
        const away = /** @type {Parameters<typeof fetch>} */ (["https://api.iconify.design/x.json"]);
        expect(markFetch({sentByPage: () => true, personActed: () => {}}, away, origin, base)).toBe(away);
    });

    it("tells Tabularr's own address from another", () => {
        expect(isOwnAddress("/media", origin, base)).toBe(true);
        expect(isOwnAddress(new URL("http://localhost/x"), origin, base)).toBe(true);
        expect(isOwnAddress("http://example.com/x", origin, base)).toBe(false);
        expect(isOwnAddress("http://[", origin, base)).toBe(false);
    });

    it("reaches every fetch through the fetch guard", async () => {
        delete window.__fetchGuardInstalled;
        const sent = vi.fn().mockResolvedValue({status: 200, headers: {get: () => null}});
        window.fetch = sent;
        installFetchGuard(undefined, (args) => markFetch({sentByPage: () => true, personActed: () => {}}, args, window.location.origin, window.location.href));
        await window.fetch("/partials/scan-activity");
        expect(new Headers(sent.mock.calls[0][1]?.headers).get(PAGE_SENT_HEADER)).toBe("1");
    });
});

/**
 * A request that leaves the page any other way than HTMX or fetch() is not marked, so it counts
 * as a person's. Each such way is listed here with why it may count.
 */
const UNMARKED_TRANSPORTS = Object.freeze({
    // A beacon cannot carry a header. It is sent for something a person does: a playing video's
    // keep-alive, the video stopping, and a page being left after a change.
    "csrf.js": ["sendBeacon("],
    // The live updates stream goes to the Mercure hub, which no web worker serves.
    "mercure-worker.js": ["new EventSource("],
});

describe("every request a page sends passes through the mark", () => {
    it("installs the mark before the fetch guard and HTMX's first request", () => {
        const main = readFileSync(path.join(APP, "main.js"), "utf8");
        const install = main.indexOf("installPageSentRequests(document)");
        expect(install).toBeGreaterThan(-1);
        expect(main.indexOf("installFetchGuard(recoverStaleCsrfRefusal, (args) => markFetch(")).toBeGreaterThan(install);
    });

    it("sends nothing by XMLHttpRequest, a beacon, an event stream, or a socket except where listed", () => {
        const found = [];
        for (const file of readdirSync(APP).filter((name) => name.endsWith(".js"))) {
            const source = readFileSync(path.join(APP, file), "utf8");
            for (const way of ["new XMLHttpRequest(", "sendBeacon(", "new EventSource(", "new WebSocket("]) {
                if (source.includes(way) && !(UNMARKED_TRANSPORTS[file] ?? []).includes(way)) {
                    found.push(file + ": " + way);
                }
            }
        }
        expect(found).toEqual([]);
    });
});
