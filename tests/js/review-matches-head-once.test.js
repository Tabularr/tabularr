/**
 * A Hide, a Hide All, or an Unhide on Metadata Matches reads the page once, with the shipped htmx.
 *
 * Mirrors: web/assets/js/app/review-matches-refill.js, src/Web/Views/partials/review-matches-content.php
 *
 * The answer of such an action raises `provider-matches-changed` and `review-matches-refill`, and
 * the live update of the same change raises `provider-matches-changed` again with the titles it
 * took off. The refill fetches the page into its box, the heading `#review-matches-head` included,
 * and the heading also fetched the same address on the count event, so every such action read the
 * page twice. A change made in another tab still draws the heading again.
 */

import {afterAll, beforeAll, describe, expect, it} from "vitest";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

const settle = (ms = 20) => new Promise((resolve) => setTimeout(resolve, ms));
const REFRESH = "/partials/metadata-matches/refresh?view=notfound";
/** The count events of Metadata Matches, as `AppDestination::ReviewMatches->countEvents()` gives them. */
const COUNT_EVENTS = "provider-matches-changed from:body delay:150ms, scan-state-changed from:body delay:500ms";

/** @param {number[]} titles @param {number} count */
function box(titles, count) {
    return `<div id="review-matches-params" hidden data-refill-url="${REFRESH}" data-page-url="/metadata-matches/titles?view=notfound"></div>
        <div class="pm-view-head" id="review-matches-head" hx-get="${REFRESH}" hx-trigger="${COUNT_EVENTS}" hx-select="#review-matches-head" hx-target="this" hx-swap="outerHTML" hx-sync="this:replace" hx-disinherit="*">
            <h2>To Decide <span id="review-matches-total">${count}</span></h2>
        </div>
        <div class="pm-list">${titles.map((id) => `<article class="card pm-row" data-match-target data-match-title="${id}" data-morph-key="title-${id}"><button type="button" data-row-action="hide">Hide</button></article>`).join("")}</div>`;
}

const reads = () => sent.filter((request) => request.method === "GET" && request.url.startsWith(REFRESH));

/**
 * What a Hide of the title's row answers, as htmx raises its `HX-Trigger` on the button that sent it,
 * then the live update of the same change.
 *
 * @param {number} title
 */
function hide(title) {
    const button = /** @type {HTMLElement} */ (document.querySelector(`[data-match-title="${title}"] [data-row-action="hide"]`));
    window.htmx.trigger(button, "provider-matches-changed");
    window.htmx.trigger(button, "review-matches-refill");
    document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [title], redraw: false}}));
}

describe("the heading of Metadata Matches after a Hide", () => {
    beforeAll(async () => {
        installRealHtmx();
        await import("app/review-matches-refill");
    });

    afterAll(() => {
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("reads the page once, through the refill, which carries the heading", async () => {
        document.body.innerHTML = `<div class="pm-view" id="review-matches">${box([1, 2, 3], 3)}</div>`;
        window.htmx.process(document.body);
        const before = reads().length;

        hide(1);
        await settle(250);
        unanswered("GET").forEach((request) => request.answer(box([2, 3], 2)));
        await settle(250);

        expect(reads().length - before).toBe(1);
        expect(document.getElementById("review-matches-total")?.textContent).toBe("2");
    });

    it("draws the heading again for a change made in another tab", async () => {
        document.body.innerHTML = `<div class="pm-view" id="review-matches">${box([2, 3], 2)}</div>`;
        window.htmx.process(document.body);
        const before = reads().length;

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true, detail: {titleIds: [7], redraw: false}}));
        await settle(250);

        expect(reads().length - before).toBe(1);
        unanswered("GET").forEach((request) => request.answer(box([2, 3], 2)));
        await settle();
    });

    it("draws the heading again for a count event no refill carries, such as a Set from another dialog", async () => {
        document.body.innerHTML = `<div class="pm-view" id="review-matches">${box([2, 3], 2)}</div>`;
        window.htmx.process(document.body);
        const before = reads().length;

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true}));
        await settle(250);

        expect(reads().length - before).toBe(1);
        unanswered("GET").forEach((request) => request.answer(box([2, 3], 2)));
        await settle();
    });
});
