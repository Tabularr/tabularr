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
    PRESENCE_NOTE_MS,
    PRESENCE_PATH,
    TEXT_ENTRY_EVENT,
    createPersonClock,
    installPageSentRequests,
    isPersonInput,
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

    let notes;
    let later;

    beforeEach(() => {
        doc = document.implementation.createHTMLDocument("page");
        Object.defineProperty(doc, "defaultView", {configurable: true, value: window});
        time = handClock();
        notes = [];
        later = [];
        vi.stubGlobal("documentPictureInPicture", new EventTarget());
        installPageSentRequests(doc, time.now, (url) => notes.push(url), (work, ms) => later.push({work, ms}));
    });

    /** Runs the work the page put off, as the timer would once its wait has passed. */
    function runLater() {
        const due = later.splice(0);
        for (const {work, ms} of due) {
            time.advance(ms);
            work();
        }
    }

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

    it("counts a video that plays in the Picture-in-Picture window as one that plays in the page", () => {
        const inWindow = document.implementation.createHTMLDocument("window");
        const video = inWindow.createElement("video");
        inWindow.body.append(video);
        time.advance(60_000);
        window.documentPictureInPicture?.dispatchEvent(Object.assign(new Event("enter"), {window: {document: inWindow}}));
        expect(configRequest(doc)[PAGE_SENT_HEADER]).toBe("1");

        video.dispatchEvent(new Event("timeupdate"));

        expect(configRequest(doc)).not.toHaveProperty(PAGE_SENT_HEADER);
    });

    it("counts the page coming to the front as a person's", () => {
        time.advance(60_000);
        Object.defineProperty(doc, "visibilityState", {configurable: true, value: "visible"});
        doc.dispatchEvent(new Event("visibilitychange"));
        expect(configRequest(doc)).not.toHaveProperty(PAGE_SENT_HEADER);
    });

    it("counts a playing video or audio in the page as a person's, so what the player asks for is not marked", () => {
        const video = doc.createElement("video");
        doc.body.appendChild(video);
        time.advance(60_000);
        // A playing media element fires timeupdate several times a second, and the event does not bubble.
        video.dispatchEvent(new Event("timeupdate"));
        expect(configRequest(doc, "/ui/files/7/hls/0/segment-12.m4s")).not.toHaveProperty(PAGE_SENT_HEADER);
        time.advance(PERSON_GRACE_MS + 1);
        expect(configRequest(doc)[PAGE_SENT_HEADER]).toBe("1");
    });

    it("listens for text entered without a key press, and counts it only when the browser made it", () => {
        const listened = [];
        const other = document.implementation.createHTMLDocument("other");
        Object.defineProperty(other, "defaultView", {configurable: true, value: window});
        const add = other.addEventListener.bind(other);
        other.addEventListener = (type, ...rest) => {
            listened.push(type);
            add(type, ...rest);
        };
        installPageSentRequests(other, time.now, () => {}, () => {});
        expect(listened).toContain(TEXT_ENTRY_EVENT);
        // Dictation, an on-screen keyboard, and an autofill pick put text in a field with no key
        // press, and the browser's own input event is trusted.
        expect(isPersonInput({type: TEXT_ENTRY_EVENT, isTrusted: true})).toBe(true);
        expect(isPersonInput({type: "keydown", isTrusted: true})).toBe(true);
    });

    it("marks what follows an input event the page fires by itself", () => {
        time.advance(60_000);
        // A field that fills itself in, such as a picker that writes its choice, fires an
        // untrusted input event, which is the page's own.
        doc.body.dispatchEvent(new Event(TEXT_ENTRY_EVENT, {bubbles: true}));
        expect(configRequest(doc)[PAGE_SENT_HEADER]).toBe("1");
        expect(isPersonInput({type: TEXT_ENTRY_EVENT, isTrusted: false})).toBe(false);
    });

    it("leaves unmarked a drop that ends a drag longer than the grace", () => {
        time.advance(60_000);
        doc.body.dispatchEvent(new Event("pointerdown", {bubbles: true}));
        time.advance(PERSON_GRACE_MS + 2_000);
        doc.body.dispatchEvent(new Event("drop", {bubbles: true}));
        expect(configRequest(doc, "/ui/columns/move")).not.toHaveProperty(PAGE_SENT_HEADER);
    });

    it("sends one presence note when a person acts and the page has sent nothing of the person's for a minute", () => {
        time.advance(PRESENCE_NOTE_MS);
        doc.body.dispatchEvent(new Event("keydown", {bubbles: true}));
        doc.body.dispatchEvent(new Event("keydown", {bubbles: true}));
        runLater();
        expect(notes).toEqual([PRESENCE_PATH]);

        // Typing goes on, and the next note waits a minute from the last one.
        time.advance(PRESENCE_NOTE_MS / 2);
        doc.body.dispatchEvent(new Event("keydown", {bubbles: true}));
        runLater();
        expect(notes).toEqual([PRESENCE_PATH]);
        time.advance(PRESENCE_NOTE_MS);
        doc.body.dispatchEvent(new Event("keydown", {bubbles: true}));
        runLater();
        expect(notes).toEqual([PRESENCE_PATH, PRESENCE_PATH]);
    });

    it("sends no presence note for an input whose own request already counted", () => {
        time.advance(PRESENCE_NOTE_MS);
        doc.body.dispatchEvent(new Event("pointerdown", {bubbles: true}));
        expect(configRequest(doc, "/ui/tasks/launch")).not.toHaveProperty(PAGE_SENT_HEADER);
        runLater();
        expect(notes).toEqual([]);
    });

    it("sends a presence note while a player plays, and none for a page nobody uses", () => {
        time.advance(10 * PRESENCE_NOTE_MS);
        configRequest(doc);
        runLater();
        expect(notes).toEqual([]);

        const audio = doc.createElement("audio");
        doc.body.appendChild(audio);
        audio.dispatchEvent(new Event("timeupdate"));
        runLater();
        expect(notes).toEqual([PRESENCE_PATH]);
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
        const clock = {sentByPage: () => true, personActed: () => {}, counted: () => {}, presenceDue: () => false};
        const [, init] = markFetch(clock, ["/partials/topbar-health", {headers: {"HX-Request": "true"}}], origin, base);
        const headers = new Headers(init?.headers);
        expect(headers.get(PAGE_SENT_HEADER)).toBe("1");
        expect(headers.get("HX-Request")).toBe("true");
    });

    it("leaves a person's fetch and a fetch to another site as they were", () => {
        const args = /** @type {Parameters<typeof fetch>} */ (["/ui/title-by-path", {method: "GET"}]);
        expect(markFetch({sentByPage: () => false, personActed: () => {}, counted: () => {}, presenceDue: () => false}, args, origin, base)).toBe(args);
        const away = /** @type {Parameters<typeof fetch>} */ (["https://api.iconify.design/x.json"]);
        expect(markFetch({sentByPage: () => true, personActed: () => {}, counted: () => {}, presenceDue: () => false}, away, origin, base)).toBe(away);
    });

    it("records a person's fetch to Tabularr as use, so no presence note follows it", () => {
        const time = handClock();
        const clock = createPersonClock(time.now);
        time.advance(PRESENCE_NOTE_MS);
        expect(clock.presenceDue()).toBe(true);
        clock.personActed();
        markFetch(clock, ["/ui/title-by-path"], origin, base);
        expect(clock.presenceDue()).toBe(false);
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
        installFetchGuard(undefined, (args) => markFetch({sentByPage: () => true, personActed: () => {}, counted: () => {}, presenceDue: () => false}, args, window.location.origin, window.location.href));
        await window.fetch("/partials/scan-activity");
        expect(new Headers(sent.mock.calls[0][1]?.headers).get(PAGE_SENT_HEADER)).toBe("1");
    });
});

/**
 * A request that leaves the page any other way than HTMX or fetch() is not marked, so it counts
 * as a person's. Each such way is listed here with why it may count.
 */
const UNMARKED_TRANSPORTS = Object.freeze({
    // A beacon cannot carry a header. app/csrf sends it for postFormBeacon(), whose callers are
    // listed in BEACON_CALLERS below.
    "csrf.js": ["sendBeacon("],
    // The live updates stream goes to the Mercure hub, which no web worker serves.
    "mercure-worker.js": ["new EventSource("],
});

/**
 * How many times each module calls postFormBeacon(), which sends a beacon that cannot carry the
 * mark. Each call is made as a page or a dialog goes away, which a person does, and never from a
 * timer, because a timer's beacon would count as use for as long as the page stays open.
 */
const BEACON_CALLERS = Object.freeze({
    // A video's HLS session stopping as its player closes.
    "player-mount.js": 1,
    // A preset drawing dropped as the preset browser closes.
    "preset-browser.js": 1,
    // A wait for a waveform's read let go as Stop, Hide Waveform, a closed dialog, or a page that
    // is left ends it, so a read no page waits for stops.
    "subtitle-step-waveform.js": 1,
    // A Folder Row Style choice still being saved as the page goes away.
    "table-options.js": 1,
});

describe("every request a page sends passes through the mark", () => {
    it("calls postFormBeacon() only where listed, as a page or a dialog goes away", () => {
        const found = {};
        for (const file of readdirSync(APP).filter((name) => name.endsWith(".js") && name !== "csrf.js")) {
            const calls = readFileSync(path.join(APP, file), "utf8").split("postFormBeacon(").length - 1;
            if (calls > 0) {
                found[file] = calls;
            }
        }
        expect(found).toEqual(BEACON_CALLERS);
    });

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
