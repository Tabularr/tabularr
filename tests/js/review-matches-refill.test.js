/**
 * Tests for review-matches-refill.js, which draws the page of Metadata Matches again in place after
 * a Hide, a Hide All, or an Unhide took rows off it.
 *
 * Mirrors: web/assets/js/app/review-matches-refill.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const {CARDS_EVENT, REFILL_EVENT, RUN_STARTED_EVENT, refillPage, scrollerOf} = await import("app/review-matches-refill");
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
 * A stand-in for htmx's `ajax` that records each call and answers with `html`, through the
 * call's own handler where it names one, as htmx does, and into the target otherwise.
 *
 * @param {string} html
 */
function fakeHtmx(html) {
    /** @type {Array<{verb: string, url: string, options: {target: HTMLElement, swap: string, source: HTMLElement, handler?: Function}}>} */
    const calls = [];
    return {
        calls,
        process() {},
        ajax(verb, url, options) {
            calls.push({verb, url, options});
            if (options.handler) {
                options.handler(options.target, {xhr: {status: 200, responseText: html}});
            } else {
                options.target.innerHTML = html;
            }
            return Promise.resolve();
        },
    };
}

/**
 * A page of title rows, each with its Details button and its Hide button.
 *
 * @param {number[]} titles
 * @param {string} count
 */
function rows(titles, count) {
    const row = (/** @type {number} */ id) => `<article class="card pm-row" data-match-target data-match-title="${id}" data-morph-key="title-${id}"><p>Title ${id}</p><button type="button" data-action="review-matches.title-details">Details</button><button type="button" data-row-action="hide">Hide</button></article>`;
    return `<div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=notfound" data-page-url="/metadata-matches/titles?view=notfound"></div><h2>To Decide <span id="review-matches-total">${count}</span></h2><div class="pm-list">${titles.map(row).join("")}</div>`;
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
        expect(htmx.calls[0].options.swap).toBe("none");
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
                    <div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=notfound" data-page-url="/metadata-matches/media-server-episodes?view=wrong&amp;page=3"></div>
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

    it("patches the page in place after a Hide, so every other row keeps its open Details and the focus moves to the next row's Hide", async () => {
        document.body.innerHTML = `<div class="pm-view" id="review-matches">${rows([1, 2, 3], "3")}</div>`;
        const [one, two, three] = [1, 2, 3].map((id) => /** @type {HTMLElement} */ (document.querySelector(`[data-match-title="${id}"]`)));
        one.dataset.details = "open";
        one.classList.add("is-details");
        three.insertAdjacentHTML("beforeend", "<p class=\"opened\">Opened on TMDB DVD</p>");
        /** @type {HTMLElement} */ (two.querySelector("[data-row-action='hide']")).focus();

        await refillPage(fakeHtmx(rows([1, 3, 4], "2")));

        expect(document.querySelector("[data-match-title='1']")).toBe(one);
        expect([one.dataset.details, one.classList.contains("is-details")]).toEqual(["open", true]);
        expect(document.querySelector("[data-match-title='3']")).toBe(three);
        expect(three.querySelector(".opened")?.textContent).toBe("Opened on TMDB DVD");
        expect([...document.querySelectorAll("[data-match-title]")].map((row) => row.getAttribute("data-match-title"))).toEqual(["1", "3", "4"]);
        expect(document.getElementById("review-matches-total")?.textContent).toBe("2");
        expect(document.activeElement).toBe(three.querySelector("[data-row-action='hide']"));
    });

    it("moves the focus to the row before after an Unhide of the last row, and keeps it where it is when its row stays", async () => {
        document.body.innerHTML = `<div class="pm-view" id="review-matches">${rows([1, 2], "2")}</div>`;
        const one = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='1']"));
        one.dataset.details = "open";
        /** @type {HTMLElement} */ (document.querySelector("[data-match-title='2'] [data-row-action='hide']")).focus();

        await refillPage(fakeHtmx(rows([1], "1")));

        expect(document.activeElement).toBe(one.querySelector("[data-row-action='hide']"));
        expect(one.dataset.details).toBe("open");

        const details = /** @type {HTMLElement} */ (one.querySelector("[data-action='review-matches.title-details']"));
        details.focus();
        await refillPage(fakeHtmx(rows([1, 5], "2")));

        expect(document.activeElement).toBe(details);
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

    it("keeps the card of a series on Media Server: No Match when a decision under Title Matching names its title, and still takes the Title Matching card away", () => {
        document.body.innerHTML = `
            <div class="pm-view" id="review-matches">
                <article id="episode-card-7" data-live-morph data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"","view_group":"server-switch"}'>Seven on a server</article>
                <article id="episode-card-8" data-live-morph data-match-target data-match-title="8" data-episode-card hx-vals='{"card_order":"","view_group":"server-needs"}'>Eight on a server</article>
                <article class="pm-row" data-match-target data-match-title="9" data-morph-key="title-9">Nine</article>
            </div>`;

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7, 8, 9]}}));

        expect([...document.querySelectorAll("#review-matches article")].map((card) => card.textContent)).toEqual(["Seven on a server", "Eight on a server"]);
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
        /** @type {Array<{url: string, target: HTMLElement, swap: string, source: HTMLElement}>} */
        const calls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {
            ajax(verb, url, options) {
                calls.push({url, target: options.target, swap: options.swap, source: options.source});
                return Promise.resolve();
            },
        };
        const seven = document.querySelector("[data-match-title='7']");

        document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true}));
        expect(calls.map((call) => [call.url, call.target === seven, call.swap])).toEqual([["/partials/title/7/episode-order-card", true, "outerHTML show:none"]], "Only the card that waits is drawn again.");
        // htmx adds the card's hx-vals to a request it sends from the card, so the order and the view's group come from there, once each.
        expect(calls.map((call) => call.source?.getAttribute("hx-vals"))).toEqual(['{"card_order":"themoviedb|aired:"}']);

        calls.length = 0;
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [8], redraw: true}}));
        expect(calls.map((call) => call.url)).toEqual(["/partials/title/8/episode-order-card"]);

        calls.length = 0;
        document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: ["7", "12"]}}));
        expect(calls.map((call) => call.url)).toEqual(["/partials/title/7/episode-order-card"], "A series the page does not show draws nothing.");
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
        expect(urls).toEqual(["/partials/title/7/episode-order-card"]);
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
        expect(urls).toEqual(["/partials/title/7/episode-order-card"], "Only the open card is drawn again, closed.");
    });

    it("draws a view without Episode Matching cards again in place when Set Episode Order in Plex ends", () => {
        page("/partials/metadata-matches/refresh?view=wrong", "/metadata-matches/media-server-episodes?view=wrong");
        const htmx = fakeHtmx(`<article>Two</article>`);
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = htmx;

        document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: [7]}}));
        expect(htmx.calls.map((call) => call.url)).toEqual(["/partials/metadata-matches/refresh?view=wrong"]);
    });

    /**
     * 519 9 CARDS-DRAWN-TWICE-AFTER-SET-ORDER: in the tab that started a run of Set Episode Order,
     * the run's live update, the end of the task, and the dialog's own end each drew the card of a
     * series the run set, so each card was fetched and placed two or three times. The dialog's end
     * draws it once, and the live updates of later reads still draw it.
     */
    it("draws the card of a series a run from this tab set once, when the dialog says the run ended", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        document.getElementById("review-matches").innerHTML = `
            <article data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"themoviedb|aired:"}'><span data-order-waiting></span></article>
            <article data-match-target data-match-title="8" data-episode-card hx-vals='{"card_order":""}'><span data-order-waiting></span></article>`;
        /** @type {Array<string>} */
        const urls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {ajax: (_verb, url) => (urls.push(url), Promise.resolve())};

        document.body.dispatchEvent(new CustomEvent(RUN_STARTED_EVENT, {bubbles: true, detail: {titleIds: ["7"]}}));
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7], redraw: true}}));
        document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true}));
        expect(urls).toEqual(["/partials/title/8/episode-order-card"], "Only the card no run of this tab sets is drawn when a task ends.");

        urls.length = 0;
        document.body.dispatchEvent(new CustomEvent(CARDS_EVENT, {bubbles: true, detail: {titleIds: ["7"]}}));
        expect(urls).toEqual(["/partials/title/7/episode-order-card"]);

        urls.length = 0;
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7], redraw: true}}));
        expect(urls).toEqual(["/partials/title/7/episode-order-card"], "A read after the run draws the card again.");
    });

    /**
     * 569 6 OPEN-CARD-NOT-DRAWN-UPDATING-WHILE-THE-RUN-READS: while Set Episode Order reads a series
     * again soon after its change, the tab that started the run drew no Updating on the open card,
     * because it draws the cards of its own run once, when the run ends. The run's live update that
     * says the server is still applying the order is drawn in that tab too.
     */
    it("draws the card of a series a run from this tab set into Updating while the run reads it", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        document.getElementById("review-matches").innerHTML = `
            <article data-match-target data-match-title="7" data-episode-card hx-vals='{"card_order":"themoviedb|aired:"}'></article>`;
        /** @type {Array<string>} */
        const urls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {ajax: (_verb, url) => (urls.push(url), Promise.resolve())};

        document.body.dispatchEvent(new CustomEvent(RUN_STARTED_EVENT, {bubbles: true, detail: {titleIds: ["7"]}}));
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7], redraw: true}}));
        expect(urls).toEqual([], "The run's change alone is drawn when the run ends.");

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7], redraw: true, applying: true}}));
        expect(urls).toEqual(["/partials/title/7/episode-order-card"], "The card says Updating while the run reads the series.");
    });

    /**
     * EPISODE-MATCHING-CARD-FOLLOWS-A-RENAME: the live run of 2026-12-22. The dialog's answer put
     * the run's line on the card, another task ended first and the card was drawn, which took the
     * line away, so nothing drew the card when the rename ended, and nothing drew it when the media
     * servers were read again. The server draws the line and the Updating cell from its own records.
     */
    it("follows a rename from the dialog's answer to the end of the servers' reads, and draws the card once for each end", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        const box = /** @type {HTMLElement} */ (document.getElementById("review-matches"));
        const run = `<div data-card-run="41">Rename Files in Media Manager is running for this series.</div>`;
        box.innerHTML = `
            <article data-match-target data-match-title="17" data-episode-card hx-vals='{"card_order":"themoviedb|aired:"}'>${run}<p>12 files are named for other episodes.</p></article>
            <article data-match-target data-match-title="8" data-episode-card hx-vals='{"card_order":""}'><span data-reads-waiting></span></article>
            <article data-match-target data-match-title="9" data-episode-card hx-vals='{"card_order":""}'>Nine</article>`;
        const seven = /** @type {HTMLElement} */ (box.querySelector("[data-match-title='17']"));
        /** @type {string[]} */
        const urls = [];
        let answer = run;
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {
            ajax(_verb, url, options) {
                urls.push(url);
                options.target.innerHTML = answer;
                return Promise.resolve();
            },
        };
        const taken = () => urls.splice(0);
        const ends = (/** @type {number} */ jobId) => document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true, detail: {jobId}}));
        const read = (/** @type {number[]} */ titleIds) => document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds, redraw: true, serverReads: true}}));

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [17], redraw: true, runId: 41}}));
        expect(taken(), "The card names the run already.").toEqual([]);
        ends(40);
        expect(taken(), "The end of another run draws nothing of this card.").toEqual([]);

        answer = `<span data-reads-waiting></span> Updating`;
        ends(41);
        expect(taken()).toEqual(["/partials/title/17/episode-order-card"]);
        expect(seven.textContent).toContain("Updating");
        ends(42);
        expect(taken(), "The task that read the servers draws nothing by its own end.").toEqual([]);

        answer = "All correct";
        read([17, 9]);
        expect(taken(), "Only the card that waits for the reads is fetched, once.").toEqual(["/partials/title/17/episode-order-card"]);
        expect(seven.textContent).toBe("All correct");
        read([17]);
        expect(taken()).toEqual([]);
    });

    it("draws an open card of another tab when a run is started on its series, and each waiting card when live updates open", () => {
        page("/partials/metadata-matches/refresh?view=orders&group=switch", "/metadata-matches/episodes?view=orders&group=switch");
        document.getElementById("review-matches").innerHTML = `
            <article data-match-target data-match-title="17" data-episode-card hx-vals='{}'></article>
            <article data-match-target data-match-title="8" data-episode-card hx-vals='{}'><div data-card-run="5"></div></article>`;
        /** @type {string[]} */
        const urls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {ajax: (_verb, url) => (urls.push(url), Promise.resolve())};

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [17], redraw: true, runId: 41}}));
        expect(urls).toEqual(["/partials/title/17/episode-order-card"]);

        urls.length = 0;
        document.body.dispatchEvent(new CustomEvent("live-updates-opened", {bubbles: true}));
        expect(urls, "A run that ended before the page was live told it nothing.").toEqual(["/partials/title/8/episode-order-card"]);
    });

    it("draws the Order tab of a series again on the same starts and ends as its card", () => {
        /** @type {string[]} */
        const urls = [];
        /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx = {ajax: (_verb, url) => (urls.push(url), Promise.resolve())};
        const taken = () => urls.splice(0);
        const changed = (/** @type {object} */ detail) => document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [17], redraw: true, ...detail}}));
        const ends = (/** @type {number} */ jobId) => document.body.dispatchEvent(new CustomEvent(RUN_ENDED_EVENT, {bubbles: true, detail: {jobId}}));
        const tab = ["/partials/title/17/episode-orders"];

        document.body.innerHTML = `<div data-episode-orders-tab="17">All correct</div>`;
        changed({serverReads: true});
        expect(taken(), "A tab that waits for no read draws nothing.").toEqual([]);
        changed({runId: 5});
        expect(taken()).toEqual(tab);

        document.body.innerHTML = `<div data-episode-orders-tab="17"><div data-card-run="5"></div><span data-reads-waiting></span></div>`;
        ends(4);
        expect(taken()).toEqual([]);
        ends(5);
        expect(taken()).toEqual(tab);
        changed({serverReads: true});
        expect(taken()).toEqual(tab);

        document.body.innerHTML = `<div data-episode-orders-tab="17" hx-trigger="task-run-ended from:body"><div data-card-run="5"></div></div>`;
        ends(5);
        expect(taken(), "A tab that draws itself again at every task's end is left to that.").toEqual([]);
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
