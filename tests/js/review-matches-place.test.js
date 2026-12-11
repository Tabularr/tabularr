/**
 * Every redraw of a card on a Metadata Matches page keeps the page where the person left it: the
 * card acted on stands where it stood on the screen, and when it left the list, the card that took
 * its place stands there. A redraw nobody acted on, such as a live update, keeps the card at the
 * top of the screen where it was. This holds for a card drawn again in place, a page refilled after
 * a Hide, a card a live update takes away, and any answer htmx swaps into a card, even when the
 * swap leaves the box that scrolls the page at its top.
 */
import {afterEach, describe, expect, it} from "vitest";

const {holdPlace, redrawCard, refillPage, dropDecidedCards} = await import("app/review-matches-refill");

/** The height of each card in the page these tests draw, in pixels. */
const CARD = 300;

/** The top of the list inside the box that scrolls, below the page's heading. */
const LIST_TOP = 400;

/**
 * Draws a page of cards inside a box that scrolls, and gives each card the place on the screen the
 * box's scroll puts it at, because jsdom lays nothing out.
 *
 * @param {number[]} titles
 * @returns {HTMLElement} The box that scrolls.
 */
function page(titles) {
    document.body.innerHTML = `
        <div class="app-layout" style="overflow-y: auto">
            <div class="pm-view" id="review-matches">
                <div id="review-matches-params" hidden data-refill-url="/partials/metadata-matches/refresh?view=orders&amp;group=switch" data-page-url="/metadata-matches/episodes?view=orders&amp;group=switch"></div>
                <div class="pm-list">${titles.map(card).join("")}</div>
            </div>
        </div>`;
    const layout = /** @type {HTMLElement} */ (document.querySelector(".app-layout"));
    layout.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 56, bottom: 900, left: 0, right: 1440, height: 844, width: 1440});
    laidOut(layout);
    return layout;
}

/** @param {number} id */
function card(id) {
    return `<article id="episode-card-${id}" class="card pm-row" data-episode-card data-match-target data-match-title="${id}"><h3>Series ${id}</h3><button type="button" data-action="set-episode-order.open-dialog">Set in Plex…</button></article>`;
}

/**
 * Gives every card of the page its place on the screen from its index and the box's scroll.
 *
 * @param {HTMLElement} layout
 */
function laidOut(layout) {
    for (const element of document.querySelectorAll("[data-match-target]")) {
        /** @type {HTMLElement} */ (element).getBoundingClientRect = () => {
            const index = [...document.querySelectorAll("[data-match-target]")].indexOf(element);
            const top = 56 + LIST_TOP + index * CARD - layout.scrollTop;
            return /** @type {DOMRect} */ ({top, bottom: top + CARD, left: 0, right: 1440, height: CARD, width: 1440});
        };
    }
}

/**
 * The place of a card on the screen, as its top inside the box that scrolls.
 *
 * @param {number} id
 * @returns {number}
 */
function topOf(id) {
    const element = document.querySelector(`[data-match-title="${id}"]`);
    return element === null ? Number.NaN : Math.round(element.getBoundingClientRect().top);
}

afterEach(() => {
    delete /** @type {{htmx?: unknown}} */ (/** @type {unknown} */ (window)).htmx;
});

describe("the page stays where the person left it", () => {
    it("keeps a card drawn again in place where it stood, even when the swap scrolled the box to its top", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(7);
        const htmx = {
            ajax(/** @type {string} */ _verb, /** @type {string} */ _url, /** @type {{target: HTMLElement}} */ options) {
                options.target.outerHTML = card(7);
                layout.scrollTop = 0;
                laidOut(layout);
                return Promise.resolve();
            },
        };

        await redrawCard(htmx, /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7']")));

        expect(layout.scrollTop).toBe(1900);
        expect(topOf(7)).toBe(before);
    });

    it("puts the card that took the place of the one acted on where that one stood when a refill took it off the list", async () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(7);
        const acted = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7'] button"));
        const htmx = {
            ajax(/** @type {string} */ _verb, /** @type {string} */ _url, /** @type {{handler: Function, target: HTMLElement}} */ options) {
                options.handler(options.target, {xhr: {status: 200, responseText: `<div id="review-matches-params" hidden data-refill-url="/r" data-page-url="/metadata-matches/episodes?view=orders&amp;group=switch"></div><div class="pm-list">${[1, 2, 3, 4, 5, 6, 8, 9].map(card).join("")}</div>`}});
                layout.scrollTop = 0;
                laidOut(layout);
                return Promise.resolve();
            },
        };

        await refillPage(htmx, acted);

        expect(topOf(8)).toBe(before);
    });

    it("keeps the card at the top of the screen where it stood when a live update takes a card above it away", () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const before = topOf(6);

        dropDecidedCards(new CustomEvent("provider-matches-changed", {detail: {titleIds: [2]}}));
        laidOut(layout);

        expect(document.querySelector("[data-match-title='2']")).toBeNull();
        expect(topOf(6)).toBe(before);
    });

    it("keeps the card an htmx answer is swapped into where it stood, whatever the swap did to the scroll", () => {
        const layout = page([1, 2, 3, 4, 5, 6, 7, 8]);
        layout.scrollTop = 1900;
        const target = /** @type {HTMLElement} */ (document.querySelector("[data-match-title='7']"));
        const before = topOf(7);

        target.dispatchEvent(new CustomEvent("htmx:beforeSwap", {bubbles: true, detail: {target, elt: target.querySelector("button")}}));
        target.outerHTML = card(7);
        layout.scrollTop = 0;
        laidOut(layout);
        document.querySelector("[data-match-title='7']")?.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target}}));

        expect(topOf(7)).toBe(before);
    });

    it("leaves a swap of the whole list, such as the other half of the switch, to start at its top", () => {
        const layout = page([1, 2, 3]);
        layout.scrollTop = 300;
        const box = /** @type {HTMLElement} */ (document.getElementById("review-matches"));

        box.dispatchEvent(new CustomEvent("htmx:beforeSwap", {bubbles: true, detail: {target: box}}));
        layout.scrollTop = 0;
        box.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true, detail: {target: box}}));

        expect(layout.scrollTop).toBe(0);
    });

    it("holds the place of the card at the top of the screen when nobody acted on a card", () => {
        const layout = page([1, 2, 3, 4, 5]);
        layout.scrollTop = 700;
        const box = /** @type {HTMLElement} */ (document.getElementById("review-matches"));
        const before = topOf(2);
        const restore = holdPlace(box);

        layout.scrollTop = 0;
        restore();

        expect(topOf(2)).toBe(before);
    });
});
