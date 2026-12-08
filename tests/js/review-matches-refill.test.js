/**
 * Tests for review-matches-refill.js, which draws the page of Metadata Matches again in place after
 * a Hide, a Hide All, or an Unhide took rows off it.
 *
 * Mirrors: web/assets/js/app/review-matches-refill.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const {CARDS_EVENT, REFILL_EVENT, refillPage, scrollerOf} = await import("app/review-matches-refill");
const {RUN_ENDED_EVENT} = await import("app/mercure");

/**
 * @param {string} refill The address that draws the page again.
 * @param {string} page The page's own address.
 */
function page(refill, page) {
    document.body.innerHTML = `
        <div class="pm-view" id="review-matches">
            <div id="review-matches-params" hidden data-refill-url="${refill}" data-page-url="${page}"></div>
            <article>One</article>
        </div>`;
}

/**
 * A stand-in for htmx's `ajax` that records each call and draws `html` into the target.
 *
 * @param {string} html
 */
function fakeHtmx(html) {
    /** @type {Array<{verb: string, url: string, options: {target: HTMLElement, swap: string, source: HTMLElement}}>} */
    const calls = [];
    return {
        calls,
        ajax(verb, url, options) {
            calls.push({verb, url, options});
            options.target.innerHTML = html;
            return Promise.resolve();
        },
    };
}

describe("review-matches-refill", () => {
    beforeEach(() => {
        history.replaceState(null, "", "/metadata-matches/media-server-episodes?view=wrong&page=3");
    });

    afterEach(() => {
        vi.restoreAllMocks();
        delete /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx;
    });

    it("draws the same page again into its box from the address that leaves the address bar alone", async () => {
        page("/partials/metadata-matches/refresh?view=wrong&page=3", "/metadata-matches/media-server-episodes?view=wrong&page=3");
        const htmx = fakeHtmx(`<div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=wrong&amp;page=3" data-page-url="/metadata-matches/media-server-episodes?view=wrong&amp;page=3"></div><article>Two</article>`);
        const replace = vi.spyOn(history, "replaceState");

        await refillPage(htmx);

        expect(htmx.calls).toHaveLength(1);
        expect(htmx.calls[0].verb).toBe("GET");
        expect(htmx.calls[0].url).toBe("/partials/metadata-matches/refresh?view=wrong&page=3");
        expect(htmx.calls[0].options.target.id).toBe("review-matches");
        expect(htmx.calls[0].options.swap).toBe("innerHTML show:none");
        expect(document.querySelector("article")?.textContent).toBe("Two");
        expect(replace).not.toHaveBeenCalled();
    });

    it("puts the page before in the address bar when the page shown was past the last", async () => {
        page("/partials/metadata-matches/refresh?view=wrong&page=3", "/metadata-matches/media-server-episodes?view=wrong&page=3");
        const htmx = fakeHtmx(`<div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=wrong&amp;page=2" data-page-url="/metadata-matches/media-server-episodes?view=wrong&amp;page=2"></div><article>Last</article>`);
        const length = history.length;

        await refillPage(htmx);

        expect(window.location.search).toBe("?view=wrong&page=2");
        expect(history.length).toBe(length);
    });

    it("keeps the box that scrolls the page where it was", async () => {
        document.body.innerHTML = `
            <div class="app-layout" style="overflow-y: auto">
                <div class="pm-view" id="review-matches">
                    <div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=review" data-page-url="/metadata-matches/media-server-episodes?view=wrong&amp;page=3"></div>
                </div>
            </div>`;
        const layout = /** @type {HTMLElement} */ (document.querySelector(".app-layout"));
        expect(scrollerOf(/** @type {HTMLElement} */ (document.getElementById("review-matches")))).toBe(layout);
        layout.scrollTop = 640;
        const htmx = {
            ajax(verb, url, options) {
                options.target.innerHTML = "<article>Two</article>";
                layout.scrollTop = 0;
                return Promise.resolve();
            },
        };

        await refillPage(htmx);

        expect(layout.scrollTop).toBe(640);
    });

    it("draws nothing where no view of the page is shown", () => {
        document.body.innerHTML = `<main id="review-matches"></main>`;
        const htmx = fakeHtmx("");

        expect(refillPage(htmx)).toBeNull();
        expect(htmx.calls).toHaveLength(0);
    });

    it("draws the page again on the event an action's answer raises", () => {
        page("/partials/metadata-matches/refresh?view=hidden", "/metadata-matches/hidden?view=hidden");
        const htmx = fakeHtmx(`<article>Two</article>`);
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = htmx;

        document.body.dispatchEvent(new CustomEvent(REFILL_EVENT, {bubbles: true}));

        expect(htmx.calls.map((call) => call.url)).toEqual(["/partials/metadata-matches/refresh?view=hidden"]);
    });

    it("takes away the card of a title another tab decided, and keeps the line of a decision made here", () => {
        document.body.innerHTML = `
            <div class="pm-view" id="review-matches">
                <article class="pm-row" data-match-target data-match-title="7">Seven</article>
                <article class="pm-row" data-match-target>Confirmed here.</article>
                <article class="pm-row" data-match-target data-match-title="12">Twelve</article>
            </div>`;

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7]}}));
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true}));

        expect([...document.querySelectorAll("#review-matches article")].map((card) => card.textContent)).toEqual(["Confirmed here.", "Twelve"]);
    });

    it("draws the page again, and takes no card away, when a run that set an order names a series the page shows", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        document.getElementById("review-matches").insertAdjacentHTML("beforeend", `<article data-match-title="7">Seven</article>`);
        const htmx = fakeHtmx(`<article>Two</article>`);
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = htmx;

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [12], redraw: true}}));
        expect(htmx.calls).toHaveLength(0);
        expect(document.querySelectorAll("[data-match-title='7']")).toHaveLength(1);

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7], redraw: true}}));
        expect(htmx.calls.map((call) => call.url)).toEqual(["/partials/metadata-matches/refresh?view=orders&group=switch"]);
    });

    it("draws the page again when a task ends while a card waits for an order to be fetched or set, and not otherwise", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=needs", "/metadata-matches/episodes?view=orders&group=needs");
        const htmx = fakeHtmx(`<article>Two</article>`);
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = htmx;

        document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true}));
        expect(htmx.calls).toHaveLength(0);

        document.getElementById("review-matches").insertAdjacentHTML("beforeend", `<article data-match-title="7"><span data-order-waiting></span></article>`);
        document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true}));
        expect(htmx.calls.map((call) => call.url)).toEqual(["/partials/metadata-matches/refresh?view=orders&group=needs"]);
    });

    /**
     * OWNER-ORDER-CARD-STAYS-AFTER-ACTION: an Episode Matching card is drawn again in its own place,
     * open on the order it was open on, when a run that set its series ends, when Set Episode Order
     * in Plex's dialog says its run ended, and when a task ends while it waits, and the page is not
     * drawn again, so every other card stays where it is.
     */
    it("draws an Episode Matching card again in its own place, open on its order, and never the page", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        document.getElementById("review-matches").innerHTML = `
            <article data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"themoviedb|aired:"}'><span data-order-waiting></span></article>
            <article data-match-target data-match-title="8" data-episode-card hx-vals='{"card_order":""}'>Eight</article>`;
        /** @type {Array<{url: string, target: HTMLElement, swap: string}>} */
        const calls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {
            ajax(verb, url, options) {
                calls.push({url, target: options.target, swap: options.swap});
                return Promise.resolve();
            },
        };
        const seven = document.querySelector("[data-match-title='7']");

        document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true}));
        expect(calls.map((call) => [call.url, call.target === seven, call.swap])).toEqual([["/partials/title/7/episode-order-card?card_order=themoviedb%7Caired%3A&view_group=", true, "outerHTML show:none"]], "Only the card that waits is drawn again.");

        calls.length = 0;
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [8], redraw: true}}));
        expect(calls.map((call) => call.url)).toEqual(["/partials/title/8/episode-order-card?card_order=&view_group="]);

        calls.length = 0;
        document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: ["7", "12"]}}));
        expect(calls.map((call) => call.url)).toEqual(["/partials/title/7/episode-order-card?card_order=themoviedb%7Caired%3A&view_group="], "A series the page does not show draws nothing.");
        expect(document.querySelectorAll("#review-matches article")).toHaveLength(2);
    });

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG item 6: a card drawn again keeps the group of the view it
     * stands in, so it can say where its series moved, and the card is patched in place, so a
     * button that held the focus is the same element after the redraw and still holds it.
     */
    it("draws a card again with the group of its view, patched in place so the focus stays", async () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        document.getElementById("review-matches").innerHTML = `
            <article id="episode-card-7" data-live-morph data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"themoviedb|aired:","view_group":"switch"}'><button type="button" data-row-action="compare">Compare Episodes</button><p>Before</p></article>`;
        const {onLiveMorphBeforeSwap} = await import("app/live-morph");
        /** @type {Array<string>} */
        const urls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {
            ajax(verb, url, options) {
                urls.push(url);
                const detail = {target: options.target, serverResponse: `<article id="episode-card-7" data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"themoviedb|aired:","view_group":"switch"}'><button type="button" data-row-action="compare">Compare Episodes</button><p>After</p></article>`, shouldSwap: true};
                onLiveMorphBeforeSwap(new CustomEvent("htmx:beforeSwap", {detail}));
                return Promise.resolve();
            },
            process() {},
        };
        const button = /** @type {HTMLElement} */ (document.querySelector("[data-row-action='compare']"));
        button.focus();

        document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: [7]}}));
        expect(urls).toEqual(["/partials/title/7/episode-order-card?card_order=themoviedb%7Caired%3A&view_group=switch"]);
        expect(document.querySelector("#episode-card-7 p")?.textContent).toBe("After");
        expect(document.querySelector("[data-row-action='compare']")).toBe(button);
        expect(document.activeElement).toBe(button);
    });

    it("closes every open Episode Matching card when the browser shows the page again from its back-forward cache", () => {
        document.body.innerHTML = `
            <div class="pm-view" id="review-matches">
                <article data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"themoviedb|aired:"}'></article>
                <article data-match-target data-match-title="8" data-episode-card hx-vals='{"card_order":""}'></article>
            </div>`;
        /** @type {Array<string>} */
        const urls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {ajax: (_verb, url) => (urls.push(url), Promise.resolve())};

        window.dispatchEvent(new PageTransitionEvent("pageshow", {persisted: false}));
        expect(urls).toEqual([], "A page the browser loads afresh draws every card closed itself.");

        window.dispatchEvent(new PageTransitionEvent("pageshow", {persisted: true}));
        expect(urls).toEqual(["/partials/title/7/episode-order-card?card_order=&view_group="], "Only the open card is drawn again, closed.");
    });

    it("draws a view without Episode Matching cards again in place when Set Episode Order in Plex ends", () => {
        page("/partials/metadata-matches/refresh?view=wrong", "/metadata-matches/media-server-episodes?view=wrong");
        const htmx = fakeHtmx(`<article>Two</article>`);
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = htmx;

        document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: [7]}}));
        expect(htmx.calls.map((call) => call.url)).toEqual(["/partials/metadata-matches/refresh?view=wrong"]);
    });

    it("leaves the card a decision is sent from to its answer, which the decision's own live update can reach first", () => {
        document.body.innerHTML = `
            <div class="pm-view" id="review-matches">
                <article class="pm-row" data-match-target data-match-title="7"><button type="button">Confirm</button></article>
            </div>`;
        const confirm = /** @type {HTMLButtonElement} */ (document.querySelector("#review-matches button"));
        const live = () => document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7]}}));

        confirm.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {elt: confirm}}));
        live();
        expect(document.querySelectorAll("#review-matches article")).toHaveLength(1);

        // A request that failed swaps nothing in, so the card goes when another tab decides it.
        confirm.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {elt: confirm, failed: true}}));
        live();
        expect(document.querySelectorAll("#review-matches article")).toHaveLength(0);
    });
});
